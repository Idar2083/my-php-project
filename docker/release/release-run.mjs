import { provisionBootstrapDatabase } from './postgresql-provision.mjs'
import { addCatalogServices, freezeSearch, startSearch } from './search-infrastructure.mjs'
import fs from 'node:fs'
import { join, resolve } from 'node:path'
import { pathToFileURL } from 'node:url'
import { isDeepStrictEqual } from 'node:util'
import { advance, assertOperationLock, assertNoRecovery, checkBackupCandidate, checkCandidate, checkCredentialSource, checkReleaseSource, credentialModel, identity, persist, readState } from './state.mjs'
import { config, verifyBackup } from './backup.mjs'
import { ensure, readJson } from './backup-format.mjs'
import { backupRelease, configurationHash, jsonHash, privateDirectory, savePlan } from './coordinator.mjs'
import { validate as validateManifest } from './manifest.mjs'
import { atReleaseStage, DockerCoordinator } from './coordinator-docker.mjs'
import { applicationServices, infrastructureServices, descriptor, ReleaseRuntime } from './release-runtime.mjs'

const offsets = { backup_ready: 0, migrating: 1, migrated: 2, starting: 3, verified: 4 }
const postCommitStage = 'post-commit-finalization'
const postCommitDiagnostic = `Production release failed [coordinator] stage=${postCommitStage}`
const schedulerRepairTarget = {
  pipeline_id: '3128498011',
  git_sha: 'c6f00d3ddd5c07e6a1cfbddae0e13eaf7c1d347c',
}

function assertSchedulerRepairTarget(manifest, state, plan) {
  const matchesTarget = value => value?.pipeline_id === schedulerRepairTarget.pipeline_id &&
    value.git_sha === schedulerRepairTarget.git_sha && value.deployment_config?.git_sha === schedulerRepairTarget.git_sha
  const operation = state.operation?.manifest ?? state.current
  ensure(matchesTarget(manifest) && matchesTarget(operation) && identity(operation) === identity(manifest), 'SCHEDULER_REPAIR_NOT_APPLICABLE')
  if (plan) ensure(matchesTarget(plan.initial_state?.operation?.manifest) &&
    identity(plan.initial_state.operation.manifest) === identity(manifest), 'SCHEDULER_REPAIR_NOT_APPLICABLE')
}

// restore-release passes the configuration of the retained source release.
export function checkDatabase(configuration, inventory) {
  checkCredentialSource(configuration, inventory, configuration.postgresCredentials?.target)
}

export function deploymentModel(configuration, source, images, operation) {
  const model = credentialModel(configuration)
  for (const [name, service] of Object.entries(model.services)) {
    delete service.depends_on
    delete service.build
    service.pull_policy = 'never'
    if (applicationServices.includes(name)) {
      service.image = images[name === 'nginx' ? 'nginx' : 'php']
      service.labels = { ...service.labels, 'pizza.release-operation': operation }
      ensure(service.healthcheck && !service.healthcheck.disable && service.healthcheck.test?.[0] !== 'NONE', 'MISSING_RELEASE_HEALTHCHECK')
    } else if (source[name]) service.image = source[name].image
  }
  model.services['release-migration'] = { ...structuredClone(model.services.php),
    // Use a shared lock that exists before the first database migration;
    // preserve the application's cache store (including JWT blacklist data).
    environment: { ...model.services.php.environment, CACHE_STORE: 'redis' },
    container_name: 'pizza-release-migrate-' + jsonHash([configuration.name, operation]), entrypoint: ['php'],
    command: ['artisan', 'migrate', '--force', '--isolated=75', '--no-ansi'], restart: 'no', healthcheck: { disable: true } }
  const target = configuration.postgresCredentials?.target
  if (target && target.mode !== 'legacy') {
    // Artisan needs the database and the shared Redis migration lock. Keep the
    // application's signing, storage, payment and broker secrets out of this task.
    const migration = model.services['release-migration']
    const env = Object.fromEntries(Object.entries(migration.environment).filter(([key]) =>
      /^(?:APP_(?:NAME|ENV|DEBUG)|LOG_CHANNEL|CACHE_(?:STORE|PREFIX)|DB_(?:CONNECTION|HOST|PORT|DATABASE|CHARSET|SSLMODE))$/.test(key) || key.startsWith('REDIS_')))
    env.DB_USERNAME = 'pizza_migrator'
    // This frozen model is interpolated by Compose once more.
    env.DB_PASSWORD = target.migrator_password.replaceAll('$', () => '$$')
    migration.environment = env
    addCatalogServices(model, target)
  }
  ensure(!source['catalog-worker'] || model.services['catalog-worker'], 'CATALOG_WORKER_REMOVAL_UNSUPPORTED')
  return model
}

