<script setup lang="ts">
import { computed, onBeforeUnmount, ref, shallowReactive, watch } from 'vue'
import OwnerPager from '@/components/owner/OwnerPager.vue'
import PropertyInviteForm from '@/components/tenancy/PropertyInviteForm.vue'
import PageReturnLink from '@/components/ui/PageReturnLink.vue'
import { getWorkspaceLink } from '@/router/navbar-navigation'
import UiBadge from '@/components/ui/UiBadge.vue'
import UiButton from '@/components/ui/UiButton.vue'
import UiDialog from '@/components/ui/UiDialog.vue'
import UiPageState from '@/components/ui/UiPageState.vue'
import WorkspaceIcon from '@/components/ui/WorkspaceIcon.vue'
import { useLiveRefresh } from '@/composables/useLiveRefresh'
import { api, prepareCsrf, toApiError } from '@/lib/api'
import { formatDateTime } from '@/lib/notifications'
import { useAuthStore } from '@/stores/auth'
import { marketTimestamp, openRequest, requestLabels, vietnamNow, type RoomRequest } from '@/types/marketplace'
import { maintenanceStatusLabel, maintenanceStatusTone } from '@/types/maintenance'
import { invitationLabels, joinLabels, type JoinRequest, type Paged } from '@/types/property-onboarding'
import type { EligibleStay, MyMaintenance } from '@/types/tenant'

const auth = useAuthStore()
const hasMarketplace = computed(() => Boolean(auth.user?.properties))
const hasMaintenance = computed(() => auth.user?.role === 'tenant' &&
  (!hasMarketplace.value || Boolean(auth.user.property_id && auth.user.tenant_id)))
const workspace = computed(() => getWorkspaceLink(auth.user))
const property = computed(() => auth.user?.properties?.find(item => item.id === auth.user?.property_id))

function requestFeed<T>(endpoint: string) {
  const state = shallowReactive<{ result?: Paged<T>; loading: boolean; error: string }>({ loading: false, error: '' })
  let version = 0

  function reset() {
    version++
    state.result = undefined
    state.loading = false
    state.error = ''
  }

  async function load(page = state.result?.meta.current_page ?? 1, background = false) {
    const current = ++version
    if (!background) {
      state.loading = true
      state.error = ''
    }
    try {
      const { data } = await api.get<Paged<T>>(endpoint, { params: { page } })
      if (current !== version) return
      if (page > data.meta.last_page) return load(Math.max(1, data.meta.last_page), background)
      state.result = data
      state.error = ''
    } catch (caught) {
      if (current !== version) return
      const failure = toApiError(caught)
      if (!background || [401, 403, 404, 409].includes(failure.status)) {
        state.result = undefined
        state.error = failure.message
      }
    } finally {
      if (current === version) state.loading = false
    }
  }
  return { state, load, reset }
}

const joins = requestFeed<JoinRequest>('/properties/join-requests')
const repairs = requestFeed<MyMaintenance>('/tenant/maintenance-requests')
const market = requestFeed<RoomRequest>('/marketplace/requests')
type Tab = 'all' | 'join' | 'repair' | 'other'
const selectedTab = ref<Tab>('all')
const totalOf = (state: { result?: { meta: { total: number } } }) => state.result?.meta.total ?? 0
const total = computed(() => totalOf(joins.state) + totalOf(repairs.state) + totalOf(market.state))
const loading = computed(() => joins.state.loading || repairs.state.loading || market.state.loading)
const tabs = computed(() => [
  { key: 'all', label: 'Tất cả yêu cầu', count: total.value, available: true },
  { key: 'other', label: 'Lịch xem & thuê phòng', count: totalOf(market.state), available: hasMarketplace.value },
  { key: 'join', label: 'Tham gia khu trọ', count: totalOf(joins.state), available: hasMarketplace.value },
  { key: 'repair', label: 'Báo hỏng & sửa chữa', count: totalOf(repairs.state), available: auth.user?.role === 'tenant' },
] as const)
const availableTabs = computed(() => tabs.value.filter(tab => tab.available))
const tabLabel = computed(() => availableTabs.value.find(tab => tab.key === selectedTab.value)?.label ?? 'Lọc yêu cầu')
const requestMenu = ref<HTMLDetailsElement>()
const eligible = ref(false)
const canCreate = computed(() => hasMarketplace.value || eligible.value)
const createOpen = ref(false)
const busy = ref(false)
const actionError = ref('')
const notice = ref('')
const pendingAction = ref<{ kind: 'join' | 'market'; id: number; title: string }>()
const reschedule = ref<RoomRequest>()
const acceptProposal = ref<RoomRequest>()
const newTime = ref('')
const contact = ref<RoomRequest>()
let eligibilityVersion = 0

