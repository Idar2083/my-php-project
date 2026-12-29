import { createHmac, randomBytes } from 'node:crypto'
import fs from 'node:fs'
import { dirname, join } from 'node:path'
import { isDeepStrictEqual } from 'node:util'
import { ensure, readJson, savePlan } from './backup-format.mjs'
import { descriptor } from './release-runtime.mjs'
import { checkCompose, identity, renderedEnvironment, searchPasswordEntry } from './state.mjs'
import { jsonHash } from './coordinator.mjs'

export const search = 'elasticsearch'
export const dataPath = '/usr/share/elasticsearch/data'
const operationLabel = 'pizza.release-operation'
const read = path => fs.existsSync(path) ? readJson(path) : null

// Check both existing and staged credentials before any release binding.
export function checkCatalogPrerequisites(model, driver) {
  if (!model.services?.elasticsearch || !model.services.php.environment.ELASTICSEARCH_WRITE_ALIAS) return
  const security = renderedEnvironment(model.services.elasticsearch)
  const password = security.ELASTIC_PASSWORD
  ensure(String(security['xpack.security.enabled']) === 'true' && password, 'INVALID_SEARCH_RUNTIME')
  for (const [name, service] of Object.entries(model.services)) {
    if (name === search) continue
    for (const value of Object.values(renderedEnvironment(service))) {
      ensure(typeof value !== 'string' || !value.includes(password), 'INVALID_SEARCH_RUNTIME')
    }
  }
  driver.checkCatalogDatabase(model)
}

// Called only from locked preparation, before the first configuration binding.
// A missing secret for an existing node requires recovery, never rotation.
export function prepareSearchRuntime(directory, state, manifest, bundle, runtime, driver) {
  const parent = dirname(runtime), folder = fs.lstatSync(parent), file = fs.lstatSync(runtime)
  ensure(folder.isDirectory() && folder.uid === process.getuid() && !(folder.mode & 0o077) &&
    fs.realpathSync(parent) === parent && file.isFile() && file.uid === process.getuid() &&
    (file.mode & 0o7777) === 0o600 && file.nlink === 1, 'UNSAFE_SEARCH_RUNTIME')
  const original = fs.readFileSync(runtime)
  const content = original.toString('utf8')
  ensure(original.equals(Buffer.from(content)), 'INVALID_SEARCH_RUNTIME')
  const entry = searchPasswordEntry(content)
  // Never replace a reference, quoted secret or ambiguous assignment.
  if (entry) ensure(/^[ \t]*(?:export[ \t]+)?ELASTICSEARCH_PASSWORD[ \t]*=[ \t]*(?:''|"")?[ \t]*$/.test(entry[0]),
    'INVALID_SEARCH_RUNTIME')

  ensure(!state.data?.elasticsearch && !retainedModel(directory, state, manifest, driver).model?.services.elasticsearch,
    'MISSING_ELASTICSEARCH_PASSWORD')
  const backup = driver.backup
  const nodes = backup.run(['ps', '-aq', '--filter', 'label=com.docker.compose.project=' + state.project,
    '--filter', 'label=com.docker.compose.service=elasticsearch'])
  const volumes = backup.run(['volume', 'ls', '--format', '{{.Name}}']).split(/\s+/)
  ensure(!nodes && !volumes.some(name => /^pizza-recovered-[a-f0-9]+-es$/.test(name)), 'MISSING_ELASTICSEARCH_PASSWORD')

  const password = randomBytes(32).toString('hex')
  const assignment = 'ELASTICSEARCH_PASSWORD=' + password
  const newline = content.includes('\r\n') ? '\r\n' : '\n'
  const updated = entry ? content.slice(0, entry.index) + assignment + content.slice(entry.index + entry[0].length)
    : content + (content.endsWith('\n') ? '' : newline) + assignment + newline
  const temporary = fs.mkdtempSync(join(parent, '.runtime-search-'))
  try {
    const staged = join(temporary, 'runtime.env')
    const fd = fs.openSync(staged, 'wx', 0o600)
    try {
      fs.writeFileSync(fd, updated)
      fs.fsyncSync(fd)
    } finally { fs.closeSync(fd) }
    const model = checkCompose(state, manifest, bundle, runtime, backup.env, staged)
    ensure(model.services.elasticsearch?.environment?.ELASTIC_PASSWORD === password, 'INVALID_SEARCH_RUNTIME')
    const base = volumeName(model)
    ensure(!volumes.some(name => name === base || name.startsWith(base + '-')), 'SEARCH_VOLUME_CONFLICT')
    checkCatalogPrerequisites(model, driver)
    const current = fs.lstatSync(runtime)
    ensure(current.dev === file.dev && current.ino === file.ino && current.ctimeMs === file.ctimeMs &&
      fs.readFileSync(runtime).equals(original), 'SEARCH_RUNTIME_CHANGED')
    fs.renameSync(staged, runtime)
    const parentFd = fs.openSync(parent, 'r')
    try { fs.fsyncSync(parentFd) } finally { fs.closeSync(parentFd) }
  } finally { fs.rmSync(temporary, { recursive: true }) }
}

