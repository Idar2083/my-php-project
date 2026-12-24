import fs from 'node:fs'
import { createHash } from 'node:crypto'
import { spawnSync } from 'node:child_process'
import { join, resolve } from 'node:path'
import { isDeepStrictEqual } from 'node:util'
import { pathToFileURL } from 'node:url'
import { validate as validateManifest } from './manifest.mjs'
import { readJson, savePlan, verifyFiles, verifyPreflight } from './backup-format.mjs'

const phases = ['prepared', 'images_ready', 'quiescing', 'quiesced', 'backup_ready', 'migrating', 'migrated', 'starting', 'verified', 'committed']
const phpServices = ['php', 'report-worker', 'outbox-worker', 'report-scheduler']
function requireCondition(condition) {
  if (!condition) throw new Error('Invalid release state or operation')
}
function fields(value, names) {
  requireCondition(value && typeof value === 'object' && !Array.isArray(value) &&
    Object.keys(value).sort().join(',') === [...names].sort().join(','))
}

export function identity(manifest) {
  validateManifest(manifest)
  return createHash('sha256').update(JSON.stringify([
    manifest.schema_version, manifest.git_sha, manifest.pipeline_id,
    manifest.deployment_config.version, manifest.deployment_config.git_sha,
    manifest.images.php, manifest.images.nginx,
  ])).digest('hex')
}

export function validateState(state) {
  fields(state, ['schema_version', 'project', 'revision', 'current', 'previous', 'operation', ...(Object.hasOwn(state, 'data') ? ['data'] : [])])
  if (Object.hasOwn(state, 'data')) {
    requireCondition(state.current !== null)
    fields(state.data, ['postgres', 'minio', ...(Object.hasOwn(state.data, 'elasticsearch') ? ['elasticsearch'] : [])])
    for (const volume of Object.values(state.data)) requireCondition(typeof volume === 'string' && /^[a-z0-9][a-z0-9_-]{1,200}$/.test(volume))
  }
  requireCondition(state.schema_version === 1 && typeof state.project === 'string' &&
    /^[a-z0-9][a-z0-9_-]*$/.test(state.project) && state.project.trim() === state.project &&
    Number.isSafeInteger(state.revision) && state.revision >= 0)
  for (const manifest of [state.current, state.previous]) if (manifest !== null) validateManifest(manifest)
  requireCondition(state.previous === null || state.current !== null)
  if (state.operation !== null) {
    const bound = Object.hasOwn(state.operation, 'configuration_sha256')
    fields(state.operation, ['manifest', 'phase', ...(bound ? ['configuration_sha256'] : [])])
    if (bound) requireCondition(typeof state.operation.configuration_sha256 === 'string' && /^[a-f0-9]{64}$/.test(state.operation.configuration_sha256))
    validateManifest(state.operation.manifest)
    requireCondition([...phases.slice(0, -1), 'rolling_back', 'recovery_required'].includes(state.operation.phase))
  }
  const releases = [state.current, state.previous, state.operation?.manifest].filter(Boolean)
  for (let i = 0; i < releases.length; i++) for (let j = i + 1; j < releases.length; j++) {
    requireCondition(releases[i].pipeline_id !== releases[j].pipeline_id)
    requireCondition(identity(releases[i]) !== identity(releases[j]))
  }
  if (state.revision === 0) requireCondition(releases.length === 0)
  return state
}

export function initialState(project) {
  return validateState({ schema_version: 1, project, revision: 0, current: null, previous: null, operation: null })
}

export function checkCandidate(state, manifest) {
  validateState(state)
  const id = identity(manifest)
  for (const stored of [state.current, state.previous, state.operation?.manifest].filter(Boolean)) {
    if (stored.pipeline_id === manifest.pipeline_id) requireCondition(identity(stored) === id)
  }
  if (state.operation) requireCondition(identity(state.operation.manifest) === id)
}

