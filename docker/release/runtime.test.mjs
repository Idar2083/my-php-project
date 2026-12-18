import assert from 'node:assert/strict'
import fs from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import { spawnSync } from 'node:child_process'
import test from 'node:test'
import { createRuntime, ensureMinioAppCredentials } from './create-runtime.mjs'
import { create } from './manifest.mjs'
import { deploymentModel } from './release-run.mjs'
import { checkCompose, identity, initialState, renderedEnvironment } from './state.mjs'

const root = new URL('../../', import.meta.url)
const manifest = create({ CI_COMMIT_SHA: 'a'.repeat(40), CI_PIPELINE_ID: '1',
  PHP_IMAGE: 'registry.example.test/pizza/php@sha256:' + 'b'.repeat(64),
  NGINX_IMAGE: 'registry.example.test/pizza/nginx@sha256:' + 'c'.repeat(64) })

function releaseModel(directory, runtime) {
  for (const name of ['docker-compose.yml', 'docker-compose.prod.yml', 'docker-compose.release.yml']) {
    fs.copyFileSync(new URL(name, root), join(directory, name))
  }
  fs.writeFileSync(join(directory, '.env'), '')
  return checkCompose(initialState('pizza-runtime-test'), manifest, directory, runtime)
}

function fixture(run) {
  const directory = fs.mkdtempSync(join(tmpdir(), 'pizza-runtime-test-'))
  try { run(directory) } finally { fs.rmSync(directory, { recursive: true }) }
}

test('private first-install runtime passes the actual release validator and binds only loopback', () => fixture(directory => {
  assert.equal(createRuntime(directory), true)
  const runtime = join(directory, 'runtime.env')
  assert.equal(fs.statSync(runtime).mode & 0o777, 0o600)
  const contents = fs.readFileSync(runtime, 'utf8')
  const model = releaseModel(directory, runtime)
  assert.equal(model.services.nginx.ports.length, 1)
  assert.equal(model.services.nginx.ports[0].host_ip, '127.0.0.1')
  assert.equal(model.services.nginx.ports[0].published, '8080')
  assert.equal(model.services.nginx.ports[0].target, 80)
  const env = model.services.php.environment
  assert.equal(env.APP_URL, 'http://127.0.0.1:8080')
  assert.equal(env.TRUSTED_PROXY_IP, '')
  assert.ok(/^base64:[A-Za-z0-9+/]{43}=$/.test(env.APP_KEY))
  assert.ok(/^[a-f0-9]{64}$/.test(env.JWT_SECRET))
  assert.ok(env.DB_PASSWORD === model.services.postgres.environment.POSTGRES_PASSWORD)
  assert.equal(env.DB_DATABASE, model.services.postgres.environment.POSTGRES_DB)
  assert.equal(env.DB_USERNAME, model.services.postgres.environment.POSTGRES_USER)
  assert.equal(env.AWS_ACCESS_KEY_ID, model.services['minio-init'].environment.MINIO_APP_USER)
  assert.equal(env.AWS_SECRET_ACCESS_KEY, model.services['minio-init'].environment.MINIO_APP_PASSWORD)
  assert.notEqual(env.AWS_ACCESS_KEY_ID, model.services.minio.environment.MINIO_ROOT_USER)
  assert.notEqual(env.AWS_SECRET_ACCESS_KEY, model.services.minio.environment.MINIO_ROOT_PASSWORD)
  assert.equal(env.AWS_BUCKET, model.services['minio-init'].environment.MINIO_BUCKET)
  assert.ok(env.REDIS_PASSWORD === model.services.redis.environment.REDIS_PASSWORD)
  assert.ok(env.RABBITMQ_PASSWORD === model.services.rabbitmq.environment.RABBITMQ_DEFAULT_PASS)
  for (const service of Object.values(model.services)) {
    assert.ok(!service.build && !(service.volumes || []).some(mount => mount.type === 'bind'))
  }
  for (const name of ['postgres', 'redis', 'rabbitmq', 'minio']) assert.equal(model.services[name].ports?.length || 0, 0)
  // Retries retain identity keys and credentials even if a different port is requested.
  assert.equal(createRuntime(directory, '9090'), false)
  assert.ok(fs.readFileSync(runtime, 'utf8') === contents)
  assert.ok(!fs.readdirSync(directory).some(name => name.startsWith('.runtime-')))
}))

test('legacy identity helper accepts the current first-install runtime identity unchanged', () => fixture(directory => {
  assert.equal(createRuntime(directory), true)
  const runtime = join(directory, 'runtime.env')
  const original = fs.readFileSync(runtime, 'utf8')
  assert.equal(ensureMinioAppCredentials(directory), false)
  assert.equal(fs.readFileSync(runtime, 'utf8'), original)
}))

