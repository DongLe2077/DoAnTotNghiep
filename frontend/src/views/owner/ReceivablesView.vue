<script setup lang="ts">
import { computed, onBeforeUnmount, ref } from 'vue'
import { useRoute, type LocationQueryRaw } from 'vue-router'
import UiButton from '@/components/ui/UiButton.vue'
import UiNotice from '@/components/ui/UiNotice.vue'
import UiBadge from '@/components/ui/UiBadge.vue'
import UiPageState from '@/components/ui/UiPageState.vue'
import UiDialog from '@/components/ui/UiDialog.vue'
import WorkspaceIcon from '@/components/ui/WorkspaceIcon.vue'
import RemotePicker from '@/components/owner/RemotePicker.vue'
import OwnerPager from '@/components/owner/OwnerPager.vue'
import { useOwnerApi } from '@/composables/useOwnerApi'
import { toApiError } from '@/lib/api'
import { dueDateText, dueStatusLabel } from '@/lib/invoice-controls'
import { formatMoney } from '@/lib/format'
import { chartMonth } from '@/lib/charts'
import type { PageResult } from '@/types/owner'
import type { InvoiceSummary, OutstandingInvoice, ReceivableGroup } from '@/types/reporting'
const route = useRoute(), { get, write, busy, clearError, error: reminderError } = useOwnerApi()
type View = 'invoice' | 'room' | 'rental_group'
type Reminder = { label: string; count: number; filters: Record<string, unknown>; invoiceId?: number }
type ReminderResult = { created: number; replayed: number; skipped: number }
function initialId(key: string) { const value = Number(route.query[key]); return Number.isSafeInteger(value) && value > 0 ? [value] : [] }
const dueStatus = ref(typeof route.query.due_status === 'string' && ['overdue', 'upcoming', 'not_set'].includes(route.query.due_status) ? route.query.due_status : '')
const month = ref(typeof route.query.billing_month === 'string' ? route.query.billing_month : '')
const rooms = ref<number[]>(initialId('room_id')), groups = ref<number[]>(initialId('rental_group_id'))
const view = ref<View>('room'), filterOpen = ref(false)
const loading = ref(true), error = ref(''), summary = ref<InvoiceSummary | null>(null), invoices = ref<OutstandingInvoice[]>([]), grouped = ref<ReceivableGroup[]>([])
const page = ref(1), lastPage = ref(1), total = ref(0)
const reminder = ref<Reminder | null>(null), reminderNotice = ref('')
let sequence = 0, alive = true
const applied = ref<Record<string, unknown>>({}), activeView = ref<View>('room')
onBeforeUnmount(() => { alive = false; sequence++ })
const scopeDescription = computed(() => applied.value.billing_month ? `Kỳ hóa đơn ${chartMonth(String(applied.value.billing_month))}` : 'Mọi tháng tính tiền')
const listTitle = computed(() => ({
  room: 'Danh sách công nợ theo phòng',
  invoice: 'Danh sách công nợ theo hóa đơn',
  rental_group: 'Danh sách công nợ theo nhóm thuê',
})[activeView.value])
const listUnit = computed(() => ({ room: 'phòng', invoice: 'hóa đơn', rental_group: 'nhóm thuê' })[activeView.value])
function filter() { reminderNotice.value = ''; applied.value = { ...(dueStatus.value ? { due_status: dueStatus.value } : {}), ...(month.value ? { billing_month: month.value } : {}), ...(rooms.value[0] ? { room_id: rooms.value[0] } : {}), ...(groups.value[0] ? { rental_group_id: groups.value[0] } : {}), ...(initialId('occupancy_id')[0] ? { occupancy_id: initialId('occupancy_id')[0] } : {}) }; activeView.value = view.value; void load(1) }
async function load(next = page.value) {
  const current = ++sequence; loading.value = true; error.value = ''; invoices.value = []; grouped.value = []; summary.value = null
  try {
    const selectedView = activeView.value
    const endpoint = selectedView === 'invoice' ? '/receivables' : '/receivables/groups'
    const results = await Promise.all([get<{ data: InvoiceSummary }>('/receivables/summary', applied.value), get<PageResult<OutstandingInvoice | ReceivableGroup>>(endpoint, { ...applied.value, ...(selectedView !== 'invoice' ? { group_by: selectedView } : {}), page: next, per_page: 15 })])
    if (!alive || current !== sequence) return
    const [aggregate, list] = results
    if (next > list.meta.last_page) { await load(list.meta.last_page); return }
    summary.value = aggregate.data; page.value = list.meta.current_page; lastPage.value = list.meta.last_page; total.value = list.meta.total
    if (selectedView === 'invoice') invoices.value = list.data as OutstandingInvoice[]
    else grouped.value = list.data as ReceivableGroup[]
  } catch (caught) { if (alive && current === sequence) error.value = toApiError(caught).message }
  finally { if (alive && current === sequence) loading.value = false }
}
function groupQuery(item: ReceivableGroup): LocationQueryRaw {
  const query: LocationQueryRaw = {}
  for (const [key, value] of Object.entries(applied.value)) if (typeof value === 'string' || typeof value === 'number') query[key] = value
  query[item.group_by === 'room' ? 'room_id' : 'rental_group_id'] = item.group_id
  return query
}
function groupName(item: ReceivableGroup) { return `${item.group_by === 'room' ? 'Phòng' : 'Nhóm thuê'} ${item.group_label}` }
function groupPeriod(item: ReceivableGroup) {
  if (!item.first_billing_month) return `${item.invoice_count} hóa đơn còn nợ`
  if (item.first_billing_month === item.last_billing_month && item.invoice_count === 1) return `Hóa đơn tháng ${chartMonth(item.first_billing_month)}`
  return item.first_billing_month === item.last_billing_month
    ? `${item.invoice_count} hóa đơn · ${chartMonth(item.first_billing_month)}`
    : `${item.invoice_count} hóa đơn · ${chartMonth(item.first_billing_month)} – ${chartMonth(item.last_billing_month)}`
}
function openReminder(group?: ReceivableGroup, invoice?: OutstandingInvoice) {
  clearError()
  reminderNotice.value = ''
  reminder.value = {
    label: group ? groupName(group) : invoice ? `Phòng ${invoice.room.room_number} · ${invoice.invoice_number}` : 'Công nợ theo bộ lọc đang áp dụng',
    count: group?.invoice_count ?? (invoice ? 1 : summary.value?.open_invoice_count ?? 0),
    filters: group ? groupQuery(group) : { ...applied.value },
    invoiceId: invoice?.id,
  }
}
function closeReminder() { if (!busy.value) reminder.value = null }
async function sendReminder() {
  const target = reminder.value
  if (!target?.count || busy.value) return
  try {
    if (target.invoiceId) {
      const result = await write<{ message: string }>('post', `/invoices/${target.invoiceId}/reminder`)
      reminderNotice.value = result.message
    } else {
      const { data } = await write<{ data: ReminderResult }>('post', '/receivables/reminders', target.filters)
      reminderNotice.value = `Đã tạo ${data.created} thông báo nhắc nợ.`
      if (data.replayed) reminderNotice.value += ` ${data.replayed} hóa đơn đã được nhắc hôm nay.`
      if (data.skipped) reminderNotice.value += ` ${data.skipped} hóa đơn chưa đủ điều kiện gửi.`
    }
    closeReminder()
  } catch { /* Keep the selected scope for an explicit retry. */ }
}
filter()
</script>
<template>
  <section class="management-page owner-ledger receivables-page">
    <header class="management-header workflow-header ledger-heading">
      <div><h1><WorkspaceIcon name="receipt" />Công nợ</h1><p>Theo dõi hóa đơn còn cần thu, gồm cả các đợt thuê đã kết thúc và hóa đơn quá hạn.</p></div>
      <div class="button-row">
        <UiButton variant="secondary" :loading="loading" @click="load()"><WorkspaceIcon name="refresh" />Làm mới</UiButton>
        <UiButton :disabled="!summary?.open_invoice_count" aria-haspopup="dialog" @click="openReminder()"><WorkspaceIcon name="plus" />Gửi thông báo nợ</UiButton>
      </div>
    </header>
    <UiNotice v-if="reminderNotice" tone="info">{{ reminderNotice }}</UiNotice>
    <form class="ledger-filters debt-filters" @submit.prevent="filter">
      <div class="ledger-filter-main">
        <div class="ledger-control"><WorkspaceIcon name="calendar" /><span aria-hidden="true">Hạn thanh toán:</span><select v-model="dueStatus" aria-label="Hạn thanh toán"><option value="">Tất cả công nợ</option><option value="overdue">Quá hạn</option><option value="upcoming">Chưa đến hạn</option><option value="not_set">Chưa đặt hạn</option></select></div>
        <div class="debt-month">
          <input v-model="month" type="month" class="ui-input" aria-label="Kỳ hóa đơn" aria-describedby="receivables-month-hint" />
          <span class="debt-month-label" aria-hidden="true"><WorkspaceIcon name="calendar" />Kỳ hóa đơn: {{ month ? chartMonth(month) : 'Chọn kỳ hóa đơn...' }}</span>
        </div>
        <UiButton type="submit" :disabled="loading">Áp dụng bộ lọc</UiButton>
      </div>
      <div class="debt-filter-footer">
        <p id="receivables-month-hint" class="toolbar-help">Để trống kỳ hóa đơn để xem công nợ mọi tháng.</p>
        <details class="debt-advanced" @toggle="filterOpen = ($event.currentTarget as HTMLDetailsElement).open">
          <summary>Bộ lọc thêm<span v-if="applied.room_id || applied.rental_group_id || activeView !== 'room'"> · Đang lọc</span></summary>
          <div class="workflow-extra-fields debt-extra-fields">
            <div class="filter-field">
              <label for="receivables-view">Cách xem</label>
              <select id="receivables-view" v-model="view" class="ui-select"><option value="invoice">Từng hóa đơn</option><option value="room">Gộp theo phòng</option><option value="rental_group">Gộp theo nhóm thuê</option></select>
            </div>
            <div v-if="filterOpen" class="management-grid extra-pickers">
              <RemotePicker v-model="rooms" label="Phòng" path="/rooms" label-key="room_number" />
              <RemotePicker v-model="groups" label="Nhóm thuê" path="/rental-groups" label-key="group_code" />
            </div>
          </div>
        </details>
      </div>
    </form>
    <UiPageState v-if="loading" kind="loading" />
    <UiPageState v-else-if="error" kind="error" :description="error"><UiButton @click="load()">Tải lại</UiButton></UiPageState>
    <template v-else-if="summary">
      <div class="management-grid debt-totals">
        <article class="stat-card debt-total">
          <WorkspaceIcon class="debt-stat-icon" name="receipt" />
          <span>Tổng còn cần thu</span><strong class="stat-money">{{ formatMoney(summary.outstanding_amount) }}</strong>
          <small>{{ scopeDescription }} · {{ summary.open_invoice_count }} hóa đơn còn nợ</small>
        </article>
        <article class="stat-card debt-total debt-total--late">
          <WorkspaceIcon class="debt-stat-icon" name="warning" />
          <span>Công nợ quá hạn</span>
          <div class="debt-amount-row"><strong class="stat-money">{{ formatMoney(summary.overdue_amount ?? '0.00') }}</strong><UiBadge v-if="summary.overdue_count" tone="danger">Quá hạn</UiBadge></div>
          <small>{{ summary.overdue_count ?? 0 }} hóa đơn · Tính đến hôm nay</small>
        </article>
      </div>
      <UiNotice v-if="summary.inconsistent_count" tone="warning">Có {{ summary.inconsistent_count }} hóa đơn cần đối chiếu, đã loại khỏi tổng tiền hợp lệ. <RouterLink class="record-link" to="/owner/invoices?payment_status=inconsistent">Xem hóa đơn</RouterLink></UiNotice>
      <UiPageState v-if="!total" title="Không có công nợ phù hợp" description="Các hóa đơn trong phạm vi này đã thu đủ hoặc chưa được phát hành." />
      <section v-else class="debt-list" aria-labelledby="debt-list-title">
        <header class="debt-list-heading"><h2 id="debt-list-title">{{ listTitle }}</h2><span>{{ total }} {{ listUnit }} có công nợ</span></header>
        <article v-for="invoice in invoices" :key="invoice.id" class="debt-row">
          <div class="debt-row-title"><h3>Phòng {{ invoice.room.room_number }}</h3><small>{{ invoice.invoice_number }}</small></div>
          <UiBadge :tone="invoice.due_status === 'overdue' ? 'danger' : 'neutral'" :title="invoice.due_date ? `Hạn ${dueDateText(invoice.due_date)}` : undefined">{{ dueStatusLabel(invoice) || 'Chưa đặt hạn' }}</UiBadge>
          <strong>{{ formatMoney(invoice.outstanding_amount) }}</strong>
          <span class="debt-period">Hóa đơn tháng {{ chartMonth(invoice.billing_month) }}</span>
          <div class="debt-row-actions">
            <UiButton variant="ghost" aria-haspopup="dialog" @click="openReminder(undefined, invoice)">Nhắc nợ</UiButton>
            <RouterLink class="debt-detail" :to="`/owner/invoices/${invoice.id}`">Xem chi tiết</RouterLink>
          </div>
        </article>
        <article v-for="group in grouped" :key="group.group_id" class="debt-row">
          <div class="debt-row-title"><h3>{{ groupName(group) }}</h3><small v-if="group.representative_name">{{ group.representative_name }}</small></div>
          <UiBadge :tone="group.due_status === 'overdue' ? 'danger' : 'neutral'">{{ dueStatusLabel(group) || 'Chưa đặt hạn' }}</UiBadge>
          <strong>{{ formatMoney(group.outstanding_amount) }}</strong>
          <span class="debt-period">{{ groupPeriod(group) }}</span>
          <div class="debt-row-actions">
            <UiButton variant="ghost" aria-haspopup="dialog" @click="openReminder(group)">Nhắc nợ</UiButton>
            <RouterLink class="debt-detail" :to="{ path: '/owner/invoices', query: groupQuery(group) }">Xem chi tiết<span class="sr-only"> công nợ {{ groupName(group) }}</span></RouterLink>
          </div>
        </article>
      </section>
      <OwnerPager v-if="lastPage > 1" :page="page" :last-page="lastPage" :total="total" :loading="loading" @change="load($event)" />
      <details class="workflow-disclosure debt-details">
        <summary>Thống kê công nợ chi tiết</summary>
        <div class="workflow-disclosure-body">
          <dl class="record-facts">
            <div><dt>Phòng còn nợ</dt><dd>{{ summary.outstanding_room_count }}</dd></div>
            <div><dt>Nhóm thuê còn nợ</dt><dd>{{ summary.outstanding_group_count }}</dd></div>
            <div><dt>Đã thu trong phạm vi hóa đơn</dt><dd>{{ formatMoney(summary.paid_amount) }}</dd></div>
          </dl>
          <p class="help-text">Tổng đã thu gồm cả hóa đơn đã trả đủ trong phạm vi đang lọc.</p>
        </div>
      </details>
    </template>
    <UiDialog :open="reminder !== null" title="Gửi thông báo nhắc nợ" @update:open="value => { if (!value) closeReminder() }">
      <template v-if="reminder">
        <p><strong>{{ reminder.label }}</strong></p>
        <p>Phạm vi đã chọn có {{ reminder.count }} hóa đơn còn nợ. Thông báo được gửi trong RentBase đến tài khoản đang có quyền xem hóa đơn.</p>
        <p v-if="reminderError" class="form-error" role="alert">{{ reminderError }}</p>
      </template>
      <template #actions>
        <UiButton variant="secondary" :disabled="busy" @click="closeReminder">Hủy</UiButton>
        <UiButton :loading="busy" @click="sendReminder">Xác nhận gửi nhắc nợ</UiButton>
      </template>
    </UiDialog>
  </section>