export function begin(state, manifest, configurationHash) {
  checkCandidate(state, manifest)
  if (state.operation || (state.current && identity(state.current) === identity(manifest))) return structuredClone(state)
  // A normal release cannot silently select a previous manifest; recovery is explicit.
  requireCondition(!state.previous || identity(state.previous) !== identity(manifest))
  return validateState({ ...structuredClone(state), revision: state.revision + 1,
    operation: { manifest: structuredClone(manifest), phase: 'prepared',
      ...(configurationHash === undefined ? {} : { configuration_sha256: configurationHash }) } })
}

export function advance(state, manifest, phase) {
  checkCandidate(state, manifest)
  requireCondition(state.operation !== null && phases.includes(state.operation.phase))
  requireCondition(phases[phases.indexOf(state.operation.phase) + 1] === phase)
  const next = structuredClone(state)
  next.revision++
  if (phase === 'committed') {
    next.previous = next.current
    next.current = next.operation.manifest
    next.operation = null
  } else next.operation.phase = phase
  return validateState(next)
}

// Recovery never changes current/previous or runs reverse migrations.
export function recoveryTransition(state, phase, data) {
  validateState(state)
  requireCondition(state.operation)
  const from = state.operation.phase
  requireCondition((phase === 'rolling_back' && from === 'backup_ready') ||
    (phase === 'recovery_required' && ['migrating', 'migrated', 'starting', 'verified'].includes(from)) ||
    (phase === 'rollback_complete' && from === 'rolling_back') ||
    (phase === 'recovery_complete' && from === 'recovery_required'))
  const next = structuredClone(state)
  next.revision++
  if (['rollback_complete', 'recovery_complete'].includes(phase)) next.operation = null
  else next.operation.phase = phase
  if (phase === 'recovery_complete') {
    requireCondition(state.current && data)
    next.data = structuredClone(data)
  }
  return validateState(next)
}

export function assertNoRecovery(directory, manifest) {
  requireCondition(fs.lstatSync(join(directory, `recovery-${identity(manifest)}`), { throwIfNoEntry: false }) === undefined)
}

function preparedCancellation(state) {
  validateState(state)
  requireCondition(state.current && state.operation?.phase === 'prepared')
  const next = validateState({ ...state, revision: state.revision + 1, operation: null })
  return { next, receipt: {
    event: 'prepared_cancelled', operation_id: identity(state.operation.manifest),
    revision: state.revision, completed_state_sha256: stateChecksum(next),
  } }
}

function stateChecksum(state) {
  return createHash('sha256').update(JSON.stringify(state)).digest('hex')
}

const operationIdPattern = /^[a-f0-9]{64}$/

function readCancellation(path, id) {
  const receipt = readJson(path)
  fields(receipt, ['event', 'operation_id', 'revision', 'completed_state_sha256'])
  requireCondition(receipt.event === 'prepared_cancelled' && receipt.operation_id === id &&
    Number.isSafeInteger(receipt.revision) && receipt.revision > 0 &&
    typeof receipt.completed_state_sha256 === 'string' && operationIdPattern.test(receipt.completed_state_sha256))
  return receipt
}

