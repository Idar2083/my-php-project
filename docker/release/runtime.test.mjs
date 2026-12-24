import assert from 'node:assert/strict'
import fs from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import { spawnSync } from 'node:child_process'
import test from 'node:test'
import { jsonHash } from './coordinator.mjs'
import { prepareCatalogAccess } from './search-infrastructure.mjs'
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
  assert.ok(/^[a-f0-9]{64}$/.test(model.services.elasticsearch.environment.ELASTIC_PASSWORD))
  assert.equal(model.services.elasticsearch.environment['xpack.security.enabled'], 'true')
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
  for (const key of ['redis', 'rabbitmq']) {
    const service = model.services[key]
    const args = [...(service.command || []), ...service.healthcheck.test].join(' ')
    assert.ok(!args.includes(key === 'redis' ? env.REDIS_PASSWORD : env.RABBITMQ_PASSWORD))
  }
  const probe = model.services.rabbitmq.healthcheck.test
  assert.deepEqual(probe.slice(0, 3), ['CMD', 'su-exec', 'rabbitmq'])
  assert.match(probe.at(-1), /test -s .*\.erlang\.cookie && exec rabbitmq-diagnostics -q check_running/)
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
  fs.writeFileSync(runtime, 'PRIVATE_CANARY=preserved\n', { mode: 0o600 })
  fs.chmodSync(runtime, 0o644) // Exercise unsafe permissions even with umask 077.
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

function upgradeFixture(directory, suffix = '') {
  createRuntime(directory)
  const runtime = join(directory, 'runtime.env')
  releaseModel(directory, runtime)
  const original = fs.readFileSync(runtime, 'utf8').replace(/^ELASTICSEARCH_PASSWORD=.*\n/m, '')
    .trimEnd().replaceAll('\n', '\r\n') + suffix
  fs.writeFileSync(runtime, original)
  const current = { ...manifest, pipeline_id: '10' }
  const state = { ...initialState('pizza-runtime-test'), revision: 9, current }
  const folder = join(directory, 'launch-' + identity(current) + '-4')
  fs.mkdirSync(folder)
  const save = (name, data) => fs.writeFileSync(join(folder, name + '.json'), JSON.stringify(data), { mode: 0o600 })
  const id = identity(current)
  save('release-succeeded', { release_id: id, project: state.project, revision: 9 })
  save('plan', { operation_id: id, compose_sha256: jsonHash({ services: {} }) })
  save('compose', { services: {} })
  fs.writeFileSync(join(directory, 'state.json'), JSON.stringify(state))
  const target = { mode: 'prepared', runtime_password: 'fixture-runtime', migrator_password: 'fixture-migration',
    catalog_worker_password: 'fixture-worker' }
  fs.writeFileSync(runtime + '.' + identity(manifest) + '.postgres.json',
    JSON.stringify({ version: 1, source: { mode: 'legacy' }, target }), { mode: 0o600 })
  return { runtime, original, state, save }
}