async function loadEligibility() {
  const current = ++eligibilityVersion
  eligible.value = false
  if (!hasMaintenance.value) return
  try {
    const response = await api.get<{ data: EligibleStay[] }>('/tenant/maintenance-requests/eligible-occupancies')
    if (current === eligibilityVersion) eligible.value = response.data.data.length > 0
  } catch { /* The dedicated repair page can retry the availability check. */ }
}

watch([() => auth.user?.id, () => auth.user?.property_id, hasMarketplace, hasMaintenance], () => {
  joins.reset()
  repairs.reset()
  market.reset()
  pendingAction.value = undefined
  reschedule.value = undefined
  acceptProposal.value = undefined
  contact.value = undefined
  actionError.value = ''
  notice.value = ''
  selectedTab.value = 'all'
  if (hasMarketplace.value) {
    void joins.load(1)
    void market.load(1)
  }
  if (hasMaintenance.value) void repairs.load(1)
  void loadEligibility()
}, { immediate: true })

onBeforeUnmount(() => {
  joins.reset()
  repairs.reset()
  market.reset()
  eligibilityVersion++
})

useLiveRefresh('user', () => {
  if (!hasMarketplace.value) return
  if (busy.value || loading.value) return false
  return Promise.all([joins.load(undefined, true), market.load(undefined, true)])
})
useLiveRefresh('property', () => {
  if (!hasMaintenance.value) return
  if (busy.value || repairs.state.loading) return false
  return Promise.all([repairs.load(undefined, true), loadEligibility()])
})

function onJoined() {
  createOpen.value = false
  selectedTab.value = 'join'
  void joins.load(1)
}

function closeRequestMenu() {
  const menu = requestMenu.value
  if (!menu?.open) return
  menu.open = false
  menu.querySelector('summary')?.focus()
}

function selectTab(tab: Tab) {
  selectedTab.value = tab
  closeRequestMenu()
}

function showCreateRequest() {
  closeRequestMenu()
  createOpen.value = true
}

function openReschedule(row: RoomRequest) {
  actionError.value = ''
  newTime.value = (row.appointment_at ?? row.preferred_at).slice(0, 16).replace(' ', 'T')
  reschedule.value = row
}

function refreshAll() {
  if (loading.value || busy.value) return
  if (hasMarketplace.value) {
    void joins.load()
    void market.load()
  }
  if (hasMaintenance.value) void repairs.load()
  void loadEligibility()
}

function marketStatusTone(status: string) {
  if (['confirmed', 'viewed', 'accepted', 'moved_in'].includes(status)) return 'success'
  if (['pending', 'proposed', 'new'].includes(status)) return 'warning'
  return openRequest(status) ? 'info' : 'neutral'
}

function marketMessage(row: RoomRequest) {
  if (row.owner_note) return row.owner_note
  if (row.status === 'confirmed') return 'Chủ trọ đã xác nhận lịch hẹn. Vui lòng đến đúng giờ để xem phòng.'
  if (row.status === 'proposed') return 'Chủ trọ đã đề xuất giờ khác. Hãy xác nhận nếu bạn có thể đến.'
  if (row.moved_in_at) return 'Nhận phòng lúc ' + formatDateTime(row.moved_in_at)
  return ''
}

function appointmentLabel(status: string) {
  if (status === 'proposed') return 'Giờ chủ trọ đề xuất'
  if (status === 'cancelled') return 'Giờ hẹn trước khi hủy'
  return 'Giờ hẹn đã xác nhận'
}

function formatAppointment(value: string) {
  return formatDateTime(value).replace(/^(\d{2}:\d{2})\s+/, '$1 · ')
}

function openAcceptProposal(row: RoomRequest) {
  if (busy.value || row.status !== 'proposed' || !row.appointment_at) return
  actionError.value = ''
  notice.value = ''
  acceptProposal.value = { ...row }
}