function checkJournal(path, kind, id, revision, activeId, currentId, state) {
  const stat = fs.lstatSync(path)
  requireCondition(id !== activeId)
  if (kind === 'quiesce') {
    const plan = readJson(path)
    requireCondition(plan.operation_id === id && plan.state_revision === revision && plan.project === state.project)
    return
  }
  if (kind === 'recovery' && stat.isFile()) {
    readCancellation(path, id)
    return
  }

  requireCondition(stat.isDirectory())
  const planPath = join(path, 'plan.json')
  const plan = fs.lstatSync(planPath, { throwIfNoEntry: false }) && readJson(planPath)
  const rollbackPath = join(path, 'rollback-succeeded.json')
  const rollback = kind === 'recovery' && fs.lstatSync(rollbackPath, { throwIfNoEntry: false }) && readJson(rollbackPath)
  requireCondition(plan || rollback)
  const initial = plan && validateState(plan.initial_state)
  if (plan) {
    requireCondition(plan.operation_id === id && plan.project === state.project &&
      initial.project === state.project && identity(initial.operation.manifest) === id)
    if (kind === 'launch') requireCondition(initial.revision === revision)
    if (kind === 'recovery') {
      const backup = validateState(plan.backup_state)
      requireCondition(backup.project === state.project && backup.operation?.phase === 'backup_ready' &&
        identity(backup.operation.manifest) === id && isDeepStrictEqual(backup.current, initial.current))
    }
  }
  const restoredId = initial?.current ? identity(initial.current) : rollback?.release_id
  if (rollback) requireCondition(rollback.event === 'rollback_succeeded' && rollback.failed_release_id === id &&
    typeof rollback.release_id === 'string' && rollback.release_id.length === 64 &&
    operationIdPattern.test(rollback.release_id) && rollback.release_id !== id &&
    Number.isSafeInteger(rollback.revision) && rollback.revision > 0 && rollback.revision < state.revision &&
    (rollback.revision !== state.revision - 1 || rollback.release_id === currentId))

  const inspect = (directory, restoreRevision, attemptId) => {
    for (const name of fs.readdirSync(directory)) {
      const entry = join(directory, name)
      const entryStat = fs.lstatSync(entry)
      if (entryStat.isDirectory()) {
        // Unpublished temporary files cannot authorize a release transition.
        if (name.startsWith('.quiesce-')) continue
        if (kind === 'recovery' && directory === path && name === 'restore') {
          const restore = readJson(join(entry, 'plan.json'))
          const before = validateState(restore.initial_state)
          requireCondition(identity(before.operation.manifest) === id && identity(before.current) === restoredId)
          inspect(entry, before.revision)
        } else {
          const attempt = /^launch-([1-9][0-9]*)$/.exec(name)
          inspect(entry, restoreRevision, attempt && restoreRevision !== undefined
            ? stateChecksum([id, restoreRevision, Number(attempt[1])]) : undefined)
        }
        continue
      }
      requireCondition(entryStat.isFile() && name.endsWith('.json'))
      const record = readJson(entry)
      requireCondition(record && typeof record === 'object' && !Array.isArray(record))
      if (Object.hasOwn(record, 'operation_id')) {
        requireCondition(record.operation_id !== activeId &&
          record.operation_id === (attemptId && name.startsWith('create-intent-') ? attemptId : id))
      }
      if (Object.hasOwn(record, 'failed_release_id')) requireCondition(record.failed_release_id === id)
      if (Object.hasOwn(record, 'release_id')) {
        requireCondition(operationIdPattern.test(record.release_id) && record.release_id !== activeId &&
          record.release_id === (kind === 'launch' ? id : restoredId))
      }
    }
  }
  inspect(path)
}

export function cancelPrepared(directory, manifest, revision) {
  assertOperationLock(directory)
  const stat = fs.lstatSync(directory)
  requireCondition(stat.isDirectory() && stat.uid === process.getuid() && (stat.mode & 0o077) === 0)
  const state = readState(directory)
  const id = identity(manifest)
  const receiptPath = join(directory, 'recovery-' + id)
  const entry = fs.lstatSync(receiptPath, { throwIfNoEntry: false })
  const receipt = entry?.isFile() ? readCancellation(receiptPath, id) : null
  requireCondition(Number.isSafeInteger(revision) && revision > 0 && state.current)
  if (receipt && state.operation === null) {
    requireCondition(receipt.revision === revision && state.revision === revision + 1 &&
      receipt.completed_state_sha256 === stateChecksum(state))
    syncStateDirectory(directory)
    return state
  }
  requireCondition(state.revision === revision && state.operation?.phase === 'prepared')
  checkCandidate(state, manifest)
  const activeId = identity(state.operation.manifest)
  const currentId = identity(state.current)
  for (const name of fs.readdirSync(directory)) {
    const kind = /^(quiesce|launch|recovery)-/.exec(name)?.[1]
    if (!kind) continue
    const journal = /^(?:quiesce|launch|recovery)-([a-f0-9]{64})(?:-([0-9]+))?(\.json)?$/.exec(name)
    requireCondition(journal)
    const [, journalId, revisionText, extension] = journal
    requireCondition((kind === 'recovery') === (revisionText === undefined) &&
      (kind === 'quiesce') === (extension === '.json'))
    if (kind === 'recovery' && journalId === activeId && receipt) continue
    checkJournal(join(directory, name), kind, journalId, Number(revisionText), activeId, currentId, state)
  }
  const cancellation = preparedCancellation(state)
  if (receipt) requireCondition(isDeepStrictEqual(receipt, cancellation.receipt))
  else savePlan(receiptPath, directory, cancellation.receipt)
  persistState(directory, state, cancellation.next, {}, true)
  return cancellation.next
}

