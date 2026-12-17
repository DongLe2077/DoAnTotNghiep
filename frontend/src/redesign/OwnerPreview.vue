<script setup lang="ts">
import { vCountUp, useDataMotionReplay } from '@/lib/data-motion'
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import UiDialog from '@/components/ui/UiDialog.vue'
import WorkspaceIcon from '@/components/ui/WorkspaceIcon.vue'
import OwnerCheckoutRequests from '@/components/owner/OwnerCheckoutRequests.vue'
import FinanceChart from './FinanceChart.vue'
import { localEventTime, useOwnerApi } from '@/composables/useOwnerApi'
import { useLiveRefresh } from '@/composables/useLiveRefresh'
import { formatDate, formatMoney } from '@/lib/format'
import { formatDateTime } from '@/lib/notifications'
import { toApiError } from '@/lib/api'
import { useAuthStore } from '@/stores/auth'
import type { Dashboard, OutstandingInvoice } from '@/types/reporting'
import type { OwnerRoomRequest } from '@/types/marketplace'
import type { OwnerJoinRequestPage } from '@/types/property-onboarding'
import type { MaintenanceRequest } from '@/types/maintenance'
import type { PageResult } from '@/types/owner'
import './owner-preview.css'

const workKinds = {
  visit: { label: 'Lịch xem phòng', icon: 'calendar' },
  invoice: { label: 'Hóa đơn', icon: 'invoice' },
  repair: { label: 'Báo hỏng', icon: 'repair' },
} as const
type WorkKind = keyof typeof workKinds
type WorkItem = {
  id: number; kind: WorkKind; title: string; context: string; date: string
  status: string; tone: string; details: [string, string][]; destination?: string; canProcess?: boolean
}
const workLimit = 4
const roomStatuses: Record<string, string> = {
  vacant: 'Phòng trống', occupied: 'Đang có người ở', maintenance: 'Đang bảo trì', pending_deletion: 'Chờ xóa',
}
const route = useRoute()
const auth = useAuthStore()
const { get, write } = useOwnerApi()
const { setMotionScope, replayDataMotion } = useDataMotionReplay()
const finance = computed(() => route.name === 'owner-finance-preview')
const property = computed(() => auth.user?.properties?.find(p => p.id === auth.user?.property_id)?.name ?? 'Khu trọ của bạn')
const currentMonth = localEventTime().slice(0, 7)
const today = ref(localEventTime().slice(0, 10))
const month = ref(currentMonth)
let reportedMonth = currentMonth
const report = ref<Dashboard>()
const upcoming = ref<OutstandingInvoice[]>([])
const overdue = ref<OutstandingInvoice[]>([])
const visits = ref<OwnerRoomRequest[]>([])
const rentalRequests = ref<PageResult<OwnerRoomRequest>>()
const joinRequests = ref<OwnerJoinRequestPage>()
const repairs = ref<MaintenanceRequest[]>([])
const loading = ref(true), errors = ref<string[]>([])
const item = ref<WorkItem>(), actionError = ref(''), notice = ref(''), busy = ref(false)
const action = ref<'detail' | 'remind'>('detail')
const filter = ref<WorkKind | ''>('')
const newestFirst = ref(false), showAllWork = ref(false)
const showAddWork = ref(false), showRoomMap = ref(false)
let sequence = 0
onBeforeUnmount(() => { sequence++ })

async function nearest(status: 'upcoming' | 'overdue', token: number) {
  // The existing API orders by billing period, so compare due dates across pages.
  const byDate = (a: OutstandingInvoice, b: OutstandingInvoice) =>
    (a.due_date ?? '').localeCompare(b.due_date ?? '') || a.id - b.id
  let result: OutstandingInvoice[] = []
  let page = 1
  do {
    const data = await get<PageResult<OutstandingInvoice>>('/receivables', { due_status: status, page, per_page: 100 })
    if (token !== sequence) return []
    result = [...result, ...data.data].filter(row => row.due_date).sort(byDate).slice(0, 3)
    if (page >= data.meta.last_page) return result
    page++
  } while (token === sequence)
  return []
}

