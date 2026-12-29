<script setup>
import { computed, onMounted, onUnmounted, provide, reactive, ref, watch, nextTick } from 'vue'
import { createApi, resource } from './api/client.js'
import ShopHome from './components/ShopHome.vue'
import { cartExceedsLimits, limitMessage, visibleCart } from './cartLimits.js'
import Catalog from './components/Catalog.vue'
import AuthForm from './components/AuthForm.vue'
import CartView from './components/CartView.vue'
import CheckoutView from './components/CheckoutView.vue'
import OrdersView from './components/OrdersView.vue'
import RequestError from './components/RequestError.vue'
import { useServerCart } from './useServerCart.js'
import ShopHeader from './components/ShopHeader.vue'
import NewsPage from './components/NewsPage.vue'
import AboutPage from './components/AboutPage.vue'
import BrandMascot from './components/BrandMascot.vue'
import PaymentOrderView from './components/PaymentOrderView.vue'
import { redirectToPayment } from './paymentNavigation.js'
import { useGuestCart } from './guestCart.js'
const catalogParams = new URLSearchParams(location.search)
const view = ref(catalogParams.get('view') === 'catalog' ? 'catalog' : 'home')
const category = ref(['pizza', 'drink', 'snack', 'dessert'].includes(catalogParams.get('category')) ? catalogParams.get('category') : 'all')
const user = ref(null)
const busy = ref(false)
const error = ref(null)
const notice = ref('')
const guestCart = useGuestCart()
const guestCount = guestCart.count
const guestItems = guestCart.items
const storageWarning = guestCart.warning
const importError = ref(null)
const guestErrors = reactive({})
const catalogFeedback = ref(null)
const adding = ref(false)
const email = ref('')
const address = ref({ delivery_method: 'delivery' })
const submitting = ref(false)
const uncertain = ref(false)
const completedOrder = ref(null)
const checkoutAttempt = ref(null)
const onlineAvailable = ref(false)
const manualAvailable = ref(false)
const paymentMethod = ref('')
const paymentMethodAvailable = computed(() => paymentMethod.value === 'manual' ? manualAvailable.value :
  paymentMethod.value === 'online' && onlineAvailable.value)
