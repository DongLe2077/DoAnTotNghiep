<script setup lang="ts">
import { useConfirmWave } from '@/composables/useConfirmWave'
const { waveState, startWave, showSuccess } = useConfirmWave()
import { useLiveRefresh } from '@/composables/useLiveRefresh'
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import RequestTenantProfile from '@/components/owner/RequestTenantProfile.vue'
import RemotePicker from '@/components/owner/RemotePicker.vue'
import OwnerPager from '@/components/owner/OwnerPager.vue'
import UiButton from '@/components/ui/UiButton.vue'
import UiBadge from '@/components/ui/UiBadge.vue'
import UiDialog from '@/components/ui/UiDialog.vue'
import UiPageState from '@/components/ui/UiPageState.vue'
import WorkspaceIcon from '@/components/ui/WorkspaceIcon.vue'
import { api, prepareCsrf, toApiError } from '@/lib/api'
import { formatDateTime } from '@/lib/notifications'
import { marketTimestamp, openRequest, requestLabels, vietnamNow, type OwnerRoomRequest, type RequestKind } from '@/types/marketplace'
import type { Paged, TenantProfileDecision } from '@/types/property-onboarding'

const route = useRoute()
const router = useRouter()
const focusedId = computed(() => typeof route.query.request_id === 'string' && /^[1-9]\d*$/.test(route.query.request_id) ? route.query.request_id : undefined)
const endpoint = '/owner/marketplace/requests'
type RequestPage = Paged<OwnerRoomRequest> & { summary: { today: number; tomorrow: number; new_rent: number } }
const results = ref<RequestPage>()
const kind = computed<RequestKind>(() => route.query.kind === 'rent' ? 'rent' : 'viewing')
const status = computed(() => typeof route.query.status === 'string' && statuses.value.includes(route.query.status) ? route.query.status : '')
const keyword = computed(() => typeof route.query.q === 'string' ? route.query.q.trim().slice(0, 150) : '')
const search = ref(keyword.value)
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
const createOpen = ref(false)
const createBusy = ref(false)
const createError = ref('')
const listingIds = ref<number[]>([])
const viewing = reactive({ preferred_at: '', contact_name: '', contact_phone: '', people: 1, owner_note: '' })
const currentTime = ref(vietnamNow())
const today = computed(() => currentTime.value.slice(0, 10))
const tomorrow = computed(() => {
  const date = new Date(today.value + 'T00:00:00Z')
  date.setUTCDate(date.getUTCDate() + 1)
  return date.toISOString().slice(0, 10)
})
let loadVersion = 0
let clock: ReturnType<typeof setInterval> | undefined
onMounted(() => { clock = setInterval(() => { currentTime.value = vietnamNow() }, 15_000) })
onBeforeUnmount(() => { loadVersion++; clearInterval(clock) })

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
    ...(row.status === 'confirmed' ? { viewed: 'Đã đến xem' } : {}),
    propose: row.guest_appointment ? 'Đổi giờ hẹn' : 'Đề xuất giờ khác',
    ...(row.status === 'confirmed' ? { no_show: 'Không đến' } : {}),
    cancel: 'Hủy lịch',
  }
}

function appointmentDay(row: OwnerRoomRequest) {
  if (row.kind !== 'viewing' || row.status !== 'confirmed') return ''
  const date = row.appointment_at?.slice(0, 10)
  return date === today.value ? 'Hôm nay' : date === tomorrow.value ? 'Ngày mai' : ''
}

function isUpcoming(row: OwnerRoomRequest) {
  return row.status === 'confirmed' && Boolean(row.appointment_at && row.appointment_at >= marketTimestamp(currentTime.value))
}

function unavailableAction(row: OwnerRoomRequest, next: string) {
  return (next === 'viewed' || next === 'no_show') && isUpcoming(row)
}

function statusTone(row: OwnerRoomRequest) {
  if (['confirmed', 'viewed', 'accepted', 'moved_in'].includes(row.status)) return 'success'
  if (['pending', 'new', 'proposed', 'discussing'].includes(row.status)) return 'warning'
  return 'neutral'
}

