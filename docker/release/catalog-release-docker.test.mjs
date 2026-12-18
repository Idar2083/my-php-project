import test from 'node:test'
import assert from 'node:assert/strict'
import fs from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import { randomUUID } from 'node:crypto'
import { DockerBackup } from './backup-docker.mjs'
import { DockerCoordinator, writerOrder } from './coordinator-docker.mjs'
import { jsonHash } from './coordinator.mjs'
import { deploymentModel } from './release-run.mjs'
import { descriptor, ReleaseRuntime } from './release-runtime.mjs'
import { RestoreRuntime } from './restore-runtime.mjs'
import { resetRestoredCatalog } from './postgres-backup.mjs'

// Uses only explicitly named loopback acceptance fixtures. Each run has a private DB and index namespace.
test('release replaces a physical-index writer and restores catalog search on fresh storage', {
  skip: process.env.CATALOG_RELEASE_DOCKER_TEST !== '1', timeout: 180000,
}, async () => {
  const backup = new DockerBackup({})
  const run = backup.run.bind(backup)
  const id = randomUUID().replaceAll('-', '')
  let database = 'catalog_' + id
  const alias = 'catalog-' + id, physical = alias + '-v1'
  const image = run(['image', 'inspect', 'stage155-accept-php:local', '--format', '{{.Id}}'])
  const pg = 'stage155-accept-pg'
  const admin = ['exec', pg, 'psql', '-XAtq', '-v', 'ON_ERROR_STOP=1', '-U', 'pizza_fixture_admin']
  const sql = query => run([...admin, '-d', database, '-c', query])
  const port = (name, service) => {
    const endpoint = run(['port', name, service])
    assert.match(endpoint, /^127\.0\.0\.1:\d+$/)
    return endpoint.split(':')[1]
  }
  const es = 'http://127.0.0.1:' + port('stage155-accept-es', '9200')
  const recovered = 'http://127.0.0.1:' + port('stage155-accept-restored-es', '9200')
  run(['exec', pg, 'createdb', '-U', 'pizza_fixture_admin', database])
  run(['exec', pg, 'pg_restore', '--exit-on-error', '-U', 'pizza_fixture_admin', '-d', database, '/tmp/stage155.dump'])
  const rows = () => sql('SELECT row_to_json(p) FROM products p ORDER BY id')
  const before = rows()
  assert.ok(before)
  const product = JSON.parse(before.split('\n')[0])
  const project = 'stage155-' + id
  const dir = fs.mkdtempSync(join(tmpdir(), project))
  const driver = new DockerCoordinator({})
  const bridgeIP = name => backup.inspect(name).NetworkSettings.Networks.bridge.IPAddress
  const network = run(['network', 'inspect', 'bridge', '--format', '{{.Id}}'])
  const config = { services: {}, postgresCredentials: { version: 1, source: { mode: 'prepared' },
    target: { mode: 'split', runtime_password: 'fixture-runtime', migrator_password: 'fixture-migrator', catalog_worker_password: 'fixture-worker' } } }
  const env = { APP_ENV: 'testing', LOG_CHANNEL: 'stderr', DB_CONNECTION: 'pgsql', DB_HOST: 'postgres', DB_PORT: '5432',
    DB_DATABASE: database, DB_USERNAME: 'pizza_runtime', DB_PASSWORD: 'fixture-runtime',
    ELASTICSEARCH_HOST: recovered, ELASTICSEARCH_WRITE_ALIAS: alias, ELASTICSEARCH_PRODUCTS_INDEX: physical }
  config.services.postgres = { environment: { POSTGRES_USER: 'pizza_fixture_admin', POSTGRES_DB: database, POSTGRES_PASSWORD: 'fixture-admin' } }
  config.services.elasticsearch = {}
  for (const name of ['php','report-worker','outbox-worker','report-scheduler','nginx']) config.services[name] = { environment: env, healthcheck: { test: ['CMD','true'] } }
  const launch = (folder, source, url, Runtime = ReleaseRuntime) => {
    const operation = randomUUID()
    config.services.postgres.environment.POSTGRES_DB = database
    env.DB_DATABASE = database
    const model = deploymentModel(config, source, { php: image, nginx: image }, operation)
    for (const name of Object.keys(model.services)) {
      if (!['catalog-worker', 'catalog-maintenance'].includes(name)) { delete model.services[name]; continue }
      const service = model.services[name]
      service.network_mode = 'bridge'
      service.environment.DB_HOST = bridgeIP(pg)
      service.environment.DB_PORT = '5432'
      service.environment.ELASTICSEARCH_HOST = 'http://' + bridgeIP(url === es ? 'stage155-accept-es' : 'stage155-accept-restored-es') + ':9200'
      service.healthcheck.interval = '1s'
      if (name === 'catalog-maintenance') delete service.healthcheck.interval
    }
    fs.mkdirSync(folder)
    fs.writeFileSync(join(folder,'compose.json'), JSON.stringify(model), { mode: 0o600 })
    return new Runtime(driver, folder, { project, operation_id: operation, images: { php: image },
      bundle: folder, source, networks: { bridge: network }, compose_sha256: jsonHash(model) })
  }
  const get = async (url, path) => {
    const r = await fetch(url + path)
    assert.equal(r.status, 200, path)
    return r.json()
  }
  // Same transaction used after pg_restore into the fresh, isolated release database.
  sql('BEGIN; ' + resetRestoredCatalog + '; COMMIT')
  const initial = launch(join(dir,'initial'), {}, es)
  initial.compose(['run','--rm','--no-deps','catalog-maintenance'])
  const active = sql('SELECT active FROM catalog_search_control')
  const name = project + '-catalog-worker-1'
  const legacy = 'pcntl_async_signals(true); pcntl_signal(SIGTERM, static function () { exit(0); }); ' +
    '$es=Elastic\\Elasticsearch\\ClientBuilder::create()->setHosts([$argv[1]])->build(); ' +
    '$es->index(["index"=>$argv[2],"id"=>"legacy-probe","body"=>["name"=>"legacy"]]); while(true) sleep(1);'
  const old = run(['run','-d','--pull=never','--network=bridge','--name',name,
    '--label','com.docker.compose.project='+project,'--label','com.docker.compose.service=catalog-worker',
    '--label','com.docker.compose.container-number=1','--label','com.docker.compose.config-hash=legacy',
    '--entrypoint','php',image,'-r','require "vendor/autoload.php"; '+legacy,'--','http://'+bridgeIP('stage155-accept-es')+':9200',active])
  try {
    for (let i=0;i<50 && !(await fetch(es+'/'+active+'/_doc/legacy-probe')).ok;i++) await new Promise(r=>setTimeout(r,100))
    await get(es,'/'+active+'/_doc/legacy-probe')
    const writer = driver.writer(backup.inspect(old), project)
    assert.ok(writerOrder.includes(writer.service))
    driver.stop(writer, project)
    assert.equal(backup.inspect(old).State.Running,false)
    sql('UPDATE products SET price=price+1 WHERE id='+product.id)
    const release = launch(join(dir,'release'), { 'catalog-worker': descriptor(backup.inspect(old)) }, es)
    release.startCatalog()
    const item = release.guard()['catalog-worker']
    assert.notEqual(item.Id,old)
    assert.equal(run(['ps','-q','--filter','id='+old]),'')
    const current = await get(es,'/'+alias+'/_doc/'+product.id)
    assert.equal(current._source.price,product.price+1)
    assert.equal(sql('SELECT processed FROM catalog_search_state WHERE product_id='+product.id),'t')
    assert.equal((await fetch(es+'/'+active+'/_doc/legacy-probe',{method:'PUT',headers:{'content-type':'application/json'},body:'{"name":"late"}'})).status,403)
    driver.stop(driver.writer(item,project),project)

    const original = rows(), revision = sql('SELECT revision FROM catalog_search_state WHERE product_id='+product.id)
    // Restore the post-cutover dump, including its stale binding and processed revisions.
    const dump = '/tmp/' + database + '.dump'
    run(['exec', pg, 'pg_dump', '-U', 'pizza_fixture_admin', '-Fc', '-f', dump, database])
    database += '_restored'
    run(['exec', pg, 'createdb', '-U', 'pizza_fixture_admin', database])
    run(['exec', pg, 'pg_restore', '-U', 'pizza_fixture_admin', '--exit-on-error', '-d', database, dump])
    assert.equal(rows(), original)
    assert.equal((await fetch(recovered+'/_alias/'+alias)).status,404)
    sql('BEGIN; '+resetRestoredCatalog+'; COMMIT')
    const restore = launch(join(dir,'restore'), { 'catalog-worker': descriptor(backup.inspect(item.Id)) }, recovered, RestoreRuntime)
    restore.check = () => assert.equal(sql('SELECT current_database()'), database)
    restore.startCatalog()
    const generation = sql('SELECT active FROM catalog_search_control')
    assert.deepEqual(Object.keys(await get(recovered,'/_alias/'+alias)),[generation])
    assert.equal((await get(recovered,'/'+alias+'/_mapping'))[generation].mappings.dynamic,'strict')
    const hits = await get(recovered,'/'+alias+'/_search?q=id:'+product.id)
    assert.equal(hits.hits.hits[0]._source.price,product.price+1)
    assert.equal((await get(recovered,'/'+alias+'/_doc/'+product.id))._version,Number(revision))
    restore.startCatalog()
    assert.equal(sql('SELECT active FROM catalog_search_control'),generation)
    assert.equal(rows(),original)
  } finally {
    for (const container of run(['ps','-aq','--filter','label=com.docker.compose.project='+project]).split(/\s+/).filter(Boolean)) {
      run(['rm','-f',container])
    }
  }
})

