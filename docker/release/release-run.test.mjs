import assert from 'node:assert/strict'
import fs from 'node:fs'
import { tmpdir } from 'node:os'
import { join, resolve } from 'node:path'
import { spawn, spawnSync } from 'node:child_process'
import test from 'node:test'
import { fileURLToPath } from 'node:url'
import { DockerBackup } from './backup-docker.mjs'
import { create } from './manifest.mjs'
import { jsonHash } from './coordinator.mjs'
import { identity, initialState } from './state.mjs'
import { atReleaseStage, DockerCoordinator, writerOrder } from './coordinator-docker.mjs'
import { applicationServices, infrastructureServices, descriptor } from './release-runtime.mjs'
import { releaseFailureDiagnostic } from './deploy-bundle.mjs'
import { container } from './release-test-support.mjs'

const coordinator = new URL('./coordinator.mjs', import.meta.url).href
const continuation = new URL('./release-run.mjs', import.meta.url).href
const support = new URL('./release-test-support.mjs', import.meta.url).href
const manifest = create({ CI_COMMIT_SHA: 'c6f00d3ddd5c07e6a1cfbddae0e13eaf7c1d347c', CI_PIPELINE_ID: '3128498011', PHP_IMAGE: 'registry.example.test/pizza/php@sha256:' + 'b'.repeat(64), NGINX_IMAGE: 'registry.example.test/pizza/nginx@sha256:' + 'c'.repeat(64) })
const baseline = { ...initialState('pizza-backup-test'), revision: 10, current: { ...manifest, pipeline_id: '122' } }
function read(directory) { return JSON.parse(fs.readFileSync(join(directory, 'fixture.json'), 'utf8')) }
function change(directory, patch) { fs.writeFileSync(join(directory, 'fixture.json'), JSON.stringify({ ...read(directory), ...patch })) }
function state(directory) { return JSON.parse(fs.readFileSync(join(directory, 'state.json'), 'utf8')) }
function execute(directory, operation = 'continueRelease', code = '', repair = false) {
  const result = spawnSync('sh', ['-ec', 'exec 9<"$TEST_DIRECTORY";flock -n -x 9;exec node --input-type=module -e "$TEST_CODE"'], {
    encoding: 'utf8', timeout: read(directory).database?.docker ? 90000 : 20000, env: { PATH: process.env.PATH, TEST_DIRECTORY: directory, TEST_CODE: `
      import fs from 'node:fs';
      import {fixtureFailure} from ${JSON.stringify(new URL('./release-test-diagnostics.mjs', import.meta.url).href)};
      import {releaseFailureDiagnostic} from ${JSON.stringify(new URL('./deploy-bundle.mjs', import.meta.url).href)};
      import {backupRelease} from ${JSON.stringify(coordinator)};
      import {restoreRelease} from ${JSON.stringify(new URL('./restore-release.mjs', import.meta.url).href)};
      import {FakeRestoreData} from ${JSON.stringify(new URL('./restore-test-support.mjs', import.meta.url).href)};
      import {recoverRelease} from ${JSON.stringify(new URL('./recovery.mjs', import.meta.url).href)};
      import {continueRelease} from ${JSON.stringify(continuation)};
      import {FakeReleaseDriver} from ${JSON.stringify(support)};
      const directory=process.env.TEST_DIRECTORY;
      const driver=new FakeReleaseDriver(directory+'/fixture.json');
      import {DockerCoordinator} from ${JSON.stringify(new URL('./coordinator-docker.mjs', import.meta.url).href)};
      if (driver.read().database) (${postgresFixtureDriver})(driver, DockerCoordinator);
      const manifest=${JSON.stringify(manifest)};
      ${code}
      try { await ${operation}(directory,manifest,'unused-bundle','unused-runtime',directory+'/backup',driver,${JSON.stringify(repair)}) }
      catch(error) {process.stderr.write(releaseFailureDiagnostic(error.message) ?? fixtureFailure(error, '${operation}'));process.exitCode=1}
    ` },
  })
  if (result.error) throw result.error
  return result
}
async function fixture(run, password = 'public-fixture', setup) {
  const directory = fs.mkdtempSync(join(tmpdir(), 'pizza-release-run-'))
  try {
    fs.mkdirSync(join(directory, 'backup'), { mode: 0o700 })
    fs.writeFileSync(join(directory, 'state.json'), JSON.stringify(baseline), { mode: 0o600 })
    const env = { APP_ENV: 'production', APP_DEBUG: 'false', DB_CONNECTION: 'pgsql', DB_HOST: 'postgres', DB_PORT: '5432', DB_DATABASE: 'pizza', DB_USERNAME: 'pizza', DB_PASSWORD: password }
    const names = [...infrastructureServices, ...applicationServices, 'minio-init']
    const compose = { name: baseline.project, services: Object.fromEntries(names.map(name => [name, { image: name === 'nginx' ? manifest.images.nginx : manifest.images.php,
      environment: name === 'nginx' ? {} : env, healthcheck: { test: ['CMD', 'true'] }, networks: { default: null } }])), networks: { default: { name: 'pizza-backup-test_default' } } }
    compose.services.postgres.environment = { ...env, POSTGRES_DB: env.DB_DATABASE, POSTGRES_USER: env.DB_USERNAME, POSTGRES_PASSWORD: password }
    fs.writeFileSync(join(directory, 'fixture.json'), JSON.stringify({ calls: [], stops: [], counter: 100, compose,
      containers: Object.fromEntries(names.map((name, index) => [name, container(name, compose.services[name], index + 1)])),
      writers: writerOrder.filter(service => names.includes(service)).map((service, index) => ({ id: (index + 1).toString(16).padStart(64, '0'), service, image: 'sha256:' + 'e'.repeat(64), started_at: 'initial', running: true, exit_code: 0, oom: false })) }))
    if (setup) change(directory, setup(directory))
    const result = execute(directory, 'backupRelease')
    assert.equal(result.status, 0, result.stderr)
    change(directory, { calls: [] })
    await run(directory)
  } finally { fs.rmSync(directory, { recursive: true }) }
}
function folder(directory) { return join(directory, fs.readdirSync(directory).find(name => name.startsWith('launch-')) || 'absent-launch') }

test('confirmed backup -> migration -> gated services -> health -> atomic current/previous and release_succeeded', () => fixture(directory => {
  const result = execute(directory)
  assert.equal(result.status, 0, result.stderr)
  const stored = state(directory), data = read(directory)
  assert.equal(stored.operation, null)
  assert.deepEqual(stored.current, manifest)
  assert.deepEqual(stored.previous, baseline.current)
  const calls = data.calls
  assert.ok(calls.indexOf('after-migration') < calls.indexOf('start:minio'))
  assert.ok(calls.indexOf('minio-app-identity') < calls.indexOf('start:php'))
  assert.ok(calls.indexOf('minio-app-identity') < calls.indexOf('start:report-worker'))
  assert.ok(calls.indexOf('schema-status') < calls.indexOf('dependencies'))
  assert.ok(calls.indexOf('dependencies') < calls.indexOf('start:report-worker'))
  assert.ok(calls.indexOf('after-start:report-scheduler') < calls.indexOf('start:nginx'))
  assert.ok(calls.indexOf('api') < calls.indexOf('cleanup'))
  assert.equal(JSON.parse(fs.readFileSync(join(folder(directory), 'release-succeeded.json'))).event, 'release_succeeded')
  assert.equal(fs.statSync(join(folder(directory), 'compose.json')).mode & 0o777, 0o600)
  assert.equal(fs.readFileSync(join(folder(directory), 'plan.json'), 'utf8').includes('public-fixture'), false)
  const identityReceipt = JSON.parse(fs.readFileSync(join(folder(directory), 'minio-identity-completed.json'), 'utf8'))
  assert.equal(identityReceipt.operation_id, JSON.parse(fs.readFileSync(join(folder(directory), 'plan.json'), 'utf8')).operation_id)
  assert.equal(JSON.stringify(identityReceipt).includes('MINIO_APP_PASSWORD'), false)
  const bytes = fs.readFileSync(join(directory, 'state.json'), 'utf8')
  change(directory, { calls: [] })
  assert.equal(execute(directory).status, 0)
  assert.equal(fs.readFileSync(join(directory, 'state.json'), 'utf8'), bytes)
  assert.equal(read(directory).calls.some(call => call.startsWith('start:') || call.startsWith('create:') || call === 'migration'), false)
}))