test('public HTTPS origin and explicit proxy reach PHP without changing the loopback listener', () => fixture(directory => {
  const cli = spawnSync(process.execPath, [
    new URL('./create-runtime.mjs', import.meta.url).pathname, directory, '8080', 'https://pizza.example.test/',
  ], { encoding: 'utf8' })
  assert.equal(cli.status, 0)
  const runtime = join(directory, 'runtime.env')
  fs.appendFileSync(runtime, 'TRUSTED_PROXY_IP=192.0.2.10\n')
  const model = releaseModel(directory, runtime)
  assert.equal(model.services.php.environment.APP_URL, 'https://pizza.example.test')
  assert.equal(model.services.php.environment.TRUSTED_PROXY_IP, '192.0.2.10')
  assert.equal(model.services.nginx.ports[0].host_ip, '127.0.0.1')
  assert.equal(model.services.nginx.ports[0].published, '8080')
  assert.equal(createRuntime(directory, '8080', 'https://different.example.test'), false)
  assert.match(fs.readFileSync(runtime, 'utf8'), /^APP_URL=https:\/\/pizza\.example\.test$/m)
}))

test('runtime preparation rejects a public URL that is not a clean HTTPS origin', () => fixture(directory => {
  for (const url of ['http://pizza.example.test', 'https://pizza.example.test/shop',
    'https://user@pizza.example.test', 'https://pizza.example.test/?a=b', 'https://pizza.example.test/\nNGINX_PORT=8080']) {
    assert.throws(() => createRuntime(directory, '8080', url))
    assert.equal(fs.existsSync(join(directory, 'runtime.env')), false)
  }
}))

test('runtime preparation rejects unsafe permissions, symlinks and invalid ports without overwriting', () => fixture(directory => {
  const runtime = join(directory, 'runtime.env'), absent = join(directory, 'absent')
  for (const port of ['', '0', '65536', '127.0.0.1:8080', '8080\n', '08080']) {
    assert.throws(() => createRuntime(directory, port))
    assert.equal(fs.existsSync(runtime), false)
  }
  fs.chmodSync(directory, 0o755)
  assert.throws(() => createRuntime(directory))
  fs.chmodSync(directory, 0o700)
  fs.symlinkSync(absent, runtime)
  assert.throws(() => createRuntime(directory))
  assert.equal(fs.existsSync(absent), false)
  fs.unlinkSync(runtime)
  fs.writeFileSync(runtime, 'PRIVATE_CANARY=preserved\n', { mode: 0o644 })
  assert.throws(() => createRuntime(directory))
  assert.ok(fs.readFileSync(runtime, 'utf8') === 'PRIVATE_CANARY=preserved\n')
  const cli = spawnSync(process.execPath, [new URL('./create-runtime.mjs', import.meta.url).pathname, directory], { encoding: 'utf8' })
  assert.equal(cli.status, 1)
  assert.ok(!(cli.stdout + cli.stderr).includes('PRIVATE_CANARY'))
}))

test('failed runtime publication leaves no partial destination or temporary secret files', () => fixture(directory => {
  const link = fs.linkSync
  try {
    fs.linkSync = () => { throw new Error('injected publication failure') }
    assert.throws(() => createRuntime(directory))
    assert.deepEqual(fs.readdirSync(directory), [])
  } finally { fs.linkSync = link }
}))

test('CLI creates a private runtime without printing secrets and preserves it on retry', () => fixture(directory => {
  const cli = () => spawnSync(process.execPath, [new URL('./create-runtime.mjs', import.meta.url).pathname, directory], { encoding: 'utf8' })
  const first = cli()
  assert.equal(first.status, 0)
  assert.equal(first.stdout, 'Private runtime file created.\n')
  assert.equal(first.stderr, '')
  const runtime = join(directory, 'runtime.env')
  const before = fs.readFileSync(runtime)
  const stat = fs.statSync(runtime)
  assert.equal(stat.mode & 0o777, 0o600)
  const retry = cli()
  assert.equal(retry.status, 0)
  assert.equal(retry.stdout, 'Existing private runtime file preserved; review its configuration separately.\n')
  assert.equal(retry.stderr, '')
  assert.deepEqual(fs.readFileSync(runtime), before)
  assert.equal(fs.statSync(runtime).ino, stat.ino)
  assert.deepEqual(fs.readdirSync(directory), ['runtime.env'])
}))