test('fresh secured Elasticsearch accepts recovered maintenance and worker identities', {
  skip: process.env.CATALOG_RELEASE_SECURE_TEST !== '1', timeout: 60000,
}, async () => {
  const { addCatalogServices, prepareCatalogAccess } = await import('./search-infrastructure.mjs')
  const { execFileSync } = await import('node:child_process')
  const { fileURLToPath } = await import('node:url')
  const backup = new DockerBackup({})
  const run = backup.run.bind(backup)
  const pg = 'stage155-accept-pg'
  const elastic = backup.inspect('stage155-accept-secure-es')
  const db = 'catalog_' + randomUUID().replaceAll('-', '')
  const admin = ['exec',pg,'psql','-XAtq','-U','pizza_fixture_admin','-d',db,'-c']
  run(['exec',pg,'createdb','-U','pizza_fixture_admin',db])
  run(['exec',pg,'pg_restore','--exit-on-error','-U','pizza_fixture_admin','-d',db,'/tmp/stage155.dump'])
  run([...admin,'BEGIN; '+resetRestoredCatalog+'; COMMIT'])
  const uri = 'http://'+run(['port',elastic.Id,'9200'])
  assert.match(uri,/^http:\/\/127\.0\.0\.1:\d+$/)
  const service = { environment: { DB_DATABASE: db, DB_CONNECTION: 'pgsql', LOG_CHANNEL: 'stderr',
    ELASTICSEARCH_HOST: 'http://elasticsearch:9200', ELASTICSEARCH_PRODUCTS_INDEX: 'fixture-v1',
    ELASTICSEARCH_WRITE_ALIAS: 'fixture-write', ELASTICSEARCH_API_KEY: 'unusable-on-new-cluster' } }
  const model = { services: { php: service, elasticsearch: { environment: {
    'xpack.security.enabled': 'true', ELASTIC_PASSWORD: 'stage155-local-test-only' } } } }
  addCatalogServices(model,{ migrator_password:'fixture-migrator',catalog_worker_password:'fixture-worker' })
  prepareCatalogAccess({ directory:fs.mkdtempSync(join(tmpdir(),'catalog-secure-')), driver:{backup} }, model.services, elastic)
  const artisan = (role, ...args) => execFileSync('php',['artisan','--env=stage155fixture',...args], {
    cwd:fileURLToPath(new URL('../../app',import.meta.url)), encoding:'utf8', env:{PATH:process.env.PATH,
      APP_ENV:'testing',CACHE_STORE:'array',TELESCOPE_ENABLED:'false', ...model.services[role].environment,
      DB_HOST:'127.0.0.1',DB_PORT:run(['port',pg,'5432']).split(':')[1],ELASTICSEARCH_HOST:uri} })
  artisan('catalog-maintenance','catalog:search-reindex')
  const id = run([...admin,"INSERT INTO products(name,category,price) VALUES ('Worker credential','pizza',125) RETURNING id"])
  artisan('catalog-worker','catalog:sync-products','--once')
  assert.equal(run([...admin,'SELECT processed FROM catalog_search_state WHERE product_id='+id]),'t')
  const env = model.services.php.environment
  assert.equal(env.ELASTICSEARCH_API_KEY, undefined)
  const headers = { authorization:'Basic '+Buffer.from(env.ELASTICSEARCH_USERNAME+':'+env.ELASTICSEARCH_USER_PASSWORD).toString('base64') }
  const response = await fetch(uri+'/fixture-write/_doc/'+id,{headers})
  assert.equal(response.status,200)
  assert.equal((await response.json())._source.price,125)
  assert.equal((await fetch(uri+'/fixture-write/_search',{headers})).status,200)
  assert.equal((await fetch(uri+'/fixture-write/_doc/reader-probe',{method:'PUT',headers:{...headers,'Content-Type':'application/json'},body:'{}'})).status,403)
})