export function continueRelease(directory, manifest, bundle, runtime, backupRoot, driver, repair = false) {
  const repairScheduler = repair === true || repair === 'repair-scheduler-healthcheck'
  const repairPostgres = repair === 'repair-postgres'
  assertOperationLock(directory)
  privateDirectory(directory); privateDirectory(backupRoot)
  let state = readState(directory)
  assertNoRecovery(directory, manifest)
  checkCandidate(state, manifest)
  if (repairScheduler) assertSchedulerRepairTarget(manifest, state)
  const committed = !state.operation && state.current && identity(state.current) === identity(manifest)
  ensure(committed || (state.operation && offsets[state.operation.phase] !== undefined), 'RELEASE_REQUIRES_BACKUP_READY')
  const revision = committed ? state.revision - 5 : state.revision - offsets[state.operation.phase]
  const folder = join(directory, `launch-${identity(manifest)}-${revision}`)
  const planFile = join(folder, 'plan.json')
  if (repairPostgres) ensure(state.operation?.phase === 'starting' && fs.existsSync(planFile), 'POSTGRES_REPAIR_NOT_APPLICABLE')
  if (repairScheduler) ensure(fs.existsSync(planFile) &&
    (state.operation?.phase === 'starting' || state.operation?.phase === 'verified' || committed), 'SCHEDULER_REPAIR_NOT_APPLICABLE')
  const configuration = driver.check(state, manifest, bundle, runtime)
  const binding = configurationHash(configuration, driver.backup.config, backupRoot)
  if (state.operation?.configuration_sha256) ensure(state.operation.configuration_sha256 === binding, 'RELEASE_CONFIG_CHANGED')
  driver.images(manifest)
  if (!fs.existsSync(planFile)) {
    ensure(state.operation?.phase === 'backup_ready', 'RELEASE_PLAN_MISSING')
    const verified = backupRelease(directory, manifest, bundle, runtime, backupRoot, driver)
    ensure(verified.state.operation?.phase === 'backup_ready', 'RELEASE_REQUIRES_BACKUP_READY')
    const quiesce = readJson(join(directory, `quiesce-${identity(manifest)}-${revision - 3}.json`))
    ensure(quiesce.configuration_sha256 === binding, 'RELEASE_CONFIG_CHANGED')
    const inventory = new ReleaseRuntime(driver, folder, { project: state.project, search: quiesce.search }).inventory()
    ensure(!inventory['release-migration'], 'UNEXPECTED_MIGRATION_CONTAINER')
    for (const name of [...applicationServices, ...infrastructureServices]) ensure(inventory[name], 'RELEASE_SERVICE_MISSING')
    const source = Object.fromEntries(Object.entries(inventory).map(([name, item]) => [name, descriptor(item)]))
    const images = { php: driver.image(manifest.images.php), nginx: driver.image(manifest.images.nginx) }
    const networks = Object.fromEntries(Object.entries(inventory.postgres.NetworkSettings.Networks).map(([name, value]) => [name, value.NetworkID]))
    ensure(Object.keys(networks).length > 0 && Object.values(networks).every(Boolean), 'RELEASE_NETWORK_MISSING')
    checkReleaseSource(configuration, inventory, state, manifest)
    const model = deploymentModel(configuration, source, images, identity(manifest))
    if (quiesce.search) freezeSearch(model, quiesce.search)
    if (!fs.existsSync(folder)) fs.mkdirSync(folder, { mode: 0o700 })
    privateDirectory(folder)
    if (fs.existsSync(join(folder, 'compose.json'))) ensure(isDeepStrictEqual(readJson(join(folder, 'compose.json')), model), 'RELEASE_CONFIG_CHANGED')
    else savePlan(join(folder, 'compose.json'), folder, model)
    savePlan(planFile, folder, { schema_version: 1, project: state.project, operation_id: identity(manifest), initial_state: state,
      backup_path: verified.backupPath, source, images, networks, bundle, ...(quiesce.search && { search: quiesce.search }),
      configuration_sha256: binding, compose_sha256: jsonHash(model) })
  }
  privateDirectory(folder)
  const plan = readJson(planFile)
  if (repairScheduler) assertSchedulerRepairTarget(manifest, state, plan)
  ensure(plan.schema_version === 1 && plan.project === state.project && plan.operation_id === identity(manifest) &&
    plan.initial_state.operation.phase === 'backup_ready' && plan.initial_state.revision === revision &&
    (committed ? isDeepStrictEqual(state.previous, plan.initial_state.current) : (isDeepStrictEqual(state.current, plan.initial_state.current) && isDeepStrictEqual(state.previous, plan.initial_state.previous))), 'RELEASE_PLAN_CONFLICT')
  checkBackupCandidate(plan.initial_state, manifest, verifyBackup(plan.backup_path, driver.backup))
  const launch = new ReleaseRuntime(driver, folder, plan, configuration)
  launch.committed = committed
  launch.loadSchedulerRepair()
  if (repairScheduler && state.operation?.phase !== 'starting') ensure(launch.schedulerRepair, 'SCHEDULER_REPAIR_NOT_APPLICABLE')
  const guard = launch.guard.bind(launch)
  launch.guard = () => {
    ensure(configurationHash(driver.check(state, manifest, bundle, runtime), driver.backup.config, backupRoot) === plan.configuration_sha256, 'RELEASE_CONFIG_CHANGED')
    ensure(jsonHash(readJson(join(folder, 'compose.json'))) === plan.compose_sha256, 'RELEASE_CONFIG_CHANGED')
    return guard()
  }
  const transition = phase => {
    launch.guard()
    const next = advance(state, manifest, phase)
    persist(directory, state, next, phase === 'migrating' ? { backup: plan.backup_path } : {})
    state = next
  }
  if (repairPostgres || launch.hasPostgresRepair()) {
    let expected = plan.initial_state
    for (const phase of ['migrating', 'migrated', 'starting', 'verified', 'committed']) {
      if (expected.revision === state.revision) break
      expected = advance(expected, manifest, phase)
    }
    ensure(isDeepStrictEqual(expected, state) && plan.bundle === bundle && binding === plan.configuration_sha256 &&
      plan.initial_state.operation.configuration_sha256 === binding && !launch.schedulerRepair, 'RELEASE_PLAN_CONFLICT')
    const guarded = launch.guard
    launch.guard = () => {
      ensure(isDeepStrictEqual(readState(directory), state) && isDeepStrictEqual(readJson(planFile), plan), 'RELEASE_PLAN_CONFLICT')
      return guarded()
    }
    launch.checkPostgresRepair(configuration, repairPostgres)
    if (repairPostgres) return state
  }
  if (repairScheduler && state.operation?.phase === 'starting') launch.repairSchedulerHealthcheck()
  launch.guard()
  if (!committed) {
    if (state.operation.phase === 'backup_ready') {
      startSearch(launch)
      transition('migrating')
    }
    if (state.operation.phase === 'migrating') { launch.migrate(); transition('migrated') }
    if (state.operation.phase === 'migrated') {
      launch.migrationCompleted()
      if (!state.current && configuration.services.elasticsearch) {
        provisionBootstrapDatabase(driver.backup, configuration.postgresCredentials?.target, 'verify')
      }
      transition('starting')
    }
    if (state.operation.phase === 'starting') { launch.startApplication(); transition('verified') }
    launch.health()
    transition('committed')
    launch.committed = true
  } else launch.health()
  atReleaseStage(postCommitStage, () => {
    launch.cleanup()
    launch.record('release-succeeded', { event: 'release_succeeded', project: state.project, release_id: identity(manifest), revision: state.revision })
  })
  return state
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
  try {
    const [command, directory, manifestPath, bundle, runtime, settingsPath, backupRoot, ...extra] = process.argv.slice(2)
    ensure(['continue', 'repair-scheduler-healthcheck', 'repair-postgres'].includes(command) && backupRoot && !extra.length)
    const manifest = validateManifest(readJson(manifestPath))
    const driver = new DockerCoordinator(config(readJson(settingsPath)))
    continueRelease(resolve(directory), manifest, resolve(bundle), resolve(runtime), resolve(backupRoot), driver, command)
    console.log(JSON.stringify({ event: command === 'repair-postgres' ? 'postgres_repair_verified' : 'release_succeeded', release_id: identity(manifest) }))
  } catch (error) {
    const repairErrors = ['POSTGRES_REPAIR_NOT_APPLICABLE', 'POSTGRES_REPAIR_CONFLICT', 'POSTGRES_REPAIR_REQUIRED',
      'POSTGRES_REPAIR_DATABASE_CHANGED', 'POSTGRES_REPAIR_SETTING', 'CATALOG_POSTGRES_UNVERIFIED',
      'SCHEDULER_REPAIR_NOT_APPLICABLE', 'SCHEDULER_REPAIR_INGRESS_ACTIVE',
      'SCHEDULER_REPAIR_INTENT_CHANGED', 'SCHEDULER_REPAIR_SOURCE_CHANGED', 'SCHEDULER_REPAIR_STOP_FAILED',
      'SCHEDULER_REPAIR_MODEL_CHANGED', 'SCHEDULER_REPAIR_CONTAINER_CHANGED', 'SCHEDULER_REPAIR_EXPLICIT_RESUME_REQUIRED']
    if (repairErrors.includes(error?.message)) process.stderr.write(error.message + '\n')
    if (error?.message === postCommitDiagnostic) process.stderr.write(postCommitDiagnostic + '\n')
    process.stderr.write('Release continuation failed: verify phase, operation journal, configuration, images and service status.\n')
    process.exitCode = 1
  }
}
