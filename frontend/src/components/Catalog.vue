<script setup>
import { computed, onMounted, onUnmounted, reactive, ref, watch } from 'vue'
import { fetchProducts } from '../api/products.js'
import { formatAmount } from '../presentation.js'
import ProductPhoto from './ProductPhoto.vue'
import QuantityStepper from './QuantityStepper.vue'
import RequestError from './RequestError.vue'

const props = defineProps({ busy: Boolean, items: Array, feedback: Object, featured: { type: Boolean, default: false } })
const category = defineModel('category', { type: String, default: 'all' })
const emit = defineEmits(['add', 'cart', 'browse'])
const quantities = reactive({})
const categories = { pizza: 'Пицца', drink: 'Напитки', snack: 'Закуски', dessert: 'Десерты' }
const filters = { all: 'Всё меню', pizza: 'Пицца', drink: 'Напитки', snack: 'Закуски', dessert: 'Десерты' }
const status = ref('loading')
const products = ref([])
const meta = ref(null)
const requestedPage = ref(1)
const searchQuery = ref('')
const sortOrder = ref('default')
const allPagesLoaded = ref(false)
let controller
let timer

const filteredProducts = computed(() => {
  const query = searchQuery.value.trim().toLocaleLowerCase('ru')
  const matching = products.value.filter(product => {
    const inCategory = category.value === 'all' || product.category.trim().toLowerCase() === category.value
    const matchesQuery = !query || `${product.name} ${product.description || ''}`.toLocaleLowerCase('ru').includes(query)
    return inCategory && matchesQuery
  })
  if (sortOrder.value === 'price-asc') return [...matching].sort((a, b) => a.price - b.price || a.id - b.id)
  if (sortOrder.value === 'price-desc') return [...matching].sort((a, b) => b.price - a.price || a.id - b.id)
  return matching
})
const pageCount = computed(() => Math.max(1, Math.ceil(filteredProducts.value.length / (meta.value?.per_page || 30))))
const displayed = computed(() => {
  if (props.featured) return products.value.slice(0, 4)
  const perPage = meta.value?.per_page || 30
  const start = (requestedPage.value - 1) * perPage
  return filteredProducts.value.slice(start, start + perPage)
})
const visibleStatus = computed(() => {
  if (status.value === 'loading') return 'loading'
  if (status.value === 'error') return 'error'
  if (props.featured) return products.value.length ? 'success' : 'empty'
  return filteredProducts.value.length ? 'success' : 'empty'
})

function add(product) { emit('add', product, quantities[product.id] || 1) }
function measurement(product) {
  if (product.category.trim().toLowerCase() === 'drink') {
    return product.volume_ml ? `Объём: ${product.volume_ml} мл` : ''
  }

  if (product.weight_g) return `Масса: ${product.weight_g} г`
  return product.weight ? `Вес: ${product.weight}` : ''
}

async function loadAllPages() {
  controller?.abort()
  clearTimeout(timer)
  const request = new AbortController()
  controller = request
  status.value = 'loading'
  timer = setTimeout(() => request.abort(), 30000)
  try {
    const first = meta.value?.current_page === 1 && products.value.length
      ? { products: products.value, meta: meta.value }
      : await fetchProducts(1, request.signal)
    if (first.meta.current_page !== 1) throw new Error('Некорректная первая страница каталога')
    const all = [...first.products]
    for (let page = 2; page <= first.meta.last_page; page++) {
      if (controller !== request || request.signal.aborted) return
      const result = await fetchProducts(page, request.signal)
      if (result.meta.current_page !== page || result.meta.total !== first.meta.total || result.meta.last_page !== first.meta.last_page) {
        throw new Error('Каталог изменился во время загрузки. Обновите страницу и попробуйте ещё раз.')
      }
      all.push(...result.products)
    }
    if (controller !== request || request.signal.aborted) return
    if (all.length !== first.meta.total || new Set(all.map(product => product.id)).size !== all.length) {
      throw new Error('Не удалось загрузить полный каталог. Обновите страницу и попробуйте ещё раз.')
    }
    products.value = all
    meta.value = first.meta
    allPagesLoaded.value = true
    requestedPage.value = 1
    status.value = all.length ? 'success' : 'empty'
  } catch {
    if (controller === request) status.value = 'error'
  } finally {
    if (controller === request) clearTimeout(timer)
  }
}

async function loadFeatured() {
  controller?.abort()
  clearTimeout(timer)
  const request = new AbortController()
  controller = request
  status.value = 'loading'
  timer = setTimeout(() => request.abort(), 10000)
  try {
    const result = await fetchProducts(1, request.signal)
    if (controller !== request || request.signal.aborted) return
    products.value = result.products
    meta.value = result.meta
    allPagesLoaded.value = result.meta.last_page <= 1
    status.value = result.products.length ? 'success' : 'empty'
  } catch {
    if (controller === request) status.value = 'error'
  } finally {
    if (controller === request) clearTimeout(timer)
  }
}

function retryLoad() {
  return props.featured && !allPagesLoaded.value ? loadFeatured() : loadAllPages()
}

