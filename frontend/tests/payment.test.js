import { afterEach, beforeEach, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { IDBFactory } from 'fake-indexeddb'
import App from '../src/App.vue'
import PaymentOrderView from '../src/components/PaymentOrderView.vue'
import { redirectToPayment } from '../src/paymentNavigation.js'
import { product, productPage } from './fixtures.js'

vi.mock('../src/paymentNavigation.js', () => ({
  redirectToPayment: vi.fn(url => url === 'https://yoomoney.ru/confirmation'),
}))

let wrapper
const order = { id: 9, status: 'created', payment_method: 'online', total_price: '25.00', items: [{ id: 2, product_name: product.name, price: '25.00', quantity: 1 }] }
const payment = {
  id: 4, order_id: 9, status: 'pending', confirmation_url: 'https://yoomoney.ru/confirmation',
  resume_url: '/api/orders/9/payments/4',
}
const profile = { id: 1, name: 'Buyer', role: 'user' }
const cart = { id: 1, user_id: 1, items: [{ id: 2, product_id: 7, quantity: 1, product }] }
const reply = (data, status = 200) => ({ ok: status < 400, status, json: async () => data })
function mountShop(overrides) {
  const fetch = vi.fn(async (url, options) => {
    const response = overrides(url, options)
    if (response !== undefined) return response
    if (url === '/api/me') return reply(profile)
    if (url === '/api/cart') return reply({ data: cart })
    if (url === '/api/orders/checkout-options') return reply({ online_payment_available: true, manual_checkout_available: true })
    if (url.includes('/products')) return reply(productPage())
    throw new Error(`Unexpected request ${url}`)
  })
  vi.stubGlobal('fetch', fetch)
  wrapper = mount(App)
  return fetch
}
async function click(label) {
  const button = wrapper.findAll('button').find(element => element.text() === label)
  expect(button, label).toBeTruthy()
  await button.trigger('click')
  await flushPromises()
}
async function startCheckout() {
  await flushPromises()
  await wrapper.get('.cart-link').trigger('click')
  await flushPromises()
  await click('Оформить заказ')
  for (const field of ['region', 'city', 'street', 'house', 'postal_code']) {
    await wrapper.get(`[name=${field}]`).setValue('Value')
  }
}
async function startOnlineCheckout() {
  await startCheckout()
  await wrapper.get('[name=payment_method][value=online]').setValue(true)
}
beforeEach(() => {
  document.cookie = 'XSRF-TOKEN=checkout-test'
  vi.stubGlobal('indexedDB', new IDBFactory())
})
afterEach(() => {
  wrapper?.unmount()
  window.history.replaceState(null, '', '/')
  localStorage.clear()
  sessionStorage.clear()
})

it('creates the online order once and navigates to the provider without showing paid', async () => {
  const fetch = mountShop(url => url === '/api/orders' ? reply({ data: order, payment }, 201) : undefined)
  await startOnlineCheckout()
  expect(wrapper.findAll('input[name=payment_method]')).toHaveLength(2)
  expect(wrapper.text()).toContain('Без онлайн-оплаты')
  expect(wrapper.text()).toContain('Онлайн-оплата через ЮKassa (тестовый режим)')
  expect(wrapper.get('button[type=submit]').text()).toBe('Перейти к оплате')
  await wrapper.get('form').trigger('submit')
  await flushPromises()
  const posts = fetch.mock.calls.filter(([url]) => url === '/api/orders')
  expect(posts).toHaveLength(1)
  expect(posts[0][1].headers['Idempotency-Key']).toMatch(/^[0-9a-f-]{36}$/)
  expect(JSON.parse(posts[0][1].body).payment_method).toBe('online')
  expect(redirectToPayment).toHaveBeenCalledWith(payment.confirmation_url)
  expect(wrapper.text()).not.toContain('Оплата подтверждена.')
  expect(sessionStorage.getItem('pizza.checkout.1')).toBeNull()
})

it('blocks checkout when online payment is unavailable', async () => {
  const fetch = mountShop(url => url === '/api/orders/checkout-options'
    ? reply({ online_payment_available: false })
    : undefined)
  await startCheckout()
  expect(wrapper.findAll('[name=payment_method]')).toHaveLength(0)
  expect(wrapper.text()).toContain('Онлайн-оплата временно недоступна')
  expect(wrapper.get('button[type=submit]').attributes('disabled')).toBeDefined()
  await wrapper.get('form').trigger('submit')
  await flushPromises()
  expect(fetch.mock.calls.filter(([url]) => url === '/api/orders')).toHaveLength(0)
})

it.each([false, true])('places an unpaid order when online availability is %s', async onlineAvailable => {
  const manual = { ...order, payment_method: 'manual', paid_at: null }
  const fetch = mountShop(url => {
    if (url === '/api/orders/checkout-options') return reply({ online_payment_available: onlineAvailable, manual_checkout_available: true })
    if (url === '/api/orders') return reply({ data: manual }, 201)
    if (url.startsWith('/api/orders?')) return reply({ data: [manual] })
  })
  await startCheckout()
  const online = wrapper.find('[name=payment_method][value=online]')
  expect(online.exists()).toBe(onlineAvailable)
  if (onlineAvailable) await online.setValue(true)
  await wrapper.get('[name=payment_method][value=manual]').setValue(true)
  expect(wrapper.get('button[type=submit]').text()).toBe('Оформить заказ')
  await wrapper.get('form').trigger('submit')
  await flushPromises()
  expect(wrapper.get('h1').text()).toBe('Мои заказы')
  expect(wrapper.text()).toContain('Заказ №9 оформлен')
  expect(JSON.parse(fetch.mock.calls.find(([url]) => url === '/api/orders')[1].body).payment_method).toBe('manual')
  expect(redirectToPayment).not.toHaveBeenCalled()
})

it('does not accept a checkout response without a payment attempt', async () => {
  mountShop(url => url === '/api/orders' ? reply({ data: order }, 201) : undefined)
  await startOnlineCheckout()
  await wrapper.get('form').trigger('submit')
  await flushPromises()
  expect(wrapper.text()).toContain('Не удалось подтвердить')
  expect(wrapper.text()).not.toContain('Оплата подтверждена.')
  expect(redirectToPayment).not.toHaveBeenCalled()
  expect(sessionStorage.getItem('pizza.checkout.1')).not.toBeNull()
})

it.each([['online', 0], ['online', 503], ['manual', 0], ['manual', 503]])('resumes %s checkout after failure %s, reload and an emptied cart', async (method, status) => {
  const seen = new Map()
  const attempts = []
  const api = (url, options) => {
    if (url === '/api/cart' && attempts.length) return reply({ data: { ...cart, items: [] } })
    if (url.startsWith('/api/orders?')) return reply({ data: [] })
    if (url !== '/api/orders') return
    const key = options.headers['Idempotency-Key']
    attempts.push([key, options.body, options.headers['X-Pizza-Checkout-Cart']])
    const existing = seen.get(key)
    if (existing) return reply(existing)
    seen.set(key, { data: { ...order, payment_method: method }, ...(method === 'online' ? { payment } : {}) })
    return status ? reply({}, status) : Promise.reject(new Error('timeout'))
  }

  mountShop(api)
  await startCheckout()
  await wrapper.get(`[name=payment_method][value=${method}]`).setValue(true)
  await wrapper.get('form').trigger('submit')
  await flushPromises()
  expect(wrapper.text()).toContain(method === 'online' && status === 503 ? 'Онлайн-оплата временно недоступна' : 'Не удалось подтвердить')
  expect(redirectToPayment).not.toHaveBeenCalled()
  wrapper.unmount()

  mountShop(api)
  await flushPromises()
  await click('Вернуться к оформлению')
  expect(wrapper.get('[name=city]').element.value).toBe('Value')
  expect(wrapper.text()).toContain(`Выбранный способ оплаты — ${method === 'online' ? 'онлайн-оплата через ЮKassa' : 'без онлайн-оплаты'}`)
  await click('Повторить отправку заказа')
  expect(attempts).toHaveLength(2)
  expect(attempts[0]).toEqual(attempts[1])
  expect(seen.size).toBe(1)
  if (method === 'online') expect(redirectToPayment).toHaveBeenCalledWith(payment.confirmation_url)
  else {
    expect(redirectToPayment).not.toHaveBeenCalled()
    expect(wrapper.text()).toContain('Заказ №9 оформлен')
  }
})

it('reads the current order status on return without an extra status button', async () => {
  window.history.replaceState(null, '', '/orders?payment_order=9&status=succeeded')
  let paid = false
  const fetch = mountShop(url => url === '/api/orders/9' ? reply({
    data: { ...order, status: paid ? 'paid' : 'created' },
    payment: { ...payment, status: paid ? 'succeeded' : 'pending', confirmation_url: null },
  }) : undefined)
  await flushPromises()
  expect(wrapper.text()).toContain('Оплата пока не подтверждена.')
  expect(wrapper.text()).not.toContain('Оплата подтверждена.')
  expect(wrapper.text()).not.toContain('Проверить статус')
  expect(fetch.mock.calls.filter(([url]) => url === '/api/orders/9')).toHaveLength(1)
  expect(redirectToPayment).not.toHaveBeenCalled()
  paid = true
  expect(wrapper.text()).toContain('Оплата пока не подтверждена.')
})

it('shows the confirmed order despite a provider error and resumes without creating a new checkout', async () => {
  const fetch = mountShop((url, options) => {
    if (url === '/api/orders') return reply({ data: order, payment: {
      ...payment, confirmation_url: null, error: { message: 'Сервис оплаты временно недоступен.' },
    } }, 201)
    if (url === payment.resume_url && options.method === 'POST') return reply({ data: payment })
  })
  await startOnlineCheckout()
  await wrapper.get('form').trigger('submit')
  await flushPromises()
  expect(wrapper.text()).toContain('Сервис оплаты временно недоступен.')
  expect(wrapper.text()).not.toContain('Оплата подтверждена.')
  expect(redirectToPayment).not.toHaveBeenCalled()
  expect(sessionStorage.getItem('pizza.checkout.1')).toBeNull()
  await click('Продолжить оплату')
  expect(fetch.mock.calls.filter(([url]) => url === '/api/orders')).toHaveLength(1)
  expect(redirectToPayment).toHaveBeenLastCalledWith(payment.confirmation_url)
})

it('shows pending reconciliation without offering to submit another payment', async () => {
  const stopped = { ...payment, confirmation_url: null, resume_url: null, manual_review_required: true }
  const request = vi.fn().mockResolvedValue({ data: order, payment: stopped })
  wrapper = mount(PaymentOrderView, {
    props: { orderId: 9 },
    global: { provide: { api: { request } } },
  })
  await flushPromises()
  expect(wrapper.text()).toContain('Платёж ожидает сверки.')
  expect(wrapper.text()).not.toContain('Продолжить оплату')
  expect(wrapper.text()).not.toContain('Оплатить заново')
  expect(wrapper.text()).not.toContain('Проверить статус')
  expect(request.mock.calls).toEqual([['/orders/9']])
  expect(redirectToPayment).not.toHaveBeenCalled()
})

it('offers a replacement only for a confirmed canceled attempt', async () => {
  const canceled = { ...payment, status: 'canceled', confirmation_url: null, retry_url: '/api/orders/9/payments/4/retry' }
  const request = vi.fn().mockResolvedValue({ data: { ...payment, id: 5 } })
  wrapper = mount(PaymentOrderView, {
    props: { orderId: 9, initialOrder: order, initialPayment: canceled },
    global: { provide: { api: { request } } },
  })
  expect(wrapper.text()).toContain('Платёж отменён.')
  expect(wrapper.text()).not.toContain('Продолжить оплату')
  await click('Оплатить заново')
  expect(request).toHaveBeenCalledExactlyOnceWith('/orders/9/payments/4/retry', { method: 'POST' })
  expect(redirectToPayment).toHaveBeenCalledWith(payment.confirmation_url)
})

it('rejects non-HTTPS and credential-bearing links before redirecting', async () => {
  const real = await vi.importActual('../src/paymentNavigation.js')
  expect(real.redirectToPayment('http://yoomoney.ru/confirmation')).toBe(false)
  expect(real.redirectToPayment('javascript:alert(1)')).toBe(false)
  expect(real.redirectToPayment('https://user:pass@yoomoney.ru/confirmation')).toBe(false)
})

it('asks for login on a return with an expired session and opens the owned order after login', async () => {
  window.history.replaceState(null, '', '/orders?payment_order=9')
  let loggedIn = false
  const fetch = mountShop(url => {
    if (url === '/api/me' && !loggedIn) return reply({}, 401)
    if (url === '/api/csrf-cookie') return reply(null, 204)
    if (url === '/api/login') {
      loggedIn = true
      return reply(profile)
    }
    if (url === '/api/orders/9') return reply({ data: order, payment })
  })
  await flushPromises()
  expect(wrapper.get('h1').text()).toBe('Вход')
  expect(fetch.mock.calls.some(([url]) => url === '/api/orders/9')).toBe(false)
  await wrapper.get('[name=email]').setValue('buyer@example.test')
  await wrapper.get('[name=password]').setValue('Test-password-123')
  await wrapper.get('form').trigger('submit')
  await flushPromises()
  expect(wrapper.text()).toContain('Оплата пока не подтверждена.')
  expect(fetch.mock.calls.filter(([url]) => url === '/api/orders/9')).toHaveLength(1)
})

it('leaves an unavailable order unconfirmed and offers order history navigation', async () => {
  window.history.replaceState(null, '', '/orders?payment_order=9')
  let available = false
  mountShop(url => url === '/api/orders/9'
    ? (available ? reply({ data: order, payment }) : reply({}, 503))
    : undefined)
  await flushPromises()
  expect(wrapper.get('[role=alert]').text()).toContain('Сервис недоступен')
  expect(wrapper.text()).not.toContain('Оплата подтверждена.')
  expect(wrapper.text()).not.toContain('Проверить статус')
  expect(wrapper.text()).toContain('Мои заказы')
  expect(available).toBe(false)
})

it('shows a confirmed payment separately from order cancellation and offers no new payment', () => {
  const request = vi.fn()
  const wrapper = mount(PaymentOrderView, {
    props: {
      orderId: 9,
      initialOrder: { ...order, status: 'cancelled' },
      initialPayment: { ...payment, status: 'succeeded', test: true },
    },
    global: { provide: { api: { request } } },
  })

  expect(wrapper.text()).toContain('Оплата подтверждена.')
  expect(wrapper.text()).toContain('Онлайн-оплата через YooKassa (тестовая)')
  expect(wrapper.text()).toContain('Заказ отменён, платёж требует обработки администратором.')
  expect(wrapper.text()).not.toMatch(/Ожидаем подтверждения|возврат|Оплатить заново|Продолжить оплату/i)
  expect(request).not.toHaveBeenCalled()
  expect(redirectToPayment).not.toHaveBeenCalled()
  wrapper.unmount()
})