// Resolve the model of the last successful launch of current, including a
// recovery that promoted different volumes without changing the manifest.
export function retainedModel(directory, state, manifest, driver) {
  if (!state.current) {
    const folder = join(directory, 'bootstrap')
    const plan = readJson(join(folder, 'plan.json'))
    ensure(plan.project === state.project && plan.operation_id === identity(manifest), 'BOOTSTRAP_PLAN_CHANGED')
    return checkedModel(folder, plan.compose_sha256)
  }
  const id = identity(state.current), matches = []
  for (const entry of fs.readdirSync(directory, { withFileTypes: true })) {
    if (!entry.isDirectory()) continue
    const folder = join(directory, entry.name)
    if (entry.name.startsWith('launch-' + id + '-')) {
      const receipt = read(join(folder, 'release-succeeded.json'))
      if (!receipt) continue
      const plan = readJson(join(folder, 'plan.json'))
      ensure(plan.operation_id === id && receipt.release_id === id && receipt.project === state.project, 'SEARCH_SOURCE_PLAN_CHANGED')
      matches.push({ revision: receipt.revision, folder, hash: plan.compose_sha256, previous: plan.source?.elasticsearch })
    } else if (entry.name.startsWith('recovery-')) {
      const restore = join(folder, 'restore'), promotion = read(join(restore, 'promotion.json'))
      if (!promotion) continue
      const launch = join(restore, 'launch-' + promotion.attempt)
      const receipt = read(join(launch, 'recovery-succeeded.json'))
      if (receipt?.release_id !== id) continue
      const plan = readJson(join(restore, 'plan.json')), verified = readJson(join(restore, 'verified.json'))
      ensure(receipt.project === state.project && verified.release_id === id && identity(plan.initial_state.current) === id, 'SEARCH_SOURCE_PLAN_CHANGED')
      // Earlier recoveries predate Elasticsearch. Verify their retained
      // configuration against the digest recorded at restoration.
      matches.push({ revision: receipt.revision, folder: launch, hash: verified.compose_sha256, historical: plan })
    }
  }
  const latest = matches.sort((a, b) => b.revision - a.revision)[0]
  ensure(latest && latest.revision <= state.revision, 'SEARCH_SOURCE_PLAN_MISSING')
  if (!latest.hash) {
    const plan = latest.historical
    const config = driver.check(plan.initial_state, state.current, plan.source_bundle, plan.source_runtime)
    ensure(jsonHash(config) === plan.target_sha256 && !config.services[search], 'SEARCH_SOURCE_PLAN_CHANGED')
    return { model: null }
  }
  return checkedModel(latest.folder, latest.hash, latest.previous)
}

function checkedModel(folder, hash, previous) {
  const model = readJson(join(folder, 'compose.json'))
  ensure(jsonHash(model) === hash, 'SEARCH_SOURCE_PLAN_CHANGED')
  const proof = model.services[search] && (read(join(folder, 'created-elasticsearch.json')) ?? previous)
  ensure(!model.services[search] || proof?.id && proof.configuration, 'SEARCH_SOURCE_RECEIPT_MISSING')
  return { model, proof }
}

export function volumeName(model) {
  const mounts = model.services[search].volumes
  ensure(mounts?.length === 1 && mounts[0].type === 'volume' && mounts[0].target === dataPath, 'SEARCH_MOUNT_CHANGED')
  const name = model.volumes[mounts[0].source]?.name
  ensure(typeof name === 'string' && /^[a-z0-9][a-z0-9_-]+$/.test(name), 'SEARCH_VOLUME_INVALID')
  return name
}

export function checkMount(item, volume) {
  ensure(item.Mounts?.length === 1 && item.Mounts[0].Type === 'volume' && item.Mounts[0].Name === volume &&
    item.Mounts[0].Destination === dataPath && item.Mounts[0].RW === true, 'SEARCH_MOUNT_CHANGED')
}

