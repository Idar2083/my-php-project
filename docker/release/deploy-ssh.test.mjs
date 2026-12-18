import test from 'node:test'
import assert from 'node:assert/strict'
import fs from 'node:fs'
import os from 'node:os'
import { join } from 'node:path'
import { spawn, spawnSync } from 'node:child_process'
import { fileURLToPath, pathToFileURL } from 'node:url'
import { create } from './manifest.mjs'
import { buildBundle, bundleFiles, deployAllowed, hash, parseBundle, serverRoot, verifyPublication } from './deploy-bundle.mjs'
import { deliver, diagnostic } from './deploy-ssh.mjs'
import { installBundle, receive, runCoordinator } from './deploy-server.mjs'

const root = fileURLToPath(new URL('../../', import.meta.url))
const env = { CI_PIPELINE_SOURCE: 'push', CI_COMMIT_REF_PROTECTED: 'true', CI_COMMIT_TAG: 'v1.2.3',
  CI_COMMIT_SHA: 'a'.repeat(40), CI_PIPELINE_ID: '123', CI_REGISTRY_IMAGE: 'registry.example.test/pizza' }
const manifest = create({ ...env, PHP_IMAGE: env.CI_REGISTRY_IMAGE + '/php@sha256:' + 'b'.repeat(64),
  NGINX_IMAGE: env.CI_REGISTRY_IMAGE + '/nginx@sha256:' + 'c'.repeat(64) })
const bundle = () => buildBundle(env, manifest, path => fs.readFileSync(join(root, path), 'utf8'))
function fixture(run) {
  const path = fs.mkdtempSync(join(os.tmpdir(), 'pizza-ssh-test-'))
  for (const name of ['releases', 'shared', 'shared/state', 'shared/backups']) fs.mkdirSync(join(path, name), { recursive: true, mode: 0o700 })
  try { return run(path) } finally { fs.rmSync(path, { recursive: true }) }
}
async function asyncFixture(run) {
  const path = fs.mkdtempSync(join(os.tmpdir(), 'pizza-ssh-test-'))
  for (const name of ['releases', 'shared', 'shared/state', 'shared/backups']) fs.mkdirSync(join(path, name), { recursive: true, mode: 0o700 })
  try { return await run(path) } finally { fs.rmSync(path, { recursive: true }) }
}
// Evaluate the actual, deliberately small GitLab rules expressions, not a second policy.
const yaml = fs.readFileSync(join(root, '.gitlab-ci.yml'), 'utf8')
function rules(section) {
  const result = []
  for (const line of section.split('\n')) {
    const match = line.match(/- if: '(.+)'/)
    if (match) result.push({ expression: match[1] })
    else if (/^\s+- when: never/.test(line)) result.push({ expression: 'true', never: true })
    else if (/^\s+when: never/.test(line) && result.length) result.at(-1).never = true
  }
  return values => {
    const variables = { CI_DEFAULT_BRANCH: 'main', ...values }
    for (const rule of result) {
      let expression = rule.expression.replace(/\$(\w+) =~ (\/[^\n]+\/[a-z]*)/g, '($2).test(env.$1 || "")')
      expression = expression.replace(/\$(\w+)/g, 'env.$1')
      if (Function('env', 'return Boolean(' + expression + ')')(variables)) return !rule.never
    }
    return false
  }
}
test('actual CI rules preserve branch/MR pipelines and deploy only protected version tag pushes', () => {
  const workflow = rules(yaml.split('workflow:')[1].split('default:')[0])
  const deploy = rules(yaml.split('deploy-production:')[1])
  for (const context of [
    { CI_PIPELINE_SOURCE: 'push', CI_COMMIT_BRANCH: 'main' },
    { CI_PIPELINE_SOURCE: 'push', CI_COMMIT_BRANCH: 'feature/example' },
    { CI_PIPELINE_SOURCE: 'merge_request_event', CI_COMMIT_BRANCH: 'feature/example' },
  ]) { assert.equal(workflow(context), true);assert.equal(deploy(context), false) }
  assert.equal(workflow({ CI_PIPELINE_SOURCE: 'push', CI_COMMIT_BRANCH: 'feature/example', CI_OPEN_MERGE_REQUESTS: '1' }), false)
  assert.equal(workflow(env), true);assert.equal(deploy(env), true)
  for (const patch of [{ CI_COMMIT_REF_PROTECTED: 'false' }, { CI_COMMIT_TAG: 'v01.2.3' },
    { CI_COMMIT_TAG: 'v1.2.3-rc1' }, { CI_COMMIT_TAG: 'release' }, { CI_PIPELINE_SOURCE: 'web' },
    { CI_PIPELINE_SOURCE: 'merge_request_event' }]) {
    assert.equal(deploy({ ...env, ...patch }), false)
    assert.equal(deployAllowed({ ...env, ...patch }), false)
  }
  const job = yaml.split('deploy-production:')[1]
  assert.match(job, /stage: deploy/);assert.match(job, /resource_group: production-deploy/)
  assert.match(job, /name: production/);assert.doesNotMatch(job, /\bneeds:/)
  assert.match(job, /- release-manifest/);assert.match(job, /- publish-production/)
  assert.match(yaml, /docker\/release\/deploy-ssh.test.mjs/)
})
test('RUNBOOK archive includes every installed deploy tool and resolves runtime imports', () => asyncFixture(async path => {
  const runbook = fs.readFileSync(join(root, 'docker/release/RUNBOOK.md'), 'utf8')
  const command = runbook.match(/^~~~sh\r?\n(tar -C docker\/release [\s\S]+?)\r?\n~~~$/m)?.[1]
  assert.ok(command, 'The deploy-tools archive command is documented')
  const archive = join(path, 'deploy-tools.tar')
  const packed = spawnSync('sh', ['-ec', command.replaceAll('\r\n', '\n')], {
    cwd: root, env: { PATH: process.env.PATH, DEPLOY_TOOLS_ARCHIVE: archive }, encoding: 'utf8',
  })
  assert.equal(packed.status, 0, packed.stderr)
  const listing = spawnSync('tar', ['-tf', archive], { encoding: 'utf8' })
  assert.equal(listing.status, 0, listing.stderr)
  const names = listing.stdout.trim().split('\n').sort()
  assert.deepEqual(names, ['deploy-bundle.mjs', 'deploy-server.mjs', 'deploy-server.sh',
    'image-diagnostics.mjs', 'manifest.mjs', 'published-manifest.mjs'])
  const unpacked = spawnSync('tar', ['-xf', archive, '-C', path], { encoding: 'utf8' })
  assert.equal(unpacked.status, 0, unpacked.stderr)
  for (const name of names) {
    assert.equal(hash(fs.readFileSync(join(path, name))), hash(fs.readFileSync(join(root, 'docker/release', name))), name)
  }
  await import(pathToFileURL(join(path, 'deploy-server.mjs')).href)
}))

