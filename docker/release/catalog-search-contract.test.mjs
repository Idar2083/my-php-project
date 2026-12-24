import assert from 'node:assert/strict'
import { spawnSync } from 'node:child_process'
import fs from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import test from 'node:test'
import { fileURLToPath } from 'node:url'
import { create } from './manifest.mjs'
import { provision } from './postgresql-provision.mjs'
import { identity } from './state.mjs'

const port = process.env.PIZZA_CATALOG_FIXTURE_PORT
test('catalog change capture, exact ACL and repeatable PostgreSQL preparation', { skip: !port }, () => {
  const manifest = create({ CI_COMMIT_SHA: 'a'.repeat(40), CI_PIPELINE_ID: '154',
    PHP_IMAGE: 'example.test/fixture/php@sha256:' + 'b'.repeat(64), NGINX_IMAGE: 'example.test/fixture/nginx@sha256:' + 'c'.repeat(64) })
  const dir = fs.mkdtempSync(join(tmpdir(), 'pizza-catalog-'))
  const runtime = join(dir, 'runtime.env')
  const env = { PATH: process.env.PATH, PGHOST: '127.0.0.1', PGPORT: port, PGDATABASE: 'pizza_provision_fixture',
    PGUSER: 'pizza_fixture_admin', PGPASSWORD: 'only-stage152-fixture-admin' }
  const target = { mode: 'prepared', runtime_password: 'fixture-runtime', migrator_password: 'fixture-migrator', catalog_worker_password: 'fixture-worker' }
  fs.writeFileSync(runtime + '.' + identity(manifest) + '.postgres.json', JSON.stringify({ version: 1, source: { mode: 'legacy' }, target }), { mode: 0o600 })
  function sql(statement, role = '', denied = false) {
    const login = role ? { PGUSER: 'pizza_' + role, PGPASSWORD: target[role + '_password'] } : {}
    const result = spawnSync('psql', ['-XAtqw', '-v', 'ON_ERROR_STOP=1', '-v', 'VERBOSITY=sqlstate', '-c', statement],
      { env: { ...env, ...login }, encoding: 'utf8' })
    if (denied) assert.match(result.stderr, /42501/)
    else assert.equal(result.status, 0, result.stderr)
    return result.stdout.trim()
  }
  assert.equal(sql("SELECT to_regclass('public.products') IS NULL AND to_regrole('pizza_runtime') IS NULL"), 't', 'Requires an empty dedicated cluster')
  provision('prepare', runtime, manifest, env)
  const migration = spawnSync('php', [fileURLToPath(new URL('./postgresql/laravel-fixture.php', import.meta.url)), 'migrate', dir],
    { env: { PATH: env.PATH, DB_CONNECTION: 'pgsql', DB_HOST: env.PGHOST, DB_PORT: port, DB_DATABASE: env.PGDATABASE,
      DB_USERNAME: 'pizza_migrator', DB_PASSWORD: target.migrator_password, CACHE_STORE: 'array' }, encoding: 'utf8' })
  assert.equal(migration.status, 0, migration.stdout + migration.stderr)
  for (const mode of ['prepare', 'prepare', 'verify']) provision(mode, runtime, manifest, env)
  const state = 'public.catalog_search_state'
  const id = sql("INSERT INTO public.products(name, category, price) VALUES ('Fixture', 'pizza', 100) RETURNING id", 'runtime')
  const revision = () => sql('SELECT revision,tombstone,processed FROM ' + state + ' WHERE product_id=' + id, 'catalog_worker')
  assert.equal(revision(), '1|f|f')
  sql('UPDATE ' + state + ' SET processed=true', 'catalog_worker')
  sql('BEGIN; UPDATE public.products SET price=200; ROLLBACK', 'runtime')
  assert.equal(revision(), '1|f|t')
  sql('UPDATE public.products SET price=200', 'runtime')
  assert.equal(revision(), '2|f|f')
  sql('DELETE FROM public.products', 'runtime')
  assert.equal(revision(), '3|t|f')
  for (const column of ['revision','tombstone','product_id']) sql('UPDATE ' + state + ' SET ' + column + '=' + column, 'catalog_worker', true)
  sql('UPDATE ' + state + ' SET processed=true', 'runtime', true)
  for (const role of ['catalog_worker','runtime']) {
    sql('SET ROLE pizza_trigger_writer', role, true)
    sql('CREATE FUNCTION public.fake() RETURNS int LANGUAGE sql AS $$SELECT 1$$', role, true)
    sql('ALTER TABLE public.products DISABLE TRIGGER catalog_product_changed', role, true)
  }
  sql('CREATE TRIGGER foreign_trigger AFTER DELETE ON public.products FOR EACH ROW EXECUTE FUNCTION public.catalog_product_changed()')
  try {
    assert.throws(() => provision('prepare', runtime, manifest, env), /unexpected database/)
  } finally {
    sql('DROP TRIGGER foreign_trigger ON public.products')
  }
})