function brokenSchedulerFixture(directory) {
  const value = read(directory)
  const compose = fs.readFileSync(new URL('../../docker-compose.prod.yml', import.meta.url), 'utf8')
  const literal = compose.split(/\r?\n/).find(line => line.includes('/proc/1/task/1/children'))
  assert.ok(literal)
  value.compose.services['report-scheduler'].healthcheck.test = ['CMD', 'php', '-r',
    literal.trim().slice(3, -1).replaceAll('$$', '$').replace(/\$(?:pid|args)\b/g, '')]
  // Model the defect in the already-rendered candidate config, not a config change after launch.
  value.unhealthy = 'report-scheduler'
  value.queued = true
  return value
}

test('MinIO identity setup failure leaves the release pending and does not start PHP', () => fixture(directory => {
  change(directory, { minio_identity_exit: 1 })
  assert.equal(execute(directory).status, 1)
  assert.notEqual(state(directory).operation, null)
  assert.equal(read(directory).calls.includes('start:php'), false)
  assert.equal(fs.existsSync(join(folder(directory), 'minio-identity-completed.json')), false)
}))

test('SIGKILL after MinIO identity setup safely replays setup before application startup', () => fixture(directory => {
  change(directory, { kill: 'after-minio-app-identity' })
  assert.equal(execute(directory).signal, 'SIGKILL')
  assert.equal(fs.existsSync(join(folder(directory), 'minio-identity-completed.json')), false)
  change(directory, { kill: null })
  assert.equal(execute(directory).status, 0)
  const calls = read(directory).calls
  assert.equal(calls.filter(call => call === 'minio-app-identity').length, 2)
  assert.ok(calls.indexOf('minio-app-identity') < calls.indexOf('start:php'))
}))

function schedulerRepairFixture(run) {
  return fixture(directory => run(directory), 'public-fixture', brokenSchedulerFixture)
}

for (const interruption of [null, 'after-stop:report-scheduler', 'after-remove:report-scheduler', 'after-create:report-scheduler',
  'after-start:report-scheduler', 'after-start:nginx']) {
  test(`scheduler healthcheck repair preserves migration, original journal and queue (${interruption ?? 'uninterrupted'})`,
    () => schedulerRepairFixture(directory => {
      assert.equal(execute(directory).status, 1)
      assert.equal(state(directory).operation.phase, 'starting')
      const launch = folder(directory)
      const original = Object.fromEntries(['compose.json', 'plan.json', 'migration-completed.json',
        'created-report-scheduler.json', 'started-report-scheduler.json'].map(name => [name, fs.readFileSync(join(launch, name), 'utf8')]))
      const old = read(directory).containers['report-scheduler'].Id
      assert.equal(execute(directory).status, 1)
      if (interruption) {
        change(directory, { kill: interruption })
        assert.equal(execute(directory, 'continueRelease', '', true).signal, 'SIGKILL')
        change(directory, { kill: null })
      }
      const result = execute(directory, 'continueRelease', '', true)
      assert.equal(result.status, 0, result.stderr)
      const stored = read(directory)
      assert.equal(state(directory).operation, null)
      assert.deepEqual(state(directory).current, manifest)
      assert.equal(stored.queued, true)
      assert.notEqual(stored.containers['report-scheduler'].Id, old)
      assert.equal(stored.calls.filter(call => call === 'migration').length, 1)
      assert.equal(stored.calls.filter(call => call === 'remove:report-scheduler').length, 1)
      assert.equal(stored.calls.includes('queues'), false)
      for (const [name, bytes] of Object.entries(original)) assert.equal(fs.readFileSync(join(launch, name), 'utf8'), bytes)
      assert.ok(fs.existsSync(join(launch, 'release-succeeded.json')))
      assert.equal(execute(directory, 'continueRelease', '', true).status, 0)
    }))
}

test('scheduler healthcheck repair rejects unrelated unhealthy probe', () => fixture(directory => {
  change(directory, { unhealthy: 'report-scheduler' })
  assert.equal(execute(directory).status, 1)
  const launch = folder(directory)
  const before = Object.fromEntries(fs.readdirSync(launch).filter(name => name.endsWith('.json'))
    .map(name => [name, fs.readFileSync(join(launch, name), 'utf8')]))
  const scheduler = read(directory).containers['report-scheduler']
  const result = execute(directory, 'continueRelease', '', true)
  assert.equal(result.status, 1)
  assert.match(result.stderr, /SCHEDULER_REPAIR_NOT_APPLICABLE/)
  const after = read(directory)
  assert.equal(after.containers['report-scheduler'].Id, scheduler.Id)
  assert.equal(after.containers['report-scheduler'].State.Running, scheduler.State.Running)
  assert.equal(after.calls.some(call => ['stop:report-scheduler', 'remove:report-scheduler'].includes(call)), false)
  assert.equal(fs.existsSync(join(launch, 'scheduler-healthcheck-repair.json')), false)
  assert.deepEqual(Object.fromEntries(fs.readdirSync(launch).filter(name => name.endsWith('.json'))
    .map(name => [name, fs.readFileSync(join(launch, name), 'utf8')])), before)
}))

test('scheduler healthcheck repair rejects a substituted manifest before Docker inspection', () => schedulerRepairFixture(directory => {
  assert.equal(execute(directory).status, 1)
  const launch = folder(directory)
  const before = Object.fromEntries(fs.readdirSync(launch).filter(name => name.endsWith('.json'))
    .map(name => [name, fs.readFileSync(join(launch, name), 'utf8')]))
  const callsBefore = read(directory).calls.length
  const result = execute(directory, 'continueRelease', "manifest.pipeline_id='3128498012';", true)
  assert.equal(result.status, 1)
  assert.equal(read(directory).calls.length, callsBefore)
  assert.equal(fs.existsSync(join(launch, 'scheduler-healthcheck-repair.json')), false)
  assert.deepEqual(Object.fromEntries(fs.readdirSync(launch).filter(name => name.endsWith('.json'))
    .map(name => [name, fs.readFileSync(join(launch, name), 'utf8')])), before)
}))

for (const failure of ['restore', 'create:release-migration', 'start:release-migration', 'migration', 'start:minio', 'create:php', 'start:php', 'schema-status', 'dependencies',
  'create:report-worker', 'start:report-worker', 'create:outbox-worker', 'start:outbox-worker', 'create:report-scheduler', 'start:report-scheduler', 'create:nginx', 'start:nginx', 'api']) {
  test(`${failure} never records success and can safely continue the same operation`, () => fixture(directory => {
    change(directory, { fail: failure })
    const result = execute(directory)
    assert.equal(result.status, 1, result.stderr)
    assert.notEqual(state(directory).operation, null)
    assert.deepEqual(state(directory).current, baseline.current)
    assert.equal(fs.existsSync(join(folder(directory), 'release-succeeded.json')), false)
    change(directory, { fail: null })
    const retry = execute(directory)
    assert.equal(retry.status, 0, retry.stderr)
    assert.equal(state(directory).operation, null)
    assert.equal(read(directory).calls.filter(call => call === 'start:release-migration').length, failure === 'start:release-migration' ? 2 : 1)
  }))
}