export function readState(directory) {
  const file = join(directory, 'state.json')
  requireCondition(fs.lstatSync(file).isFile())
  return validateState(JSON.parse(fs.readFileSync(file, 'utf8')))
}

export function checkBackupCandidate(state, manifest, backup) {
  checkCandidate(state, manifest)
  requireCondition(state.operation !== null)
  const offset = { quiesced: 0, backup_ready: 1, migrating: 2 }[state.operation.phase]
  requireCondition(offset !== undefined)
  const source = state.current ?? state.operation.manifest
  requireCondition(backup.project === state.project && backup.release_id === identity(source) &&
    backup.git_sha === source.git_sha && backup.operation_id === identity(manifest) &&
    backup.state_revision === state.revision - offset)
}

export function assertOperationLock(directory) {
  // FD 9 must refer to this directory. flock locks the inherited open-file
  // description, so the lock remains held by the caller after this child exits.
  const descriptor = fs.fstatSync(9)
  const target = fs.statSync(directory)
  requireCondition(descriptor.isDirectory() && descriptor.dev === target.dev && descriptor.ino === target.ino)
  const stdio = Array(10).fill('ignore')
  stdio[9] = 9
  requireCondition(spawnSync('flock', ['-n', '-x', '9'], { stdio }).status === 0)
}

function syncStateDirectory(directory) {
  const fd = fs.openSync(directory, 'r')
  try { fs.fsyncSync(fd) } finally { fs.closeSync(fd) }
}

export function persist(directory, expected, next, evidence = {}) {
  return persistState(directory, expected, next, evidence, false)
}

