<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import UiButton from '@/components/ui/UiButton.vue'
import UiBadge from '@/components/ui/UiBadge.vue'
import UiDialog from '@/components/ui/UiDialog.vue'
import UiNotice from '@/components/ui/UiNotice.vue'
import UiPageState from '@/components/ui/UiPageState.vue'
import OwnerField from '@/components/owner/OwnerField.vue'
import OwnerPager from '@/components/owner/OwnerPager.vue'
import OccupancyPicker from '@/components/billing/OccupancyPicker.vue'
import MeterOverview from '@/components/billing/MeterOverview.vue'
import WorkspaceIcon from '@/components/ui/WorkspaceIcon.vue'
import { eventPayload, localEventTime, useOwnerApi } from '@/composables/useOwnerApi'
import { toApiError } from '@/lib/api'
import { decimalText, inputTime, previousMonth } from '@/lib/billing'
import { suggestMeterPeriod } from '@/lib/meter-period'
import { formatDateTime } from '@/lib/notifications'
import { formatUnitPrice } from '@/lib/unit-price'
import type { Occupancy, PageResult } from '@/types/owner'
import type { Invoice, MeterReading } from '@/types/billing'
const props = defineProps<{ invoiceContext?: { occupancyId: number; month: string } }>()
const emit = defineEmits<{ changed: [] }>()

