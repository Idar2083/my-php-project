<script setup>
import { computed, inject, onMounted, ref } from 'vue'
import { resource } from '../api/client.js'
import { redirectToPayment } from '../paymentNavigation.js'
import OrderDetails from './OrderDetails.vue'
import RequestError from './RequestError.vue'

const props = defineProps({
  orderId: { type: [Number, String], required: true },
  initialOrder: Object,
  initialPayment: Object,
})
defineEmits(['orders', 'catalog'])
const api = inject('api')
const order = ref(props.initialOrder ?? null)
const payment = ref(props.initialPayment ?? null)
const error = ref(null)
const busy = ref(false)
const current = computed(() => payment.value?.order_id === order.value?.id ? payment.value : null)
const paid = computed(() => current.value?.status === 'succeeded')
const paymentPath = computed(() => {
  if (!current.value || current.value.manual_review_required || paid.value || order.value.status !== 'created') return null
  const { id, status, resume_url, retry_url } = current.value
  if (!Number.isSafeInteger(id) || id <= 0) return null
  const path = `/orders/${props.orderId}/payments/${id}`
  if (status === 'pending' && resume_url === `/api${path}`) return path
  if (status === 'canceled' && retry_url === `/api${path}/retry`) return `${path}/retry`
  return null
})
async function readOrder() {
  const result = await api.request(`/orders/${props.orderId}`)
  const confirmed = resource(result)
  if (String(confirmed.id) !== String(props.orderId) || !confirmed.status) throw new Error('Не удалось проверить заказ.')
  order.value = confirmed
  payment.value = result.payment ?? null
}
async function run(operation) {
  if (busy.value) return
  busy.value = true
  error.value = null
  try { await operation() }
  catch (failure) { error.value = failure }
  finally { busy.value = false }
}
function pay() {
  const path = paymentPath.value
  if (!path) return
  return run(async () => {
    const result = resource(await api.request(path, { method: 'POST' }))
    if (result.order_id !== order.value?.id) throw new Error('Не удалось проверить платёж.')
    payment.value = result
    if (result.status === 'pending' && redirectToPayment(result.confirmation_url)) return
    await readOrder()
    if (result.error?.message) error.value = new Error(result.error.message)
  })
}
onMounted(() => { if (!order.value) void run(readOrder) })
</script>

<template>
  <section :aria-busy="busy">
    <h1 tabindex="-1">Оплата заказа</h1>
    <p v-if="busy" role="status">Проверяем состояние оплаты…</p>
    <RequestError :error="error" />
    <OrderDetails v-if="order" :order="order" :payment="current">
      <p v-if="paid && order.status === 'cancelled'">Заказ отменён.</p>
      <p v-if="current?.error?.message" class="notice warning">{{ current.error.message }}</p>
    </OrderDetails>
    <div class="actions">
      <button v-if="paymentPath" type="button" :disabled="busy" @click="pay">
        {{ current.status === 'canceled' ? 'Оплатить заново' : 'Продолжить оплату' }}
      </button>
      <button class="secondary" type="button" @click="$emit('orders')">Мои заказы</button>
      <button class="secondary" type="button" @click="$emit('catalog')">В каталог</button>
    </div>
  </section>
</template>
