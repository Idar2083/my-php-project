<script setup>
import { computed } from 'vue'
import pizza from '../assets/pizza.webp'
import drinks from '../assets/drinks.webp'

const props = defineProps({ product: { type: Object, required: true } })
const photo = computed(() => {
  const category = props.product.category?.trim().toLowerCase()
  if (category === 'pizza') return pizza
  if (category === 'drink') return drinks
  return null
})
</script>

<template>
  <figure class="product-photo">
    <div class="product-photo-frame">
      <img v-if="photo" :src="photo" alt="" loading="lazy" decoding="async">
    </div>
    <figcaption v-if="photo" class="product-photo-caption">Иллюстрация категории</figcaption>
  </figure>
</template>
