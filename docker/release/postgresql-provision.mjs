import { spawnSync } from 'node:child_process'
import { randomBytes } from 'node:crypto'
import { readFileSync } from 'node:fs'
import { fileURLToPath, pathToFileURL } from 'node:url'
import { checkCredentialContract, readCredentialContract } from './state.mjs'

const files = ['./postgresql/prepare.sql', '../../app/database/postgresql/table-access.sql', './postgresql/verify.sql']
  .map(path => fileURLToPath(new URL(path, import.meta.url)))

const logins = ['runtime', 'migrator', 'catalog_worker']
const passwordInput = target => logins.map(key => (target[key + '_password'] + '\n').repeat(2)).join('')
const catalogBody = () => readFileSync(new URL('../../app/database/postgresql/catalog-change-body.sql', import.meta.url), 'utf8').replaceAll('\r\n', '\n')

// Bootstrap owns a new cluster without a published port. Run the same transaction
// inside PostgreSQL, reserving stdin for psql's private password confirmations.
export function provisionBootstrapDatabase(backup, target, mode) {
  if (!['prepared', 'split'].includes(target?.mode) || !['prepare', 'verify'].includes(mode)) {
    throw new Error('CATALOG_POSTGRES_REQUIRED')
  }
  const sql = files.map(path => readFileSync(path, 'utf8')).join('\n')
  const result = spawnSync('docker', ['exec', '-i', backup.config.postgres_container, 'bash', '-ec',
    'exec psql -XqwAt -U "$POSTGRES_USER" -d "$POSTGRES_DB" -1 -v ON_ERROR_STOP=1 ' +
    '-v "mode=$1" -v "prepare=$2" -v "catalog_body=$3" -f <(printf "%s\\n" "$4")',
    'provision', mode, String(mode === 'prepare'), catalogBody(), sql], {
    env: backup.env, input: mode === 'prepare' ? passwordInput(target) : '', timeout: 120000,
  })
  if (result.status !== 0) throw new Error('CATALOG_POSTGRES_UNVERIFIED')
}

export function provision(mode, runtime, manifest, env = process.env) {
  if (!['prepare', 'verify'].includes(mode)) throw new Error('Expected prepare or verify')
  const contract = readCredentialContract(runtime, manifest)
  const { PGHOST, PGPORT, PGDATABASE, PGUSER, PGPASSWORD } = env
  if (!PGHOST || PGHOST.includes(',') || !/^[0-9]+$/.test(PGPORT) || !PGDATABASE || /[=]|:\/\//.test(PGDATABASE)) {
    throw new Error('Explicit PGHOST, PGPORT and application PGDATABASE required')
  }
  if (checkCredentialContract(contract, { POSTGRES_DB: PGDATABASE, POSTGRES_USER: PGUSER, POSTGRES_PASSWORD: PGPASSWORD }) === 'legacy') {
    throw new Error('Expected a prepared or split target contract')
  }
  // Only the short-lived libpq client receives its own password. Disable rc,
  // inherited PGOPTIONS and interactive fallback. SSL settings stay operator-controlled.
  const base = { PATH: env.PATH, LC_ALL: 'C', PGHOST, PGPORT, PGDATABASE, PGCONNECT_TIMEOUT: '5' }
  for (const key of ['PGSSLMODE', 'PGSSLROOTCERT', 'PGSSLCERT', 'PGSSLKEY']) {
    if (env[key]) base[key] = env[key]
  }
  function psql(user, password, args, input = '') {
    return spawnSync('psql', ['-X', '-w', '-qAt', '-v', 'ON_ERROR_STOP=1', ...args], {
      env: { ...base, PGUSER: user, PGPASSWORD: password }, input, encoding: 'utf8',
      detached: true, timeout: 120000,
    })
  }
  function authenticate(user, password) {
    // Reject trust/peer authentication: a successful connection must prove the credential.
    const query = ['-c', 'SELECT session_user']
    const login = psql(user, password, query)
    if (login.error?.code === 'ENOENT') throw new Error('PostgreSQL client psql is required')
    if (login.status !== 0 || login.stdout.trim() !== user) throw new Error('PostgreSQL login failed for ' + user)
    const rejected = psql(user, randomBytes(32).toString('hex'), query)
    if (rejected.status !== 2 || !rejected.stderr?.includes('password authentication failed')) {
      throw new Error('Password authentication is required for ' + user)
    }
  }
  authenticate(PGUSER, PGPASSWORD)
  const existing = psql(PGUSER, PGPASSWORD, ['-c', "SELECT EXISTS (SELECT FROM pg_catalog.pg_roles WHERE rolname = 'pizza_runtime')"])
  if (existing.status !== 0) throw new Error('Cannot inspect PostgreSQL roles')
  const checkLogins = () => {
    for (const login of logins) authenticate('pizza_' + login, contract.target[login + '_password'])
  }
  if (existing.stdout.trim() === 't') checkLogins()

  // psql reads SQL from files and \password confirmations from its private stdin.
  // libpq creates the SCRAM verifier, so SQL statements contain no plaintext passwords.
  const input = mode === 'prepare' && existing.stdout.trim() === 'f'
    ? passwordInput(contract.target) : ''
  const result = psql(PGUSER, PGPASSWORD, ['-1', '-v', 'mode=' + mode, '-v', 'prepare=' + (mode === 'prepare'),
    '-v', 'catalog_body=' + catalogBody(),
    ...files.flatMap(path => ['-f', path])], input)
  if (result.status !== 0) {
    // Never echo a server query, DETAIL, context, arguments or password prompt.
    const reason = result.stderr?.match(/ERROR:\s+pizza: ([^\r\n]+)/)?.[1]
    throw new Error('PostgreSQL provision transaction failed: ' + (reason ?? 'check target schema, permissions and locks'))
  }
  checkLogins()
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
  try {
    const [mode, runtime, manifestPath, ...extra] = process.argv.slice(2)
    if (!runtime || !manifestPath || extra.length) throw new Error('Usage: postgresql-provision.mjs prepare|verify runtime.env manifest.json')
    provision(mode, runtime, JSON.parse(readFileSync(manifestPath, 'utf8')))
    console.log('PostgreSQL ' + mode + ' completed.')
  } catch (error) {
    console.error(error.message)
    process.exitCode = 1
  }
}
