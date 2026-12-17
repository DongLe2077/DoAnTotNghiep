<script setup lang="ts">
import { vCountUp, useDataMotionReplay } from '@/lib/data-motion'
import { useLiveRefresh } from '@/composables/useLiveRefresh'
import { computed, onBeforeUnmount, ref } from 'vue'
import UiButton from '@/components/ui/UiButton.vue'
import UiNotice from '@/components/ui/UiNotice.vue'
import UiPageState from '@/components/ui/UiPageState.vue'
import DashboardCharts from '@/components/reporting/DashboardCharts.vue'
import WorkspaceIcon from '@/components/ui/WorkspaceIcon.vue'
import { useAuthStore } from '@/stores/auth'
import { localEventTime, useOwnerApi } from '@/composables/useOwnerApi'
import { formatMoney } from '@/lib/format'
import { dashboardInvoiceMonth } from '@/lib/charts'
import { formatDateTime } from '@/lib/notifications'
import { toApiError } from '@/lib/api'
import type { Dashboard, InvoiceSummary } from '@/types/reporting'
const { get } = useOwnerApi()
const { setMotionScope, replayDataMotion } = useDataMotionReplay()
const auth = useAuthStore()
const propertyName = computed(() => auth.user?.properties?.find(property => property.id === auth.user?.property_id)?.name)
const month = ref(localEventTime().slice(0, 7)), data = ref<Dashboard | null>(null), loading = ref(true), error = ref('')
const monthLabel = computed(() => {
  const [year, monthNumber] = month.value.split('-')
  return monthNumber ? `Tháng ${Number(monthNumber)} năm ${year}` : ''
})
const invoicePeriod = ref<{ month: string; summary: InvoiceSummary } | null>(null)
const reportedMonth = ref(month.value)
let sequence = 0, alive = true
onBeforeUnmount(() => { alive = false; sequence++ })
async function load(requested = month.value, background = false) {
  reportedMonth.value = requested
  const current = ++sequence
  if (!background) { loading.value = true; error.value = '' }
  try {
    const invoiceMonth = dashboardInvoiceMonth(requested, localEventTime().slice(0, 7))
    const [result, priorInvoices] = await Promise.all([
      get<{ data: Dashboard }>('/dashboard', { month: requested }),
      invoiceMonth === requested ? null : get<{ data: InvoiceSummary }>('/receivables/summary', { billing_month: invoiceMonth }),
    ])
    if (alive && current === sequence) {
      const replay = !background && data.value !== null
      data.value = result.data
      invoicePeriod.value = { month: invoiceMonth, summary: priorInvoices?.data ?? result.data.invoices }
      error.value = ''
      if (replay) void replayDataMotion()
    }
  } catch (caught) {
    if (!alive || current !== sequence) return
    const failure = toApiError(caught)
    if (!background || !data.value || [401, 403, 404, 409].includes(failure.status)) {
      data.value = null; error.value = failure.message
    }
  } finally {
    if (alive && current === sequence) loading.value = false
  }
}
void load()
useLiveRefresh('property', () => !loading.value ? load(reportedMonth.value, true) : false)
</script>
<template>
  <section :ref="setMotionScope" data-chart-motion="on" class="management-page dashboard-page">
    <header class="management-header workflow-header dashboard-heading">
      <div>
        <h1>Tổng quan hoạt động<template v-if="propertyName"> · {{ propertyName }}</template></h1>
        <p aria-live="polite">{{ loading && data ? `Đang tải số liệu mới. Bạn đang xem kỳ ${data.month}.` : 'Nắm tình hình phòng ở, thu chi và việc cần xử lý.' }}</p>
      </div>
      <form class="dashboard-period-filter" @submit.prevent="load()">
        <div class="select-field dashboard-month">
          <input v-model="month" type="month" class="ui-input" :class="{ 'month-localized': monthLabel }" aria-label="Tháng theo dõi" required />
          <span v-if="monthLabel" class="dashboard-month-label" aria-hidden="true">{{ monthLabel }}</span>
        </div>
        <UiButton type="submit" variant="secondary" :loading="loading">{{ loading ? 'Đang cập nhật…' : 'Cập nhật' }}</UiButton>
      </form>
    </header>
    <div class="dashboard-actions">
      <RouterLink class="dashboard-action dashboard-action--primary" to="/owner/work">Xem việc cần làm <WorkspaceIcon name="arrow-right" /></RouterLink>
      <RouterLink class="dashboard-action" to="/owner/invoices/new"><WorkspaceIcon name="plus" /> Tạo hóa đơn</RouterLink>
      <RouterLink class="dashboard-action" :to="{ path: '/owner/rooms', query: { create: '1' } }"><WorkspaceIcon name="plus" /> Thêm phòng</RouterLink>
    </div>
    <UiPageState v-if="loading && !data" kind="loading" skeleton="dashboard" title="Đang tổng hợp thông tin…" />
    <UiPageState v-else-if="error" kind="error" :description="error"><UiButton @click="load()">Tải lại</UiButton></UiPageState>
    <template v-else-if="data && invoicePeriod">
      <UiNotice v-if="data.receivables.inconsistent_count" tone="warning" title="Có hóa đơn cần đối chiếu">
        {{ data.receivables.inconsistent_count }} hóa đơn chưa khớp số liệu. <RouterLink class="record-link" to="/owner/invoices?payment_status=inconsistent">Mở danh sách đối chiếu</RouterLink>
      </UiNotice>

      <DashboardCharts :data="data" :invoice-period="invoicePeriod" />

      <details v-if="data.room_details" class="workflow-disclosure">
        <summary>Phòng và số chỗ hiện tại</summary>
        <ul>
          <li v-for="room in data.room_details" :key="room.room_id">
            <strong>{{ room.room_number }}</strong> · {{ room.resident_count }}/{{ room.capacity }} người ·
            {{ room.status === 'maintenance' ? 'Bảo trì' : room.status === 'pending_deletion' ? 'Chờ xóa' : 'Còn ' + room.available_places + ' chỗ' }}
          </li>
        </ul>
      </details>

      <details v-if="data.archived_report" class="workflow-disclosure">
        <summary>Tổng kết đã lưu lúc {{ formatDateTime(data.archived_report.captured_at) }}</summary>
        <dl class="record-facts">
          <div><dt>Người ở tại mốc báo cáo</dt><dd v-count-up="data.archived_report.totals.occupancy.resident_at_end ?? 'Chưa đến kỳ'">{{ data.archived_report.totals.occupancy.resident_at_end ?? 'Chưa đến kỳ' }}</dd></div>
          <div><dt>Phòng trống tại mốc báo cáo</dt><dd v-count-up="data.archived_report.totals.occupancy.vacant_at_end ?? 'Chưa có lịch sử'">{{ data.archived_report.totals.occupancy.vacant_at_end ?? 'Chưa có lịch sử' }}</dd></div>
          <div><dt>Phải thu theo hóa đơn</dt><dd v-count-up="formatMoney(data.archived_report.totals.invoices.total_amount)">{{ formatMoney(data.archived_report.totals.invoices.total_amount) }}</dd></div>
          <div><dt>Còn phải thu của kỳ</dt><dd v-count-up="formatMoney(data.archived_report.totals.invoices.outstanding_amount)">{{ formatMoney(data.archived_report.totals.invoices.outstanding_amount) }}</dd></div>
          <div><dt>Thực thu</dt><dd v-count-up="formatMoney(data.archived_report.totals.cash.total_income)">{{ formatMoney(data.archived_report.totals.cash.total_income) }}</dd></div>
          <div><dt>Tổng chi</dt><dd v-count-up="formatMoney(data.archived_report.totals.cash.expense_total)">{{ formatMoney(data.archived_report.totals.cash.expense_total) }}</dd></div>
        </dl>
      </details>

      <details class="workflow-disclosure">
        <summary>Xem số liệu chi tiết</summary>
        <div class="workflow-disclosure-body management-grid">
          <section>
            <h3>Hóa đơn kỳ {{ invoicePeriod.month }}</h3>
            <dl class="record-facts">
              <div><dt>Tổng tiền hợp lệ</dt><dd v-count-up="formatMoney(invoicePeriod.summary.total_amount)">{{ formatMoney(invoicePeriod.summary.total_amount) }}</dd></div>
              <div><dt>Đã thu đến hiện tại</dt><dd v-count-up="formatMoney(invoicePeriod.summary.paid_amount)">{{ formatMoney(invoicePeriod.summary.paid_amount) }}</dd></div>
              <div><dt>Còn cần thu của kỳ này</dt><dd v-count-up="formatMoney(invoicePeriod.summary.outstanding_amount)">{{ formatMoney(invoicePeriod.summary.outstanding_amount) }}</dd></div>
            </dl>
            <RouterLink class="workflow-card-link" :to="{ path: '/owner/invoices', query: { billing_month: invoicePeriod.month } }">Xem hóa đơn kỳ này →</RouterLink>
          </section>
          <section>
            <h3>Thu chi tháng {{ data.month }}</h3>
            <dl class="record-facts">
              <div><dt>Thu hóa đơn</dt><dd v-count-up="formatMoney(data.cash_flow.invoice_payment_total)">{{ formatMoney(data.cash_flow.invoice_payment_total) }}</dd></div>
              <div><dt>Thu khác</dt><dd v-count-up="formatMoney(data.cash_flow.other_income_total)">{{ formatMoney(data.cash_flow.other_income_total) }}</dd></div>
              <div><dt>Tổng chi</dt><dd v-count-up="formatMoney(data.cash_flow.expense_total)">{{ formatMoney(data.cash_flow.expense_total) }}</dd></div>
              <div><dt>Chênh lệch thu chi</dt><dd v-count-up="formatMoney(data.cash_flow.net_cash_flow)">{{ formatMoney(data.cash_flow.net_cash_flow) }}</dd></div>
            </dl>
            <p class="help-text">Theo ngày thực nhận hoặc chi tiền.</p>
          </section>
          <section>
            <h3>Công nợ mọi kỳ</h3>
            <dl class="record-facts">
              <div><dt>Còn phải thu</dt><dd v-count-up="formatMoney(data.receivables.outstanding_amount)">{{ formatMoney(data.receivables.outstanding_amount) }}</dd></div>
              <div><dt>Hóa đơn còn nợ</dt><dd v-count-up="data.receivables.open_invoice_count">{{ data.receivables.open_invoice_count }}</dd></div>
              <div><dt>Hóa đơn quá hạn</dt><dd v-count-up="data.receivables.overdue_count ?? 0">{{ data.receivables.overdue_count ?? 0 }}</dd></div>
              <div><dt>Phòng · Nhóm còn nợ</dt><dd v-count-up="`${data.receivables.outstanding_room_count} · ${data.receivables.outstanding_group_count}`">{{ data.receivables.outstanding_room_count }} · {{ data.receivables.outstanding_group_count }}</dd></div>
            </dl>
            <RouterLink class="workflow-card-link" to="/owner/receivables">Xem công nợ mọi kỳ →</RouterLink>
          </section>
          <section>
            <h3>Người thuê và phòng</h3>
            <dl class="record-facts">
              <div><dt>Người đang cư trú</dt><dd v-count-up="`${data.tenants.residing_count} / ${data.tenants.total_count} hồ sơ`">{{ data.tenants.residing_count }} / {{ data.tenants.total_count }} hồ sơ</dd></div>
              <div><dt>Đợt thuê đang mở</dt><dd v-count-up="data.rooms.active_occupancy_count">{{ data.rooms.active_occupancy_count }}</dd></div>
              <div><dt>Phòng sẵn sàng nhận khách</dt><dd v-count-up="data.rooms.available_for_check_in_count">{{ data.rooms.available_for_check_in_count }}</dd></div>
            </dl>
            <p class="help-text">Cập nhật {{ formatDateTime(data.as_of) }}</p>
          </section>
          <section>
            <h3>Yêu cầu sửa chữa</h3>
            <dl class="record-facts">
              <div><dt>Mới gửi</dt><dd v-count-up="data.maintenance.submitted_count">{{ data.maintenance.submitted_count }}</dd></div>
              <div><dt>Đang xử lý</dt><dd v-count-up="data.maintenance.in_progress_count">{{ data.maintenance.in_progress_count }}</dd></div>
            </dl>
            <RouterLink class="workflow-card-link" to="/owner/maintenance">Xem yêu cầu sửa chữa →</RouterLink>
          </section>
        </div>
      </details>
      <details v-if="data.occupancy_period" class="workflow-disclosure">
        <summary>Cư trú tháng {{ data.month.slice(5) }}/{{ data.month.slice(0, 4) }}</summary>
        <div class="workflow-disclosure-body">
          <p>Số liệu tính đến {{ data.occupancy_period.period_closed ? 'hết tháng đã chọn' : 'thời điểm cập nhật' }}.</p>
          <dl class="record-facts">
            <div><dt>Lượt vào ở</dt><dd v-count-up="data.occupancy_period.arrivals">{{ data.occupancy_period.arrivals }}</dd></div>
            <div><dt>Lượt rời khu</dt><dd v-count-up="data.occupancy_period.departures">{{ data.occupancy_period.departures }}</dd></div>
            <div><dt>Lượt chuyển phòng</dt><dd v-count-up="data.occupancy_period.transfers">{{ data.occupancy_period.transfers }}</dd></div>
            <div><dt>Phòng có người ở trong kỳ</dt><dd v-count-up="data.occupancy_period.rooms_used">{{ data.occupancy_period.rooms_used }}</dd></div>
            <div><dt>Người đang ở tại mốc báo cáo</dt><dd v-count-up="data.occupancy_period.resident_at_end ?? 'Chưa đến kỳ'">{{ data.occupancy_period.resident_at_end ?? 'Chưa đến kỳ' }}</dd></div>
            <div><dt>Phòng trống tại mốc báo cáo</dt><dd v-count-up="data.occupancy_period.vacant_at_end ?? 'Chưa có lịch sử trạng thái phòng'">{{ data.occupancy_period.vacant_at_end ?? 'Chưa có lịch sử trạng thái phòng' }}</dd></div>
          </dl>
        </div>
      </details>
    </template>
  </section>
