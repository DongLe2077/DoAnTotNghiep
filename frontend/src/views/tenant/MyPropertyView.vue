<script setup lang="ts">
import { useLiveRefresh } from '@/composables/useLiveRefresh'
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import UiButton from '@/components/ui/UiButton.vue'
import UiBadge from '@/components/ui/UiBadge.vue'
import UiPageState from '@/components/ui/UiPageState.vue'
import WorkspaceIcon from '@/components/ui/WorkspaceIcon.vue'
import { api, toApiError } from '@/lib/api'
import { formatDate, formatMoney } from '@/lib/format'

interface Workspace {
  name: string
  address: string
  contact_name: string | null
  phone: string | null
  email: string | null
  has_photo: boolean
  rental_status: 'unlinked' | 'no_current_stay' | 'current'
  latest_announcement?: { id: number; title: string; excerpt: string } | null
  current_room?: {
    room_number: string
    area_label?: string | null
    monthly_room_rent: string
    moved_in_on: string
  } | null
}

const workspace = ref<Workspace | null>(null)
const loading = ref(false)
const error = ref('')
const photo = ref('')
const currentRoom = computed(() => workspace.value?.current_room)
const mapHref = computed(() => {
  const address = workspace.value?.address.trim()
  return address ? 'https://www.google.com/maps/search/?api=1&query=' + encodeURIComponent(address) : ''
})
let request: AbortController | undefined

function replacePhoto(next = '') {
  if (photo.value) URL.revokeObjectURL(photo.value)
  photo.value = next
}

async function load(background = false) {
  request?.abort()
  const current = new AbortController()
  request = current
  if (!background) {
    loading.value = true
    error.value = ''
    workspace.value = null
    replacePhoto()
  }
  try {
    const response = await api.get<{ data: Workspace }>('/tenant/workspace', { signal: current.signal })
    if (current.signal.aborted) return
    workspace.value = response.data.data
    error.value = ''
  } catch (e) {
    if (current.signal.aborted) return
    const failure = toApiError(e)
    if (!background || [401, 403, 404, 409].includes(failure.status)) {
      workspace.value = null
      replacePhoto()
      error.value = failure.message
    }
    return
  } finally {
    if (!current.signal.aborted) loading.value = false
  }

  if (!workspace.value?.has_photo) { replacePhoto(); return }
  try {
    const image = await api.get<Blob>('/properties/photo', { signal: current.signal, responseType: 'blob' })
    if (!current.signal.aborted) replacePhoto(URL.createObjectURL(image.data))
  } catch (e) {
    if (!current.signal.aborted && [401, 403, 404, 409].includes(toApiError(e).status)) replacePhoto()
  }
}

onMounted(() => load())
onBeforeUnmount(() => { request?.abort(); replacePhoto() })
useLiveRefresh('property', () => !loading.value ? load(true) : false)
</script>

