<script setup lang="ts">
import { vCountUp, vGrow, vSweep, vSparkline, vChartTooltip } from '@/lib/data-motion'
import { computed } from 'vue'
import DashboardInvoiceChart from './DashboardInvoiceChart.vue'
import DashboardTrendChart from './DashboardTrendChart.vue'
import WorkspaceIcon from '@/components/ui/WorkspaceIcon.vue'
import { chartMonth, chartPercent, minorUnits } from '@/lib/charts'
import { formatMoney } from '@/lib/format'
import type { Dashboard, InvoiceSummary } from '@/types/reporting'

const props = defineProps<{ data: Dashboard; invoicePeriod: { month: string; summary: InvoiceSummary } }>()
const rooms = computed(() => [
  { key: 'occupied', label: 'Đang ở', count: props.data.rooms.occupied_count, color: '#295bd6' },
  { key: 'vacant', label: 'Phòng trống', count: props.data.rooms.vacant_count, color: '#e0ae3e' },
  { key: 'maintenance', label: 'Bảo trì', count: props.data.rooms.maintenance_count, color: '#af8434' },
].map(item => ({ ...item, percent: chartPercent(BigInt(item.count), BigInt(props.data.rooms.total_count)) })))

const slices = computed(() => {
  let start = 0
  return rooms.value.filter(item => item.count > 0).map(item => {
    const end = start + item.percent
    const angle = (start + item.percent / 2) * Math.PI / 50
    const slice = { ...item, start, end, x: 50 + 39 * Math.sin(angle), y: 50 - 39 * Math.cos(angle) }
    start = end
    return slice
  })
})
const ringBackground = computed(() => slices.value.length
  ? `conic-gradient(${slices.value.map(slice => `${slice.color} ${slice.start}% ${slice.end}%`).join(', ')}, #e7ebf1 100%)`
  : '#e7ebf1')
const income = computed(() => minorUnits(props.data.cash_flow.total_income))
const net = computed(() => minorUnits(props.data.cash_flow.net_cash_flow))
const netShare = computed(() => chartPercent(net.value, income.value))
const priorMonth = computed(() => (props.data.monthly_series ?? []).filter(item => item.month < props.data.month).at(-1))
const incomeChange = computed(() => {
  const prior = minorUnits(priorMonth.value?.cash_income ?? '0')
  if (prior <= 0n) return null
  const change = (income.value - prior) * 1000n
  const rounding = change < 0n ? -prior / 2n : prior / 2n
  return Number((change + rounding) / prior) / 10
})
const changeFormat = new Intl.NumberFormat('vi-VN', { signDisplay: 'exceptZero', maximumFractionDigits: 1 })
const sparkline = computed(() => {
  const values = (props.data.monthly_series ?? []).map(item => minorUnits(item.cash_income))
  if (values.length < 2 || values.every(value => value === 0n)) return []
  const peak = values.reduce((max, value) => value > max ? value : max, 0n)
  return values.map((value, index) => ({
    x: 4 + 132 * index / (values.length - 1),
    label: `${chartMonth(props.data.monthly_series[index]!.month)} · ${formatMoney(props.data.monthly_series[index]!.cash_income)}`,
    y: 49 - 41 * chartPercent(value, peak) / 100,
  }))
})
</script>