export function expectedSearch({ model, proof }) {
  if (!model?.services[search]) return null
  return { id: proof.id, configuration: proof.configuration, image: model.services[search].image, volume: volumeName(model), labels: model.services[search].labels || {} }
}

export function checkSearchInventory(items, expected) {
  const found = items.filter(i => i.Config.Labels['com.docker.compose.service'] === search)
  ensure(found.length === (expected ? 1 : 0), 'SEARCH_SOURCE_MISMATCH')
  if (!expected) return
  const [item] = found
  ensure(item.Id === expected.id && descriptor(item).configuration === expected.configuration && item.Image === expected.image, 'SEARCH_SOURCE_CHANGED')
  for (const [key, value] of Object.entries(expected.labels)) ensure(item.Config.Labels[key] === value, 'SEARCH_CONTAINER_CHANGED')
  checkMount(item, expected.volume)
}

export function planSearch(driver, source, config, operation, pull) {
  const sourceModel = source.model, target = config.services[search], retained = expectedSearch(source)
  ensure(!retained || target, 'SEARCH_REMOVAL_UNSUPPORTED')
  if (!target) return null
  const reference = target.image
  ensure(/^docker\.elastic\.co\/elasticsearch\/elasticsearch:[0-9.]+@sha256:[a-f0-9]{64}$/.test(reference), 'SEARCH_IMAGE_UNPINNED')
  if (pull) driver.backup.run(['pull', '--quiet', reference], { discardOutput: true })
  const image = driver.image(reference.replace(/:[0-9.]+@/, '@'))
  if (retained) {
    const service = { ...target, image, pull_policy: 'never', labels: retained.labels }
    delete service.depends_on
    ensure(isDeepStrictEqual(service, sourceModel.services[search]), 'SEARCH_CHANGE_UNSUPPORTED')
  }
  const volume = retained?.volume ?? volumeName(config) + '-' + operation.slice(0, 16)
  return { image, volume, retained, source_sha256: jsonHash(sourceModel), operation }
}

export function freezeSearch(model, plan) {
  const service = model.services[search]
  service.image = plan.image
  service.labels = plan.retained?.labels ?? { ...service.labels, [operationLabel]: plan.operation }
  model.volumes[service.volumes[0].source] = { name: plan.volume, external: true }
}

export function ensureSearchVolume(runtime) {
  const name = runtime.plan.search.volume
  const backup = runtime.driver.backup
  const existing = backup.run(['volume', 'ls', '--filter', 'name=^' + name + '$', '--format', '{{.Name}}'])
  ensure(!existing || runtime.read('volume-intent-elasticsearch'), 'SEARCH_VOLUME_CONFLICT')
  runtime.record('volume-intent-elasticsearch', { name })
  if (!existing) {
    ensure(!runtime.read('volume-elasticsearch'), 'SEARCH_VOLUME_MISSING')
    backup.run(['volume', 'create', '--label', operationLabel + '=' + runtime.plan.operation_id, name])
  }
  const volume = JSON.parse(backup.run(['volume', 'inspect', name]))[0]
  ensure(volume.Name === name && volume.Driver === 'local' && !Object.keys(volume.Options || {}).length &&
    volume.Labels?.[operationLabel] === runtime.plan.operation_id, 'SEARCH_VOLUME_CONFLICT')
  runtime.record('volume-elasticsearch', volume)
}

export function startSearch(runtime) {
  if (!runtime.plan.search) return
  if (!runtime.plan.search.retained) {
    ensureSearchVolume(runtime)
    runtime.create(search)
    runtime.start(search)
  }
  runtime.healthy([search])
}

// Removal is addressed by immutable container ID. Even an exited or unhealthy
// candidate can be rolled back; ownership checks are independent of readiness.
export function removeAddedSearch(runtime) {
  const plan = runtime.plan
  if (!plan.search || plan.search.retained) return
  const item = runtime.inventory()[search]
  const created = runtime.read('created-elasticsearch')
  if (!item) {
    ensure(!created || runtime.read('remove-intent-elasticsearch')?.id === created.id, 'SEARCH_CONTAINER_MISSING')
    if (created) runtime.record('removed-elasticsearch', { id: created.id })
    return
  }
  ensure(runtime.read('create-intent-elasticsearch')?.operation_id === plan.operation_id, 'SEARCH_UNTRACKED')
  runtime.candidate(item, search)
  ensure(created, 'SEARCH_UNTRACKED')
  ensure(created.id === item.Id && created.configuration === runtime.describe(item).configuration, 'SEARCH_CONTAINER_CHANGED')
  runtime.record('remove-intent-elasticsearch', { id: item.Id })
  runtime.driver.backup.run(['rm', '-f', item.Id])
  runtime.record('removed-elasticsearch', { id: item.Id })
}

