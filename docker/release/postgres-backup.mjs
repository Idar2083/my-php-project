import { randomUUID } from 'node:crypto'
import { ensure } from './backup-format.mjs'

export const managedLogins = ['pizza_runtime', 'pizza_migrator', 'pizza_catalog_worker']

// Compare catalog identities, never OIDs or password verifiers. ACL array order
// can change across pg_dump/restore; sort each list before hashing.
const acl = field => `ARRAY(SELECT x::text FROM unnest(${field}) x ORDER BY x::text COLLATE "C")`
const catalog = `
WITH objects(entry) AS (
  SELECT jsonb_build_array('database',datname,pg_get_userbyid(datdba),${acl('datacl')})
    FROM pg_database WHERE datname=current_database()
  UNION ALL SELECT jsonb_build_array('schema',nspname,pg_get_userbyid(nspowner),${acl('nspacl')})
    FROM pg_namespace WHERE nspname !~ '^pg_' AND nspname <> 'information_schema'
  UNION ALL SELECT jsonb_build_array('relation',n.nspname,c.relname,c.relkind,pg_get_userbyid(c.relowner),${acl('c.relacl')})
    FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace WHERE n.nspname !~ '^pg_' AND n.nspname <> 'information_schema'
  UNION ALL SELECT jsonb_build_array('column',n.nspname,c.relname,a.attname,${acl('a.attacl')})
    FROM pg_attribute a JOIN pg_class c ON c.oid=a.attrelid JOIN pg_namespace n ON n.oid=c.relnamespace
    WHERE a.attacl IS NOT NULL AND n.nspname !~ '^pg_' AND n.nspname <> 'information_schema'
  UNION ALL SELECT jsonb_build_array('routine',n.nspname,p.proname,pg_get_function_identity_arguments(p.oid),pg_get_userbyid(p.proowner),${acl('p.proacl')})
    FROM pg_proc p JOIN pg_namespace n ON n.oid=p.pronamespace WHERE n.nspname !~ '^pg_' AND n.nspname <> 'information_schema'
  UNION ALL SELECT jsonb_build_array('default',pg_get_userbyid(d.defaclrole),n.nspname,d.defaclobjtype,${acl('d.defaclacl')})
    FROM pg_default_acl d LEFT JOIN pg_namespace n ON n.oid=d.defaclnamespace
  UNION ALL SELECT jsonb_build_array('membership',r.rolname,m.rolname,a.admin_option)
    FROM pg_auth_members a JOIN pg_roles r ON r.oid=a.roleid JOIN pg_roles m ON m.oid=a.member
    WHERE r.rolname !~ '^pg_' OR m.rolname !~ '^pg_'
  UNION ALL SELECT jsonb_build_array('role',rolname,rolsuper,rolinherit,rolcreaterole,rolcreatedb,rolcanlogin,rolreplication,rolbypassrls,rolconnlimit,rolvaliduntil)
    FROM pg_roles WHERE rolname !~ '^pg_' AND rolname <> coalesce(current_setting('pizza.restore_role',true),'')
)
SELECT encode(sha256(convert_to(string_agg(entry::text,E'\\n' ORDER BY entry::text COLLATE "C"),'UTF8')),'hex') FROM objects`

export function readRoleContract(driver, mode) {
  const query = `SELECT json_build_object('database',current_database(),'admin',session_user,
    'logins',(SELECT json_agg(rolname ORDER BY rolname) FROM pg_roles WHERE rolcanlogin),
    'security_sha256',(${catalog}))`
  const value = JSON.parse(driver.pg(`exec psql -XqAtw -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB" <<'SQL'
SET search_path = pg_catalog;
${query};
SQL`))
  const managed = value.logins.includes('pizza_migrator')
  ensure(['legacy', 'prepared', 'split'].includes(mode) && (mode === 'legacy' || managed), 'BACKUP_ROLE_MODE_MISMATCH')
  const expected = [value.admin, ...(managed ? managedLogins : [])].sort()
  ensure(JSON.stringify(value.logins.sort()) === JSON.stringify(expected), 'BACKUP_UNEXPECTED_LOGIN_ROLES')
  return { mode, managed, database: value.database, admin: value.admin, security_sha256: value.security_sha256 }
}

