import fs from 'node:fs'
import { createHash } from 'node:crypto'
import { join, basename } from 'node:path'

export const files = ['postgres.dump', 'globals.sql', 'minio.zip']
export function ensure(value, code = 'INVALID_BACKUP') { if (!value) throw new Error(code) }
// Older catalog binaries may exit on the image's stop signal. Their writes are
// fenced by the source index block before publication. OOM remains a failure.
export function stoppedWriter(item) {
  const { State: state } = item
  return !state.Running && !state.OOMKilled && (state.ExitCode === 0 ||
    (item.Config.Labels['com.docker.compose.service'] === 'catalog-worker' && state.Status === 'exited' && [131, 137, 143].includes(state.ExitCode)))
}
export function fields(value, keys) {
  ensure(value && typeof value === 'object' && !Array.isArray(value) && Object.keys(value).sort().join() === [...keys].sort().join())
}
export function digest(path) {
  ensure(fs.lstatSync(path).isFile())
  const hash = createHash('sha256'), buffer = Buffer.alloc(1024 * 1024)
  const fd = fs.openSync(path, 'r')
  try { for (let n; (n = fs.readSync(fd, buffer)) > 0;) hash.update(buffer.subarray(0, n)) } finally { fs.closeSync(fd) }
  return hash.digest('hex')
}
export function readJson(path) { ensure(fs.lstatSync(path).isFile()); return JSON.parse(fs.readFileSync(path, 'utf8')) }
export function savePlan(path, directory, plan) {
  const temporary = fs.mkdtempSync(join(directory, '.quiesce-'))
  try {
    const staged = join(temporary, 'plan.json')
    fs.writeFileSync(staged, JSON.stringify(plan) + '\n', { flag: 'wx', mode: 0o600, flush: true })
    fs.linkSync(staged, path)
    const fd = fs.openSync(directory, 'r')
    try { fs.fsyncSync(fd) } finally { fs.closeSync(fd) }
  } finally { fs.rmSync(temporary, { recursive: true, force: true }) }
}
export function validateMetadata(m) {
  fields(m, ['schema_version', 'backup_id', 'created_at', 'project', 'release_id', 'git_sha', 'operation_id', 'state_revision', 'postgres', 'minio', 'files'])
  ensure(m.schema_version === 1 && typeof m.backup_id === 'string' && /^[a-z0-9][a-z0-9_-]{0,63}$/.test(m.backup_id))
  ensure(typeof m.created_at === 'string' && new Date(m.created_at).toISOString() === m.created_at)
  ensure(typeof m.project === 'string' && /^[a-z0-9][a-z0-9_-]*$/.test(m.project))
  for (const key of ['release_id', 'operation_id']) ensure(typeof m[key] === 'string' && /^[a-f0-9]{64}$/.test(m[key]))
  ensure(typeof m.git_sha === 'string' && /^[a-f0-9]{40}$/.test(m.git_sha))
  ensure(Number.isSafeInteger(m.state_revision) && m.state_revision >= 0)
  const hasRoles = Object.hasOwn(m.postgres, 'role_contract')
  fields(m.postgres, ['server_version', 'image', 'format', 'globals', ...(hasRoles ? ['role_contract'] : [])])
  if (hasRoles) {
    const r = m.postgres.role_contract
    fields(r, ['mode', 'managed', 'database', 'admin', 'security_sha256'])
    ensure(['legacy', 'prepared', 'split'].includes(r.mode) && typeof r.managed === 'boolean' && (r.managed || r.mode === 'legacy'))
    for (const name of [r.database, r.admin]) ensure(typeof name === 'string' && name && !/[\r\n\0]/.test(name))
    ensure(typeof r.security_sha256 === 'string' && /^[0-9a-f]{64}$/.test(r.security_sha256))
  }
  fields(m.minio, ['image', 'format'])
  for (const image of [m.postgres.image, m.minio.image]) ensure(typeof image === 'string' && /^sha256:[a-f0-9]{64}$/.test(image))
  ensure(typeof m.postgres.server_version === 'string' && /^\d+\.\d+(?:\.\d+)?(?: \([A-Za-z0-9 .+~:/_-]+\))?$/.test(m.postgres.server_version))
  ensure(m.postgres.format === 'custom' && m.postgres.globals === 'no-role-passwords' && m.minio.format === 'offline-zip-v1')
  ensure(Array.isArray(m.files) && m.files.length === files.length)
  for (const [i, file] of m.files.entries()) {
    fields(file, ['name', 'bytes', 'sha256'])
    ensure(file.name === files[i] && Number.isSafeInteger(file.bytes) && file.bytes > 0 && typeof file.sha256 === 'string' && /^[a-f0-9]{64}$/.test(file.sha256))
  }
  return m
}
export function verifyFiles(directory, staged = false) {
  ensure(fs.lstatSync(directory).isDirectory())
  ensure(fs.readdirSync(directory).sort().join() === [...files, 'metadata.json', 'COMPLETE'].sort().join())
  const m = validateMetadata(readJson(join(directory, 'metadata.json')))
  ensure(staged || basename(directory) === m.backup_id, 'UNPUBLISHED_BACKUP')
  ensure(fs.lstatSync(join(directory, 'COMPLETE')).isFile())
  ensure(fs.readFileSync(join(directory, 'COMPLETE'), 'utf8') === digest(join(directory, 'metadata.json')) + '\n')
  for (const file of m.files) {
    const path = join(directory, file.name)
    ensure(fs.lstatSync(path).isFile() && fs.statSync(path).size === file.bytes && digest(path) === file.sha256)
  }
  return m
}
export function verifyPreflight(path, project, operation, revision) {
  const m = readJson(path)
  fields(m, ['schema_version', 'project', 'operation_id', 'state_revision', 'checked_at', 'expires_at'])
  ensure(m.schema_version === 1 && m.project === project && m.operation_id === operation && m.state_revision === revision)
  ensure(Number.isFinite(Date.parse(m.checked_at)) && Date.parse(m.checked_at) <= Date.now() && Date.parse(m.expires_at) > Date.now() && Date.parse(m.expires_at) - Date.parse(m.checked_at) === 900000)
  return m
}
