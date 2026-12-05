<script setup lang="ts">
import { computed } from 'vue'
import { useRoute, useRouter } from 'vue-router'

const props = defineProps<{ fallback: string }>()
const router = useRouter()
const route = useRoute()

const canGoBack = computed(() => {
  const current = route.fullPath
  const previous = router.options.history.state.back
  return typeof previous === 'string' && previous.startsWith('/') && !previous.startsWith('//')
    && previous !== current
})
const disabled = computed(() => !canGoBack.value && route.path === props.fallback)

function goBack() {
  if (canGoBack.value) router.back()
  else void router.replace(props.fallback)
}
</script>

<template>
  <button class="page-back" type="button" title="Quay lại trang trước" aria-label="Quay lại trang trước"
    :disabled="disabled" @click="goBack">
    <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8"
      stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
      <path d="M19 12H5m7 7-7-7 7-7" />
    </svg>
  </button>
</template>

<style scoped>
.page-back {
  display: inline-grid;
  flex: none;
  width: 44px;
  height: 44px;
  place-items: center;
  border: 1px solid var(--color-input-border, var(--color-border));
  border-radius: var(--radius-control);
  background: var(--color-surface);
  color: var(--color-primary);
  cursor: pointer;
}

.page-back:hover:not(:disabled) { background: var(--color-primary-soft); }
.page-back:focus-visible { outline: 2px solid var(--color-focus, var(--color-primary)); outline-offset: 2px; }
.page-back:disabled { opacity: .5; cursor: default; }
</style>