<template>
  <section class="dashboard-charts" aria-labelledby="charts-title">
    <div class="chart-grid overview-stats">
      <section class="record-card finance-panel" aria-labelledby="finance-title">
        <span class="chart-kicker">Dòng tiền · {{ chartMonth(data.month) }}</span>
        <div class="finance-heading">
          <h2 id="finance-title">Thực thu trong kỳ</h2>
          <span v-if="incomeChange !== null" class="finance-comparison">
            <strong v-count-up="`${changeFormat.format(incomeChange)}%`" class="finance-change" :class="{ 'finance-change--down': incomeChange < 0 }">{{ changeFormat.format(incomeChange) }}%</strong>
            <span>so với tháng trước</span>
          </span>
        </div>
        <div class="finance-current">
          <RouterLink class="finance-amount" :to="{ path: '/owner/cash', query: { month: data.month } }">
            <span class="sr-only">Thực thu tháng {{ data.month }}</span><strong v-count-up="formatMoney(data.cash_flow.total_income)">{{ formatMoney(data.cash_flow.total_income) }}</strong>
          </RouterLink>
          <svg v-if="sparkline.length" v-sparkline="{ points: sparkline, period: data.month }" class="finance-sparkline" viewBox="0 0 140 53" aria-hidden="true" focusable="false">
            <polyline :points="sparkline.map(point => `${point.x},${point.y}`).join(' ')" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round" stroke-linecap="round" />
            <circle :cx="sparkline.at(-1)?.x" :cy="sparkline.at(-1)?.y" r="3.5" fill="currentColor" />
          </svg>
        </div>
        <dl class="record-facts">
          <div><dt>Thực chi</dt><dd v-count-up="formatMoney(data.cash_flow.expense_total)">{{ formatMoney(data.cash_flow.expense_total) }}</dd></div>
          <div><dt>Chênh lệch thu chi</dt><dd v-count-up="formatMoney(data.cash_flow.net_cash_flow)" :class="net < 0n ? 'finance-negative' : 'finance-positive'">{{ formatMoney(data.cash_flow.net_cash_flow) }}</dd></div>
        </dl>
        <div class="dashboard-meter finance-meter" aria-hidden="true"><span v-grow="{ value: 1, axis: 'x' }" v-chart-tooltip="`Chênh lệch thu chi: ${formatMoney(data.cash_flow.net_cash_flow)}\n${netShare}%`" :style="{ width: netShare + '%', background: '#179a78' }" /></div>
      </section>
      <section class="record-card rooms-panel" aria-labelledby="rooms-title">
        <header>
          <div><h2 class="chart-kicker">Tình hình hiện tại</h2><h3 id="rooms-title">Phòng ở</h3></div>
          <RouterLink class="rooms-action" to="/owner/rooms">Quản lý phòng <WorkspaceIcon name="arrow-right" /></RouterLink>
        </header>
        <div class="rooms-summary">
          <div>
            <p class="room-count"><strong v-count-up="data.rooms.total_count">{{ data.rooms.total_count }}</strong> phòng</p>
            <div class="dashboard-meter" aria-hidden="true"><span v-for="(item, index) in slices" :key="item.key" v-grow="{ value: 1, axis: 'x', delay: index * 40 }" v-chart-tooltip="`${item.label}: ${item.count} phòng · ${item.percent}%`" :style="{ width: item.percent + '%', background: item.color }" /></div>
            <ul class="dashboard-legend rooms-legend">
              <li v-for="item in rooms" :key="item.key">
                <RouterLink v-if="item.key === 'vacant'" class="rooms-legend-link" to="/owner/rooms">
                  <span class="legend-item"><i :style="{ background: item.color }" aria-hidden="true" />{{ item.label }}</span>
                  <span class="rooms-legend-count"><strong v-count-up="item.count">{{ item.count }}</strong> phòng</span>
                </RouterLink>
                <template v-else>
                  <span class="legend-item"><i :style="{ background: item.color }" aria-hidden="true" />{{ item.label }}</span>
                  <span class="rooms-legend-count"><strong v-count-up="item.count">{{ item.count }}</strong> phòng</span>
                </template>
              </li>
            </ul>
          </div>
          <div v-sweep="data.month + rooms.map(item => item.count).join(',')" class="rooms-ring" :style="{ background: ringBackground }" aria-hidden="true">
            <span v-for="slice in slices.filter(item => item.percent >= 5)" :key="slice.key" :class="{ 'rooms-ring-label--light': slice.key !== 'occupied' }" :style="{ left: slice.x + '%', top: slice.y + '%' }" v-count-up="`${Math.round(slice.percent)}%`">{{ Math.round(slice.percent) }}%</span>
          </div>
        </div>
      </section>
    </div>
    <div class="chart-grid chart-grid-secondary">
      <DashboardInvoiceChart :month="invoicePeriod.month" :summary="invoicePeriod.summary" :closed-period="invoicePeriod.month !== data.month" />
      <section class="record-card tracking-panel" aria-labelledby="tracking-title">
        <span class="chart-kicker">Mọi kỳ</span>
        <h2 id="tracking-title">Cần theo dõi</h2>
        <dl class="record-facts">
          <div><dt><RouterLink class="finance-negative" to="/owner/receivables?due_status=overdue"><WorkspaceIcon name="warning" /> <span>Công nợ quá hạn</span></RouterLink></dt><dd class="finance-negative" v-count-up="formatMoney(data.receivables.overdue_amount ?? '0.00')">{{ formatMoney(data.receivables.overdue_amount ?? '0.00') }}</dd></div>
          <div><dt><RouterLink class="tracking-repairs" to="/owner/maintenance"><WorkspaceIcon name="repair" /> <span>Yêu cầu sửa chữa đang mở</span></RouterLink></dt><dd class="tracking-repairs" v-count-up="`${data.maintenance.open_count} yêu cầu`">{{ data.maintenance.open_count }} yêu cầu</dd></div>
        </dl>
      </section>
    </div>
    <h2 id="charts-title" class="trend-heading">Thống kê trực quan</h2>
    <details class="workflow-disclosure">
      <summary>Xem thêm thống kê</summary>
      <div class="workflow-disclosure-body">
        <DashboardTrendChart :month="data.month" :series="data.monthly_series ?? []" />
        <p class="help-text">Phòng bảo trì được tính riêng, kể cả khi còn người cư trú.</p>
      </div>
    </details>
  </section>