function persistState(directory, expected, next, evidence, preparedCancellationChecked) {
  assertOperationLock(directory)
  validateState(next)
  const file = join(directory, 'state.json')
  if (expected === null) {
    requireCondition(isDeepStrictEqual(next, initialState(next.project)))
  } else {
    validateState(expected)
    requireCondition(isDeepStrictEqual(readState(directory), expected))
    requireCondition(next.project === expected.project)
    // Only an exact no-op is allowed, after verifying the locked on-disk state.
    // Equality includes the full operation manifest, current/previous and revision.
    if (isDeepStrictEqual(expected, next)) return
    const recovering = ['rolling_back', 'recovery_required'].includes(next.operation?.phase) ||
      (['rolling_back', 'recovery_required'].includes(expected.operation?.phase) && next.operation === null)
    const cancelling = expected.operation?.phase === 'prepared' && next.operation === null
    let allowed
    if (cancelling) {
      requireCondition(preparedCancellationChecked)
      const cancellation = preparedCancellation(expected)
      const receipt = join(directory, 'recovery-' + cancellation.receipt.operation_id)
      requireCondition(isDeepStrictEqual(readJson(receipt), cancellation.receipt))
      // A retry may find a receipt linked by a process that died before fsync.
      syncStateDirectory(directory)
      allowed = cancellation.next
    } else if (recovering) {
      allowed = recoveryTransition(expected, next.operation?.phase ?? (expected.operation.phase === 'recovery_required' ? 'recovery_complete' : 'rollback_complete'), next.data)
    } else if (expected.operation) {
      if (expected.operation.phase === 'prepared') assertNoRecovery(directory, expected.operation.manifest)
      allowed = advance(expected, expected.operation.manifest, phases[phases.indexOf(expected.operation.phase) + 1])
    } else if (next.operation) {
      assertNoRecovery(directory, next.operation.manifest)
      allowed = begin(expected, next.operation.manifest, evidence.configuration_sha256)
    } else allowed = expected
    if (recovering) {
      requireCondition(evidence.recovery)
      const plan = JSON.parse(fs.readFileSync(evidence.recovery, 'utf8'))
      const initial = validateState(plan.initial_state), backupState = validateState(plan.backup_state)
      requireCondition(initial.operation && initial.project === backupState.project && backupState.operation?.phase === 'backup_ready' &&
        identity(initial.operation.manifest) === identity(backupState.operation.manifest) &&
        isDeepStrictEqual(initial.data, backupState.data) &&
        isDeepStrictEqual(initial.current, backupState.current) && isDeepStrictEqual(initial.previous, backupState.previous) &&
        initial.revision - backupState.revision === ({ backup_ready: 0, migrating: 1, migrated: 2, starting: 3, verified: 4 }[initial.operation.phase]))
      const expectedFromPlan = ['rolling_back', 'recovery_required'].includes(expected.operation.phase)
        ? recoveryTransition(initial, expected.operation.phase) : initial
      requireCondition(isDeepStrictEqual(expected, expectedFromPlan))
      checkBackupCandidate(backupState, initial.operation.manifest, verifyFiles(plan.backup_path))
      if (expected.operation.phase === 'recovery_required' && next.operation === null) {
        requireCondition(evidence.restored)
        const receipt = JSON.parse(fs.readFileSync(evidence.restored, 'utf8'))
        requireCondition(receipt.event === 'recovery_verified' && receipt.project === expected.project &&
          receipt.operation_id === identity(expected.operation.manifest) && receipt.release_id === identity(expected.current) &&
          receipt.revision === expected.revision && receipt.backup_path === plan.backup_path && isDeepStrictEqual(receipt.volumes, next.data))
      }
    }
    requireCondition(isDeepStrictEqual(next, allowed))
    if (next.operation?.phase === 'quiescing') {
      verifyPreflight(evidence.preflight, expected.project, identity(expected.operation.manifest), expected.revision)
    }
    if (['backup_ready', 'migrating'].includes(next.operation?.phase)) {
      const backup = verifyFiles(evidence.backup)
      checkBackupCandidate(expected, expected.operation.manifest, backup)
    }
  }
  const temporary = fs.mkdtempSync(join(directory, '.state-'))
  try {
    const staged = join(temporary, 'state.json')
    fs.writeFileSync(staged, JSON.stringify(next, null, 2) + '\n', { flag: 'wx', mode: 0o600, flush: true })
    if (expected === null) fs.linkSync(staged, file)
    else fs.renameSync(staged, file)
    syncStateDirectory(directory)
  } finally {
    fs.rmSync(temporary, { recursive: true })
  }
}

export function composeProcessEnvironment(environment, manifest) {
  validateManifest(manifest)
  // CLI discovery/configuration and transport only. Application interpolation
  // comes from the explicit env files, never from the caller's shell.
  const inherited = [
    'PATH', 'HOME', 'XDG_CONFIG_HOME', 'XDG_RUNTIME_DIR',
    'DOCKER_CONFIG', 'DOCKER_CONTEXT', 'DOCKER_HOST', 'DOCKER_API_VERSION',
    'DOCKER_TLS', 'DOCKER_TLS_VERIFY', 'DOCKER_CERT_PATH', 'SSH_AUTH_SOCK',
    'HTTP_PROXY', 'HTTPS_PROXY', 'NO_PROXY', 'http_proxy', 'https_proxy', 'no_proxy',
    'SSL_CERT_FILE', 'SSL_CERT_DIR',
  ]
  const result = Object.fromEntries(inherited.filter(name => Object.hasOwn(environment, name))
    .map(name => [name, environment[name]]))
  return { ...result, COMPOSE_PROFILES: '', PHP_IMAGE: manifest.images.php, NGINX_IMAGE: manifest.images.nginx }
}