async function load(background = false) {
  if (!background) {
    month.value ||= currentMonth
    reportedMonth = month.value
    loading.value = true
    errors.value = []
  }
  const token = ++sequence
  const showFinance = finance.value
  const tasks: Promise<void>[] = []
  const failed: string[] = []
  let accessLost = false
  function add<T>(promise: Promise<T>, set: (value: T) => void, label: string) {
    tasks.push(promise.then(value => { if (token === sequence) set(value) }).catch(error => {
      if (token !== sequence) return
      failed.push(label)
      if ([401, 403, 409].includes(toApiError(error).status)) accessLost = true
    }))
  }
  add(get<{data: Dashboard}>('/dashboard', { month: showFinance ? reportedMonth : currentMonth }), value => {
    const replay = showFinance && !background && report.value !== undefined
    report.value = value.data
    if (replay) void replayDataMotion()
  }, 'Báo cáo')
  add(nearest('upcoming', token), value => { upcoming.value = value }, 'Khoản sắp đến hạn')
  if (!showFinance) {
    add(nearest('overdue', token), value => { overdue.value = value }, 'Khoản quá hạn')
    if (auth.user?.property_id) {
      add(get<PageResult<OwnerRoomRequest>>('/marketplace/requests', {kind:'viewing',status:'pending'}), value => { visits.value = value.data }, 'Lịch xem')
      add(get<PageResult<OwnerRoomRequest>>('/marketplace/requests', { kind: 'rent', status: 'new' }), value => { rentalRequests.value = value }, 'Yêu cầu thuê mới')
      add(get<OwnerJoinRequestPage>('/join-requests', { status: 'pending' }), value => { joinRequests.value = value }, 'Tài khoản chờ duyệt')
    }
    add(get<PageResult<MaintenanceRequest>>('/maintenance-requests', {status:'submitted',per_page:3}), value => { repairs.value = value.data }, 'Báo hỏng')
  }
  await Promise.all(tasks)
  if (token === sequence) {
    if (accessLost) clearData()
    errors.value = [...new Set(!background || accessLost ? failed : errors.value.filter(label => failed.includes(label)))]
    loading.value = false
    today.value = localEventTime().slice(0, 10)
  }
}

function clearData() {
  report.value = undefined
  upcoming.value = []; overdue.value = []; visits.value = []; repairs.value = []
  rentalRequests.value = undefined
  joinRequests.value = undefined
  item.value = undefined
}

watch([() => route.name, () => auth.user?.id, () => auth.user?.property_id], () => {
  clearData()
  notice.value = ''
  void load()
}, {immediate:true})
useLiveRefresh('property', () => !busy.value && !loading.value ? load(true) : false)

const due = (row: OutstandingInvoice) => row.due_date ? formatDate(row.due_date) : 'Chưa có hạn'
const work = computed<WorkItem[]>(() => {
  const visitItems: WorkItem[] = visits.value.slice(0, 3).map(row => ({
    id: row.id, kind: 'visit', title: row.title, context: row.contact_name + ' · ' + formatDateTime(row.preferred_at),
    date: row.preferred_at, status: 'Chờ xác nhận', tone: 'info',
    details: [['Khách', row.contact_name], ['Giờ khách chọn', formatDateTime(row.preferred_at)]],
  }))
  const invoiceItems: WorkItem[] = [...overdue.value, ...upcoming.value.filter(row => row.due_date === today.value)].slice(0, 3).map(row => ({
    id: row.id, kind: 'invoice', title: 'Hóa đơn phòng ' + row.room.room_number,
    context: 'Còn phải thu ' + formatMoney(row.outstanding_amount) + ' · Hạn: ' + (row.due_date === today.value ? 'Hôm nay' : due(row)),
    date: row.due_date ?? '', status: row.due_status === 'overdue' ? 'Quá hạn' : 'Đến hạn hôm nay',
    tone: row.due_status === 'overdue' ? 'danger' : 'warning',
    details: [['Hạn thanh toán', due(row)], ['Còn phải thu', formatMoney(row.outstanding_amount)]],
    destination: '/owner/invoices/' + row.id,
  }))
  const repairItems: WorkItem[] = repairs.value.slice(0, 3).map(row => ({
    id: row.id, kind: 'repair', title: row.title, context: 'Phòng ' + row.room.room_number + ' · ' + formatDateTime(row.submitted_at),
    date: row.submitted_at, status: 'Chờ tiếp nhận', tone: 'warning', canProcess: row.can_process,
    details: [['Phòng', row.room.room_number], ['Gửi lúc', formatDateTime(row.submitted_at)]],
    destination: '/owner/maintenance/' + row.id,
  }))
  return [visitItems, invoiceItems, repairItems].flatMap((_, index) => [visitItems[index],invoiceItems[index],repairItems[index]])
    .filter((entry): entry is WorkItem => entry !== undefined)
})