export function recoveryDatabase(metadata, pg, profile, preparedProfile) {
  const roles = metadata.postgres.role_contract
  ensure((roles?.mode ?? 'legacy') === (profile?.mode ?? 'legacy'), 'RESTORE_CREDENTIAL_MODE_MISMATCH')
  ensure(!roles || (roles.database === pg.POSTGRES_DB && roles.admin === pg.POSTGRES_USER), 'RESTORE_DATABASE_IDENTITY_CHANGED')
  // Preparation can precede the first prepared release; the legacy source
  // still runs as admin. In that case the bound candidate supplies the three passwords.
  const passwords = profile?.mode && profile.mode !== 'legacy' ? profile : preparedProfile
  return { user: pg.POSTGRES_USER, name: pg.POSTGRES_DB, password: pg.POSTGRES_PASSWORD,
    ...(roles?.managed ? { managed: Object.fromEntries(managedLogins.map(role => {
      const password = passwords?.[role.slice(6) + '_password']
      ensure(typeof password === 'string' && password.length > 0, 'RESTORE_ROLE_PASSWORD_REQUIRED')
      return [role, password]
    })) } : {}) }
}

export function verificationDatabase(metadata) {
  const roles = metadata.postgres.role_contract
  return { name: roles?.database ?? '', user: roles?.admin ?? '', password: randomUUID(),
    ...(roles?.managed ? { managed: Object.fromEntries(managedLogins.map(role => [role, randomUUID()])) } : {}) }
}

