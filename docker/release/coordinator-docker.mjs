import { isDeepStrictEqual } from 'node:util'
import { readRoleContract } from './postgres-backup.mjs'
import { DockerBackup } from './backup-docker.mjs'
import { checkCompose, checkReleaseSource } from './state.mjs'
import { stoppedWriter, ensure } from './backup-format.mjs'
import { validate as validateManifest } from './manifest.mjs'

// Ingress first; MinIO last, after all of its application writers have exited.
export const writerOrder = ['nginx', 'catalog-worker', 'report-scheduler', 'outbox-worker', 'report-worker', 'php', 'minio-init', 'minio']

export function atReleaseStage(stage, action) {
  try { return action() } catch (cause) {
    const reason = /^(?:MISSING_MINIO_APP_USER|MISSING_MINIO_APP_PASSWORD|MISSING_ELASTICSEARCH_PASSWORD|CATALOG_POSTGRES_REQUIRED|CATALOG_POSTGRES_UNVERIFIED|CATALOG_PREPARED_TRANSACTIONS_DISABLED|COMPOSE_INVALID_PORT_MAPPING|COMPOSE_RENDER_TIMEOUT|COMPOSE_CLI_UNAVAILABLE|COMPOSE_RENDER_FAILED|WRITER_UNSAFE|DUPLICATE_WRITER|SOURCE_RELEASE_MISMATCH|RELEASE_IMAGE_NOT_AVAILABLE|INVALID_POSTGRES_SOURCE|INVALID_MINIO_SOURCE|UNKNOWN_PROJECT_SERVICE|MISSING_OR_DUPLICATE_SERVICE)$/.exec(cause?.message)
    throw new Error(`Production release failed [coordinator] stage=${stage}${reason && reason[0] === cause.message ? ' reason=' + reason[0] : ''}`, { cause })
  }
}

// The remote wrapper and CI accept only this fixed diagnostic format.
export function atImageStage(stage, action) {
  try { return action() } catch (error) {
    const image = /^(php|nginx)-/.exec(stage)?.[1]
    const reason = ['UNSUPPORTED_DOCKER_PLATFORM', 'RELEASE_IMAGE_PLATFORM_MISMATCH'].includes(error?.message) ? 'platform'
      : error?.message === 'RELEASE_IMAGE_NOT_AVAILABLE' ? 'image-mismatch'
      : error instanceof SyntaxError ? 'invalid-response'
      : error?.reason ?? (stage === 'images-ready-persist' ? 'state-write' : 'unknown')
    const exitCode = Number.isInteger(error?.exitCode) ? ` exit_code=${error.exitCode}` : ''
    throw new Error(`Production release failed [image-acquisition] stage=${stage}${image ? ' image=' + image : ''}${exitCode} reason=${reason}`, { cause: error })
  }
}