const filteredWork = computed(() => {
  const items = work.value.filter(row => !filter.value || row.kind === filter.value)
  return newestFirst.value ? items.sort((a, b) => b.date.localeCompare(a.date)) : items
})
const visibleWork = computed(() => showAllWork.value ? filteredWork.value : filteredWork.value.slice(0, workLimit))

function roomShare(count: number) {
  const total = report.value?.rooms.total_count ?? 0
  return total > 0 ? 100 * count / total : 0
}

function open(row: WorkItem, intent: typeof action.value = 'detail') {
  actionError.value = ''
  item.value = row
  action.value = intent
}
async function confirmVisit() {
  const row = item.value
  if (row?.kind !== 'visit' || busy.value) return
  busy.value = true
  actionError.value = ''
  try {
    await write('put', '/marketplace/requests/' + row.id, { action:'confirm' })
    item.value = undefined
    notice.value = 'Đã xác nhận giờ xem phòng.'
    await load(true)
  } catch (error) {
    actionError.value = toApiError(error).message
  } finally { busy.value = false }
}

async function remindInvoice() {
  const row = item.value
  if (row?.kind !== 'invoice' || busy.value) return
  busy.value = true
  actionError.value = ''
  try {
    const result = await write<{ message: string }>('post', '/invoices/' + row.id + '/reminder')
    notice.value = result.message
    item.value = undefined
  } catch (error) {
    actionError.value = toApiError(error).message
  } finally { busy.value = false }
}
</script>

