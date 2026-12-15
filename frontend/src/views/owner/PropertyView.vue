<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import UiButton from '@/components/ui/UiButton.vue'
import UiDialog from '@/components/ui/UiDialog.vue'
import UiField from '@/components/ui/UiField.vue'
import UiNotice from '@/components/ui/UiNotice.vue'
import UiPageState from '@/components/ui/UiPageState.vue'
import WorkspaceIcon from '@/components/ui/WorkspaceIcon.vue'
import OwnerField from '@/components/owner/OwnerField.vue'
import { useUnsavedChanges } from '@/composables/useUnsavedChanges'
import { useOwnerApi } from '@/composables/useOwnerApi'
import { api, ApiError, prepareCsrf, toApiError } from '@/lib/api'
import { formatDateTime } from '@/lib/notifications'
import { useAuthStore } from '@/stores/auth'
import { propertyFields, type PropertyField, type RentalProperty } from '@/types/property'

const client = useOwnerApi(), auth = useAuthStore(), profile = ref<RentalProperty | null>(null)
const labels: Record<PropertyField, string> = { name: 'Tên nhà trọ', address: 'Địa chỉ nhà trọ', contact_name: 'Người liên hệ', phone: 'Điện thoại liên hệ', email: 'Email liên hệ', bank_name: 'Ngân hàng', bank_account_number: 'Số tài khoản', bank_account_name: 'Tên chủ tài khoản', notes: 'Ghi chú hiển thị trên chứng từ' }
const contactFields = [
  { name: 'name', icon: 'home', type: 'text', limit: 150, required: true },
  { name: 'address', icon: 'pin', type: 'text', limit: 500, required: true },
  { name: 'contact_name', icon: 'person', type: 'text', limit: 150 },
  { name: 'phone', icon: 'phone', type: 'tel', limit: 30 },
  { name: 'email', icon: 'mail', type: 'email', limit: 254 },
] as const
const form = ref<Record<PropertyField, string>>({ name: '', address: '', contact_name: '', phone: '', email: '', bank_name: '', bank_account_number: '', bank_account_name: '', notes: '' })
const loading = ref(true), loadError = ref(''), notice = ref(''), reviewing = ref(false), confirmed = ref(false), conflict = ref(false), clientError = ref('')
const settingsForm = ref<HTMLFormElement>()
const pdfOpen = ref(false), pdfLoading = ref(false), pdfDownloading = ref(false), pdfError = ref('')
const previewHtml = ref(''), pdfUrl = ref('')
const baseline = ref('')
const dirty = computed(() => !!profile.value && !!baseline.value && JSON.stringify(form.value) !== baseline.value)
const hasBank = computed(() => [form.value.bank_name, form.value.bank_account_number, form.value.bank_account_name].every(value => value.trim()))
const mapHref = computed(() => form.value.address.trim()
  ? 'https://www.google.com/maps/search/?api=1&query=' + encodeURIComponent(form.value.address.trim())
  : '')
useUnsavedChanges(dirty)
let sequence = 0, alive = true
let pdfRequest: AbortController | null = null

function setProfile(value: RentalProperty) {
  profile.value = value
  for (const field of propertyFields) form.value[field] = value[field] ?? ''
  baseline.value = JSON.stringify(form.value)
}