// Compose may include interpolated runtime values in stderr. Emit fixed reason codes only.
export function composeFailureReason(result) {
  const stderr = result.stderr ?? ''
  const missing = /\brequired variable (MINIO_APP_USER|MINIO_APP_PASSWORD|ELASTICSEARCH_PASSWORD) is missing a value\b/.exec(stderr)
  if (missing) return `MISSING_${missing[1]}`
  if (/^invalid (?:IP address|hostPort|containerPort|port)(?: format)?:/mi.test(stderr)) return 'COMPOSE_INVALID_PORT_MAPPING'
  if (result.error?.code === 'ETIMEDOUT') return 'COMPOSE_RENDER_TIMEOUT'
  if (result.error?.code === 'ENOENT') return 'COMPOSE_CLI_UNAVAILABLE'
  return 'COMPOSE_RENDER_FAILED'
}

// The companion is private release input. Only its digest (as part of the
// rendered configuration) belongs in operation receipts. Never pass it to Compose.
export const credentialLabel = 'pizza.postgres-credentials'
const modes = ['legacy', 'prepared', 'split']

export function readCredentialContract(runtime, manifest) {
  const path = runtime + '.' + identity(manifest) + '.postgres.json'
  const stat = fs.lstatSync(path, { throwIfNoEntry: false })
  if (!stat) return undefined
  const fd = fs.openSync(path, fs.constants.O_RDONLY | fs.constants.O_NOFOLLOW | fs.constants.O_NONBLOCK)
  try {
    const file = fs.fstatSync(fd)
    requireCondition(file.isFile() && file.uid === process.getuid() && (file.mode & 0o777) === 0o600 && file.size <= 16384)
    return JSON.parse(fs.readFileSync(fd, 'utf8'))
  } catch {
    throw new Error('INVALID_POSTGRES_CREDENTIAL_CONTRACT')
  } finally { fs.closeSync(fd) }
}

function password(value) {
  requireCondition(typeof value === 'string' && value.length > 0 && !/[\r\n\0]/.test(value))
  return value
}

export function renderedEnvironment(service) {
  return Object.fromEntries(Object.entries(service.environment || {}).map(([key, value]) => [key, typeof value === 'string' ? value.replaceAll('$$', '$') : value]))
}

export function containerEnvironment(item) {
  const env = Object.create(null)
  for (const entry of item.Config.Env) {
    const separator = entry.indexOf('=')
    const key = entry.slice(0, separator)
    requireCondition(separator > 0 && !Object.hasOwn(env, key))
    env[key] = entry.slice(separator + 1)
  }
  return env
}

// The ordinary DB_PASSWORD slot is checked against the expected role separately.
export function checkApplicationCredentials(env, passwords = []) {
  const forbidden = /^(?:POSTGRES_|PG(?:USER|PASSWORD|PASSFILE|SERVICE|SERVICEFILE|OPTIONS|HOST|HOSTADDR|DATABASE|PORT)$|DB_URL$|DATABASE_URL$)|(?:^|_)(?:MIGRATOR|MIGRATION|CATALOG_WORKER|DB_ADMIN|DB_RUNTIME|RUNTIME_DB|ADMIN_DB)_/
  for (const [key, value] of Object.entries(env)) {
    requireCondition(!forbidden.test(key) && (key === 'DB_PASSWORD' || !passwords.includes(value)))
  }
}

export function credentialPasswords(config) {
  const contract = config?.postgresCredentials
  if (!contract || contract.target.mode === 'legacy') return []
  return [renderedEnvironment(config.services.postgres).POSTGRES_PASSWORD, contract.source.runtime_password,
    contract.target.runtime_password, contract.target.migrator_password, contract.target.catalog_worker_password].filter(value => value !== undefined)
}

function databaseIdentity(env, pg, mode, runtimePassword, passwords) {
  checkApplicationCredentials(env, passwords)
  requireCondition(env.DB_CONNECTION === 'pgsql' && env.DB_HOST === 'postgres' && String(env.DB_PORT) === '5432' &&
    env.DB_DATABASE === pg.POSTGRES_DB && env.DB_USERNAME === (mode === 'split' ? 'pizza_runtime' : pg.POSTGRES_USER) &&
    env.DB_PASSWORD === (mode === 'split' ? runtimePassword : pg.POSTGRES_PASSWORD))
}