// Exercise the locked production path up to the first image request. Only
// Compose config runs for real. No Docker daemon or registry is involved.
function upgrade(directory, failure = '') {
  const result = spawnSync('sh', ['-ec', 'exec 9<"$DIR"; flock -n -x 9; exec node --input-type=module'], {
    cwd: new URL('.', import.meta.url), encoding: 'utf8',
    env: { PATH: process.env.PATH, DIR: directory, FAILURE: failure },
    input: `
      import fs from 'node:fs'
      import { prepareBackup } from './coordinator.mjs'
      import { DockerCoordinator } from './coordinator-docker.mjs'
      const dir = process.env.DIR, failure = process.env.FAILURE
      const driver = new DockerCoordinator({ project: 'pizza-runtime-test', postgres_container: 'fixture-id' })
      driver.backup.inspect = id => ({ Id: id, State: { Running: true }, Config: { Labels: {
        'com.docker.compose.project': 'pizza-runtime-test', 'com.docker.compose.service': 'postgres' } } })
      driver.backup.run = (args, options) => {
        if (args[0] === 'exec' && args.includes('catalog-login')) {
          if (!options.environment.PGPASSWORD || args.join(' ').includes(options.environment.PGPASSWORD)) throw Error('unsafe')
          if (failure === 'transactions' && args.at(-1).includes('max_prepared_transactions')) return 'CATALOG_PREPARED_TRANSACTIONS_DISABLED'
          if (failure === 'login') throw Error('controlled failure')
          return failure === 'unprepared' ? '' : args.at(-2)
        }
        if (args[0] === 'pull') throw Error('IMAGE_BOUNDARY')
        if (args[0] === 'ps') return failure === 'node' ? 'existing' : ''
        if (args[0] === 'volume' && args[1] === 'ls') return failure === 'volume'
          ? 'pizza-runtime-test_elasticsearch_data-123' : ''
        throw Error('unexpected command')
      }
      if (failure === 'rename') fs.renameSync = () => { throw Error('write failure') }
      try { prepareBackup(dir, ${JSON.stringify(manifest)}, dir, dir + '/runtime.env', dir, driver) }
      catch (error) {
        const code = error.cause?.message ?? error.message
        const safe = ['CATALOG_PREPARED_TRANSACTIONS_DISABLED', 'CATALOG_POSTGRES_REQUIRED', 'CATALOG_POSTGRES_UNVERIFIED', 'IMAGE_BOUNDARY', 'MISSING_ELASTICSEARCH_PASSWORD', 'DUPLICATE_ELASTICSEARCH_PASSWORD',
          'UNSAFE_SEARCH_RUNTIME', 'SEARCH_VOLUME_CONFLICT', 'write failure', 'INVALID_SEARCH_RUNTIME', 'COMPOSE_RENDER_FAILED']
        console.log(safe.includes(code) ? code : 'unexpected')
      }
    `,
  })
  if (result.error) throw result.error
  assert.equal(result.status, 0)
  assert.ok(!result.stderr)
  assert.ok(!fs.readdirSync(directory).some(name => name.startsWith('.runtime-search-')))
  return result.stdout.trim()
}

test('locked upgrade extends a legacy CRLF runtime once, preserving bytes, permissions and catalog identities', () => fixture(directory => {
  const { runtime, original } = upgradeFixture(directory)
  assert.throws(() => releaseModel(directory, runtime), /MISSING_ELASTICSEARCH_PASSWORD/)
  assert.ok(fs.readFileSync(runtime, 'utf8') === original)
  assert.equal(upgrade(directory), 'IMAGE_BOUNDARY')
  const updated = fs.readFileSync(runtime, 'utf8')
  assert.ok(updated.startsWith(original + '\r\nELASTICSEARCH_PASSWORD='))
  assert.equal(fs.statSync(runtime).mode & 0o777, 0o600)
  const model = () => deploymentModel(releaseModel(directory, runtime), {}, manifest.images, identity(manifest))
  const services = model().services
  const password = services.elasticsearch.environment.ELASTIC_PASSWORD
  assert.ok(/^[a-f0-9]{64}$/.test(password))
  assert.equal(upgrade(directory), 'IMAGE_BOUNDARY')
  assert.ok(fs.readFileSync(runtime, 'utf8') === updated)
  const retry = model().services
  const passwords = new Set([password])
  for (const name of ['php', 'catalog-worker', 'catalog-maintenance']) {
    const env = services[name].environment
    assert.ok(!Object.values(env).includes(password))
    assert.ok(env.ELASTICSEARCH_USER_PASSWORD && env.ELASTICSEARCH_USER_PASSWORD === retry[name].environment.ELASTICSEARCH_USER_PASSWORD)
    passwords.add(env.ELASTICSEARCH_USER_PASSWORD)
  }
  assert.equal(passwords.size, 4)

  // The Security API receives only scoped credentials via private stdin files.
  const requests = []
  const run = (args, options) => {
    assert.ok([...passwords].every(secret => !args.join(' ').includes(secret)))
    assert.equal(fs.statSync(options.input).mode & 0o777, 0o600)
    const body = JSON.parse(fs.readFileSync(options.input, 'utf8'))
    const [resource, role] = args.slice(-2)
    if (resource === 'user') {
      const service = Object.values(services).find(item => item.environment?.ELASTICSEARCH_USERNAME === role)
      assert.ok(service && body.password === service.environment.ELASTICSEARCH_USER_PASSWORD)
      assert.deepEqual(body.roles, [role])
    } else assert.ok(resource === 'role' && body.indices.length)
    requests.push([resource, role])
  }
  for (const model of [services, retry]) prepareCatalogAccess({ directory, driver: { backup: { run } } }, model, { Id: 'fixture' })
  assert.equal(requests.length, 12)
  assert.deepEqual(requests.slice(0, 6), requests.slice(6))
}))

