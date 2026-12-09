import assert from 'node:assert/strict'
import { execFileSync } from 'node:child_process'
import test from 'node:test'

test('acceptance Compose publishes only HTTPS and shares the marked test database with the payment worker', () => {
  const config = JSON.parse(execFileSync('docker', [
    'compose', '--env-file', '/dev/null', '-f', 'docker-compose.yookassa.yml', 'config', '--format', 'json',
  ], {
    cwd: new URL('../../', import.meta.url),
    env: {
      PATH: process.env.PATH, STAND_HOST: 'checkout.invalid', STAND_TESTER_CIDR: '127.0.0.1/32',
      STAND_TLS_DIR: '/tmp/checkout-certs', STAND_DB_MARKER: '39652626-094b-411b-b04c-a565b50571dc',
      STAND_SHOP_ID: '123', STAND_SHOP_KEY: 'test_fixture', STAND_APP_KEY: 'fixture', STAND_JWT_SECRET: 'fixture',
      STAND_DB_ADMIN_PASSWORD: 'fixture-admin', STAND_DB_PASSWORD: 'fixture-app',
    },
  }))
  assert.equal(config.name, 'pizza-yookassa-acceptance')
  const { nginx, php, postgres, 'report-scheduler': scheduler } = config.services
  assert.deepEqual(Object.values(config.services).flatMap(service => service.ports || []), nginx.ports)
  assert.deepEqual(nginx.ports.map(port => [port.target, port.published]), [[443, '443']])
  assert.deepEqual(scheduler.environment, php.environment)
  assert.deepEqual(scheduler.command, ['php', '/usr/local/bin/scheduler.php'])
  assert.equal(php.environment.APP_ENV, 'local')
  assert.equal(php.environment.APP_DEBUG, 'false')
  assert.equal(php.environment.YOOKASSA_MODE, 'test')
  assert.equal(php.environment.YOOKASSA_ISOLATED_TEST_ENVIRONMENT, 'true')
  assert.equal(php.environment.DB_HOST, 'postgres')
  assert.equal(php.environment.DB_DATABASE, postgres.environment.POSTGRES_DB)
  assert.equal(php.environment.YOOKASSA_TEST_DATABASE_MARKER, postgres.environment.CHECKOUT_MARKER)
  assert.equal(config.volumes.acceptance_db.name, config.name + '_acceptance_db')
  assert.ok(!config.volumes.acceptance_db.external)
})