async function confirmAcceptProposal() {
  const proposal = acceptProposal.value
  if (!proposal?.appointment_at || busy.value) return
  const current = market.state.result?.data.find(row => row.id === proposal.id)
  if (!current || current.status !== 'proposed' || current.appointment_at !== proposal.appointment_at) {
    actionError.value = 'Giờ đề xuất đã thay đổi. Hãy đóng hộp thoại và xem lại lịch mới.'
    return
  }
  await updateRequest('market', proposal.id, 'accept_time', proposal.appointment_at)
}

async function updateRequest(kind: 'join' | 'market', id: number, action = 'cancel', expectedAppointment?: string) {
  if (busy.value) return
  busy.value = true
  actionError.value = ''
  notice.value = ''
  try {
    await prepareCsrf()
    if (kind === 'join') {
      await api.delete('/properties/join-requests/' + id)
      await joins.load()
    } else {
      await api.put('/marketplace/requests/' + id, {
        action, ...(action === 'reschedule' ? { preferred_at: marketTimestamp(newTime.value) } : {}),
        ...(action === 'accept_time' ? { confirm_accept_time: true, expected_appointment_at: expectedAppointment } : {}),
      })
      await market.load()
    }
    pendingAction.value = undefined
    reschedule.value = undefined
    acceptProposal.value = undefined
    notice.value = action === 'accept_time' ? 'Đã đồng ý với giờ hẹn mới.'
      : action === 'reschedule' ? 'Đã gửi giờ hẹn mới. Chủ trọ sẽ xác nhận lại.' : 'Đã cập nhật yêu cầu.'
  } catch (caught) {
    actionError.value = toApiError(caught).message
  } finally {
    busy.value = false
  }
}

</script>

