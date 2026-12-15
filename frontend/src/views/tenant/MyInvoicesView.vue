<script setup lang="ts">
import { useLiveRefresh } from '@/composables/useLiveRefresh'
import { computed, nextTick, ref, watch } from 'vue'
import { onBeforeRouteLeave, useRoute, useRouter } from 'vue-router'
import PdfDownloadButton from '@/components/billing/PdfDownloadButton.vue'
import UiButton from '@/components/ui/UiButton.vue'
import UiBadge from '@/components/ui/UiBadge.vue'
import UiPageState from '@/components/ui/UiPageState.vue'
import WorkspaceIcon from '@/components/ui/WorkspaceIcon.vue'
import OwnerPager from '@/components/owner/OwnerPager.vue'
import { useTenantList } from '@/composables/useTenantApi'
import { dueDateText, dueStatusLabel } from '@/lib/invoice-controls'
import { formatDate, formatMoney } from '@/lib/format'
import { tenantHasBalance, tenantPaymentLabel, tenantPaymentTone } from '@/types/tenant'
import type { Invoice, PaymentStatus } from '@/types/billing'

const paymentStatuses: PaymentStatus[] = ['unpaid', 'partially_paid', 'paid', 'cancelled', 'inconsistent']
const route = useRoute(), router = useRouter(), dueStatus = ref(''), month = ref(''), paymentStatus = ref<PaymentStatus | ''>('')
const q = ref('')
const hasFilters = ref(false)
const filtersOpen = ref(false)
const monthField = ref<HTMLInputElement | null>(null)
const listSection = ref<HTMLElement | null>(null)
const { items, page, lastPage, total, loading, error, load, refresh } = useTenantList<Invoice>('/invoices')
const appliedStatus = computed(() => {
  const value = paymentStatuses.find(status => status === route.query.payment_status)
  return value ? tenantPaymentLabel(value) : hasFilters.value ? 'Kết quả lọc' : 'Tất cả hóa đơn'
})
const appliedMonth = computed(() => {
  const value = route.query.billing_month
  return typeof value === 'string' && /^[1-9]\d{3}-(0[1-9]|1[0-2])$/.test(value) ? value : ''
})
const requestedPage = computed(() => {
  const next = typeof route.query.page === 'string' ? Number(route.query.page) : 1
  return Number.isSafeInteger(next) && next > 0 ? next : 1
})
function filters() {
  return {
    ...(dueStatus.value ? { due_status: dueStatus.value } : {}),
    ...(month.value ? { billing_month: month.value } : {}),
    ...(paymentStatus.value ? { payment_status: paymentStatus.value } : {}),
    ...(q.value.trim() ? { q: q.value.trim() } : {}),
  }
}
function filter() { const next = router.resolve({ path: route.path, query: filters() }); if (next.fullPath === route.fullPath) void load(1, filters()); else void router.replace(next.fullPath) }
async function selectMonth() {
  filtersOpen.value = true
  await nextTick()
  monthField.value?.focus()
}
function changePage(next: number) {
  void router.replace({ query: { ...route.query, page: next > 1 ? String(next) : undefined } })
}