export function checkCredentialContract(contract, pg) {
  requireCondition(password(pg.POSTGRES_DB) && password(pg.POSTGRES_USER) && password(pg.POSTGRES_PASSWORD))
  let mode = 'legacy'
  if (contract !== undefined) {
    fields(contract, ['version', 'source', 'target'])
    requireCondition(contract.version === 1)
    const { source, target } = contract
    const from = modes.indexOf(source?.mode), to = modes.indexOf(target?.mode)
    requireCondition(from >= 0 && to >= from && to <= from + 1)
    fields(source, from === 2 ? ['mode', 'runtime_password'] : ['mode'])
    if (from === 2) password(source.runtime_password)
    fields(target, to === 0 ? ['mode'] : ['mode', 'runtime_password', 'migrator_password', 'catalog_worker_password'])
    mode = target.mode
    if (mode !== 'legacy') {
      requireCondition(!['pizza_runtime', 'pizza_migrator', 'pizza_catalog_worker'].includes(pg.POSTGRES_USER))
      const privatePasswords = [target.runtime_password, target.migrator_password, target.catalog_worker_password].map(password)
      requireCondition(new Set([pg.POSTGRES_PASSWORD, ...privatePasswords]).size === 4)
      if (from === 2) requireCondition(![pg.POSTGRES_PASSWORD, target.migrator_password, target.catalog_worker_password].includes(source.runtime_password))
    }
  }
  return mode
}

export function checkCredentialTarget(config) {
  const pg = renderedEnvironment(config.services.postgres)
  const contract = config.postgresCredentials
  const mode = checkCredentialContract(contract, pg)
  const passwords = credentialPasswords(config)
  for (const name of phpServices) {
    const service = config.services[name]
    const env = renderedEnvironment(service)
    databaseIdentity(env, pg, mode, contract?.target.runtime_password, passwords)
    requireCondition(!Object.hasOwn(service.labels || {}, credentialLabel))
  }
}

export function checkCredentialSource(config, inventory, profile = config.postgresCredentials?.source) {
  const pg = containerEnvironment(inventory.postgres)
  const targetPg = renderedEnvironment(config.services.postgres)
  for (const key of ['POSTGRES_DB', 'POSTGRES_USER', 'POSTGRES_PASSWORD']) requireCondition(pg[key] === targetPg[key])
  const mode = profile?.mode ?? 'legacy'
  const passwords = credentialPasswords(config)
  for (const name of phpServices) {
    const item = inventory[name]
    requireCondition((item.Config.Labels[credentialLabel] ?? 'legacy') === mode)
    databaseIdentity(containerEnvironment(item), pg, mode, profile?.runtime_password, passwords)
  }
}

export function checkReleaseSource(config, inventory, state, manifest) {
  // On first bootstrap the stopped placeholders were built from the candidate.
  const placeholders = !state.current && phpServices.every(name => {
    const item = inventory[name]
    return item?.State.Status === 'created' && !item.State.Running &&
      item.Config.Labels['pizza.release-bootstrap'] === identity(manifest)
  })
  checkCredentialSource(config, inventory, placeholders ? config.postgresCredentials?.target : config.postgresCredentials?.source)
}

export function credentialModel(config) {
  checkCredentialTarget(config)
  const model = structuredClone(config)
  delete model.postgresCredentials
  const mode = config.postgresCredentials?.target.mode
  if (mode && mode !== 'legacy') {
    for (const name of phpServices) {
      const service = model.services[name]
      service.labels = { ...service.labels, [credentialLabel]: mode }
    }
  }
  return model
}

