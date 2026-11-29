<script setup>
import hero from '../assets/pizza.webp'
import drinks from '../assets/drinks.webp'
import BrandMascot from './BrandMascot.vue'

defineEmits(['browse', 'news'])
</script>

<template>
  <div class="home-content">
    <section class="hero">
      <div class="hero-copy">
        <p class="eyebrow">Pizza &amp; Drinks</p>
        <h1 tabindex="-1">Встречаемся за пиццей</h1>
        <p>Выбирайте блюда и напитки из меню, собирайте корзину и оформляйте заказ в удобном формате.</p>
        <button class="hero-cta" @click="$emit('browse', 'all')">Перейти в каталог <span aria-hidden="true">↗</span></button>
      </div>
      <div class="hero-art" aria-hidden="true">
        <img :src="hero" alt="" class="hero-image">
        <BrandMascot size="hero" label="Орангутанг Pizza &amp; Drinks держит коробку с пиццей" />
      </div>
    </section>

    <section class="home-section" aria-labelledby="home-categories-title">
      <header class="section-heading"><div><p class="eyebrow">Меню</p><h2 id="home-categories-title">Выберите своё</h2></div>
        <button class="text-button" @click="$emit('browse', 'all')">Всё меню <span aria-hidden="true">↗</span></button></header>
      <nav class="home-categories" aria-label="Категории меню">
        <button class="category-tile" @click="$emit('browse', 'pizza')">
          <img :src="hero" alt=""><span>Пицца <span aria-hidden="true">↗</span></span>
        </button>
        <button class="category-tile" @click="$emit('browse', 'drink')">
          <img :src="drinks" alt=""><span>Напитки <span aria-hidden="true">↗</span></span>
        </button>
        <button class="category-tile category-tile--text" @click="$emit('browse', 'snack')">
          <span>Закуски <span aria-hidden="true">↗</span></span>
        </button>
        <button class="category-tile category-tile--text" @click="$emit('browse', 'dessert')">
          <span>Десерты <span aria-hidden="true">↗</span></span>
        </button>
      </nav>
    </section>

    <section class="home-promo" aria-labelledby="home-promo-title">
      <div><p class="eyebrow">Pizza &amp; Drinks</p><h2 id="home-promo-title">Будь в курсе новинок!</h2>
        <p>Публикации и предложения магазина будут собраны в разделе новостей.</p>
        <button class="secondary" @click="$emit('news')">К новостям <span aria-hidden="true">↗</span></button></div>
      <BrandMascot size="promo" />
    </section>
  </div>
</template>