const pickupAddress = ref(null)
const paymentOrderId = ref(null)
const initialPayment = ref(null)
const returnId = new URL(window.location.href).searchParams.get('payment_order')
let paymentReturn = /^[1-9][0-9]{0,15}$/.test(returnId ?? '') && Number.isSafeInteger(Number(returnId)) ? returnId : null
const catalogPosition = ref(0)
let lastProduct
let sessionCheckPending = false
let sessionSignalRevision = 0
const sessionSignal = 'pizza.session.changed'
const checkoutPending = ref(false)
let sessionRevision = 0
const restoring = ref(false)
const restoreError = ref(null)
const api = createApi(clearSession, { browserSession: true })
provide('api', api)
const server = useServerCart(api, () => user.value?.id)
const serverItems = computed(() => server.cart.value?.items)
const count = computed(() => user.value ? server.count.value : guestCount.value)
const shownItems = computed(() => user.value ? serverItems.value : guestItems.value)
const effectiveItems = computed(() => visibleCart(shownItems.value, user.value ? server.pending : null, server.paused))
const locked = computed(() => busy.value || submitting.value)
watch(view, async (current, previous) => {
  if (previous === 'catalog') catalogPosition.value = window.scrollY || 0
  const fromHome = previous === 'home' && current === 'catalog'
  if (fromHome) catalogPosition.value = 0
  await nextTick()
  const heading = document.querySelector('#shop-main h1')
  const productAction = current === 'catalog' && !fromHome && lastProduct &&
    document.querySelector(`[data-product-id="${lastProduct}"] .product-add`)
  const focusTarget = productAction || heading
  focusTarget?.focus({ preventScroll: true })
  if (document.scrollingElement) document.scrollingElement.scrollTop = current === 'catalog' ? catalogPosition.value : 0
})
function clearSession() {
  sessionRevision++
  server.reset()
  email.value = ''
  address.value = { delivery_method: 'delivery' }
  uncertain.value = false
  submitting.value = false
  completedOrder.value = null
  checkoutAttempt.value = null
  initialPayment.value = null
  importError.value = null
  catalogFeedback.value = null
  restoreError.value = null
  api.reset()
  if (user.value) {
    view.value = 'login'
    notice.value = 'Сессия завершена. Войдите снова.'
  }
  user.value = null
}
async function restoreSession() {
  if (locked.value || restoring.value) return
  const revision = sessionRevision
  restoring.value = true
  restoreError.value = null
  try {
    const profile = await api.request('/me', { authenticated: false })
    if (revision !== sessionRevision || busy.value) return
    if (!profile?.id || !['user', 'admin'].includes(profile.role)) throw new Error('Не удалось проверить сессию.')
    if (user.value && user.value.id !== profile.id) {
      clearSession()
      view.value = 'catalog'
      notice.value = ''
    }
    if (checkoutPending.value && ['login', 'register'].includes(view.value)) {
      restoring.value = false
      await authenticated(profile, false)
      return
    }
    if (['login', 'register'].includes(view.value) || (view.value === 'admin' && profile.role !== 'admin')) {
      view.value = 'catalog'
    }
    user.value = profile
    restoreOrderReview(profile.id)
    if (paymentReturn && view.value !== 'payment') openPayment(paymentReturn)
    if (!server.loading.value) void server.refresh()
  } catch (failure) {
    if (revision !== sessionRevision || busy.value) return
    if (failure.status === 401) {
      if (user.value) clearSession()
      if (paymentReturn) view.value = 'login'
    } else {
      restoreError.value = failure.status === 403
        ? new Error('Проверка сессии недоступна. Каталог и гостевая корзина работают.')
        : failure
    }
  } finally {
    restoring.value = false
  }
}
function restoreOnVisibility() {
  if (document.visibilityState === 'visible') void restoreSession()
}
function notifySessionChange() {
  try { localStorage.setItem(sessionSignal, `${Date.now()}-${Math.random()}`) } catch { /* Recheck on visibility. */ }
}
function sessionMarker() {
  try { return localStorage.getItem(sessionSignal) } catch { return null }
}
function sessionChanged(event) {
  if (event.key !== sessionSignal) return
  sessionSignalRevision++
  if (locked.value || restoring.value) sessionCheckPending = true
  else void restoreSession()
}
watch([locked, restoring], ([isLocked, checking]) => {
  if (isLocked || checking || !sessionCheckPending) return
  sessionCheckPending = false
  void restoreSession()
})
void restoreSession()
onMounted(() => {
  document.addEventListener('visibilitychange', restoreOnVisibility)
  window.addEventListener('storage', sessionChanged)
})
onUnmounted(() => {
  document.removeEventListener('visibilitychange', restoreOnVisibility)
  window.removeEventListener('storage', sessionChanged)
})
watch(view, target => {
  if (target === 'catalog') return
  const url = new URL(location.href)
  if (url.searchParams.get('view') !== 'catalog') return
  for (const key of ['view', 'page', 'q', 'sort', 'category']) url.searchParams.delete(key)
  history.replaceState(history.state, '', url)
})
function openCategory(value) {
  if (locked.value) return
  category.value = value
  navigate('catalog')
}
function navigate(target) {
  if (locked.value) return
  if (['account', 'orders', 'admin'].includes(target) && !user.value) target = 'login'
  if (!['login', 'register'].includes(target)) checkoutPending.value = false
  if (target === 'admin' && user.value?.role !== 'admin') target = 'catalog'
  if (paymentReturn && !['login', 'register'].includes(target)) {
    paymentReturn = null
    const url = new URL(window.location.href)
    url.searchParams.delete('payment_order')
    window.history.replaceState(window.history.state, '', url)
  }
  view.value = target; error.value = null; notice.value = ''
  if (target === 'cart' && user.value && !server.loading.value) void server.refresh()
}
async function authenticated(profile, notify = true) {
  if (user.value?.id !== profile.id) server.reset()
  sessionRevision++
  restoreError.value = null
  api.reset()
  user.value = profile
  restoreOrderReview(profile.id)
  if (notify) notifySessionChange()
  if (paymentReturn) {
    openPayment(paymentReturn)
    void server.refresh()
    return
  }
  await guestCart.ready
  view.value = guestCount.value || checkoutPending.value ? 'cart' : 'catalog'
  error.value = null
  notice.value = 'Вы вошли в аккаунт.'
  await server.refresh()
  const imported = await importGuestCart(false)
  if (imported && checkoutPending.value) await startCheckout()
}