for (const point of ['after-create:release-migration', 'after-start:release-migration', 'after-migration', 'after-start:minio', 'after-create:php', 'after-start:php', 'after-start:report-worker', 'after-start:nginx', 'after-cleanup']) {
  test(`SIGKILL ${point} resumes observed containers without replaying a migration or start`, () => fixture(directory => {
    change(directory, { kill: point })
    assert.notEqual(execute(directory).status, 0)
    const started = read(directory).calls.filter(call => call.startsWith('start:'))
    change(directory, { kill: null })
    const retry = execute(directory)
    assert.equal(retry.status, 0, retry.stderr)
    const calls = read(directory).calls
    for (const call of started) assert.equal(calls.filter(item => item === call).length, 1)
    assert.equal(state(directory).operation, null)
  }))
}

for (const name of [...infrastructureServices, ...applicationServices]) {
  test(`unhealthy ${name} blocks success and downstream writers`, () => fixture(directory => {
    if (['postgres', 'redis', 'rabbitmq'].includes(name)) {
      const value = read(directory);value.containers[name].State.Health.Status = 'unhealthy';change(directory, value)
    } else change(directory, { unhealthy: name })
    assert.equal(execute(directory).status, 1)
    assert.notEqual(state(directory).operation, null)
    assert.deepEqual(state(directory).current, baseline.current)
    if (name !== 'nginx') assert.equal(read(directory).calls.includes('start:nginx'), false)
    if (['postgres', 'redis', 'rabbitmq', 'minio', 'php'].includes(name)) assert.equal(read(directory).calls.includes('start:report-worker'), false)
  }))
}

test('failed/partial migration is never rerun and no application starts', () => fixture(directory => {
  change(directory, { migration_exit: 75 })
  assert.equal(execute(directory).status, 1)
  assert.equal(state(directory).operation.phase, 'migrating')
  assert.equal(read(directory).calls.includes('start:minio'), false)
  change(directory, { migration_exit: 0 })
  // Docker wait must return the persisted failure, regardless of new settings.
  assert.equal(execute(directory).status, 1)
  assert.equal(read(directory).calls.filter(call => call === 'start:release-migration').length, 1)
}))

for (const problem of ['replacement', 'restart', 'oom', 'runtime', 'deleted-task', 'frozen-config']) {
  test(`${problem} after interruption fails closed`, () => fixture(directory => {
    change(directory, { fail: 'schema-status' })
    assert.equal(execute(directory).status, 1)
    const value = read(directory);value.fail = null
    if (problem === 'replacement') value.containers.php.Id = 'f'.repeat(64)
    if (problem === 'restart') value.containers.php.State.StartedAt = 'restarted'
    if (problem === 'oom') value.containers.php.State.OOMKilled = true
    if (problem === 'runtime') value.configuration = true
    if (problem === 'deleted-task') delete value.containers['release-migration']
    change(directory, value)
    if (problem === 'frozen-config') fs.appendFileSync(join(folder(directory), 'compose.json'), 'broken')
    const before = fs.readFileSync(join(directory, 'state.json'), 'utf8')
    assert.equal(execute(directory).status, 1)
    assert.equal(fs.readFileSync(join(directory, 'state.json'), 'utf8'), before)
    assert.equal(read(directory).calls.includes('start:report-worker'), false)
  }))
}

for (const phase of ['migrating', 'migrated', 'starting', 'verified', 'committed']) {
  test(`SIGKILL after state publication ${phase} resumes without changing previous prematurely`, () => fixture(directory => {
    const code = `const rename=fs.renameSync;fs.renameSync=(src,dst)=>{const value=JSON.parse(fs.readFileSync(src));const selected=dst===directory+'/state.json'&&${JSON.stringify(phase)}===(value.operation?.phase??'committed');const result=rename(src,dst);if(selected)process.kill(process.pid,'SIGKILL');return result};`
    assert.notEqual(execute(directory, 'continueRelease', code).status, 0)
    const retry = execute(directory)
    assert.equal(retry.status, 0, retry.stderr)
    assert.deepEqual(state(directory).previous, baseline.current)
    assert.equal(read(directory).calls.filter(call => call === 'start:release-migration').length, 1)
  }))
}

for (const phase of ['migrating', 'migrated', 'starting', 'verified', 'committed']) {
  test(`failed persistence of ${phase} never reports success and safely resumes`, () => fixture(directory => {
    const code = `const rename=fs.renameSync;fs.renameSync=(src,dst)=>{const value=JSON.parse(fs.readFileSync(src));if(dst===directory+'/state.json'&&${JSON.stringify(phase)}===(value.operation?.phase??'committed'))throw new Error('controlled');return rename(src,dst)};`
    assert.equal(execute(directory, 'continueRelease', code).status, 1)
    assert.deepEqual(state(directory).current, baseline.current)
    const retry = execute(directory)
    assert.equal(retry.status, 0, retry.stderr)
    assert.equal(read(directory).calls.filter(call => call === 'start:release-migration').length, 1)
  }))
}

test('cleanup failure is retryable after commit without repeating migration/start or claiming success', () => fixture(directory => {
  change(directory, { fail: 'cleanup' })
  const failed = execute(directory)
  assert.equal(failed.status, 1)
  assert.match(failed.stderr, /\[coordinator\] stage=post-commit-finalization$/)
  assert.equal(state(directory).operation, null)
  assert.equal(fs.existsSync(join(folder(directory), 'release-succeeded.json')), false)
  change(directory, { fail: null, calls: [] })
  assert.equal(execute(directory).status, 0)
  assert.equal(read(directory).calls.some(call => call.startsWith('start:') || call === 'migration'), false)
}))

test('backup corruption and a different candidate are refused before migration or starts', () => fixture(directory => {
  const copy = fs.readdirSync(join(directory, 'backup')).find(name => /^[a-f0-9]{64}$/.test(name))
  fs.appendFileSync(join(directory, 'backup', copy, 'minio.zip'), 'corrupted')
  const before = fs.readFileSync(join(directory, 'state.json'), 'utf8')
  assert.equal(execute(directory).status, 1)
  assert.equal(fs.readFileSync(join(directory, 'state.json'), 'utf8'), before)
  assert.equal(read(directory).calls.some(call => call.startsWith('start:') || call === 'migration'), false)
  assert.equal(execute(directory, 'continueRelease', "manifest.pipeline_id='999';").status, 1)
}))

test('a new run cannot skip backup_ready or invent a missing launch journal', () => fixture(directory => {
  for (const phase of ['prepared', 'images_ready', 'quiescing', 'quiesced', 'migrating', 'migrated', 'starting', 'verified']) {
    const value = state(directory);value.operation.phase = phase;fs.writeFileSync(join(directory, 'state.json'), JSON.stringify(value))
    change(directory, { calls: [] })
    assert.equal(execute(directory).status, 1)
    assert.equal(read(directory).calls.some(call => call.startsWith('start:') || call === 'migration'), false)
  }
}))

test('inspection treats an unspecified OOM-disable flag as false, while detecting true and other settings', () => {
  const item = container('php'), original = descriptor(item)
  item.HostConfig.OomKillDisable = false
  assert.deepEqual(descriptor(item), original)
  item.HostConfig.OomKillDisable = true
  assert.notDeepEqual(descriptor(item), original)
  item.HostConfig.OomKillDisable = false;item.HostConfig.Privileged = true
  assert.notDeepEqual(descriptor(item), original)
})

test('literal dollar credentials match the source DB and frozen candidate environment', () => fixture(directory => {
  const result = execute(directory)
  assert.equal(result.status, 0, result.stderr)
  assert.ok(read(directory).containers.php.Config.Env.includes('DB_PASSWORD=dollar$value'))
}, 'dollar$$value'))

