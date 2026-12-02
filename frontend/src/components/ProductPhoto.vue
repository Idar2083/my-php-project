<script setup>
import { ref, watch } from 'vue'

const props = defineProps({ product: { type: Object, required: true } })
const failed = ref(false)

watch(() => props.product.image_url, () => { failed.value = false })
</script>

<template>
  <figure class="product-photo">
    <div v-if="product.image_url && !failed" class="product-photo-frame">
      <img :src="product.image_url" :alt="`Фотография товара «${product.name}»`" loading="lazy" @error="failed = true">
    </div>
    <div v-else class="product-photo-frame product-photo-missing" role="img" :aria-label="failed ? `Не удалось загрузить фотографию товара «${product.name}»` : `Фотография товара «${product.name}» пока не добавлена`">
      <span aria-hidden="true">{{ failed ? 'Не удалось загрузить фотографию' : 'Фото товара не добавлено' }}</span>
    </div>
  </figure>
</template>
