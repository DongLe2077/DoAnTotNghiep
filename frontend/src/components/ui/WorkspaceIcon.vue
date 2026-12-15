<script setup lang="ts">
defineProps<{ name: string }>()
</script>

<template>
  <svg class="workspace-icon" width="16" height="16" viewBox="0 0 24 24" aria-hidden="true" focusable="false">
    <use :href="'/icons/workspace-symbols.svg#' + name" />
  </svg>
</template>

<style scoped>
.workspace-icon { flex: none; }
</style>
