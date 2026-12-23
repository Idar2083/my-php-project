import assert from 'node:assert/strict'
import { spawnSync } from 'node:child_process'
import { mkdtempSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import test from 'node:test'
import { fileURLToPath } from 'node:url'
import { create } from './manifest.mjs'
import { provision } from './postgresql-provision.mjs'
import { deploymentModel } from './release-run.mjs'
import { applicationServices } from './release-runtime.mjs'
import { identity, renderedEnvironment } from './state.mjs'

const manifest = create({ CI_COMMIT_SHA: 'a'.repeat(40), CI_PIPELINE_ID: '12',
  PHP_IMAGE: 'example.test/fixture/php@sha256:' + 'b'.repeat(64), NGINX_IMAGE: 'example.test/fixture/nginx@sha256:' + 'c'.repeat(64) })
const target = { mode: 'prepared', runtime_password: 'runtime-fixture', migrator_password: 'mig=$$fixture', catalog_worker_password: 'catalog-fixture' }
const admin = { PGUSER: 'pizza_fixture_admin', PGPASSWORD: 'only-stage152-fixture-admin' }
const pg = { POSTGRES_USER: admin.PGUSER, POSTGRES_PASSWORD: admin.PGPASSWORD, POSTGRES_DB: 'pizza_provision_fixture' }
const apps = applicationServices.filter(name => name !== 'nginx')

function splitModel() {
  const db = { APP_ENV: 'production', DB_CONNECTION: 'pgsql', DB_HOST: 'postgres', DB_PORT: '5432', DB_DATABASE: pg.POSTGRES_DB,
    DB_USERNAME: 'pizza_runtime', DB_PASSWORD: target.runtime_password }
  const service = environment => ({ environment, healthcheck: { test: ['CMD', 'true'] } })
  const services = { postgres: service(pg), nginx: service({}) }
  for (const name of apps) services[name] = service(db)
  return deploymentModel({ name: 'fixture', services,
    postgresCredentials: { version: 1, source: { mode: 'prepared' }, target: { ...target, mode: 'split' } } }, {}, manifest.images, identity(manifest))
}

for (const scenario of ['fresh', 'existing']) {
  const port = process.env['PIZZA_PROVISION_' + scenario.toUpperCase() + '_PORT']
  test('PostgreSQL 15 / ' + scenario, { skip: !port }, () => {
    const dir = mkdtempSync(join(tmpdir(), 'pizza-provision-'))
    const runtime = join(dir, 'runtime.env')
    writeFileSync(runtime + '.' + identity(manifest) + '.postgres.json', JSON.stringify({ version: 1, source: { mode: 'legacy' }, target }), { mode: 0o600 })
    const base = { PATH: process.env.PATH, PGHOST: '127.0.0.1', PGPORT: port, PGDATABASE: pg.POSTGRES_DB }
    const operator = { ...base, ...admin }
    const run = mode => provision(mode, runtime, manifest, operator)
    function sql(statement, role = admin, denied = false) {
      const result = spawnSync('psql', ['-XqwAt', '-v', 'ON_ERROR_STOP=1', '-v', 'VERBOSITY=sqlstate', '-c', statement],
        { env: { ...base, ...role }, encoding: 'utf8' })
      if (denied) {
        assert.notEqual(result.status, 0)
        assert.match(result.stderr, /42501/)
      } else assert.equal(result.status, 0, result.stderr)
      return result.stdout.trim()
    }
    const model = splitModel()
    const migrate = renderedEnvironment(model.services['release-migration'])
    const application = renderedEnvironment(model.services.php)
    for (const name of apps) {
      const values = Object.values(renderedEnvironment(model.services[name]))
      for (const secret of [admin.PGPASSWORD, target.migrator_password, target.catalog_worker_password]) assert.ok(!values.includes(secret))
    }
    function php(action, profile) {
      const result = spawnSync('php', [fileURLToPath(new URL('./postgresql/laravel-fixture.php', import.meta.url)), action, dir], {
        env: { PATH: base.PATH, ...profile, DB_HOST: base.PGHOST, DB_PORT: port, LOG_CHANNEL: 'stderr',
          CACHE_STORE: action === 'runtime' ? 'database' : 'array', SESSION_DRIVER: 'database', QUEUE_CONNECTION: 'database' },
        encoding: 'utf8',
      })
      assert.equal(result.status, 0, result.stdout + result.stderr)
    }

    assert.equal(sql("SELECT count(*) FROM pg_class WHERE relnamespace = 'public'::regnamespace"), '0', 'Requires an empty fixture database')
    if (scenario === 'fresh') {
      assert.equal(sql("SELECT count(*) FROM pg_roles WHERE rolname = 'pizza_runtime'"), '0')
      sql('CREATE DATABASE pizza_provision_guard_fixture')
      const guard = { ...admin, PGDATABASE: 'pizza_provision_guard_fixture' }
      sql('CREATE TABLE public.users (id serial primary key)', guard)
      assert.throws(() => provision('prepare', runtime, manifest, { ...base, ...guard }), /incomplete application schema/)
      assert.equal(sql("SELECT pg_get_userbyid(datdba) FROM pg_database WHERE datname = current_database()", guard), admin.PGUSER)
      assert.equal(sql("SELECT count(*) FROM pg_roles WHERE rolname = 'pizza_db_owner'"), '0')
    }
    if (scenario === 'existing') {
      php('migrate-legacy', { ...application, DB_USERNAME: admin.PGUSER, DB_PASSWORD: admin.PGPASSWORD })
      sql('CREATE TABLE public.telescope_entries (sequence bigserial PRIMARY KEY)')
      sql('INSERT INTO public.telescope_entries DEFAULT VALUES')
      sql("INSERT INTO public.cache VALUES ('legacy-marker','preserved',2147483647)")
    }
    run('prepare')
    if (scenario === 'fresh') assert.throws(() => run('verify'), /incomplete application schema/)
    else run('verify') // Operator gate before the first catalog migration on v1.0.22.
    const snapshot = () => sql("SELECT string_agg(rolpassword,',' ORDER BY rolname) FROM pg_authid WHERE rolname IN ('pizza_migrator','pizza_runtime','pizza_catalog_worker')")
    const verifiers = snapshot()
    run('prepare')
    assert.ok(verifiers && snapshot() === verifiers, 'Repeat must preserve SCRAM verifiers')
    php('migrate', migrate)
    php('reconnect', migrate)
    run('verify')
    php('runtime', application)
    const contractFile = runtime + '.' + identity(manifest) + '.postgres.json'
    function writeTarget(profile) {
      writeFileSync(contractFile, JSON.stringify({ version: 1, source: { mode: 'legacy' }, target: profile }), { mode: 0o600 })
    }
    writeTarget({ ...target, migrator_password: 'different-fixture' })
    assert.throws(() => run('prepare'), /login failed for pizza_migrator/)
    writeTarget(target)
    assert.ok(snapshot() === verifiers)
    if (scenario === 'existing') {
      assert.equal(sql('SELECT sequence FROM public.telescope_entries'), '1')
      for (const role of ['pizza_catalog_worker', 'pizza_runtime']) {
        assert.equal(sql(`SELECT has_table_privilege('${role}', 'public.telescope_entries', 'SELECT'),
          has_sequence_privilege('${role}', 'public.telescope_entries_sequence_seq', 'USAGE')`), 'f|f')
      }
      assert.equal(sql("UPDATE public.cache SET value = 'still-working' WHERE key = 'legacy-marker' AND value = 'preserved' RETURNING value"), 'still-working')
    }

    const worker = { PGUSER: 'pizza_catalog_worker', PGPASSWORD: target.catalog_worker_password }
    const ordinary = { PGUSER: 'pizza_runtime', PGPASSWORD: target.runtime_password }
    const migrator = { PGUSER: 'pizza_migrator', PGPASSWORD: target.migrator_password }
    sql('BEGIN; CREATE TABLE public.provision_probe(id int); ROLLBACK', migrator, true)
    const future = sql(`BEGIN;
      SET ROLE pizza_schema_owner;
      CREATE TABLE public.provision_probe(id int);
      CREATE FUNCTION public.provision_function() RETURNS int LANGUAGE sql SET search_path = pg_catalog,pg_temp AS 'SELECT 1';
      SELECT has_table_privilege('pizza_runtime','public.provision_probe','SELECT,INSERT,UPDATE,DELETE,TRUNCATE,TRIGGER')
          OR has_function_privilege('pizza_catalog_worker','public.provision_function()','EXECUTE')
          OR has_function_privilege('pizza_runtime','public.provision_function()','EXECUTE');
      ROLLBACK`, migrator)
    assert.equal(future, 'f')
    sql('SELECT id FROM public.products', worker)
    sql('SELECT id FROM public.users', worker, true)
    sql('UPDATE public.products SET price = price WHERE false', worker, true)
    sql('UPDATE public.migrations SET batch = batch WHERE false', ordinary, true)
    for (const role of [worker, ordinary]) {
      for (const name of ['pizza_migrator', 'pizza_schema_owner', 'pizza_db_owner', 'pizza_trigger_writer', admin.PGUSER]) sql('SET ROLE ' + name, role, true)
      sql("SET session_replication_role = replica", role, true)
      sql('BEGIN; CREATE TABLE public.provision_probe(id int); ROLLBACK', role, true)
    }
    sql('GRANT TRUNCATE ON public.users TO pizza_catalog_worker')
    assert.throws(() => run('verify'), /unexpected privileges on users/)
    assert.throws(() => run('prepare'), /unexpected privileges on users/)
    sql('REVOKE TRUNCATE ON public.users FROM pizza_catalog_worker')
    sql('GRANT pizza_trigger_writer TO pizza_runtime')
    assert.throws(() => run('prepare'), /unexpected role membership/)
    sql('REVOKE pizza_trigger_writer FROM pizza_runtime')
    run('verify')
  })
}