<template>
  <div class="request-page rb7-theme">
    <main class="requests-content">
      <nav class="request-breadcrumb" aria-label="Đường dẫn trang">
        <PageReturnLink inline :to="workspace.to">{{ workspace.label }}</PageReturnLink>
        <template v-if="property">
          <span aria-hidden="true">/</span><span>{{ property.name }}</span>
        </template>
        <span aria-hidden="true">/</span><strong aria-current="page">Yêu cầu của tôi</strong>
      </nav>
      <header class="request-intro">
        <div><h1><WorkspaceIcon name="calendar" />Yêu cầu của tôi</h1><p>Theo dõi lịch xem phòng và hồ sơ thuê đã gửi đến chủ trọ.</p></div>
        <div class="request-intro-actions">
          <details v-if="availableTabs.length > 1 || canCreate" ref="requestMenu" class="request-filter-menu" @keydown.esc="closeRequestMenu">
            <summary class="request-outline"><WorkspaceIcon name="filter" />{{ selectedTab === 'all' ? 'Lọc yêu cầu' : tabLabel }}</summary>
            <div class="request-tabs" role="group" aria-label="Lọc yêu cầu">
              <button v-for="tab in availableTabs" :key="tab.key" type="button" :aria-pressed="selectedTab === tab.key" @click="selectTab(tab.key)">
                {{ tab.label }}<span v-if="tab.count || tab.key === 'all'" class="request-tab-count">{{ tab.count }}</span>
              </button>
              <button v-if="canCreate" class="request-create" type="button" aria-haspopup="dialog" @click="showCreateRequest"><WorkspaceIcon name="plus" />Tạo yêu cầu mới</button>
            </div>
          </details>
          <UiButton variant="secondary" :loading="loading" :disabled="busy" @click="refreshAll"><WorkspaceIcon name="refresh" />Làm mới</UiButton>
        </div>
      </header>
      <p v-if="notice" class="request-notice" role="status">{{ notice }}</p>
      <p v-if="actionError && !pendingAction && !reschedule" class="form-error" role="alert">{{ actionError }}</p>

        <div class="request-feed">
          <section v-if="hasMarketplace && (selectedTab === 'all' || selectedTab === 'other')" aria-labelledby="market-requests-title">
            <h2 id="market-requests-title" class="visually-hidden">Lịch xem &amp; yêu cầu thuê</h2>
            <UiPageState v-if="market.state.loading && !market.state.result" kind="loading" heading-level="h3" />
            <UiPageState v-else-if="market.state.error" kind="error" heading-level="h3" :description="market.state.error"><UiButton @click="market.load()">Tải lại</UiButton></UiPageState>
            <p v-else-if="!market.state.result?.data.length" class="request-empty">Bạn chưa gửi lịch xem hoặc yêu cầu thuê phòng.</p>
            <article v-for="row in market.state.result?.data" :key="row.id" class="request-card market-request-card">
              <header>
                <span class="market-request-kind"><WorkspaceIcon :name="row.kind === 'viewing' ? 'calendar' : 'invoice'" />{{ row.kind === 'viewing' ? 'Lịch xem phòng' : 'Yêu cầu thuê' }} · {{ row.people }} người</span>
                <UiBadge :tone="marketStatusTone(row.status)">{{ requestLabels[row.status] ?? row.status }}</UiBadge>
              </header>
              <div class="market-request-title">
                <h3><WorkspaceIcon name="room" />{{ row.title }}<template v-if="row.room_number"> · <span class="market-room-number"><WorkspaceIcon name="home" />Phòng {{ row.room_number }}</span></template></h3>
                <p v-if="row.property_name || row.area">{{ [row.property_name, row.area].filter(Boolean).join(' · ') }}</p>
              </div>
              <div class="request-times">
                <div class="request-fact"><WorkspaceIcon name="calendar" /><div><span>{{ row.kind === 'viewing' ? 'Giờ bạn chọn' : 'Dự kiến nhận phòng' }}</span><strong>{{ formatAppointment(row.preferred_at) }}</strong></div></div>
                <div v-if="row.appointment_at" class="request-fact request-fact--time"><WorkspaceIcon name="clock" /><div><span>{{ appointmentLabel(row.status) }}</span><strong>{{ formatAppointment(row.appointment_at) }}</strong></div></div>
                <div v-if="marketMessage(row)" class="request-fact request-fact--note"><WorkspaceIcon name="check-circle" /><p>{{ marketMessage(row) }}</p></div>
              </div>
              <div v-if="openRequest(row.status) || row.status === 'viewed'" class="request-actions">
                <UiButton v-if="openRequest(row.status)" class="request-cancel" variant="secondary" :disabled="busy" @click="actionError = ''; pendingAction = { kind: 'market', id: row.id, title: row.kind === 'rent' ? 'Rút yêu cầu thuê?' : 'Hủy lịch xem phòng?' }">{{ row.kind === 'rent' ? 'Rút yêu cầu' : 'Hủy lịch xem' }}</UiButton>
                <UiButton v-if="row.kind === 'viewing' && openRequest(row.status)" variant="secondary" :disabled="busy" @click="openReschedule(row)"><WorkspaceIcon name="clock" />Đổi giờ hẹn</UiButton>
                <UiButton v-if="row.status === 'proposed'" :disabled="busy" @click="openAcceptProposal(row)">Đồng ý giờ mới</UiButton>
                <UiButton v-if="row.owner_phone" variant="secondary" @click="contact = row"><WorkspaceIcon name="phone" />Liên hệ chủ trọ</UiButton>
                <RouterLink v-if="row.status === 'viewed'" class="request-outline" :to="'/find-rooms/' + row.listing_id + '?request=rent'">Gửi yêu cầu thuê <WorkspaceIcon name="arrow-right" /></RouterLink>
              </div>
            </article>
            <OwnerPager v-if="market.state.result && market.state.result.meta.last_page > 1" :page="market.state.result.meta.current_page" :last-page="market.state.result.meta.last_page" :total="market.state.result.meta.total" :loading="market.state.loading" @change="market.load" />
          </section>
          <section v-if="hasMarketplace && (selectedTab === 'join' || (selectedTab === 'all' && (totalOf(joins.state) || joins.state.error)))" aria-labelledby="joins-title">
            <h2 id="joins-title">Yêu cầu tham gia khu trọ</h2>
            <UiPageState v-if="joins.state.loading && !joins.state.result" kind="loading" heading-level="h3" />
            <UiPageState v-else-if="joins.state.error" kind="error" heading-level="h3" :description="joins.state.error"><UiButton @click="joins.load()">Tải lại</UiButton></UiPageState>
            <p v-else-if="!joins.state.result?.data.length" class="request-empty">Bạn chưa gửi yêu cầu tham gia khu trọ.</p>
            <article v-for="row in joins.state.result?.data" :key="row.id" class="request-card">
              <header>
                <div><h3>Yêu cầu tham gia · {{ row.property_name }}</h3><p>Gửi lúc {{ formatDateTime(row.created_at) }}</p></div>
                <UiBadge :tone="row.status === 'pending' ? 'warning' : row.status === 'approved' && row.membership_status === 'approved' ? 'success' : 'neutral'">{{ row.status === 'approved' && row.membership_status === 'revoked' ? 'Đã thu hồi quyền' : joinLabels[row.status] }}</UiBadge>
              </header>
              <ol v-if="row.status === 'pending' || row.membership_status === 'approved'" class="join-progress">
                <li class="is-done"><span aria-hidden="true">✓</span>Đã gửi</li>
                <li :class="row.status === 'pending' ? 'is-current' : 'is-done'" :aria-current="row.status === 'pending' ? 'step' : undefined"><span aria-hidden="true">{{ row.status === 'pending' ? '…' : '✓' }}</span>Chủ trọ đang duyệt</li>
                <li :class="{ 'is-done': row.membership_status === 'approved' }" :aria-current="row.membership_status === 'approved' ? 'step' : undefined"><span aria-hidden="true">{{ row.membership_status === 'approved' ? '✓' : '' }}</span>Đã chấp nhận</li>
              </ol>
              <footer v-if="row.status === 'pending'">
                <p>{{ row.invitation_status === 'active' ? 'Đang đợi chủ trọ kiểm tra hồ sơ.' : 'Mã mời: ' + invitationLabels[row.invitation_status] + '. Bạn có thể nhập mã mới.' }}</p>
                <UiButton variant="ghost" :disabled="busy" @click="actionError = ''; pendingAction = { kind: 'join', id: row.id, title: 'Rút yêu cầu tham gia?' }">Rút yêu cầu</UiButton>
              </footer>
              <footer v-else-if="row.decided_at"><p>Cập nhật lúc {{ formatDateTime(row.decided_at) }}</p></footer>
            </article>
            <OwnerPager v-if="joins.state.result && joins.state.result.meta.last_page > 1" :page="joins.state.result.meta.current_page" :last-page="joins.state.result.meta.last_page" :total="joins.state.result.meta.total" :loading="joins.state.loading" @change="joins.load" />
          </section>

          <section v-if="auth.user?.role === 'tenant' && (selectedTab === 'repair' || (selectedTab === 'all' && (!hasMarketplace || totalOf(repairs.state) || repairs.state.error)))" aria-labelledby="repairs-title">
            <h2 id="repairs-title">Báo hỏng &amp; sửa chữa</h2>
            <UiPageState v-if="repairs.state.loading && !repairs.state.result" kind="loading" heading-level="h3" />
            <UiPageState v-else-if="repairs.state.error" kind="error" heading-level="h3" :description="repairs.state.error"><UiButton @click="repairs.load()">Tải lại</UiButton></UiPageState>
            <p v-else-if="!hasMaintenance" class="request-empty">Chọn khu trọ đang thuê để xem báo hỏng. <RouterLink v-if="hasMarketplace && workspace.to !== '/properties'" to="/properties">Chọn khu trọ</RouterLink></p>
            <p v-else-if="!repairs.state.result?.data.length" class="request-empty">Chưa có báo hỏng ở khu trọ đang chọn.</p>
            <article v-for="row in repairs.state.result?.data" :key="row.id" class="request-card">
              <header>
                <div><h3>Báo hỏng: {{ row.title }}</h3><p>Yêu cầu sửa chữa phòng {{ row.room.room_number }}</p><p>Gửi lúc {{ formatDateTime(row.submitted_at) }}</p></div>
                <UiBadge :tone="maintenanceStatusTone(row.status)">{{ maintenanceStatusLabel(row.status) }}</UiBadge>
              </header>
              <p class="request-description">{{ row.description }}</p>
              <div class="request-actions">
                <RouterLink class="request-outline" :to="'/tenant/maintenance/' + row.id">Xem chi tiết</RouterLink>
                <RouterLink v-if="hasMarketplace" class="request-outline" to="/tenant/workspace"><WorkspaceIcon name="person" />Liên hệ chủ trọ</RouterLink>
              </div>
            </article>
            <OwnerPager v-if="repairs.state.result && repairs.state.result.meta.last_page > 1" :page="repairs.state.result.meta.current_page" :last-page="repairs.state.result.meta.last_page" :total="repairs.state.result.meta.total" :loading="repairs.state.loading" @change="repairs.load" />
          </section>


        </div>
    </main>

    <UiDialog v-model:open="createOpen" title="Tạo yêu cầu mới">
      <div class="request-new-links">
        <PropertyInviteForm v-if="hasMarketplace" compact @joined="onJoined" />
        <RouterLink v-if="eligible" class="request-outline" to="/tenant/maintenance/new"><WorkspaceIcon name="repair" />Gửi báo hỏng</RouterLink>
        <RouterLink v-if="hasMarketplace" class="request-outline" to="/find-rooms"><WorkspaceIcon name="search" />Tìm phòng để đặt lịch hoặc gửi yêu cầu thuê</RouterLink>
      </div>
    </UiDialog>
    <UiDialog :open="Boolean(reschedule)" title="Đổi giờ hẹn" description="Giờ mới sẽ được gửi đến chủ trọ để xác nhận lại." @update:open="value => { if (!value && !busy) { reschedule = undefined; actionError = '' } }">
      <form v-if="reschedule" class="request-reschedule" @submit.prevent="updateRequest('market', reschedule.id, 'reschedule')">
        <label for="request-new-time">Giờ hẹn mới (giờ Việt Nam)</label>
        <input id="request-new-time" v-model="newTime" class="ui-input" type="datetime-local" :min="vietnamNow()" required :disabled="busy" />
        <p v-if="actionError" class="form-error" role="alert">{{ actionError }}</p>
        <UiButton type="submit" :loading="busy">Gửi giờ hẹn mới</UiButton>
      </form>
    </UiDialog>
    <UiDialog :open="Boolean(acceptProposal)" title="Xác nhận đổi giờ xem phòng" description="Lịch chỉ được xác nhận sau khi bạn bấm nút xác nhận bên dưới." @update:open="value => { if (!value && !busy) { acceptProposal = undefined; actionError = '' } }">
      <div v-if="acceptProposal" class="request-times">
        <div><span>Phòng xem</span><strong>{{ acceptProposal.room_number ? 'Phòng ' + acceptProposal.room_number : acceptProposal.title }}</strong></div>
        <div v-if="acceptProposal.appointment_at"><span>Giờ chủ trọ đề xuất</span><strong>{{ formatAppointment(acceptProposal.appointment_at) }}</strong></div>
      </div>
      <p v-if="actionError" class="form-error" role="alert">{{ actionError }}</p>
      <template #actions>
        <UiButton variant="secondary" :disabled="busy" @click="acceptProposal = undefined; actionError = ''">Quay lại</UiButton>
        <UiButton v-if="acceptProposal" :loading="busy" @click="confirmAcceptProposal">Xác nhận đồng ý giờ mới</UiButton>
      </template>
    </UiDialog>
    <UiDialog :open="Boolean(contact)" title="Liên hệ chủ trọ" @update:open="value => { if (!value) contact = undefined }">
      <div v-if="contact?.owner_phone" class="request-new-links">
        <strong>{{ contact.property_name }}</strong>
        <a class="request-outline" :href="'tel:' + contact.owner_phone.replace(/[^+\d]/g, '')"><WorkspaceIcon name="phone" />{{ contact.owner_phone }}</a>
      </div>
    </UiDialog>
    <UiDialog :open="Boolean(pendingAction)" :title="pendingAction?.title ?? 'Xác nhận yêu cầu'" @update:open="value => { if (!value && !busy) { pendingAction = undefined; actionError = '' } }">
      <p v-if="actionError" class="form-error" role="alert">{{ actionError }}</p>
      <template #actions>
        <UiButton variant="secondary" :disabled="busy" @click="pendingAction = undefined; actionError = ''">Quay lại</UiButton>
        <UiButton v-if="pendingAction" :loading="busy" @click="updateRequest(pendingAction.kind, pendingAction.id)">Xác nhận</UiButton>
      </template>
    </UiDialog>
  </div>
</template>

<style scoped src="./my-requests.css" />