test('concurrent continue command is rejected by the common lock before any action', () => fixture(async directory => {
  const holder = spawn('sh', ['-ec', 'exec 9<"$TEST_DIRECTORY";flock -n -x 9;echo locked;read done'], {
    env: { PATH: process.env.PATH, TEST_DIRECTORY: directory }, stdio: ['pipe', 'pipe', 'pipe'],
  })
  try {
    await new Promise((resolve, reject) => { holder.stdout.once('data', resolve);holder.once('error', reject);holder.once('exit', () => reject(new Error('Lock holder exited'))) })
    const before = fs.readFileSync(join(directory, 'state.json'), 'utf8')
    const shell = fileURLToPath(new URL('./release.sh', import.meta.url))
    const result = spawnSync('sh', [shell, 'continue', directory, 'unused', 'unused', 'unused', 'unused', join(directory, 'backup')], { encoding: 'utf8' })
    assert.equal(result.status, 1)
    assert.equal(fs.readFileSync(join(directory, 'state.json'), 'utf8'), before)
    assert.deepEqual(read(directory).calls, [])
  } finally {
    const exited = new Promise(resolve => holder.once('exit', resolve));holder.stdin.end('done\n');await exited
  }
}))

test('health timeout leaves migrating and never launches a migration or any application writer', () => fixture(directory => {
  const value = read(directory);value.containers.postgres.State.Health.Status = 'starting';change(directory, value)
  const code = 'const now=Date.now();let tick=0;Date.now=()=>now+200000*tick++;'
  assert.equal(execute(directory, 'continueRelease', code).status, 1)
  assert.equal(state(directory).operation.phase, 'migrating')
  assert.equal(read(directory).calls.some(call => call.startsWith('start:')), false)
}))

test('failure to publish success receipt after commit can finish without replaying work', () => fixture(directory => {
  const code = `const link=fs.linkSync;fs.linkSync=(src,dst)=>{if(dst.endsWith('/release-succeeded.json'))throw new Error('controlled');return link(src,dst)};`
  assert.equal(execute(directory, 'continueRelease', code).status, 1)
  assert.equal(state(directory).operation, null)
  assert.equal(fs.existsSync(join(folder(directory), 'release-succeeded.json')), false)
  change(directory, { calls: [] })
  assert.equal(execute(directory).status, 0)
  assert.equal(read(directory).calls.some(call => call.startsWith('start:') || call === 'migration'), false)
}))

for (const role of ['php', 'release-migration']) {
  test(`a changed ${role} StartedAt during initialization cannot be accepted as healthy`, () => fixture(directory => {
    const code = `const inspect=driver.backup.inspect;let changed=false;driver.backup.inspect=id=>{
      const item=inspect(id);
      if(!changed&&item.Config.Labels['com.docker.compose.service']===${JSON.stringify(role)}&&item.State.Running){
        changed=true;const value=driver.read();value.containers[${JSON.stringify(role)}].State.StartedAt='restarted-before-health';driver.write(value);
      }
      return item;
    };`
    assert.equal(execute(directory, 'continueRelease', code).status, 1)
    assert.notEqual(state(directory).operation, null)
    assert.deepEqual(state(directory).current, baseline.current)
    assert.equal(fs.existsSync(join(folder(directory), 'release-succeeded.json')), false)
  }))
}

test('a source PHP database different from the backed-up PostgreSQL is rejected before migration', () => fixture(directory => {
  const value = read(directory)
  value.containers.php.Config.Env = value.containers.php.Config.Env.map(item => item.startsWith('DB_DATABASE=') ? 'DB_DATABASE=other-database' : item)
  change(directory, value)
  assert.equal(execute(directory).status, 1)
  assert.equal(state(directory).operation.phase, 'backup_ready')
  assert.equal(read(directory).calls.some(call => call.startsWith('start:') || call === 'migration'), false)
}))

function runCli(directory, command = 'continue') {
  fs.writeFileSync(join(directory, 'manifest.json'), JSON.stringify(manifest))
  const sources = read(directory).containers
  fs.writeFileSync(join(directory, 'settings.json'), JSON.stringify({ schema_version: 1, project: baseline.project,
    postgres_container: sources.postgres.Id, minio_container: sources.minio.Id, utility_image: 'sha256:' + 'e'.repeat(64), reserve_bytes: 67108864 }))
  const bin = join(directory, 'bin');fs.mkdirSync(bin)
  const shim = join(bin, 'docker.mjs')
  fs.writeFileSync(shim, `
    import {FakeReleaseDriver} from ${JSON.stringify(support)};
    const driver=new FakeReleaseDriver(${JSON.stringify(join(directory, 'fixture.json'))});
    const args=process.argv.slice(2);
    try {
      let output;
      if(args[0]==='version')output=JSON.stringify({Os:'linux',Arch:'amd64'});
      else if(args[0]==='image')output=JSON.stringify([{Id:driver.image(args.at(-1)),RepoDigests:[args.at(-1)],Os:'linux',Architecture:'amd64'}]);
      else if(args[0]==='inspect'){
        if(args.length>2)driver.hit('inspect-batch');
        output=JSON.stringify(driver.backup.inspectMany(args.slice(1)));
      }
      else if(args[0]==='compose'&&args.includes('config'))output=JSON.stringify(driver.check());
      else if(args[0]==='run'&&args.includes('pg_restore')){driver.hit('toc');output='';}
      else output=driver.run(args);
      process.stdout.write(output??'');
    }catch{process.stderr.write('PRIVATE_DOCKER_CANARY\\n');process.exitCode=1;}
  `)
  const quote = value => "'" + value.replaceAll("'", "'\"'\"'") + "'"
  fs.writeFileSync(join(bin, 'docker'), `#!/bin/sh\nexec ${quote(process.execPath)} -- ${quote(shim)} "$@"\n`, { mode: 0o700 })
  const script = fileURLToPath(new URL('./release.sh', import.meta.url))
  const args = [script, command, directory, join(directory, 'manifest.json'), 'unused-bundle', 'unused-runtime', join(directory, 'settings.json'), join(directory, 'backup')]
  return spawnSync('sh', args, { encoding: 'utf8', timeout: 90000, env: { PATH: `${bin}:${process.env.PATH}`, HOME: directory } })
}

test('release.sh continue executes the CLI to release_succeeded with fake Docker, without module-cycle deadlock', () => fixture(directory => {
  change(directory, { fail: 'create:release-migration' })
  assert.equal(execute(directory).status, 1)
  change(directory, { fail: null })
  const result = runCli(directory)
  assert.equal(result.status, 0, JSON.stringify({ error: result.error?.message, stderr: result.stderr, phase: state(directory).operation?.phase, lastCalls: read(directory).calls.slice(-8) }))
  assert.equal(JSON.parse(result.stdout).event, 'release_succeeded')
  assert.equal(state(directory).operation, null)
  assert.ok(read(directory).calls.includes('inspect-batch'))
  assert.equal(result.stdout.includes('public-fixture'), false)
}))

test('batched release inspection requires exactly the requested container identities', () => {
  const ids = ['a'.repeat(64), 'b'.repeat(64)]
  const backup = new DockerBackup({})
  let response = [{ Id: ids[1] }, { Id: ids[0] }]
  backup.run = args => {
    assert.deepEqual(args, ['inspect', ...ids])
    return JSON.stringify(response)
  }
  assert.deepEqual(backup.inspectMany([]), [])
  assert.deepEqual(backup.inspectMany(ids), response)
  for (response of [[{ Id: ids[0] }], [{ Id: ids[0] }, { Id: ids[0] }], [{ Id: ids[0] }, { Id: 'c'.repeat(64) }]]) {
    assert.throws(() => backup.inspectMany(ids), { message: 'RELEASE_INVENTORY_MISMATCH' })
  }
  assert.throws(() => backup.inspectMany([ids[0], ids[0]]), { message: 'RELEASE_INVENTORY_MISMATCH' })
})