async function guestAction(item, action) {
  delete guestErrors[item.id]
  try { await action() }
  catch (failure) { guestErrors[item.id] = failure }
}

async function addProduct(product, quantity) {
  if (locked.value || restoring.value || adding.value || (user.value && server.loading.value)) return
  adding.value = true
  lastProduct = product.id
  const revision = sessionRevision
  catalogFeedback.value = { id: product.id, pending: true }
  try {
    if (user.value) {
      if (!await server.add(product, quantity)) throw server.error.value ?? new Error('Не удалось добавить товар.')
    } else await guestCart.add(product, quantity)
    if (revision === sessionRevision) catalogFeedback.value = { id: product.id, added: true }
  } catch (failure) {
    if (revision === sessionRevision) catalogFeedback.value = { id: product.id, error: failure }
  } finally {
    adding.value = false
  }
}

async function startCheckout() {
  if (locked.value || restoring.value || server.loading.value || !shownItems.value?.length ||
    Object.keys(server.pending).length || cartExceedsLimits(effectiveItems.value)) return
  if (!user.value) {
    checkoutPending.value = true
    navigate('login')
    return
  }
  busy.value = true
  try {
    const before = cartSignature()
    if (!await server.refresh() || !user.value) return
    if (before !== cartSignature()) {
      error.value = new Error('Корзина изменилась. Проверьте состав перед оформлением.')
      return
    }
    checkoutPending.value = false
    const options = await api.request('/orders/checkout-options').catch(() => null)
    if (!user.value) return
    pickupAddress.value = options?.pickup_address ?? null
    onlineAvailable.value = options?.online_payment_available === true
    manualAvailable.value = options?.manual_checkout_available === true
    if (!uncertain.value) paymentMethod.value = manualAvailable.value ? 'manual' : onlineAvailable.value ? 'online' : ''
    view.value = 'checkout'
  } finally { busy.value = false }
}

function cartSignature() {
  return JSON.stringify(serverItems.value?.map(item => [item.id, item.quantity, Math.round(Number(item.product.price) * 100)]).sort(([a], [b]) => a - b))
}

async function importGuestCart(retry = true) {
  await guestCart.ready
  if (!guestCount.value) return true
  if (locked.value || !user.value || server.loading.value) return false
  const id = user.value.id
  const revision = sessionRevision
  const signalRevision = sessionSignalRevision
  const marker = sessionMarker()
  const stillCurrent = () => revision === sessionRevision && user.value?.id === id &&
    signalRevision === sessionSignalRevision && marker === sessionMarker()
  busy.value = true
  importError.value = null
  let attempt
  let committed = false
  let needsReview = false
  try {
    if (retry && !await server.refresh()) throw server.error.value ?? new Error('Не удалось проверить корзину.')
    attempt = await guestCart.beginImport(id, retry)
    if (!attempt) throw new Error('Проверьте корзину аккаунта перед повтором. Перенос мог выполняться в другой вкладке.')
    needsReview = true
    const current = await api.request('/me', { authenticated: false })
    if (current?.id !== id || !stillCurrent()) {
      sessionCheckPending = true
      throw new Error('Аккаунт изменился. Проверьте корзину перед повтором переноса.')
    }
    const result = await server.import(attempt.items.map(({ id, quantity }) => ({ product_id: id, quantity })), id)
    if (!result) {
      if (server.error.value?.status === 409) sessionCheckPending = true
      throw server.error.value ?? new Error('Результат переноса не подтверждён. Проверьте корзину аккаунта.')
    }
    if (result.user_id !== id || !attempt.items.every(row => result.items.some(item =>
      (item.product_id ?? item.product?.id) === row.id && item.quantity >= row.quantity))) {
      throw new Error('Состав переноса не подтверждён. Проверьте корзину аккаунта.')
    }
    const after = await api.request('/me', { authenticated: false })
    committed = after?.id === id && stillCurrent()
    if (!committed) {
      sessionCheckPending = true
      throw new Error('Аккаунт изменился во время переноса. Гостевые позиции сохранены.')
    }
  } catch (failure) {
    if (failure.status === 422) needsReview = true
    if (revision === sessionRevision) {
      importError.value = failure
      view.value = 'cart'
    }
  } finally {
    try {
      if (attempt) committed = await guestCart.finishImport(attempt, committed, needsReview && !committed, stillCurrent)
    } catch {
      committed = false
      if (revision === sessionRevision) importError.value = new Error('Не удалось сохранить результат переноса на этом устройстве.')
    } finally { busy.value = false }
  }
  return committed
}

