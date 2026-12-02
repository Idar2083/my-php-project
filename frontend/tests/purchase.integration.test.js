// Real HTTP API + Vue/jsdom integration. This is not a browser E2E test.
import { IDBFactory } from 'fake-indexeddb'
import { randomUUID } from 'node:crypto'
import { afterEach, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import App from '../src/App.vue'
let wrapper
afterEach(() => wrapper?.unmount())
const enabled = !!process.env.UI_API_URL && !!process.env.UI_TEST_ADMIN_PASSWORD

it.runIf(enabled)('requires online payment through the real API and preserves the cart when YooKassa is disabled', async () => {
  const origin = new URL(process.env.UI_API_URL)
  expect(origin.hostname).toBe('127.0.0.1')
  vi.stubEnv('VITE_API_BASE_URL', '/api')
  vi.stubGlobal('indexedDB', new IDBFactory())
  const nativeFetch = globalThis.fetch
  const cookies = new Map()
  const responses = []
  function browserHeaders() {
    return { Accept: 'application/json', Origin: origin.origin, 'X-Pizza-Client': 'spa', Cookie: [...cookies.values()].join('; ') }
  }
  vi.stubGlobal('fetch', async (url, options) => {
    const headers = options?.credentials === 'same-origin'
      ? { ...options.headers, ...browserHeaders() }
      : options?.headers
    const response = await nativeFetch(new URL(url, origin), { ...options, headers })
    responses.push(`${options?.method || 'GET'} ${new URL(url, origin).pathname} ${response.status}`)
    if (options?.credentials === 'same-origin') {
      for (const cookie of response.headers.getSetCookie()) {
        const pair = cookie.split(';', 1)[0]
        const name = pair.split('=', 1)[0]
        cookies.set(name, pair)
        if (name === 'XSRF-TOKEN') document.cookie = pair
      }
    }
    return response
  })
  wrapper = mount(App)
  const wait = async predicate => vi.waitFor(() => expect(predicate(), `${predicate}\n${responses.join('\n')}`).toBeTruthy(), { timeout: 15000, interval: 30 })
  const text = () => wrapper.text()
  async function click(label) {
    const find = () => label === 'Корзина' ? wrapper.find('.cart-link') :
      wrapper.findAll('button').find(button => button.text() === label)
    await wait(() => find()?.exists() && find().attributes('disabled') === undefined)
    const button = find()
    if (button.element.closest('.account-actions')?.style.display === 'none') {
      await wrapper.get('.account-name').trigger('click')
    }
    await button.trigger('click')
  }
  await wait(() => text().includes('UI integration pizza'))
  const pizza = () => wrapper.findAll('article').find(card => card.text().includes('UI integration pizza'))
  expect(pizza().text()).toContain('UI integration pizza')
  await pizza().get('.product-purchase > button:not(.text-button)').trigger('click')
  await click('Корзина (1)')
  await wrapper.get('.stepper button:last-child').trigger('click')
  await wait(() => wrapper.find('.cart-total .total').exists() && wrapper.get('.cart-total .total').text() === '25,00')
  await click('Удалить')
  await wait(() => text().includes('Корзина пуста'))
  await click('Каталог')
  await wait(() => !!pizza())
  await pizza().get('.product-purchase > button:not(.text-button)').trigger('click')
  await click('Корзина (1)')
  await click('Оформить заказ')
  await click('Зарегистрироваться')
  const email = `ui-${randomUUID()}@example.test`
  const password = `${randomUUID()}!Az9`
  await wrapper.get('[name=name]').setValue('Real API buyer')
  await wrapper.get('[name=email]').setValue(email)
  await wrapper.get('[name=password]').setValue(password)
  await wrapper.get('form').trigger('submit')
  await wait(() => wrapper.find('h1').text() === 'Оформление заказа')
  expect(responses).toContain('POST /api/cart/import 200')
  expect((await nativeFetch(`${origin.origin}/api/admin/orders`, { headers: browserHeaders() })).status).toBe(403)
  wrapper.unmount()
  wrapper = mount(App)
  await wait(() => text().includes('Real API buyer'))
  const secondTab = mount(App)
  try {
    await wait(() => secondTab.text().includes('Real API buyer'))
  } finally {
    secondTab.unmount()
  }
  expect((await nativeFetch(`${origin.origin}/api/me`, { headers: browserHeaders() })).status).toBe(200)
  const oldHeaders = browserHeaders()
  await wait(() => wrapper.findAll('article').length === 2)
  await wrapper.findAll('article').find(card => card.text().includes('UI integration pizza')).get('.product-purchase > button:not(.text-button)').trigger('click')
  await wait(() => text().includes('Товар добавлен'))
  await click('Корзина')
  await wait(() => wrapper.find('.stepper output').exists() && wrapper.get('.stepper output').text() === '2')
  await wait(() => wrapper.find('.cart-total .total').exists() && wrapper.get('.cart-total .total').text() === '25,00')
  await click('Оформить заказ')
  await wait(() => wrapper.find('[name=region]').exists())
  await wait(() => text().includes('Онлайн-оплата временно недоступна'))
  expect(wrapper.find('[name=payment_method]').exists()).toBe(false)
  expect(wrapper.get('button[type=submit]').attributes('disabled')).toBeDefined()
  await wrapper.get('form').trigger('submit')
  expect(responses.some(line => line.startsWith('POST /api/orders '))).toBe(false)

  const headers = {
    ...browserHeaders(),
    'Content-Type': 'application/json',
    'X-XSRF-TOKEN': decodeURIComponent(cookies.get('XSRF-TOKEN').split('=')[1]),
    'Idempotency-Key': randomUUID(),
  }
  const checkout = async (body, requestHeaders = headers) => nativeFetch(`${origin.origin}/api/orders`, {
    method: 'POST', headers: requestHeaders, body: JSON.stringify({ delivery_method: 'pickup', ...body }),
  })
  const manual = await checkout({ payment_method: 'manual' })
  expect(manual.status).toBe(422)
  expect((await manual.json()).errors).toHaveProperty('payment_method')
  const withoutKey = { ...headers }
  delete withoutKey['Idempotency-Key']
  const missingKey = await checkout({}, withoutKey)
  expect(missingKey.status).toBe(422)
  expect((await missingKey.json()).errors).toHaveProperty('checkout_key')
  expect((await checkout({ payment_method: 'online' })).status).toBe(503)
  await click('Мои заказы')
  await wait(() => text().includes('Заказов пока нет'))
  await click('Корзина')
  await wait(() => wrapper.find('.cart-total .total').exists() && wrapper.get('.cart-total .total').text() === '25,00')
  await click('Выйти')
  await wait(() => text().includes('Вы вышли из аккаунта'))
  expect((await nativeFetch(`${origin.origin}/api/me`, { headers: oldHeaders })).status).toBe(401)
  await click('Войти')
  await wrapper.get('[name=email]').setValue('ui-admin@example.test')
  await wrapper.get('[name=password]').setValue(process.env.UI_TEST_ADMIN_PASSWORD)
  await wrapper.get('form').trigger('submit')
  await wait(() => text().includes('Заказы магазина'))
  await click('Заказы магазина')
  await wait(() => wrapper.get('h1').text() === 'Заказы магазина')
  expect((await nativeFetch(`${origin.origin}/api/admin/orders`, { headers: browserHeaders() })).status).toBe(200)
}, 60000)