for (const [command, setup] of [['continue', fixture], ['repair-scheduler-healthcheck', schedulerRepairFixture]]) {
  test(`release.sh ${command} reports a fixed post-commit diagnostic without Docker output`, () => setup(directory => {
    const repair = command === 'repair-scheduler-healthcheck'
    if (repair) {
      assert.equal(execute(directory).status, 1)
      assert.equal(state(directory).operation.phase, 'starting')
    }
    change(directory, { fail: 'cleanup' })
    assert.equal(execute(directory, 'continueRelease', '', repair).status, 1)
    assert.deepEqual(state(directory).current, manifest)
    assert.equal(state(directory).operation, null)
    assert.equal(fs.existsSync(join(folder(directory), 'release-succeeded.json')), false)
    change(directory, { calls: [] })
    const result = runCli(directory, command)
    assert.equal(result.error, undefined)
    assert.equal(result.status, 1)
    assert.equal(result.stdout, '')
    assert.equal(result.stderr, 'Production release failed [coordinator] stage=post-commit-finalization\n' +
      'Release continuation failed: verify phase, operation journal, configuration, images and service status.\n')
    assert.ok(read(directory).calls.includes('cleanup'))
    assert.equal(read(directory).calls.some(call => call === 'migration' || call.startsWith('start:')), false)
  }))
}

test('split continuation keeps the operation lock and binds an interrupted release to the entire credential contract', () => fixture(directory => {
  const before = state(directory)
  assert.match(before.operation.configuration_sha256, /^[a-f0-9]{64}$/)
  const locked = spawnSync('sh', ['-ec', 'exec 9<"$1"; flock -n -x 9; sh "$2" continue "$1" unused unused unused unused "$1/backup"', 'sh',
    directory, fileURLToPath(new URL('./release.sh', import.meta.url))], { encoding: 'utf8' })
  assert.equal(locked.status, 1)
  assert.deepEqual(state(directory), before)
  assert.deepEqual(read(directory).calls, [])

  change(directory, { fail: 'start:php' })
  assert.equal(execute(directory).status, 1)
  const interrupted = state(directory), value = read(directory)
  assert.equal(interrupted.operation.phase, 'starting')
  assert.equal(interrupted.operation.configuration_sha256, before.operation.configuration_sha256)
  assert.ok(value.containers['release-migration'].Config.Env.includes('DB_USERNAME=pizza_migrator'))
  const original = structuredClone(value.compose)
  value.compose.postgresCredentials.target.catalog_worker_password += '-changed'
  change(directory, { compose: value.compose, fail: null, calls: [] })
  assert.equal(execute(directory).status, 1)
  assert.deepEqual(state(directory), interrupted)
  assert.deepEqual(read(directory).calls, ['check'])
  change(directory, { compose: original, calls: [] })
  const retry = execute(directory)
  assert.equal(retry.status, 0, retry.stderr)
  assert.equal(read(directory).calls.includes('migration'), false)
  for (const name of applicationServices.filter(name => name !== 'nginx')) {
    const env = read(directory).containers[name].Config.Env
    assert.ok(env.includes('DB_USERNAME=pizza_runtime') && env.includes('DB_PASSWORD=split-runtime'))
    assert.ok(!env.some(entry => /split-migrator|split-catalog|public-fixture/.test(entry)))
  }
  assert.deepEqual(state(directory).current, manifest)
  for (const name of ['state.json', ...fs.readdirSync(directory).filter(name => name.startsWith('quiesce-')),
    ...fs.readdirSync(folder(directory)).filter(name => name !== 'compose.json').map(name => join(folder(directory), name))]) {
    const contents = fs.readFileSync(resolve(directory, name), 'utf8')
    assert.doesNotMatch(contents, /split-runtime|split-migrator|split-catalog|public-fixture/)
  }
}, 'public-fixture', directory => {
  const value = read(directory)
  value.compose.postgresCredentials = { version: 1, source: { mode: 'prepared' }, target: {
    mode: 'split', runtime_password: 'split-runtime', migrator_password: 'split-migrator', catalog_worker_password: 'split-catalog',
  } }
  for (const name of applicationServices.filter(name => name !== 'nginx')) {
    value.containers[name].Config.Labels['pizza.postgres-credentials'] = 'prepared'
    Object.assign(value.compose.services[name].environment, { DB_USERNAME: 'pizza_runtime', DB_PASSWORD: 'split-runtime' })
  }
  return value
}))

function searchCandidate(directory) {
  const value = read(directory), id = identity(baseline.current)
  const folder = join(directory, 'launch-' + id + '-5')
  fs.mkdirSync(folder)
  const write = (file, body) => fs.writeFileSync(join(folder, file), JSON.stringify(body))
  write('compose.json', value.compose)
  write('plan.json', { project: baseline.project, operation_id: id, compose_sha256: jsonHash(value.compose) })
  write('release-succeeded.json', { revision: 10, project: baseline.project, release_id: id })
  value.compose.services.elasticsearch = { image: 'docker.elastic.co/elasticsearch/elasticsearch:9.6.0@sha256:' + 'a'.repeat(64),
    volumes: [{ type: 'volume', source: 'search_data', target: '/usr/share/elasticsearch/data' }], healthcheck: { test: ['CMD', 'true'] } }
  value.compose.volumes = { search_data: { name: 'pizza-backup-test_search_data' } }
  for (const name of applicationServices) value.containers[name].Image = baseline.current.images[name === 'nginx' ? 'nginx' : 'php'].split('@')[1]
  for (const writer of value.writers) {
    const item = value.containers[writer.service]
    writer.id = item.Id
    writer.image = item.Image
  }
  return { compose: value.compose, searchVolumes: {}, containers: value.containers, writers: value.writers }
}

test('Elasticsearch introduction after backup, resume and reuse on next release', () => fixture(directory => {
  assert.ok(!read(directory).containers.elasticsearch)
  const run = (operation, setup = '') => {
    const result = execute(directory, operation, setup)
    assert.equal(result.status, 0, result.stderr)
  }
  run('continueRelease')
  const first = read(directory), id = first.containers.elasticsearch.Id
  assert.ok(first.calls.indexOf('start:elasticsearch') < first.calls.indexOf('migration'))
  run('continueRelease')
  const next = 'manifest.pipeline_id = "3128498012";'
  run('backupRelease', next)
  run('continueRelease', next)
  assert.equal(read(directory).containers.elasticsearch.Id, id)
  assert.equal(read(directory).calls.filter(call => call === 'create:elasticsearch').length, 1)
}, 'public-fixture', searchCandidate))

test('Elasticsearch unhealthy before migration rolls back to source without Elasticsearch', () => fixture(directory => {
  change(directory, { unhealthy: 'elasticsearch' })
  assert.notEqual(execute(directory).status, 0)
  assert.equal(state(directory).operation.phase, 'backup_ready')
  assert.ok(!read(directory).calls.includes('migration'))
  const before = read(directory).searchVolumes
  assert.equal(Object.keys(before).length, 1)
  const rolled = execute(directory, 'recoverRelease')
  assert.equal(rolled.status, 0, rolled.stderr)
  assert.deepEqual(state(directory).current, baseline.current)
  assert.ok(!read(directory).containers.elasticsearch)
  assert.deepEqual(read(directory).searchVolumes, before)
}, 'public-fixture', searchCandidate))

test('Elasticsearch foreign container and occupied volume block first launch', () => fixture(directory => {
  const data = read(directory)
  const name = data.compose.volumes.search_data.name + '-' + identity(manifest).slice(0, 16)
  change(directory, { searchVolumes: { [name]: { Name: name } } })
  assert.notEqual(execute(directory).status, 0)
  data.containers.elasticsearch = container('elasticsearch', {}, 500)
  change(directory, { containers: data.containers, searchVolumes: {} })
  assert.notEqual(execute(directory).status, 0)
  assert.equal(state(directory).operation.phase, 'backup_ready')
  assert.equal(read(directory).containers.elasticsearch.Id, data.containers.elasticsearch.Id)
}, 'public-fixture', searchCandidate))

