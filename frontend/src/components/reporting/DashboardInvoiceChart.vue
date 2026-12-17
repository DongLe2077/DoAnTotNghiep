<script setup lang="ts">
import { vCountUp, vGrow, vChartTooltip } from '@/lib/data-motion'
import { computed } from 'vue'
import { chartMonth, chartPercent } from '@/lib/charts'
import type { InvoiceSummary } from '@/types/reporting'

const props = defineProps<{ month: string; summary: InvoiceSummary; closedPeriod?: boolean }>()
const segments = computed(() => [
  { key: 'paid', label: 'Đã thu đủ', count: props.summary.paid_count, color: '#179a78' },
  { key: 'partially_paid', label: 'Thu một phần', count: props.summary.partially_paid_count, color: '#d4a62f' },
  { key: 'unpaid', label: 'Chưa thu', count: props.summary.unpaid_count, color: '#d94b46' },
  { key: 'cancelled', label: 'Đã hủy', count: props.summary.cancelled_count ?? 0, color: '#88919d' },
  { key: 'inconsistent', label: 'Cần đối chiếu', count: props.summary.inconsistent_count, color: '#885495' },
].map(item => ({ ...item, percent: chartPercent(BigInt(item.count), BigInt(props.summary.invoice_count)) })))
</script>

<template>
  <article class="record-card invoice-chart" aria-label="Trạng thái hóa đơn">
    <span class="chart-kicker">Hóa đơn · {{ chartMonth(month) }}</span>
    <div class="invoice-progress-heading">
      <h2>Tiến độ thu tiền</h2>
      <p><strong v-count-up="`${summary.paid_count} / ${summary.invoice_count}`">{{ summary.paid_count }} / {{ summary.invoice_count }}</strong> hóa đơn đã thu đủ</p>
    </div>
    <div class="dashboard-meter" aria-hidden="true"><span v-for="(segment, index) in segments.filter(item => item.count > 0)" :key="segment.key" v-grow="{ value: 1, axis: 'x', delay: index * 40 }" v-chart-tooltip="`${segment.label}: ${segment.count} · ${segment.percent}%`" :style="{ width: segment.percent + '%', background: segment.color }" /></div>
    <ul class="dashboard-legend">
      <li v-for="segment in segments" :key="segment.key">
        <RouterLink class="legend-item" :to="{ path: '/owner/invoices', query: { billing_month: month, payment_status: segment.key } }">
          <i :style="{ background: segment.color }" aria-hidden="true" />{{ segment.label }} <strong v-count-up="segment.count">{{ segment.count }}</strong>
        </RouterLink>
      </li>
    </ul>
    <p v-if="closedPeriod" class="help-text">Đang xem kỳ hóa đơn đã kết thúc gần nhất.</p>
    <p v-if="!summary.invoice_count" class="help-text">Chưa có hóa đơn kỳ này.</p>
  </article>
</template>

<style scoped>
.invoice-progress-heading { display: flex; justify-content: space-between; align-items: baseline; flex-wrap: wrap; gap: 0 12px; margin: 4px 0 9px; }
.invoice-progress-heading h2 { margin: 0; }
.invoice-progress-heading p { margin: 0; font-size: 13px; color: var(--color-muted); }
.invoice-progress-heading strong { color: var(--color-text); }
</style>
