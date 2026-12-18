import fs from 'node:fs'
import { randomBytes } from 'node:crypto'
import { join, resolve } from 'node:path'
import { pathToFileURL } from 'node:url'

// Operator preparation only. Never invoked by CI or the release coordinator.
// No secrets in arguments, shell environment or stdout. Keep the HTTP listener
// private even when the canonical application URL is public.
export function createRuntime(directory, port = '8080', publicUrl) {
  if (!/^[1-9][0-9]{0,4}$/.test(port) || +port > 65535) throw new Error('INVALID_PORT')
  let appUrl = `http://127.0.0.1:${port}`
  if (publicUrl !== undefined) {
    const url = new URL(publicUrl)
    if (url.protocol !== 'https:' || (publicUrl !== url.origin && publicUrl !== url.origin + '/')) throw new Error('INVALID_PUBLIC_URL')
    appUrl = url.origin
  }
  const stat = fs.lstatSync(directory)
  if (!stat.isDirectory() || stat.uid !== process.getuid() || (stat.mode & 0o077) !== 0 || fs.realpathSync(directory) !== directory) throw new Error('PRIVATE_DIRECTORY_REQUIRED')
  const destination = join(directory, 'runtime.env')
  const existing = fs.lstatSync(destination, { throwIfNoEntry: false })
  if (existing) {
    if (!existing.isFile() || existing.uid !== process.getuid() || (existing.mode & 0o777) !== 0o600) throw new Error('PRIVATE_FILE_REQUIRED')
    return false
  }
  const secret = () => randomBytes(32).toString('hex')
  const databasePassword = secret()
  const values = {
    NGINX_PORT: `127.0.0.1:${port}`, APP_URL: appUrl,
    APP_KEY: 'base64:' + randomBytes(32).toString('base64'), JWT_SECRET: secret(),
    DB_CONNECTION: 'pgsql', DB_HOST: 'postgres', DB_PORT: '5432',
    DB_DATABASE: 'pizza', DB_USERNAME: 'pizza', DB_PASSWORD: databasePassword,
    POSTGRES_DB: 'pizza', POSTGRES_USER: 'pizza', POSTGRES_PASSWORD: databasePassword,
    ELASTICSEARCH_PASSWORD: secret(),
    REDIS_PASSWORD: secret(), PRODUCTS_CACHE_TTL: '3600',
    RABBITMQ_USER: 'pizza', RABBITMQ_PASSWORD: secret(),
    MINIO_ROOT_USER: 'pizza', MINIO_ROOT_PASSWORD: secret(),
    MINIO_APP_USER: 'app-' + randomBytes(8).toString('hex'), MINIO_APP_PASSWORD: secret(),
    MINIO_BUCKET: 'reports',
    // Required only while interpolating the base development Compose file.
    // All these published ports are removed by the production override.
    POSTGRES_PORT: '5432', REDIS_PORT: '6379', RABBITMQ_PORT: '5672',
    RABBITMQ_MANAGEMENT_PORT: '15672', MINIO_PORT: '9000', MINIO_CONSOLE_PORT: '9001',
  }
  const temporary = fs.mkdtempSync(join(directory, '.runtime-'))
  try {
    const staged = join(temporary, 'runtime.env')
    fs.writeFileSync(staged, Object.entries(values).map(([key, value]) => `${key}=${value}\n`).join(''), { flag: 'wx', mode: 0o600, flush: true })
    // Atomic, exclusive publication, including concurrent callers/symlinks.
    fs.linkSync(staged, destination)
    const fd = fs.openSync(directory, 'r')
    try { fs.fsyncSync(fd) } finally { fs.closeSync(fd) }
    return true
  } finally { fs.rmSync(temporary, { recursive: true }) }
}

// Adds only app identity values to a legacy private runtime.env. Existing
// settings are preserved and generated credentials are never returned.
export function ensureMinioAppCredentials(directory) {
  const stat = fs.lstatSync(directory)
  if (!stat.isDirectory() || stat.uid !== process.getuid() || (stat.mode & 0o077) !== 0 || fs.realpathSync(directory) !== directory) {
    throw new Error('PRIVATE_DIRECTORY_REQUIRED')
  }

  const destination = join(directory, 'runtime.env')
  const existing = fs.lstatSync(destination, { throwIfNoEntry: false })
  if (!existing || !existing.isFile() || existing.uid !== process.getuid() || (existing.mode & 0o777) !== 0o600) {
    throw new Error('PRIVATE_FILE_REQUIRED')
  }

  const content = fs.readFileSync(destination, 'utf8')
  const lines = content.split(/\r?\n/)
  const value = key => {
    const matches = lines.filter(line => line.startsWith(key + '='))
    if (matches.length > 1) throw new Error('INVALID_RUNTIME_IDENTITY')
    return matches.length ? matches[0].slice(key.length + 1) : null
  }
  const user = value('MINIO_APP_USER')
  const password = value('MINIO_APP_PASSWORD')
  const rootUser = value('MINIO_ROOT_USER')
  const rootPassword = value('MINIO_ROOT_PASSWORD')
  if (!rootUser || !rootPassword) throw new Error('MINIO_ROOT_CREDENTIALS_REQUIRED')
  if (user !== null && password !== null) {
    if (!/^app-?[a-f0-9]{16}$/.test(user) || !/^[A-Za-z0-9_-]{32,128}$/.test(password) ||
      user === rootUser || password === rootPassword) {
      throw new Error('INVALID_RUNTIME_IDENTITY')
    }
    return false
  }
  if (user !== null || password !== null) throw new Error('INCOMPLETE_RUNTIME_IDENTITY')

  const appUser = 'app' + randomBytes(8).toString('hex')
  const appPassword = randomBytes(32).toString('base64url')
  if (appUser === rootUser || appPassword === rootPassword) throw new Error('MINIO_APP_IDENTITY_COLLISION')
  const updated = content + (content.endsWith('\n') || content.length === 0 ? '' : '\n') +
    `MINIO_APP_USER=${appUser}\nMINIO_APP_PASSWORD=${appPassword}\n`
  const temporary = fs.mkdtempSync(join(directory, '.runtime-app-'))
  try {
    const staged = join(temporary, 'runtime.env')
    const fd = fs.openSync(staged, 'wx', 0o600)
    try {
      fs.writeFileSync(fd, updated, { encoding: 'utf8' })
      fs.fsyncSync(fd)
    } finally { fs.closeSync(fd) }
    fs.renameSync(staged, destination)
    const directoryFd = fs.openSync(directory, 'r')
    try { fs.fsyncSync(directoryFd) } finally { fs.closeSync(directoryFd) }
    return true
  } finally { fs.rmSync(temporary, { recursive: true }) }
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
  try {
    const [command, ...args] = process.argv.slice(2)
    if (command === 'ensure-minio-app-credentials') {
      if (args.length !== 1) throw new Error('INVALID_ARGUMENTS')
      console.log(ensureMinioAppCredentials(resolve(args[0])) ? 'Private MinIO application credentials added.' : 'Private MinIO application credentials already present.')
    } else {
      const [directory, port, publicUrl, ...extra] = [command, ...args]
      if (!directory || extra.length) throw new Error('INVALID_ARGUMENTS')
      console.log(createRuntime(resolve(directory), port, publicUrl) ? 'Private runtime file created.' : 'Existing private runtime file preserved; review its configuration separately.')
    }
  } catch {
    process.stderr.write('Runtime preparation failed; expected DIRECTORY [PORT [PUBLIC_HTTPS_ORIGIN]]. Check private directory and destination permissions. Existing files were not overwritten.\n')
    process.exitCode = 1
  }
}
