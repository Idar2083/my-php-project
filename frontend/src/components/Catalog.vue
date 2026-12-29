<script setup>
import { computed, onActivated, onMounted, onUnmounted, reactive, ref, watch } from 'vue'
import { limitMessage, remainingQuantity } from '../cartLimits.js'
import { fetchProducts } from '../api/products.js'
import { formatAmount } from '../presentation.js'
import ProductPhoto from './ProductPhoto.vue'
import QuantityStepper from './QuantityStepper.vue'
import RequestError from './RequestError.vue'

const props = defineProps({ busy: Boolean, items: Array, feedback: Object })
const category = defineModel('category', { type: String, default: 'all' })
const emit = defineEmits(['add', 'cart'])
const quantities = reactive({})
const categories = { pizza: 'Пицца', drink: 'Напитки', snack: 'Закуски', dessert: 'Десерты' }
const filters = { all: 'Всё меню', pizza: 'Пицца', drink: 'Напитки', snack: 'Закуски', dessert: 'Десерты' }
const status = ref('loading')
const products = ref([])
const meta = ref(null)
const initial = new URLSearchParams(location.search)
const initialPage = Number(initial.get('page'))
const requestedPage = ref(Number.isInteger(initialPage) && initialPage >= 1 && initialPage <= 333 ? initialPage : 1)
const searchQuery = ref(initial.get('q') || '')
const sortOrder = ref(['price-asc', 'price-desc'].includes(initial.get('sort')) ? initial.get('sort') : 'default')
const message = ref('')
const pageCount = computed(() => Math.min(333, meta.value?.last_page || 1))
let controller
let timer

function available(product) { return remainingQuantity(props.items, product) }
function selectedQuantity(product) { return Math.max(1, Math.min(quantities[product.id] ?? 1, available(product))) }
function add(product, quantity = selectedQuantity(product)) {
  if (quantity <= available(product)) emit('add', product, quantity)
}
function measurement(product) {
  if (product.category.trim().toLowerCase() === 'drink') {
    return product.volume_ml ? `Объём: ${product.volume_ml} мл` : ''
  }

  if (product.weight_g) return `Масса: ${product.weight_g} г`
  return product.weight ? `Вес: ${product.weight}` : ''
}

function syncUrl() {
  const options = { q: searchQuery.value.trim(), category: category.value, sort: sortOrder.value }
  const page = requestedPage.value
  const url = new URL(location.href)
  url.searchParams.set('view', 'catalog')
  for (const [key, value] of Object.entries({ ...options, page })) {
    if (!value || (key === 'sort' && value === 'default') || (key === 'category' && value === 'all') || (key === 'page' && value === 1)) url.searchParams.delete(key)
    else url.searchParams.set(key, value)
  }
  history.replaceState(history.state, '', url)
}

async function loadPage() {
  controller?.abort()
  clearTimeout(timer)
  const request = new AbortController()
  controller = request
  const q = searchQuery.value.trim()
  const page = requestedPage.value
  const options = { q, category: category.value, sort: sortOrder.value }
  syncUrl()
  message.value = ''
  if (q && ([...q].length < 2 || [...q].length > 100 || q.split(/\s+/u).length > 8)) {
    message.value = 'Введите от 2 до 100 символов и не более 8 слов.'
    status.value = 'invalid'
    return
  }
  status.value = 'loading'
  timer = setTimeout(() => request.abort(), 30000)
  try {
    const result = await fetchProducts(page, request.signal, options)
    if (controller !== request) return
    if (result.meta.current_page !== page) throw new Error('Некорректная страница')
    if (page > result.meta.last_page) {
      requestedPage.value = result.meta.last_page
      return
    }
    products.value = result.products
    meta.value = result.meta
    status.value = products.value.length ? 'success' : 'empty'
  } catch (error) {
    if (controller === request) {
      status.value = 'error'
      message.value = q && error.status === 503 ? 'Поиск временно недоступен.' : 'Проверьте соединение и попробуйте ещё раз.'
    }
  } finally {
    if (controller === request) clearTimeout(timer)
  }
}

watch([category, searchQuery, sortOrder], () => { requestedPage.value = 1 }, { flush: 'sync' })
watch([category, searchQuery, sortOrder, requestedPage], loadPage)
onMounted(loadPage)
onActivated(syncUrl)
onUnmounted(() => {
  controller?.abort()
  controller = null
  clearTimeout(timer)
})
</script>