test('bundle binds version tag, SHA, pipeline, registry and exact committed file allowlist', () => {
  const value = bundle(), bytes = JSON.stringify(value)
  assert.deepEqual(parseBundle(bytes, value.release, hash(bytes)), value)
  for (const file of ['docker/release/postgresql-provision.mjs', 'docker/release/postgresql/prepare.sql',
    'docker/release/postgresql/verify.sql', 'app/database/postgresql/table-access.sql', 'app/database/postgresql/catalog-change-body.sql']) {
    assert.equal(value.files[file].content, fs.readFileSync(join(root, file), 'utf8'))
  }
  assert.equal(bundleFiles.includes('.env'), false)
  assert.equal(bundleFiles.some(path => /testing|runtime\.env|\.test\.|support/.test(path)), false)
  for (const patch of [{ CI_COMMIT_REF_PROTECTED: 'false' }, { CI_COMMIT_TAG: 'v1.0.0-rc1' }, { CI_COMMIT_SHA: 'd'.repeat(40) },
    { CI_PIPELINE_ID: '124' }, { CI_REGISTRY_IMAGE: 'foreign.test/pizza' }]) {
    assert.throws(() => buildBundle({ ...env, ...patch }, manifest, () => 'fixture'))
  }
  for (const mutate of [v => { v.files['../escape'] = v.files[bundleFiles[0]] },
    v => { delete v.files[bundleFiles[0]] }, v => { v.files[bundleFiles[0]].content += 'changed' },
    v => { v.manifest.images.php = 'foreign.test/php@sha256:' + 'b'.repeat(64) },
    v => { v.manifest.secret = 'canary' }, v => { v.release.tag = 'v9.9.9' }]) {
    const changed = structuredClone(value);mutate(changed)
    const edited = JSON.stringify(changed)
    assert.throws(() => parseBundle(edited, value.release, hash(edited)))
  }
  assert.throws(() => parseBundle(bytes + ' ', value.release, hash(bytes)))
})
const extendedTools = process.env.RELEASE_EXTENDED_TOOLS_DIR
const extendedBundle = process.env.RELEASE_EXTENDED_BUNDLE_DIR
test('reviewed extended bundle loads real modules and preserves the diagnostic and bundle contracts', {
  skip: !extendedTools && !extendedBundle && 'Requires reviewed extended deploy tools and bundle sources',
}, () => asyncFixture(async path => {
  assert.ok(extendedTools && extendedBundle, 'Both extended source directories are required')
  for (const [file, digest] of [
    ['deploy-server.mjs', '99e061b5a89eb63e4fb71587db61abd5162776e2053336c80ce0fa5e32757159'],
    ['deploy-bundle.mjs', '08a1ed5c28376cf14b5c40bb85216db9c07b84b05215dfe2a93e44524908963e'],
    ['manifest.mjs', 'e22863a88753ae27bc428444b5a4c4f58b7721b3a5b6bf516817504cd297e70d'],
    ['published-manifest.mjs', '7a1b33c89ea28294c13f85c6e09c8171038fdf7d1f58b0b82911ddb491adb02a'],
  ]) assert.equal(hash(fs.readFileSync(join(extendedTools, file))), digest, file)

  const readCandidate = file => fs.readFileSync(join(extendedBundle, file), 'utf8')
  const extension = 'docker/release/image-diagnostics.mjs'
  const historicalTools = await import(pathToFileURL(join(extendedTools, 'deploy-bundle.mjs')).href)
  const legacy = historicalTools.buildBundle(env, manifest, readCandidate)
  delete legacy.files[extension]
  const value = structuredClone(legacy)
  const content = fs.readFileSync(join(extendedTools, 'image-diagnostics.mjs'), 'utf8')
  value.files[extension] = { content, sha256: hash(content) }
  const bytes = JSON.stringify(value)
  const { destination } = installBundle(path, bytes, value.release, hash(bytes))
  const importFile = (directory, file) => import(pathToFileURL(join(directory, file)).href)
  await importFile(extendedTools, 'deploy-server.mjs')
  const { imageFailureDiagnostic: extendedDiagnostic, parseBundle: extendedParse } = await importFile(extendedTools, 'deploy-bundle.mjs')
  const { imageDiagnostic, imageStderr } = await importFile(destination, extension)
  for (const module of ['state', 'coordinator', 'release-run', 'backup', 'coordinator-docker']) {
    await importFile(destination, `docker/release/${module}.mjs`)
    await importFile(extendedBundle, `docker/release/${module}.mjs`)
  }

  const valid = imageDiagnostic({ stage: 'php-pull', image: 'php', reference: manifest.images.php,
    exitCode: 23, reason: 'registry-access', stderr: imageStderr('401 Unauthorized PRIVATE_CANARY') })
  const sshOutput = stderr => diagnostic({ status: 1, stderr }, 'ssh-command', value)
  const legacyDiagnostic = 'Production release failed [image-acquisition] stage=docker-version reason=platform'
  for (const line of [legacyDiagnostic, valid]) {
    assert.equal(extendedDiagnostic(line, env.CI_REGISTRY_IMAGE, manifest.images), line)
    assert.ok(sshOutput(line).includes(line))
  }
  assert.doesNotMatch(valid, /PRIVATE_CANARY/)
  for (const invalid of [valid + ' PRIVATE_CANARY', valid.replace('401 Unauthorized', 'PRIVATE_CANARY'),
    'PRIVATE_CANARY ' + valid, valid.replace('docker pull', 'docker run'),
    valid.replace(manifest.images.php, manifest.images.nginx),
    valid.replace(manifest.images.php, manifest.images.php.replace(/b$/, 'c')),
    valid.replace(env.CI_REGISTRY_IMAGE, 'foreign.example.test/pizza')]) {
    assert.ok(!extendedDiagnostic(invalid, env.CI_REGISTRY_IMAGE, manifest.images))
    assert.match(sshOutput(invalid), /unrecognized output withheld/)
    assert.doesNotMatch(sshOutput(invalid), /PRIVATE_CANARY/)
  }
  assert.ok(!extendedDiagnostic(valid + '\n', env.CI_REGISTRY_IMAGE, manifest.images))
  assert.match(diagnostic({ status: 1, stderr: valid }, 'ssh-command'), /unrecognized output withheld/)

  const legacyBytes = JSON.stringify(legacy)
  for (const parse of [parseBundle, extendedParse]) {
    assert.deepEqual(parse(bytes, value.release, hash(bytes)), value)
    assert.deepEqual(parse(legacyBytes, legacy.release, hash(legacyBytes)), legacy)
    for (const changed of [{ pipeline: '124' }, { tag: 'v9.9.9' }, { sha: 'd'.repeat(40) }]) {
      assert.throws(() => parse(bytes, { ...value.release, ...changed }, hash(bytes)))
    }
    assert.throws(() => parse(bytes, value.release, '0'.repeat(64)))
    for (const edit of [
      files => { files[extension].content += '\n' },
      files => { files['docker/release/unlisted.mjs'] = files[extension] },
      files => { delete files['docker/release/coordinator.mjs'] },
    ]) {
      const invalid = structuredClone(value)
      edit(invalid.files)
      const encoded = JSON.stringify(invalid)
      assert.throws(() => parse(encoded, value.release, hash(encoded)))
    }
  }
}))
test('changed image digest is rejected against publication evidence even in a valid manifest', () => {
  const ids = ['sha256:' + 'b'.repeat(64), 'sha256:' + 'c'.repeat(64)]
  const evidence = ['php', 'nginx'].map((service, i) => ({ id: ids[i], digests: [manifest.images[service]] }))
  verifyPublication(env, manifest, ids.join('\n'), evidence)
  assert.throws(() => verifyPublication(env, { ...manifest, images: { ...manifest.images, php: env.CI_REGISTRY_IMAGE + '/php@sha256:' + 'd'.repeat(64) } }, ids.join('\n'), evidence))
  assert.throws(() => verifyPublication(env, manifest, ids.join('\n'), evidence.map(item => ({ ...item, id: 'sha256:' + 'e'.repeat(64) }))))
})
test('delivery requires SSH file variables, validates host keys, pins host checking and sends only JSON stdin', () => fixture(path => {
  const key = join(path, 'private'), hosts = join(path, 'hosts')
  fs.writeFileSync(key, 'fake-test-key');fs.writeFileSync(hosts, 'vps.example.test ssh-ed25519 AAAA\n')
  const config = { DEPLOY_HOST: 'vps.example.test', DEPLOY_USER: 'pizza', DEPLOY_PORT: '22', DEPLOY_ROOT: '/srv/pizza', SSH_PRIVATE_KEY: key, SSH_KNOWN_HOSTS: hosts }
  const calls = [], fake = (cmd, args, options) => { calls.push({ cmd, args, options });return '' }
  deliver(config, bundle(), fake)
  const ssh = calls.at(-1)
  const copiedKey = ssh.args[ssh.args.indexOf('-i') + 1]
  assert.notEqual(copiedKey, key)
  assert.equal(fs.existsSync(copiedKey), false)
  assert.deepEqual(ssh.args.slice(0, 2), ['-F', '/dev/null'])
  for (const option of ['ConnectTimeout=15', 'GlobalKnownHostsFile=/dev/null']) assert.ok(ssh.args.includes(option))
  assert.doesNotMatch(ssh.args.join(' '), /StrictHostKeyChecking=(?:no|off|accept-new)|UserKnownHostsFile=\/dev\/null/)
  assert.equal(ssh.cmd, 'ssh');assert.ok(ssh.args.includes('StrictHostKeyChecking=yes'))
  assert.ok(ssh.args.includes('BatchMode=yes'));assert.ok(ssh.args.includes('IdentitiesOnly=yes'))
  assert.match(ssh.args.at(-1), /^sh \/srv\/pizza\/deploy-tools\/deploy-server.sh \/srv\/pizza v1.2.3 /)
  assert.deepEqual(JSON.parse(ssh.options.input), bundle())
  assert.ok(calls.some(call => call.cmd === 'ssh-keygen' && call.args.includes('-F')))
  for (const name of Object.keys(config)) assert.throws(() => deliver({ ...config, [name]: '' }, bundle(), fake))
  for (const patch of [{ DEPLOY_USER: 'root' }, { DEPLOY_HOST: '-oProxyCommand=bad' }, { DEPLOY_ROOT: '/srv/../etc' }, { DEPLOY_PORT: '0' }]) {
    assert.throws(() => deliver({ ...config, ...patch }, bundle(), fake))
  }
  assert.throws(() => deliver(config, bundle(), () => { throw new Error('delivery interrupted') }))
  for (const name of ['SSH_PRIVATE_KEY', 'SSH_KNOWN_HOSTS']) {
    const link = join(path, name + '-link')
    fs.symlinkSync(config[name], link)
    assert.throws(() => deliver({ ...config, [name]: link }, bundle(), fake), /-file/)
    assert.throws(() => deliver({ ...config, [name]: path }, bundle(), fake), /-file/)
  }
  fs.writeFileSync(hosts, 'malformed')
  assert.throws(() => deliver(config, bundle(), fake))
}))
test('real ssh-keygen rejects invalid private key and unmatched or malformed known_hosts before SSH', () => fixture(path => {
  const key = join(path, 'key'), hosts = join(path, 'hosts')
  const result = spawnSync('ssh-keygen', ['-q', '-t', 'ed25519', '-N', '', '-f', key])
  assert.equal(result.status, 0)
  fs.chmodSync(key, 0o644)
  const publicKey = fs.readFileSync(key + '.pub', 'utf8').trim()
  const config = { DEPLOY_HOST: 'vps.example.test', DEPLOY_USER: 'pizza', DEPLOY_PORT: '22', DEPLOY_ROOT: '/srv/pizza', SSH_PRIVATE_KEY: key, SSH_KNOWN_HOSTS: hosts }
  fs.writeFileSync(hosts, 'vps.example.test ' + publicKey + '\n')
  let transferred = false
  deliver(config, bundle(), (command, args) => {
    if (command === 'ssh') { transferred = true;return '' }
    if (args.includes('-y')) {
      const copy = args.at(-1)
      assert.notEqual(copy, key)
      assert.equal(hash(fs.readFileSync(copy)), hash(fs.readFileSync(key)))
      assert.equal(fs.statSync(copy).mode & 0o777, 0o600)
      assert.equal(fs.statSync(join(copy, '..')).mode & 0o777, 0o700)
    }
    const checked = spawnSync(command, args, { encoding: 'utf8' })
    assert.equal(checked.status, 0)
    return checked.stdout
  })
  assert.equal(transferred, true)
  // Exercise the real subprocess/stdin path while replacing only the SSH executable.
  const bin = join(path, 'bin'), received = join(path, 'received.json')
  fs.mkdirSync(bin)
  fs.writeFileSync(join(bin, 'ssh'), '#!/bin/sh\ncat > "$PIZZA_TEST_DELIVERY"\n', { mode: 0o700 })
  const originalPath = process.env.PATH
  process.env.PATH = bin + ':' + originalPath
  process.env.PIZZA_TEST_DELIVERY = received
  try {
    deliver(config, bundle())
    assert.deepEqual(JSON.parse(fs.readFileSync(received, 'utf8')), bundle())
    fs.writeFileSync(join(bin, 'ssh'), '#!/bin/sh\necho \"Permission denied PRIVATE_CANARY\" >&2\nexit 255\n')
    assert.throws(() => deliver(config, bundle()), error => {
      assert.match(error.message, /ssh-connection-or-transport.*exit_code=255.*stderr: Permission denied\./)
      assert.doesNotMatch(error.message, /PRIVATE_CANARY/)
      return true
    })
  } finally { process.env.PATH = originalPath;delete process.env.PIZZA_TEST_DELIVERY }
  fs.writeFileSync(hosts, 'other.example.test ' + publicKey + '\n')
  assert.throws(() => deliver(config, bundle()))
  fs.writeFileSync(hosts, 'vps.example.test ssh-ed25519 AAAA\n')
  assert.throws(() => deliver(config, bundle()))
  fs.writeFileSync(key, 'invalid-key')
  fs.writeFileSync(hosts, 'vps.example.test ' + publicKey + '\n')
  assert.throws(() => deliver(config, bundle()))
}))
test('known_hosts matches DNS, IPv4, hashed names and nonstandard ports without contacting a server', () => fixture(path => {
  const key = join(path, 'key'), hosts = join(path, 'hosts')
  assert.equal(spawnSync('ssh-keygen', ['-q', '-t', 'ed25519', '-N', '', '-f', key]).status, 0)
  const publicKey = fs.readFileSync(key + '.pub', 'utf8').trim()
  for (const [host, port, entry, hashed, accepted] of [
    ['vps.example.test', '22', 'vps.example.test', false, true],
    ['192.0.2.1', '22', '192.0.2.1', false, true],
    ['vps.example.test', '2222', '[vps.example.test]:2222', false, true],
    ['vps.example.test', '22', 'vps.example.test', true, true],
    ['vps.example.test', '2222', '[vps.example.test]:2222', true, true],
    ['vps.example.test', '22', 'other.example.test', false, false],
    ['vps.example.test', '2222', 'vps.example.test', false, false],
    ['vps.example.test', '22', '192.0.2.1', false, false],
  ]) {
    fs.writeFileSync(hosts, entry + ' ' + publicKey + '\n')
    if (hashed) assert.equal(spawnSync('ssh-keygen', ['-H', '-f', hosts]).status, 0)
    let transferred = false, copiedKey
    const execute = (command, args) => {
      if (command === 'ssh') { transferred = true;return '' }
      if (args.includes('-y')) copiedKey = args.at(-1)
      const result = spawnSync(command, args, { encoding: 'utf8' })
      if (result.status !== 0 || result.error) throw { status: result.status, code: result.error?.code }
      return result.stdout
    }
    const action = () => deliver({ DEPLOY_HOST: host, DEPLOY_PORT: port, DEPLOY_USER: 'deploy',
      DEPLOY_ROOT: '/srv/pizza', SSH_PRIVATE_KEY: key, SSH_KNOWN_HOSTS: hosts }, bundle(), execute)
    if (accepted) action()
    else assert.throws(action, /known-hosts-match/)
    assert.equal(transferred, accepted)
    assert.equal(fs.existsSync(copiedKey), false)
  }
}))