test('Elasticsearch rollback requires the current creation receipt even for an unstarted container', () => fixture(directory => {
  change(directory, { kill: 'create:elasticsearch' })
  const launch = execute(directory)
  assert.equal(launch.signal, 'SIGKILL')
  const data = read(directory)
  const folder = join(directory, 'launch-' + identity(manifest) + '-' + state(directory).revision)
  const model = JSON.parse(fs.readFileSync(join(folder, 'compose.json')))
  const config = model.services.elasticsearch
  const item = container('elasticsearch', config, 501)
  Object.assign(item.Config.Labels, config.labels)
  item.Image = config.image
  item.Mounts = [{ Type: 'volume', Name: model.volumes.search_data.name, Destination: config.volumes[0].target, RW: true }]
  Object.assign(item.State, { Status: 'created', Running: false })
  change(directory, { containers: { ...data.containers, elasticsearch: item }, kill: null })
  assert.notEqual(execute(directory, 'recoverRelease').status, 0)
  assert.deepEqual(read(directory).containers.elasticsearch, item)
  assert.deepEqual(read(directory).searchVolumes, data.searchVolumes)
}, 'public-fixture', searchCandidate))

// Simulate the legacy PostgreSQL server and interrupt the real journal/guard path.
// No daemon, SQL mutations or migration commands run in these tests.
function postgresFixtureDriver(driver, Coordinator) {
  driver.checkCatalogDatabase = () => driver.hit('catalog-logins')
  driver.postgresEvidence = () => {
    const { database } = driver.read()
    return { cluster: '1234', database: '42', migrations: 'history', catalog: 'initial', products: 'unchanged',
      roles: { security_sha256: 'roles' }, paused: true, busy: false, ...database }
  }
  driver.configurePreparedTransactions = () => {
    const value = driver.read()
    value.database.configured = '1'
    driver.write(value)
    driver.hit('configured')
  }
  const run = driver.backup.run
  driver.backup.run = args => {
    const value = driver.read(), pg = value.containers.postgres
    if (args[0] === 'compose' && args.includes('catalog-maintenance')) {
      driver.hit('catalog-maintenance')
      if (args.at(-1) !== '--recover') throw Error('expected recovery mode')
      driver.hit('after-projection')
      return ''
    }
    if (args[0] === 'rm' && args.at(-1) === value.containers['catalog-worker']?.Id) {
      const result = run(args)
      driver.hit('removed-catalog-worker')
      return result
    }
    if (!value.restoreMode && ['stop', 'start'].includes(args[0]) && args.at(-1) === pg.Id) {
      if (args[0] === 'stop') {
        Object.assign(pg.State, { Status: 'exited', Running: false, FinishedAt: '2026-12-22T01:00:00Z' })
      } else {
        Object.assign(pg.State, { Status: 'running', Running: true, StartedAt: '2026-12-22T01:01:00Z' })
        value.database.active = 1
      }
      driver.write(value)
      driver.hit(args[0] + '-postgres')
      return ''
    }
    return run(args)
  }
  // With the opt-in Compose fixture, only PostgreSQL is real. Keep all
  // Docker mutations restricted to the ID created by this test.
  const project = driver.read().database.docker
  if (project) {
    const db = driver.backup, id = db.config.postgres_container
    db.config.project = project
    const real = new Coordinator(db.config)
    const pg = real.backup.inspect(id)
    if (!/^pizza-repair-[a-f0-9]+$/.test(project) || pg.Config.Labels['com.docker.compose.project'] !== project ||
      pg.Config.Labels['com.docker.compose.service'] !== 'postgres') throw Error('foreign fixture')
    const inspect = db.inspect, mock = db.run
    db.inspect = key => {
      if (key === id) return real.backup.inspect(id)
      const item = inspect(key)
      item.Config.Labels['com.docker.compose.project'] = project
      item.NetworkSettings.Networks = pg.NetworkSettings.Networks
      return item
    }
    db.run = args => ['start','stop'].includes(args[0]) && args.at(-1) === id ? real.backup.run(args) : mock(args)
    driver.postgresEvidence = () => real.postgresEvidence()
    driver.configurePreparedTransactions = () => real.configurePreparedTransactions()
    // This fixture starts from an already completed migration on a legacy server.
    if (driver.read().containers['catalog-worker']) driver.checkCatalogDatabase = model => real.checkCatalogDatabase(model)
  }
  const link = fs.linkSync
  fs.linkSync = (from, to) => {
    link(from, to)
    if (to.includes('/postgres-repair-')) driver.hit(to.split('/').at(-1))
  }
}

function postgresFixture(run, pg) {
  return fixture(directory => {
    change(directory, { fail: 'catalog-maintenance' })
    const attempt = execute(directory)
    assert.equal(attempt.status, 1)
    assert.equal(state(directory).operation.phase, 'starting', attempt.stderr)
    change(directory, { fail: null })
    const launch = join(directory, 'launch-' + identity(manifest) + '-' + (state(directory).revision - 3))
    assert.ok(fs.existsSync(join(launch, 'created-catalog-worker.json')))
    return run(directory, launch)
  }, 'public-fixture', directory => {
    const value = searchCandidate(directory)
    value.compose.services.postgres.command = ['postgres', '-c', 'max_prepared_transactions=1']
    value.database = { active: 0, configured: null }
    value.containers.postgres.State.StartedAt = '2026-12-01T01:00:00Z'
    if (pg) {
      const project = pg.Config.Labels['com.docker.compose.project']
      value.database.docker = value.compose.name = project
      value.containers.postgres = pg
      fs.writeFileSync(join(directory, 'state.json'), JSON.stringify({ ...baseline, project }))
      const old = join(directory, 'launch-' + identity(baseline.current) + '-5')
      for (const file of ['plan.json', 'release-succeeded.json']) {
        const path = join(old, file)
        fs.writeFileSync(path, JSON.stringify({ ...JSON.parse(fs.readFileSync(path)), project }))
      }
    }
    value.compose.postgresCredentials = { version: 1, source: { mode: 'legacy' }, target: {
      mode: 'prepared', runtime_password: 'runtime-test', migrator_password: 'migration-test', catalog_worker_password: 'worker-test',
    } }
    value.compose.services.php.environment.ELASTICSEARCH_WRITE_ALIAS = 'products-write'
    value.compose.services.php.environment.ELASTICSEARCH_HOST = 'http://elasticsearch:9200'
    value.compose.services.php.environment.ELASTICSEARCH_PRODUCTS_INDEX = 'products-v1'
    value.compose.services.elasticsearch.environment = { 'xpack.security.enabled': 'true', ELASTIC_PASSWORD: 'search-test' }
    return value
  })
}

const repairDatabase = directory => execute(directory, 'continueRelease', '', 'repair-postgres')
for (const interruption of [null, 'postgres-repair-intent.json', 'configured', 'postgres-repair-configured.json',
  'stop-postgres', 'postgres-repair-stopped.json', 'start-postgres', 'catalog-logins', 'postgres-repair-verified.json']) {
  test('PostgreSQL repair resumes without replaying migration: ' + (interruption ?? 'normal'), () => postgresFixture((directory, launch) => {
    const initial = state(directory), files = ['plan.json', 'compose.json', 'migration-completed.json']
    const original = files.map(file => fs.readFileSync(join(launch, file)))
    if (interruption) {
      change(directory, { kill: interruption })
      const killed = repairDatabase(directory)
      assert.equal(killed.signal, 'SIGKILL', killed.stderr)
      change(directory, { kill: null })
      if (interruption !== 'postgres-repair-verified.json') assert.equal(execute(directory).status, 1)
    }
    for (let i = 0; i < 2; i++) {
      const result = repairDatabase(directory)
      assert.equal(result.status, 0, result.stderr)
      assert.deepEqual(state(directory), initial)
      assert.ok(!read(directory).containers.php.State.Running)
    }
    assert.deepEqual(files.map(file => fs.readFileSync(join(launch, file))), original)
    const result = execute(directory)
    assert.equal(result.status, 0, result.stderr)
    assert.deepEqual(state(directory).current, manifest)
    assert.equal(repairDatabase(directory).status, 1)
    assert.equal(execute(directory).status, 0)
    const calls = read(directory).calls
    assert.ok(calls.indexOf('search-api') > calls.indexOf('api'))
    assert.ok(calls.indexOf('search-api') < calls.indexOf('cleanup'))
    for (const step of ['migration', 'configured', 'stop-postgres', 'start-postgres', 'start:php']) {
      assert.equal(calls.filter(call => call === step).length, 1)
    }
  }))
}

