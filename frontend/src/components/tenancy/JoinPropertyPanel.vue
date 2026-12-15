<script setup lang="ts">
import { useLiveRefresh } from '@/composables/useLiveRefresh'
import { onMounted, ref } from 'vue'
import UiButton from '@/components/ui/UiButton.vue'
import UiBadge from '@/components/ui/UiBadge.vue'
import OwnerPager from '@/components/owner/OwnerPager.vue'
import PropertyInviteForm from './PropertyInviteForm.vue'
import { api, prepareCsrf, toApiError } from '@/lib/api'
import { formatDateTime } from '@/lib/notifications'
import { invitationLabels, joinLabels, type JoinRequest, type Paged } from '@/types/property-onboarding'

const emit = defineEmits<{ refreshed: [] }>()
const history = ref<Paged<JoinRequest> | null>(null)
const historyError = ref('')
const busy = ref(false)
const loading = ref(false)

let historyVersion = 0
async function refresh(page = 1, notifyParent = true, background = false) {
  const version = ++historyVersion
  if (!background) { loading.value = true; historyError.value = '' }
  try {
    const response = await api.get<Paged<JoinRequest>>('/properties/join-requests', { params: { page } })
    if (version !== historyVersion) return
    history.value = response.data
    historyError.value = ''
    if (notifyParent) emit('refreshed')
  } catch (e) {
    if (version !== historyVersion) return
    const failure = toApiError(e)
    if (!background || [401, 403, 404, 409].includes(failure.status)) {
      history.value = null
      historyError.value = failure.message
    }
  } finally {
    if (version === historyVersion) loading.value = false
  }
}

async function withdraw(id: number) {
  if (busy.value) return
  busy.value = true
  historyError.value = ''
  try {
    await prepareCsrf()
    await api.delete('/properties/join-requests/' + id)
    await refresh(history.value?.meta.current_page)
  } catch (e) {
    historyError.value = toApiError(e).message
  } finally {
    busy.value = false
  }
}

onMounted(() => refresh(1, false))
useLiveRefresh('user', () => !loading.value && !busy.value ? refresh(history.value?.meta.current_page, true, true) : false)
</script>

<template>
  <PropertyInviteForm @joined="refresh()" />

  <section class="record-card form-grid">
    <div class="history-heading">
      <h2>Yêu cầu của tôi</h2>
      <UiButton variant="secondary" :loading="loading" @click="refresh()">Làm mới</UiButton>
    </div>
    <p v-if="historyError" class="form-error" role="alert">{{ historyError }}</p>
    <p v-else-if="loading && !history" role="status">Đang tải yêu cầu…</p>
    <p v-else-if="!history?.data.length" class="help-text">Bạn chưa gửi yêu cầu tham gia khu trọ.</p>
    <ul v-else class="detail-items">
      <li v-for="item in history.data" :key="item.id">
        <div class="history-heading">
          <strong>{{ item.property_name }}</strong>
          <UiBadge :tone="item.status === 'approved' && item.membership_status === 'approved' ? 'success' : item.status === 'pending' ? 'warning' : 'neutral'">
            {{ item.status === 'approved' && item.membership_status === 'revoked' ? 'Đã thu hồi quyền' : joinLabels[item.status] }}
          </UiBadge>
        </div>
        <p class="help-text">Gửi {{ formatDateTime(item.created_at) }}</p>
        <p v-if="item.status === 'pending' && item.invitation_status !== 'active'" class="help-text">{{ invitationLabels[item.invitation_status] }}. Xin chủ trọ mã mới rồi nhập lại tại đây.</p>
        <UiButton v-if="item.status === 'pending'" variant="ghost" :disabled="busy" @click="withdraw(item.id)">Rút yêu cầu</UiButton>
      </li>
    </ul>
    <OwnerPager v-if="history && history.meta.last_page > 1" :page="history.meta.current_page" :last-page="history.meta.last_page" :total="history.meta.total" :loading="loading" @change="refresh" />
  </section>
</template>

<style scoped>
h2 { margin: 0; }
.history-heading { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 12px; }
.detail-items li { padding: 12px 0; }
</style>
