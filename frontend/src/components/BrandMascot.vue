<script setup>
import mascot from '../assets/mascot-orangutan.png'

defineProps({ size: { type: String, default: 'regular' }, label: { type: String, default: 'Фирменный орангутанг в зелёной кепке с коробкой пиццы' } })
</script>

<template>
  <span class="brand-mascot" :class="`brand-mascot--${size}`" role="img" :aria-label="label">
    <img :src="mascot" alt="" loading="lazy" decoding="async">
    <span class="mascot-cap-mark" aria-hidden="true">P&amp;D</span>
  </span>
</template>
