import assert from 'node:assert/strict'
import { spawnSync } from 'node:child_process'
import { randomUUID } from 'node:crypto'
import { dirname, join } from 'node:path'
import { setTimeout as delay } from 'node:timers/promises'
import test from 'node:test'
import { fileURLToPath } from 'node:url'

const projectRoot = process.env.MINIO_COMPOSE_ROOT || dirname(fileURLToPath(import.meta.url)) + '/../..'

// Opt-in only: existing local images, no pulls, host ports, production env or data.
test('community images support read-only server, health endpoints and idempotent bucket-init', {
  skip: process.env.MINIO_IMAGE_DOCKER_TEST !== '1', timeout: 120000,
}, async () => {
  const environment = { PATH: process.env.PATH, HOME: process.env.HOME, DOCKER_HOST: 'unix:///var/run/docker.sock' }
  function docker(...args) {
    const result = spawnSync('docker', args, { env: environment, encoding: 'utf8', timeout: 30000 })
    assert.equal(result.status, 0, result.stderr)
    return result.stdout.trim()
  }
  const owner = randomUUID()
  const serverReference = process.env.MINIO_TEST_SERVER_IMAGE || 'pizza-infra/minio-community:RELEASE.2025-10-15T17-29-55Z'
  const clientReference = process.env.MINIO_TEST_CLIENT_IMAGE || 'pizza-infra/mc-community:RELEASE.2025-08-13T08-35-41Z'
  const server = JSON.parse(docker('image', 'inspect', serverReference))[0]
  const client = JSON.parse(docker('image', 'inspect', clientReference))[0]
  for (const image of [server, client]) {
    assert.equal(image.Os, 'linux')
    assert.equal(image.Architecture, 'amd64')
  }
  let container
  try {
    container = docker('create', '--pull=never', '--network=none', '--read-only',
      '--label', `pizza.minio-image-test=${owner}`, '--tmpfs', '/data:rw', '--tmpfs', '/tmp:rw,nosuid,nodev',
      '--env', 'MINIO_ROOT_USER=fixtureuser', '--env', 'MINIO_ROOT_PASSWORD=fixturepassword',
      server.Id, 'server', '/data', '--console-address', ':9001')
    docker('start', container)
    let ready = false
    for (let attempt = 0; attempt < 100; attempt++) {
      const result = spawnSync('docker', ['exec', container, 'curl', '-fsS', 'http://127.0.0.1:9000/minio/health/ready'],
        { env: environment, stdio: 'ignore', timeout: 1000 })
      if (result.status === 0) { ready = true; break }
      await delay(100)
    }
    assert.ok(ready, 'Server must become ready without a writable root filesystem')
    docker('exec', container, 'curl', '-fsS', 'http://127.0.0.1:9000/minio/health/live')
    docker('exec', container, '/bin/sh', '-ec',
      'test "$HOME" = /tmp; test -s /etc/ssl/certs/ca-certificates.crt; touch /data/write-probe /tmp/write-probe; ! touch /root-write-probe 2>/dev/null')
    assert.ok(docker('exec', container, 'minio', '--version').includes('9e49d5e7a648f00e26f2246f4dc28e6b07f8c84a'))
    // The isolated client shares only this server's loopback namespace. Production
    // uses the same commands against http://minio:9000 on its Compose network.
    docker('run', '--rm', '--name', `pizza-minio-client-test-${owner}`, '--label', `pizza.minio-image-test=${owner}`,
      '--pull=never', `--network=container:${container}`, '--read-only', '--tmpfs', '/tmp:rw,nosuid,nodev',
      '--env', 'MINIO_ROOT_USER=fixtureuser',
      '--env', 'MINIO_ROOT_PASSWORD=fixturepassword', '--env', 'MINIO_BUCKET=image-contract',
      '--entrypoint', '/bin/sh', client.Id, '-ec', `
        test "$HOME" = /tmp
        test -z "$MC_CONFIG_DIR"
        test -s /etc/ssl/certs/ca-certificates.crt
        mc --version | grep -F 7394ce0dd2a80935aded936b09fa12cbb3cb8096
        mc alias set local http://127.0.0.1:9000 "$MINIO_ROOT_USER" "$MINIO_ROOT_PASSWORD"
        mc mb --ignore-existing "local/$MINIO_BUCKET"
        mc mb --ignore-existing "local/$MINIO_BUCKET"
        printf image-contract | mc pipe "local/$MINIO_BUCKET/probe"
        mc stat "local/$MINIO_BUCKET/probe"
        test "$(mc cat "local/$MINIO_BUCKET/probe")" = image-contract
      `)
  } finally {
    const owned = docker('ps', '-aq', '--filter', `label=pizza.minio-image-test=${owner}`).split(/\s+/).filter(Boolean)
    for (const id of owned) {
      assert.equal(docker('inspect', '--format', '{{index .Config.Labels "pizza.minio-image-test"}}', id), owner)
      docker('rm', '-f', id)
    }
  }
})

