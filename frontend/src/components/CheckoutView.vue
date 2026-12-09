<script setup>
import RequestError from './RequestError.vue'
import { formatAmount, totalAmount } from '../presentation.js'

defineProps({ items: Array, busy: Boolean, error: Error, uncertain: Boolean, canReplay: Boolean, onlineAvailable: Boolean, manualAvailable: Boolean, paymentMethodAvailable: Boolean, pickupAddress: String, customer: Object })
defineEmits(['submit', 'history', 'verify', 'cart', 'replay'])
const address = defineModel({ type: Object, required: true })
const paymentMethod = defineModel('paymentMethod', { type: String, required: true })
const fields = [
  ['region', 'Регион', 'address-level1'], ['city', 'Город', 'address-level2'],
  ['street', 'Улица', 'address-line1'], ['house', 'Дом', 'off'],
  ['apartment', 'Квартира', 'address-line2', true], ['entrance', 'Подъезд', 'off', true],
  ['postal_code', 'Почтовый индекс', 'postal-code'],
]
</script>

<template>
  <h1 tabindex="-1">Оформление заказа</h1>
  <div class="checkout-layout">
    <section class="panel checkout-form">
      <div v-if="customer" class="checkout-contact">
        <h2>Контактные данные</h2>
        <p>{{ customer.name }}<span v-if="customer.email" class="muted"> · {{ customer.email }}</span></p>
      </div>
      <RequestError :error="error" />
      <p v-if="uncertain && !error" class="notice warning" role="status">
        Результат отправки ещё не подтверждён. Повторите ту же отправку или проверьте историю заказов.
      </p>
      <div v-if="uncertain" class="actions">
        <button v-if="canReplay && error?.status !== 409" :disabled="busy" @click="$emit('replay')">Повторить отправку заказа</button>
        <button class="secondary" @click="$emit('history')">История заказов</button>
        <button class="secondary" @click="$emit('verify')">Проверить корзину</button>
      </div>
      <button v-if="error?.fields?.cart" class="secondary" @click="$emit('cart')">Вернуться в корзину</button>
      <form @submit.prevent="$emit('submit')" :aria-busy="busy">
        <fieldset :disabled="busy">
          <h2>Получение и оплата</h2>
          <p v-if="uncertain && canReplay">
            Выбранный способ оплаты — {{ paymentMethod === 'online' ? 'онлайн-оплата через ЮKassa (тестовый режим)' : 'без онлайн-оплаты' }}.
          </p>
          <fieldset v-else-if="!uncertain && (manualAvailable || onlineAvailable)" class="payment-methods">
            <legend>Способ оплаты</legend>
            <label v-if="manualAvailable">
              <input v-model="paymentMethod" name="payment_method" type="radio" value="manual" />
              Без онлайн-оплаты
            </label>
            <label v-if="onlineAvailable">
              <input v-model="paymentMethod" name="payment_method" type="radio" value="online" />
              Онлайн-оплата через ЮKassa (тестовый режим)
            </label>
          </fieldset>
          <p v-if="!uncertain && paymentMethod === 'online' && onlineAvailable" class="muted">Деньги не списываются.</p>
          <p v-if="!onlineAvailable && !manualAvailable && !uncertain" class="notice warning" role="status">
            Онлайн-оплата временно недоступна. Вернитесь в корзину и попробуйте оформить заказ позже.
          </p>
          <label>Способ получения
            <select v-model="address.delivery_method" :disabled="uncertain" name="delivery_method"
              :aria-invalid="!!error?.fields?.delivery_method" :aria-describedby="error?.fields?.delivery_method ? 'checkout-delivery_method' : undefined">
              <option value="delivery">Доставка курьером</option>
              <option value="pickup">Самовывоз</option>
            </select>
          </label>
          <p v-if="error?.fields?.delivery_method" id="checkout-delivery_method" class="field-error">{{ error.fields.delivery_method.join(' ') }}</p>
          <p v-if="address.delivery_method === 'pickup'">{{ pickupAddress || 'Информация о месте получения будет предоставлена после оформления.' }}</p>
          <div v-else class="address-fields">
            <div v-for="[field, label, autocomplete, optional] in fields" :key="field">
              <label>{{ label }}{{ optional ? ' (необязательно)' : '' }}
                <input v-model="address[field]" :readonly="uncertain" :name="field" :required="!optional" maxlength="255"
                  :autocomplete="autocomplete" :aria-invalid="!!error?.fields?.[field]"
                  :aria-describedby="error?.fields?.[field] ? 'checkout-' + field : undefined">
              </label>
              <p v-if="error?.fields?.[field]" :id="'checkout-' + field" class="field-error">{{ error.fields[field].join(' ') }}</p>
            </div>
          </div>
          <button type="submit" :disabled="uncertain || !paymentMethodAvailable || !items?.length">{{ busy ? 'Отправляем заказ…' : (paymentMethod === 'online' ? 'Перейти к оплате' : 'Оформить заказ') }}</button>
        </fieldset>
      </form>
      <button class="text-button" :disabled="busy" @click="$emit('cart')">Вернуться в корзину</button>
    </section>
    <aside class="panel cart-total">
      <h2>Ваш заказ</h2>
      <ul class="summary-list"><li v-for="item in items" :key="item.id">{{ item.product.name }} × {{ item.quantity }}</li></ul>
      <p class="total">{{ formatAmount(totalAmount(items)) }}</p>
      <p class="muted">Окончательную стоимость рассчитает сервер.</p>
    </aside>
  </div>
</template>

<style scoped>
.payment-methods label { display: flex; align-items: center; gap: 8px; min-height: 44px; }
.payment-methods input { width: auto; min-height: 0; padding: 0; }
</style>
