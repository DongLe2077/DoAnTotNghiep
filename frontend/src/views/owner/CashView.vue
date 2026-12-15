<script setup lang="ts">
import { computed, onBeforeUnmount, reactive, ref } from 'vue'
import { useRoute } from 'vue-router'
import UiButton from '@/components/ui/UiButton.vue'
import UiBadge from '@/components/ui/UiBadge.vue'
import UiNotice from '@/components/ui/UiNotice.vue'
import UiPageState from '@/components/ui/UiPageState.vue'
import WorkspaceIcon from '@/components/ui/WorkspaceIcon.vue'
import OwnerPager from '@/components/owner/OwnerPager.vue'
import CashCreateDialog from '@/components/cash/CashCreateDialog.vue'
import CashDetailDialog from '@/components/cash/CashDetailDialog.vue'
import { eventPayload, localEventTime, useOwnerApi } from '@/composables/useOwnerApi'
import { ApiError, toApiError } from '@/lib/api'
import { formatDateTime } from '@/lib/notifications'
import { minorUnits } from '@/lib/charts'
import { cashMoney, cashTypeLabel, type CashEntry, type CashEntryType, type CashSummary, type CashTransaction } from '@/types/cash'
import type { PageResult } from '@/types/owner'

interface Row { key: string; type: CashEntryType; amount: string; occurredAt: string; description: string; cashId: number | null; invoiceId: number | null; roomNumber?: string | null; deleted: boolean }
const client = useOwnerApi(), creating = ref(false), detailId = ref<number | null>(null), notice = ref('')
const rows = ref<Row[]>([]), summary = ref<CashSummary | null>(null), loading = ref(false), error = ref('')
const priorIncome = ref<string>()
const page = ref(1), lastPage = ref(1), total = ref(0), state = ref<'active' | 'deleted'>('active')
const periodsOpen = ref(false), filtersOpen = ref(false), oldestFirst = ref(false)
const route = useRoute()
const initialMonth = typeof route.query.month === 'string' && /^[1-9]\d{3}-(?:0[1-9]|1[0-2])$/.test(route.query.month) ? route.query.month : localEventTime().slice(0, 7)
const initialType = typeof route.query.entry_type === 'string' && ['invoice_payment', 'other_income', 'expense'].includes(route.query.entry_type) ? route.query.entry_type : ''
const filters = reactive({ timeMode: 'month', month: initialMonth, from: '', until: '', entryType: initialType, q: '', groupBy: 'day' })
const applied = ref<Record<string, unknown>>({ month: filters.month, group_by: 'day', ...(initialType ? { entry_type: initialType } : {}) })
let sequence = 0, alive = true
const filtered = computed(() => Boolean(applied.value.q || applied.value.entry_type))
const monthLabel = computed(() => {
  const [year, month] = filters.month.split('-')
  return month ? `Tháng phát sinh: Tháng ${Number(month)} năm ${year}` : ''
})
const percentFormat = new Intl.NumberFormat('vi-VN', { maximumFractionDigits: 1, signDisplay: 'exceptZero' })
function percent(value: bigint, base: bigint) {
  const scaled = value * 1000n
  return percentFormat.format(Number((scaled + (scaled < 0n ? -base : base) / 2n) / base) / 10)
}
const incomeChange = computed(() => {
  const previous = minorUnits(priorIncome.value ?? '0')
  return summary.value && previous > 0n ? percent(minorUnits(summary.value.total_income) - previous, previous) : null
})
const margin = computed(() => {
  const income = minorUnits(summary.value?.total_income ?? '0')
  return summary.value && income > 0n ? percent(minorUnits(summary.value.net_cash_flow), income) : null
})
const sparkline = computed(() => {
  const periods = summary.value?.periods ?? []
  if (periods.length < 2) return []
  let balance = 0n
  const balances = [0n, ...periods.map(period => (balance += minorUnits(period.net_cash_flow)))]
  const min = balances.reduce((a, b) => a < b ? a : b)
  const max = balances.reduce((a, b) => a > b ? a : b)
  if (min === max) return []
  return balances.map((amount, index) => ({
    x: 4 + 110 * index / periods.length,
    y: 48 - Number((amount - min) * 4000n / (max - min)) / 100,
  }))
})
onBeforeUnmount(() => { sequence++; alive = false })
function query() {
  const params: Record<string, unknown> = { group_by: filters.groupBy }
  if (filters.timeMode === 'month') params.month = filters.month
  else { params.from = filters.from ? eventPayload(filters.from) : '1000-01-01 00:00:00'; if (filters.until) params.until = eventPayload(filters.until) }
  if (filters.q.trim()) params.q = filters.q.trim()
  if (filters.entryType) params.entry_type = filters.entryType
  return params
}
function apply() { applied.value = query(); void load(1) }
function toggleSort() { oldestFirst.value = !oldestFirst.value; void load(1) }
function switchState(next: 'active' | 'deleted') {
  if (state.value === next) return
  state.value = next
  if (next === 'deleted') {
    if (filters.entryType === 'invoice_payment') filters.entryType = ''
    if (applied.value.entry_type === 'invoice_payment') {
      applied.value = { ...applied.value }
      delete applied.value.entry_type
    }
  }
  void load(1)
}
async function load(nextPage = page.value) {
  const seq = ++sequence, tab = state.value
  loading.value = true; error.value = ''; rows.value = []; summary.value = null; priorIncome.value = undefined
  try {
    const params: Record<string, unknown> = { ...applied.value, sort: oldestFirst.value ? 'oldest' : 'newest', page: nextPage, per_page: 15 }
    let data: Row[], meta: PageResult<CashEntry>['meta'], totals: CashSummary | null = null
    if (tab === 'active') {
      const [result, summaryResult] = await Promise.all([client.get<PageResult<CashEntry>>('/cash-flow', params), client.get<{ data: CashSummary }>('/cash-flow/summary', applied.value)])
      meta = result.meta; totals = summaryResult.data
      data = result.data.map(item => ({ key: item.id, type: item.entry_type, amount: item.amount, occurredAt: item.occurred_at, description: item.description, cashId: item.source === 'cash_transaction' ? item.source_id : null, invoiceId: item.source === 'payment' ? item.invoice_id : null, roomNumber: item.room_number, deleted: false }))
    } else {
      const { entry_type, group_by: _groupBy, ...rest } = params
      const result = await client.get<PageResult<CashTransaction>>('/cash-transactions', { ...rest, state: 'deleted', ...(entry_type === 'expense' || entry_type === 'other_income' ? { transaction_type: entry_type } : {}) })
      meta = result.meta
      data = result.data.map(item => ({ key: `cash_transaction:${item.id}`, type: item.transaction_type, amount: item.amount, occurredAt: item.occurred_at, description: item.description, cashId: item.id, invoiceId: null, deleted: true }))
    }
    if (!alive || seq !== sequence) return
    if (!meta || !Number.isSafeInteger(meta.last_page) || meta.last_page < 1) throw new ApiError(502, 'Dữ liệu sổ thu chi chưa hợp lệ. Vui lòng tải lại.')
    if (nextPage > meta.last_page) { await load(meta.last_page); return }
    rows.value = data; summary.value = totals; page.value = meta.current_page; lastPage.value = meta.last_page; total.value = meta.total
    const month = applied.value.month
    if (tab === 'active' && typeof month === 'string' && month > '1000-01' && !filtered.value) {
      const [year, monthNumber] = month.split('-').map(Number)
      const previous = new Date(Date.UTC(year!, monthNumber! - 2, 1)).toISOString().slice(0, 7)
      void client.get<{ data: CashSummary }>('/cash-flow/summary', { month: previous }).then(result => {
        if (alive && seq === sequence) priorIncome.value = result.data.total_income
      }).catch(() => { /* The comparison is optional; the current ledger is already available. */ })
    }
  } catch (caught) { if (alive && seq === sequence) error.value = toApiError(caught).message }
  finally { if (alive && seq === sequence) loading.value = false }
}
function saved(entry: CashTransaction, replayed: boolean) {
  notice.value = entry.is_deleted ? 'Yêu cầu này đã được ghi nhận trước đó; khoản gốc hiện đã xóa. Mở nhật ký để đối chiếu hoặc khôi phục.' : replayed ? 'Đã đối chiếu yêu cầu và tìm thấy đúng khoản đã ghi nhận trước đó.' : 'Đã ghi nhận khoản thu chi.'
  detailId.value = entry.id; void load(1)
}
function changed() { notice.value = 'Đã cập nhật sổ thu chi theo thay đổi mới nhất.'; void load() }
void load(1)
</script>