export class DockerCoordinator {
  constructor(settings) {
    this.backup = new DockerBackup(settings)
    // Use the same local daemon for image acquisition, inventory and stopping.
    // Registry authentication remains in Docker config, never in argv or logs.
    if (process.env.DOCKER_CONFIG) this.backup.env.DOCKER_CONFIG = process.env.DOCKER_CONFIG
  }
  check(state, manifest, bundle, runtime) {
    return checkCompose(state, manifest, bundle, runtime, this.backup.env)
  }
  // Read-only preflight. Provisioning and ownership changes are operator actions.
  checkCatalogDatabase(model) {
    const target = model.postgresCredentials?.target
    ensure(['prepared', 'split'].includes(target?.mode), 'CATALOG_POSTGRES_REQUIRED')
    const id = this.backup.config.postgres_container
    const pg = this.backup.inspect(id)
    ensure(pg.Id === id && pg.Config.Labels['com.docker.compose.project'] === model.name &&
      pg.Config.Labels['com.docker.compose.service'] === 'postgres' && pg.State.Running, 'INVALID_POSTGRES_SOURCE')
    for (const role of ['runtime', 'migrator', 'catalog_worker']) {
      // Use the container's network address, not its trusted local socket.
      const user = 'pizza_' + role
      let result
      try {
        result = this.backup.run(['exec', '-e', 'PGPASSWORD', id, 'sh', '-ec',
          'exec psql -XqAtw -v ON_ERROR_STOP=1 -h "$HOSTNAME" -U "$1" -d "$POSTGRES_DB" -c "$2"',
          'catalog-login', user, `SELECT CASE WHEN current_setting('max_prepared_transactions')::int < 1
            THEN 'CATALOG_PREPARED_TRANSACTIONS_DISABLED' ELSE session_user::text END
            WHERE current_setting('server_version_num')::int / 10000 = 15
            AND EXISTS (SELECT FROM pg_catalog.pg_proc p JOIN pg_catalog.pg_namespace n ON n.oid = p.pronamespace
              WHERE n.nspname = 'public' AND p.proname = 'catalog_product_changed' AND p.pronargs = 0
                AND p.prosecdef AND p.proowner = 'pizza_trigger_writer'::regrole)
            AND pg_has_role('pizza_migrator', 'pizza_schema_owner', 'MEMBER')`],
        { environment: { PGPASSWORD: target[role + '_password'] }, timeout: 15000 })
      } catch { throw new Error('CATALOG_POSTGRES_UNVERIFIED') }
      ensure(result !== 'CATALOG_PREPARED_TRANSACTIONS_DISABLED', 'CATALOG_PREPARED_TRANSACTIONS_DISABLED')
      ensure(result === user, 'CATALOG_POSTGRES_UNVERIFIED')
    }
  }
  postgresEvidence() {
    // Keep data and role definitions inside PostgreSQL. Catalog state changes during projection.
    const row = JSON.parse(this.backup.pg(`exec psql -XqAtw -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB" <<'SQL'
BEGIN READ ONLY;
SET LOCAL search_path = pg_catalog;
SET LOCAL statement_timeout = '30s';
SELECT json_build_object(
  'active', current_setting('max_prepared_transactions')::int,
  'configured', (SELECT setting FROM pg_file_settings WHERE name='max_prepared_transactions'),
  'cluster', (SELECT system_identifier::text FROM pg_control_system()),
  'database', (SELECT oid::text FROM pg_database WHERE datname=current_database()),
  'settings', (SELECT encode(sha256(convert_to(jsonb_agg(jsonb_build_array(name,setting) ORDER BY seqno)::text,'UTF8')),'hex')
    FROM pg_file_settings WHERE name <> 'max_prepared_transactions'),
  'migrations', (SELECT encode(sha256(convert_to(jsonb_agg(m ORDER BY id)::text,'UTF8')),'hex') FROM public.migrations m),
  'products', (SELECT encode(sha256(convert_to(coalesce(jsonb_agg(p ORDER BY id)::text,'[]'),'UTF8')),'hex') FROM public.products p),
  'catalog', (SELECT encode(sha256(convert_to(row_to_json(c)::text,'UTF8')),'hex') FROM public.catalog_search_control c WHERE id=1),
  'paused', (SELECT paused AND phase='initialize' FROM public.catalog_search_control WHERE id=1),
  'busy', EXISTS (SELECT FROM pg_prepared_xacts) OR EXISTS (SELECT FROM pg_stat_activity
    WHERE backend_type='client backend' AND pid<>pg_backend_pid() AND datname=current_database()))
WHERE current_setting('server_version_num')::int / 10000 = 15 AND NOT pg_is_in_recovery()
  AND (SELECT count(*) FROM pg_authid
    WHERE (rolname IN ('pizza_db_owner','pizza_schema_owner','pizza_trigger_writer') AND NOT rolcanlogin)
       OR (rolname IN ('pizza_migrator','pizza_runtime','pizza_catalog_worker') AND rolcanlogin
           AND rolpassword LIKE 'SCRAM-SHA-256$%')) = 6
  AND NOT EXISTS (SELECT FROM pg_file_settings WHERE error IS NOT NULL AND name IS DISTINCT FROM 'max_prepared_transactions')
  AND NOT EXISTS (SELECT FROM pg_file_settings WHERE name='max_prepared_transactions'
    AND sourcefile <> (current_setting('data_directory') || '/postgresql.auto.conf'));
COMMIT;
SQL`))
    return { ...row, roles: readRoleContract(this.backup, 'prepared') }
  }
  configurePreparedTransactions() {
    this.backup.pg('exec psql -XqAtw -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB" -c "ALTER SYSTEM SET max_prepared_transactions = 1"')
  }
  image(reference, platform) {
    const image = JSON.parse(this.backup.run(['image', 'inspect', reference]))[0]
    ensure(/^sha256:[a-f0-9]{64}$/.test(image?.Id) && Array.isArray(image.RepoDigests) && image.RepoDigests.includes(reference), 'RELEASE_IMAGE_NOT_AVAILABLE')
    if (platform) ensure(image.Os === platform.Os && image.Architecture === platform.Arch, 'RELEASE_IMAGE_PLATFORM_MISMATCH')
    return image.Id
  }
  images(manifest, pull = false) {
    validateManifest(manifest)
    const stage = pull ? atImageStage : (_stage, action) => action()
    const platform = stage('docker-version', () => {
      const server = JSON.parse(this.backup.run(['version', '--format', '{{json .Server}}']))
      ensure(server?.Os === 'linux' && typeof server.Arch === 'string' && server.Arch.length > 0, 'UNSUPPORTED_DOCKER_PLATFORM')
      return server
    })
    for (const [name, reference] of Object.entries(manifest.images)) {
      if (pull) stage(`${name}-pull`, () => this.backup.run(['pull', '--quiet', reference], { discardOutput: true }))
      stage(`${name}-inspect`, () => this.image(reference, platform))
    }
  }
  writer(container, project) {
    const labels = container.Config.Labels
    ensure(labels['com.docker.compose.project'] === project && writerOrder.includes(labels['com.docker.compose.service']))
    ensure(/^[a-f0-9]{64}$/.test(container.Id) && /^sha256:[a-f0-9]{64}$/.test(container.Image))
    ensure(typeof container.State.StartedAt === 'string' && container.State.StartedAt.length > 0)
    ensure(!container.State.Paused && !container.State.Restarting && !container.State.Dead && !container.State.OOMKilled, 'WRITER_UNSAFE')
    ensure(container.State.Running || (['exited', 'created'].includes(container.State.Status) && stoppedWriter(container)), 'WRITER_UNSAFE')
    return { id: container.Id, service: labels['com.docker.compose.service'], image: container.Image, started_at: container.State.StartedAt }
  }
  snapshot(state, configuration) {
    const inventory = this.backup.inventory(false)
    const items = inventory.map(([id]) => this.backup.inspect(id))
    if (configuration) {
      const services = Object.fromEntries(items.map(item => [item.Config.Labels['com.docker.compose.service'], item]))
      services.postgres = this.backup.inspect(this.backup.config.postgres_container)
      checkReleaseSource(configuration, services, state, state.operation.manifest)
    }
    const writers = items.map(item => this.writer(item, state.project))
    ensure(new Set(writers.map(item => item.service)).size === writers.length, 'DUPLICATE_WRITER')
    if (state.current) {
      const images = { php: this.image(state.current.images.php), nginx: this.image(state.current.images.nginx) }
      for (const writer of writers) {
        if (['php', 'catalog-worker', 'report-worker', 'outbox-worker', 'report-scheduler'].includes(writer.service)) ensure(writer.image === images.php, 'SOURCE_RELEASE_MISMATCH')
        if (writer.service === 'nginx') ensure(writer.image === images.nginx, 'SOURCE_RELEASE_MISMATCH')
      }
    }
    return writers.sort((a, b) => writerOrder.indexOf(a.service) - writerOrder.indexOf(b.service))
  }
  stop(writer, project) {
    const before = this.backup.inspect(writer.id)
    ensure(isDeepStrictEqual(this.writer(before, project), writer), 'WRITER_CHANGED')
    // Docker uses the container's configured StopSignal and StopTimeout, including
    // Compose's 70s grace period. The stop command's success alone is insufficient.
    if (before.State.Running) this.backup.run(['stop', writer.id], { discardOutput: true })
    const after = this.backup.inspect(writer.id)
    ensure(isDeepStrictEqual(this.writer(after, project), writer) && !after.State.Running, 'WRITER_NOT_STOPPED')
  }
  quiesced() { this.backup.inventory(true) }
}