const returnLocation = route.fullPath
const savedScroll = window.history.state?.tenantInvoiceScroll
let returnScroll: number | null = savedScroll?.path === returnLocation && typeof savedScroll.y === 'number' && Number.isFinite(savedScroll.y) ? savedScroll.y : null
onBeforeRouteLeave(to => {
  if (to.name === 'tenant-invoice' && listSection.value && window.history.state?.current === route.fullPath) {
    const y = -listSection.value.getBoundingClientRect().top
    window.history.replaceState({ ...window.history.state, tenantInvoiceScroll: { path: route.fullPath, y } }, '')
  }
})
watch(loading, busy => {
  if (!busy && returnScroll !== null && listSection.value && route.fullPath === returnLocation && !error.value) {
    // The connection banner can change the page height above the list after a retry.
    const top = window.scrollY + listSection.value.getBoundingClientRect().top + returnScroll
    window.scrollTo({ top, behavior: 'instant' })
    returnScroll = null
    window.history.replaceState({ ...window.history.state, tenantInvoiceScroll: null }, '')
  }
}, { flush: 'post' })
watch(() => route.query, query => {
  if (route.name !== 'tenant-invoices') return
  dueStatus.value = typeof query.due_status === 'string' && ['overdue', 'upcoming', 'not_set'].includes(query.due_status) ? query.due_status : ''
  month.value = appliedMonth.value
  paymentStatus.value = paymentStatuses.find(status => status === query.payment_status) ?? ''
  q.value = typeof query.q === 'string' ? query.q.trim().slice(0, 100) : ''
  filtersOpen.value = Boolean(dueStatus.value || month.value || paymentStatus.value)
  hasFilters.value = filtersOpen.value || Boolean(q.value)
  void load(requestedPage.value, filters())
}, { immediate: true })
useLiveRefresh('property', () => !loading.value ? refresh() : false)
</script>
<template>
  <section ref="listSection" class="tenant-activity tenant-invoice-list">
    <header class="activity-intro">
      <div><span class="activity-kicker"><WorkspaceIcon name="invoice" />Thanh toán tiền trọ</span><h1>Hóa đơn của tôi</h1><p>Theo dõi số tiền còn thiếu, lịch sử thanh toán và biên nhận của phòng.</p></div>
      <UiButton variant="secondary" :loading="loading" @click="load(requestedPage)"><WorkspaceIcon name="refresh" />Làm mới hóa đơn</UiButton>
    </header>
    <form class="activity-filters" aria-label="Bộ lọc hóa đơn" @submit.prevent="filter">
      <div class="activity-filter-bar">
        <button class="activity-filter-toggle" type="button" :aria-expanded="filtersOpen" aria-controls="tenant-invoice-filters" @click="filtersOpen = !filtersOpen">
          <WorkspaceIcon name="filter" />
          <span>Bộ lọc hóa đơn: <strong class="activity-filter-value">{{ appliedStatus }}<template v-if="!loading && !error"> ({{ total }})</template></strong></span>
          <span class="activity-chevron" aria-hidden="true"></span>
        </button>
        <button class="activity-period" type="button" :aria-expanded="filtersOpen" aria-controls="tenant-invoice-filters" @click="selectMonth">
          <WorkspaceIcon name="calendar" /><span>{{ appliedMonth ? `Tháng ${appliedMonth.slice(5)}/${appliedMonth.slice(0, 4)}` : 'Kỳ hóa đơn' }}</span><span class="activity-chevron" aria-hidden="true"></span>
        </button>
        <div class="activity-quick-search">
          <button type="submit" aria-label="Tìm hóa đơn"><WorkspaceIcon name="search" /></button>
          <input v-model="q" type="search" aria-label="Mã hóa đơn hoặc phòng" placeholder="Tìm nhanh theo mã hoặc phòng" maxlength="100" />
        </div>
        <RouterLink v-if="hasFilters" class="activity-plain" :to="route.path">Xóa bộ lọc</RouterLink>
      </div>
      <div v-show="filtersOpen" id="tenant-invoice-filters" class="activity-filter-fields">
        <label>Kỳ hóa đơn<input ref="monthField" v-model="month" type="month" class="ui-input" /></label>
        <label>Trạng thái<select v-model="paymentStatus" class="ui-select"><option value="">Tất cả</option><option v-for="status in paymentStatuses" :key="status" :value="status">{{ tenantPaymentLabel(status) }}</option></select></label>
        <label>Hạn thanh toán<select v-model="dueStatus" class="ui-select"><option value="">Tất cả</option><option value="overdue">Quá hạn</option><option value="upcoming">Chưa quá hạn</option><option value="not_set">Chưa đặt hạn</option></select></label>
        <UiButton type="submit" variant="secondary" :loading="loading">Lọc hóa đơn</UiButton>
      </div>
    </form>
    <UiPageState v-if="loading" kind="loading" skeleton="invoices" title="Đang tải hóa đơn…" />
    <UiPageState v-else-if="error" kind="error" :description="error"><UiButton @click="load(requestedPage)">Tải lại</UiButton></UiPageState>
    <UiPageState v-else-if="!items.length" title="Chưa có hóa đơn phù hợp" :description="hasFilters ? 'Xóa bộ lọc để xem tất cả hóa đơn của bạn.' : 'Hóa đơn sẽ xuất hiện khi chủ trọ cấp quyền xem cho bạn.'" />
    <div v-else class="activity-list">
      <article v-for="invoice in items" :key="invoice.id" class="activity-row invoice-row" :class="{ 'invoice-row--due': tenantHasBalance(invoice.payment_status), 'invoice-row--paid': invoice.payment_status === 'paid' }">
        <header>
          <h2><WorkspaceIcon name="room" />Phòng {{ invoice.room.room_number }} · Tháng {{ invoice.billing_month.slice(5) }}/{{ invoice.billing_month.slice(0, 4) }}</h2>
          <p>{{ invoice.invoice_number }}</p>
          <UiBadge :tone="tenantPaymentTone(invoice.payment_status)">{{ tenantPaymentLabel(invoice.payment_status) }}</UiBadge>
        </header>
        <div class="invoice-row-amount">
          <span>{{ tenantHasBalance(invoice.payment_status) ? 'Còn cần thanh toán' : 'Tổng hóa đơn' }}</span>
          <strong>{{ formatMoney(tenantHasBalance(invoice.payment_status) ? invoice.outstanding_amount : invoice.total_amount) }}</strong>
          <p v-if="tenantHasBalance(invoice.payment_status)" :class="{ 'invoice-overdue': invoice.due_status === 'overdue' }">
            <WorkspaceIcon name="clock" />{{ invoice.due_date ? `Hạn ${dueDateText(invoice.due_date)}` : 'Chưa đặt hạn' }}<template v-if="invoice.due_status === 'overdue'"> · {{ dueStatusLabel(invoice) }}</template>
          </p>
          <p v-else-if="invoice.payment_status === 'paid' && invoice.latest_paid_at"><WorkspaceIcon name="check-circle" />Đã hoàn thành {{ formatDate(invoice.latest_paid_at.slice(0, 10)) }}</p>
        </div>
        <footer class="activity-row-actions">
          <RouterLink class="record-link" :to="{ name: 'tenant-invoice', params: { id: invoice.id }, state: { tenantInvoiceList: route.fullPath } }">Xem hóa đơn và lịch sử thanh toán →</RouterLink>
          <RouterLink v-if="tenantHasBalance(invoice.payment_status)" class="activity-plain invoice-payment-link" :to="{ name: 'tenant-invoice', params: { id: invoice.id }, query: { payment: '1' }, state: { tenantInvoiceList: route.fullPath } }">Thanh toán ngay</RouterLink>
          <PdfDownloadButton v-else-if="invoice.payment_status === 'paid'" class="invoice-row-pdf" :path="`/tenant/invoices/${invoice.id}/pdf`" :filename="`hoa-don-${invoice.id}.pdf`" label="Tải hóa đơn PDF"><WorkspaceIcon name="invoice" /></PdfDownloadButton>
        </footer>
      </article>
    </div>
    <OwnerPager v-if="!error && lastPage > 1" :page="page" :last-page="lastPage" :total="total" :loading="loading" @change="changePage" />
  </section>
</template>

<style scoped src="./tenant-activity.css" />