test('server validates before installing/importing; installation is atomic and identical retries preserve files', async () => asyncFixture(async path => {
  const value = bundle(), bytes = JSON.stringify(value)
  let loaded = false
  await assert.rejects(receive(path, bytes, value.release, '0'.repeat(64), async () => { loaded = true }))
  assert.equal(loaded, false);assert.deepEqual(fs.readdirSync(join(path, 'releases')), [])
  const installed = installBundle(path, bytes, value.release, hash(bytes))
  assert.equal(fs.readFileSync(join(installed.destination, '.env'), 'utf8'), '')
  const stat = fs.statSync(join(installed.destination, 'release.json'))
  installBundle(path, bytes, value.release, hash(bytes))
  assert.equal(fs.statSync(join(installed.destination, 'release.json')).ino, stat.ino)
  await assert.rejects(receive(path, bytes, value.release, hash(bytes)), /FIRST_BOOTSTRAP_REQUIRED/)
  fs.appendFileSync(join(installed.destination, 'docker-compose.prod.yml'), 'changed')
  assert.throws(() => installBundle(path, bytes, value.release, hash(bytes)))
  assert.throws(() => serverRoot('/srv/pizza;bad'))
}))
test('server refuses symlink destinations and unlisted files', () => fixture(path => {
  const value = bundle(), bytes = JSON.stringify(value)
  const installed = installBundle(path, bytes, value.release, hash(bytes))
  fs.writeFileSync(join(installed.destination, 'unlisted'), '')
  assert.throws(() => installBundle(path, bytes, value.release, hash(bytes)))
  fs.unlinkSync(join(installed.destination, 'unlisted'))
  const file = join(installed.destination, 'release.json'), copy = join(path, 'copy')
  fs.renameSync(file, copy);fs.symlinkSync(copy, file)
  assert.throws(() => installBundle(path, bytes, value.release, hash(bytes)))
}))
test('validated delivery supplies exact paths to the coordinator; a rejected candidate stops before backup', async () => asyncFixture(async path => {
  const value = bundle(), bytes = JSON.stringify(value), calls = []
  fs.writeFileSync(join(path, 'shared/state/state.json'), '{}', { mode: 0o600 })
  fs.writeFileSync(join(path, 'shared/runtime.env'), 'PRIVATE_CANARY=fixture', { mode: 0o600 })
  fs.writeFileSync(join(path, 'shared/backup-settings.json'), '{}', { mode: 0o600 })
  const api = { config: value => value, DockerCoordinator: class {}, assertOperationLock: () => calls.push('lock'),
    readState: () => ({ current: manifest, operation: null }), checkCandidate: () => calls.push('candidate'),
    backupRelease: (...args) => calls.push(['backup', args]), continueRelease: (...args) => calls.push(['continue', args]) }
  await receive(path, bytes, value.release, hash(bytes), async () => api)
  const [, args] = calls.find(call => call[0] === 'backup')
  assert.equal(args[0], join(path, 'shared/state'));assert.deepEqual(args[1], manifest)
  assert.equal(args[2], join(path, 'releases/v1.2.3-123'));assert.equal(args[3], join(path, 'shared/runtime.env'))
  assert.equal(args[4], join(path, 'shared/backups'))
  assert.equal(JSON.stringify(value).includes('PRIVATE_CANARY'), false)
  api.checkCandidate = () => { throw new Error('foreign candidate') };calls.length = 0
  await assert.rejects(receive(path, bytes, value.release, hash(bytes), async () => api), /foreign candidate/)
  assert.deepEqual(calls, ['lock'])
}))
test('adapter calls existing coordinator under its lock, resumes migrations, and never auto-recovers', () => {
  const calls = [], driver = {}, state = { current: manifest, operation: null }
  const api = { assertOperationLock: () => calls.push('lock'), readState: () => state,
    checkCandidate: () => calls.push('candidate'), backupRelease: (...args) => calls.push(['backup', args]),
    continueRelease: (...args) => { calls.push(['continue', args]);return 'completed' } }
  const args = ['/state', manifest, '/bundle', '/runtime', '/backups', driver]
  assert.equal(runCoordinator(api, ...args), 'completed')
  assert.deepEqual(calls.slice(0, 2), ['lock', 'candidate'])
  assert.deepEqual(calls.slice(2), [['backup', args], ['continue', args]])
  calls.length = 0
  assert.throws(() => runCoordinator(api, '/state', { ...manifest, pipeline_id: '122' }, '/bundle', '/runtime', '/backups', driver))
  assert.deepEqual(calls, ['lock'])
  state.operation = { phase: 'migrating' };calls.length = 0
  runCoordinator(api, ...args);assert.equal(calls.some(call => Array.isArray(call) && call[0] === 'backup'), false)
  api.continueRelease = () => { throw new Error('migration failed') }
  assert.throws(() => runCoordinator(api, ...args), /migration failed/)
  api.assertOperationLock = () => { throw new Error('busy') };calls.length = 0
  assert.throws(() => runCoordinator(api, ...args), /busy/);assert.deepEqual(calls, [])
})
test('SSH adapter uses the same nonblocking directory lock as release.sh', async () => asyncFixture(async path => {
  const wrapper = join(root, 'docker/release/deploy-server.sh')
  const directory = join(path, 'shared/state'), state = join(directory, 'state.json')
  fs.writeFileSync(state, 'PRIVATE_CANARY=unchanged', { mode: 0o600 })
  // Keep the holder independent: a shell may exec its last command, whose
  // reopening of FD 9 would otherwise release the fixture's only lock.
  const holder = spawn('sh', ['-ec', 'exec 9<"$1"; flock -n -x 9; echo ready; read done', 'sh', directory], { stdio: ['pipe', 'pipe', 'pipe'] })
  try {
    await new Promise((resolve, reject) => {
      holder.stdout.once('data', resolve)
      holder.once('error', reject)
      holder.once('exit', code => reject(new Error(`Lock holder exited: ${code}`)))
    })
    const result = spawnSync('sh', [wrapper, path, 'v1.2.3', 'sha', 'pipeline', 'registry', 'checksum'], { encoding: 'utf8', timeout: 5000 })
    assert.equal(result.error, undefined);assert.equal(result.status, 1)
    assert.match(result.stderr, /lock is busy/)
    assert.doesNotMatch(result.stdout + result.stderr, /PRIVATE_CANARY/)
    const blocked = spawnSync('sh', [join(root, 'docker/release/release.sh'), 'status', directory], { encoding: 'utf8', timeout: 5000 })
    assert.equal(blocked.error, undefined);assert.equal(blocked.status, 1)
    assert.equal(fs.readFileSync(state, 'utf8'), 'PRIVATE_CANARY=unchanged')
    assert.deepEqual(fs.readdirSync(join(path, 'releases')), [])
  } finally {
    if (holder.exitCode === null) {
      const exited = new Promise(resolve => holder.once('exit', resolve))
      holder.stdin.end('done\n')
      await exited
    }
  }
}))