test('one empty bootstrap assignment is filled in place without duplicating it', () => fixture(directory => {
  const { runtime, original } = upgradeFixture(directory, '\r\nELASTICSEARCH_PASSWORD=\r\n# tail\r\n')
  assert.equal(upgrade(directory), 'IMAGE_BOUNDARY')
  assert.ok(fs.readFileSync(runtime, 'utf8').replace(/ELASTICSEARCH_PASSWORD=[a-f0-9]{64}/, 'ELASTICSEARCH_PASSWORD=') === original)
}))

test('an empty key referenced by the application cannot expose the generated bootstrap secret', () => fixture(directory => {
  const { runtime, original } = upgradeFixture(directory, '\nELASTICSEARCH_PASSWORD=\nELASTICSEARCH_API_KEY=${ELASTICSEARCH_PASSWORD}\n')
  assert.equal(upgrade(directory), 'INVALID_SEARCH_RUNTIME')
  assert.ok(fs.readFileSync(runtime, 'utf8') === original)
}))

for (const [failure, expected] of Object.entries({
  transactions: 'CATALOG_PREPARED_TRANSACTIONS_DISABLED',
  login: 'CATALOG_POSTGRES_UNVERIFIED', contract: 'CATALOG_POSTGRES_REQUIRED', unprepared: 'CATALOG_POSTGRES_UNVERIFIED',
  node: 'MISSING_ELASTICSEARCH_PASSWORD', volume: 'SEARCH_VOLUME_CONFLICT', retained: 'MISSING_ELASTICSEARCH_PASSWORD',
  rename: 'write failure', mode: 'UNSAFE_SEARCH_RUNTIME', duplicate: 'DUPLICATE_ELASTICSEARCH_PASSWORD',
  resume: 'MISSING_ELASTICSEARCH_PASSWORD', current: 'MISSING_ELASTICSEARCH_PASSWORD',
})) test('runtime remains unchanged on ' + failure, () => fixture(directory => {
  const { runtime, original, state, save } = upgradeFixture(directory,
    failure === 'duplicate' ? '\nELASTICSEARCH_PASSWORD=one\nexport ELASTICSEARCH_PASSWORD=two\n' : '')
  if (failure === 'contract') fs.unlinkSync(runtime + '.' + identity(manifest) + '.postgres.json')
  if (failure === 'mode') fs.chmodSync(runtime, 0o644)
  if (failure === 'retained') {
    const model = { services: { elasticsearch: {} } }
    save('compose', model)
    save('plan', { operation_id: identity(state.current), compose_sha256: jsonHash(model) })
    save('created-elasticsearch', { id: 'fixture', configuration: 'fixture' })
  }
  if (failure === 'resume') state.operation = { phase: 'prepared', manifest }
  if (failure === 'current') state.current = manifest
  fs.writeFileSync(join(directory, 'state.json'), JSON.stringify(state))
  assert.equal(upgrade(directory, failure), expected)
  assert.ok(fs.readFileSync(runtime, 'utf8') === original)
}))

test('existing search password does not bypass the catalog database preflight', () => fixture(directory => {
  const { runtime, original } = upgradeFixture(directory, '\nELASTICSEARCH_PASSWORD=existing-fixture\n')
  assert.equal(upgrade(directory, 'unprepared'), 'CATALOG_POSTGRES_UNVERIFIED')
  assert.ok(fs.readFileSync(runtime, 'utf8') === original)
}))

test('existing bootstrap secret must never reach an application service', () => fixture(directory => {
  const { runtime, original } = upgradeFixture(directory,
    '\nELASTICSEARCH_PASSWORD=existing-fixture\nELASTICSEARCH_API_KEY=${ELASTICSEARCH_PASSWORD}\n')
  assert.equal(upgrade(directory), 'INVALID_SEARCH_RUNTIME')
  assert.ok(fs.readFileSync(runtime, 'utf8') === original)
}))