function restoreAfterRepair(directory) {
  return execute(directory, 'restoreCandidate', `
    const settings=directory+'/restore-original-settings.json'
    if (!fs.existsSync(settings)) fs.writeFileSync(settings, JSON.stringify(driver.backup.config))
    driver.backup.config=JSON.parse(fs.readFileSync(settings))
    driver.restoreData=(path,plan)=>new FakeRestoreData(driver,path,plan)
    const check=driver.check.bind(driver)
    driver.check=(state,m,...rest)=>{
      const model=check(state,m,...rest)
      if(m.pipeline_id==='122') {
        delete model.services.elasticsearch
        delete model.postgresCredentials
        delete model.services.postgres.command
        model.services.postgres.volumes=[{type:'volume',source:'pg',target:'/var/lib/postgresql/data'}]
        model.services.minio.volumes=[{type:'volume',source:'files',target:'/data'}]
        model.volumes={pg:{name:'pizza-backup-test_pg'},files:{name:'pizza-backup-test_files'}}
      }
      return model
    }
    const restoreCandidate=(dir,m,b,r,root,driver)=>restoreRelease(dir,m,b,r,root,'source-bundle','source-runtime',driver)
  `)
}

test('verified PostgreSQL repair resumes continue after a failed application start', () => postgresFixture(directory => {
  assert.equal(repairDatabase(directory).status, 0)
  change(directory, { fail: 'start:php' })
  assert.equal(execute(directory).status, 1)
  assert.equal(state(directory).operation.phase, 'starting')
  change(directory, { fail: null })
  const resumed = execute(directory)
  assert.equal(resumed.status, 0, resumed.stderr)
  assert.deepEqual(state(directory).current, manifest)
  for (const step of ['migration', 'start-postgres', 'after-start:php']) {
    assert.equal(read(directory).calls.filter(call => call === step).length, 1)
  }
}))

test('verified PostgreSQL repair permits restore-release after a failed start and interrupted recovery', () => postgresFixture((directory, launch) => {
  assert.equal(repairDatabase(directory).status, 0)
  change(directory, { fail: 'start:php' })
  assert.equal(execute(directory).status, 1)
  assert.ok(read(directory).calls.includes('start:php'))
  change(directory, { fail: null, restoreMode: true, kill: 'after-restore-database' })
  const interrupted = restoreAfterRepair(directory)
  assert.equal(interrupted.signal, 'SIGKILL', interrupted.stderr + JSON.stringify(read(directory).calls.slice(-8)))
  const recovery = join(directory, 'recovery-' + identity(manifest))
  const source = JSON.parse(fs.readFileSync(join(recovery, 'plan.json'))).source.postgres
  const verified = JSON.parse(fs.readFileSync(join(launch, 'postgres-repair-verified.json')))
  assert.deepEqual(source, { ...JSON.parse(fs.readFileSync(join(launch, 'plan.json'))).source.postgres, started_at: verified.started_at })
  change(directory, { kill: null })
  const restored = restoreAfterRepair(directory)
  assert.equal(restored.status, 0, restored.stderr)
  assert.deepEqual(state(directory).current, baseline.current)
  assert.equal(state(directory).operation, null)
  assert.equal(read(directory).calls.filter(call => call === 'restore-database').length, 1)
  assert.equal(read(directory).containers['catalog-worker'], undefined)
}))

test('verified PostgreSQL repair permits immediate restore-release', () => postgresFixture(directory => {
  assert.equal(repairDatabase(directory).status, 0)
  change(directory, { restoreMode: true })
  for (let i = 0; i < 2; i++) {
    const result = restoreAfterRepair(directory)
    assert.equal(result.status, 0, result.stderr)
    assert.deepEqual(state(directory).current, baseline.current)
    assert.equal(state(directory).operation, null)
  }
  assert.equal(read(directory).calls.filter(call => call === 'restore-database').length, 1)
}))

test('verified PostgreSQL repair resumes worker cleanup without adopting a replacement', () => postgresFixture(directory => {
  assert.equal(repairDatabase(directory).status, 0)
  const worker = read(directory).containers['catalog-worker']
  change(directory, { restoreMode: true, kill: 'removed-catalog-worker' })
  assert.equal(restoreAfterRepair(directory).signal, 'SIGKILL')
  const containers = read(directory).containers
  assert.ok(!containers['catalog-worker'])
  const replacement = { ...worker, Id: 'e'.repeat(64) }
  change(directory, { kill: null, containers: { ...containers, 'catalog-worker': replacement } })
  assert.equal(restoreAfterRepair(directory).status, 1)
  assert.deepEqual(read(directory).containers['catalog-worker'], replacement)
  assert.ok(!read(directory).calls.includes('restore-database'))
  change(directory, { containers })
  const resumed = restoreAfterRepair(directory)
  assert.equal(resumed.status, 0, resumed.stderr)
  assert.equal(read(directory).calls.filter(call => call === 'removed-catalog-worker').length, 1)
}))

test('recovery rejects an unrecorded PostgreSQL restart without a repair journal', () => postgresFixture(directory => {
  const value = read(directory)
  value.containers.postgres.State.StartedAt = '2026-12-22T01:01:00Z'
  change(directory, { containers: value.containers, calls: [], restoreMode: true })
  assert.equal(execute(directory).status, 1)
  assert.equal(restoreAfterRepair(directory).status, 1)
  assert.ok(read(directory).containers.elasticsearch)
  assert.equal(state(directory).operation.phase, 'starting')
}))

test('recovery rejects incomplete, stale or inconsistent PostgreSQL repair evidence', () => postgresFixture((directory, launch) => {
  assert.equal(repairDatabase(directory).status, 0)
  const initial = state(directory)
  const containers = read(directory).containers
  const recovery = join(directory, 'recovery-' + identity(manifest))
  change(directory, { calls: [], restoreMode: true })
  for (const [step, patch] of [
    ['verified', null],
    ['verified', receipt => { receipt.stopped = '0'.repeat(64) }],
    ['intent', receipt => { receipt.binding = '0'.repeat(64) }],
    ['configured', receipt => { receipt.intent = '0'.repeat(64) }],
    ['stopped', receipt => { receipt.finished_at = '2027-01-01T00:00:00Z' }],
  ]) {
    const path = join(launch, 'postgres-repair-' + step + '.json')
    const original = fs.readFileSync(path), receipt = JSON.parse(original)
    if (patch) {
      patch(receipt)
      fs.writeFileSync(path, JSON.stringify(receipt))
    } else fs.unlinkSync(path)
    assert.equal(restoreAfterRepair(directory).status, 1)
    fs.writeFileSync(path, original)
    assert.ok(!fs.existsSync(join(recovery, 'plan.json')))
  }
  for (const patch of [
    pg => { pg.State.StartedAt = '2026-12-22T01:02:00Z' },
    pg => { pg.Id = 'f'.repeat(64) },
    pg => { pg.Mounts = [{ Name: 'another-cluster' }] },
    pg => { pg.Image = 'sha256:' + 'a'.repeat(64) },
  ]) {
    const changed = structuredClone(containers)
    patch(changed.postgres)
    change(directory, { containers: changed })
    assert.equal(restoreAfterRepair(directory).status, 1)
    assert.ok(!fs.existsSync(join(recovery, 'plan.json')))
  }
  assert.deepEqual(state(directory), initial)
  assert.ok(read(directory).containers.elasticsearch)
  assert.ok(!read(directory).calls.includes('restore-database'))
}))