function restoreOrderReview(id) {
  try {
    if (sessionStorage.getItem(`pizza.order-review.${id}`)) uncertain.value = true
    if (!checkoutAttempt.value) {
      const saved = JSON.parse(sessionStorage.getItem(`pizza.checkout.${id}`))
      if (saved?.key && ['online', 'manual'].includes(saved.body?.payment_method)) {
        checkoutAttempt.value = saved
        uncertain.value = true
        paymentMethod.value = saved.body.payment_method
        address.value = { ...saved.body }
        delete address.value.payment_method
      }
    }
  } catch { /* A corrupt draft cannot be replayed. */ }
}

function markOrderReview(id, pending) {
  uncertain.value = pending
  const key = `pizza.order-review.${id}`
  try {
    if (pending) sessionStorage.setItem(key, '1')
    else sessionStorage.removeItem(key)
  } catch { /* The review stays in memory when storage is unavailable. */ }
}

function clearCheckout() {
  const id = user.value.id
  markOrderReview(id, false)
  checkoutAttempt.value = null
  try { sessionStorage.removeItem(`pizza.checkout.${id}`) } catch { /* The order was confirmed. */ }
}

function showCheckoutPayment(order, payment) {
  clearCheckout()
  address.value = { delivery_method: 'delivery' }
  notice.value = ''
  openPayment(order.id, order, payment)
  if (payment.status === 'pending' && payment.confirmation_url) redirectToPayment(payment.confirmation_url)
  void server.refresh()
}

function openPayment(id, order = null, payment = null) {
  paymentOrderId.value = id
  completedOrder.value = order
  initialPayment.value = payment
  error.value = null
  view.value = 'payment'
}

function openCheckoutRecovery() {
  if (!locked.value && user.value && checkoutAttempt.value) {
    error.value = null
    view.value = 'checkout'
  }
}

async function submitOrder(replay = false) {
  if (locked.value || !user.value || (replay ? !checkoutAttempt.value : uncertain.value ||
    !paymentMethodAvailable.value || server.loading.value || !serverItems.value?.length)) return
  const revision = sessionRevision
  submitting.value = true
  error.value = null
  try {
    if (!replay) {
      const before = cartSignature()
      if (!await server.refresh() || revision !== sessionRevision) {
        if (revision === sessionRevision) error.value = server.error.value ?? new Error('Не удалось проверить корзину.')
        return
      }
      if (before !== cartSignature() || Object.keys(server.pending).length) {
        view.value = 'cart'
        error.value = new Error('Корзина изменилась. Проверьте состав перед оформлением.')
        return
      }
      if (cartExceedsLimits(serverItems.value)) {
        view.value = 'cart'
        throw new Error(limitMessage)
      }
      const draft = {
        key: crypto.randomUUID(), cart: before,
        body: {
          ...(address.value.delivery_method === 'pickup' ? { delivery_method: 'pickup' } : address.value),
          payment_method: paymentMethod.value,
        },
      }
      try { sessionStorage.setItem(`pizza.checkout.${user.value.id}`, JSON.stringify(draft)) }
      catch { throw new Error('Не удалось сохранить отправку. Проверьте настройки хранилища браузера.') }
      checkoutAttempt.value = draft
    }
    markOrderReview(user.value.id, true)
    const { key, body, cart } = checkoutAttempt.value
    const result = await api.request('/orders', { method: 'POST', body, checkoutKey: key, checkoutCart: cart })
    const order = resource(result)
    if (revision !== sessionRevision) return
    if (!order.id || !Array.isArray(order.items) || !order.status ||
      order.total_price == null || !Number.isFinite(Number(order.total_price)) ||
      order.payment_method !== body.payment_method ||
      (body.payment_method === 'online' ? result.payment?.order_id !== order.id : result.payment != null)) {
      throw new Error('Неполный ответ заказа.')
    }
    if (body.payment_method === 'manual') {
      clearCheckout()
      address.value = { delivery_method: 'delivery' }
      view.value = 'orders'
      notice.value = `Заказ №${order.id} оформлен.`
      void server.refresh()
    } else {
      showCheckoutPayment(order, result.payment)
    }
  } catch (failure) {
    if (revision !== sessionRevision) return
    if (replay && failure.status === 422 && failure.fields?.cart) {
      clearCheckout()
      void server.refresh()
    } else if (!replay && failure.status && failure.status < 500 && failure.status !== 429) {
      clearCheckout()
    }
    error.value = uncertain.value && failure.status !== 409
      ? new Error(failure.status === 503 && checkoutAttempt.value?.body.payment_method === 'online'
        ? 'Онлайн-оплата временно недоступна. Повторите ту же отправку позже или проверьте историю заказов.'
        : 'Не удалось подтвердить, создан ли заказ. Повторите ту же отправку или проверьте историю заказов.')
      : failure
  } finally {
    if (revision === sessionRevision) submitting.value = false
  }
}

