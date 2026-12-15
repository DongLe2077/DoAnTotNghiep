<script setup lang="ts">
import { ref, watch } from 'vue'
import WorkspaceIcon from '@/components/ui/WorkspaceIcon.vue'
import { api } from '@/lib/api'

const props = defineProps<{ listingId: number; hasPhoto: boolean; revision?: string }>()
const source = ref('')
watch(() => [props.listingId, props.hasPhoto, props.revision], (_, __, onCleanup) => {
  source.value = ''
  if (!props.hasPhoto) return
  const controller = new AbortController()
  let url = ''
  onCleanup(() => {
    controller.abort()
    if (url) URL.revokeObjectURL(url)
  })
  void api.get<Blob>('/owner/marketplace/listings/' + props.listingId + '/photo', {
    responseType: 'blob', signal: controller.signal,
  }).then(({ data }) => {
    if (!controller.signal.aborted) {
      url = URL.createObjectURL(data)
      source.value = url
    }
  }).catch(() => { /* Show the placeholder when no image is available. */ })
}, { immediate: true })
</script>

<template>
  <img v-if="source" :src="source" alt="" @error="source = ''" />
  <span v-else class="listing-photo-empty"><WorkspaceIcon name="image" />{{ hasPhoto ? 'Ảnh bìa tin phòng' : 'Chưa có ảnh bìa' }}</span>
</template>

<style scoped>
img, .listing-photo-empty { position: absolute; inset: 0; display: block; width: 100%; height: 100%; object-fit: cover; }
.listing-photo-empty { display: grid; align-content: center; justify-items: center; gap: 7px; color: #526175; background: linear-gradient(135deg, #eef3ff, #e1e9fa); font-size: 13px; }
.listing-photo-empty svg { width: 31px; height: 31px; }
</style>