function routeOccupancy(value: unknown) { if (typeof value !== 'string' || !/^[1-9]\d*$/.test(value)) return null; const id = Number(value); return Number.isSafeInteger(id) ? id : null }
function routeMonth(value: unknown) { return typeof value === 'string' && /^\d{4}-(0[1-9]|1[0-2])$/.test(value) ? value : '' }
const route = useRoute(), router = useRouter(), client = useOwnerApi(), occupancyId = ref<number | null>(props.invoiceContext?.occupancyId ?? routeOccupancy(route.query.occupancy_id))
const occupancy = ref<Occupancy | null>(null), readings = ref<MeterReading[]>([]), lockedMonths = ref<string[]>([]), loading = ref(false), loadError = ref(''), success = ref(''), month = ref(props.invoiceContext?.month ?? routeMonth(route.query.billing_month)), page = ref(1)
const modal = ref(false), editing = ref<MeterReading | null>(null), deleting = ref<MeterReading | null>(null), reviewing = ref(false)
const form = ref({ occupancy_service_id: '', period_start: '', period_end: '', previous_reading: '', current_reading: '' })
const periodHint = ref('')
const periodError = ref('')
const overviewMonth = ref(month.value || previousMonth())
const readingRevision = ref(0)
const meterDetail = ref<HTMLElement | null>(null)
const requestedEditor = ref<number | null>(null)
function showStay(id: number, selectedMonth: string, record: boolean) {
  requestedEditor.value = record ? id : null
  month.value = selectedMonth
  occupancyId.value = id
  meterDetail.value?.scrollIntoView({ block: 'start' })
  meterDetail.value?.focus({ preventScroll: true })
  if (record && occupancy.value?.id === id && services.value.length) {
    requestedEditor.value = null
    startEdit()
  }
}
let sequence = 0, alive = true
const services = computed(() => occupancy.value?.services?.filter(item => item.billing_method === 'metered') ?? [])
const selectedService = computed(() => services.value.find(item => item.id === Number(form.value.occupancy_service_id)))
const filtered = computed(() => readings.value.filter(item => !month.value || item.billing_month === month.value))
const visible = computed(() => filtered.value.slice((page.value - 1) * 15, page.value * 15))
const lastPage = computed(() => Math.max(1, Math.ceil(filtered.value.length / 15)))
async function all<T>(path: string, params = {}): Promise<T[]> { const values: T[] = []; let p = 1, last = 1; do { const result = await client.get<PageResult<T>>(path, { ...params, per_page: 100, page: p }); values.push(...result.data); last = result.meta.last_page; p++ } while (p <= last); return values }
async function load() { const id = occupancyId.value, current = ++sequence; occupancy.value = null; readings.value = []; lockedMonths.value = []; loadError.value = ''; page.value = 1; if (!id) return; loading.value = true; try { const [detail, history, invoices] = await Promise.all([client.get<{ data: Occupancy }>(`/occupancies/${id}`), all<MeterReading>(`/occupancies/${id}/meter-readings`), all<Invoice>('/invoices', { occupancy_id: id })]); if (alive && current === sequence) { occupancy.value = detail.data; readings.value = history; lockedMonths.value = invoices.filter(item => item.invoice_kind === 'monthly').map(item => item.billing_month) } } catch (caught) { if (alive && current === sequence) loadError.value = toApiError(caught).message } finally { if (alive && current === sequence) loading.value = false } }
function lockedReason(item: MeterReading) { if (item.is_billed || lockedMonths.value.includes(item.billing_month)) return 'Tháng đã phát hành hóa đơn'; const later = readings.value.some(other => other.occupancy_service.service_id === item.occupancy_service.service_id && (other.period_end > item.period_end || (other.period_end === item.period_end && other.id > item.id))); return later ? 'Đã có kỳ chỉ số tiếp theo' : '' }
function startEdit(item?: MeterReading) { editing.value = item ?? null; client.clearError(); reviewing.value = false; form.value = item ? { occupancy_service_id: String(item.occupancy_service_id), period_start: inputTime(item.period_start), period_end: inputTime(item.period_end), previous_reading: item.previous_reading, current_reading: item.current_reading } : { occupancy_service_id: services.value.length === 1 ? String(services.value[0]!.id) : '', period_start: '', period_end: '', previous_reading: '', current_reading: '' }; periodHint.value = ''; periodError.value = ''; modal.value = true; if (!item) suggestBaseline() }
function suggestBaseline() {
  if (editing.value) return
  const service = selectedService.value
  const stay = occupancy.value
  if (!service || !stay) {
    Object.assign(form.value, { period_start: '', period_end: '', previous_reading: '' })
    periodHint.value = ''
    return
  }
  const latest = readings.value.find(item => item.occupancy_service.service_id === service.service_id)
  const { hint, ...period } = suggestMeterPeriod(month.value, localEventTime(), stay, service, latest)
  Object.assign(form.value, period)
  periodHint.value = hint
}
function reviewPeriod() {
  if (props.invoiceContext && form.value.period_start.slice(0, 7) !== month.value) {
    periodError.value = 'Đầu kỳ phải nằm trong tháng tính tiền của hóa đơn.'
    return
  }
  periodError.value = ''
  reviewing.value = true
}
async function save() { const id = occupancyId.value; if (!id || !reviewing.value) return; try { await client.write(editing.value ? 'put' : 'post', `/occupancies/${id}/meter-readings${editing.value ? `/${editing.value.id}` : ''}`, { ...form.value, occupancy_service_id: Number(form.value.occupancy_service_id), period_start: eventPayload(form.value.period_start), period_end: eventPayload(form.value.period_end) }); modal.value = false; success.value = editing.value ? 'Đã cập nhật kỳ chỉ số.' : 'Đã ghi chỉ số điện nước.'; readingRevision.value++; emit('changed'); await load() } catch { reviewing.value = false } }
async function remove() { if (!deleting.value || !occupancyId.value) return; try { await client.write('delete', `/occupancies/${occupancyId.value}/meter-readings/${deleting.value.id}`); deleting.value = null; success.value = 'Đã xóa kỳ chỉ số cuối.'; readingRevision.value++; emit('changed'); await load() } catch { /* Dialog retains errors for manual correction. */ } }
watch(occupancyId, () => { modal.value = false; deleting.value = null; success.value = ''; void load() }, { immediate: true })
// Save the chosen stay and detail month together. Reloading (or using Back) must
// not silently switch the visible readings back to all months.
watch([occupancyId, month], ([id, selectedMonth]) => {
  if (props.invoiceContext || route.path !== '/owner/meters') return
  if (routeOccupancy(route.query.occupancy_id) !== id || routeMonth(route.query.billing_month) !== selectedMonth) {
    void router.replace({ query: { ...route.query, occupancy_id: id ? String(id) : undefined, billing_month: selectedMonth || undefined } })
  }
}, { flush: 'post' })
watch(() => route.query, query => {
  if (props.invoiceContext || route.path !== '/owner/meters') return
  const id = routeOccupancy(query.occupancy_id), selectedMonth = routeMonth(query.billing_month)
  if (id !== occupancyId.value) occupancyId.value = id
  if (selectedMonth !== month.value) month.value = selectedMonth
})
watch(occupancy, stay => {
  if (!stay || stay.id !== requestedEditor.value) return
  requestedEditor.value = null
  if (services.value.length) startEdit()
})
watch(month, () => { page.value = 1 })
onBeforeUnmount(() => { alive = false; sequence++ })
</script>
<template>
<section class="management-page meters-page">
  <header v-if="!invoiceContext" class="management-header">
    <div>
      <span class="eyebrow">Điện nước & tính tiền</span>
      <h1><WorkspaceIcon name="meter" />Chỉ số điện nước</h1>
      <p>Ghi chỉ số thực tế cho từng phòng và khoảng giá đã áp dụng.</p>
    </div>
    <div class="button-row">
      <RouterLink class="meter-action" :to="{ path: '/owner/meters/bulk', query: { billing_month: overviewMonth } }"><WorkspaceIcon name="tasks" />Nhập nhanh nhiều phòng</RouterLink>
      <RouterLink class="meter-action meter-action--primary" :to="{ path: '/owner/invoices/new', query: { occupancy_id: occupancyId ?? undefined, billing_month: overviewMonth } }"><WorkspaceIcon name="plus" />Lập hóa đơn</RouterLink>
    </div>
  </header>
  <MeterOverview v-if="!invoiceContext" :initial-month="overviewMonth" :revision="readingRevision" @period="overviewMonth = $event" @choose="showStay" />
  <section ref="meterDetail" class="meter-detail-section" tabindex="-1" aria-labelledby="meter-detail-title">
    <header class="meter-detail-intro"><div><span class="eyebrow">Chi tiết theo đợt thuê</span><h2 id="meter-detail-title">Lịch sử chỉ số điện nước</h2><p class="help-text">{{ invoiceContext ? 'Kiểm tra hoặc ghi chỉ số cho phòng và tháng đang lập hóa đơn.' : 'Chọn đợt thuê để xem các kỳ đã ghi hoặc bổ sung chỉ số mới.' }}</p></div><WorkspaceIcon name="meter" /></header>
    <div v-if="!invoiceContext" class="record-card meter-details"><OccupancyPicker v-model="occupancyId" /></div>
    <UiNotice v-if="success" tone="success">{{ success }}</UiNotice>
    <UiPageState v-if="loading" kind="loading" />
    <UiPageState v-else-if="loadError" kind="error" :description="loadError"><UiButton @click="load">Tải lại</UiButton></UiPageState>
    <template v-else-if="occupancy">
      <div class="record-card meter-stay-toolbar">
        <div class="meter-stay-context"><span class="meter-stay-icon"><WorkspaceIcon name="room" /></span><div><strong>Phòng {{ occupancy.room.room_number }} · {{ occupancy.group.group_code }}</strong><p class="help-text">{{ formatDateTime(occupancy.started_at) }} → {{ occupancy.ended_at ? formatDateTime(occupancy.ended_at) : 'Đang thuê' }}</p></div></div>
        <div class="meter-stay-controls"><span v-if="invoiceContext" class="help-text">Tháng {{ month.split('-').reverse().join('/') }}</span><label v-else>Tháng chỉ số<input v-model="month" type="month" lang="vi" class="ui-input" /><small v-if="month" class="date-local-caption" aria-hidden="true">Tháng {{ month.split('-').reverse().join('/') }}</small></label>
          <UiButton v-if="!invoiceContext" variant="ghost" @click="month = ''">Tất cả tháng</UiButton><UiButton :disabled="!services.length || (!!invoiceContext && lockedMonths.includes(month))" @click="startEdit()"><WorkspaceIcon name="plus" />Ghi chỉ số mới</UiButton><UiButton variant="secondary" @click="load"><WorkspaceIcon name="refresh" />Làm mới</UiButton>
        </div>
      </div>
      <UiNotice v-if="!services.length" tone="warning">Đợt thuê chưa áp dụng dịch vụ điện/nước tính theo chỉ số. <RouterLink v-if="!invoiceContext" class="record-link" :to="`/owner/stays/${occupancy.id}`">Mở đợt thuê để áp dụng dịch vụ</RouterLink></UiNotice>
      <p class="meter-list-note help-text"><WorkspaceIcon name="warning" />Chỉ sửa/xóa kỳ cuối chưa khóa. Kỳ cần tiếp nối chỉ số trước, nằm trong cùng tháng và đúng khoảng áp dụng giá. Tháng đã phát hành hóa đơn sẽ được khóa.</p>
      <UiPageState v-if="!visible.length" title="Chưa có chỉ số phù hợp" description="Chọn đúng tháng hoặc ghi kỳ chỉ số đầu tiên." />
      <div v-else class="meter-reading-register">
        <div class="operations-list-heading"><h2>Kỳ chỉ số đã ghi</h2><span>{{ filtered.length }} kỳ</span></div>
        <article v-for="reading in visible" :key="reading.id" class="record-card meter-reading-row">
          <header><span class="meter-reading-icon"><WorkspaceIcon name="meter" /></span><div><h2>{{ reading.occupancy_service.service.name }}</h2><span class="help-text">Tháng {{ reading.billing_month.split('-').reverse().join('/') }}</span><UiBadge :tone="lockedReason(reading) ? 'neutral' : 'success'">{{ lockedReason(reading) ? 'Đã khóa' : 'Kỳ cuối có thể sửa' }}</UiBadge></div></header>
          <dl class="record-facts meter-reading-facts">
            <div><dt>Khoảng ghi</dt><dd>{{ formatDateTime(reading.period_start) }}<br />→ {{ formatDateTime(reading.period_end) }}</dd></div>
            <div><dt>Chỉ số đầu → cuối</dt><dd>{{ decimalText(reading.previous_reading) }} → {{ decimalText(reading.current_reading) }}</dd></div>
            <div><dt>Tiêu thụ</dt><dd class="meter-reading-quantity"><strong>{{ decimalText(reading.consumption) }} {{ reading.occupancy_service.unit }}</strong></dd></div>
            <div><dt>Đơn giá chốt</dt><dd>{{ formatUnitPrice(reading.occupancy_service.unit_price) }}</dd></div>
          </dl>
          <footer><p v-if="lockedReason(reading)" class="help-text">{{ lockedReason(reading) }}</p><template v-else>
            <UiButton variant="secondary" :aria-label="`Sửa chỉ số ${reading.occupancy_service.service.name} tháng ${reading.billing_month}`" @click="startEdit(reading)"><WorkspaceIcon name="edit" />Sửa kỳ chỉ số</UiButton>
            <UiButton variant="ghost" :aria-label="`Xóa chỉ số ${reading.occupancy_service.service.name} tháng ${reading.billing_month}`" @click="deleting = reading; client.clearError()">Xóa</UiButton>
          </template><RouterLink v-if="reading.invoice_id" class="record-link" :to="`/owner/invoices/${reading.invoice_id}`">Xem hóa đơn</RouterLink></footer>
        </article>
      </div>
      <OwnerPager v-if="filtered.length" :page="page" :last-page="lastPage" :total="filtered.length" @change="page = $event" />
    </template><UiPageState v-else title="Chọn đợt thuê để bắt đầu" description="Bạn có thể ghi chỉ số cho đợt đang thuê hoặc bổ sung kỳ cuối cho đợt đã trả phòng." />
  </section>
