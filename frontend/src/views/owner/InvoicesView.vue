<script setup lang="ts">
import { onBeforeUnmount, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import InvoicePaymentDialog from '@/components/billing/InvoicePaymentDialog.vue'
import OwnerPager from '@/components/owner/OwnerPager.vue'
import RemotePicker from '@/components/owner/RemotePicker.vue'
import UiBadge from '@/components/ui/UiBadge.vue'
import UiButton from '@/components/ui/UiButton.vue'
import UiNotice from '@/components/ui/UiNotice.vue'
import UiPageState from '@/components/ui/UiPageState.vue'
import WorkspaceIcon from '@/components/ui/WorkspaceIcon.vue'
import { useLiveRefresh } from '@/composables/useLiveRefresh'
import { useOwnerApi, useOwnerList } from '@/composables/useOwnerApi'
import { paymentStatusLabel, positiveMoney } from '@/lib/billing'
import { formatMoney } from '@/lib/format'
import { dueDateText, dueStatusLabel } from '@/lib/invoice-controls'
import { formatDateTime } from '@/lib/notifications'
import type { Invoice, InvoiceSummary } from '@/types/billing'
import './invoice-register.css'

const route = useRoute(), router = useRouter(), api = useOwnerApi()
const month = ref(''), status = ref(''), search = ref(''), dueStatus = ref('')
const rooms = ref<number[]>([]), groups = ref<number[]>([]), occupancyId = ref<number | null>(null)
const pickerOpen = ref(false), collectMode = ref(false)
const summary = ref<InvoiceSummary | null>(null), summaryError = ref(false), summaryLoading = ref(false)
const collecting = ref<Invoice | null>(null), success = ref('')
const { items, loading, loadError, page, lastPage, total, load, refresh } = useOwnerList<Invoice>('/invoices')
const buckets = [
  { key: 'paid', label: 'Đã thu đủ', tone: 'success' },
  { key: 'open', label: 'Chưa thu đủ', tone: 'warning' },
  { key: 'overdue', label: 'Quá hạn', tone: 'danger' },
] as const
let summaryRequest = 0
let appliedFilters: Record<string, string> = {}

function positiveId(value: unknown) {
  if (typeof value !== 'string' || !/^[1-9]\d*$/.test(value)) return null
  const id = Number(value)
  return Number.isSafeInteger(id) ? id : null
}

function filters() {
  const values = {
    q: search.value.trim(), billing_month: month.value, payment_status: status.value,
    due_status: dueStatus.value, room_id: rooms.value[0], rental_group_id: groups.value[0],
    occupancy_id: occupancyId.value, collectible: collectMode.value ? '1' : '',
  }
  return Object.fromEntries(Object.entries(values).filter(([, value]) => value).map(([key, value]) => [key, String(value)]))
}

async function loadSummary(params = appliedFilters) {
  const current = ++summaryRequest
  summaryError.value = false
  summaryLoading.value = true
  try {
    const result = await api.get<{ data: InvoiceSummary }>('/invoices/summary', params)
    if (current === summaryRequest) summary.value = result.data
  } catch {
    if (current === summaryRequest) summaryError.value = true
  } finally {
    if (current === summaryRequest) summaryLoading.value = false
  }
}

function applyFilters() {
  appliedFilters = filters()
  summary.value = null
  void load(1, appliedFilters)
  void loadSummary()
}

function filter() {
  const next = router.resolve({ path: route.path, query: filters() })
  if (next.fullPath === route.fullPath) applyFilters()
  else void router.replace(next.fullPath)
}

function clearStay() {
  occupancyId.value = null
  filter()
}

const canCollect = (invoice: Invoice) => ['unpaid', 'partially_paid'].includes(invoice.payment_status) && positiveMoney(invoice.outstanding_amount)
const isOverdue = (invoice: Invoice) => canCollect(invoice) && invoice.due_status === 'overdue'

function tone(invoice: Invoice) {
  if (invoice.payment_status === 'paid') return 'success'
  if (isOverdue(invoice) || invoice.payment_status === 'inconsistent') return 'danger'
  return canCollect(invoice) ? 'warning' : 'neutral'
}

function amount(invoice: Invoice) {
  if (invoice.payment_status === 'paid') return invoice.paid_amount
  return canCollect(invoice) ? invoice.outstanding_amount : invoice.total_amount
}

function saved(invoice: Invoice, payment: { receipt_number: string }, replayed: boolean) {
  collecting.value = null
  success.value = replayed
    ? `Phiếu thu ${payment.receipt_number} đã được ghi nhận trước đó.`
    : `Đã ghi nhận phiếu thu ${payment.receipt_number} cho hóa đơn ${invoice.invoice_number}.`
  void load()
  void loadSummary()
}

watch(() => route.query, query => {
  dueStatus.value = typeof query.due_status === 'string' && ['overdue', 'upcoming', 'not_set'].includes(query.due_status) ? query.due_status : ''
  month.value = typeof query.billing_month === 'string' && /^\d{4}-(0[1-9]|1[0-2])$/.test(query.billing_month) ? query.billing_month : ''
  status.value = typeof query.payment_status === 'string' && ['unpaid', 'partially_paid', 'paid', 'inconsistent', 'cancelled'].includes(query.payment_status) ? query.payment_status : ''
  search.value = typeof query.q === 'string' ? query.q.slice(0, 100) : ''
  const room = positiveId(query.room_id), group = positiveId(query.rental_group_id)
  rooms.value = room ? [room] : []
  groups.value = group ? [group] : []
  occupancyId.value = positiveId(query.occupancy_id)
  collectMode.value = query.collectible === '1'
  applyFilters()
}, { immediate: true })

useLiveRefresh('property', () => {
  if (loading.value || summaryLoading.value || collecting.value) return false
  void loadSummary()
  return refresh()
})
onBeforeUnmount(() => { summaryRequest++ })
</script>

<template>
  <section class="management-page invoice-register">
    <header class="management-header billing-heading">
      <div>
        <h1><WorkspaceIcon name="invoice" />Hóa đơn</h1>
        <p>Quản lý hóa đơn tiền phòng, điện nước và trạng thái thanh toán hằng tháng.</p>
      </div>
      <div class="button-row">
        <RouterLink class="billing-action" to="/owner/payments"><WorkspaceIcon name="receipt" />Lịch sử thu tiền</RouterLink>
        <RouterLink class="rb7-action" to="/owner/invoices/new"><WorkspaceIcon name="plus" />Lập hóa đơn</RouterLink>
      </div>
    </header>

    <UiNotice v-if="success" tone="success">{{ success }}</UiNotice>
    <div v-if="collectMode || occupancyId" class="billing-context">
      <span v-if="collectMode">Chọn hóa đơn còn nợ để lập phiếu thu. <RouterLink :to="{ path: '/owner/invoices', query: { ...route.query, collectible: undefined } }">Xem tất cả hóa đơn</RouterLink></span>
      <span v-if="occupancyId">Đang lọc theo đợt thuê. <UiButton variant="ghost" @click="clearStay">Bỏ lọc đợt thuê</UiButton></span>
    </div>

    <div class="invoice-tools">
      <form class="billing-panel invoice-filters" @submit.prevent="filter">
        <label>Tháng hóa đơn<input v-model="month" type="month" lang="vi" class="ui-input" /><small v-if="month" class="date-local-caption" aria-hidden="true">Tháng {{ month.split('-').reverse().join('/') }}</small></label>
        <label>Trạng thái thanh toán
          <select v-model="status" class="ui-select">
            <option value="">Tất cả</option><option value="unpaid">Chưa thu</option><option value="partially_paid">Thu một phần</option>
            <option value="paid">Đã thu đủ</option><option value="cancelled">Đã hủy</option><option value="inconsistent">Cần kiểm tra</option>
          </select>
        </label>
        <div class="invoice-search-row">
          <label class="billing-search">
            <WorkspaceIcon name="search" />
            <input v-model="search" class="ui-input" type="search" maxlength="100" placeholder="Tìm kiếm hóa đơn…" aria-label="Tìm mã hóa đơn, phòng, nhóm hoặc người thuê" />
          </label>
          <UiButton variant="ghost" :aria-expanded="pickerOpen" aria-controls="invoice-extra-filters" @click="pickerOpen = !pickerOpen">
            <WorkspaceIcon name="plus" />Bộ lọc thêm<span v-if="route.query.due_status || route.query.room_id || route.query.rental_group_id" aria-label="Đang áp dụng">•</span>
          </UiButton>
          <UiButton type="submit" :loading="loading"><WorkspaceIcon name="settings" />Lọc hóa đơn</UiButton>
        </div>
        <div v-if="pickerOpen" id="invoice-extra-filters" class="billing-extra-filters">
          <label>Hạn thanh toán<select v-model="dueStatus" class="ui-select"><option value="">Tất cả</option><option value="overdue">Quá hạn</option><option value="upcoming">Chưa quá hạn</option><option value="not_set">Chưa đặt hạn</option></select></label>
          <RemotePicker v-model="rooms" label="Phòng" path="/rooms" label-key="room_number" />
          <RemotePicker v-model="groups" label="Nhóm thuê" path="/rental-groups" label-key="group_code" />
        </div>
      </form>

      <section class="billing-panel invoice-summary" aria-label="Tổng hợp theo bộ lọc hóa đơn" :aria-busy="summaryLoading">
        <h2>Tổng hợp theo bộ lọc</h2>
        <p v-if="summaryError" class="billing-context" role="status">Chưa tải được tổng hợp. <UiButton variant="ghost" @click="loadSummary()">Thử lại</UiButton></p>
        <dl v-else>
          <div v-for="bucket in buckets" :key="bucket.key" :class="'billing-tone-' + bucket.tone">
            <dt><UiBadge :tone="bucket.tone">{{ bucket.label }}<template v-if="summary">: {{ summary[bucket.key].count }} hóa đơn</template></UiBadge></dt>
            <dd>{{ summary ? formatMoney(summary[bucket.key].amount) : '—' }}</dd>
          </div>
        </dl>
      </section>
    </div>

    <UiPageState v-if="loading" kind="loading" skeleton="cards" />
    <UiPageState v-else-if="loadError" kind="error" :description="loadError"><UiButton @click="load()">Tải lại</UiButton></UiPageState>
    <UiPageState v-else-if="!items.length" title="Chưa có hóa đơn phù hợp" description="Thử đổi bộ lọc hoặc lập hóa đơn cho kỳ đã kết thúc." />
    <div v-else class="invoice-rows ledger-register">
      <div class="operations-list-heading"><h2>Danh sách hóa đơn</h2><span>{{ total }} hóa đơn theo bộ lọc</span></div>
      <article v-for="invoice in items" :key="invoice.id" class="billing-panel invoice-row">
        <div class="invoice-row-details">
          <h2><RouterLink class="invoice-title-link" :to="`/owner/invoices/${invoice.id}`">Phòng {{ invoice.room.room_number }}</RouterLink></h2>
          <p class="invoice-reference">{{ invoice.invoice_number }}</p>
          <p>{{ invoice.recipient_name ? 'Khách thuê: ' + invoice.recipient_name : 'Nhóm ' + invoice.group.group_code }} · Kỳ {{ invoice.billing_month.split('-').reverse().join('/') }}</p>
          <p>Hạn thanh toán: {{ dueDateText(invoice.due_date) }}<span v-if="invoice.latest_paid_at && invoice.payment_status === 'paid'"> · Đã thanh toán: {{ formatDateTime(invoice.latest_paid_at) }}</span></p>
        </div>
        <div class="invoice-row-amount" :class="'billing-tone-' + tone(invoice)">
          <div class="invoice-amount-stack"><span>{{ invoice.payment_status === 'paid' ? 'Đã thu' : canCollect(invoice) ? 'Còn phải thu' : 'Tổng hóa đơn' }}</span><strong>{{ formatMoney(amount(invoice)) }}</strong></div>
          <UiBadge :tone="tone(invoice)">{{ isOverdue(invoice) ? dueStatusLabel(invoice) : paymentStatusLabel(invoice.payment_status) }}</UiBadge>
        </div>
        <footer>
          <UiButton v-if="canCollect(invoice)" :aria-label="`Thu tiền hóa đơn ${invoice.invoice_number}`" @click="collecting = invoice">Thu tiền</UiButton>
          <RouterLink class="billing-action" :to="`/owner/invoices/${invoice.id}`" :aria-label="`Xem hóa đơn ${invoice.invoice_number}`">Xem hóa đơn</RouterLink>
          <RouterLink v-if="invoice.payment_status === 'paid'" class="billing-action" :to="{ path: '/owner/payments', query: { invoice_id: invoice.id } }">Xem phiếu thu</RouterLink>
        </footer>
      </article>
    </div>
    <OwnerPager v-if="!loadError && total" :page="page" :last-page="lastPage" :total="total" :loading="loading" @change="load($event)" />
    <InvoicePaymentDialog v-if="collecting" :invoice="collecting" @close="collecting = null" @paid="saved" />
  </section>
</template>
