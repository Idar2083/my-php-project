import assert from 'node:assert/strict'
import fs from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import test from 'node:test'
import { create } from './manifest.mjs'
import { checkCredentialSource, credentialLabel, identity, readCredentialContract, renderedEnvironment } from './state.mjs'
import { deploymentModel } from './release-run.mjs'
import { applicationServices, ReleaseRuntime } from './release-runtime.mjs'
import { DockerCoordinator } from './coordinator-docker.mjs'
import { container } from './release-test-support.mjs'

const apps = applicationServices.filter(name => name !== 'nginx')
const manifest = create({ CI_COMMIT_SHA: 'a'.repeat(40), CI_PIPELINE_ID: '17',
  PHP_IMAGE: 'registry.example.test/pizza/php@sha256:' + 'b'.repeat(64), NGINX_IMAGE: 'registry.example.test/pizza/nginx@sha256:' + 'c'.repeat(64) })
const passwords = { runtime_password: 'runtime-fixture', migrator_password: 'mi$g=$${fixture}', catalog_worker_password: 'catalog-fixture' }
function fixture(from, to) {
  const pg = { POSTGRES_DB: 'pizza', POSTGRES_USER: 'admin', POSTGRES_PASSWORD: 'admin-fixture' }
  const env = { JWT_SECRET: 'fixture-signing-key', REDIS_HOST: 'redis', DB_CONNECTION: 'pgsql', DB_HOST: 'postgres', DB_PORT: '5432', DB_DATABASE: pg.POSTGRES_DB,
    DB_USERNAME: pg.POSTGRES_USER, DB_PASSWORD: pg.POSTGRES_PASSWORD }
  const service = environment => ({ image: manifest.images.php, environment, healthcheck: { test: ['CMD', 'true'] } })
  const services = { postgres: service(pg), nginx: service({}) }
  const inventory = { postgres: container('postgres', services.postgres) }
  for (const name of apps) {
    services[name] = service(to === 'split' ? { ...env, DB_USERNAME: 'pizza_runtime', DB_PASSWORD: passwords.runtime_password } : { ...env })
    inventory[name] = container(name, service(from === 'split' ? { ...env, DB_USERNAME: 'pizza_runtime', DB_PASSWORD: 'old-runtime' } : env))
    if (from !== 'legacy') inventory[name].Config.Labels[credentialLabel] = from
  }
  const config = { name: 'pizza-backup-test', services, postgresCredentials: { version: 1,
    source: from === 'split' ? { mode: from, runtime_password: 'old-runtime' } : { mode: from },
    target: to === 'legacy' ? { mode: to } : { mode: to, ...passwords } } }
  return { config, inventory }
}
const model = config => deploymentModel(config, {}, manifest.images, identity(manifest))

for (const [from, to] of [['legacy', 'legacy'], ['legacy', 'prepared'], ['prepared', 'prepared'], ['prepared', 'split'], ['split', 'split']]) {
  test(`PostgreSQL ${from} -> ${to} validates source and isolates each target process`, () => {
    const { config, inventory } = fixture(from, to)
    checkCredentialSource(config, inventory)
    const frozen = model(config)
    assert.equal(Object.hasOwn(frozen, 'postgresCredentials'), false)
    for (const name of [...apps, 'release-migration']) {
      const env = renderedEnvironment(frozen.services[name])
      const migrator = name === 'release-migration' && to !== 'legacy'
      assert.equal(env.DB_USERNAME, migrator ? 'pizza_migrator' : to === 'split' ? 'pizza_runtime' : 'admin')
      assert.equal(env.DB_PASSWORD, migrator ? passwords.migrator_password : to === 'split' ? passwords.runtime_password : 'admin-fixture')
      assert.equal(frozen.services[name].labels[credentialLabel] ?? 'legacy', to)
      assert.deepEqual(Object.keys(env).filter(key => /PASSWORD/.test(key)), ['DB_PASSWORD'])
      assert.equal(env.JWT_SECRET, migrator ? undefined : 'fixture-signing-key')
      assert.equal(env.REDIS_HOST, 'redis')
    }
    assert.equal(JSON.stringify(frozen).includes(passwords.catalog_worker_password), false)
    assert.equal(JSON.stringify(frozen).includes('old-runtime'), false)
  })
}

test('PostgreSQL rejects omitted/unknown modes, skipped stages, reused passwords and incomplete profiles', () => {
  for (const [from, to] of [['legacy', 'split'], ['split', 'prepared'], ['prepared', 'legacy'], ['unknown', 'legacy']]) {
    assert.throws(() => model(fixture(from, to).config))
  }
  for (const mutate of [
    c => { delete c.target.mode }, c => { c.version = 2 }, c => { delete c.source.runtime_password },
    c => { c.target.extra = true }, c => { delete c.target.catalog_worker_password }, c => { c.target.migrator_password = '' },
    c => { c.target.runtime_password = 'admin-fixture' }, c => { c.target.migrator_password = c.source.runtime_password },
    c => { c.target.catalog_worker_password = c.target.runtime_password },
  ]) {
    const { config } = fixture('split', 'split')
    mutate(config.postgresCredentials)
    assert.throws(() => model(config))
  }
})