async function load() {
  const current = ++sequence; loading.value = true; loadError.value = ''; profile.value = null; reviewing.value = false; client.clearError(); conflict.value = false; clientError.value = ''
  closePdf()
  try { const result = await client.get<{ data: RentalProperty }>('/property'); if (alive && current === sequence) setProfile(result.data) }
  catch (caught) { if (alive && current === sequence) loadError.value = toApiError(caught).message }
  finally { if (alive && current === sequence) loading.value = false }
}
function validateDraft() {
  clientError.value = ''
  if (!form.value.name.trim() || !form.value.address.trim()) {
    clientError.value = 'Nhập tên và địa chỉ nhà trọ trước khi xem lại.'
  } else if ([form.value.bank_name, form.value.bank_account_number, form.value.bank_account_name].some(value => value.trim()) && !hasBank.value) {
    clientError.value = 'Thông tin nhận tiền cần đủ ngân hàng, số tài khoản và tên chủ tài khoản.'
  }
  return !clientError.value
}
function values() { return Object.fromEntries(propertyFields.map(field => [field, form.value[field].trim() || null])) }
function review() {
  client.clearError(); confirmed.value = false; notice.value = ''
  if (!validateDraft()) return
  reviewing.value = true
}
function discard() {
  if (!profile.value || client.busy.value) return
  if (conflict.value) { void load(); return }
  setProfile(profile.value)
  client.clearError(); clientError.value = ''; notice.value = ''
}
async function save() {
  if (!profile.value || !confirmed.value || client.busy.value || conflict.value) return
  try {
    const result = await client.write<{ message: string; data: RentalProperty }>('put', '/property', { ...values(), version_token: profile.value.version_token })
    setProfile(result.data); notice.value = result.message; reviewing.value = false
    void auth.initialize(true).catch(() => { /* The saved property remains available when the account refresh fails. */ })
  } catch (caught) { if (toApiError(caught).status === 409) conflict.value = true; else { reviewing.value = false; confirmed.value = false } }
}
function closePdf() {
  pdfRequest?.abort()
  pdfRequest = null
  if (pdfUrl.value) URL.revokeObjectURL(pdfUrl.value)
  previewHtml.value = ''; pdfUrl.value = ''; pdfOpen.value = false; pdfLoading.value = false; pdfDownloading.value = false; pdfError.value = ''
}
function previewPdf() {
  if (!profile.value || client.busy.value || !settingsForm.value?.reportValidity() || !validateDraft()) return
  closePdf()
  pdfOpen.value = true
  void fetchDocument('html')
}
async function fetchDocument(format: 'html' | 'pdf') {
  if (!profile.value || pdfRequest) return
  pdfError.value = ''
  pdfLoading.value = format === 'html'
  pdfDownloading.value = format === 'pdf'
  const request = new AbortController()
  pdfRequest = request
  const payload = { ...values(), version_token: profile.value.version_token }
  try {
    await prepareCsrf()
    if (pdfRequest !== request) return
    const { data } = await api.post<Blob>('/owner/property/pdf-preview', payload, {
      params: { format }, responseType: 'blob', timeout: 60_000, signal: request.signal,
    })
    if (!(data instanceof Blob)) throw new ApiError(502, 'Chưa nhận được bản xem trước hợp lệ.')
    if (format === 'html') {
      if (!data.type.startsWith('text/html')) throw new ApiError(502, 'Chưa nhận được bản xem trước hợp lệ.')
      const html = await data.text()
      if (pdfRequest === request) previewHtml.value = html
      return
    }
    if (data.type !== 'application/pdf' || await data.slice(0, 5).text() !== '%PDF-') {
      throw new ApiError(502, 'Chưa nhận được tệp PDF hợp lệ.')
    }
    if (pdfRequest !== request) return
    if (pdfUrl.value) URL.revokeObjectURL(pdfUrl.value)
    pdfUrl.value = URL.createObjectURL(data)
    const link = document.createElement('a')
    link.href = pdfUrl.value
    link.download = 'hoa-don-mau.pdf'
    link.hidden = true
    document.body.append(link)
    link.click()
    link.remove()
  } catch (caught) {
    if (pdfRequest === request) pdfError.value = toApiError(caught).message
  } finally {
    if (pdfRequest === request) { pdfRequest = null; pdfLoading.value = false; pdfDownloading.value = false }
  }
}
watch(() => auth.user ? `${auth.user.id}:${auth.user.role}:${auth.user.property_id ?? ''}` : '', () => {
  sequence++; closePdf(); profile.value = null
  for (const field of propertyFields) form.value[field] = ''
  reviewing.value = false; notice.value = ''
}, { flush: 'sync' })
onBeforeUnmount(() => { alive = false; sequence++; closePdf() })
void load()
</script>