</template>

<style scoped>
.receivables-page > .ledger-heading { margin-bottom: 26px; }
.debt-filters { margin-bottom: 19px; }
.debt-filters .ledger-filter-main { padding: 16px 16px 8px; }
.debt-month { position: relative; }
.debt-month input:not(:focus) { color: transparent; }
.debt-month-label { position: absolute; inset: 0 32px 0 12px; display: flex; gap: 6px; align-items: center; pointer-events: none; font-size: 13px; }
.debt-month:focus-within .debt-month-label { visibility: hidden; }
.debt-filter-footer { display: grid; grid-template-columns: minmax(0, 1fr) auto; align-items: start; gap: 4px 12px; padding: 0 16px 13px; }
.debt-filter-footer .toolbar-help { padding-block: 2px; }
.debt-advanced { font-size: 13px; }
.debt-advanced[open] { grid-column: 1 / -1; border-top: 1px solid var(--color-border); padding-top: 10px; margin-top: 3px; }
.debt-advanced summary { min-height: 25px; width: fit-content; margin-inline-start: auto; color: var(--color-primary); cursor: pointer; font-weight: 650; }
.debt-advanced[open] summary { margin-inline-start: 0; }
.debt-extra-fields { margin-top: 10px; }
.debt-extra-fields .extra-pickers { width: 100%; }
.debt-extra-fields .filter-field { display: grid; gap: 4px; }
.debt-totals { gap: 14px; margin-bottom: 18px; }
.debt-totals .debt-total { display: grid; align-content: start; position: relative; min-width: 0; gap: 4px; padding: 17px 58px 16px 17px; background: var(--color-surface); }
.debt-total > span { color: var(--color-text-secondary); font-size: 14px; }
.debt-total .stat-money { font-size: clamp(20px, 2.4vw, 27px); overflow-wrap: anywhere; }
.debt-total .debt-stat-icon { position: absolute; top: 17px; inset-inline-end: 17px; padding: 8px; width: 36px; height: 36px; border-radius: 50%; background: #edf3fd; color: #294f87; }
.debt-total--late .debt-stat-icon { background: #fbebea; color: #a03e3a; }
.debt-total--late .stat-money { color: #a03e3a; }
.debt-amount-row { display: flex; flex-wrap: wrap; align-items: center; gap: 4px 9px; }
.debt-amount-row .ui-badge, .debt-row .ui-badge { padding: 2px 8px; border-radius: 999px; }
.debt-list { border: 1px solid var(--color-border); border-radius: 12px; background: var(--color-surface); overflow: clip; }
.debt-list-heading { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: baseline; gap: 5px 12px; padding: 13px 17px; background: #f8fafc; }
.debt-list-heading h2 { margin: 0; font-size: 17px; }
.debt-list-heading > span { color: var(--color-text-secondary); font-size: 13px; }
.debt-row { display: grid; grid-template-columns: minmax(150px, 1.35fr) minmax(94px, .86fr) minmax(90px, .72fr) minmax(120px, 1.35fr) auto; align-items: center; gap: 5px 12px; padding: 6px 17px; border-top: 1px solid var(--color-border); }
.debt-row-title { min-width: 0; }
.debt-row-title h3 { display: inline; font-size: 14px; }
.debt-row-title small { margin-inline-start: 4px; color: var(--color-text-secondary); }
.debt-row > strong { font-size: 14px; font-variant-numeric: tabular-nums; }
.debt-period { font-size: 13px; color: var(--color-text-secondary); }
.debt-row-actions { display: flex; flex-wrap: wrap; justify-content: flex-end; gap: 5px; }
.rb7 .debt-detail, .rb7 .debt-row-actions .ui-button { display: inline-flex; align-items: center; justify-content: center; min-height: 32px; padding: 4px 7px; color: var(--color-primary); border-radius: 6px; font-size: 13px; text-decoration: none; font-weight: 550; white-space: nowrap; }
.debt-detail:hover { background: var(--color-primary-soft); }
.debt-details { margin-top: 16px; }
@media (max-width: 900px) {
  .debt-row { grid-template-columns: minmax(0, 1fr) max-content; padding: 10px 14px; }
  .debt-row-title { grid-column: 1; }
  .debt-row > .ui-badge, .debt-period { justify-self: end; text-align: end; }
  .debt-row-actions { grid-column: 1 / -1; }
}
@media (max-width: 700px) {
  .debt-filters .ledger-filter-main { padding: 12px 12px 8px; }
  .debt-filter-footer { grid-template-columns: minmax(0, 1fr); padding-inline: 12px; }
  .debt-advanced summary { margin-inline-start: 0; }
  .debt-extra-fields .extra-pickers, .debt-totals { grid-template-columns: minmax(0, 1fr); }
}
@media (pointer: coarse) {
  .rb7 .debt-detail, .rb7 .debt-row-actions .ui-button, .debt-advanced summary { min-height: 44px; }
}
</style>
