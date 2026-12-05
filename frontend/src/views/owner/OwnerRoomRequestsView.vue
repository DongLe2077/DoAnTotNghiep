<script setup lang="ts">
import { useLiveRefresh } from '@/composables/useLiveRefresh'
import { computed, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import RequestTenantProfile from '@/components/owner/RequestTenantProfile.vue'
import RemotePicker from '@/components/owner/RemotePicker.vue'
import OwnerPager from '@/components/owner/OwnerPager.vue'
import UiButton from '@/components/ui/UiButton.vue'
import UiPageState from '@/components/ui/UiPageState.vue'
import { api, prepareCsrf, toApiError } from '@/lib/api'
import { formatDateTime } from '@/lib/notifications'
import { marketTimestamp, openRequest, requestLabels, vietnamNow, type OwnerRoomRequest, type RequestKind } from '@/types/marketplace'
import type { Paged, TenantProfileDecision } from '@/types/property-onboarding'

const route = useRoute()
const router = useRouter()
const focusedId = computed(() => typeof route.query.request_id === 'string' && /^[1-9]\d*$/.test(route.query.request_id) ? route.query.request_id : undefined)
const endpoint = '/owner/marketplace/requests'
const results = ref<Paged<OwnerRoomRequest>>()
const kind = computed<RequestKind>(() => route.query.kind === 'rent' ? 'rent' : 'viewing')
const status = computed(() => typeof route.query.status === 'string' && statuses.value.includes(route.query.status) ? route.query.status : '')
const loading = ref(false)
const busy = ref(false)
const error = ref('')
const success = ref('')
const selected = ref<OwnerRoomRequest>()
const action = ref('')
const note = ref('')
const appointment = ref('')
const profileDecision = ref<TenantProfileDecision | null>(null)
const companions = ref<number[]>([])
let loadVersion = 0

const statuses = computed(() => kind.value === 'viewing'
  ? ['pending', 'confirmed', 'proposed', 'viewed', 'cancelled', 'no_show']
  : ['new', 'discussing', 'accepted', 'rejected', 'withdrawn', 'moved_in'])

function canConfirmImmediately(row: OwnerRoomRequest) {
  return row.kind === 'rent' && openRequest(row.status) && row.people === 1
    && (row.tenant_id !== null || (!row.profile_candidates?.length && !!row.contact_name.trim() && !!row.contact_phone.trim()))
}

function actions(row: OwnerRoomRequest): Record<string, string> {
  if (!openRequest(row.status)) return {}
  if (row.kind === 'rent') return {
    ...(row.status === 'new' ? { discuss: 'Đang trao đổi' } : {}),
    move_in: canConfirmImmediately(row) ? 'Chọn giờ hoặc hồ sơ' : 'Nhập thông tin nhận phòng',
    reject: 'Từ chối',
  }
  return {
    ...(row.status === 'pending' ? { confirm: 'Xác nhận giờ khách chọn' } : {}),
    propose: 'Đề xuất giờ khác',
    ...(row.status === 'confirmed' ? { viewed: 'Đã đến xem', no_show: 'Không đến' } : {}),
    cancel: 'Hủy lịch',
  }
}

async function load(page = 1, background = false) {
  const version = ++loadVersion
  if (!background) { loading.value = true; error.value = '' }
  try {
    const response = await api.get<Paged<OwnerRoomRequest>>(endpoint, { params: { kind: kind.value, status: focusedId.value ? undefined : status.value || undefined, request_id: focusedId.value, page } })
    if (version === loadVersion) { results.value = response.data; error.value = '' }
  } catch (e) {
    if (version !== loadVersion) return
    const failure = toApiError(e)
    if (!background || [401, 403, 404, 409].includes(failure.status)) {
      results.value = undefined
      if ([401, 403, 404, 409].includes(failure.status)) selected.value = undefined
      error.value = failure.message
    }
  } finally {
    if (version === loadVersion) loading.value = false
  }
}

function begin(row: OwnerRoomRequest, next: string) {
  selected.value = row
  action.value = next
  note.value = row.owner_note ?? ''
  appointment.value = next === 'move_in' ? vietnamNow() : ''
  profileDecision.value = null
  companions.value = []
  success.value = ''
  error.value = ''
}

async function submit(immediateRow?: OwnerRoomRequest) {
  const row = immediateRow ?? selected.value
  const next = immediateRow ? 'move_in' : action.value
  if (!row || busy.value || (!immediateRow && next === 'move_in' && profileDecision.value === null)) return
  busy.value = true
  success.value = ''
  error.value = ''
  try {
    await prepareCsrf()
    if (next === 'move_in') {
      await api.post(endpoint + '/' + row.id + '/move-in', {
        confirm_rental: true,
        ...(immediateRow ? {} : {
          started_at: marketTimestamp(appointment.value), owner_note: note.value.trim() || null,
          companion_ids: companions.value, ...profileDecision.value,
        }),
      })
    } else {
      await api.put(endpoint + '/' + row.id, {
        action: next, owner_note: note.value || null,
        appointment_at: next === 'propose' ? marketTimestamp(appointment.value) : null,
      })
    }
    const movedIn = next === 'move_in'
    success.value = movedIn ? 'Đã ghi nhận nhận phòng. Người thuê có thể mở Khu trọ của tôi để xem phòng.' : 'Đã cập nhật yêu cầu.'
    selected.value = undefined
    if (movedIn && !focusedId.value && status.value && status.value !== 'moved_in') {
      await router.replace({ query: { kind: 'rent', request_id: String(row.id) } })
    } else {
      await load(results.value?.meta.current_page)
    }
  } catch (e) {
    if (immediateRow) begin(row, 'move_in')
    const failure = toApiError(e)
    error.value = Object.values(failure.errors).flat().join(' ') || failure.message
  } finally {
    busy.value = false
  }
}

function switchKind(next: RequestKind) {
  selected.value = undefined
  success.value = ''
  void router.replace({ query: { kind: next } })
}

function selectStatus(event: Event) {
  const value = (event.target as HTMLSelectElement).value
  void router.replace({ query: { kind: kind.value, status: value || undefined } })
}

watch([kind, status, focusedId], () => {
  selected.value = undefined
  void load()
}, { immediate: true })
useLiveRefresh('property', () => !busy.value && !loading.value ? load(results.value?.meta.current_page, true) : false)
</script>

<template>
  <div>
    <div class="management-header"><div><h1>Lịch xem và yêu cầu thuê</h1><p>Xác nhận lịch hẹn và ghi nhận khách thực tế vào ở.</p></div></div>
    <div class="button-row request-bar">
      <UiButton :variant="kind === 'viewing' ? 'primary' : 'secondary'" :aria-pressed="kind === 'viewing'" :disabled="busy" @click="switchKind('viewing')">Lịch xem</UiButton>
      <UiButton :variant="kind === 'rent' ? 'primary' : 'secondary'" :aria-pressed="kind === 'rent'" :disabled="busy" @click="switchKind('rent')">Yêu cầu thuê</UiButton>
      <RouterLink v-if="focusedId" class="record-link" :to="{ query: { kind } }">Xem mọi yêu cầu</RouterLink>
      <label v-else>Trạng thái
        <select :value="status" class="ui-input" :disabled="busy" @change="selectStatus">
          <option value="">Tất cả</option><option v-for="value in statuses" :key="value" :value="value">{{ requestLabels[value] }}</option>
        </select>
      </label>
    </div>

    <p v-if="success" role="status">{{ success }}</p>
    <p v-if="error && !selected" class="form-error" role="alert">{{ error }}</p>
    <UiPageState v-if="loading" kind="loading" />
    <UiPageState v-else-if="!error && !results?.data.length" title="Chưa có yêu cầu" />
    <div v-else class="request-list">
      <article v-for="row in results?.data" :key="row.id" class="record-card request-item">
        <p class="request-status">{{ requestLabels[row.status] }}</p>
        <h2>{{ row.title }}</h2>
        <p v-if="row.room_number">Phòng {{ row.room_number }}</p>
        <p>{{ row.contact_name }} · {{ row.contact_phone }} · {{ row.people }} người</p>
        <p>{{ row.kind === 'viewing' ? 'Giờ khách chọn' : 'Dự kiến nhận phòng' }} · {{ formatDateTime(row.preferred_at) }}</p>
        <p v-if="row.appointment_at">Giờ hẹn / đề xuất · {{ formatDateTime(row.appointment_at) }}</p>
        <p v-if="row.note">Khách nhắn · {{ row.note }}</p>
        <p v-if="row.owner_note">Phản hồi · {{ row.owner_note }}</p>
        <RouterLink class="record-link" v-if="row.occupancy_id" :to="'/owner/stays/' + row.occupancy_id">Xem đợt thuê →</RouterLink>

        <form v-if="selected?.id === row.id" :key="action" class="form-grid request-form" @submit.prevent="submit()">
          <h3>{{ actions(row)[action] }}</h3>
          <p v-if="error" class="form-error" role="alert">{{ error }}</p>
          <template v-if="action === 'move_in'">
            <p>Xác nhận một lần khi khách đã đến nhận phòng. Hệ thống sẽ kiểm tra số chỗ và ghi nhận khách vào ở.</p>
            <label>Thời điểm nhận phòng<input v-model="appointment" class="ui-input" type="datetime-local" required /></label>
            <p v-if="!row.is_member">Khi xác nhận, tài khoản của khách sẽ được duyệt vào khu trọ.</p>
            <RequestTenantProfile v-model="profileDecision" source="request" :contact-name="row.contact_name"
              :contact-phone="row.contact_phone" :linked-id="row.tenant_id" :linked-name="row.tenant_name"
              :linked-phone="row.tenant_phone" :candidates="row.profile_candidates" :disabled="busy" />
            <RemotePicker v-if="row.people > 1" v-model="companions" path="/tenants" label-key="full_name" :label="'Chọn ' + (row.people - 1) + ' hồ sơ người đi cùng'" multiple />
            <label>Phản hồi cho khách<textarea v-model.trim="note" class="ui-input" rows="2" maxlength="500" /></label>
          </template>
          <template v-else>
            <label v-if="action === 'propose'">Giờ xem đề xuất<input v-model="appointment" class="ui-input" type="datetime-local" required /></label>
            <label>Phản hồi cho khách<textarea v-model.trim="note" class="ui-input" rows="2" maxlength="500" /></label>
          </template>
          <div class="button-row">
            <UiButton type="submit" :loading="busy" :disabled="action === 'move_in' && profileDecision === null">{{ action === 'move_in' ? 'Xác nhận và ghi nhận nhận phòng' : 'Lưu phản hồi' }}</UiButton>
            <UiButton variant="secondary" :disabled="busy" @click="selected = undefined; error = ''">Đóng</UiButton>
          </div>
        </form>
        <div v-else class="button-row">
          <UiButton v-if="canConfirmImmediately(row)" :disabled="busy" @click="submit(row)">
            {{ row.status === 'accepted' ? 'Xác nhận nhận phòng ngay' : 'Xác nhận cho thuê ngay' }}
          </UiButton>
          <UiButton v-for="(label, key) in actions(row)" :key="key"
            :variant="key === 'move_in' && !canConfirmImmediately(row) ? 'primary' : 'secondary'" :disabled="busy" @click="begin(row, key)">{{ label }}</UiButton>
        </div>
        <p v-if="selected?.id !== row.id && canConfirmImmediately(row)" class="help-text">Chỉ xác nhận ngay khi đã bàn giao phòng. Hệ thống sẽ lưu thời điểm hiện tại.</p>
      </article>
    </div>
    <OwnerPager v-if="results && results.meta.last_page > 1" :page="results.meta.current_page" :last-page="results.meta.last_page" :total="results.meta.total" :loading="loading || busy" @change="load" />
  </div>
</template>

<style scoped>
.request-bar { margin-bottom: 18px; align-items: end; }
.request-bar select { display: block; margin-top: 4px; }
.request-list { display: grid; gap: 14px; }
.request-item { padding: clamp(16px, 4vw, 24px); min-width: 0; overflow-wrap: anywhere; }
.request-item h2, .request-form h3, .request-form p { margin: 0; }
.request-status { margin: 0 0 6px; font-weight: 650; }
.request-form { margin-top: 16px; padding-top: 16px; border-top: 1px solid var(--color-border); }
.request-form .ui-input { display: block; width: 100%; margin-top: 4px; }
</style>