<template>
  <section class="tenant-residence tenant-property">
    <header class="residence-intro">
      <div>
        <h1><WorkspaceIcon name="room" />Khu trọ của tôi</h1>
        <p>Thông tin khu trọ, liên hệ quản lý và tình trạng thuê hiện tại của bạn.</p>
      </div>
      <UiButton variant="secondary" :loading="loading" @click="load()"><WorkspaceIcon name="refresh" />Làm mới</UiButton>
    </header>
    <UiPageState v-if="loading && !workspace" kind="loading" />
    <UiPageState v-else-if="error" kind="error" :description="error">
      <UiButton variant="secondary" @click="load()">Tải lại</UiButton>
      <RouterLink class="record-link" to="/properties">Chọn khu trọ</RouterLink>
    </UiPageState>
    <template v-else-if="workspace">
    <div class="residence-grid">
      <article class="residence-card">
        <header class="residence-card-heading">
          <WorkspaceIcon name="room" />
          <div><h2>{{ workspace.name }}</h2><p>Khu trọ bạn đang tham gia</p></div>
        </header>
        <img v-if="photo" class="property-photo" :src="photo" :alt="'Ảnh ' + workspace.name" />
        <dl class="residence-facts property-facts">
          <div v-if="workspace.address">
            <dt><WorkspaceIcon name="pin" />Địa chỉ</dt>
            <dd>{{ workspace.address }}<a v-if="mapHref" class="property-map" :href="mapHref" target="_blank" rel="noopener noreferrer">Xem bản đồ <WorkspaceIcon name="external" /></a></dd>
          </div>
          <div v-if="workspace.contact_name"><dt><WorkspaceIcon name="person" />Người liên hệ</dt><dd>{{ workspace.contact_name }}</dd></div>
          <div v-if="workspace.phone"><dt><WorkspaceIcon name="phone" />Số điện thoại</dt><dd><a :href="'tel:' + workspace.phone.replace(/[^+\d]/g, '')">{{ workspace.phone }}</a></dd></div>
          <div v-if="workspace.email"><dt><WorkspaceIcon name="mail" />Email</dt><dd><a :href="'mailto:' + workspace.email">{{ workspace.email }}</a></dd></div>
        </dl>
        <footer class="residence-card-actions">
          <RouterLink class="record-link" :to="{ path: '/notifications', query: { type: 'owner_announcement' } }"><WorkspaceIcon name="megaphone" />Thông báo khu trọ <WorkspaceIcon name="arrow-right" /></RouterLink>
        </footer>
      </article>
      <article class="residence-card">
        <header class="property-status">
          <div class="residence-card-heading">
            <WorkspaceIcon name="room" />
            <h2>{{ workspace.rental_status === 'current' ? 'Bạn đang thuê phòng' : 'Chưa có phòng thuê' }}</h2>
          </div>
          <UiBadge tone="success"><WorkspaceIcon name="check-circle" />Đã được duyệt vào khu</UiBadge>
        </header>
        <div v-if="currentRoom" class="property-current">
          <h3>Phòng {{ currentRoom.room_number }}</h3>
          <p><template v-if="currentRoom.area_label">{{ currentRoom.area_label }} · </template>Giá thuê: {{ formatMoney(currentRoom.monthly_room_rent) }} / tháng</p>
          <p>Ngày vào ở: {{ formatDate(currentRoom.moved_in_on) }}</p>
        </div>
        <p v-else-if="workspace.rental_status === 'unlinked'" class="property-current">Liên hệ chủ trọ để xác nhận hồ sơ người thuê. Thông tin phòng sẽ xuất hiện sau khi bạn được ghi nhận vào ở.</p>
        <p v-else-if="workspace.rental_status === 'no_current_stay'" class="property-current">Hồ sơ đã được liên kết. Chủ trọ sẽ xác nhận phòng và thời điểm vào ở của bạn.</p>
        <footer v-if="workspace.rental_status === 'current'" class="residence-card-actions">
          <RouterLink class="rb7-action" to="/tenant">Xem phòng của tôi <WorkspaceIcon name="arrow-right" /></RouterLink>
        </footer>
      </article>
    </div>
    <aside v-if="workspace.latest_announcement || workspace.rental_status !== 'unlinked'" class="property-notice">
      <WorkspaceIcon :name="workspace.latest_announcement ? 'megaphone' : 'repair'" />
      <div v-if="workspace.latest_announcement">
        <RouterLink :to="'/tenant/announcements/' + workspace.latest_announcement.id">{{ workspace.latest_announcement.title }}</RouterLink>
        <p>{{ workspace.latest_announcement.excerpt }}</p>
      </div>
      <p v-else>Cần hỗ trợ sửa chữa? <RouterLink to="/tenant/maintenance">Xem mục Báo hỏng <WorkspaceIcon name="arrow-right" /></RouterLink></p>
    </aside>
    </template>
  </section>
</template>

<style scoped src="./tenant-residence.css" />
