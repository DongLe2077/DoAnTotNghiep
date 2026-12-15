<script setup lang="ts">
defineProps<{ headingId: string; compact?: boolean }>()
</script>

<template>
  <div class="auth-page rb7-theme" :class="{ 'auth-page--compact': compact }">
    <main class="auth-main">
      <section class="auth-card" :aria-labelledby="headingId">
        <div class="auth-brand">
          <img src="/icons/rentbase-mark.svg" alt="" width="36" height="36" />
          <span>RentBase</span>
        </div>
        <slot />
      </section>
    </main>
  </div>
</template>

<style scoped src="./auth-page.css" />