<template>
  <section class="management-page owner-ledger cash-page">
    <header class="management-header workflow-header ledger-heading">
      <div>
        <h1><WorkspaceIcon name="wallet" />{{ state === 'active' ? 'Thu chi' : 'Các khoản đã xóa' }}</h1>
        <p>Theo dõi dòng tiền, các khoản thực thu, chi phí và chênh lệch trong kỳ.</p>
      </div>
      <div class="button-row">
        <UiButton aria-haspopup="dialog" @click="creating = true"><WorkspaceIcon name="plus" />Thêm khoản thu chi</UiButton>
        <UiButton variant="ghost" @click="switchState(state === 'active' ? 'deleted' : 'active')">{{ state === 'active' ? 'Khoản đã xóa' : 'Sổ thu chi' }}</UiButton>
      </div>
    </header>
    <UiNotice v-if="notice" tone="success">{{ notice }}</UiNotice>
    <form class="ledger-filters" @submit.prevent="apply">
      <div class="ledger-filter-main">
        <div v-if="filters.timeMode === 'month'" class="cash-month">
          <input v-model="filters.month" type="month" class="ui-input" :class="{ 'cash-month-localized': monthLabel }" aria-label="Tháng phát sinh" required />
          <span v-if="monthLabel" class="cash-month-label" aria-hidden="true">{{ monthLabel }}</span>
        </div>
        <template v-else>
          <label>Từ thời điểm (giờ Việt Nam)<input v-model="filters.from" type="datetime-local" step="1" class="ui-input" /></label>
          <label>Đến thời điểm (giờ Việt Nam)<input v-model="filters.until" type="datetime-local" step="1" class="ui-input" /></label>
        </template>
        <div class="ledger-control">
          <span aria-hidden="true">Loại khoản:</span>
          <select v-model="filters.entryType" aria-label="Loại khoản"><option value="">Tất cả</option><option v-if="state === 'active'" value="invoice_payment">Thu hóa đơn</option><option value="other_income">Thu khác</option><option value="expense">Chi phí</option></select>
        </div>
        <div class="ledger-search"><WorkspaceIcon name="search" /><input v-model="filters.q" class="ui-input" type="search" aria-label="Tìm nội dung hoặc mã hóa đơn" placeholder="Tìm nội dung hoặc mã hóa đơn..." maxlength="255" /></div>
        <UiButton type="submit" :loading="loading">Áp dụng bộ lọc</UiButton>
      </div>
      <div v-show="filtersOpen" id="cash-extra-filters" class="ledger-filter-extra">
          <label>Khoảng thời gian<select v-model="filters.timeMode" class="ui-select"><option value="month">Theo tháng</option><option value="range">Từ ngày / đến ngày</option></select></label>
          <label v-if="state === 'active'">Nhóm báo cáo<select v-model="filters.groupBy" class="ui-select"><option value="day">Theo ngày</option><option value="month">Theo tháng</option></select></label>
          <UiButton variant="ghost" :loading="loading" @click="load()">Làm mới sổ</UiButton>
      </div>
    </form>
    <UiNotice v-if="state === 'deleted'" tone="info">Khoản đã xóa không tính vào tổng thu chi. Mở nhật ký và hoàn tác thao tác mới nhất để khôi phục.</UiNotice>
    <UiPageState v-if="loading" kind="loading" title="Đang tải sổ thu chi" />
    <UiPageState v-else-if="error" kind="error" :description="error"><UiButton @click="load()">Thử tải lại sổ</UiButton></UiPageState>
    <template v-else>
      <template v-if="summary">
        <div class="cash-totals" role="group" aria-label="Tổng hợp thu chi">
          <div class="record-card cash-income">
            <WorkspaceIcon class="cash-total-icon" name="signout" />
            <p class="cash-stat-label">Tổng thu thực tế</p><strong class="cash-stat-value">{{ cashMoney(summary.total_income) }}</strong>
            <p class="cash-stat-note">{{ applied.month ? 'Đã thu trong tháng' : 'Đã thu trong khoảng đã chọn' }}<template v-if="incomeChange !== null"> · <strong :class="incomeChange.startsWith('-') ? 'cash-negative' : 'cash-positive'">{{ incomeChange }}%</strong> so với tháng trước</template></p>
          </div>
          <div class="record-card cash-expense">
            <WorkspaceIcon class="cash-total-icon" name="signout" />
            <p class="cash-stat-label">Tổng chi phí</p><strong class="cash-stat-value">{{ cashMoney(summary.expense_total) }}</strong>
            <p class="cash-stat-note">{{ summary.expense_count }} khoản chi</p>
          </div>
          <div class="record-card cash-net">
            <p class="cash-stat-label">Chênh lệch thu − chi</p><strong class="cash-stat-value" :class="{ 'cash-negative': summary.net_cash_flow.startsWith('-') }">{{ cashMoney(summary.net_cash_flow) }}</strong>
            <p v-if="margin !== null" class="cash-stat-note"><span class="cash-margin" :class="{ 'cash-margin--negative': summary.net_cash_flow.startsWith('-') }">{{ margin }}% trên tổng thu</span></p>
            <svg v-if="sparkline.length" class="cash-sparkline" :class="{ 'cash-negative': summary.net_cash_flow.startsWith('-') }" viewBox="0 0 118 54" role="img" aria-label="Diễn biến chênh lệch thu chi lũy kế trong kỳ">
              <polyline :points="sparkline.map(point => `${point.x},${point.y}`).join(' ')" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" />
              <circle :cx="sparkline.at(-1)?.x" :cy="sparkline.at(-1)?.y" r="3.5" fill="currentColor" />
            </svg>
          </div>
        </div>
        <p v-if="filtered" class="help-text">Số liệu theo bộ lọc đang áp dụng.</p>
      </template>
      <section class="cash-ledger" aria-labelledby="cash-ledger-title">
        <header class="cash-ledger-heading">
          <div><h2 id="cash-ledger-title">{{ state === 'active' ? 'Các khoản phát sinh' : 'Nhật ký khoản đã xóa' }}</h2><span>{{ total }} giao dịch</span></div>
          <div class="button-row">
            <UiButton variant="ghost" :aria-label="oldestFirst ? 'Sắp xếp: Cũ nhất trước' : 'Sắp xếp: Mới nhất trước'" @click="toggleSort"><WorkspaceIcon name="sort" />{{ oldestFirst ? 'Cũ nhất trước' : 'Mới nhất trước' }}</UiButton>
            <UiButton variant="ghost" aria-controls="cash-extra-filters" :aria-expanded="filtersOpen" title="Bộ lọc thêm" @click="filtersOpen = !filtersOpen"><WorkspaceIcon name="filter" /><span class="sr-only">Bộ lọc thêm</span></UiButton>
          </div>
        </header>
        <UiPageState v-if="!rows.length" title="Chưa có khoản thu chi phù hợp" description="Thay đổi bộ lọc thời gian, nội dung hoặc thêm khoản mới khi có phát sinh." />
        <article v-for="row in rows" :key="row.key" class="cash-ledger-row">
          <div class="cash-row-meta">
            <UiBadge :tone="row.type === 'expense' ? 'danger' : 'success'">{{ cashTypeLabel(row.type) }}</UiBadge>
            <time class="cash-row-date" :datetime="row.occurredAt.replace(' ', 'T')">{{ formatDateTime(row.occurredAt) }}</time>
          </div>
          <div class="cash-ledger-body">
            <h3>{{ row.description }}<template v-if="row.roomNumber"> · Phòng {{ row.roomNumber }}</template></h3>
            <p v-if="row.deleted" class="help-text">Đã xóa · Có thể xem nhật ký để khôi phục</p>
          </div>
          <div class="cash-ledger-side">
            <strong :class="row.type === 'expense' ? 'cash-negative' : 'cash-positive'">{{ row.type === 'expense' ? '−' : '+' }}{{ cashMoney(row.amount) }}</strong>
            <UiButton v-if="row.cashId" variant="secondary" :aria-label="`Chi tiết và nhật ký: ${row.description}`" @click="detailId = row.cashId">
              {{ row.deleted ? 'Xem nhật ký' : row.type === 'expense' ? 'Xem phiếu chi' : 'Xem khoản thu' }} <WorkspaceIcon :name="row.type === 'expense' ? 'wallet' : 'receipt'" />
            </UiButton>
            <RouterLink v-else-if="row.invoiceId" class="ledger-link" :to="`/owner/invoices/${row.invoiceId}`">Xem hóa đơn <WorkspaceIcon name="invoice" /></RouterLink>
          </div>
        </article>
      </section>
      <OwnerPager v-if="total > 0" :page="page" :last-page="lastPage" :total="total" :loading="loading" @change="load($event)" />
      <details v-if="summary" class="workflow-disclosure cash-periods" :open="periodsOpen" @toggle="periodsOpen = ($event.currentTarget as HTMLDetailsElement).open">
        <summary>Báo cáo thu chi chi tiết</summary>
        <div class="workflow-disclosure-body">
          <p class="help-text">Thu hóa đơn: {{ cashMoney(summary.invoice_payment_total) }} · Thu khác: {{ cashMoney(summary.other_income_total) }}. Chênh lệch chưa gồm số dư đầu kỳ.</p>
          <h2 v-if="summary.periods.length">{{ summary.group_by === 'day' ? 'Tổng hợp từng ngày' : 'Tổng hợp từng tháng' }}</h2>
          <p v-if="summary.periods.length" class="help-text cash-scroll-hint">Vuốt ngang bảng để xem các cột còn lại.</p>
          <div v-if="summary.periods.length" class="cash-table-wrap" tabindex="0" role="region" aria-label="Bảng tổng hợp thu chi theo kỳ">
            <table>
              <thead><tr><th scope="col">Kỳ phát sinh</th><th scope="col">Tổng thu</th><th scope="col">Tổng chi</th><th scope="col">Chênh lệch</th><th scope="col">Số khoản</th></tr></thead>
              <tbody><tr v-for="period in summary.periods" :key="period.period"><th scope="row">{{ period.period.split('-').reverse().join('/') }}</th><td>{{ cashMoney(period.total_income) }}</td><td>{{ cashMoney(period.expense_total) }}</td><td>{{ cashMoney(period.net_cash_flow) }}</td><td>{{ period.entry_count }}</td></tr></tbody>
            </table>
          </div>
        </div>
      </details>
    </template>
    <CashCreateDialog :open="creating" @close="creating = false" @saved="saved" />
    <CashDetailDialog :open="detailId !== null" :id="detailId" @close="detailId = null" @changed="changed" />
  </section>