async function verifyOrderState() {
  await server.refresh()
}

async function logout() {
  if (locked.value) return
  busy.value = true; error.value = null
  try {
    await api.request('/logout', { method: 'POST' })
    clearSession()
    notifySessionChange()
    checkoutPending.value = false
    view.value = 'catalog'
    notice.value = 'Вы вышли из аккаунта.'
  } catch (failure) {
    if (!failure.status || failure.status >= 500) {
      try { await api.request('/me', { authenticated: false }) }
      catch (verification) {
        if (verification.status === 401) {
          clearSession()
          notifySessionChange()
          view.value = 'catalog'
          notice.value = 'Вы вышли из аккаунта.'
          return
        }
      }
    }
    if (failure.status !== 401) error.value = failure
  } finally {
    busy.value = false
  }
}
</script>
<template>
  <div class="shop-shell">
    <a class="skip-link" href="#shop-main">К содержимому</a>
    <ShopHeader :user="user" :count="count" :busy="locked" :restoring="restoring" :view="view"
      @navigate="navigate" @logout="logout" />
    <div class="feedback">
      <p v-if="restoring" role="status">Проверяем сессию…</p>
      <RequestError :error="restoreError" />
      <button v-if="restoreError" :disabled="busy" @click="restoreSession">Повторить проверку сессии</button>
      <button v-if="user && checkoutAttempt && view !== 'checkout'" :disabled="locked" @click="openCheckoutRecovery">Вернуться к оформлению</button>
      <RequestError v-if="view !== 'checkout'" :error="error" />
      <p v-if="notice" class="notice" role="status">{{ notice }}</p>
      <p v-if="storageWarning" class="notice warning" role="status">{{ storageWarning }}</p>
    </div>
    <main id="shop-main">
      <ShopHome v-if="view === 'home'" @browse="openCategory" @news="navigate('news')" />
      <KeepAlive>
        <Catalog v-if="view === 'catalog'" v-model:category="category"
          :busy="locked || restoring || adding || (!!user && server.loading.value)"
          :items="effectiveItems" :feedback="catalogFeedback" @add="addProduct" @cart="navigate('cart')" />
      </KeepAlive>
      <div v-if="view === 'home'" class="home-info" aria-label="Как устроен магазин">
        <div><span class="about-number">01</span><strong>Соберите корзину</strong><p class="muted">Добавляйте товары в гостевую корзину без входа.</p></div>
        <div><span class="about-number">02</span><strong>Выберите получение</strong><p class="muted">Доступный вариант будет показан при оформлении.</p></div>
        <div><span class="about-number">03</span><strong>Следите за заказом</strong><p class="muted">История и статусы доступны после входа в аккаунт.</p></div>
      </div>
      <NewsPage v-else-if="view === 'news'" />
      <AboutPage v-else-if="view === 'about'" />
      <AuthForm v-if="view === 'login' || view === 'register'" :key="view" v-model:email="email"
        :register="view === 'register'" :checkout="checkoutPending"
        @switch="navigate(view === 'register' ? 'login' : 'register')" @authenticated="authenticated" @busy="busy = $event" />
      <CartView v-else-if="view === 'cart'" :items="shownItems" :guest-items="user ? guestItems : []"
        :busy="locked || restoring" :loading="!!user && server.loading.value" :pending="server.pending" :paused="server.paused" @retry-row="server.retryRow"
        :error="server.error.value" :import-error="importError" :errors="user ? server.rowErrors : guestErrors"
        :guest-errors="guestErrors" @catalog="navigate('catalog')" @checkout="startCheckout" @retry="server.refresh"
        @import="importGuestCart()" @adjust="(item, delta) => user ? server.adjust(item.id, delta) : guestAction(item, () => guestCart.adjust(item, delta))"
        @remove="item => user ? server.remove(item.id) : guestAction(item, () => guestCart.remove(item.id))"
        @guest-adjust="(item, delta) => guestAction(item, () => guestCart.adjust(item, delta))"
        @guest-remove="item => guestAction(item, () => guestCart.remove(item.id))" />
      <section v-else-if="view === 'account' && user" class="account-page">
        <h1 tabindex="-1">Личный кабинет</h1>
        <div class="account-layout">
          <article class="panel profile-card">
            <span class="profile-avatar" aria-hidden="true">{{ user.name?.trim().charAt(0).toUpperCase() }}</span>
            <div><h2>{{ user.name }}</h2><p v-if="user.email" class="muted">{{ user.email }}</p></div>
          </article>
          <aside class="panel"><h2>История заказов</h2><p class="muted">Состав заказов и актуальные статусы оплаты.</p>
            <button @click="navigate('orders')">Мои заказы</button>
          </aside>
        </div>
      </section>
      <CheckoutView v-else-if="view === 'checkout' && user" v-model="address" v-model:payment-method="paymentMethod" :items="serverItems"
        :busy="submitting" :error="error || server.error.value" :uncertain="uncertain" :can-replay="!!checkoutAttempt"
        :manual-available="manualAvailable" :online-available="onlineAvailable" :payment-method-available="paymentMethodAvailable"
        :pickup-address="pickupAddress" :customer="user" @submit="submitOrder()" @replay="submitOrder(true)"
        @verify="verifyOrderState" @history="navigate('orders')" @cart="navigate('cart')" />
      <PaymentOrderView v-else-if="view === 'payment' && user" :key="paymentOrderId" :order-id="paymentOrderId"
        :initial-order="completedOrder" :initial-payment="initialPayment" @orders="navigate('orders')" @catalog="navigate('catalog')" />
      <OrdersView v-else-if="view === 'orders' && user" key="buyer-orders"
        @payment="openPayment" />
      <OrdersView v-else-if="view === 'admin' && user?.role === 'admin'" key="admin-orders" admin />
    </main>
    <footer class="shop-footer">
      <div class="footer-inner">
        <div class="footer-brand">
          <a href="#home" class="brand" @click.prevent="navigate('home')"><span class="brand-mark" aria-hidden="true"></span>Pizza &amp; Drinks</a>
          <p>Пицца, напитки и меню магазина в одном месте.</p>
        </div>
        <nav aria-label="Разделы сайта" class="footer-column">
          <strong>Магазин</strong>
          <button class="footer-link" @click="navigate('home')">Главная</button>
          <button class="footer-link" @click="openCategory('all')">Каталог</button>
          <button class="footer-link" @click="navigate('news')">Новости</button>
          <button class="footer-link" @click="navigate('about')">О нас</button>
        </nav>
        <nav aria-label="Категории меню" class="footer-column">
          <strong>Категории</strong>
          <button class="footer-link" @click="openCategory('pizza')">Пицца</button>
          <button class="footer-link" @click="openCategory('drink')">Напитки</button>
          <button class="footer-link" @click="openCategory('snack')">Закуски</button>
          <button class="footer-link" @click="openCategory('dessert')">Десерты</button>
        </nav>
        <div class="footer-aside">
          <p>Способ получения и доступные способы оплаты показываются при оформлении.</p>
          <p class="footer-muted">Контакты и социальные сети не настроены.</p>
          <BrandMascot size="footer" />
        </div>
      </div>
      <p class="footer-bottom">© Pizza &amp; Drinks</p>
    </footer>
  </div>
</template>
