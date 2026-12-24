import { checkMount, prepareCatalogAccess, search } from './search-infrastructure.mjs'
import fs from 'node:fs'
import { join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { isDeepStrictEqual } from 'node:util'
import { checkApplicationCredentials, containerEnvironment, credentialLabel, credentialPasswords } from './state.mjs'
import { ensure, readJson } from './backup-format.mjs'
import { jsonHash, savePlan } from './coordinator.mjs'

export const applicationServices = ['php', 'report-worker', 'outbox-worker', 'report-scheduler', 'nginx']
export const infrastructureServices = ['postgres', 'redis', 'rabbitmq', 'minio']
const migrationService = 'release-migration'
const label = 'pizza.release-operation'
const scheduler = 'report-scheduler'
const postgresSteps = ['postgres-repair-intent', 'postgres-repair-configured', 'postgres-repair-stopped', 'postgres-repair-verified']
const repairIntent = 'scheduler-healthcheck-repair'
const repairLabel = 'pizza.scheduler-healthcheck-repair'
const correctedProbe = ['CMD', 'php', '-r', String.raw`if (str_replace("\0", " ", file_get_contents("/proc/1/cmdline")) !== "php /usr/local/bin/scheduler.php ") exit(1); foreach (explode(" ", trim(file_get_contents("/proc/1/task/1/children"))) as $pid) { $args = explode("\0", (string) @file_get_contents("/proc/$pid/cmdline")); if (in_array("queue:work", $args, true) && in_array("--queue=payments", $args, true)) exit(0); } exit(1);`]
const brokenProbe = correctedProbe.map(value => value.replace(/\$(?:pid|args)\b/g, ''))
const schedulerReceipts = new Set(['create-intent', 'created', 'start-intent', 'started'].map(name => name + '-' + scheduler))
const unescape = value => typeof value === 'string' ? value.replaceAll('$$', '$') : String(value)

export function descriptor(container) {
  // Docker resolves the unspecified OOM-disable flag from null to false on
  // first start. Preserve checks for true and all other HostConfig changes.
  const host = { ...container.HostConfig, OomKillDisable: container.HostConfig?.OomKillDisable ?? false }
  return { id: container.Id, image: container.Image, configuration: jsonHash([container.Config, host, container.Mounts]),
    started_at: container.State.StartedAt, running: container.State.Running }
}

export class ReleaseRuntime {
  constructor(driver, directory, plan, configuration) {
    this.driver = driver
    this.directory = directory
    this.plan = plan
    this.passwords = credentialPasswords(configuration)
  }
  describe(item) { return descriptor(item) }
  readOriginal(name) {
    const path = join(this.directory, name + '.json')
    return fs.lstatSync(path, { throwIfNoEntry: false }) === undefined ? null : readJson(path)
  }
  receiptName(name) {
    return this.schedulerRepair && schedulerReceipts.has(name) ? 'repaired-' + name : name
  }
  read(name) { return this.readOriginal(this.receiptName(name)) }
  record(name, data) {
    const existing = this.read(name)
    if (existing) ensure(isDeepStrictEqual(existing, data), 'RELEASE_JOURNAL_CONFLICT')
    else savePlan(join(this.directory, this.receiptName(name) + '.json'), this.directory, data)
    return data
  }
  compose(args) {
    const original = join(this.directory, 'compose.json')
    const model = readJson(original)
    ensure(jsonHash(model) === this.plan.compose_sha256, 'RELEASE_CONFIG_CHANGED')
    let file = original
    if (this.schedulerRepair && args[0] === 'create' && args.at(-1) === scheduler) {
      const config = model.services[scheduler]
      config.healthcheck.test = correctedProbe.map(value => value.replaceAll('$', () => '$$'))
      config.labels[repairLabel] = this.schedulerRepair.old_id
      file = join(this.directory, 'scheduler-healthcheck-compose.json')
      if (!fs.existsSync(file)) savePlan(file, this.directory, model)
      ensure(isDeepStrictEqual(readJson(file), model), 'SCHEDULER_REPAIR_MODEL_CHANGED')
    }
    return this.driver.backup.run(['compose', '--project-name', this.plan.project, '--project-directory', this.plan.bundle,
      '--env-file', '/dev/null', '-f', file, ...args], { discardOutput: true })
  }
  loadSchedulerRepair() {
    const intent = this.readOriginal(repairIntent)
    if (!intent) return
    const created = this.readOriginal('created-' + scheduler)
    const started = this.readOriginal('started-' + scheduler)
    ensure(created && started?.id === created.id && /^[a-f0-9]{64}$/.test(created.id) &&
      isDeepStrictEqual(intent, { operation_id: this.plan.operation_id, old_id: created.id }), 'SCHEDULER_REPAIR_INTENT_CHANGED')
    this.schedulerRepair = intent
  }
  repairSchedulerHealthcheck() {
    const services = this.guard()
    const old = services[scheduler]
    if (this.schedulerRepair && old?.Id !== this.schedulerRepair.old_id) return
    ensure(!this.read('start-intent-nginx') && !services.nginx?.State.Running, 'SCHEDULER_REPAIR_INGRESS_ACTIVE')
    this.migrationCompleted()
    if (!this.schedulerRepair) {
      ensure(this.read('started-' + scheduler)?.id === old?.Id && old?.State.Health?.Status === 'unhealthy' &&
        isDeepStrictEqual(old.Config.Healthcheck.Test, brokenProbe), 'SCHEDULER_REPAIR_NOT_APPLICABLE')
      this.record(repairIntent, { operation_id: this.plan.operation_id, old_id: old.Id })
      this.loadSchedulerRepair()
    }
    if (old.State.Running) this.driver.backup.run(['stop', old.Id], { discardOutput: true })
    const stopped = this.guard()[scheduler]
    ensure(stopped?.Id === old.Id && stopped.State.Status === 'exited' && !stopped.State.Running, 'SCHEDULER_REPAIR_STOP_FAILED')
    this.driver.backup.run(['rm', stopped.Id], { discardOutput: true })
  }
  hasPostgresRepair() {
    return postgresSteps.some(name => fs.lstatSync(join(this.directory, name + '.json'), { throwIfNoEntry: false }))
  }
  checkPostgresRepair(configuration, repair) {
    const [intent, configured, stopped, verified] = postgresSteps
    const [before, ready, down, done] = postgresSteps.map(name => {
      const path = join(this.directory, name + '.json')
      if (!fs.lstatSync(path, { throwIfNoEntry: false })) return null
      const value = readJson(path)
      ensure(value && typeof value === 'object', 'POSTGRES_REPAIR_CONFLICT')
      return value
    })
    const source = this.plan.source.postgres, db = this.driver.backup
    const migration = this.read('migration-completed')
    ensure(source.running && source.id === db.config.postgres_container && this.plan.search && migration &&
      configuration.postgresCredentials?.source.mode === 'legacy' && configuration.postgresCredentials.target.mode === 'prepared' &&
      isDeepStrictEqual(configuration.services.postgres.command, ['postgres', '-c', 'max_prepared_transactions=1']) &&
      !this.read('create-intent-postgres') && !this.read('created-postgres'), 'POSTGRES_REPAIR_NOT_APPLICABLE')
    const binding = jsonHash([this.plan, migration])
    ensure((!before || before.binding === binding) && (!ready || (before && ready.intent === jsonHash(before))) &&
      (!down || (ready && down.configured === jsonHash(ready))) && (!done || (down && done.stopped === jsonHash(down))),
    'POSTGRES_REPAIR_CONFLICT')
    ensure(repair || done, 'POSTGRES_REPAIR_REQUIRED')
    if (repair) ensure(!this.read('catalog-projected') && this.read('created-catalog-worker') &&
      [...applicationServices, 'catalog-worker'].every(name => !this.read('start-intent-' + name)), 'POSTGRES_REPAIR_NOT_APPLICABLE')

    // While repairing, guard still checks every other descriptor, network and receipt.
    // Accept a stopped container only after configuration, a new start only after a clean stop.
    const inspect = () => {
      const item = db.inspect(source.id)
      const started = item.State.StartedAt
      if (done) ensure(done.started_at === started, 'POSTGRES_REPAIR_CONFLICT')
      if (!item.State.Running) {
        ensure(repair && this.read(configured) && !done && started === source.started_at &&
          item.State.Status === 'exited' && item.State.ExitCode === 0, 'POSTGRES_REPAIR_CONFLICT')
      } else if (started !== source.started_at) {
        const stop = this.read(stopped)
        ensure(stop && Date.parse(started) >= Date.parse(stop.finished_at) &&
          Date.parse(stop.finished_at) >= Date.parse(source.started_at), 'POSTGRES_REPAIR_CONFLICT')
      }
      const expected = { ...source, running: item.State.Running, started_at: started }
      ensure(isDeepStrictEqual(descriptor(item), expected), 'SOURCE_CONTAINER_CHANGED')
      this.postgresSource = expected
      const services = this.guard()
      if (repair) ensure([...applicationServices, 'catalog-worker'].every(name => !services[name]?.State.Running),
        'POSTGRES_REPAIR_NOT_APPLICABLE')
      this.migrationCompleted()
      return item
    }
    const projection = this.read('catalog-projection-intent')
    if (projection) ensure(!repair && done && projection.operation_id === this.plan.operation_id, 'POSTGRES_REPAIR_CONFLICT')
    const evidence = () => {
      const { active, configured: setting, paused, busy, catalog, products, ...database } = this.driver.postgresEvidence()
      ensure(database.cluster && database.database && database.migrations && database.roles?.security_sha256 &&
        (projection || (paused && !busy && catalog && products)), 'POSTGRES_REPAIR_DATABASE_CHANGED')
      const record = { binding, database: jsonHash(database), catalog: jsonHash([catalog, products]) }
      if (before) ensure(before.database === record.database && (projection || before.catalog === record.catalog),
        'POSTGRES_REPAIR_DATABASE_CHANGED')
      return { active, setting, record }
    }
    let item = inspect()
    if (item.State.Running && item.State.StartedAt === source.started_at) {
      ensure(repair && !down && item.State.Health?.Status === 'healthy', 'POSTGRES_REPAIR_CONFLICT')
      const { active, setting, record } = evidence()
      ensure(active === 0 && (setting === null || (before && setting === '1')), 'POSTGRES_REPAIR_SETTING')
      this.record(intent, record)
      if (setting === null) {
        ensure(!ready, 'POSTGRES_REPAIR_CONFLICT')
        this.driver.configurePreparedTransactions()
      }
      const staged = evidence()
      ensure(staged.active === 0 && staged.setting === '1' && isDeepStrictEqual(staged.record, record), 'POSTGRES_REPAIR_SETTING')
      this.record(configured, { intent: jsonHash(record) })
      inspect()
      db.run(['stop', '--timeout', '-1', source.id])
      item = inspect()
    }
    if (!item.State.Running) {
      ensure(Date.parse(item.State.FinishedAt) >= Date.parse(source.started_at), 'POSTGRES_REPAIR_CONFLICT')
      this.record(stopped, { configured: jsonHash(this.read(configured)), finished_at: item.State.FinishedAt })
      db.run(['start', source.id])
      item = inspect()
    }
    ensure(item.State.Running && item.State.StartedAt !== source.started_at, 'POSTGRES_REPAIR_CONFLICT')
    this.healthy(['postgres'])
    const checked = evidence()
    ensure(checked.active === 1 && checked.setting === '1' &&
      checked.record.database === this.read(intent).database &&
      (projection || checked.record.catalog === this.read(intent).catalog), 'POSTGRES_REPAIR_SETTING')
    this.driver.checkCatalogDatabase(configuration)
    this.guard()
    const receipt = { stopped: jsonHash(this.read(stopped)), started_at: item.State.StartedAt }
    if (done) ensure(isDeepStrictEqual(receipt, done), 'POSTGRES_REPAIR_CONFLICT')
    else this.record(verified, receipt)
  }
  inventory() {
    const ids = this.driver.backup.run(['ps', '-aq', '--no-trunc', '--filter', `label=com.docker.compose.project=${this.plan.project}`]).split(/\s+/).filter(Boolean)
    const services = {}
    for (const item of this.driver.backup.inspectMany(ids)) {
      const labels = item.Config.Labels
      const name = labels['com.docker.compose.service']
      ensure(labels['com.docker.compose.project'] === this.plan.project &&
        ([...applicationServices, ...infrastructureServices, 'catalog-worker', 'minio-init', migrationService].includes(name) ||
          (name === search && (this.plan.search || this.plan.source?.elasticsearch))) && !services[name], 'RELEASE_TOPOLOGY_CHANGED')
      services[name] = item
    }
    return services
  }
  candidate(item, service) {
    const { services } = readJson(join(this.directory, 'compose.json'))
    const config = services[service]
    if (service === search) {
      ensure(item.Config.Labels[label] === this.plan.operation_id && item.Image === config.image, 'SEARCH_CONTAINER_CHANGED')
      checkMount(item, this.plan.search.volume)
      ensure(isDeepStrictEqual(item.Config.Healthcheck?.Test, config.healthcheck.test.map(unescape)), 'SEARCH_HEALTHCHECK_CHANGED')
      const env = containerEnvironment(item)
      for (const [key, value] of Object.entries(config.environment || {})) ensure(env[key] === unescape(value), 'SEARCH_ENV_CHANGED')
      return
    }
    ensure(item.Config.Labels[label] === this.plan.operation_id && item.Image === this.plan.images[service === 'nginx' ? 'nginx' : 'php'], 'RELEASE_CONTAINER_CHANGED')
    ensure((item.Mounts || []).length === 0, 'UNEXPECTED_APPLICATION_MOUNT')
    const env = containerEnvironment(item)
    if (service !== 'nginx') {
      checkApplicationCredentials(env, this.passwords)
      ensure(item.Config.Labels[credentialLabel] === config.labels?.[credentialLabel], 'RELEASE_CREDENTIAL_MODE_CHANGED')
      if (service === migrationService && config.labels?.[credentialLabel]) {
        for (const key of Object.keys(services.php.environment)) {
          ensure(Object.hasOwn(config.environment, key) || !Object.hasOwn(env, key), 'RELEASE_MIGRATION_ENVIRONMENT_CHANGED')
        }
      }
    }
    for (const [key, value] of Object.entries(config.environment || {})) ensure(env[key] === unescape(value), 'RELEASE_ENVIRONMENT_CHANGED')
    if (config.command) ensure(isDeepStrictEqual(item.Config.Cmd, config.command.map(unescape)), 'RELEASE_COMMAND_CHANGED')
    if (config.entrypoint) ensure(isDeepStrictEqual(item.Config.Entrypoint, config.entrypoint.map(unescape)), 'RELEASE_ENTRYPOINT_CHANGED')
    if (this.schedulerRepair && service === scheduler) ensure(item.Config.Labels[repairLabel] === this.schedulerRepair.old_id &&
      isDeepStrictEqual(item.Config.Healthcheck?.Test, correctedProbe), 'SCHEDULER_REPAIR_CONTAINER_CHANGED')
    if (service !== migrationService) ensure(item.Config.Healthcheck?.Test?.[0] !== 'NONE' && item.Config.Healthcheck?.Test?.length, 'MISSING_RELEASE_HEALTHCHECK')
  }
  guard() {
    const services = this.inventory()
    for (const name of new Set([...Object.keys(this.plan.source), 'catalog-worker', migrationService, ...(this.plan.search ? [search] : [])])) {
      const item = services[name], created = this.read('created-' + name), intent = this.read('create-intent-' + name)
      if (name === search && !item && this.read('removed-elasticsearch') && !this.plan.source[search]) continue
      if (name === migrationService && !item && this.committed && this.read('cleanup-intent')) continue
      const repairingScheduler = this.schedulerRepair && name === scheduler
      if (repairingScheduler && item?.Id === this.schedulerRepair.old_id) {
        const original = this.readOriginal('created-' + scheduler)
        const started = this.readOriginal('started-' + scheduler)
        ensure(!created && !intent && isDeepStrictEqual({ ...descriptor(item), started_at: original.started_at, running: original.running }, original) &&
          item.State.StartedAt === started.started_at && (item.State.Running || (item.State.Status === 'exited' && item.State.ExitCode === 0)),
        'SCHEDULER_REPAIR_SOURCE_CHANGED')
      } else if (created) {
        ensure(item && isDeepStrictEqual({ ...descriptor(item), started_at: '', running: false }, { ...created, started_at: '', running: false }), 'RELEASE_CONTAINER_CHANGED')
        if (applicationServices.includes(name) || name === 'catalog-worker' || name === migrationService || name === search) this.candidate(item, name)
      } else if (intent) {
        if (item && item.Id !== this.plan.source[name]?.id) {
          this.candidate(item, name)
          ensure(item.State.Status === 'created', 'UNTRACKED_CONTAINER_START')
        } else if (item) ensure(isDeepStrictEqual(descriptor(item), this.plan.source[name]), 'SOURCE_CONTAINER_CHANGED')
      } else if (this.plan.source[name] && !(repairingScheduler && !item)) {
        const expected = name === 'postgres' && this.postgresSource ? this.postgresSource : this.plan.source[name]
        ensure(item && isDeepStrictEqual(descriptor(item), expected), 'SOURCE_CONTAINER_CHANGED')
      } else ensure(!item, 'UNEXPECTED_MIGRATION_CONTAINER')
      if (!item) continue
      ensure(!item.State.Paused && !item.State.Restarting && !item.State.Dead && !item.State.OOMKilled && (item.RestartCount ?? 0) === 0, 'UNSAFE_RELEASE_CONTAINER')
      const migrationStarted = name === migrationService && this.read('migration-started')
      if (migrationStarted) ensure(item.Id === migrationStarted.id && item.State.StartedAt === migrationStarted.started_at, 'MIGRATION_CONTAINER_RESTARTED')
      const started = this.read('started-' + name)
      if (started) ensure(item.State.Running && item.State.StartedAt === started.started_at && item.Id === started.id, 'RELEASE_CONTAINER_RESTARTED')
      if (created && !this.read('start-intent-' + name)) ensure(item.State.Status === 'created' || (name === 'minio' && isDeepStrictEqual(descriptor(item), this.plan.source.minio)), 'UNTRACKED_CONTAINER_START')
      if (this.read('start-intent-' + name) && name !== migrationService && item.State.Status !== 'created' &&
          !(name === 'minio' && item.State.StartedAt === this.plan.source.minio.started_at && !this.read('started-minio'))) ensure(item.State.Running, 'RELEASE_CONTAINER_EXITED')
      ensure(isDeepStrictEqual(Object.keys(item.NetworkSettings.Networks).sort(), Object.keys(this.plan.networks).sort()), 'RELEASE_NETWORK_CHANGED')
      if (item.State.Running) {
        for (const [network, expected] of Object.entries(this.plan.networks)) ensure(item.NetworkSettings.Networks[network]?.NetworkID === expected, 'RELEASE_NETWORK_CHANGED')
      }
    }
    return services
  }
  create(service) {
    let services = this.guard()
    if (this.read('created-' + service)) return services[service]
    let item = services[service]
    if (this.schedulerRepair && service === scheduler) ensure(item?.Id !== this.schedulerRepair.old_id, 'SCHEDULER_REPAIR_EXPLICIT_RESUME_REQUIRED')
    this.record('create-intent-' + service, { operation_id: this.plan.operation_id, service })
    if (!item || item.Config.Labels[label] !== this.plan.operation_id) {
      this.compose(['create', '--no-build', '--pull', 'never', ...(service === search && !this.plan.volumes?.elasticsearch ? ['--no-recreate'] : []), service])
      services = this.guard(); item = services[service]
    }
    ensure(item?.State.Status === 'created', 'RELEASE_CREATE_FAILED')
    this.candidate(item, service)
    this.record('created-' + service, descriptor(item))
    return item
  }
  start(service) {
    let item = this.guard()[service]
    if (this.read('started-' + service)) return item
    if (service === 'minio' && !this.read('created-' + service)) this.record('created-' + service, descriptor(item))
    this.record('start-intent-' + service, { id: item.Id })
    if (item.State.Status === 'created' || (service === 'minio' && item.State.Status === 'exited' && item.State.StartedAt === this.plan.source.minio.started_at)) {
      ensure(item.State.ExitCode === 0, 'RELEASE_START_UNSAFE')
      this.driver.backup.run(['start', item.Id], { discardOutput: true })
    }
    item = this.driver.backup.inspect(item.Id)
    ensure(item.State.Running, 'RELEASE_START_FAILED')
    this.record('started-' + service, { id: item.Id, started_at: item.State.StartedAt })
    return item
  }
  healthy(names) {
    const deadline = Date.now() + 180000
    while (true) {
      const services = this.guard()
      let ready = true
      for (const name of names) {
        const item = services[name]
        ensure(item?.State.Running && item.State.Health && item.State.Health.Status !== 'unhealthy', 'RELEASE_SERVICE_UNHEALTHY')
        ready &&= item.State.Health.Status === 'healthy'
      }
      if (ready) {
        for (const name of names) if (this.read('start-intent-' + name)) {
          const item = services[name]; this.record('started-' + name, { id: item.Id, started_at: item.State.StartedAt })
        }
        return
      }
      ensure(Date.now() < deadline, 'RELEASE_HEALTH_TIMEOUT')
      Atomics.wait(new Int32Array(new SharedArrayBuffer(4)), 0, 0, 500)
    }
  }
  migrate() {
    this.healthy(['postgres', 'redis', 'rabbitmq'])
    let item = this.create(migrationService)
    this.record('start-intent-' + migrationService, { id: item.Id })
    if (item.State.Status === 'created') this.driver.backup.run(['start', item.Id], { discardOutput: true })
    item = this.guard()[migrationService]
    ensure(['running', 'exited'].includes(item.State.Status), 'RELEASE_MIGRATION_NOT_STARTED')
    this.record('migration-started', { id: item.Id, started_at: item.State.StartedAt })
    const result = this.driver.backup.run(['wait', item.Id], { timeout: 300000 })
    item = this.guard()[migrationService]
    ensure(result === '0' && item.State.Status === 'exited' && item.State.ExitCode === 0, 'RELEASE_MIGRATION_FAILED')
    this.record('migration-completed', descriptor(item))
  }
  initializeMinioApplicationIdentity() {
    const service = readJson(join(this.directory, 'compose.json')).services['minio-init']
    const configuration_sha256 = jsonHash([service.image, service.environment, service.entrypoint])
    const expected = { operation_id: this.plan.operation_id, configuration_sha256 }
    const completed = this.read('minio-identity-completed')
    if (completed) {
      ensure(isDeepStrictEqual(completed, expected), 'MINIO_IDENTITY_RECEIPT_CHANGED')
      return
    }

    const intent = this.read('minio-identity-intent')
    if (intent) ensure(isDeepStrictEqual(intent, expected), 'MINIO_IDENTITY_INTENT_CHANGED')
    else this.record('minio-identity-intent', expected)

    // The one-shot uses only the existing mc image and network. It creates the
    // bucket, converges the dedicated policy, and creates the user if absent.
    // Replaying after interruption is safe and does not touch object data.
    this.compose(['run', '--rm', '--no-deps', 'minio-init'])
    this.record('minio-identity-completed', expected)
  }
  migrationCompleted() {
    const item = this.guard()[migrationService]
    if (!item && this.committed && this.read('cleanup-intent') && this.read('migration-completed')) return
    ensure(this.read('migration-completed') && isDeepStrictEqual(descriptor(item), this.read('migration-completed')) && item.State.ExitCode === 0 && item.State.Status === 'exited', 'RELEASE_MIGRATION_UNCONFIRMED')
  }
  startCatalog() {
    const { services } = readJson(join(this.directory, 'compose.json'))
    if (!services['catalog-worker']) return
    const source = this.plan.source['catalog-worker']
    ensure(!source?.running, 'CATALOG_SOURCE_RUNNING')
    this.create('catalog-worker')
    if (!this.read('catalog-projected')) {
      const inventory = this.guard()
      prepareCatalogAccess(this, services, inventory.elasticsearch)
      // This repair begins with a paused, uninitialized catalog. If cutover
      // committed just before a crash, --recover validates the active generation
      // instead of publishing a second one.
      const args = ['run', '--rm', '--no-deps', 'catalog-maintenance']
      if (this.postgresSource) {
        this.record('catalog-projection-intent', { operation_id: this.plan.operation_id })
        args.push('artisan', 'catalog:search-reindex', '--recover')
      }
      this.compose(args)
      this.guard()
      this.record('catalog-projected', { operation_id: this.plan.operation_id })
    }
    this.start('catalog-worker')
    this.healthy(['catalog-worker'])
  }
  startApplication() {
    this.migrationCompleted()
    this.start('minio'); this.healthy(infrastructureServices)
    if (!this.schedulerRepair) this.initializeMinioApplicationIdentity()
    this.startCatalog()
    this.create('php'); this.start('php'); this.healthy([...infrastructureServices, 'php'])
    this.driver.backup.run(['exec', this.guard().php.Id, 'php', 'artisan', 'migrate:status', '--no-ansi'], { discardOutput: true })
    this.dependencies()
    const ready = [...infrastructureServices, 'php']
    for (const service of ['report-worker', 'outbox-worker', 'report-scheduler']) {
      this.healthy(ready)
      this.create(service); this.start(service); ready.push(service); this.healthy(ready)
    }
    this.healthy([...infrastructureServices, 'php', 'report-worker', 'outbox-worker', 'report-scheduler'])
    this.create('nginx'); this.start('nginx'); this.health()
  }
  dependencies() {
    this.healthy([...infrastructureServices, 'php'])
    this.driver.backup.run(['exec', '-i', this.guard().php.Id, 'php', '-f', '/dev/stdin', '--', '/var/www/app'], {
      input: fileURLToPath(new URL('./release-readiness.php', import.meta.url)), discardOutput: true, timeout: 30000,
    })
  }
  cleanup() {
    ensure(this.committed, 'RELEASE_NOT_COMMITTED')
    const item = this.guard()[migrationService]
    const completed = this.read('migration-completed')
    ensure(completed, 'RELEASE_MIGRATION_UNCONFIRMED')
    this.record('cleanup-intent', { id: completed.id })
    if (item) {
      ensure(item.Id === completed.id && item.State.Status === 'exited' && item.State.ExitCode === 0, 'RELEASE_CLEANUP_UNSAFE')
      this.driver.backup.run(['rm', item.Id], { discardOutput: true })
    }
  }
  health() {
    this.migrationCompleted()
    this.healthy([...infrastructureServices, ...applicationServices, ...(this.guard()['catalog-worker'] ? ['catalog-worker'] : []), ...(this.plan.search || this.plan.source?.elasticsearch ? [search] : [])])
    this.dependencies()
    const services = this.guard()
    // An empty query only exercises SQL. A nonempty query also checks the
    // active alias and reader permissions, even when the catalog is empty.
    for (const query of services['catalog-worker'] ? ['', '?q=pizza'] : ['']) {
      const body = this.driver.backup.run(['exec', services.nginx.Id, 'wget', '-q', '-O', '-',
        '--header=Accept: application/json', 'http://127.0.0.1/api/products' + query], { timeout: 30000 })
      ensure(Array.isArray(JSON.parse(body).data), 'RELEASE_API_UNHEALTHY')
    }
    this.guard()
  }
}