test('MinIO application identity provisions idempotently and enforces scoped permissions', {
  skip: process.env.MINIO_IMAGE_DOCKER_TEST !== '1', timeout: 180000,
}, async () => {
  const owner = randomUUID()
  const network = `pizza-minio-policy-${owner.slice(0, 8)}`
  const bucket = `pizza-policy-${owner.replaceAll('-', '').slice(0, 16)}`
  const rootUser = 'rootfixture'
  const rootPassword = 'root-fixture-password-only'
  const appUser = `app-${owner.replaceAll('-', '').slice(0, 16)}`
  const appPassword = 'application-fixture-password-only'
  const environment = { PATH: process.env.PATH, HOME: process.env.HOME, DOCKER_HOST: 'unix:///var/run/docker.sock' }
  const run = (args, env = environment) => spawnSync('docker', args, { env, encoding: 'utf8', timeout: 30000 })
  const checked = (...args) => {
    const result = run(args)
    assert.equal(result.status, 0, 'isolated MinIO test setup failed')
    return result.stdout.trim()
  }
  const serverReference = process.env.MINIO_TEST_SERVER_IMAGE || 'pizza-infra/minio-community:RELEASE.2025-10-15T17-29-55Z'
  const clientReference = process.env.MINIO_TEST_CLIENT_IMAGE || 'pizza-infra/mc-community:RELEASE.2025-08-13T08-35-41Z'
  const composeEnvironment = {
    ...environment,
    MINIO_IMAGE: serverReference,
    MINIO_MC_IMAGE: clientReference,
    MINIO_ROOT_USER: rootUser,
    MINIO_ROOT_PASSWORD: rootPassword,
    MINIO_APP_USER: appUser,
    MINIO_APP_PASSWORD: appPassword,
    MINIO_BUCKET: bucket,
    NGINX_PORT: '18080',
    POSTGRES_PORT: '15432', POSTGRES_DB: 'fixture', POSTGRES_USER: 'fixture', POSTGRES_PASSWORD: 'fixture-only',
    REDIS_PORT: '16379', REDIS_PASSWORD: 'fixture-only',
    RABBITMQ_PORT: '15672', RABBITMQ_MANAGEMENT_PORT: '25672', RABBITMQ_USER: 'fixture', RABBITMQ_PASSWORD: 'fixture-only',
    MINIO_PORT: '19000', MINIO_CONSOLE_PORT: '19001', JWT_SECRET: 'fixture-only', PRODUCTS_CACHE_TTL: '60',
  }
  const compose = run(['compose', '--env-file', '/dev/null', '-f', join(projectRoot, 'docker-compose.yml'), 'config', '--format', 'json'], composeEnvironment)
  const reason = /^invalid (?:IP address|hostPort|containerPort|port)(?: format)?:/mi.test(compose.stderr ?? '') ? 'invalid port mapping'
    : compose.error?.code === 'ETIMEDOUT' ? 'Docker Compose timed out'
    : compose.error?.code === 'ENOENT' ? 'Docker CLI unavailable'
    : `Docker Compose exited with status ${compose.status}`
  assert.equal(compose.status, 0, `Compose could not render the MinIO initializer (${reason})`)
  const { nginx, 'minio-init': init } = JSON.parse(compose.stdout).services
  assert.equal(nginx.ports.length, 1)
  assert.equal(nginx.ports[0].host_ip, '127.0.0.1')
  assert.equal(nginx.ports[0].published, '18080')
  const server = JSON.parse(checked('image', 'inspect', serverReference))[0]
  const clientImage = JSON.parse(checked('image', 'inspect', clientReference))[0]
  assert.equal(server.Config.Labels['org.opencontainers.image.revision'], '9e49d5e7a648f00e26f2246f4dc28e6b07f8c84a')
  assert.equal(clientImage.Config.Labels['org.opencontainers.image.revision'], '7394ce0dd2a80935aded936b09fa12cbb3cb8096')
  let serverContainer

  function mc(script, user = appUser, password = appPassword) {
    return run(['run', '--rm', '--pull=never', `--network=${network}`, '--read-only', '--tmpfs', '/tmp:rw,nosuid,nodev',
      '--label', `pizza.minio-image-test=${owner}`, '--env', `MINIO_ROOT_USER=${rootUser}`,
      '--env', `MINIO_ROOT_PASSWORD=${rootPassword}`, '--env', `MINIO_BUCKET=${bucket}`,
      '--env', `MINIO_APP_USER=${user}`, '--env', `MINIO_APP_PASSWORD=${password}`,
      '--env', `MINIO_APP_POLICY_TEMPLATE=${init.environment.MINIO_APP_POLICY_TEMPLATE}`,
      '--entrypoint', '/bin/sh', clientImage.Id, '-ec', script], environment)
  }
  function provision(user = appUser, password = appPassword) {
    return mc(init.entrypoint.at(-1).replaceAll('$$', '$'), user, password)
  }
  function rootCommand(script) {
    return mc(`mc alias set local http://minio:9000 "$MINIO_ROOT_USER" "$MINIO_ROOT_PASSWORD" >/dev/null\n${script}`, '', '')
  }

  try {
    checked('network', 'create', '--label', `pizza.minio-image-test=${owner}`, network)
    serverContainer = checked('create', '--pull=never', '--network', network, '--network-alias', 'minio', '--read-only',
      '--tmpfs', '/data:rw', '--tmpfs', '/tmp:rw,nosuid,nodev', '--label', `pizza.minio-image-test=${owner}`,
      '--env', `MINIO_ROOT_USER=${rootUser}`, '--env', `MINIO_ROOT_PASSWORD=${rootPassword}`,
      server.Id, 'server', '/data', '--console-address', ':9001')
    checked('start', serverContainer)
    let ready = false
    for (let attempt = 0; attempt < 100; attempt++) {
      if (run(['exec', serverContainer, 'curl', '-fsS', 'http://127.0.0.1:9000/minio/health/ready']).status === 0) {
        ready = true
        break
      }
      await delay(100)
    }
    assert.ok(ready, 'isolated MinIO did not become ready')

    assert.equal(provision().status, 0, 'initial identity provisioning failed')
    assert.equal(provision().status, 0, 'repeat provisioning failed')

    const partialUser = `part-${owner.replaceAll('-', '').slice(0, 15)}`
    const partialPassword = 'partial-fixture-password-only'
    let result = rootCommand(`mc admin user add local "${partialUser}" "${partialPassword}" >/dev/null\nmc admin policy attach local pizza-application-storage --user "${partialUser}" >/dev/null`)
    assert.equal(result.status, 0, 'could not construct post-attach partial state')
    assert.equal(provision(partialUser, partialPassword).status, 0, 'partial post-attach provisioning did not recover')

    result = provision(appUser, 'wrong-application-password-only')
    assert.notEqual(result.status, 0, 'mismatched credentials unexpectedly passed')
    assert.ok(!result.stdout.includes(appPassword) && !result.stderr.includes(appPassword))

    const extraUser = `extra-${owner.replaceAll('-', '').slice(0, 14)}`
    result = rootCommand(`mc admin user add local "${extraUser}" extra-fixture-password-only >/dev/null\nmc admin policy attach local readwrite --user "${extraUser}" >/dev/null`)
    assert.equal(result.status, 0, 'could not construct extra-policy identity')
    result = provision(extraUser, 'extra-fixture-password-only')
    assert.notEqual(result.status, 0, 'identity with an extra policy was accepted')
    assert.ok(result.stderr.includes('unexpected policy permissions'))

    const groupUser = `group-${owner.replaceAll('-', '').slice(0, 14)}`
    const groupName = `grp-${owner.replaceAll('-', '').slice(0, 12)}`
    result = rootCommand(`mc admin user add local "${groupUser}" group-fixture-password-only >/dev/null\nmc admin group add local "${groupName}" "${groupUser}" >/dev/null\nmc admin policy attach local readwrite --group "${groupName}" >/dev/null`)
    assert.equal(result.status, 0, 'could not construct group-policy identity')
    result = provision(groupUser, 'group-fixture-password-only')
    assert.notEqual(result.status, 0, 'identity with group permissions was accepted')
    assert.ok(result.stderr.includes('unexpected status or group permissions'))

    result = mc([
      'mc alias set application http://minio:9000 "$MINIO_APP_USER" "$MINIO_APP_PASSWORD" >/dev/null',
      'printf report-fixture | mc pipe "application/$MINIO_BUCKET/reports/read-check" >/dev/null',
      '[ "$(mc cat "application/$MINIO_BUCKET/reports/read-check")" = report-fixture ]',
      'mc stat "application/$MINIO_BUCKET/reports/read-check" >/dev/null',
      'mc ls "application/$MINIO_BUCKET/reports/" >/dev/null',
      'printf image-fixture | mc pipe "application/$MINIO_BUCKET/product-images/delete-check" >/dev/null',
      '[ "$(mc cat "application/$MINIO_BUCKET/product-images/delete-check")" = image-fixture ]',
      'mc stat "application/$MINIO_BUCKET/product-images/delete-check" >/dev/null',
      'mc ls "application/$MINIO_BUCKET/product-images/" >/dev/null',
      'mc rm "application/$MINIO_BUCKET/product-images/delete-check" >/dev/null',
      'if printf denied | mc pipe "application/$MINIO_BUCKET/outside/denied" >/dev/null 2>&1; then exit 31; fi',
      'if mc ls "application/$MINIO_BUCKET" >/dev/null 2>&1; then exit 32; fi',
      'if mc ls "application/$MINIO_BUCKET/outside/" >/dev/null 2>&1; then exit 33; fi',
      'if mc rm "application/$MINIO_BUCKET/reports/read-check" >/dev/null 2>&1; then exit 34; fi',
      'if mc admin user ls application >/dev/null 2>&1; then exit 35; fi',
    ].join('\n'))
    assert.equal(result.status, 0, 'application S3 allow/deny checks failed')
  } finally {
    const containers = run(['ps', '-aq', '--filter', `label=pizza.minio-image-test=${owner}`]).stdout.trim().split(/\s+/).filter(Boolean)
    for (const id of containers) run(['rm', '-f', id])
    run(['network', 'rm', network])
  }
})
