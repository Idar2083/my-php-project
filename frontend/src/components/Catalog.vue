<script setup>
import { computed, onMounted, onUnmounted, reactive, ref } from 'vue'
import { fetchProducts } from '../api/products.js'

import ProductPhoto from './ProductPhoto.vue'
import QuantityStepper from './QuantityStepper.vue'
import RequestError from './RequestError.vue'
import { formatAmount } from '../presentation.js'

const props = defineProps({ busy: Boolean, items: Array, feedback: Object, featured: Boolean })
const category = defineModel('category', { type: String, default: 'all' })
const emit = defineEmits(['add', 'cart', 'browse'])
const quantities = reactive({})
const categories = { pizza: 'Пицца', drink: 'Напиток' }

function add(product) {
  emit('add', product, quantities[product.id] || 1)
}

const filters = { all: 'Всё меню', pizza: 'Пицца', drink: 'Напитки' }
const status = ref('loading')
const products = ref([])
const featuredProducts = ref(null)
const visibleProducts = computed(() => props.featured ? featuredProducts.value ?? [] : products.value)
const visibleStatus = computed(() => {
  if (!props.featured || featuredProducts.value === null) return status.value
  return featuredProducts.value.length ? 'success' : 'empty'
})
const displayed = computed(() => {
  if (props.featured || category.value === 'all') return visibleProducts.value
  return visibleProducts.value.filter(product => product.category.trim().toLowerCase() === category.value)
})
const meta = ref(null)
const requestedPage = ref(1)
let controller
let timer

async function load(page = requestedPage.value) {
  controller?.abort()
  clearTimeout(timer)
  const request = new AbortController()
  controller = request
  requestedPage.value = page
  status.value = 'loading'
  timer = setTimeout(() => request.abort(), 10000)

  try {
    let result = await fetchProducts(page, request.signal)
    if (controller !== request || request.signal.aborted) return
    if (result.meta.current_page !== page) throw new Error('Некорректная страница каталога')

    // Recover once when products were removed; never loop on a changing catalog.
    if (result.meta.total > 0 && result.meta.current_page > result.meta.last_page) {
      requestedPage.value = result.meta.last_page
      result = await fetchProducts(requestedPage.value, request.signal)
      if (controller !== request || request.signal.aborted) return
      if (result.meta.current_page !== requestedPage.value ||
        (result.meta.total > 0 && result.meta.current_page > result.meta.last_page)) {
        throw new Error('Некорректная страница каталога')
      }
    }
    if (result.meta.current_page === 1 && featuredProducts.value === null) {
      featuredProducts.value = result.products.slice(0, 4)
    }
    products.value = result.products
    meta.value = result.meta
    status.value = products.value.length ? 'success' : 'empty'
  } catch {
    if (controller === request) status.value = 'error'
  } finally {
    if (controller === request) clearTimeout(timer)
  }
}

onMounted(() => load())
onUnmounted(() => {
  controller?.abort()
  controller = null
  clearTimeout(timer)
})
</script>

<template>
  <section id="store-menu" class="menu-section" :class="{ featured }" :aria-busy="visibleStatus === 'loading'">
    <header v-if="featured" class="section-heading">
      <h2>Выбор из меню</h2>
      <button class="text-button" @click="$emit('browse', 'all')">Смотреть всё меню <span aria-hidden="true">↗</span></button>
    </header>
    <header v-else class="section-heading"><h1 tabindex="-1">Каталог товаров</h1></header>

    <section v-if="visibleStatus === 'loading' && !visibleProducts.length" class="state" role="status">
      <span class="spinner" aria-hidden="true"></span>
      <h2>Загружаем товары…</h2>
    </section>
    <p v-if="visibleStatus === 'loading' && visibleProducts.length" role="status">Загружаем товары…</p>
    <section v-if="visibleStatus === 'error'" class="state" role="alert">
      <h2>Не удалось загрузить товары</h2>
      <p>Проверьте соединение и попробуйте ещё раз.</p>
      <button @click="load()">Повторить загрузку</button>
    </section>
    <section v-if="visibleStatus === 'empty'" class="state" role="status">
      <h2>Товаров пока нет</h2>
      <p>Загляните позже — каталог будет пополняться.</p>
    </section>
    <div v-if="visibleProducts.length" class="menu-layout">
      <aside v-if="!featured" class="category-panel">
        <h2>Категории</h2>
        <p id="category-scope" class="muted">Фильтр по текущей странице каталога</p>
        <div class="category-options" role="group" aria-label="Категории на странице" aria-describedby="category-scope">
          <button v-for="(label, value) in filters" :key="value" class="category-filter"
            :aria-pressed="category === value" @click="category = value">{{ label }}</button>
        </div>
      </aside>
      <section aria-label="Товары" class="menu-results">
        <p v-if="!featured" class="count">Всего товаров: {{ meta.total }}<template v-if="category !== 'all'"> · В категории на странице {{ meta.current_page }}: {{ displayed.length }}</template></p>
        <p v-if="!displayed.length" class="state">
          На этой странице нет товаров этой категории.
          <template v-if="meta.last_page > 1"> Проверьте другие страницы каталога.</template>
        </p>
        <ul class="products">
          <li v-for="product in displayed" :key="product.id" :data-product-id="product.id">
            <article>
              <ProductPhoto :product="product" />
              <div class="product-body">
                <p v-if="categories[product.category.trim().toLowerCase()]" class="category">{{ categories[product.category.trim().toLowerCase()] }}</p>
                <h2>{{ product.name }}</h2>
                <p v-if="product.description && product.description.length <= 160" class="description">{{ product.description }}</p>
                <details v-else-if="product.description" class="product-details">
                  <summary>Описание товара</summary><p class="description">{{ product.description }}</p>
                </details>
                <div class="product-purchase">
                  <p class="price">{{ formatAmount(product.price) }}</p>
                  <p v-if="product.weight" class="muted">Вес: {{ product.weight }}</p>
                  <QuantityStepper :name="product.name" :quantity="quantities[product.id] || 1" :disabled="busy"
                    @adjust="quantities[product.id] = (quantities[product.id] || 1) + $event" />
                  <button class="product-add" :class="{ 'is-added': feedback?.id === product.id && feedback.added }"
                    :aria-busy="feedback?.id === product.id && feedback.pending" :disabled="busy" @click="add(product)">{{ feedback?.id === product.id && feedback.pending ? 'Добавляем…' : 'В корзину' }}</button>
                  <p v-if="items?.some(item => item.product.id === product.id)" class="muted">
                    В корзине: {{ items.find(item => item.product.id === product.id).quantity }}
                  </p>
                  <template v-if="feedback?.id === product.id">
                    <RequestError :error="feedback.error" />
                    <p v-if="feedback.added" class="added" role="status">Товар добавлен.</p>
                    <button v-if="feedback.added" class="text-button" @click="$emit('cart')">Перейти в корзину</button>
                  </template>
                </div>
              </div>
            </article>
          </li>
        </ul>
      </section>
    </div>

    <nav v-if="!featured && meta?.last_page > 1"
      class="pagination" aria-label="Страницы каталога">
      <button :disabled="status === 'loading' || meta.current_page <= 1" @click="load(meta.current_page - 1)">Назад</button>
      <span>Страница {{ meta.current_page }} из {{ meta.last_page }}</span>
      <button :disabled="status === 'loading' || meta.current_page >= meta.last_page" @click="load(meta.current_page + 1)">Далее</button>
    </nav>
  </section>
</template>
