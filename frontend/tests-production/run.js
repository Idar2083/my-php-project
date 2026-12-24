import assert from 'node:assert/strict'
import { spawnSync } from 'node:child_process'
import { randomBytes } from 'node:crypto'
import { chmodSync, mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs'
import { hostname, tmpdir } from 'node:os'
import { dirname, join, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'
import { setTimeout } from 'node:timers/promises'
import { DockerBackup } from '../../docker/release/backup-docker.mjs'
import { addCatalogServices, prepareCatalogAccess } from '../../docker/release/search-infrastructure.mjs'
import { startServices } from './start-services.js'

const frontend = resolve(dirname(fileURLToPath(import.meta.url)), '..')
const root = resolve(frontend, '..')
// The project name, credentials, volumes and port are never taken from the user's deployment.
const project = process.env.PRODUCTION_CHECK_PROJECT || `pizza-stage122-${randomBytes(6).toString('hex')}`
assert.match(project, /^pizza-stage122-[a-f0-9]{12}$/)
const containerNetwork = process.env.PRODUCTION_CHECK_NETWORK === 'container'
assert.ok(!process.env.PRODUCTION_CHECK_NETWORK || containerNetwork)
const resourceOwner = process.env.CI_JOB_ID || project
assert.match(resourceOwner, /^[a-zA-Z0-9_-]+$/)
const exportImages = process.env.PRODUCTION_EXPORT_IMAGES === '1'
if (exportImages) {
  assert.match(process.env.CI_PIPELINE_ID || '', /^\d+$/)
  assert.match(process.env.CI_REGISTRY_IMAGE || '', /^[a-z0-9][a-z0-9.:/_-]+$/)
}
let networkAttached = false
let ownsProject = false
let failed = false
const directory = mkdtempSync(join(tmpdir(), `${project}-`))
const migratorPassword = randomBytes(24).toString('hex')
const workerPassword = randomBytes(24).toString('hex')
const values = {
  COMPOSE_PROJECT_NAME: project, COMPOSE_PROFILES: '', NGINX_PORT: '80',
  // Base mappings are interpolated before the production override removes them.
  POSTGRES_PORT: '5432', REDIS_PORT: '6379', RABBITMQ_PORT: '5672',
  RABBITMQ_MANAGEMENT_PORT: '15672', MINIO_PORT: '9000', MINIO_CONSOLE_PORT: '9001',
  APP_KEY: `base64:${randomBytes(32).toString('base64')}`,
  APP_URL: 'http://localhost', JWT_SECRET: randomBytes(32).toString('hex'),
  POSTGRES_DB: 'stage122_test', POSTGRES_USER: 'stage122_test', POSTGRES_PASSWORD: randomBytes(24).toString('hex'),
  DB_CONNECTION: 'pgsql', DB_HOST: 'postgres', DB_PORT: '5432',
  DB_DATABASE: 'stage122_test', DB_USERNAME: 'pizza_runtime', DB_PASSWORD: randomBytes(24).toString('hex'),
  REDIS_PASSWORD: randomBytes(24).toString('hex'),
  // Bound startup compilation on shared runners for this short-lived node.
  ELASTICSEARCH_JAVA_OPTS: '-Xms512m -Xmx512m -XX:TieredStopAtLevel=1 -XX:ActiveProcessorCount=2',
  ELASTICSEARCH_PASSWORD: randomBytes(24).toString('hex'),
  RABBITMQ_USER: 'stage122_test', RABBITMQ_PASSWORD: randomBytes(24).toString('hex'),
  MINIO_ROOT_USER: 'stage122_test', MINIO_ROOT_PASSWORD: randomBytes(24).toString('hex'),
  MINIO_APP_USER: 'stage122_app_test', MINIO_APP_PASSWORD: randomBytes(24).toString('hex'),
  MINIO_BUCKET: 'reports', PRODUCTS_CACHE_TTL: '3600',
}
const environment = { ...process.env, ...values }
const envFile = join(directory, 'test.env')
writeFileSync(envFile, Object.entries(values).map(([key, value]) => `${key}=${value}\n`).join(''), { mode: 0o600 })
const fixtures = {
  '.env': 'STAGE122_PUBLIC_CANARY\n',
  'review.js.map': '{"review":"STAGE122_MAP_CANARY"}\n',
  'review.txt': 'mutable static fixture\n',
}
// docker cp preserves the source mode. Nginx workers must be able to read
// these public test files even when the CI process uses umask 077.
for (const [name, contents] of Object.entries(fixtures)) {
  const path = join(directory, name)
  writeFileSync(path, contents)
  chmodSync(path, 0o644)
}
const background = ['report-worker', 'outbox-worker', 'report-scheduler']
const override = join(directory, 'override.yml')
writeFileSync(override, `services:
${['php', 'postgres', 'redis', 'rabbitmq', 'minio', 'minio-init', 'elasticsearch', ...background].map(service => `  ${service}:
    labels:
      pizza.ci.production-check: ${project}
      pizza.ci.production-job: ${resourceOwner}`).join('\n')}
  nginx:
    labels:
      pizza.ci.production-check: ${project}
      pizza.ci.production-job: ${resourceOwner}
    ports: ${containerNetwork ? '!reset []' : '!override\n      - "127.0.0.1::80"'}
networks:
  default:
    labels:
      pizza.ci.production-check: ${project}
      pizza.ci.production-job: ${resourceOwner}
volumes:
${['pg_data_prod', 'rabbitmq_data_prod', 'minio_data_prod', 'elasticsearch_data'].map(volume => `  ${volume}:
    labels:
      pizza.ci.production-check: ${project}
      pizza.ci.production-job: ${resourceOwner}`).join('\n')}
`)
const composeArgs = [
  'compose', '--project-name', project,
  '--env-file', envFile,
  '-f', join(root, 'docker-compose.yml'), '-f', join(root, 'docker-compose.prod.yml'), '-f', override,
]
function run(command, args, { capture = false, input, env = environment, timeout = 1200000 } = {}) {
  const result = spawnSync(command, args, {
    cwd: root, env, input, encoding: 'utf8', stdio: capture ? 'pipe' : [input === undefined ? 'inherit' : 'pipe', 'inherit', 'inherit'], timeout,
  })
  if (result.error) throw result.error
  if (result.status !== 0) {
    throw Object.assign(new Error(`${command} failed (exit ${result.status})`), { exitCode: result.status })
  }
  return result.stdout?.trim()
}
const compose = (...args) => run('docker', [...composeArgs, ...args])
const capture = (...args) => run('docker', [...composeArgs, ...args], { capture: true })

// Use the release SQL inside the disposable PostgreSQL 15 container. The CI
// Docker daemon cannot bind-mount files from the production-check container.
function prepareDatabase() {
  const postgres = capture('ps', '--quiet', 'postgres')
  const files = ['docker/release/postgresql/prepare.sql', 'app/database/postgresql/table-access.sql',
    'docker/release/postgresql/verify.sql']
  const script = join(directory, 'provision.sql')
  writeFileSync(script, files.map(file => readFileSync(join(root, file), 'utf8')).join('\n'))
  run('docker', ['cp', script, postgres + ':/tmp/provision.sql'])
  const body = readFileSync(join(root, 'app/database/postgresql/catalog-change-body.sql'), 'utf8').replaceAll('\r\n', '\n')
  const psql = ['exec', '-T', 'postgres', 'psql', '-XqwAt', '-U', values.POSTGRES_USER, '-d', values.POSTGRES_DB,
    '-v', 'ON_ERROR_STOP=1']
  function provision(mode) {
    // Only psql reads the three password confirmations, in prepare.sql order.
    const input = mode === 'prepare'
      ? [values.DB_PASSWORD, migratorPassword, workerPassword].map(value => (value + '\n').repeat(2)).join('') : ''
    run('docker', [...composeArgs, ...psql, '-1', '-v', 'mode=' + mode, '-v', 'prepare=' + (mode === 'prepare'),
      '-v', 'catalog_body=' + body, '-f', '/tmp/provision.sql'], { input })
  }
  provision('prepare')
  // Match the coordinator's migration entrypoint and shared Redis lock.
  run('docker', [...composeArgs, 'run', '--rm', '--no-deps', '-T', '--entrypoint', 'php',
    '-e', 'CACHE_STORE=redis', 'php', 'artisan', 'migrate', '--force', '--isolated=75', '--no-ansi'], {
    env: { ...environment, DB_USERNAME: 'pizza_migrator', DB_PASSWORD: migratorPassword },
  })
  provision('verify')
  assert.equal(capture(...psql, '-c', 'SELECT paused, phase FROM public.catalog_search_control WHERE id = 1'), 't|initialize')
}

console.log(`Isolated production check: ${project} (temporary configuration: ${directory})`)
try {
  const existing = run('docker', ['ps', '-aq', '--filter', `label=com.docker.compose.project=${project}`], { capture: true })
  assert.equal(existing, '', 'The test project must not already have containers')
  for (const resource of ['network', 'volume']) {
    assert.equal(run('docker', [resource, 'ls', '-q', '--filter', `label=com.docker.compose.project=${project}`], { capture: true }), '')
  }
  ownsProject = true
  compose('config', '--quiet')
  const config = JSON.parse(capture('config', '--format', 'json'))
  assert.equal(config.services.php.build.target, 'prod')
  assert.equal(config.services.php.user, 'www-data')
  assert.equal(config.services.php.volumes?.length || 0, 0)
  assert.equal(config.services.nginx.build.target, 'prod')
  assert.equal(config.services.nginx.volumes?.length || 0, 0)
  assert.equal(config.services.nginx.ports?.length || 0, containerNetwork ? 0 : 1)
  if (!containerNetwork) assert.equal(config.services.nginx.ports[0].host_ip, '127.0.0.1')
  for (const service of ['postgres', 'redis', 'rabbitmq', 'minio', 'elasticsearch']) {
    assert.equal(config.services[service].ports?.length || 0, 0, service)
  }
  if (exportImages) {
    // Publish only PHP/Nginx tested against the exact infrastructure selected by CI.
    for (const [service, variable, repository] of [
      ['minio', 'MINIO_IMAGE', 'minio-community'],
      ['minio-init', 'MINIO_MC_IMAGE', 'mc-community'],
    ]) {
      const reference = process.env[variable] || ''
      const prefix = `${process.env.CI_REGISTRY_IMAGE}/${repository}@sha256:`
      assert.ok(reference.startsWith(prefix) && /^[a-f0-9]{64}$/.test(reference.slice(prefix.length)),
        'Production integration requires the project MinIO/mc digest references')
      assert.equal(config.services[service].image, reference)
    }
  }
  for (const key of ['APP_KEY', 'JWT_SECRET', 'ELASTICSEARCH_PASSWORD', 'MINIO_APP_USER', 'MINIO_APP_PASSWORD']) {
    const missing = spawnSync('docker', [...composeArgs, 'config', '--quiet'], {
      cwd: root, env: { ...environment, [key]: '' }, encoding: 'utf8', timeout: 30000,
    })
    assert.equal(missing.status, 1)
    assert.ok(missing.stderr.includes(key))
  }
  compose('build', 'php', 'nginx')
  compose('up', '-d', '--no-build', '--wait', '--wait-timeout', '180', 'redis', 'postgres')
  prepareDatabase()
  const waitForBroker = () => startServices(
    () => compose('up', '-d', '--no-build', '--no-recreate', '--wait', '--wait-timeout', '180', 'rabbitmq'),
    (...args) => run('docker', [...composeArgs, ...args], { capture: true, timeout: 10000 }),
    (...args) => run('docker', args, { capture: true, timeout: 10000 }),
  )
  waitForBroker()
  // Exercise a second boot against the same volume. Never print a cookie or its digest.
  const cookie = () => capture('exec', '-T', '--user', 'rabbitmq', 'rabbitmq', 'sh', '-ec', `
    file=/var/lib/rabbitmq/.erlang.cookie
    test -s "$file"
    test -r "$file"
    test "$(stat -c %u "$file")" = "$(id -u)"
    case "$(stat -c %a "$file")" in 400|600) ;; *) exit 1 ;; esac
    sha256sum "$file"
  `)
  const initialCookie = cookie()
  compose('restart', 'rabbitmq')
  waitForBroker()
  assert.ok(initialCookie && initialCookie === cookie(), 'RabbitMQ cookie changed on restart')
  // Use the same scoped identities, commands and healthchecks as the coordinator.
  const image = config.services.php.image || project + '-php'
  config.services.php.image = image
  addCatalogServices(config, { migrator_password: migratorPassword, catalog_worker_password: workerPassword })
  const { ELASTICSEARCH_USERNAME, ELASTICSEARCH_USER_PASSWORD } = config.services.php.environment
  const overlay = join(directory, 'catalog.json')
  writeFileSync(overlay, JSON.stringify({ services: {
    php: { environment: { ELASTICSEARCH_USERNAME, ELASTICSEARCH_USER_PASSWORD } },
    ...Object.fromEntries(background.map(service => [service, { image }])),
    'catalog-worker': config.services['catalog-worker'],
    'catalog-maintenance': config.services['catalog-maintenance'],
  } }), { mode: 0o600 })
  composeArgs.push('-f', overlay)
  compose('up', '-d', '--no-build', '--wait', '--wait-timeout', '180', 'elasticsearch')
  prepareCatalogAccess({ directory, driver: { backup: new DockerBackup({}) } }, config.services,
    { Id: capture('ps', '--quiet', 'elasticsearch') })
  compose('up', '-d', '--no-build', '--wait', '--wait-timeout', '180', 'php', 'nginx')
  compose('exec', '-T', 'nginx', 'nginx', '-t')
  const nginxContainer = capture('ps', '--quiet', 'nginx')
  const apiPath = (environment.VITE_API_BASE_URL || '/api').replace(/\/+$/, '')
  if (apiPath !== '/api') {
    assert.match(apiPath, /^\/(?:[A-Za-z0-9_-]+\/)*[A-Za-z0-9_-]+$/, 'Use a same-origin API prefix for production')
    // Model the external proxy in an isolated container. The published image stays unchanged.
    const config = join(directory, 'nginx-prefix.conf')
    const original = readFileSync(join(frontend, 'nginx.conf'), 'utf8')
    writeFileSync(config, original.replace('    location = /api {', `    location ^~ ${apiPath}/ {
        proxy_set_header Host $http_host;
        proxy_pass http://127.0.0.1/api/;
    }

    location = /api {`))
    run('docker', ['cp', config, `${nginxContainer}:/etc/nginx/conf.d/default.conf`])
    compose('exec', '-T', 'nginx', 'nginx', '-t')
    compose('exec', '-T', 'nginx', 'nginx', '-s', 'reload')
  }

  for (const name of Object.keys(fixtures)) {
    run('docker', ['cp', join(directory, name), `${nginxContainer}:/usr/share/nginx/html/assets/${name}`])
  }
  if (containerNetwork) {
    run('docker', ['network', 'connect', `${project}_default`, hostname()])
    networkAttached = true
  }
  compose('exec', '-T', 'nginx', 'nginx', '-t')
  compose('exec', '-T', 'nginx', 'sh', '-c', 'test ! -e /usr/share/nginx/html/src && ! command -v node')
  compose('exec', '-T', 'php', 'sh', '-c', 'test ! -e .env && test ! -e auth.json && test ! -e var && test ! -e database/database.sqlite')
  compose('exec', '-T', 'php', 'php', '-r', 'exit(extension_loaded("pcntl") && function_exists("pcntl_async_signals") ? 0 : 1);')
  for (const appEnv of ['production', 'local']) {
    // The entrypoint's cached configuration would otherwise mask the APP_ENV override.
    compose('exec', '-T', '-e', `APP_ENV=${appEnv}`, '-e', 'TELESCOPE_ENABLED=true',
      '-e', 'APP_CONFIG_CACHE=/tmp/telescope-smoke-config.php', 'php', 'php', '-r', `
      require 'vendor/autoload.php';
      if (\\Composer\\InstalledVersions::isInstalled('laravel/telescope') || class_exists(\\Laravel\\Telescope\\Telescope::class)) {
        exit(1);
      }
      $app = require 'bootstrap/app.php';
      $kernel = $app->make(\\Illuminate\\Contracts\\Console\\Kernel::class);
      $kernel->bootstrap();
      if (!$app->environment('${appEnv}') || config('telescope.enabled') !== true) {
        exit(1);
      }
      foreach ($app['router']->getRoutes() as $route) {
        if (str_contains($route->getActionName(), 'Telescope')) {
          exit(1);
        }
      }
      exit(array_key_exists('telescope:prune', $kernel->all()) ? 1 : 0);
    `)
  }
  const fixture = JSON.parse(capture('exec', '-T', 'php', 'php', '-r', `
    require 'vendor/autoload.php';
    $app = require 'bootstrap/app.php';
    $app->make(\\Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();
    for ($i = 1; $i <= 31; $i++) {
      \\App\\Modules\\Catalog\\Domain\\Models\\Product::create([
        'name' => 'Stage 12.2 product '.$i, 'price' => 12.50,
        'category' => 'pizza', 'weight' => '0.500', 'description' => null,
      ]);
    }
    $user = \\App\\Modules\\Auth\\Domain\\Models\\User::create([
      'name' => 'Stage 12.2 user', 'email' => 'stage122@example.test',
      'password' => bin2hex(random_bytes(32)),
    ]);
    echo json_encode(['token' => app('tymon.jwt.auth')->fromUser($user), 'email' => $user->email]);
  `))
  assert.equal(capture('exec', '-T', 'postgres', 'psql', '-XAtqw', '-U', values.POSTGRES_USER, '-d', values.POSTGRES_DB,
    '-c', 'SELECT count(*) FROM public.catalog_search_state WHERE revision = 1 AND NOT processed AND NOT tombstone'), '31')
  console.log('Checking catalog projection and production workers')
  capture('run', '--rm', '--no-deps', '-T', 'catalog-maintenance')
  compose('up', '-d', '--no-build', '--no-deps', '--wait', '--wait-timeout', '180', 'catalog-worker', ...background)
  run('docker', [...composeArgs, 'exec', '-T', 'php', 'php', '-f', '/dev/stdin', '--', '/var/www/app'], {
    input: readFileSync(join(root, 'docker/release/release-readiness.php')), capture: true,
  })
  const address = containerNetwork ? 'nginx' : capture('port', 'nginx', '80')
  if (!containerNetwork) assert.match(address, /^127\.0\.0\.1:\d+$/)
  const search = await fetch(`http://${address}/api/products?q=stage`, { signal: AbortSignal.timeout(10000) })
  assert.equal(search.status, 200)
  assert.equal((await search.json()).meta.total, 31)
  // A healthy PID alone cannot prove that the worker can write to the alias.
  capture('exec', '-T', 'postgres', 'psql', '-Xqw', '-v', 'ON_ERROR_STOP=1',
    '-U', values.POSTGRES_USER, '-d', values.POSTGRES_DB, '-c',
    "UPDATE public.products SET description='projectionprobe' WHERE id=(SELECT min(id) FROM public.products)")
  const projectionDeadline = Date.now() + 30000
  while (true) {
    const response = await fetch(`http://${address}/api/products?q=projectionprobe`, { signal: AbortSignal.timeout(10000) })
    assert.equal(response.status, 200)
    if ((await response.json()).meta.total === 1) break
    assert.ok(Date.now() < projectionDeadline, 'Catalog worker did not index the updated product')
    await setTimeout(1000)
  }
  console.log('Catalog reindex, search and incremental projection verified')
  const testEnvironment = {
    ...environment, PRODUCTION_URL: `http://${address}`, PRODUCTION_FIXTURES: '1',
    PRODUCTION_TEST_TOKEN: fixture.token, PRODUCTION_TEST_USER_EMAIL: fixture.email,
    PRODUCTION_API_TEST_PATH: apiPath,
  }
  const check = file => run(process.execPath, ['--test', join(frontend, 'tests-production', file)], { env: testEnvironment })
  check('http.test.js')
  compose('stop', 'php')
  check('backend-down.test.js')
  // Check recovery after PHP recreation without restarting Nginx.
  compose('up', '-d', '--no-build', '--wait', '--wait-timeout', '180', '--force-recreate', 'php')
  const deadline = Date.now() + 35000
  while (true) {
    try {
      const response = await fetch(`${testEnvironment.PRODUCTION_URL}/up`, { signal: AbortSignal.timeout(6000) })
      if (response.status === 200) break
    } catch { /* DNS may still refer to the previous PHP container for up to 30 seconds. */ }
    assert.ok(Date.now() < deadline, 'API did not recover after PHP recreation')
    await setTimeout(500)
  }
  check('http.test.js')
  const phpLogs = capture('logs', '--no-color', 'php')
  const nginxLogs = capture('logs', '--no-color', 'nginx')
  assert.ok(!/ERROR|CRITICAL|Fatal error|Uncaught/.test(phpLogs), 'PHP logs contain application errors')
  const runtimeLogs = [phpLogs, nginxLogs, capture('logs', '--no-color', 'rabbitmq', 'redis',
    'minio', 'minio-init', 'postgres', 'elasticsearch', 'catalog-worker', ...background)].join('\n')
  for (const secret of [
    ...['php', 'catalog-worker', 'catalog-maintenance'].map(name => config.services[name].environment.ELASTICSEARCH_USER_PASSWORD),
    values.APP_KEY, values.JWT_SECRET, values.DB_PASSWORD, values.REDIS_PASSWORD,
    values.POSTGRES_PASSWORD, migratorPassword, workerPassword, values.ELASTICSEARCH_PASSWORD,
    values.RABBITMQ_PASSWORD, values.MINIO_ROOT_PASSWORD, values.MINIO_APP_PASSWORD, fixture.token,
  ]) {
    assert.ok(!runtimeLogs.includes(secret), 'Runtime logs contain a test secret')
  }
  console.log('PHP logs contain no application errors; test secrets are absent from service logs')
  if (exportImages) {
    const images = ['php', 'nginx'].map(service => ({
      id: run('docker', ['image', 'inspect', capture('images', '--quiet', service), '--format', '{{.Id}}'], { capture: true }),
      tag: `${process.env.CI_REGISTRY_IMAGE}/${service}:${process.env.CI_PIPELINE_ID}`,
    }))
    for (const { id, tag } of images) {
      assert.match(id, /^sha256:[a-f0-9]{64}$/)
      run('docker', ['tag', id, tag])
    }
    const reports = join(root, 'reports')
    mkdirSync(reports, { recursive: true })
    writeFileSync(join(reports, 'production-images.ids'), images.map(({ id }) => id).join('\n') + '\n')
    const archive = join(reports, 'production-images.tar')
    run('docker', ['save', '--output', archive, ...images.map(({ tag }) => tag)])
    run('gzip', ['-f', archive])
    console.log('Exported the tested production images without publishing them')
  }
} catch (error) {
  failed = true
  if (!Number.isInteger(error?.exitCode)) throw error
  console.error(error.message)
  process.exitCode = error.exitCode
} finally {
  // Only resources belonging to our generated project are removed, including its disposable DB.
  const cleanup = action => {
    try {
      action()
    } catch (error) {
      if (!failed) throw error
      console.error('Production integration cleanup failed after the original failure.')
    }
  }
  try {
    if (networkAttached) cleanup(() => run('docker', ['network', 'disconnect', `${project}_default`, hostname()]))
  } finally {
    try {
      if (ownsProject) cleanup(() => compose('down', '--volumes', '--remove-orphans'))
    } finally {
      cleanup(() => rmSync(directory, { recursive: true }))
    }
  }
}