<template>
  <section class="management-page owner-ledger property-page">
    <header class="management-header ledger-heading property-heading">
      <div><h1><WorkspaceIcon name="room" />Thông tin nhà trọ</h1><p>Cấu hình thông tin liên hệ và nhận tiền để hiển thị trên hóa đơn, phiếu thu PDF.</p></div>
      <div v-if="profile" class="button-row">
        <UiButton type="submit" form="property-settings" :disabled="client.busy.value || conflict"><WorkspaceIcon name="check-circle" />Lưu thay đổi</UiButton>
        <UiButton variant="secondary" :disabled="client.busy.value || (!dirty && !conflict)" @click="discard">Hủy</UiButton>
      </div>
    </header>
    <UiNotice v-if="notice" tone="success">{{ notice }}</UiNotice>
    <UiPageState v-if="loading" kind="loading" />
    <UiPageState v-else-if="loadError" kind="error" :description="loadError"><UiButton @click="load">Tải lại</UiButton></UiPageState>
    <template v-else-if="profile">
      <UiNotice v-if="!profile.configured" tone="info">Chưa cấu hình thông tin nhà trọ. Điền thông tin thực tế để các chứng từ xuất tiếp theo đầy đủ hơn.</UiNotice>
      <div class="property-columns">
        <form id="property-settings" ref="settingsForm" class="property-form" @submit.prevent="review">
          <p v-if="clientError || client.error.value" class="form-error" role="alert">{{ clientError || client.error.value }}</p>
          <section class="record-card property-card" aria-labelledby="property-contact-title">
            <header class="property-card-heading">
              <WorkspaceIcon name="home" />
              <div><h2 id="property-contact-title">Nhà trọ và liên hệ</h2><p>Thông tin cơ bản hiển thị trên chứng từ</p></div>
            </header>
            <fieldset :disabled="client.busy.value || conflict" class="form-grid property-contact-fields" aria-labelledby="property-contact-title">
              <div v-for="field in contactFields" :key="field.name" class="property-field">
                <UiField :id="'property-' + field.name" :label="labels[field.name]" :required="'required' in field && field.required" :error="client.errors.value[field.name]?.[0]" v-slot="{ describedBy, invalid }">
                  <div class="property-icon-input">
                    <WorkspaceIcon :name="field.icon" />
                    <input :id="'property-' + field.name" v-model="form[field.name]" class="ui-input" :name="field.name" :type="field.type" :required="'required' in field && field.required" :maxlength="field.limit" :aria-invalid="invalid" :aria-describedby="describedBy" />
                  </div>
                </UiField>
                <a v-if="field.name === 'address' && mapHref" class="property-map" :href="mapHref" target="_blank" rel="noopener noreferrer">Xem trên bản đồ</a>
              </div>
            </fieldset>
            <p class="property-info"><WorkspaceIcon name="invoice" /> Thông tin này sẽ hiển thị trên hóa đơn PDF của người có quyền xem.</p>
          </section>
          <section id="property-payment" class="record-card property-card" aria-labelledby="property-payment-title">
            <header class="property-card-heading">
              <WorkspaceIcon name="wallet" />
              <div><h2 id="property-payment-title">Thông tin nhận tiền</h2><p>Điền đủ ba mục tài khoản để hiển thị thông tin chuyển khoản.</p></div>
            </header>
            <fieldset :disabled="client.busy.value || conflict" class="form-grid property-contact-fields" aria-labelledby="property-payment-title">
              <OwnerField v-model="form.bank_name" :label="labels.bank_name" name="bank_name" :max-length="150" :errors="client.errors.value" />
              <OwnerField v-model="form.bank_account_number" :label="labels.bank_account_number" name="bank_account_number" :max-length="50" :errors="client.errors.value" />
              <OwnerField v-model="form.bank_account_name" :label="labels.bank_account_name" name="bank_account_name" :max-length="150" :errors="client.errors.value" />
              <OwnerField v-model="form.notes" :label="labels.notes" name="notes" :max-length="2000" :errors="client.errors.value" hint="Ví dụ giờ liên hệ hoặc hướng dẫn đối chiếu chuyển khoản." />
            </fieldset>
          </section>
          <p v-if="profile.updated_at" class="help-text property-updated">Cập nhật {{ formatDateTime(profile.updated_at) }}.</p>
        </form>
        <aside class="property-sidebar" aria-label="Xem trước thông tin chứng từ">
          <section class="record-card property-card property-pdf" aria-labelledby="property-pdf-title">
            <h2 id="property-pdf-title">Xem trước trên hóa đơn PDF</h2>
            <div class="property-paper-frame">
              <div class="property-paper">
                <p class="property-paper-title">HÓA ĐƠN TIỀN THUÊ</p>
                <strong>{{ form.name.trim() || 'Tên nhà trọ' }}</strong>
                <p v-if="form.address.trim()">Địa chỉ: {{ form.address }}</p>
                <p v-if="form.contact_name.trim() || form.phone.trim()">Liên hệ: {{ [form.contact_name, form.phone].filter(value => value.trim()).join(' · ') }}</p>
                <p v-if="form.email.trim()">{{ form.email }}</p>
              </div>
            </div>
            <UiButton variant="ghost" :disabled="client.busy.value" aria-haspopup="dialog" @click="previewPdf">Xem bản đầy đủ</UiButton>
          </section>
          <section class="record-card property-card property-bank-preview" aria-labelledby="property-bank-title">
            <h2 id="property-bank-title">Thông tin thanh toán &amp; QR nhận tiền</h2>
            <dl v-if="hasBank" class="property-bank-facts">
              <div><dt>Ngân hàng nhận tiền</dt><dd>{{ form.bank_name }}</dd></div>
              <div><dt>Số tài khoản</dt><dd>{{ form.bank_account_number }}</dd></div>
              <div><dt>Chủ tài khoản</dt><dd>{{ form.bank_account_name }}</dd></div>
            </dl>
            <p v-else class="help-text">Thông tin tài khoản sẽ hiện ở đây khi bạn điền đủ các mục nhận tiền.</p>
            <p class="property-info"><WorkspaceIcon name="wallet" /> QR được tạo khi thanh toán hóa đơn qua payOS.</p>
            <a href="#property-payment" class="property-payment-link">Sửa thông tin nhận tiền</a>
          </section>
        </aside>
      </div>
      <UiDialog :open="reviewing" title="Xem lại thông tin nhà trọ" @update:open="value => { if (!client.busy.value) reviewing = value }">
        <p v-if="client.error.value" class="form-error" role="alert">{{ client.error.value }}</p>
        <template v-if="conflict"><UiNotice tone="warning">Thông tin đã thay đổi ở nơi khác. Hãy tải lại và đối chiếu trước khi lưu.</UiNotice><UiButton @click="load">Tải bản mới để đối chiếu</UiButton></template>
        <template v-else><dl class="record-facts"><div v-for="field in propertyFields" :key="field"><dt>{{ labels[field] }}</dt><dd>{{ form[field] || 'Chưa cung cấp' }}</dd></div></dl><p class="help-text">Người có quyền xem chứng từ sẽ thấy thông tin này. Tệp đã tải trước đó giữ nội dung tại thời điểm xuất.</p><label class="property-confirm"><input v-model="confirmed" type="checkbox" /> Tôi đã kiểm tra thông tin liên hệ và tài khoản nhận tiền.</label></template>
        <template #actions><UiButton variant="secondary" :disabled="client.busy.value" @click="reviewing = false">Chỉnh lại</UiButton><UiButton v-if="!conflict" :disabled="!confirmed" :loading="client.busy.value" @click="save">Xác nhận lưu thông tin</UiButton></template>
      </UiDialog>
      <UiDialog :open="pdfOpen" class="property-preview-dialog" title="Xem trước hóa đơn PDF" description="Hóa đơn mẫu dùng thông tin đang nhập trong form." @update:open="value => { if (!value) closePdf() }">
        <p v-if="pdfLoading" role="status">Đang tạo bản xem trước…</p>
        <p v-if="pdfError" class="form-error" role="alert">{{ pdfError }}</p>
        <iframe v-if="previewHtml" class="property-pdf-frame" title="Bản xem trước hóa đơn mẫu" :srcdoc="previewHtml" sandbox="" />
        <template #actions>
          <UiButton variant="secondary" @click="closePdf">Đóng</UiButton>
          <UiButton v-if="pdfError && !previewHtml" @click="previewPdf">Thử lại</UiButton>
          <UiButton v-if="previewHtml" :loading="pdfDownloading" @click="fetchDocument('pdf')"><WorkspaceIcon name="invoice" /> Tải PDF mẫu</UiButton>
        </template>
      </UiDialog>
    </template>
  </section>
