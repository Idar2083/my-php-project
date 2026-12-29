import { checkSearchInventory } from './search-infrastructure.mjs'
import fs from 'node:fs'
import { checkCredentialTarget, checkReleaseSource, containerEnvironment } from './state.mjs'
import { FakeCoordinator } from './coordinator-test-support.mjs'

export class FakeReleaseDriver extends FakeCoordinator {
  constructor(path) {
    super(path)
    const fixtures = this.read()
    this.backup.source = { ...this.backup.source, pgImage: fixtures.containers.postgres?.Image ?? this.backup.source.pgImage,
      minioImage: fixtures.containers.minio?.Image ?? this.backup.source.minioImage }
    this.backup.config = { schema_version: 1, project: 'pizza-backup-test', reserve_bytes: 67108864,
      postgres_container: fixtures.containers.postgres?.Id ?? '0'.repeat(64), minio_container: fixtures.containers.minio?.Id ?? '0'.repeat(64), utility_image: 'sha256:' + 'e'.repeat(64) }
    const roleContract = this.backup.roleContract
    this.backup.roleContract = () => {
      const pg = containerEnvironment(this.read().containers.postgres)
      return { ...roleContract(), database: pg.POSTGRES_DB, admin: pg.POSTGRES_USER }
    }
    this.backup.pg = () => { this.hit('empty-database');return this.read().database_objects ? '1' : '0' }
    this.backup.run = args => this.run(args)
    this.backup.inspect = id => {
      const item = Object.values(this.read().containers).find(item => item.Id === id)
      if (!item) throw new Error('container missing')
      return structuredClone(item)
    }
    this.backup.inspectMany = ids => ids.map(id => this.backup.inspect(id))
  }
  write(value) {
    if (value.bootstrap) value.writers = Object.entries(value.containers).filter(([name]) =>
      ['nginx', 'report-scheduler', 'outbox-worker', 'report-worker', 'php', 'minio-init', 'minio'].includes(name)).map(([service, item]) => ({
        id: item.Id, service, image: item.Image, started_at: item.State.StartedAt,
        running: item.State.Running, exit_code: item.State.ExitCode, oom: item.State.OOMKilled,
      }))
    super.write(value)
  }
  hit(name) {
    super.hit(name)
    if (this.read().kill === name) process.kill(process.pid, 'SIGKILL')
  }
  check() {
    this.hit('check')
    const config = structuredClone(this.read().compose)
    if (this.read().configuration) config.services.php.environment.APP_URL = 'changed'
    checkCredentialTarget(config)
    return config
  }
  snapshot(state, configuration) {
    checkSearchInventory(Object.values(this.read().containers), this.backup.expectedSearch)
    if (configuration) checkReleaseSource(configuration, this.read().containers, state, state.operation.manifest)
    return super.snapshot()
  }
  image(ref) { return ref.startsWith('sha256:') ? ref : 'sha256:' + ref.split('@sha256:')[1] }
  stop(writer) {
    const fixture = this.read()
    if (fixture.writers.find(item => item.service === writer.service)?.id !== writer.id) {
      this.hit('stop:' + writer.service)
      const value = this.read(), item = value.containers[writer.service]
      if (item.Id !== writer.id || item.State.StartedAt !== writer.started_at) throw new Error('changed')
      Object.assign(item.State, { Running: false, Status: 'exited' })
      this.write(value);this.hit('after-stop:' + writer.service)
      return
    }
    super.stop(writer)
    const value = this.read(), item = value.containers[writer.service]
    if (item.State.Running) Object.assign(item.State, { Running: false, Status: 'exited' })
    this.write(value);this.hit('after-stop:' + writer.service)
  }
  run(args) {
    let value = this.read()
    if (args[0] === 'image') return JSON.stringify([{ Id: this.image(args.at(-1)) }])
    if (args[0] === 'pull') return ''
    if (args[0] === 'volume' && value.searchVolumes) {
      const name = args.at(-1)
      if (args[1] === 'ls') return Object.keys(value.searchVolumes).filter(key => args.includes('name=^' + key + '$')).join('\n')
      if (args[1] === 'create') {
        value.searchVolumes[name] = { Name: name, Driver: 'local', Labels: { 'pizza.release-operation': args[3].split('=')[1] } }
        this.write(value)
      }
      return JSON.stringify([value.searchVolumes[name]])
    }
    if (['volume', 'network'].includes(args[0])) return value.existing_resource ? 'pizza-backup-test_data' : ''
    if (args[0] === 'ps') return Object.values(value.containers).map(item => item.Id).join('\n')
    if (args[0] === 'compose') {
      if (args.includes('run') && args.at(-1) === 'minio-init') {
        this.hit('minio-app-identity')
        value = this.read()
        value.minio_identity_runs = (value.minio_identity_runs ?? 0) + 1
        this.write(value)
        this.hit('after-minio-app-identity')
        if (value.minio_identity_exit) throw new Error('controlled MinIO identity failure')
        return ''
      }
      const name = args.at(-1), model = JSON.parse(fs.readFileSync(args[args.indexOf('-f') + 1], 'utf8'))
      this.hit('create:' + name); value = this.read()
      const config = model.services[name]
      const item = container(name, config, ++value.counter)
      if (value.restoreMode || name === 'elasticsearch') item.Mounts = (config.volumes || []).map(mount => ({ Type: 'volume',
        Name: model.volumes[mount.source].name, Destination: mount.target, RW: true }))
      item.Image = config.image
      item.Config.Labels = { ...item.Config.Labels, ...config.labels }
      Object.assign(item.State, { Status: 'created', Running: false, StartedAt: 'zero' })
      value.containers[name] = item;this.write(value)
      this.hit('after-create:' + name)
      return ''
    }
    const name = Object.keys(value.containers).find(name => value.containers[name].Id === (['-i', '-f'].includes(args[1]) ? args[2] : args[1]))
    if (args[0] === 'start') {
      this.hit('start:' + name); value = this.read()
      const item = value.containers[name]
      Object.assign(item.State, { Status: 'running', Running: true, StartedAt: 'started-' + item.Id })
      item.State.Health.Status = value.unhealthy === name && !item.Config.Labels['pizza.scheduler-healthcheck-repair'] ? 'unhealthy' : 'healthy'
      this.write(value);this.hit('after-start:' + name)
      return ''
    }
    if (args[0] === 'stop') {
      this.hit('stop:' + name);value = this.read()
      Object.assign(value.containers[name].State, { Status: 'exited', Running: false, ExitCode: 0 })
      this.write(value);this.hit('after-stop:' + name);return ''
    }
    if (args[0] === 'wait') {
      if (value.containers[name].State.Status === 'exited') return String(value.containers[name].State.ExitCode)
      if (name === 'minio-init') {
        this.hit('bucket');value = this.read()
        Object.assign(value.containers[name].State, { Status: 'exited', Running: false, ExitCode: value.bucket_exit ?? 0 })
        this.write(value);return String(value.bucket_exit ?? 0)
      }
      this.hit('migration');value = this.read()
      Object.assign(value.containers[name].State, { Status: 'exited', Running: false, ExitCode: value.migration_exit ?? 0 })
      this.write(value);this.hit('after-migration')
      return String(value.migration_exit ?? 0)
    }
    if (args[0] === 'exec') {
      if (args.includes('rabbitmqctl')) { this.hit('queues');return JSON.stringify(value.queued ? [{ messages_ready: 1, messages_unacknowledged: 0 }] : []) }
      if (args.includes('-i')) { this.hit('dependencies');return '' }
      if (args.includes('wget')) { this.hit(args.at(-1).includes('?q=') ? 'search-api' : 'api');return JSON.stringify({ data: [] }) }
      this.hit('schema-status');return ''
    }
    if (args[0] === 'rm') {
      const action = name === 'report-scheduler' ? 'remove:report-scheduler' : 'cleanup'
      this.hit(action);value = this.read();delete value.containers[name];this.write(value);this.hit('after-' + action);return ''
    }
    throw new Error('Unexpected fake Docker command')
  }
}

export function container(name, config = {}, index = 1) {
  const env = Object.entries(config.environment || {}).map(([key, value]) => `${key}=${String(value).replaceAll('$$', '$')}`)
  return { Id: index.toString(16).padStart(64, '0'), Image: 'sha256:' + 'e'.repeat(64), RestartCount: 0,
    Config: { Labels: { 'com.docker.compose.project': 'pizza-backup-test', 'com.docker.compose.service': name },
      Env: env, Cmd: config.command || ['default'], Entrypoint: config.entrypoint || ['default'], Healthcheck: { Test: config.healthcheck?.test?.map(value => value.replaceAll('$$', '$')) || ['CMD', 'true'] } },
    HostConfig: {}, Mounts: [], NetworkSettings: { Networks: { 'pizza-backup-test_default': { NetworkID: 'fixture-network' } } },
    State: { Running: true, Status: 'running', StartedAt: 'initial', ExitCode: 0, OOMKilled: false, Paused: false, Restarting: false, Dead: false, Health: { Status: 'healthy' } } }
}
