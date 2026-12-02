<script setup>
import { computed } from 'vue'
import { formatAmount, orderStatuses as statuses } from '../presentation.js'
const props = defineProps({ order: { type: Object, required: true }, payment: Object })
const methods = { delivery: 'Доставка курьером', pickup: 'Самовывоз', courier: 'Доставка курьером' }
const online = computed(() => props.order.payment_method === 'online' || !!props.payment)
const paymentState = computed(() => {
  if (!online.value) return props.order.paid_at ? 'Оплата отмечена магазином.' : 'Оплата магазином не подтверждена.'
  if (props.payment?.status === 'succeeded' || (!props.payment && props.order.paid_at)) {
    return props.order.status === 'cancelled'
      ? 'Оплата подтверждена. Заказ отменён, платёж требует обработки администратором.'
      : 'Оплата подтверждена.'
  }
  if (props.payment?.status === 'canceled') return 'Платёж отменён.'
  if (props.payment?.manual_review_required) return 'Платёж ожидает сверки. Проверьте статус позже.'
  return 'Оплата пока не подтверждена. Если вы уже оплатили заказ, проверьте статус позже.'
})
</script>
<template>
  <article class="panel order-detail">
    <header class="order-heading">
      <h2 tabindex="-1">Заказ №{{ order.id }}</h2>
      <strong class="status-pill" :data-state="order.status">{{ statuses[order.status] || order.status }}</strong>
    </header>
    <p v-if="order.customer">Покупатель: {{ order.customer.name }} · {{ order.customer.email }} · ID {{ order.customer.id }}</p>
    <p v-if="order.created_at">Создан: {{ new Date(order.created_at).toLocaleString('ru-RU') }}</p>
    <p>Получение: {{ methods[order.delivery_method] || order.delivery_method }}</p>
    <p v-if="order.delivery_method === 'pickup'">Место получения: {{ order.pickup_address || 'Информация о месте получения будет предоставлена после оформления.' }}</p>
    <p v-if="order.delivery_method !== 'pickup' && order.address">Адрес: {{ [order.address.region, order.address.city, order.address.street, order.address.house, order.address.apartment && `кв. ${order.address.apartment}`, order.address.entrance && `подъезд ${order.address.entrance}`, order.address.postal_code].filter(Boolean).join(', ') }}</p>
    <p>Способ оплаты: {{ online ? 'Онлайн-оплата через YooKassa' : 'Заказ без онлайн-оплаты' }}<span v-if="order.test_order || payment?.test"> (тестовая)</span></p>
    <p role="status">{{ paymentState }}</p>
    <ul class="order-lines"><li v-for="item in order.items" :key="item.id">{{ item.product_name || item.product?.name || `Товар №${item.product_id}` }} — {{ item.quantity }} × {{ formatAmount(item.price) }}</li></ul>
    <p class="total">Итого по заказу: {{ formatAmount(order.total_price) }}</p>
    <slot />
  </article>
</template>