test('legacy runtime receives one private random app identity without exposing or replacing existing values', () => fixture(directory => {
  const runtime = join(directory, 'runtime.env')
  const original = 'APP_URL=https://pizza.example.test\nMINIO_ROOT_USER=root-fixture\nMINIO_ROOT_PASSWORD=root-secret-fixture\n'
  fs.writeFileSync(runtime, original, { mode: 0o600 })
  assert.equal(ensureMinioAppCredentials(directory), true)
  const result = fs.readFileSync(runtime, 'utf8')
  const user = result.match(/^MINIO_APP_USER=(.+)$/m)?.[1]
  const password = result.match(/^MINIO_APP_PASSWORD=(.+)$/m)?.[1]
  assert.match(user, /^app[a-f0-9]{16}$/)
  assert.match(password, /^[A-Za-z0-9_-]{43}$/)
  assert.ok(result.startsWith(original))
  assert.equal(fs.statSync(runtime).mode & 0o777, 0o600)
  assert.equal(ensureMinioAppCredentials(directory), false)
  const cli = spawnSync(process.execPath, [new URL('./create-runtime.mjs', import.meta.url).pathname,
    'ensure-minio-app-credentials', directory], { encoding: 'utf8' })
  assert.equal(cli.status, 0)
  assert.equal(cli.stdout, 'Private MinIO application credentials already present.\n')
  assert.ok(!cli.stdout.includes(password) && !cli.stderr.includes(password))
  assert.deepEqual(fs.readdirSync(directory), ['runtime.env'])
}))

test('legacy runtime identity upgrade fails closed on partial or duplicate app credentials', () => fixture(directory => {
  const runtime = join(directory, 'runtime.env')
  for (const contents of [
    'MINIO_APP_USER=app-fixture\n',
    'MINIO_APP_USER=app-fixture\nMINIO_APP_USER=app-other\nMINIO_APP_PASSWORD=' + 'x'.repeat(43) + '\n',
    'MINIO_APP_USER=app-fixture\nMINIO_APP_PASSWORD=short\n',
  ]) {
    fs.writeFileSync(runtime, contents, { mode: 0o600 })
    assert.throws(() => ensureMinioAppCredentials(directory))
    assert.equal(fs.readFileSync(runtime, 'utf8'), contents)
    fs.unlinkSync(runtime)
  }
}))

test('split contract survives both actual Compose renders with literal dollar and equals signs', () => fixture(directory => {
  createRuntime(directory)
  const runtime = join(directory, 'runtime.env')
  const target = { mode: 'split', runtime_password: 'rt$one$$two=fixture',
    migrator_password: 'mg$one$$two=fixture', catalog_worker_password: 'catalog-only-fixture' }
  const contents = fs.readFileSync(runtime, 'utf8')
  fs.writeFileSync(runtime, contents.replace(/^DB_USERNAME=.*$/m, 'DB_USERNAME=pizza_runtime')
    .replace(/^DB_PASSWORD=.*$/m, () => "DB_PASSWORD='" + target.runtime_password + "'"))
  fs.writeFileSync(runtime + '.' + identity(manifest) + '.postgres.json', JSON.stringify({
    version: 1, source: { mode: 'prepared' }, target,
  }), { mode: 0o600 })
  const config = releaseModel(directory, runtime)
  const frozen = deploymentModel(config, {}, manifest.images, identity(manifest))
  const path = join(directory, 'compose.json')
  fs.writeFileSync(path, JSON.stringify(frozen), { mode: 0o600 })
  const result = spawnSync('docker', ['compose', '-p', config.name, '--project-directory', directory,
    '--env-file', '/dev/null', '-f', path, 'config', '--format', 'json'], {
    encoding: 'utf8', env: { PATH: process.env.PATH, HOME: directory },
  })
  assert.equal(result.status, 0)
  const rendered = JSON.parse(result.stdout).services
  for (const name of ['php', 'report-worker', 'outbox-worker', 'report-scheduler', 'release-migration']) {
    const env = renderedEnvironment(rendered[name])
    const migration = name === 'release-migration'
    assert.equal(env.DB_USERNAME, migration ? 'pizza_migrator' : 'pizza_runtime')
    if (migration) {
      for (const key of ['JWT_SECRET', 'APP_KEY', 'AWS_SECRET_ACCESS_KEY', 'YOOKASSA_SECRET_KEY', 'RABBITMQ_PASSWORD']) assert.ok(!Object.hasOwn(env, key))
      assert.equal(env.CACHE_STORE, 'redis')
      assert.ok(env.REDIS_PASSWORD === rendered.php.environment.REDIS_PASSWORD)
    }
    assert.ok(env.DB_PASSWORD === (migration ? target.migrator_password : target.runtime_password))
    for (const secret of [renderedEnvironment(rendered.postgres).POSTGRES_PASSWORD, target.catalog_worker_password,
      migration ? target.runtime_password : target.migrator_password]) assert.ok(!Object.values(env).includes(secret))
  }
}))