export function addCatalogServices(model, target) {
  const app = model.services.php
  if (!model.services.elasticsearch || !app.environment.ELASTICSEARCH_WRITE_ALIAS) return
  const environment = Object.fromEntries(Object.entries(app.environment).filter(([key]) =>
    /^(?:APP_(?:ENV|DEBUG)|LOG_CHANNEL|DB_(?:CONNECTION|HOST|PORT|DATABASE|SSLMODE)|ELASTICSEARCH_(?:HOST|API_KEY|PRODUCTS_INDEX|WRITE_ALIAS))$/.test(key)))
  const worker = { image: app.image, pull_policy: 'never', networks: app.networks, user: app.user,
    entrypoint: ['php'], command: ['artisan', 'catalog:sync-products'], restart: 'unless-stopped',
    environment: { ...environment, DB_USERNAME: 'pizza_catalog_worker', DB_PASSWORD: target.catalog_worker_password.replaceAll('$', () => '$$') },
    labels: { ...app.labels }, healthcheck: { test: ['CMD', 'php', '-r',
      'exit(trim(file_get_contents("/proc/1/cmdline"), "\\0") === "php\\0artisan\\0catalog:sync-products" ? 0 : 1);'], interval: '5s', timeout: '3s', retries: 5 } }
  model.services['catalog-worker'] = worker
  model.services['catalog-maintenance'] = { ...worker, restart: 'no', healthcheck: { disable: true },
    command: ['artisan', 'catalog:search-reindex'], environment: { ...environment, DB_USERNAME: 'pizza_migrator', DB_PASSWORD: target.migrator_password.replaceAll('$', () => '$$') } }
  const security = model.services.elasticsearch.environment
  if (String(security?.['xpack.security.enabled']) === 'true') {
    ensure(security.ELASTIC_PASSWORD && environment.ELASTICSEARCH_HOST === 'http://elasticsearch:9200', 'CATALOG_SEARCH_CONFIG_INVALID')
    for (const service of ['catalog-worker', 'catalog-maintenance', 'php']) {
      const credentials = model.services[service].environment
      delete credentials.ELASTICSEARCH_API_KEY
      credentials.ELASTICSEARCH_USERNAME = service === 'php' ? 'pizza_catalog_reader' : 'pizza_' + service.replace('-', '_')
      credentials.ELASTICSEARCH_USER_PASSWORD = createHmac('sha256', security.ELASTIC_PASSWORD.replaceAll('$$', '$'))
        .update('pizza/catalog/' + service).digest('hex')
    }
  }
}

export function prepareCatalogAccess(runtime, services, container) {
  // Elasticsearch security state lives on the search volume, including API keys.
  // Install only index-scoped identities before the first request to a fresh node.
  for (const service of ['catalog-worker', 'catalog-maintenance', 'php']) {
    const env = services[service]?.environment
    if (!env?.ELASTICSEARCH_USERNAME) continue
    const names = [env.ELASTICSEARCH_PRODUCTS_INDEX, env.ELASTICSEARCH_WRITE_ALIAS]
    ensure(names.every(name => /^[a-z0-9][a-z0-9_-]*$/.test(name)), 'CATALOG_INDEX_INVALID')
    const role = env.ELASTICSEARCH_USERNAME
    const indices = service === 'php' ? [{ names: [names[1]], privileges: ['read'] }] : service === 'catalog-maintenance'
      ? [{ names: [...names, names[1] + '-*'], privileges: ['all'] }]
      : [{ names: [names[1]], privileges: ['index', 'read'] }, { names: [...names, names[1] + '-*'], privileges: ['view_index_metadata'] }]
    for (const [resource, body] of [['role', { indices }], ['user', { password: env.ELASTICSEARCH_USER_PASSWORD, roles: [role] }]]) {
      const path = join(runtime.directory, role + '-' + resource + '.json')
      if (!fs.existsSync(path)) savePlan(path, runtime.directory, body)
      ensure(isDeepStrictEqual(readJson(path), body), 'CATALOG_CREDENTIAL_PLAN_CHANGED')
      runtime.driver.backup.run(['exec', '-i', container.Id, 'sh', '-ec',
        'curl -fsS -u "elastic:$ELASTIC_PASSWORD" -H "Content-Type: application/json" -X PUT --data-binary @- "http://localhost:9200/_security/$1/$2"',
        'catalog-security', resource, role], { input: path, discardOutput: true })
    }
  }
}