</template>

<style scoped>
.dashboard-charts { margin-bottom: 12px; }
.chart-grid { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1.2fr); gap: 14px; }
.chart-grid-secondary { margin-top: 14px; grid-template-columns: minmax(0, 1.2fr) minmax(0, 1fr); }
.chart-grid > .record-card { min-width: 0; padding: clamp(16px, 2.5vw, 27px); }
.chart-grid h2, .chart-grid h3 { margin: 4px 0 10px; font-size: 19px; letter-spacing: -.022em; line-height: 1.35; }
.chart-grid h2.chart-kicker { margin: 0; font-size: 11px; line-height: inherit; letter-spacing: .13em; }
.chart-grid .dashboard-meter { height: 12px; }
.chart-grid .dashboard-meter span + span { box-shadow: inset 1px 0 rgb(255 255 255 / 88%); }
.rooms-panel > header { margin-bottom: 0; align-items: flex-start; }
.rooms-action { display: inline-flex; align-items: center; gap: 5px; flex: none; min-height: 40px; padding: 6px 12px; border: 1px solid var(--color-input-border); border-radius: var(--radius-control); color: var(--color-primary); font-size: 13px; text-decoration: none; font-weight: 650; }
.rooms-action:hover { background: var(--color-primary-soft); }
.finance-heading, .finance-current, .finance-comparison { display: flex; align-items: center; gap: 8px; }
.finance-heading { flex-wrap: wrap; margin: 5px 0 8px; }
.finance-heading h2 { margin: 0; }
.finance-current { min-height: 58px; justify-content: space-between; }
.finance-comparison { font-size: 12px; color: var(--color-muted); }
.finance-change { padding: 3px 7px; border-radius: 6px; background: #e1f6ed; color: #126149; }
.finance-change--down { background: #fbeceb; color: #9d3834; }
.finance-amount { display: inline-flex; align-items: center; min-height: 44px; color: var(--color-action); text-decoration-thickness: 1px; }
.finance-amount:focus-visible { outline-color: var(--color-action); }
.finance-amount strong, .room-count strong { font-size: clamp(27px, 3.2vw, 45px); line-height: 1.2; letter-spacing: -.05em; font-variant-numeric: tabular-nums; overflow-wrap: anywhere; }
.finance-sparkline { color: #2a58a6; width: clamp(62px, 11vw, 145px); flex: none; }
.finance-meter.dashboard-meter { height: 8px; margin: 3px 0 0; }
.finance-positive { color: #126149; }
.finance-negative { color: #9d3834; }
.rooms-summary { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: clamp(12px, 2vw, 24px); align-items: center; margin-top: 13px; }
.room-count { margin: 0 0 8px; }
.rooms-legend { gap: 9px 16px; }
.rooms-legend li { display: grid; align-content: start; gap: 0; }
.rooms-legend-link { display: grid; color: inherit; text-decoration: none; }
.rooms-legend-link:hover .legend-item { text-decoration: underline; }
.rooms-legend-count { padding-left: 15px; font-size: 14px; }
.rooms-ring { position: relative; width: clamp(88px, 11vw, 135px); aspect-ratio: 1; border-radius: 50%; }
.rooms-ring::before { content: ''; position: absolute; inset: 23%; border-radius: inherit; background: var(--color-surface); }
.rooms-ring > span { position: absolute; transform: translate(-50%, -50%); color: #fff; font-size: clamp(9px, .8vw, 12px); font-weight: 650; white-space: nowrap; }
.rooms-ring > .rooms-ring-label--light { color: #342007; }
.record-facts { gap: 0; margin: 12px 0 0; }
.record-facts > div { padding: 8px 0; border-bottom: 1px solid var(--color-border); }
.finance-panel .record-facts > div:last-child { border: 0; }
.record-facts dd { font-weight: 650; }
.tracking-panel .record-facts > div { align-items: center; padding: 4px 0; }
.tracking-panel a { display: inline-flex; align-items: center; gap: 9px; min-height: 36px; text-decoration-color: transparent; }
.tracking-panel a span { color: var(--color-text); }
.tracking-repairs { color: #805719; }
.tracking-panel dd { text-align: right; }
.tracking-panel a:hover, .tracking-panel a:focus-visible { text-decoration-color: currentColor; }
.trend-heading { margin: 18px 0 10px; }
@media (max-width: 840px) { .chart-grid, .chart-grid-secondary { grid-template-columns: minmax(0, 1fr); } }
@media (max-width: 420px) { .rooms-legend { gap: 7px; } }
@media (pointer: coarse) { .tracking-panel a { min-height: 44px; } }
</style>
