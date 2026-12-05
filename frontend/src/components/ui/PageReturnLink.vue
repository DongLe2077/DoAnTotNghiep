<script setup lang="ts">
import { computed } from 'vue'
import { RouterLink, useRouter, type RouteLocationRaw } from 'vue-router'

defineOptions({ inheritAttrs: false })
const props = defineProps<{ to: RouteLocationRaw; keepListQuery?: boolean }>()
const router = useRouter()
const previousList = computed(() => {
  const previous = router.options.history.state.back
  if (!props.keepListQuery || typeof previous !== 'string' || !previous.startsWith('/') || previous.startsWith('//')) return null
  return router.resolve(previous).path === router.resolve(props.to).path ? previous : null
})

function goToPreviousList(event: MouseEvent) {
  if (!previousList.value || event.button !== 0 || event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) return
  event.preventDefault()
  router.back()
}
</script>

<template>
  <Teleport defer to="#page-return">
    <RouterLink v-bind="$attrs" class="back-link" :to="previousList ?? to" @click.capture="goToPreviousList">← <slot /></RouterLink>
  </Teleport>
</template>