<template>
  <section :ref="setMotionScope" :data-chart-motion="finance ? 'on' : undefined" :class="finance ? 'owner-finance-page' : 'owner-work-page'" :aria-label="finance ? 'Tổng quan tài chính' : 'Không gian công việc chủ trọ'">
      <div :key="route.name?.toString()" :aria-busy="loading">
        <header class="rb7-intro"><div>
          <p v-if="!finance" class="rb7-property"><RouterLink v-if="auth.user?.properties" class="record-link" to="/properties"><WorkspaceIcon name="room" />{{ property }}</RouterLink><template v-else>{{ property }}</template></p>
          <h1><WorkspaceIcon :name="finance ? 'wallet' : 'check-circle'" />{{ finance ? 'Tài chính' : 'Việc cần làm' }}</h1>
          <p>{{ finance ? 'Theo dõi tiền đã thu, tiền đã chi và số còn phải thu.' : 'Yêu cầu của người thuê, lịch hẹn, khoản cần thu và báo hỏng.' }}</p>
        </div>
        <label v-if="finance" class="rb7-filter">Tháng báo cáo<input v-model="month" type="month" lang="vi" @change="load()" /><small v-if="month" class="date-local-caption" aria-hidden="true">Tháng {{ month.split('-').reverse().join('/') }}</small></label>
        <div v-else class="work-intro-actions">
          <time class="work-date" :datetime="today"><WorkspaceIcon name="calendar" />{{ formatDate(today) }}</time>
          <button class="work-button work-button--primary" type="button" aria-haspopup="dialog" @click="showAddWork = true">Thêm công việc <WorkspaceIcon name="plus" /></button>
        </div></header>
        <p v-if="notice" role="status" class="rb7-status">{{ notice }}</p>
        <div v-if="errors.length" class="rb7-message" role="alert">Chưa tải được {{ errors.join(', ').toLocaleLowerCase('vi-VN') }}. <button type="button" class="rb7-action" @click="load()">Tải lại</button></div>
        <p v-if="loading && !report" role="status">Đang tải dữ liệu…</p>

        <template v-if="finance">
          <nav class="finance-shortcuts" aria-label="Nghiệp vụ tài chính">
            <RouterLink class="finance-shortcut finance-shortcut--primary" to="/owner/invoices/new"><WorkspaceIcon name="plus" />Lập hóa đơn</RouterLink>
            <RouterLink class="finance-shortcut" to="/owner/invoices"><WorkspaceIcon name="invoice" />Hóa đơn</RouterLink>
            <RouterLink class="finance-shortcut" to="/owner/payments"><WorkspaceIcon name="receipt" />Lịch sử thu tiền</RouterLink>
            <RouterLink class="finance-shortcut" to="/owner/cash"><WorkspaceIcon name="wallet" />Thu chi</RouterLink>
            <RouterLink class="finance-shortcut" to="/owner/receivables"><WorkspaceIcon name="clock" />Công nợ</RouterLink>
          </nav>
          <template v-if="report">
            <div class="rb7-metrics">
              <div class="rb7-panel finance-metric finance-metric--income"><span><WorkspaceIcon name="wallet" />Thực thu trong kỳ</span><b v-count-up="formatMoney(report.cash_flow.total_income)">{{ formatMoney(report.cash_flow.total_income) }}</b><small>Tháng {{ report.month.split('-').reverse().join('/') }}</small></div>
              <div class="rb7-panel finance-metric finance-metric--expense"><span><WorkspaceIcon name="receipt" />Thực chi trong kỳ</span><b v-count-up="formatMoney(report.cash_flow.expense_total)">{{ formatMoney(report.cash_flow.expense_total) }}</b><small>Tháng {{ report.month.split('-').reverse().join('/') }}</small></div>
              <div class="rb7-panel finance-metric finance-metric--debt"><span><WorkspaceIcon name="clock" />Còn phải thu mọi kỳ</span><b v-count-up="formatMoney(report.receivables.outstanding_amount)">{{ formatMoney(report.receivables.outstanding_amount) }}</b><RouterLink class="finance-metric-link" to="/owner/receivables">Xem công nợ <WorkspaceIcon name="arrow-right" /></RouterLink></div>
            </div>
            <FinanceChart :month="report.month" :periods="report.monthly_series" />
          </template>
          <section class="rb7-panel rb7-collect">
            <header><h2>Khoản cần thu gần nhất</h2><RouterLink class="record-link" to="/owner/receivables">Xem công nợ</RouterLink></header>
            <ul v-if="upcoming.length"><li v-for="row in upcoming" :key="row.id">
              <RouterLink class="rb7-invoice-row" :to="'/owner/invoices/'+row.id"><span><b>Phòng {{ row.room.room_number }}</b><small>Hạn {{ due(row) }}</small></span><strong>{{ formatMoney(row.outstanding_amount) }}</strong></RouterLink>
            </li></ul>
            <p v-else-if="!loading && !errors.includes('Khoản sắp đến hạn')">Chưa có khoản sắp đến hạn.</p>
          </section>
        </template>
        <div v-else class="rb7-work">
          <section class="rb7-panel rb7-list" aria-labelledby="rb7-queue">
            <header>
              <h2 id="rb7-queue">Cần xử lý</h2>
              <div class="work-queue-tools">
                <span aria-live="polite">{{ loading && !work.length ? 'Đang tải…' : visibleWork.length + ' việc đang hiển thị' }}</span>
                <details class="work-queue-filter">
                  <summary class="work-button work-button--icon" :class="{ 'work-button--selected': filter }" aria-label="Lọc theo loại công việc" title="Lọc theo loại công việc"><WorkspaceIcon name="filter" /></summary>
                  <fieldset>
                    <legend>Loại công việc</legend>
                    <label><input v-model="filter" type="radio" name="work-kind" value="" />Tất cả</label>
                    <label v-for="(kind, key) in workKinds" :key="key"><input v-model="filter" type="radio" name="work-kind" :value="key" />{{ kind.label }}</label>
                  </fieldset>
                </details>
                <button class="work-button work-button--icon" type="button" :aria-pressed="newestFirst" aria-label="Xếp theo ngày gần đây nhất" title="Xếp theo ngày gần đây nhất" @click="newestFirst = !newestFirst"><WorkspaceIcon name="sort" /></button>
              </div>
            </header>
            <ul v-if="visibleWork.length" class="work-queue">
              <li v-for="row in visibleWork" :key="row.kind + '-' + row.id" class="work-row">
                <button class="work-row-main" type="button" @click="open(row)">
                  <span class="rb7-task-icon" :class="'is-' + row.kind"><WorkspaceIcon :name="workKinds[row.kind].icon" /></span>
                  <span class="work-row-text"><strong>{{ row.title }}</strong><small>{{ row.context }}</small></span>
                </button>
                <div class="work-row-actions">
                  <span class="rb7-pill work-status" :class="'work-status--' + row.tone">{{ row.status }}</span>
                  <button v-if="row.kind === 'invoice'" class="work-button" type="button" @click="open(row, 'remind')"><WorkspaceIcon name="mail" />Gửi nhắc nhở</button>
                  <RouterLink v-else-if="row.canProcess && row.destination" class="work-button" :to="row.destination"><WorkspaceIcon name="repair" />Xử lý báo hỏng</RouterLink>
                  <button class="work-row-more" type="button" :aria-label="'Xem chi tiết: ' + row.title" @click="open(row)"><WorkspaceIcon name="chevron-right" /></button>
                </div>
              </li>
            </ul>
            <p v-else-if="!loading && !errors.length" class="rb7-empty">{{ filter ? 'Không có việc nào thuộc loại đã chọn.' : 'Chưa có lịch xem, khoản cần thu hoặc báo hỏng cần xử lý.' }}</p>
            <div v-if="filteredWork.length > workLimit" class="work-queue-footer">
              <button class="work-button" type="button" @click="showAllWork = !showAllWork">{{ showAllWork ? 'Thu gọn' : 'Xem thêm công việc' }}</button>
            </div>
            <template v-if="auth.user?.property_id">
              <section class="rb7-request-group" aria-labelledby="rb7-rent-requests">
                <header>
                  <h3 id="rb7-rent-requests">Yêu cầu thuê mới<span v-if="rentalRequests"> ({{ rentalRequests.meta.total }})</span></h3>
                  <RouterLink class="record-link" :to="{ path: '/owner/marketplace/requests', query: { kind: 'rent', status: 'new' } }">Xem danh sách</RouterLink>
                </header>
                <RouterLink v-for="row in rentalRequests?.data.slice(0, 3)" :key="row.id" class="rb7-task rb7-request-link"
                  :to="{ path: '/owner/marketplace/requests', query: { kind: 'rent', request_id: row.id } }">
                  <span class="rb7-task-icon is-visit" aria-hidden="true">⌂</span>
                  <span><b>{{ row.title }}</b><small>{{ row.contact_name }}<template v-if="row.room_number"> · Phòng {{ row.room_number }}</template> · {{ row.people }} người · Gửi lúc {{ formatDateTime(row.created_at) }}</small></span>
                  <span class="rb7-arrow" aria-hidden="true">›</span>
                </RouterLink>
                <p v-if="rentalRequests?.meta.total === 0" class="rb7-empty">Chưa có yêu cầu thuê mới.</p>
              </section>
              <section class="rb7-request-group" aria-labelledby="rb7-join-requests">
                <header>
                  <h3 id="rb7-join-requests">Tài khoản chờ duyệt<span v-if="joinRequests"> ({{ joinRequests.pending_count }})</span></h3>
                  <RouterLink class="record-link" to="/owner/members">Xem danh sách</RouterLink>
                </header>
                <RouterLink v-for="row in joinRequests?.data.slice(0, 3)" :key="row.id" class="rb7-task rb7-request-link"
                  :to="{ path: '/owner/members', query: { request_id: row.id } }">
                  <span class="rb7-task-icon is-visit" aria-hidden="true">♙</span>
                  <span><b>{{ row.full_name || row.username }}</b><small>{{ row.contact_phone || row.username }} · {{ formatDateTime(row.created_at) }}</small></span>
                  <span class="rb7-arrow" aria-hidden="true">›</span>
                </RouterLink>
                <p v-if="joinRequests?.pending_count === 0" class="rb7-empty">Chưa có tài khoản chờ duyệt.</p>
              </section>
            </template>
          </section>
          <aside v-if="report" class="rb7-rooms work-rooms" aria-labelledby="rb7-rooms">
            <header>
              <h2 id="rb7-rooms">Tình trạng phòng</h2>
              <span class="work-rooms-ring" :style="{ '--rooms-filled': roomShare(report.rooms.occupied_count) + '%' }" aria-hidden="true" />
            </header>
            <p class="rb7-big">{{ report.rooms.vacant_count }}</p><p>phòng trống</p>
            <dl>
              <div class="work-rooms-count">
                <dt><WorkspaceIcon name="people" />Đang có người ở</dt><dd>{{ report.rooms.occupied_count }} phòng</dd>
                <dd class="work-rooms-progress" aria-hidden="true"><span :style="{ width: roomShare(report.rooms.occupied_count) + '%' }" /></dd>
              </div>
              <div class="work-rooms-count">
                <dt><WorkspaceIcon name="warning" />Đang bảo trì</dt><dd>{{ report.rooms.maintenance_count }} phòng</dd>
                <dd class="work-rooms-progress work-rooms-progress--maintenance" aria-hidden="true"><span :style="{ width: roomShare(report.rooms.maintenance_count) + '%' }" /></dd>
              </div>
              <div class="work-rooms-total"><dt><WorkspaceIcon name="room" />Tổng số phòng</dt><dd>{{ report.rooms.total_count }} phòng</dd></div>
            </dl>
            <button v-if="report.room_details" class="work-button work-rooms-link" type="button" aria-haspopup="dialog" @click="showRoomMap = true">Xem sơ đồ phòng <WorkspaceIcon name="arrow-right" /></button>
            <RouterLink v-else class="work-button work-rooms-link" to="/owner/rooms">Xem danh sách phòng <WorkspaceIcon name="arrow-right" /></RouterLink>
          </aside>
        </div>
        <OwnerCheckoutRequests v-if="!finance" />
      </div>
    <UiDialog v-if="!finance" v-model:open="showAddWork" title="Thêm công việc">
      <div class="work-add-links">
        <RouterLink class="work-button" to="/owner/invoices/new"><WorkspaceIcon name="invoice" />Lập hóa đơn</RouterLink>
        <RouterLink class="work-button" to="/owner/announcements/new"><WorkspaceIcon name="mail" />Soạn thông báo</RouterLink>
        <RouterLink v-if="auth.user?.property_id" class="work-button" to="/owner/marketplace/requests"><WorkspaceIcon name="calendar" />Quản lý lịch xem và yêu cầu thuê</RouterLink>
      </div>
    </UiDialog>
    <UiDialog v-if="!finance" v-model:open="showRoomMap" title="Sơ đồ phòng">
      <ul v-if="report?.room_details?.length" class="work-room-map">
        <li v-for="room in report.room_details" :key="room.room_id" :data-status="room.status">
          <strong>{{ room.room_number }}</strong>
          <span>{{ roomStatuses[room.status] ?? room.status }}</span>
          <small>{{ room.resident_count }} / {{ room.capacity }} người</small>
        </li>
      </ul>
      <p v-else>Chưa có phòng trong khu trọ này.</p>
      <template #actions><RouterLink class="work-button" to="/owner/rooms">Mở quản lý phòng <WorkspaceIcon name="arrow-right" /></RouterLink></template>
    </UiDialog>
    <UiDialog class="rb7-drawer" :open="Boolean(item)" :title="action === 'remind' ? 'Nhắc người thuê thanh toán?' : item?.title ?? 'Chi tiết việc'"
      :description="action === 'remind' ? 'Gửi thông báo trong ứng dụng cho người có quyền xem hóa đơn. Mỗi người nhận chỉ được nhắc một lần mỗi ngày cho cùng hóa đơn.' : undefined"
      @update:open="value => { if (!value && !busy) item = undefined }">
      <p v-if="item && action === 'remind'">{{ item.title }}</p>
      <dl v-if="item"><div v-for="([label,value]) in item.details" :key="label"><dt>{{ label }}</dt><dd>{{ value }}</dd></div></dl>
      <p v-if="actionError" role="alert" class="rb7-message">{{ actionError }}</p>
      <template #actions>
        <template v-if="action === 'remind'">
          <button class="work-button" type="button" :disabled="busy" @click="item = undefined">Để sau</button>
          <button class="work-button work-button--primary" type="button" :disabled="busy" @click="remindInvoice">{{ busy ? 'Đang gửi…' : 'Gửi nhắc thanh toán' }}</button>
        </template>
        <button v-else-if="item?.kind === 'visit'" class="rb7-primary" type="button" :disabled="busy" @click="confirmVisit">{{ busy ? 'Đang xác nhận…' : 'Xác nhận giờ xem' }}</button>
        <RouterLink v-else-if="item?.destination" class="rb7-primary" :to="item.destination">Mở chi tiết</RouterLink>
      </template>
    </UiDialog>
  </section>
</template>

<style scoped>
.rb7-request-group { border-top: 1px solid var(--rb7-line); }
.rb7-request-group > header { display: flex; flex-wrap: wrap; align-items: baseline; justify-content: space-between; gap: 8px; padding: 16px 24px; }
.rb7-request-group h3 { margin: 0; font-size: 16px; }
.rb7-request-group .rb7-request-link { grid-template-columns: 40px minmax(0, 1fr) 12px; color: inherit; text-decoration: none; }
.rb7-request-group .rb7-empty { margin: 0; padding: 0 24px 16px; }
@media (max-width: 800px) {
  .rb7-request-group > header { padding-inline: 16px; }
  .rb7-request-group .rb7-empty { padding-inline: 16px; }
  .rb7-request-group .rb7-request-link { grid-template-columns: 35px minmax(0, 1fr) 12px; }
  .rb7-request-group :is(.rb7-task-icon, .rb7-arrow) { grid-row: 1; }
}
</style>
<style scoped src="./owner-work.css" />