export function restoreEnvironment(metadata, database) {
  const roles = metadata.postgres.role_contract
  const env = { RECOVERY_DB_NAME: database.name, RECOVERY_DB_USER: database.user, RECOVERY_DB_PASSWORD: database.password,
    RECOVERY_SECURITY_SHA256: roles?.security_sha256 ?? '', RECOVERY_MANAGED: roles?.managed ? 'yes' : 'no' }
  if (roles?.managed) for (const role of managedLogins) {
    ensure(database.managed?.[role], 'RESTORE_ROLE_PASSWORD_REQUIRED')
    env['RECOVERY_' + role.toUpperCase()] = database.managed[role]
  }
  for (const key of ['RECOVERY_DB_NAME', 'RECOVERY_DB_USER']) {
    ensure(!/[=\r\n\0]|:\/\//.test(env[key]) && (!roles || env[key]), 'RESTORE_DATABASE_IDENTITY_CHANGED')
  }
  ensure(!['template0', 'template1'].includes(database.name), 'RESTORE_DATABASE_UNSUPPORTED')
  return env
}

// Runs only against an isolated, freshly initialized staging cluster. No shell
// interpolation of role names or passwords into SQL. psql hashes passwords locally.
export const resetRestoredCatalog = 'DELETE FROM public.catalog_search_control; INSERT INTO public.catalog_search_control (id) VALUES (1)'
export const fullRestore = `set -eu
export PGHOST=127.0.0.1 PGDATABASE=template1 LC_ALL=C
psql_admin() { psql -XqwAt -v ON_ERROR_STOP=1 "$@"; }
psql_admin -1 -f /backup/globals.sql
test "$(psql_admin -c "SELECT count(*) FROM pg_tablespace WHERE spcname NOT IN ('pg_default','pg_global')")" = 0
if [ -z "$RECOVERY_DB_USER" ]; then
  RECOVERY_DB_USER=$(psql_admin -c "SELECT rolname FROM pg_roles WHERE rolcanlogin AND rolname <> current_user")
fi
if [ -z "$RECOVERY_DB_NAME" ]; then
  RECOVERY_DB_NAME=$(pg_restore -l /backup/postgres.dump | sed -n 's/^;[[:space:]]*dbname: //p')
fi
export RECOVERY_DB_USER RECOVERY_DB_NAME
test -n "$RECOVERY_DB_USER" && test "$RECOVERY_DB_USER" != "$PGUSER"
case "$RECOVERY_DB_NAME" in ''|*=*|*://*|template0|template1) exit 1;; esac
test "$(psql_admin <<'SQL'
\\getenv app_user RECOVERY_DB_USER
\\getenv managed RECOVERY_MANAGED
WITH expected(name) AS (
  SELECT current_user UNION ALL SELECT :'app_user'
  UNION ALL SELECT unnest(ARRAY['pizza_runtime','pizza_migrator','pizza_catalog_worker']) WHERE :'managed' = 'yes'
) SELECT ARRAY(SELECT name FROM expected ORDER BY name) = ARRAY(SELECT rolname FROM pg_roles WHERE rolcanlogin ORDER BY rolname);
SQL
)" = t
# The postgres maintenance database also exists in a brand new cluster.
# Keep it under a different name if the archive contains a database named postgres.
if [ "$RECOVERY_DB_NAME" = postgres ]; then
  psql_admin -c 'ALTER DATABASE postgres RENAME TO pizza_restore_maintenance'
fi
pg_restore --exit-on-error --create --dbname template1 /backup/postgres.dump
export PGDATABASE="$RECOVERY_DB_NAME"
# Only the staged copy paired with a newly allocated search volume loses its binding.
if [ "\${RECOVERY_RESET_CATALOG:-}" = yes ]; then
  psql_admin -1 -c '${resetRestoredCatalog}'
fi
set_password() {
  printf '%s\\n%s\\n' "$2" "$2" | psql_admin -v login="$1" -c '\\password :"login"'
  test "$(PGUSER="$1" PGPASSWORD="$2" psql_admin -c 'SELECT session_user')" = "$1"
  if PGUSER="$1" PGPASSWORD="$2-wrong" psql_admin -c 'SELECT 1' >/dev/null 2>&1; then exit 1; fi
}
set_password "$RECOVERY_DB_USER" "$RECOVERY_DB_PASSWORD"
if [ "$RECOVERY_MANAGED" = yes ]; then
  set_password pizza_runtime "$RECOVERY_PIZZA_RUNTIME"
  set_password pizza_migrator "$RECOVERY_PIZZA_MIGRATOR"
  set_password pizza_catalog_worker "$RECOVERY_PIZZA_CATALOG_WORKER"
fi
if [ -n "$RECOVERY_SECURITY_SHA256" ]; then
  actual=$(psql_admin <<'SQL'
SET search_path = pg_catalog;
\\getenv stage PGUSER
SET pizza.restore_role TO :'stage';
${catalog};
SQL
)
  test "$actual" = "$RECOVERY_SECURITY_SHA256"
fi
# The initdb role owns system objects. Keep the identity, revoke access and
# clear its verifier from a separate authenticated administrative connection.
PGUSER="$RECOVERY_DB_USER" PGPASSWORD="$RECOVERY_DB_PASSWORD" psql_admin -v stage="$PGUSER" <<'SQL'
ALTER ROLE :"stage" NOLOGIN NOSUPERUSER NOCREATEROLE NOCREATEDB NOREPLICATION NOBYPASSRLS PASSWORD NULL;
SQL
if psql_admin -c 'SELECT 1' >/dev/null 2>&1; then exit 1; fi
test "$(PGUSER="$RECOVERY_DB_USER" PGPASSWORD="$RECOVERY_DB_PASSWORD" psql_admin -v stage="$PGUSER" <<'SQL'
SELECT NOT rolcanlogin AND NOT rolsuper AND rolpassword IS NULL AND NOT EXISTS (
  SELECT FROM pg_auth_members WHERE roleid=r.oid OR member=r.oid)
FROM pg_authid r WHERE rolname=:'stage';
SQL
)" = t`
