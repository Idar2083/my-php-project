<script setup>
import hero from '../assets/pizza.webp'
import drinks from '../assets/drinks.webp'

defineEmits(['browse'])
</script>

<template>
  <section class="home-content">
    <div class="hero">
      <img :src="hero" alt="" fetchpriority="high" class="hero-image">
      <div class="hero-copy">
        <h1 tabindex="-1">Pizza &amp; Drinks</h1>
        <p>Пицца, напитки и повод собраться за одним столом.</p>
        <button class="hero-cta" @click="$emit('browse', 'all')">Смотреть каталог <span aria-hidden="true">↗</span></button>
      </div>
    </div>
    <nav class="home-categories" aria-label="Категории меню" aria-describedby="home-category-scope">
      <button class="category-tile" @click="$emit('browse', 'pizza')">
        <img :src="hero" alt=""><span>Пицца <span aria-hidden="true">↗</span></span>
      </button>
      <button class="category-tile" @click="$emit('browse', 'drink')">
        <img :src="drinks" alt=""><span>Напитки <span aria-hidden="true">↗</span></span>
      </button>
      <p id="home-category-scope" class="muted">Категории фильтруют товары на текущей странице каталога.</p>
    </nav>
  </section>
</template>