export function searchPasswordEntry(content) {
  const entries = [...content.matchAll(/^[^\S\r\n]*(?:export[ \t]+)?ELASTICSEARCH_PASSWORD[ \t]*(?:[=:][^\r\n]*|#[^\r\n]*|)$/gm)]
  if (entries.length > 1) throw new Error('DUPLICATE_ELASTICSEARCH_PASSWORD')
  return entries[0]
}

// A staged env file must still use the original candidate's PostgreSQL contract.
export function checkCompose(state, manifest, bundle, runtime, environment = process.env, envFile = runtime) {
  const result = spawnSync('docker', [
    'compose', '--project-name', state.project, '--project-directory', bundle,
    '--env-file', join(bundle, '.env'), '--env-file', envFile,
    '-f', join(bundle, 'docker-compose.yml'), '-f', join(bundle, 'docker-compose.prod.yml'),
    '-f', join(bundle, 'docker-compose.release.yml'), 'config', '--format', 'json',
  ], { encoding: 'utf8', maxBuffer: 4 * 1024 * 1024, timeout: 30000,
    env: composeProcessEnvironment(environment, manifest) })
  if (result.status !== 0) throw new Error(composeFailureReason(result))
  const config = JSON.parse(result.stdout)
  if (config.services.elasticsearch) searchPasswordEntry(fs.readFileSync(envFile, 'utf8'))
  // A data recovery promotes fresh volumes atomically with state completion.
  // All future releases must use those volumes, never the damaged originals.
  if (state.data) for (const [name, destination] of [['postgres', '/var/lib/postgresql/data'], ['minio', '/data'], ...(state.data.elasticsearch ? [['elasticsearch', '/usr/share/elasticsearch/data']] : [])]) {
    const mounts = config.services[name]?.volumes?.filter(volume => volume.type === 'volume' && volume.target === destination)
    requireCondition(mounts?.length === 1 && config.volumes?.[mounts[0].source])
    config.volumes[mounts[0].source].name = state.data[name]
  }
  const allowed = [...phpServices, 'nginx', 'postgres', 'redis', 'rabbitmq', 'minio', 'minio-init', 'elasticsearch']
  requireCondition(config.name === state.project && Object.keys(config.services).every(name => allowed.includes(name)))
  for (const service of Object.values(config.services)) {
    requireCondition(!service.build && !(service.volumes || []).some(volume => volume.type === 'bind'))
  }
  for (const name of [...phpServices, 'nginx']) {
    const service = config.services[name]
    requireCondition(service && service.image === (name === 'nginx' ? manifest.images.nginx : manifest.images.php))
    if (name !== 'nginx') requireCondition(service.environment.APP_ENV === 'production' && service.environment.APP_DEBUG === 'false')
  }
  requireCondition(!Object.hasOwn(config, 'postgresCredentials'))
  const contract = readCredentialContract(runtime, manifest)
  if (contract !== undefined) config.postgresCredentials = contract
  checkCredentialTarget(config)
  return config
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
  try {
    const [command, directory, ...args] = process.argv.slice(2)
    requireCondition(directory && ((command === 'status' && args.length === 0) || (command === 'check' && args.length === 3) ||
      (command === 'cancel-prepared' && args.length === 2 && /^[1-9][0-9]*$/.test(args[1]))))
    assertOperationLock(directory)
    if (command === 'cancel-prepared') {
      const state = cancelPrepared(directory, readJson(args[0]), Number(args[1]))
      console.log(JSON.stringify({ event: 'prepared_cancelled', revision: state.revision }))
    } else if (command === 'check') {
      const state = readState(directory)
      const manifest = validateManifest(JSON.parse(fs.readFileSync(args[0], 'utf8')))
      checkCandidate(state, manifest)
      checkCompose(state, manifest, resolve(args[1]), resolve(args[2]))
      console.log('Release checks passed; no changes performed.')
    } else {
      const state = readState(directory)
      // Print only fixed labels and validated opaque IDs, never state contents.
      console.log(JSON.stringify({ project: state.project, revision: state.revision,
        current: state.current ? identity(state.current) : null,
        previous: state.previous ? identity(state.previous) : null,
        phase: state.operation?.phase ?? 'idle' }))
    }
  } catch {
    process.stderr.write(process.argv[2] === 'cancel-prepared'
      ? 'Prepared cancellation stopped; verify lock, state, manifest and journals.\n'
      : 'Release state check failed; verify arguments, lock, state and configuration.\n')
    process.exitCode = 1
  }
}
