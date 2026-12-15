<script setup lang="ts">
import { RouterView, useRoute } from 'vue-router'
import UiPageState from '@/components/ui/UiPageState.vue'
import SiteNavbar from '@/components/ui/SiteNavbar.vue'
import PwaStatus from '@/components/pwa/PwaStatus.vue'
import { updateLocked } from '@/lib/reload-safety'

const route = useRoute()
</script>

<template>
  <PwaStatus v-if="route.name !== 'redesign-preview'" />
  <div :inert="updateLocked ? true : undefined">
    <RouterView v-slot="{ Component }">
      <template v-if="Component">
        <a v-if="route.matched.length > 1" class="rb7-skip" href="#main-content">Đến nội dung chính</a>
        <SiteNavbar v-if="route.name !== 'redesign-preview' && route.name !== 'design' && route.name !== 'login' && route.name !== 'register'" />
        <component :is="Component" />
      </template>
      <main v-else class="boot-screen rb7-theme" aria-live="polite">
        <UiPageState kind="loading" title="Đang mở không gian của bạn…" description="Đang kiểm tra phiên đăng nhập và chuẩn bị nội dung." />
      </main>
    </RouterView>
  </div>
</template>
