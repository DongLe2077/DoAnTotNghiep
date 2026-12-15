<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import PaymentDetailDialog from '@/components/billing/PaymentDetailDialog.vue'
import PdfDownloadButton from '@/components/billing/PdfDownloadButton.vue'
import OwnerPager from '@/components/owner/OwnerPager.vue'
import RemotePicker from '@/components/owner/RemotePicker.vue'
import UiBadge from '@/components/ui/UiBadge.vue'
import UiButton from '@/components/ui/UiButton.vue'
import UiNotice from '@/components/ui/UiNotice.vue'
import UiPageState from '@/components/ui/UiPageState.vue'
import WorkspaceIcon from '@/components/ui/WorkspaceIcon.vue'
import { useOwnerList } from '@/composables/useOwnerApi'
import { api, toApiError } from '@/lib/api'
import { formatMoney } from '@/lib/format'
import { formatDateTime } from '@/lib/notifications'
import { selectedProperty } from '@/lib/property-selection'
import { useAuthStore } from '@/stores/auth'
import type { Payment } from '@/types/billing'
import './invoice-register.css'

const route = useRoute(), router = useRouter(), auth = useAuthStore()
const method = ref(''), receiptState = ref(''), from = ref(''), until = ref('')
const rooms = ref<number[]>([]), groups = ref<number[]>([]), pickerOpen = ref(false)
const paymentId = ref<number | null>(null), success = ref(''), exportError = ref(''), exporting = ref(false)
const invoiceId = computed(() => {
  const value = route.query.invoice_id
  if (typeof value !== 'string' || !/^[1-9]\d*$/.test(value)) return undefined
  const id = Number(value)
  return Number.isSafeInteger(id) ? id : undefined
})
const { items, loading, loadError, page, lastPage, total, load } = useOwnerList<Payment>('/payments')
const fileType = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
let exportRequest: AbortController | null = null
let appliedFilters: Record<string, string | number> = {}

function filter() {
  appliedFilters = {
    ...(invoiceId.value ? { invoice_id: invoiceId.value } : {}),
    ...(method.value ? { payment_method: method.value } : {}),
    ...(receiptState.value ? { status: receiptState.value } : {}),
    ...(from.value ? { paid_from: from.value + ' 00:00:00' } : {}),
    ...(until.value ? { paid_until: until.value + ' 23:59:59' } : {}),
    ...(rooms.value[0] ? { room_id: rooms.value[0] } : {}),
    ...(groups.value[0] ? { rental_group_id: groups.value[0] } : {}),
  }
  exportError.value = ''
  pickerOpen.value = false
  void load(1, appliedFilters)
}

function reset() {
  method.value = ''; receiptState.value = ''; from.value = ''; until.value = ''
  rooms.value = []; groups.value = []
  if (invoiceId.value) void router.replace({ path: route.path })
  else filter()
}

function paymentMethod(payment: Payment) {
  return payment.payment_method === 'cash' ? 'Tiền mặt' : 'Chuyển khoản'
}

function corrected() {
  success.value = 'Đã sửa sai phiếu thu. Phiếu gốc được giữ để đối chiếu.'
  void load()
}

async function exportExcel() {
  if (exportRequest || loading.value) return
  const scope = { user: auth.user?.id, property: selectedProperty() }
  const request = new AbortController()
  exportRequest = request
  exporting.value = true
  exportError.value = ''
  try {
    const result = await api.get<Blob>('/owner/payments/export', {
      params: appliedFilters, responseType: 'blob', timeout: 60_000, signal: request.signal,
    })
    if (request.signal.aborted || scope.user !== auth.user?.id || scope.property !== selectedProperty()) return
    if (!String(result.headers['content-type']).startsWith(fileType)) throw new Error('Invalid workbook format')
    const url = URL.createObjectURL(result.data)
    const link = document.createElement('a')
    link.href = url
    link.download = 'lich-su-thu-tien.xlsx'
    document.body.appendChild(link)
    link.click()
    link.remove()
    window.setTimeout(() => URL.revokeObjectURL(url), 60_000)
  } catch (caught) {
    if (!request.signal.aborted) exportError.value = toApiError(caught).message
  } finally {
    exportRequest = null
    exporting.value = false
  }
}
watch(invoiceId, filter, { immediate: true })
onBeforeUnmount(() => exportRequest?.abort())
</script>

