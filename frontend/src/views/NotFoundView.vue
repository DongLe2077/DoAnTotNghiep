<script setup lang="ts">
import { computed } from 'vue'
import PageReturnLink from '@/components/ui/PageReturnLink.vue'
import UiPageState from '@/components/ui/UiPageState.vue'
import { useAuthStore } from '@/stores/auth'
import { getWorkspaceLink } from '@/router/navbar-navigation'

const auth = useAuthStore()
const workspace = computed(() => getWorkspaceLink(auth.user))
</script>

<template>
  <div class="not-found-page">
    <PageReturnLink :to="workspace.to">{{ workspace.label }}</PageReturnLink>
    <UiPageState kind="not-found" heading-level="h1" description="Đường dẫn có thể đã thay đổi hoặc không còn được sử dụng. Hãy quay về để tiếp tục." />
  </div>
</template>

<style scoped>
.not-found-page { width: 100%; max-width: 760px; margin: 24px auto; border: 1px solid var(--color-border); border-radius: var(--radius-card); background: var(--color-surface); }
@media (max-width: 560px) { .not-found-page { margin: 8px auto; } }
</style>