</template>

<style scoped>
.cash-page > .ledger-heading h1 { font-size: 26px; }
.cash-page .ledger-filter-main { grid-template-columns: repeat(3, minmax(0, 1fr)) auto; }
.cash-page .ledger-filter-main:has(input[type='datetime-local']) { grid-template-columns: repeat(2, minmax(0, 1fr)); }
.cash-month { position: relative; }
.cash-month-label { position: absolute; inset: 0 32px 0 12px; display: flex; align-items: center; pointer-events: none; font-size: 13px; }
.cash-month:focus-within .cash-month-label { visibility: hidden; }
.cash-month-localized:not(:focus) { color: transparent; }
.cash-totals { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 14px; margin: 0 0 22px; }
.cash-totals .record-card { position: relative; min-width: 0; padding: 14px 16px; }
.cash-income { background: linear-gradient(125deg, white 45%, #e9f8f2); }
.cash-expense { background: linear-gradient(125deg, white 45%, #fceeed); }
.cash-stat-label { margin: 0; color: var(--color-text-secondary); font-size: 13px; }
.cash-stat-value { display: block; margin: 3px 0 2px; font-size: clamp(20px, 2.2vw, 27px); font-weight: 700; line-height: 1.25; font-variant-numeric: tabular-nums; }
.cash-income :is(.cash-stat-label, .cash-stat-value), .cash-expense :is(.cash-stat-label, .cash-stat-value) { padding-inline-end: 39px; }
.cash-total-icon { position: absolute; top: 14px; inset-inline-end: 16px; width: 36px; height: 36px; padding: 9px; border-radius: 50%; background: #d8f4e9; color: #167153; }
.cash-income .cash-total-icon { transform: scaleX(-1); }
.cash-expense .cash-total-icon { background: #fbe0df; color: #a33d3b; }
.cash-stat-note { margin: 6px 0 0; color: var(--color-text-secondary); font-size: 12px; }
.cash-margin { display: inline-block; padding: 2px 6px; border-radius: 5px; color: #20624f; background: #e3f7ec; }
.cash-margin--negative { color: #953d38; background: #fce9e7; }
.cash-net:has(.cash-sparkline) { padding-inline-end: min(10vw, 132px); }
.cash-sparkline { position: absolute; inset-inline-end: 12px; bottom: 16px; width: min(9vw, 118px); color: #249878; }
.cash-ledger { border: 1px solid var(--color-border); border-radius: 12px; background: var(--color-surface); }
.cash-ledger-heading { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 6px; padding: 7px 14px; background: #f8fafc; border-radius: 12px 12px 0 0; }
.cash-ledger-heading > div:first-child { display: flex; flex-wrap: wrap; align-items: baseline; gap: 4px 8px; }
.cash-ledger-heading h2 { margin: 0; font-size: 17px; }
.cash-ledger-heading > div > span { color: var(--color-text-secondary); font-size: 13px; }
.cash-ledger-heading .button-row { gap: 2px; }
.cash-ledger-heading .ui-button { min-height: 33px; padding: 3px 7px; font-size: 13px; }
.cash-ledger-row { display: grid; grid-template-columns: auto minmax(0, 1fr) auto; align-items: center; gap: 6px 12px; padding: 9px 14px; border-top: 1px solid var(--color-border); }
.cash-row-meta { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 8px; }
.cash-row-meta .ui-badge { padding: 2px 9px; border-radius: 999px; }
.cash-row-date { color: var(--color-text-secondary); font-size: 13px; white-space: nowrap; }
.cash-ledger-body { min-width: 0; }
.cash-ledger-body h3 { font-size: 14px; font-weight: 600; line-height: 1.45; }
.cash-ledger-side { display: flex; flex-wrap: wrap; align-items: center; justify-content: flex-end; gap: 4px 12px; min-width: 0; }
.cash-ledger-side .ledger-link, .cash-ledger-side .ui-button { min-height: 31px; padding: 4px 8px; border-color: var(--color-border); font-size: 12px; }
.cash-ledger-side > strong { font-size: 15px; text-align: end; }
.cash-positive { color: #176a53; }
.cash-negative { color: #a13d39; }
.cash-periods { margin-top: 16px; }
.cash-table-wrap { max-width: 100%; overflow-x: auto; }
.cash-scroll-hint { display: none; }
table { width: 100%; min-width: 560px; border-collapse: collapse; font-size: 14px; text-align: right; }
th, td { padding: 12px 10px; border-bottom: 1px solid var(--color-border); }
th { font-weight: 500; color: var(--color-text-secondary); }
th:first-child { text-align: left; }
@media (max-width: 900px) {
  .cash-page .ledger-filter-main { grid-template-columns: repeat(2, minmax(0, 1fr)); }
  .cash-ledger-row { grid-template-columns: minmax(0, 1fr) auto; }
  .cash-row-meta { grid-column: 1 / -1; }
  .cash-net:has(.cash-sparkline) { padding-inline-end: 16px; }
  .cash-sparkline { display: none; }
}
@media (max-width: 650px) {
  .cash-page .ledger-filter-main, .cash-page .ledger-filter-main:has(input[type='datetime-local']) { grid-template-columns: minmax(0, 1fr); }
  .cash-scroll-hint { display: block; }
  th:first-child { position: sticky; inset-inline-start: 0; background: var(--color-surface); }
  .cash-totals { grid-template-columns: minmax(0, 1fr); gap: 8px; }
  .cash-net:has(.cash-sparkline) { padding-inline-end: 100px; }
  .cash-sparkline { display: block; width: 76px; }
  .cash-ledger-row { grid-template-columns: minmax(0, 1fr); }
  .cash-row-meta { grid-column: auto; }
  .cash-ledger-side { justify-content: space-between; }
}
@media (pointer: coarse) {
  .cash-ledger-side .ledger-link, .cash-ledger-side .ui-button, .cash-ledger-heading .ui-button { min-height: 44px; }
}
</style>