test('PostgreSQL source and target mismatches fail independently for every PHP service', () => {
  for (const name of apps) {
    const { config, inventory } = fixture('prepared', 'split')
    for (const key of ['DB_CONNECTION', 'DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD']) {
      const wrong = structuredClone(config)
      wrong.services[name].environment[key] = 'wrong-target'
      assert.throws(() => model(wrong))
      const live = structuredClone(inventory)
      live[name].Config.Env = live[name].Config.Env.map(v => v.startsWith(key + '=') ? key + '=wrong-source' : v)
      assert.throws(() => checkCredentialSource(config, live))
    }
    const driver = new DockerCoordinator({ project: config.name, postgres_container: 'postgres' })
    driver.backup.inventory = () => apps.map(n => [n])
    driver.backup.inspect = id => inventory[id]
    driver.image = () => inventory.php.Image
    const state = { project: config.name, current: manifest, operation: { manifest } }
    assert.equal(driver.snapshot(state, config).length, apps.length)
    delete inventory[name].Config.Labels[credentialLabel]
    assert.throws(() => driver.snapshot(state, config), /Invalid release state/)
  }
})

test('PostgreSQL rejects credential aliases in the model, source and inspected candidate including migration', () => {
  const folder = fs.mkdtempSync(join(tmpdir(), 'pizza-credentials-'))
  try {
    const { config, inventory } = fixture('prepared', 'split')
    const frozen = model(config)
    fs.writeFileSync(join(folder, 'compose.json'), JSON.stringify(frozen), { mode: 0o600 })
    const launch = new ReleaseRuntime({}, folder, { operation_id: identity(manifest), images: manifest.images }, config)
    for (const name of [...apps, 'release-migration']) {
      const candidate = container(name, frozen.services[name])
      candidate.Image = manifest.images.php
      Object.assign(candidate.Config.Labels, frozen.services[name].labels)
      launch.candidate(candidate, name)
      if (name === 'release-migration') {
        candidate.Config.Env.push('JWT_SECRET=inherited-from-image')
        assert.throws(() => launch.candidate(candidate, name), { message: 'RELEASE_MIGRATION_ENVIRONMENT_CHANGED' })
        candidate.Config.Env.pop()
      }
      for (const [key, value] of [['PGPASSWORD', 'other'], ['DB_URL', 'other'], ['MIGRATOR_DB_PASSWORD', 'other'],
        ['POSTGRES_PASSWORD', 'other'], ['CATALOG_WORKER_PASSWORD', 'other'], ['UNRELATED', passwords.catalog_worker_password]]) {
        const extra = key + '=' + value
        candidate.Config.Env.push(extra)
        assert.throws(() => launch.candidate(candidate, name))
        candidate.Config.Env.pop()
        if (name === 'release-migration') continue
        inventory[name].Config.Env.push(extra)
        assert.throws(() => checkCredentialSource(config, inventory))
        inventory[name].Config.Env.pop()
        config.services[name].environment[key] = value
        assert.throws(() => model(config))
        delete config.services[name].environment[key]
      }
    }
  } finally { fs.rmSync(folder, { recursive: true }) }
})

test('PostgreSQL private companion is manifest-specific and malformed or unsafe inputs fail closed', () => {
  const dir = fs.mkdtempSync(join(tmpdir(), 'pizza-credentials-'))
  const runtime = join(dir, 'runtime.env'), path = runtime + '.' + identity(manifest) + '.postgres.json'
  try {
    assert.equal(readCredentialContract(runtime, manifest), undefined)
    const { postgresCredentials } = fixture('prepared', 'split').config
    fs.writeFileSync(path, JSON.stringify(postgresCredentials), { mode: 0o600 })
    assert.deepEqual(readCredentialContract(runtime, manifest), postgresCredentials)
    assert.equal(readCredentialContract(runtime, { ...manifest, pipeline_id: '18' }), undefined)
    fs.chmodSync(path, 0o644)
    assert.throws(() => readCredentialContract(runtime, manifest))
    fs.chmodSync(path, 0o600)
    fs.writeFileSync(path, '{invalid-fixture')
    assert.throws(() => readCredentialContract(runtime, manifest), { message: 'INVALID_POSTGRES_CREDENTIAL_CONTRACT' })
    fs.renameSync(path, path + '.real')
    fs.symlinkSync(path + '.real', path)
    assert.throws(() => readCredentialContract(runtime, manifest))
  } finally { fs.rmSync(dir, { recursive: true }) }
})
