<script setup lang="ts">
import { useConfirmWave } from '@/composables/useConfirmWave'
const { waveState, showSuccess } = useConfirmWave()
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import UiButton from '@/components/ui/UiButton.vue'
import PaymentLoadingOverlay from '@/components/billing/PaymentLoadingOverlay.vue'
import UiNotice from '@/components/ui/UiNotice.vue'
import PdfDownloadButton from '@/components/billing/PdfDownloadButton.vue'
import PayosTransferDetails from '@/components/billing/PayosTransferDetails.vue'
import { useTenantApi } from '@/composables/useTenantApi'
import type { Invoice, PayosTransferInstructions } from '@/types/billing'
import { formatMoney } from '@/lib/format'

interface CheckoutState {
  status: 'idle' | 'pending' | 'paid' | 'review' | 'expired' | 'stale' | 'queued_for_deletion'
  checkout_url: string | null
  can_start: boolean
  payment_id: number | null
  qr: PayosTransferInstructions | null
}

const props = defineProps<{ invoice: Invoice; returning?: boolean; standalone?: boolean }>()
const emit = defineEmits<{ confirmed: [] }>()
const client = useTenantApi()
const router = useRouter()
const state = ref<CheckoutState | null>(null)
const unavailable = ref(false)
const checking = ref(false)
const endpoint = `/invoices/${props.invoice.id}/payos`
const fallback = computed(() => {
  const url = state.value?.checkout_url
  return !unavailable.value && url?.startsWith('https://pay.payos.vn/web/') ? url : null
})
const paymentId = computed(() => state.value?.payment_id ?? null)
let timer: number | undefined
let disposed = false
let lastConfirmed: number | null = null

async function accept(next: CheckoutState) {
  state.value = next
  if (next.payment_id && next.payment_id !== lastConfirmed && !props.invoice.payments?.some(payment => payment.id === next.payment_id)) {
    lastConfirmed = next.payment_id
    await showSuccess()
    if (!disposed) emit('confirmed')
  }
}

function scheduleCheck() {
  window.clearTimeout(timer)
  if (!disposed && document.visibilityState === 'visible' && (state.value?.status === 'pending' || (!state.value && props.returning))) {
    timer = window.setTimeout(() => void check(), 4000)
  }
}

async function check() {
  if (checking.value || client.busy.value || disposed) return
  checking.value = true
  try {
    const { data } = await client.get<{ data: CheckoutState }>(endpoint)
    if (!disposed) { unavailable.value = false; accept(data) }
  } catch {
    if (!disposed) unavailable.value = true
  } finally {
    checking.value = false
    scheduleCheck()
  }
}

async function start() {
  if (checking.value || client.busy.value || disposed) return
  const destination = { name: 'tenant-invoice-checkout', params: { id: props.invoice.id } }
  if (!props.standalone && fallback.value) {
    await router.push(destination)
    return
  }
  try {
    const { data } = await client.post<{ data: CheckoutState }>(endpoint, {})
    if (disposed) return
    unavailable.value = false
    accept(data)
    if (!props.standalone && data.status === 'pending' && (data.qr || data.checkout_url)) {
      // Let the request overlay fade away before the checkout screen replaces it.
      await new Promise<void>(resolve => setTimeout(resolve, 250))
      if (!disposed) await router.push(destination)
    }
  } catch {
    // Keep the current state visible. The user can retry the same checkout.
  } finally {
    scheduleCheck()
  }
}

function visibilityChanged() {
  if (document.visibilityState === 'visible') void check()
  else window.clearTimeout(timer)
}

onMounted(() => {
  document.addEventListener('visibilitychange', visibilityChanged)
  void check()
})
onBeforeUnmount(() => {
  disposed = true
  window.clearTimeout(timer)
  document.removeEventListener('visibilitychange', visibilityChanged)
})
</script>