test('diagnostics expose only fixed categories, process metadata and recognized stderr', () => {
  const secret = 'PRIVATE_CANARY=secret key runtime.env bundle CI variable'
  for (const [status, category] of [[255, 'ssh-connection-or-transport'], [1, 'server-command']]) {
    const output = diagnostic({ status, stderr: secret + '\nPermission denied (publickey).', message: secret }, 'ssh-command')
    assert.match(output, new RegExp('\\[' + category + '\\]'))
    assert.match(output, new RegExp('exit_code=' + status))
    assert.match(output, /stderr: Permission denied\./)
    assert.doesNotMatch(output, /PRIVATE_CANARY|publickey|runtime.env|bundle/)
  }
  assert.match(diagnostic({ code: 'ENOENT' }, 'private-key-file'), /system_code=ENOENT/)
  assert.match(diagnostic({ code: 'ETIMEDOUT', signal: 'SIGTERM' }, 'private-key-validation'), /system_code=ETIMEDOUT signal=SIGTERM/)
  assert.match(diagnostic({ stderr: secret }, 'bundle-build'), /unrecognized output withheld/)
  assert.doesNotMatch(diagnostic({ stderr: secret, code: secret, signal: secret }, 'bundle-build'), /PRIVATE_CANARY/)
  assert.match(diagnostic({ stderr: 'Validated bundle delivered. Manual first bootstrap is required; no production services were started.' }, 'ssh-command'), /Manual first bootstrap is required/)
})
for (const [kind, line] of [
  ['image acquisition', 'Production release failed [image-acquisition] stage=nginx-pull image=nginx exit_code=23 reason=registry-access'],
  ['detailed image acquisition', `Production release failed [image-acquisition] stage=nginx-pull image=nginx command="docker pull" reference=${manifest.images.nginx} exit_code=23 reason=registry-access docker_stderr="401 Unauthorized"`],
  ['coordinator', 'Production release failed [coordinator] stage=compose-check'],
]) {
  test(`server CLI and SSH retain the safe ${kind} diagnostic and reject arbitrary output`, () => fixture(path => {
    const value = buildBundle(env, manifest, file => {
      if (file.endsWith('/coordinator.mjs')) return `export function backupRelease() { throw new Error(${JSON.stringify(line)}, { cause: new Error("PRIVATE_CANARY") }) }`
      if (file.endsWith('/state.mjs')) return 'export function assertOperationLock() {}\nexport function checkCandidate() {}\nexport function readState() { return { current: { pipeline_id: "122" } } }'
      if (file.endsWith('/backup.mjs')) return 'export const config = value => value'
      if (file.endsWith('/coordinator-docker.mjs')) return 'export class DockerCoordinator {}'
      if (file.endsWith('/release-run.mjs')) return 'export function continueRelease() { throw new Error("PRIVATE_CANARY") }'
      return fs.readFileSync(join(root, file), 'utf8')
    })
    for (const [file, contents] of [['state/state.json', '{}'], ['runtime.env', 'PRIVATE_CANARY'], ['backup-settings.json', '{}']]) {
      fs.writeFileSync(join(path, 'shared', file), contents, { mode: 0o600 })
    }
    const bytes = JSON.stringify(value)
    const result = spawnSync('sh', [join(root, 'docker/release/deploy-server.sh'),
      path, value.release.tag, value.release.sha, value.release.pipeline, value.release.registry, hash(bytes)],
    { input: bytes, encoding: 'utf8' })
    assert.equal(result.status, 1)
    assert.equal(result.stderr.split('\n')[0], line)
    const output = diagnostic(result, 'ssh-command', value)
    assert.match(output, /server-command.*exit_code=1/)
    assert.ok(output.includes(line))
    const invalid = kind.endsWith('image acquisition')
      ? [line.replace('registry-access', 'PRIVATE_CANARY'), line.replace('image=nginx', 'image=php')]
      : [line.replace('compose-check', 'PRIVATE_CANARY')]
    for (const stderr of [line + ' PRIVATE_CANARY', 'PRIVATE_CANARY ' + line, ...invalid]) {
      assert.match(diagnostic({ status: 1, stderr }, 'ssh-command', value), /unrecognized output withheld/)
    }
    assert.doesNotMatch(output, /PRIVATE_CANARY/)
  }))
}

