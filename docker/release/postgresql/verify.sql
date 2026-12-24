DO $verify$
DECLARE
    managed constant name[] := ARRAY['pizza_db_owner','pizza_schema_owner','pizza_trigger_writer',
                                      'pizza_migrator','pizza_runtime','pizza_catalog_worker'];
    role_row record;
    db_id oid := (SELECT oid FROM pg_database WHERE datname = current_database());
BEGIN
    IF (SELECT count(*) FROM pg_roles WHERE rolname = ANY(managed)) <> 6
       OR EXISTS (SELECT FROM pg_roles WHERE rolname = ANY(managed)
           AND (rolsuper OR rolbypassrls OR rolcreatedb OR rolcreaterole OR rolreplication
               OR rolcanlogin <> (rolname IN ('pizza_migrator','pizza_runtime','pizza_catalog_worker'))
               OR rolinherit <> (rolname <> 'pizza_migrator') OR rolvaliduntil IS NOT NULL OR rolconnlimit <> -1))
    THEN RAISE EXCEPTION 'pizza: incompatible role attributes'; END IF;

    IF (SELECT count(*) FROM pg_auth_members m JOIN pg_roles r ON r.oid = m.roleid
        JOIN pg_roles u ON u.oid = m.member WHERE r.rolname = ANY(managed) OR u.rolname = ANY(managed)) <> 1
       OR NOT EXISTS (SELECT FROM pg_auth_members WHERE roleid = 'pizza_schema_owner'::regrole
           AND member = 'pizza_migrator'::regrole AND NOT admin_option)
    THEN RAISE EXCEPTION 'pizza: unexpected role membership'; END IF;

    IF EXISTS (SELECT FROM pg_db_role_setting s WHERE s.setrole IN (SELECT oid FROM pg_roles WHERE rolname = ANY(managed))
        OR (s.setdatabase = db_id AND s.setrole = 0))
       OR EXISTS (SELECT FROM pg_authid WHERE rolname = ANY(managed) AND rolcanlogin
           AND coalesce(rolpassword, '') NOT LIKE 'SCRAM-SHA-256$%')
    THEN RAISE EXCEPTION 'pizza: unexpected login configuration'; END IF;

    IF (SELECT datdba FROM pg_database WHERE oid = db_id) <> 'pizza_db_owner'::regrole
       OR (SELECT nspowner FROM pg_namespace WHERE nspname = 'public') <> 'pizza_schema_owner'::regrole
       OR EXISTS (SELECT FROM pg_database d, aclexplode(d.datacl) a WHERE d.oid = db_id AND a.grantee <> d.datdba
           AND (a.grantee NOT IN ('pizza_migrator'::regrole, 'pizza_runtime'::regrole, 'pizza_catalog_worker'::regrole)
                OR a.privilege_type <> 'CONNECT' OR a.is_grantable))
       OR EXISTS (SELECT FROM pg_namespace n, aclexplode(n.nspacl) a WHERE n.nspname = 'public' AND a.grantee <> n.nspowner
           AND (a.grantee NOT IN ('pizza_runtime'::regrole,'pizza_catalog_worker'::regrole,'pizza_trigger_writer'::regrole)
               OR a.privilege_type <> 'USAGE' OR a.is_grantable))
    THEN RAISE EXCEPTION 'pizza: unexpected database or schema grants'; END IF;

    FOR role_row IN SELECT oid, rolname, rolcanlogin FROM pg_roles WHERE rolname = ANY(managed) LOOP
        IF has_database_privilege(role_row.oid, db_id, 'CONNECT') <> (role_row.rolcanlogin OR role_row.rolname = 'pizza_db_owner')
           OR has_database_privilege(role_row.oid, db_id, 'CREATE,TEMPORARY') <> (role_row.rolname = 'pizza_db_owner')
           OR has_schema_privilege(role_row.oid, 'public', 'USAGE') <> (role_row.rolname IN ('pizza_schema_owner','pizza_runtime','pizza_catalog_worker','pizza_trigger_writer'))
           OR has_schema_privilege(role_row.oid, 'public', 'CREATE') <> (role_row.rolname = 'pizza_schema_owner')
           OR EXISTS (SELECT FROM pg_namespace WHERE nspname NOT LIKE 'pg_temp_%' AND nspname <> 'public'
                    AND has_schema_privilege(role_row.oid, oid, 'CREATE'))
           OR has_parameter_privilege(role_row.oid, 'session_replication_role', 'SET,ALTER SYSTEM')
        THEN RAISE EXCEPTION 'pizza: unexpected effective privileges for %', role_row.rolname; END IF;
    END LOOP;

    IF EXISTS (SELECT FROM pg_shdepend d JOIN pg_roles r ON r.oid = d.refobjid
        WHERE d.refclassid = 'pg_authid'::regclass AND r.rolname = ANY(managed)
        AND (d.dbid NOT IN (0, db_id)
            OR (d.dbid = 0 AND d.classid = 'pg_database'::regclass AND d.objid <> db_id)
            OR (d.deptype = 'a' AND NOT (
                (d.classid = 'pg_database'::regclass AND d.objid = db_id)
                OR (d.classid = 'pg_proc'::regclass AND d.objid = 'public.catalog_product_changed()'::regprocedure AND r.rolname = 'pizza_schema_owner')
                OR (d.classid = 'pg_namespace'::regclass AND d.objid = 'public'::regnamespace)
                OR (d.classid = 'pg_class'::regclass AND d.objid IN (SELECT oid FROM pg_class WHERE relnamespace = 'public'::regnamespace))
            ))
            OR (d.deptype = 'o' AND r.rolname IN ('pizza_migrator','pizza_runtime','pizza_catalog_worker','pizza_trigger_writer')
                AND NOT (r.rolname = 'pizza_trigger_writer' AND d.classid = 'pg_proc'::regclass
                    AND d.objid = 'public.catalog_product_changed()'::regprocedure))))
    THEN RAISE EXCEPTION 'pizza: roles already own or have access to unexpected objects'; END IF;

    IF NOT EXISTS (SELECT FROM pg_proc p WHERE oid = to_regprocedure('public.catalog_product_changed()')
        AND proowner = 'pizza_trigger_writer'::regrole AND prolang = (SELECT oid FROM pg_language WHERE lanname = 'plpgsql')
        AND prosupport = 0 AND protrftypes IS NULL AND proallargtypes IS NULL AND provariadic = 0
        AND prorettype = 'trigger'::regtype AND prokind = 'f' AND prosecdef AND NOT proretset
        AND NOT proisstrict AND provolatile = 'v' AND proparallel = 'u' AND NOT proleakproof
        AND proconfig = ARRAY['search_path=pg_catalog'] AND prosrc = current_setting('pizza.catalog_body')
        AND (SELECT array_agg(a.grantee ORDER BY a.grantee) FROM aclexplode(proacl) a
             WHERE a.grantee <> proowner) = ARRAY['pizza_schema_owner'::regrole::oid]
        AND NOT EXISTS (SELECT FROM aclexplode(proacl) a WHERE a.grantee <> proowner AND a.is_grantable))
       OR ((to_regclass('public.catalog_search_state') IS NOT NULL) IS DISTINCT FROM
           EXISTS (SELECT FROM pg_trigger WHERE tgname = 'catalog_product_changed' AND tgrelid = to_regclass('public.products')))
    THEN RAISE EXCEPTION 'pizza: invalid catalog change function or trigger'; END IF;

    IF to_regclass('public.catalog_search_state') IS NULL AND to_regclass('public.migrations') IS NOT NULL THEN
        IF EXISTS (SELECT FROM public.migrations WHERE migration = '2026_12_16_000000_create_catalog_search_state') THEN
            RAISE EXCEPTION 'pizza: catalog state missing after migration';
        END IF;
    END IF;

    IF NOT EXISTS (SELECT FROM pg_default_acl WHERE defaclrole = 'pizza_schema_owner'::regrole
        AND defaclnamespace = 0 AND defaclobjtype = 'f')
       OR EXISTS (SELECT FROM pg_default_acl d, aclexplode(d.defaclacl) a
        WHERE a.grantee <> d.defaclrole AND (a.grantee = 0
            OR d.defaclrole IN (SELECT oid FROM pg_roles WHERE rolname = ANY(managed))
            OR a.grantee IN (SELECT oid FROM pg_roles WHERE rolname = ANY(managed))))
    THEN RAISE EXCEPTION 'pizza: unsafe default privileges'; END IF;
END
$verify$;