<template>
  <PaymentLoadingOverlay :active="checking || client.busy.value" />
  <UiButton v-if="waveState === 'success'" confirm-state="success" aria-label="Chuyển khoản thành công">Đã nhận chuyển khoản</UiButton>
  <div class="payos-checkout">
    <UiNotice v-if="state?.status === 'queued_for_deletion'" tone="warning" title="Hóa đơn đang chờ xóa">
      Vui lòng liên hệ chủ trọ trước khi chuyển khoản.
    </UiNotice>
    <UiNotice v-else-if="state?.status === 'review'" tone="warning" title="Cần đối chiếu chuyển khoản">
      Chủ trọ cần kiểm tra giao dịch này. Nếu đã chuyển tiền, hãy liên hệ chủ trọ trước khi thanh toán lại.
    </UiNotice>
    <UiNotice v-else-if="state?.status === 'stale'" tone="warning" title="Hóa đơn đã thay đổi">
      Link cũ sẽ hết hạn. Nếu bạn đã dùng link đó để chuyển tiền, hãy liên hệ chủ trọ để đối chiếu.
    </UiNotice>
    <UiNotice v-else-if="state?.status === 'expired'" tone="info" title="Link thanh toán đã hết hạn">
      Nếu bạn chưa chuyển tiền, hãy tạo link mới. Nếu đã chuyển, hãy liên hệ chủ trọ để đối chiếu.
    </UiNotice>
    <UiNotice v-else-if="standalone && (state?.status === 'paid' || invoice.payment_status === 'paid')" class="checkout-success" tone="success" title="Đã thanh toán">
      <p v-if="invoice.payment_status === 'paid'" class="checkout-success-amount"><strong>{{ formatMoney(invoice.paid_amount) }}</strong></p>
      <p class="checkout-success-copy">Hóa đơn đã được cập nhật.</p>
    </UiNotice>
    <UiNotice v-else-if="!unavailable && (state?.status === 'pending' || (returning && !state))" tone="info" title="Đang chờ thanh toán">
      Sau khi ngân hàng xác nhận, hóa đơn sẽ tự cập nhật tại đây.
    </UiNotice>
    <p v-else-if="!state && !unavailable" class="help-text checkout-loading" role="status">Đang tải phương thức thanh toán…</p>
    <p v-if="unavailable" class="help-text" role="status">Chưa kiểm tra được trạng thái payOS. <UiButton variant="ghost" :loading="checking" @click="check">{{ checking ? 'Đang kiểm tra…' : 'Kiểm tra lại' }}</UiButton></p>
    <p v-if="client.error.value" class="form-error" role="alert">{{ client.error.value }}</p>
    <template v-if="standalone">
      <PayosTransferDetails v-if="state?.status === 'pending' && state.qr && !unavailable" :qr="state.qr" @expired="check" />
      <p v-else-if="fallback && state?.status === 'pending'" class="help-text">
        Phiên này chưa có mã QR trong RentBase.
        <a class="record-link" :href="fallback" target="_blank" rel="noopener noreferrer">Mở trang payOS</a>
      </p>
      <PdfDownloadButton v-if="paymentId && state?.status === 'paid'" :path="`/tenant/invoices/${invoice.id}/payments/${paymentId}/pdf`"
        :filename="`phieu-thu-${paymentId}.pdf`" label="Tải phiếu thu" primary />
    </template>
    <UiButton v-if="state?.can_start && !unavailable && (!standalone || (!state.qr && !fallback))"
      :loading="client.busy.value" :disabled="checking" @click="start">
      {{ client.busy.value ? 'Đang tạo mã thanh toán…' : fallback ? 'Mở lại trang thanh toán' : state.status === 'expired' ? 'Tạo mã QR mới' : 'Thanh toán qua ngân hàng' }}
    </UiButton>
  </div>
</template>

<style scoped>
/* Hallmark · built: RentBase · redesign: polish · scope: app · theme: existing tokens */
/* Critique: distinguish the confirmed result and amount within the existing notice and receipt flow. */
.payos-checkout { margin-bottom: 16px; }
.checkout-loading { min-height: 44px; }
.checkout-success { position: relative; align-items: center; gap: 16px; padding: 24px; }
.checkout-success :deep(> svg) { width: 44px; height: 44px; margin: 0; }
.checkout-success :deep(> div > strong) { margin-bottom: 8px; font-size: 18px; line-height: 1.4; }
.checkout-success-amount { margin: 0; font-size: clamp(24px, 5vw, 32px); line-height: 1.25; font-variant-numeric: tabular-nums; }
.checkout-success-amount strong { font-weight: 650; }
.checkout-success-copy { margin: 8px 0 0; font-size: 14px; line-height: 1.6; }
.checkout-success ~ .ui-button { margin-top: 20px; }
.checkout-success ~ .ui-button:focus-visible { outline: 2px solid var(--color-focus); outline-offset: 4px; }
.checkout-success ~ .ui-button:active:not(:disabled) { transform: translateY(1px); }
@media (prefers-reduced-motion: no-preference) {
  .checkout-success::after { content: ''; position: absolute; left: 24px; top: calc(50% - 22px); width: 44px; height: 44px; border: 1px solid currentColor; border-radius: 50%; pointer-events: none; animation: checkout-confirm-wave 1s ease-out both; }
  .checkout-success :deep(> svg path) { stroke-dasharray: 16; animation: checkout-confirm-check 300ms ease-out both; }
}
@keyframes checkout-confirm-wave { from { transform: scale(0.65); opacity: 0.65; } to { transform: scale(1.7); opacity: 0; } }
@keyframes checkout-confirm-check { from { stroke-dashoffset: 16; } to { stroke-dashoffset: 0; } }
@media (max-width: 480px) {
  .checkout-success { padding: 20px; gap: 12px; }
  .checkout-success::after { left: 20px; }
  .checkout-success ~ .ui-button { width: 100%; }
}
</style>