</template>

<style scoped>
.dashboard-page > .dashboard-heading { align-items: flex-start; margin-bottom: 0; gap: 14px; }
.dashboard-page > .dashboard-heading h1 { font-size: clamp(20px, 2vw, 24px); line-height: 1.25; letter-spacing: -.025em; }
.dashboard-period-filter { display: flex; flex: 0 1 auto; align-items: center; gap: 10px; }
.dashboard-period-filter .ui-input { width: min(260px, 100%); height: 42px; min-height: 42px; }
.dashboard-period-filter > button.ui-button { height: 42px; min-height: 42px; white-space: nowrap; }
.dashboard-month { position: relative; }
.dashboard-month-label { position: absolute; inset: 0 32px 0 13px; display: flex; align-items: center; pointer-events: none; font-size: 14px; }
.dashboard-month:focus-within .dashboard-month-label { visibility: hidden; }
.month-localized:not(:focus) { color: transparent; }
.month-localized::-webkit-calendar-picker-indicator { opacity: 1; }
.dashboard-actions { display: flex; flex-wrap: wrap; gap: 8px; margin: 12px 0 16px; }
.dashboard-action { display: inline-flex; align-items: center; justify-content: center; gap: 7px; min-height: 42px; padding: 8px 13px; border: 1px solid var(--color-input-border); border-radius: var(--radius-control); background: var(--color-surface); color: var(--color-primary); font-size: 14px; font-weight: 650; text-decoration: none; }
.dashboard-action--primary { color: var(--color-action-text, #fff); background: var(--color-action); border-color: var(--color-action); }
.dashboard-action:hover { box-shadow: 0 2px 5px #10254b1f; }
@media (max-width: 700px) {
  .dashboard-page > .dashboard-heading { display: grid; }
  .dashboard-period-filter .select-field { flex: 1; max-width: 260px; min-width: 0; }
  .dashboard-period-filter .ui-input { min-width: 0; }
}
</style>
