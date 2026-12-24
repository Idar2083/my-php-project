import assert from 'node:assert/strict'
import { spawnSync } from 'node:child_process'
import { randomUUID } from 'node:crypto'
import fs from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import { fileURLToPath } from 'node:url'
import test from 'node:test'
import { create } from './manifest.mjs'
import { advance, begin, identity, initialState } from './state.mjs'
import { createBackup } from './backup.mjs'
import { digest, verifyFiles } from './backup-format.mjs'
import { DockerBackup } from './backup-docker.mjs'
import { fullRestore, managedLogins, recoveryDatabase, restoreEnvironment, verificationDatabase } from './postgres-backup.mjs'
import { provision } from './postgresql-provision.mjs'

const manifest = create({ CI_COMMIT_SHA: 'a'.repeat(40), CI_PIPELINE_ID: '12',
  PHP_IMAGE: 'example.test/fixture/php@sha256:' + 'b'.repeat(64), NGINX_IMAGE: 'example.test/fixture/nginx@sha256:' + 'c'.repeat(64) })
const root = () => fs.mkdtempSync(join(tmpdir(), 'pizza-pg-rehearsal-'))
const fixture = fileURLToPath(new URL('./postgresql/laravel-fixture.php', import.meta.url))

test('PostgreSQL backup, complete restore and upgrade on a restored copy', { skip: process.env.PIZZA_PG_REHEARSAL !== '1' }, async t => {
  const folder = root(), containers = [], image = 'postgres:15-alpine'
  const admin = 'fixture_admin', password = randomUUID(), name = 'pizza_rehearsal'
  const target = { mode: 'prepared', runtime_password: randomUUID(), migrator_password: 'fixture $' + randomUUID(), catalog_worker_password: randomUUID() }
  const runtime = join(folder, 'runtime.env')
  fs.writeFileSync(runtime + '.' + identity(manifest) + '.postgres.json', JSON.stringify({ version: 1, source: { mode: 'legacy' }, target }), { mode: 0o600 })
  const run = (bin, args, env = {}, input) => spawnSync(bin, args, { encoding: 'utf8', env: { PATH: process.env.PATH, ...env }, input, timeout: 120000 })
  function checked(result) {
    assert.equal(result.status, 0, result.stderr || result.stdout || result.error?.message)
    return result.stdout.trim()
  }
  const docker = (args, env) => checked(run('docker', args, env))
  const imageId = docker(['image', 'inspect', image, '--format', '{{.Id}}'])
  t.after(() => { for (const id of containers) docker(['stop', id]) })
  async function cluster(user, pass, db) {
    const id = docker(['run', '-d', '--pull=never', '-p', '127.0.0.1::5432', '--mount', 'type=bind,src=' + folder + ',dst=/fixtures,readonly',
      '-e', 'POSTGRES_INITDB_ARGS=--auth-host=scram-sha-256', '-e', 'POSTGRES_USER=' + user, '-e', 'POSTGRES_DB=' + db,
      '-e', 'POSTGRES_PASSWORD', imageId], { POSTGRES_PASSWORD: pass })
    containers.push(id)
    for (let i = 0; i < 100; i++) {
      if (run('docker', ['exec', id, 'sh', '-ec', 'test "$(cat /proc/1/comm)" = postgres && pg_isready -h 127.0.0.1']).status === 0) {
        return { id, port: docker(['port', id, '5432/tcp']).split(':').at(-1) }
      }
      await new Promise(resolve => setTimeout(resolve, 100))
    }
    assert.fail('Fixture PostgreSQL failed to start')
  }
  function client(pg, user = admin, pass = password, db = name) {
    return { PGHOST: '127.0.0.1', PGPORT: pg.port, PGDATABASE: db, PGUSER: user, PGPASSWORD: pass }
  }
  const query = (pg, sql, user, pass, db) => checked(run('psql', ['-XqAtw', '-v', 'ON_ERROR_STOP=1', '-c', sql], client(pg, user, pass, db)))
  function laravel(pg, action, user, pass) {
    checked(run('php', [fixture, action, folder], { APP_ENV: 'production', DB_CONNECTION: 'pgsql', DB_HOST: '127.0.0.1', DB_PORT: pg.port,
      DB_DATABASE: name, DB_USERNAME: user, DB_PASSWORD: pass, LOG_CHANNEL: 'stderr', CACHE_STORE: action === 'runtime' ? 'database' : 'array' }))
  }

  let state = begin(initialState('pizza-rehearsal'), manifest)
  for (const phase of ['images_ready','quiescing','quiesced']) state = advance(state, manifest, phase)
  // Physical dumps and role metadata use the production adapter. No object
  // store or application containers are required for this PostgreSQL rehearsal.
  function backup(pg, mode, id, db = name) {
    const driver = new DockerBackup({ project: state.project, reserve_bytes: 0, postgres_container: pg.id })
    driver.source = { mode, pgImage: imageId, minioImage: imageId }
    driver.pg = (command, options) => driver.run(['exec', '-e', 'POSTGRES_DB=' + db, '-e', 'POSTGRES_USER=' + admin, pg.id, 'sh', '-ec', command], options)
    driver.inventory = () => [pg.id, mode]
    driver.estimate = () => 0n
    driver.preflightTools = () => {}
    driver.snapshot = path => fs.writeFileSync(join(path, 'minio.zip'), 'unrelated object-store fixture')
    return createBackup(state, folder, id, driver)
  }
  async function restore(path, database, expectFailure = false) {
    const meta = verifyFiles(path)
    const stage = 'restore_' + randomUUID().replaceAll('-', ''), temporary = randomUUID()
    const pg = await cluster(stage, temporary, 'postgres')
    const environment = { PGUSER: stage, PGPASSWORD: temporary, ...restoreEnvironment(meta, database) }
    const args = ['exec', ...Object.keys(environment).flatMap(key => ['-e', key]), pg.id, 'sh', '-ec',
      fullRestore.replaceAll('/backup/', '/fixtures/' + meta.backup_id + '/')]
    const result = run('docker', args, environment)
    if (expectFailure) { assert.notEqual(result.status, 0); return }
    checked(result)
    assert.notEqual(run('psql', ['-XqwAt', '-c', 'SELECT 1'], client(pg, stage, temporary, database.name || 'postgres')).status, 0)
    return pg
  }
  const source = await cluster(admin, password, name)
  laravel(source, 'migrate-legacy', admin, password)
  query(source, "INSERT INTO public.cache VALUES ('rehearsal-marker','legacy-data',2147483647)")
  const pgEnv = { POSTGRES_DB: name, POSTGRES_USER: admin, POSTGRES_PASSWORD: password }
  let copy
  await t.test('historical metadata, including an archive of the postgres database', async () => {
    query(source, 'CREATE TABLE public.old_data(id int); INSERT INTO public.old_data VALUES (42)', admin, password, 'postgres')
    const original = backup(source, 'legacy', 'original')
    const oldSource = backup(source, 'legacy', 'old-source', 'postgres')
    const old = join(folder, 'historical')
    fs.cpSync(oldSource, old, { recursive: true })
    const meta = verifyFiles(oldSource)
    delete meta.postgres.role_contract
    meta.backup_id = 'historical'
    fs.writeFileSync(join(old, 'metadata.json'), JSON.stringify(meta))
    fs.writeFileSync(join(old, 'COMPLETE'), digest(join(old, 'metadata.json')) + '\n')
    const database = verificationDatabase(verifyFiles(old))
    const restored = await restore(old, database)
    assert.equal(query(restored, 'SELECT id FROM old_data', admin, database.password, 'postgres'), '42')
    copy = await restore(original, recoveryDatabase(verifyFiles(original), pgEnv))
    assert.equal(query(copy, "SELECT value FROM cache WHERE key='rehearsal-marker'"), 'legacy-data')
  })
  assert.ok(copy)
  await t.test('legacy copy to prepared, existing rows and login preserved', async () => {
    const env = { ...client(copy), PATH: process.env.PATH }
    provision('prepare', runtime, manifest, env)
    provision('verify', runtime, manifest, env)
    assert.equal(query(source, "SELECT count(*) FROM pg_roles WHERE rolname='pizza_runtime'"), '0')
    assert.equal(query(copy, "UPDATE cache SET value='prepared-data' WHERE value='legacy-data' RETURNING key"), 'rehearsal-marker')
    const staged = backup(copy, 'prepared', 'prepared'), meta = verifyFiles(staged)
    assert.equal(meta.postgres.role_contract.mode, 'prepared')
    const db = recoveryDatabase(meta, pgEnv, target)
    const restored = await restore(staged, db)
    provision('verify', runtime, manifest, { ...client(restored), PATH: process.env.PATH })
    assert.equal(query(restored, "SELECT value FROM cache WHERE key='rehearsal-marker'"), 'prepared-data')
    // A second restore uses a fresh staging cluster and the same published archive.
    await restore(staged, db)
  })
  await t.test('split backup, source credentials, Laravel and terminal verification failure', async () => {
    laravel(copy, 'migrate', 'pizza_migrator', target.migrator_password)
    laravel(copy, 'runtime', 'pizza_runtime', target.runtime_password)
    const archived = backup(copy, 'split', 'split'), meta = verifyFiles(archived)
    assert.equal(meta.postgres.role_contract.mode, 'split')
    const db = recoveryDatabase(meta, pgEnv, { ...target, mode: 'split' })
    const restored = await restore(archived, db)
    laravel(restored, 'runtime', 'pizza_runtime', target.runtime_password)
    for (const role of managedLogins) assert.equal(query(restored, 'SELECT session_user', role, db.managed[role]), role)
    assert.equal(query(restored, 'SELECT pg_get_userbyid(datdba) FROM pg_database WHERE datname=current_database()'), 'pizza_db_owner')
    assert.equal(query(restored, "SELECT pg_has_role('pizza_migrator','pizza_schema_owner','MEMBER'),has_table_privilege('pizza_catalog_worker','products','SELECT'),has_table_privilege('pizza_catalog_worker','users','SELECT')"), 't|t|f')
    assert.equal(query(restored, "SELECT value FROM cache WHERE key='rehearsal-marker'", 'pizza_runtime', db.managed.pizza_runtime), 'prepared-data')
    const bad = join(folder, 'incompatible')
    fs.cpSync(archived, bad, { recursive: true })
    meta.backup_id = 'incompatible'
    meta.postgres.role_contract.security_sha256 = '0'.repeat(64)
    fs.writeFileSync(join(bad, 'metadata.json'), JSON.stringify(meta))
    fs.writeFileSync(join(bad, 'COMPLETE'), digest(join(bad, 'metadata.json')) + '\n')
    await restore(bad, db, true)
  })
})
