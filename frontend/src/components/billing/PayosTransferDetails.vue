<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import QRCode from 'qrcode'
import UiButton from '@/components/ui/UiButton.vue'
import { formatMoney } from '@/lib/format'
import { formatDateTime } from '@/lib/notifications'
import type { PayosTransferInstructions } from '@/types/billing'

const props = defineProps<{ qr: PayosTransferInstructions }>()
const emit = defineEmits<{ expired: [] }>()
const image = ref('')
const imageError = ref(false)
const copyMessage = ref('')
const now = ref(Date.now())
let clock: number | undefined
const remaining = computed(() => Math.max(0, Math.ceil((Date.parse(props.qr.expires_at) - now.value) / 1000) || 0))
const countdown = computed(() => {
  const minutes = Math.floor(remaining.value / 60)
  return `${minutes}:${String(remaining.value % 60).padStart(2, '0')}`
})
const bank = computed(() => props.qr.bank_bin === '970422' ? 'MB Bank' : `BIN ${props.qr.bank_bin}`)
const fields = computed(() => [
  { label: 'Ngân hàng', value: bank.value },
  { label: 'Chủ tài khoản', value: props.qr.account_name },
  { label: 'Số tài khoản', value: props.qr.account_number, copy: props.qr.account_number },
  { label: 'Số tiền', value: formatMoney(String(props.qr.amount)), copy: String(props.qr.amount) },
  { label: 'Nội dung chuyển khoản', value: props.qr.description, copy: props.qr.description },
])

watch(() => props.qr.payload, async (payload, _, onCleanup) => {
  let current = true
  onCleanup(() => { current = false })
  image.value = ''
  imageError.value = false
  copyMessage.value = ''
  try {
    const png = await QRCode.toDataURL(payload, { errorCorrectionLevel: 'M', margin: 4, scale: 8 })
    if (current) image.value = png
  } catch {
    if (current) imageError.value = true
  }
}, { immediate: true })

watch(() => props.qr.expires_at, () => {
  window.clearInterval(clock)
  function tick() {
    now.value = Date.now()
    if (!remaining.value) {
      window.clearInterval(clock)
      emit('expired')
    }
  }
  clock = window.setInterval(tick, 1000)
  tick()
}, { immediate: true })

onBeforeUnmount(() => window.clearInterval(clock))

async function copy(label: string, value: string) {
  try {
    await navigator.clipboard.writeText(value)
    copyMessage.value = `Đã sao chép ${label.toLowerCase()}.`
  } catch {
    copyMessage.value = 'Không sao chép được. Bạn có thể chọn và sao chép nội dung trên màn hình.'
  }
}
</script>

<template>
  <div v-if="remaining" class="record-card transfer-card">
    <header class="transfer-heading">
      <div>
        <h2>Quét mã VietQR</h2>
        <p class="help-text">Mở ứng dụng ngân hàng hoặc chuyển khoản theo thông tin bên dưới.</p>
      </div>
      <span class="transfer-countdown" :title="`Hết hạn lúc ${formatDateTime(qr.expires_at)}`">Còn {{ countdown }}</span>
    </header>
    <div class="transfer-grid">
      <div class="transfer-qr">
        <img v-if="image" :src="image" alt="Mã VietQR thanh toán hóa đơn" width="256" height="256" />
        <p v-else class="help-text" role="status">{{ imageError ? 'Không hiển thị được QR. Hãy dùng thông tin chuyển khoản bên cạnh.' : 'Đang tạo ảnh QR…' }}</p>
        <a v-if="image" :href="image" download="rentbase-vietqr.png" class="record-link">Lưu ảnh QR</a>
      </div>
      <div>
        <dl class="transfer-fields">
          <div v-for="field in fields" :key="field.label" class="transfer-field">
            <dt>{{ field.label }}</dt>
            <dd>{{ field.value }}</dd>
            <UiButton v-if="field.copy" variant="secondary" :aria-label="`Sao chép ${field.label.toLowerCase()}`"
              @click="copy(field.label, field.copy)">Sao chép</UiButton>
          </div>
        </dl>
        <p class="help-text">Nhập đúng số tiền và nội dung để RentBase đối chiếu giao dịch.</p>
        <p v-if="copyMessage" class="help-text" role="status">{{ copyMessage }}</p>
      </div>
    </div>
  </div>
  <p v-else class="help-text" role="status">Mã QR đã hết hạn. Đang kiểm tra lại giao dịch.</p>
</template>

<style scoped>
.transfer-card { margin-block: 16px; }
.transfer-heading, .transfer-grid { display: grid; gap: 20px; }
.transfer-heading { grid-template-columns: minmax(0, 1fr) auto; align-items: start; }
.transfer-heading h2 { margin: 0; }
.transfer-countdown {
  padding: 6px 12px;
  border-radius: var(--radius-control);
  background: var(--color-primary-soft);
  color: var(--color-primary);
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
}
.transfer-grid { grid-template-columns: minmax(0, 17rem) minmax(0, 1fr); align-items: start; }
.transfer-qr { display: grid; justify-items: center; gap: 10px; }
.transfer-qr img { display: block; width: min(100%, 256px); height: auto; background: #fff; image-rendering: pixelated; }
.transfer-fields { margin: 0; }
.transfer-field {
  display: grid;
  grid-template-columns: minmax(0, 1fr) auto;
  column-gap: 12px;
  padding-block: 8px;
  border-bottom: 1px solid var(--color-border);
}
.transfer-field dt { grid-column: 1; font-size: .875rem; }
.transfer-field dd { grid-column: 1; margin: 0; font-weight: 650; overflow-wrap: anywhere; }
.transfer-field button { grid-area: 1 / 2 / 3; align-self: center; }
@media (max-width: 640px) {
  .transfer-grid { grid-template-columns: minmax(0, 1fr); }
  .transfer-qr { padding-block: 4px; }
  .transfer-heading { gap: 8px; }
}
</style>