<UiDialog :open="modal" :title="editing ? 'Sửa kỳ chỉ số' : 'Ghi chỉ số mới'" description="Thời gian theo giờ Việt Nam. Nhập chỉ số thực tế. Khi chọn dịch vụ, hệ thống gợi ý mốc đầu và cuối kỳ. Bạn có thể chỉnh hai mốc này." @update:open="value => { if (!client.busy.value) modal = value }"><p v-if="client.error.value" class="form-error" role="alert">{{ client.error.value }}</p><p v-if="periodError" class="form-error" role="alert">{{ periodError }}</p><form v-if="!reviewing" class="form-grid" @submit.prevent="reviewPeriod"><fieldset class="form-grid meter-editor-fields" :disabled="client.busy.value"><label class="select-field meter-editor-wide">Dịch vụ / khoảng giá<select v-model="form.occupancy_service_id" required class="ui-select" :disabled="!!editing" @change="suggestBaseline"><option value="">Chọn dịch vụ</option><option v-for="service in services" :key="service.id" :value="String(service.id)">{{ service.service.name }} · {{ formatUnitPrice(service.unit_price) }} / {{ service.unit }} · từ {{ formatDateTime(service.effective_from) }}</option></select></label><p v-if="client.errors.value.occupancy_service_id" class="field-error meter-editor-wide">{{ client.errors.value.occupancy_service_id[0] }}</p><p v-if="periodHint" class="help-text meter-editor-wide meter-period-hint" role="status">{{ periodHint }}</p><OwnerField v-model="form.period_start" label="Đầu kỳ (giờ Việt Nam)" name="period_start" type="datetime-local" step="1" required :errors="client.errors.value" /><OwnerField v-model="form.period_end" label="Cuối kỳ (giờ Việt Nam)" name="period_end" type="datetime-local" step="1" required :errors="client.errors.value" /><OwnerField v-model="form.previous_reading" label="Chỉ số đầu kỳ" name="previous_reading" type="number" min="0" step="0.001" required :errors="client.errors.value" /><OwnerField v-model="form.current_reading" label="Chỉ số cuối kỳ" name="current_reading" type="number" min="0" step="0.001" required :errors="client.errors.value" /></fieldset><UiButton type="submit">Xem lại chỉ số</UiButton></form><template v-else><div class="review-box"><h3>Xem lại kỳ chỉ số</h3><p>{{ selectedService?.service.name }} · {{ form.previous_reading }} → {{ form.current_reading }} {{ selectedService?.unit }}</p><p>{{ formatDateTime(eventPayload(form.period_start)) }} → {{ formatDateTime(eventPayload(form.period_end)) }}</p></div><div class="button-row"><UiButton variant="secondary" :disabled="client.busy.value" @click="reviewing = false">Quay lại sửa</UiButton><UiButton :loading="client.busy.value" @click="save">Xác nhận lưu chỉ số</UiButton></div></template></UiDialog>
<UiDialog :open="!!deleting" title="Xóa kỳ chỉ số cuối?" description="Kỳ chưa lập hóa đơn sẽ bị xóa. Kiểm tra lại dịch vụ và thời gian trước khi xác nhận." @update:open="value => { if (!value && !client.busy.value) deleting = null }"><p>{{ deleting?.occupancy_service.service.name }} · {{ formatDateTime(deleting?.period_start ?? null) }} → {{ formatDateTime(deleting?.period_end ?? null) }}</p><p v-if="client.error.value" class="form-error" role="alert">{{ client.error.value }}</p><template #actions><UiButton variant="secondary" :disabled="client.busy.value" @click="deleting = null">Giữ lại</UiButton><UiButton :loading="client.busy.value" @click="remove">Xác nhận xóa</UiButton></template></UiDialog></section></template>

<style scoped>
.meters-page .management-header h1,
.meter-action { display: inline-flex; align-items: center; gap: .55rem; }
.meters-page .management-header h1 .workspace-icon { width: 1em; height: 1em; color: var(--color-action, #2857b6); }
.meter-action { min-height: 2.65rem; padding: .55rem .85rem; border: 1px solid var(--color-input-border, #dfe6ee); border-radius: .55rem; color: var(--color-primary, #243855); background: var(--color-surface, white); font-weight: 600; text-decoration: none; }
.meter-action:hover { background: var(--color-primary-soft, #edf4fc); }
.meter-action--primary { color: var(--color-action-text, white); background: var(--color-action, #2857b6); border-color: transparent; }
.meter-action--primary:hover { background: var(--color-action-hover, #21468f); }
.meters-page .management-header h1 { display: flex; font-size: clamp(1.85rem, 3.2vw, 2.45rem); }
.meter-details { scroll-margin-top: 6rem; }
</style>