<template>
  <section id="store-menu" class="menu-section" :aria-busy="status === 'loading'">
    <header class="section-heading catalog-heading"><div><p class="eyebrow">Pizza &amp; Drinks</p><h1 tabindex="-1">Каталог</h1></div>
      <p v-if="meta && ['success', 'empty'].includes(status)" class="count">{{ meta.total }} товаров в меню</p></header>

    <section v-if="status === 'loading' && !products.length" class="state" role="status">
      <span class="spinner" aria-hidden="true"></span><h2>Загружаем товары…</h2>
    </section>
    <p v-if="status === 'loading' && products.length" role="status">Загружаем меню…</p>
    <section v-if="status === 'error'" class="state" role="alert">
      <h2>Не удалось загрузить товары</h2><p>{{ message }}</p>
      <button @click="loadPage">Повторить загрузку</button>
    </section>

    <div class="catalog-tools panel">
      <label class="search-field">Поиск по меню<input v-model="searchQuery" type="search" name="product-search" placeholder="Название или описание"></label>
      <label>Сортировка<select v-model="sortOrder" name="product-sort"><option value="default">По умолчанию</option><option value="price-asc">Сначала дешевле</option><option value="price-desc">Сначала дороже</option></select></label>
    </div>

    <p v-if="status === 'invalid'" role="status">{{ message }}</p>
    <div v-if="status === 'success' || status === 'empty'" class="menu-layout">
      <aside class="category-panel">
        <h2>Категории</h2>
        <div class="category-options" role="group" aria-label="Категории">
          <button v-for="(label, value) in filters" :key="value" class="category-filter"
            :aria-pressed="category === value" @click="category = value">{{ label }}</button>
        </div>
      </aside>
      <section aria-label="Товары" class="menu-results">
        <p class="count">Найдено: {{ meta.total }}<template v-if="category !== 'all'"> · {{ categories[category] || category }}</template></p>
        <p v-if="!meta.total && (searchQuery || category !== 'all')" class="state" role="status">По вашему запросу товаров не найдено.</p>
        <ul v-else class="products">
          <li v-for="product in products" :key="product.id" :data-product-id="product.id">
            <article>
              <ProductPhoto :product="product" />
              <div class="product-body">
                <p v-if="categories[product.category.trim().toLowerCase()]" class="category">{{ categories[product.category.trim().toLowerCase()] }}</p>
                <h2>{{ product.name }}</h2>
                <p v-if="product.description && product.description.length <= 160" class="description">{{ product.description }}</p>
                <details v-else-if="product.description" class="product-details"><summary>Описание товара</summary><p class="description">{{ product.description }}</p></details>
                <div class="product-purchase">
                  <p class="price">{{ formatAmount(product.price) }}</p>
                  <p v-if="measurement(product)" class="muted">{{ measurement(product) }}</p>
                  <QuantityStepper :name="product.name" :quantity="selectedQuantity(product)" :disabled="busy" :max="available(product)"
                    @adjust="quantities[product.id] = selectedQuantity(product) + $event" />
                  <button class="product-add" :class="{ 'is-added': feedback?.id === product.id && feedback.added }"
                    :aria-busy="feedback?.id === product.id && feedback.pending" :disabled="busy || !available(product)" @click="add(product)">{{ feedback?.id === product.id && feedback.pending ? 'Добавляем…' : 'В корзину' }}</button>
                  <p v-if="!available(product)" class="muted">{{ limitMessage }}</p>
                  <p v-if="items?.some(item => item.product.id === product.id)" class="muted">В корзине: {{ items.find(item => item.product.id === product.id).quantity }}</p>
                  <template v-if="feedback?.id === product.id"><RequestError :error="feedback.error" />
                    <p v-if="feedback.added" class="added" role="status">Товар добавлен.</p>
                    <button v-if="feedback.added" class="text-button" @click="$emit('cart')">Перейти в корзину</button>
                  </template>
                </div>
              </div>
            </article>
          </li>
        </ul>
        <nav v-if="pageCount > 1 && meta.total" class="pagination" aria-label="Страницы каталога">
          <button :disabled="requestedPage <= 1" @click="requestedPage--">Назад</button>
          <span>Страница {{ requestedPage }} из {{ pageCount }}</span>
          <button :disabled="requestedPage >= pageCount" @click="requestedPage++">Далее</button>
        </nav>
      </section>
    </div>

    <section v-if="status === 'empty' && !searchQuery && category === 'all'" class="state" role="status"><h2>Товаров пока нет</h2><p>Загляните позже — каталог будет пополняться.</p></section>
  </section>
</template>