test('spawn diagnostics preserve null status, allowed system codes and signals without arbitrary output', () => {
  const secret = 'PRIVATE_CANARY'
  const hidden = { message: secret, stdout: secret, stderr: secret, spawnargs: [secret] }
  assert.equal(diagnostic({ status: null }, 'ssh-command'), 'Production deployment failed [ssh-process]. status=null\n')
  assert.equal(diagnostic({}, 'ssh-command'), 'Production deployment failed [ssh-process].\n')
  for (const code of ['EAGAIN', 'ENOENT', 'EACCES', 'EPERM', 'EISDIR', 'ETIMEDOUT', 'ENOBUFS']) {
    assert.equal(diagnostic({ ...hidden, status: null, code }, 'private-key-validation'),
      'Production deployment failed [private-key-validation]. status=null system_code=' + code + ' stderr: [unrecognized output withheld]\n')
  }
  for (const signal of ['SIGINT', 'SIGTERM', 'SIGKILL', 'SIGPIPE']) {
    assert.equal(diagnostic({ ...hidden, status: null, signal }, 'ssh-command'),
      'Production deployment failed [ssh-process]. status=null signal=' + signal + ' stderr: [unrecognized output withheld]\n')
  }
  assert.equal(diagnostic({ ...hidden, status: null, code: secret, signal: secret }, 'ssh-command'),
    'Production deployment failed [ssh-process]. status=null stderr: [unrecognized output withheld]\n')
})
test('delivery failures identify file, key, host matching and remote command stages without secrets', () => fixture(path => {
  const key = join(path, 'private'), hosts = join(path, 'hosts')
  fs.writeFileSync(key, 'PRIVATE_CANARY');fs.writeFileSync(hosts, 'vps.example.test ssh-ed25519 AAAA\n')
  const config = { DEPLOY_HOST: 'vps.example.test', DEPLOY_USER: 'pizza', DEPLOY_PORT: '22', DEPLOY_ROOT: '/srv/pizza', SSH_PRIVATE_KEY: key, SSH_KNOWN_HOSTS: hosts }
  for (const [index, category] of ['private-key-validation', 'known-hosts-validation', 'known-hosts-match', 'server-command'].entries()) {
    let call = 0, copiedKey
    assert.throws(() => deliver(config, bundle(), (command, args) => {
      if (args.includes('-y')) copiedKey = args.at(-1)
      if (call++ === index) throw { status: 1, stderr: 'PRIVATE_CANARY', message: 'PRIVATE_CANARY' }
    }), error => {
      assert.ok(error.message.includes('[' + category + ']'))
      assert.match(error.message, /exit_code=1/)
      assert.doesNotMatch(error.message, /PRIVATE_CANARY/)
      return true
    })
    assert.equal(fs.existsSync(copiedKey), false)
  }
  assert.throws(() => deliver(config, bundle(), () => { throw { status: null, code: 'ENOENT' } }), /private-key-validation.*system_code=ENOENT/)
  for (const [name, category] of [['SSH_PRIVATE_KEY', 'private-key-file'], ['SSH_KNOWN_HOSTS', 'known-hosts-file']]) {
    assert.throws(() => deliver({ ...config, [name]: join(path, 'missing') }, bundle()), new RegExp(category + '.*system_code=ENOENT'))
  }
  fs.writeFileSync(hosts, 'PRIVATE_CANARY malformed')
  assert.throws(() => deliver(config, bundle()), /known-hosts-format/)
}))

test('CLI catch reports safe repository failure without child stdout, stderr or CI secrets', () => fixture(path => {
  const bin = join(path, 'bin')
  fs.mkdirSync(bin)
  fs.writeFileSync(join(bin, 'git'), '#!/bin/sh\necho PRIVATE_CANARY\necho PRIVATE_CANARY >&2\nexit 42\n', { mode: 0o700 })
  const result = spawnSync(process.execPath, [join(root, 'docker/release/deploy-ssh.mjs')], {
    encoding: 'utf8', cwd: path, env: { ...process.env, PATH: bin, CI_COMMIT_TAG: 'PRIVATE_CANARY' },
  })
  assert.equal(result.status, 1)
  assert.match(result.stderr, /repository-tag.*exit_code=42.*unrecognized output withheld/)
  assert.match(result.stderr, /no automatic rollback/)
  assert.doesNotMatch(result.stdout + result.stderr, /PRIVATE_CANARY/)
}))