async function load(page = 1, background = false) {
  const version = ++loadVersion
  if (!background) { loading.value = true; error.value = '' }
  try {
    const response = await api.get<RequestPage>(endpoint, { params: {
      kind: kind.value, status: focusedId.value ? undefined : status.value || undefined,
      q: focusedId.value ? undefined : keyword.value || undefined, request_id: focusedId.value, page,
      sort: kind.value === 'viewing' ? 'upcoming' : undefined,
    } })
    if (version !== loadVersion) return
    if (page > response.data.meta.last_page) return load(response.data.meta.last_page, background)
    results.value = response.data
    currentTime.value = vietnamNow()
    error.value = ''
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
  startWave()
  const next = immediateRow ? 'move_in' : action.value
  if (!row || waveState.value !== 'idle' || busy.value || (!immediateRow && next === 'move_in' && profileDecision.value === null)) return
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
    await showSuccess()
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
  void router.replace({ query: { kind: kind.value, status: value || undefined, q: keyword.value || undefined } })
}

function searchRequests() {
  void router.replace({ query: { kind: kind.value, status: status.value || undefined, q: search.value.trim() || undefined } })
}

function openCreate() {
  listingIds.value = []
  Object.assign(viewing, { preferred_at: '', contact_name: '', contact_phone: '', people: 1, owner_note: '' })
  createError.value = ''
  createOpen.value = true
}

async function createViewing() {
  if (createBusy.value) return
  if (!listingIds.value.length) {
    createError.value = 'Hãy chọn tin phòng muốn hẹn xem.'
    return
  }
  createBusy.value = true
  createError.value = ''
  try {
    await prepareCsrf()
    const response = await api.post<{ data: { id: number } }>('/owner/marketplace/viewings', {
      ...viewing, listing_id: listingIds.value[0], preferred_at: marketTimestamp(viewing.preferred_at),
      contact_phone: viewing.contact_phone.replace(/\s/g, ''), owner_note: viewing.owner_note || null,
    })
    createOpen.value = false
    success.value = 'Đã tạo lịch xem phòng.'
    await router.replace({ query: { kind: 'viewing', request_id: String(response.data.data.id) } })
  } catch (caught) {
    const failure = toApiError(caught)
    createError.value = Object.values(failure.errors).flat().join(' ') || failure.message
  } finally { createBusy.value = false }
}

watch([kind, status, focusedId, keyword], () => {
  search.value = keyword.value
  selected.value = undefined
  void load()
}, { immediate: true })
useLiveRefresh('property', () => !busy.value && !createBusy.value && !loading.value && !selected.value
  ? load(results.value?.meta.current_page, true) : false)
</script>

<template>
  <section class="owner-requests">
    <header class="management-header owner-requests-heading">
      <div><h1><WorkspaceIcon name="calendar" />Lịch xem và yêu cầu thuê</h1><p>Xác nhận lịch hẹn và ghi nhận khách thực tế vào ở.</p></div>
    </header>
    <div class="request-bar">
      <div class="request-kind-switch" role="group" aria-label="Loại yêu cầu">
        <UiButton :variant="kind === 'viewing' ? 'primary' : 'ghost'" :aria-pressed="kind === 'viewing'" :disabled="busy" @click="switchKind('viewing')"><WorkspaceIcon name="calendar" />Lịch xem</UiButton>
        <UiButton :variant="kind === 'rent' ? 'primary' : 'ghost'" :aria-pressed="kind === 'rent'" :disabled="busy" @click="switchKind('rent')"><WorkspaceIcon name="invoice" />Yêu cầu thuê
          <span v-if="results?.summary.new_rent" class="request-count" :title="results.summary.new_rent + ' yêu cầu thuê mới'">{{ results.summary.new_rent }}</span>
        </UiButton>
      </div>
      <RouterLink v-if="focusedId" class="record-link" :to="{ query: { kind } }">Xem mọi yêu cầu</RouterLink>
      <template v-else>
        <label class="request-status-select"><span>Trạng thái</span>
          <select :value="status" :disabled="busy" @change="selectStatus">
            <option value="">Tất cả</option><option v-for="value in statuses" :key="value" :value="value">{{ requestLabels[value] }}</option>
          </select>
        </label>
        <form class="request-search" role="search" aria-label="Tìm yêu cầu" @submit.prevent="searchRequests">
          <button type="submit" aria-label="Tìm yêu cầu" :disabled="busy"><WorkspaceIcon name="search" /></button>
          <input v-model="search" aria-label="Tên phòng, tên khách hoặc số điện thoại" maxlength="150" type="search" placeholder="Tìm phòng hoặc khách…" @search="searchRequests" />
        </form>
      </template>
      <UiButton class="request-create" variant="secondary" aria-haspopup="dialog" :disabled="busy" @click="openCreate"><WorkspaceIcon name="plus" />Tạo lịch xem mới</UiButton>
    </div>

    <p v-if="success" class="rb7-status" role="status">{{ success }}</p>
    <p v-if="error && !selected" class="form-error" role="alert">{{ error }}</p>
    <div class="request-layout" :class="{ 'request-layout--single': kind === 'rent' }">
      <div class="request-list" :aria-busy="loading">
        <UiPageState v-if="loading" kind="loading" />
        <UiPageState v-else-if="!results && error" kind="error" title="Chưa tải được yêu cầu"><UiButton @click="load()">Tải lại</UiButton></UiPageState>
        <UiPageState v-else-if="!results?.data.length" :title="status || keyword ? 'Chưa có yêu cầu phù hợp' : 'Chưa có yêu cầu'" />
        <article v-for="row in loading ? [] : results?.data" :key="row.id" class="request-item" :class="{ 'request-item--upcoming': row.kind === 'viewing' && isUpcoming(row) }">
          <header class="request-item-header">
            <h2>{{ row.kind === 'viewing' ? isUpcoming(row) ? 'Lịch xem phòng sắp tới' : 'Lịch xem phòng' : 'Yêu cầu thuê phòng' }}</h2>
            <div class="request-item-badges">
              <UiBadge :tone="statusTone(row)">{{ requestLabels[row.status] ?? row.status }}</UiBadge>
              <span v-if="appointmentDay(row)" class="request-day"><WorkspaceIcon name="calendar" />{{ appointmentDay(row) }}</span>
            </div>
          </header>
          <div class="request-item-body">
            <h3><WorkspaceIcon name="home" />{{ row.title }}<template v-if="row.room_number"> · Phòng {{ row.room_number }}</template></h3>
            <p v-if="row.property_name || row.area" class="request-property">{{ [row.property_name, row.area].filter(Boolean).join(' · ') }}</p>
            <dl class="request-details">
              <div>
                <span class="request-avatar" aria-hidden="true">{{ row.contact_name.trim().slice(0, 1).toLocaleUpperCase('vi') || 'K' }}</span>
                <dt>{{ row.kind === 'viewing' ? 'Khách xem phòng' : 'Khách thuê phòng' }}</dt>
                <dd>{{ row.contact_name }} ({{ row.contact_phone }})</dd>
                <dd class="request-people">{{ row.people }} người</dd>
              </div>
              <div>
                <WorkspaceIcon name="calendar" />
                <dt>{{ row.kind === 'rent' ? 'Dự kiến nhận phòng' : row.guest_appointment ? 'Giờ hẹn ban đầu' : 'Giờ khách chọn' }}</dt>
                <dd>{{ formatDateTime(row.preferred_at) }}</dd>
              </div>
              <div v-if="row.kind === 'viewing' || row.moved_in_at" class="request-appointment">
                <WorkspaceIcon name="clock" />
                <dt>{{ row.kind === 'viewing' ? 'Giờ hẹn / đề xuất' : 'Đã nhận phòng lúc' }}</dt>
                <dd>{{ row.kind === 'rent' ? formatDateTime(row.moved_in_at) : row.appointment_at ? formatDateTime(row.appointment_at) : 'Chưa chốt giờ' }}</dd>
              </div>
            </dl>
            <p v-if="row.note" class="request-note"><strong>Khách nhắn</strong> · {{ row.note }}</p>
            <p v-if="row.owner_note" class="request-note"><strong>{{ row.guest_appointment ? 'Ghi chú lịch xem' : 'Phản hồi' }}</strong> · {{ row.owner_note }}</p>
            <RouterLink class="record-link" v-if="row.occupancy_id" :to="'/owner/stays/' + row.occupancy_id">Xem đợt thuê <WorkspaceIcon name="arrow-right" /></RouterLink>

            <form v-if="selected?.id === row.id" :key="action" class="form-grid request-form" @submit.prevent="submit()">
              <h4>{{ actions(row)[action] }}</h4>
              <p v-if="error" class="form-error" role="alert">{{ error }}</p>
              <template v-if="action === 'move_in'">
                <p>Xác nhận một lần khi khách đã đến nhận phòng. Hệ thống sẽ kiểm tra số chỗ và ghi nhận khách vào ở.</p>
                <label>Thời điểm nhận phòng<input v-model="appointment" class="ui-input" type="datetime-local" required /></label>
                <p v-if="!row.is_member">Khi xác nhận, tài khoản của khách sẽ được duyệt vào khu trọ.</p>
                <RequestTenantProfile v-model="profileDecision" source="request" :contact-name="row.contact_name"
                  :contact-phone="row.contact_phone" :linked-id="row.tenant_id" :linked-name="row.tenant_name"
                  :linked-phone="row.tenant_phone" :candidates="row.profile_candidates" :disabled="busy" />
                <template v-if="row.people > 1">
                  <p class="help-text">Chỉ chọn hồ sơ có yêu cầu thuê đang xử lý cho phòng này, không chờ phòng khác và còn đủ điều kiện thuê thêm phòng.</p>
                  <RemotePicker v-model="companions" :path="`/marketplace/requests/${row.id}/companions`" label-key="full_name" :label="'Chọn ' + (row.people - 1) + ' hồ sơ người đi cùng'" multiple />
                </template>
                <label>Phản hồi cho khách<textarea v-model.trim="note" class="ui-input" rows="2" maxlength="500" /></label>
              </template>
              <template v-else>
                <label v-if="action === 'propose'">{{ row.guest_appointment ? 'Giờ hẹn mới' : 'Giờ xem đề xuất' }}<input v-model="appointment" class="ui-input" type="datetime-local" required /></label>
                <label>{{ row.guest_appointment ? 'Ghi chú lịch xem' : 'Phản hồi cho khách' }}<textarea v-model.trim="note" class="ui-input" rows="2" maxlength="500" /></label>
              </template>
              <div class="button-row">
                <UiButton type="submit" :confirm-state="waveState !== 'idle' ? waveState : busy ? 'loading' : 'idle'" :disabled="action === 'move_in' && profileDecision === null">{{ action === 'move_in' ? 'Xác nhận và ghi nhận nhận phòng' : 'Lưu phản hồi' }}</UiButton>
                <UiButton variant="secondary" :disabled="busy" @click="selected = undefined; error = ''">Đóng</UiButton>
              </div>
            </form>
            <div v-else class="button-row request-actions">
              <UiButton v-if="canConfirmImmediately(row)" :confirm-state="waveState !== 'idle' ? waveState : busy ? 'loading' : 'idle'" :disabled="busy" @click="submit(row)">
                {{ row.status === 'accepted' ? 'Xác nhận nhận phòng ngay' : 'Xác nhận cho thuê ngay' }}
              </UiButton>
              <UiButton v-for="(label, key) in actions(row)" :key="key" :class="'request-action--' + key"
                :variant="['viewed', 'confirm'].includes(key) || (key === 'move_in' && !canConfirmImmediately(row)) ? 'primary' : 'secondary'"
                :disabled="busy || unavailableAction(row, key)" :title="unavailableAction(row, key) ? 'Có thể ghi kết quả sau giờ hẹn.' : undefined"
                @click="begin(row, key)">{{ label }}</UiButton>
            </div>
            <p v-if="selected?.id !== row.id && canConfirmImmediately(row)" class="help-text">Chỉ xác nhận ngay khi đã bàn giao phòng. Hệ thống sẽ lưu thời điểm hiện tại.</p>
          </div>
        </article>
        <OwnerPager v-if="results && results.meta.last_page > 1" :page="results.meta.current_page" :last-page="results.meta.last_page" :total="results.meta.total" :loading="loading || busy" @change="load" />
      </div>
      <aside v-if="kind === 'viewing' && results?.summary" class="request-calendar" aria-label="Lịch hẹn theo ngày">
        <p><WorkspaceIcon name="calendar" />Hôm nay: <strong>{{ results.summary.today }} lịch hẹn</strong></p>
        <p><WorkspaceIcon name="calendar" />Ngày mai: <strong>{{ results.summary.tomorrow }} lịch hẹn</strong></p>
      </aside>
    </div>

    <UiDialog :open="createOpen" title="Tạo lịch xem mới" description="Ghi lịch đã thống nhất với khách đến xem phòng."
      @update:open="value => { if (!value && !createBusy) createOpen = false }">
      <form class="form-grid request-create-form" @submit.prevent="createViewing">
        <p v-if="createError" class="form-error" role="alert">{{ createError }}</p>
        <fieldset class="form-grid" :disabled="createBusy">
          <RemotePicker v-if="createOpen" v-model="listingIds" path="/marketplace/listings" label-key="title" label="Tin phòng đang nhận khách" :filters="{ accepting: 1 }" />
          <label>Ngày giờ xem phòng (giờ Việt Nam)<input v-model="viewing.preferred_at" class="ui-input" type="datetime-local" required /></label>
          <label>Họ tên khách<input v-model.trim="viewing.contact_name" class="ui-input" maxlength="150" required /></label>
          <label>Số điện thoại<input v-model.trim="viewing.contact_phone" class="ui-input" type="tel" maxlength="20" required /></label>
          <label>Số người<input v-model.number="viewing.people" class="ui-input" type="number" min="1" max="50" required /></label>
          <label>Ghi chú<textarea v-model.trim="viewing.owner_note" class="ui-input" rows="2" maxlength="500" /></label>
        </fieldset>
        <div class="button-row"><UiButton type="submit" :loading="createBusy">Lưu lịch xem</UiButton><UiButton variant="secondary" :disabled="createBusy" @click="createOpen = false">Đóng</UiButton></div>
      </form>
    </UiDialog>
  </section>
</template>

<style scoped src="./owner-room-requests.css" />