<template>
  <section class="management-page payment-register">
    <header class="management-header billing-heading">
      <div>
        <h1><WorkspaceIcon name="receipt" />Lịch sử thu tiền hóa đơn</h1>
        <p>Đối chiếu từng lần thu bằng tiền mặt hoặc chuyển khoản.</p>
      </div>
      <div class="button-row">
        <UiButton variant="secondary" :loading="exporting" :disabled="loading || !!loadError" @click="exportExcel"><WorkspaceIcon name="invoice" />Xuất Excel</UiButton>
        <RouterLink class="rb7-action" :to="{ path: '/owner/invoices', query: { collectible: '1' } }"><WorkspaceIcon name="plus" />Lập phiếu thu mới</RouterLink>
      </div>
    </header>
    <UiNotice v-if="success" tone="success">{{ success }}</UiNotice>
    <UiNotice v-if="exportError" tone="danger">{{ exportError }}</UiNotice>
    <p v-if="invoiceId" class="billing-context">Đang xem phiếu thu của hóa đơn {{ items[0]?.invoice_number || '#' + invoiceId }}. <RouterLink to="/owner/payments">Xem tất cả lần thu</RouterLink></p>

    <form class="billing-panel payment-filters" @submit.prevent="filter">
      <label>Từ ngày<input v-model="from" type="date" lang="vi" class="ui-input" min="1000-01-01" :max="until || undefined" /></label>
      <label>Đến ngày<input v-model="until" type="date" lang="vi" class="ui-input" :min="from || '1000-01-01'" /></label>
      <label>Hình thức<select v-model="method" class="ui-select"><option value="">Tất cả</option><option value="cash">Tiền mặt</option><option value="bank_transfer">Chuyển khoản</option></select></label>
      <label>Trạng thái<select v-model="receiptState" class="ui-select"><option value="">Tất cả</option><option value="active">Có hiệu lực</option><option value="voided">Đã hủy ghi nhận</option></select></label>
      <UiButton variant="secondary" :aria-expanded="pickerOpen" aria-controls="payment-extra-filters" @click="pickerOpen = !pickerOpen">
        <WorkspaceIcon name="search" />Chọn phòng / nhóm<span v-if="rooms.length || groups.length" aria-label="Đang áp dụng">•</span>
      </UiButton>
      <UiButton type="submit" :loading="loading"><WorkspaceIcon name="settings" />Lọc lần thu</UiButton>
      <UiButton variant="ghost" @click="reset">Đặt lại</UiButton>
      <div v-if="pickerOpen" id="payment-extra-filters" class="billing-extra-filters">
        <RemotePicker v-model="rooms" label="Phòng" path="/rooms" label-key="room_number" />
        <RemotePicker v-model="groups" label="Nhóm thuê" path="/rental-groups" label-key="group_code" />
      </div>
    </form>

    <UiPageState v-if="loading" kind="loading" skeleton="cards" />
    <UiPageState v-else-if="loadError" kind="error" :description="loadError"><UiButton @click="load()">Tải lại</UiButton></UiPageState>
    <UiPageState v-else-if="!items.length" title="Chưa có lần thu phù hợp" description="Tiền hóa đơn chỉ xuất hiện khi bạn xác nhận thực nhận tiền." />
    <div v-else class="payment-cards ledger-register">
      <div class="operations-list-heading"><h2>Danh sách phiếu thu</h2><span>{{ total }} phiếu theo bộ lọc</span></div>
      <article v-for="payment in items" :key="payment.id" class="billing-panel payment-card">
        <header>
          <div>
            <div class="payment-card-title"><h2>{{ payment.receipt_number }} · Phòng {{ payment.room.room_number }}</h2><UiBadge :tone="payment.status === 'voided' ? 'neutral' : 'success'">{{ payment.status === 'voided' ? 'Đã hủy ghi nhận' : 'Có hiệu lực' }}</UiBadge></div>
            <p>Mã: <RouterLink :to="`/owner/invoices/${payment.invoice_id}`" :aria-label="`Xem hóa đơn ${payment.invoice_number}`">{{ payment.invoice_number }}</RouterLink></p>
          </div>
          <div class="payment-card-amount" :class="{ 'payment-card-amount--voided': payment.status === 'voided' }"><span>{{ payment.status === 'voided' ? 'Số tiền đã hủy' : 'Số tiền đã thu' }}</span><strong>{{ formatMoney(payment.amount) }}</strong></div>
        </header>
        <dl class="payment-facts">
          <div><dt><WorkspaceIcon name="calendar" />Thời gian nhận</dt><dd>{{ formatDateTime(payment.paid_at) }}</dd></div>
          <div><dt><WorkspaceIcon name="wallet" />Hình thức</dt><dd><UiBadge :tone="payment.payment_method === 'cash' ? 'warning' : 'info'">{{ paymentMethod(payment) }}</UiBadge></dd></div>
          <div><dt><WorkspaceIcon name="person" />Người ghi nhận</dt><dd>{{ payment.source === 'payos' ? 'payOS' : payment.recorded_by_name || '—' }}</dd></div>
          <div><dt><WorkspaceIcon name="invoice" />Nội dung</dt><dd>Thanh toán hóa đơn kỳ {{ payment.billing_month.split('-').reverse().join('/') }}</dd></div>
        </dl>
        <p v-if="payment.replaces_payment_id" class="payment-correction">Thay thế PT-{{ payment.replaces_payment_id }}.</p>
        <p v-if="payment.correction?.replacement_payment_id" class="payment-correction">Đã có phiếu thay thế PT-{{ payment.correction.replacement_payment_id }}.</p>
        <footer>
          <UiButton variant="secondary" :aria-label="`Chi tiết ${payment.receipt_number}`" @click="paymentId = payment.id">Xem phiếu thu</UiButton>
          <PdfDownloadButton :path="`/owner/payments/${payment.id}/pdf`" :filename="`phieu-thu-${payment.id}.pdf`" label="In PDF" />
        </footer>
      </article>
    </div>
    <OwnerPager v-if="!loadError && total" :page="page" :last-page="lastPage" :total="total" :loading="loading" @change="load($event)" />
    <PaymentDetailDialog :payment-id="paymentId" @close="paymentId = null" @changed="corrected" />
  </section>
</template>