watch(() => props.featured, featured => {
  if (!featured && !allPagesLoaded.value) void loadAllPages()
})
watch([category, searchQuery, sortOrder], () => { requestedPage.value = 1 })
watch(filteredProducts, () => {
  if (requestedPage.value > pageCount.value) requestedPage.value = pageCount.value
})
onMounted(() => { void (props.featured ? loadFeatured() : loadAllPages()) })
onUnmounted(() => {
  controller?.abort()
  controller = null
  clearTimeout(timer)
})
</script>

<template>
  <section id="store-menu" class="menu-section" :class="{ featured }" :aria-busy="visibleStatus === 'loading'">
    <header v-if="featured" class="section-heading">
      <div><p class="eyebrow">Из меню</p><h2>Выбор из меню</h2></div>
      <button class="text-button" @click="$emit('browse', 'all')">Смотреть всё меню <span aria-hidden="true">↗</span></button>
    </header>
    <header v-else class="section-heading catalog-heading"><div><p class="eyebrow">Pizza &amp; Drinks</p><h1 tabindex="-1">Каталог</h1></div>
      <p v-if="meta" class="count">{{ meta.total }} товаров в меню</p></header>

    <section v-if="visibleStatus === 'loading' && !products.length" class="state" role="status">
      <span class="spinner" aria-hidden="true"></span><h2>Загружаем товары…</h2>
    </section>
    <p v-if="visibleStatus === 'loading' && products.length" role="status">Загружаем меню…</p>
    <section v-if="visibleStatus === 'error'" class="state" role="alert">
      <h2>Не удалось загрузить товары</h2><p>Проверьте соединение и попробуйте ещё раз.</p>
      <button @click="retryLoad">Повторить загрузку</button>
    </section>

    <div v-if="visibleStatus !== 'loading' && visibleStatus !== 'error' && !featured" class="catalog-tools panel">
      <label class="search-field">Поиск по меню<input v-model="searchQuery" type="search" name="product-search" placeholder="Название или описание"></label>
      <label>Сортировка<select v-model="sortOrder" name="product-sort"><option value="default">По умолчанию</option><option value="price-asc">Сначала дешевле</option><option value="price-desc">Сначала дороже</option></select></label>
    </div>

    <div v-if="status === 'success' && products.length && !featured" class="menu-layout">
      <aside class="category-panel">
        <h2>Категории</h2>
        <div class="category-options" role="group" aria-label="Категории">
          <button v-for="(label, value) in filters" :key="value" class="category-filter"
            :aria-pressed="category === value" @click="category = value">{{ label }}</button>
        </div>
      </aside>
      <section aria-label="Товары" class="menu-results">
        <p class="count">Найдено: {{ filteredProducts.length }}<template v-if="category !== 'all'"> · {{ categories[category] || category }}</template></p>
        <p v-if="!filteredProducts.length" class="state" role="status">По вашему запросу товаров не найдено.</p>
        <ul v-else class="products">
          <li v-for="product in displayed" :key="product.id" :data-product-id="product.id">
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
                  <QuantityStepper :name="product.name" :quantity="quantities[product.id] || 1" :disabled="busy"
                    @adjust="quantities[product.id] = (quantities[product.id] || 1) + $event" />
                  <button class="product-add" :class="{ 'is-added': feedback?.id === product.id && feedback.added }"
                    :aria-busy="feedback?.id === product.id && feedback.pending" :disabled="busy" @click="add(product)">{{ feedback?.id === product.id && feedback.pending ? 'Добавляем…' : 'В корзину' }}</button>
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
        <nav v-if="pageCount > 1 && filteredProducts.length" class="pagination" aria-label="Страницы каталога">
          <button :disabled="requestedPage <= 1" @click="requestedPage--">Назад</button>
          <span>Страница {{ requestedPage }} из {{ pageCount }}</span>
          <button :disabled="requestedPage >= pageCount" @click="requestedPage++">Далее</button>
        </nav>
      </section>
    </div>

    <ul v-if="featured && displayed.length" class="products featured-products">
      <li v-for="product in displayed" :key="product.id" :data-product-id="product.id">
        <article><ProductPhoto :product="product" /><div class="product-body">
          <p v-if="categories[product.category.trim().toLowerCase()]" class="category">{{ categories[product.category.trim().toLowerCase()] }}</p>
          <h2>{{ product.name }}</h2><p v-if="product.description" class="description">{{ product.description }}</p>
          <div class="product-purchase"><p class="price">{{ formatAmount(product.price) }}</p>
            <button class="product-add" :class="{ 'is-added': feedback?.id === product.id && feedback.added }" :disabled="busy" @click="add(product)">В корзину</button>
            <p v-if="feedback?.id === product.id && feedback.added" class="added" role="status">Товар добавлен.</p>
          </div>
        </div></article>
      </li>
    </ul>
    <section v-if="visibleStatus === 'empty'" class="state" role="status"><h2>Товаров пока нет</h2><p>Загляните позже — каталог будет пополняться.</p></section>
  </section>
</template>