test('PostgreSQL repair refuses state, plan and migration conflicts before configuration', () => postgresFixture((directory, launch) => {
  for (const [path, patch] of [
    [join(directory, 'state.json'), s => { s.operation.phase = 'verified' }],
    [join(directory, 'state.json'), s => { s.revision = -1 }],
    [join(launch, 'plan.json'), p => { p.initial_state.previous = baseline.current }],
    [join(launch, 'migration-completed.json'), m => { m.id = 'foreign' }],
  ]) {
    const old = fs.readFileSync(path), data = JSON.parse(old)
    patch(data)
    fs.writeFileSync(path, JSON.stringify(data))
    assert.equal(repairDatabase(directory).status, 1)
    fs.writeFileSync(path, old)
  }
  assert.ok(!read(directory).calls.includes('configured'))
}))

test('PostgreSQL repair rejects substitutions, failed authentication, wrong setting and unrecorded restarts', () => postgresFixture((directory, launch) => {
  change(directory, { kill: 'start-postgres' })
  assert.equal(repairDatabase(directory).signal, 'SIGKILL')
  const initial = read(directory)
  for (const patch of [
    v => { v.database.active = 0 }, v => { v.database.cluster = 'another' },
    v => { v.database.roles = { security_sha256: 'different' } }, v => { v.database.migrations = 'different' },
    v => { v.database.products = 'different' }, v => { v.database.catalog = 'different' }, v => { v.containers.postgres.Id = 'f'.repeat(64) },
    v => { v.containers.postgres.Mounts = [{ Name: 'foreign' }] }, v => { v.fail = 'catalog-logins' },
  ]) {
    const value = structuredClone(initial)
    patch(value)
    change(directory, { ...value, kill: null })
    assert.equal(repairDatabase(directory).status, 1)
    assert.ok(!fs.existsSync(join(launch, 'postgres-repair-verified.json')))
    assert.ok(!read(directory).containers.php.State.Running)
  }
  change(directory, { ...initial, kill: null })
  assert.equal(repairDatabase(directory).status, 0)
  const value = read(directory)
  value.containers.postgres.State.StartedAt = '2026-12-22T01:02:00Z'
  change(directory, value)
  assert.equal(execute(directory).status, 1)
  assert.equal(repairDatabase(directory).status, 1)
  assert.ok(!read(directory).containers.php.State.Running)
}))

test('interruption after catalog cutover resumes with --recover and no second migration', () => postgresFixture((directory, launch) => {
  assert.equal(repairDatabase(directory).status, 0)
  change(directory, { kill: 'after-projection' })
  assert.equal(execute(directory).signal, 'SIGKILL')
  const value = read(directory)
  value.database.paused = false
  value.database.catalog = 'published'
  change(directory, { database: value.database, kill: null })
  assert.equal(execute(directory).status, 0)
  assert.equal(read(directory).calls.filter(call => call === 'migration').length, 1)
  assert.equal(state(directory).operation, null)
  assert.ok(fs.existsSync(join(launch, 'release-succeeded.json')))
}))

test('Compose PostgreSQL 15 repairs the original cluster and continues with simulated application services',
  { skip: process.env.PIZZA_REPAIR_DOCKER !== '1', timeout: 240000 }, async t => {
    const dir = fs.mkdtempSync(join(tmpdir(), 'pizza-pg-repair-'))
    const project = 'pizza-repair-' + Buffer.from(dir).toString('hex')
    const data = join(dir, 'data')
    fs.mkdirSync(data, { mode: 0o700 })
    const model = { services: { postgres: {
      image: 'postgres:15-alpine', user: process.getuid() + ':' + process.getgid(),
      environment: { POSTGRES_DB: 'pizza', POSTGRES_USER: 'pizza', POSTGRES_PASSWORD: 'public-fixture',
        POSTGRES_INITDB_ARGS: '--auth-host=scram-sha-256' },
      volumes: [data + ':/var/lib/postgresql/data'],
      healthcheck: { test: ['CMD', 'pg_isready', '-h', '127.0.0.1', '-U', 'pizza'], interval: '1s', retries: 20 },
    } }, networks: { default: { internal: true } } }
    const file = join(dir, 'compose.json')
    fs.writeFileSync(file, JSON.stringify(model))
    const docker = new DockerBackup({ project })
    const compose = args => docker.run(['compose', '-p', project, '-f', file, ...args])
    t.after(() => {
      compose(['down'])
      fs.rmSync(dir, { recursive: true, force: true })
    })
    compose(['up', '--wait', '--pull', 'never', '--wait-timeout', '45'])
    const pg = docker.inspect(compose(['ps', '-q', 'postgres']))
    assert.equal(pg.Config.Labels['com.docker.compose.project'], project)
    const db = new DockerCoordinator({ project, postgres_container: pg.Id })
    // Disposable schema representing the already migrated application, no provisioner or Artisan.
    db.backup.pg(`exec psql -Xqw -U pizza -d pizza -v ON_ERROR_STOP=1 <<'SQL'
CREATE ROLE pizza_db_owner NOLOGIN;
CREATE ROLE pizza_trigger_writer NOLOGIN;
CREATE ROLE pizza_schema_owner NOLOGIN;
CREATE ROLE pizza_migrator LOGIN NOINHERIT PASSWORD 'migration-test';
CREATE ROLE pizza_runtime LOGIN PASSWORD 'runtime-test';
CREATE ROLE pizza_catalog_worker LOGIN PASSWORD 'worker-test';
GRANT pizza_schema_owner TO pizza_migrator;
CREATE FUNCTION public.catalog_product_changed() RETURNS trigger LANGUAGE plpgsql SECURITY DEFINER AS 'BEGIN RETURN NEW; END';
ALTER FUNCTION public.catalog_product_changed() OWNER TO pizza_trigger_writer;
CREATE TABLE public.migrations(id int PRIMARY KEY);
INSERT INTO public.migrations VALUES (1);
CREATE TABLE public.products(id int PRIMARY KEY);
INSERT INTO public.products VALUES (42);
CREATE TABLE public.catalog_search_control(id int PRIMARY KEY, phase text, paused bool);
INSERT INTO public.catalog_search_control VALUES (1, 'initialize', true);
SQL`)
    const before = db.postgresEvidence()
    assert.equal(before.active, 0)
    await postgresFixture((directory, launch) => {
      const model = read(directory).compose
      const diagnostic = 'Production release failed [coordinator] stage=compose-check reason=CATALOG_PREPARED_TRANSACTIONS_DISABLED'
      assert.throws(() => atReleaseStage('compose-check', () => db.checkCatalogDatabase(model)), { message: diagnostic })
      assert.equal(releaseFailureDiagnostic(diagnostic), diagnostic)
      const result = repairDatabase(directory)
      assert.equal(result.status, 0, result.stderr)
      const restarted = docker.inspect(pg.Id)
      assert.notEqual(restarted.State.StartedAt, pg.State.StartedAt)
      assert.deepEqual(restarted.Mounts, pg.Mounts)
      assert.deepEqual(db.postgresEvidence(), { ...before, active: 1, configured: '1' })
      assert.equal(state(directory).operation.phase, 'starting')
      const completed = execute(directory)
      assert.equal(completed.status, 0, completed.stderr)
      assert.equal(state(directory).operation, null)
      assert.deepEqual(state(directory).current, manifest)
      assert.equal(read(directory).calls.filter(call => call === 'migration').length, 1)
      assert.ok(fs.existsSync(join(launch, 'release-succeeded.json')))
    }, pg)
  })