</template>

<style scoped>
.property-page > .property-heading { margin-bottom: 31px; }
.property-heading h1 .workspace-icon { color: #315d9d; }
.rb7 .property-page .property-heading .ui-button { min-height: 36px; padding: 5px 12px; }
.property-columns { display: grid; grid-template-columns: minmax(0, 2.05fr) minmax(270px, 1fr); gap: 20px; align-items: start; }
.property-form, .property-sidebar { display: grid; min-width: 0; gap: 18px; }
.property-card { padding: 20px; }
.property-card h2 { margin: 0; font-size: 17px; }
.property-card > .property-card-heading { align-items: flex-start; justify-content: start; gap: 10px; padding-bottom: 13px; margin-bottom: 13px; border-bottom: 1px solid var(--color-border); }
.property-card-heading p { margin: 2px 0 0; color: var(--color-text-secondary); font-size: 13px; }
.property-card-heading > svg { width: 35px; height: 35px; padding: 7px; border-radius: 8px; color: #315d9d; background: #edf3fd; }
.property-form fieldset { min-width: 0; padding: 0; margin: 0; border: 0; }
.property-contact-fields { gap: 12px; }
.property-contact-fields :deep(.ui-field) { gap: 5px; }
.property-field { position: relative; }
.property-icon-input { position: relative; display: flex; align-items: center; min-width: 0; }
.property-icon-input > svg { position: absolute; inset-inline-start: 11px; color: var(--color-text-secondary); pointer-events: none; }
.property-card :deep(.ui-input) { min-height: 36px; height: auto; padding-block: 6px; border-color: var(--color-input-border); }
.property-icon-input .ui-input { padding-inline-start: 33px; }
.rb7 .property-map { position: absolute; top: 0; inset-inline-end: 0; color: #234c85; text-decoration: none; font-size: 13px; }
.property-map:hover, .property-payment-link:hover { text-decoration: underline; }
.property-info { display: flex; align-items: start; gap: 7px; padding: 9px 10px; margin: 15px 0 0; border-radius: 6px; background: #f0f3f8; color: var(--color-text-secondary); font-size: 13px; }
.property-info svg { margin-top: 2px; }
.property-updated { margin: 0; }
.property-paper-frame { margin-top: 13px; padding: 12px 12px 0; border: 1px solid var(--color-border); border-radius: 8px; background: #f4f5f9; }
.property-paper { min-height: 113px; padding: 9px 12px; border: 1px solid var(--color-border); border-bottom: 0; border-radius: 8px 8px 0 0; background: white; font-size: 13px; }
.property-paper p { margin: 3px 0; color: var(--color-text-secondary); overflow-wrap: anywhere; }
.property-paper .property-paper-title { margin: 0 0 8px; padding-bottom: 7px; border-bottom: 1px solid var(--color-border); text-align: center; color: var(--color-text); font-weight: 650; }
.property-pdf .ui-button { display: flex; margin: 4px auto -6px; min-height: 38px; padding: 5px 10px; font-size: 13px; }
.property-bank-facts { display: grid; gap: 6px; margin: 14px 0 0; font-size: 13px; }
.property-bank-facts > div { display: flex; flex-wrap: wrap; gap: 0 4px; min-width: 0; }
.property-bank-facts > div:first-child { display: grid; gap: 1px; }
.property-bank-facts dt { color: var(--color-text-secondary); }
.property-bank-facts dd { min-width: 0; margin: 0; font-weight: 600; overflow-wrap: anywhere; }
.rb7 .property-payment-link { display: inline-block; margin-top: 7px; color: #234c85; font-size: 13px; text-decoration: none; }
.property-preview-dialog { width: min(820px, calc(100% - 32px)); }
.property-pdf-frame { display: block; width: 100%; height: min(58dvh, 600px); border: 1px solid var(--color-border); border-radius: 7px; }
.property-confirm { display: flex; gap: 12px; align-items: flex-start; margin-top: 24px; }
.property-confirm input { width: 20px; height: 20px; flex-shrink: 0; accent-color: var(--color-primary); }
.record-facts dd { overflow-wrap: anywhere; white-space: pre-wrap; }
@media (max-width: 800px) {
  .property-columns { grid-template-columns: minmax(0, 1fr); gap: 14px; }
  .property-page > .property-heading { margin-bottom: 19px; }
}
@media (max-width: 550px) {
  .property-card { padding: 14px; }
  .property-map { font-size: 12px; }
  .property-card :deep(.ui-input), .rb7 .property-page .property-heading .ui-button { min-height: 44px; }
}
</style>
