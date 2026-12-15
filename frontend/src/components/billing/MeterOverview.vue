<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import OwnerPager from '@/components/owner/OwnerPager.vue'
import UiBadge from '@/components/ui/UiBadge.vue'
import UiButton from '@/components/ui/UiButton.vue'
import UiPageState from '@/components/ui/UiPageState.vue'
import WorkspaceIcon from '@/components/ui/WorkspaceIcon.vue'
import { useOwnerApi } from '@/composables/useOwnerApi'
import { toApiError } from '@/lib/api'
import { decimalText, previousMonth } from '@/lib/billing'
import { validMeterMonth } from '@/lib/bulk-meters'
import { formatMoney } from '@/lib/format'
import type { BulkMeterRow } from '@/types/bulk-meters'
import type { PageResult, Room } from '@/types/owner'

const props = defineProps<{ initialMonth: string; revision: number }>()
const emit = defineEmits<{ choose: [occupancyId: number, month: string, record: boolean]; period: [month: string] }>()
type Status = 'pending' | 'saved' | 'review'
type Utility = 'electricity' | 'water'
interface StayReadings { id: number; room: BulkMeterRow['room']; group: string; readings: BulkMeterRow[] }
const statusNames: Record<Status, string> = { pending: 'Chưa ghi', saved: 'Đã ghi xong', review: 'Chờ đối soát' }
const tabs: Array<{ value: '' | Status; label: string }> = [
  { value: '', label: 'Tất cả' }, { value: 'pending', label: 'Chưa ghi chỉ số' },
  { value: 'saved', label: 'Đã ghi xong' }, { value: 'review', label: 'Chờ đối soát' },
]
const client = useOwnerApi()
const month = ref(validMeterMonth(props.initialMonth) ? props.initialMonth : previousMonth())
const search = ref(''), area = ref(''), status = ref<'' | Status>(''), page = ref(1)
const rows = ref<BulkMeterRow[]>([]), roomAreas = ref<Record<number, string>>({})
const loading = ref(false), error = ref('')
const pageSize = 8
let sequence = 0
const monthLabel = computed(() => month.value.split('-').reverse().join('/'))
const number = new Intl.NumberFormat('vi-VN', { maximumFractionDigits: 3 })

function utility(row: BulkMeterRow): Utility | undefined {
  const unit = row.unit.toLowerCase().replace(/\s/g, '').replace('³', '3').replace('^', '')
  if (unit === 'kwh') return 'electricity'
  if (unit === 'm3') return 'water'
}

function consumption(row: BulkMeterRow) {
  return row.month_readings.reduce((sum, reading) => sum + Number(reading.current_reading) - Number(reading.previous_reading), 0)
}

function stayStatus(stay: StayReadings): Status {
  if (stay.readings.every(row => row.month_readings.length > 0)) return 'saved'
  return stay.readings.some(row => row.month_readings.length || !row.can_record) ? 'review' : 'pending'
}

const stays = computed(() => {
  const byId = new Map<number, StayReadings>()
  for (const row of rows.value) {
    let stay = byId.get(row.occupancy_id)
    if (!stay) {
      stay = { id: row.occupancy_id, room: row.room, group: row.group.group_code, readings: [] }
      byId.set(stay.id, stay)
    }
    stay.readings.push(row)
  }
  return [...byId.values()]
})
const roomCount = computed(() => new Set(stays.value.map(stay => stay.room.id)).size)
const areas = computed(() => [...new Set(stays.value.map(stay => roomAreas.value[stay.room.id]).filter(Boolean))].sort())
const matched = computed(() => {
  const query = search.value.trim().toLocaleLowerCase('vi')
  return stays.value.filter(stay => (!area.value || roomAreas.value[stay.room.id] === area.value) &&
    (!query || [stay.room.room_number, stay.group].some(value => value.toLocaleLowerCase('vi').includes(query))))
})
const counts = computed(() => matched.value.reduce((result, stay) => {
  result[stayStatus(stay)]++
  return result
}, { pending: 0, saved: 0, review: 0 }))
const filtered = computed(() => matched.value.filter(stay => !status.value || stayStatus(stay) === status.value))
const lastPage = computed(() => Math.max(1, Math.ceil(filtered.value.length / pageSize)))
const visible = computed(() => filtered.value.slice((page.value - 1) * pageSize, page.value * pageSize))
const totals = computed(() => rows.value.reduce((result, row) => {
  const kind = utility(row)
  if (kind) result[kind] += consumption(row)
  return result
}, { electricity: 0, water: 0 }))
const summary = computed(() => stays.value.reduce((result, stay) => {
  result[stayStatus(stay)]++
  return result
}, { pending: 0, saved: 0, review: 0 }))
const cells = (stay: StayReadings, kind: Utility) => stay.readings.filter(row => utility(row) === kind)
const estimate = (stay: StayReadings) => stay.readings.some(row => row.month_readings.length)
  ? formatMoney(String(Math.round(stay.readings.reduce((sum, row) => sum + consumption(row) * Number(row.unit_price), 0))))
  : '—'

async function load() {
  const selectedMonth = month.value
  const request = ++sequence
  rows.value = []
  error.value = ''
  if (!validMeterMonth(selectedMonth)) {
    loading.value = false
    error.value = 'Chọn kỳ thanh toán hợp lệ.'
    return
  }
  loading.value = true
  try {
    const readings: BulkMeterRow[] = []
    let next = 1
    let last = 1
    do {
      const result = await client.get<PageResult<BulkMeterRow>>('/meter-readings/bulk', { billing_month: selectedMonth, page: next, per_page: 20 })
      if (request !== sequence) return
      readings.push(...result.data)
      last = result.meta.last_page
      next++
    } while (next <= last)
    rows.value = readings
  } catch (caught) {
    if (request === sequence) error.value = toApiError(caught).message
  } finally {
    if (request === sequence) loading.value = false
  }
}

async function loadAreas() {
  try {
    const labels: Record<number, string> = {}
    let page = 1
    let last = 1
    do {
      const result = await client.get<PageResult<Room>>('/rooms', { page, per_page: 100 })
      for (const room of result.data) if (room.area_label) labels[room.id] = room.area_label
      last = result.meta.last_page
      page++
    } while (page <= last)
    roomAreas.value = labels
  } catch {
    roomAreas.value = {}
  }
}

watch(month, value => { if (validMeterMonth(value)) emit('period', value) })
watch([month, () => props.revision], load, { immediate: true })
watch([search, area, status, month], () => { page.value = 1 })
watch(lastPage, last => { if (page.value > last) page.value = last })
onBeforeUnmount(() => { sequence++ })
void loadAreas()
</script>

<template>
  <section class="meter-overview" aria-labelledby="meter-overview-title">
    <dl class="meter-stats" aria-label="Tổng hợp chỉ số theo kỳ">
      <div><dt>Tổng số phòng</dt><dd>{{ loading || error ? '—' : roomCount + ' phòng' }}</dd><small v-if="!loading && !error">{{ summary.saved }} đợt đã ghi, {{ summary.pending + summary.review }} đợt cần kiểm tra</small></div>
      <div><dt>Tiêu thụ điện trong kỳ</dt><dd>{{ loading || error ? '—' : number.format(totals.electricity) + ' kWh' }}</dd></div>
      <div><dt>Tiêu thụ nước trong kỳ</dt><dd>{{ loading || error ? '—' : number.format(totals.water) + ' m³' }}</dd></div>
    </dl>
    <div class="record-card meter-register">
      <h2 id="meter-overview-title"><WorkspaceIcon name="calendar" /> Đợt thuê cần ghi chỉ số <span v-if="monthLabel">· Tháng {{ monthLabel }}</span></h2>
      <div class="meter-controls">
        <label class="meter-search"><WorkspaceIcon name="search" /><input v-model="search" type="search" class="ui-input" placeholder="Nhập số phòng hoặc mã nhóm thuê…" aria-label="Tìm phòng hoặc nhóm thuê" /></label>
        <div class="meter-filters" role="group" aria-label="Trạng thái ghi chỉ số">
          <button v-for="tab in tabs" :key="tab.value" type="button" :aria-pressed="status === tab.value" @click="status = tab.value">{{ tab.label }} ({{ tab.value ? counts[tab.value] : matched.length }})</button>
        </div>
        <label v-if="areas.length"><span>Tầng / khu vực</span><select v-model="area" class="ui-select"><option value="">Tất cả</option><option v-for="label in areas" :key="label">{{ label }}</option></select></label>
        <label><span>Kỳ thanh toán</span><input v-model="month" type="month" lang="vi" class="ui-input" /></label>
      </div>
      <UiPageState v-if="loading" kind="loading" />
      <UiPageState v-else-if="error" kind="error" :description="error"><UiButton @click="load">Tải lại</UiButton></UiPageState>
      <UiPageState v-else-if="!visible.length" title="Chưa có đợt thuê phù hợp" description="Đổi kỳ thanh toán hoặc bộ lọc để tìm các phòng cần ghi chỉ số." />
      <template v-else>
        <div class="meter-table-scroll" role="region" tabindex="0" aria-label="Bảng chỉ số theo phòng">
          <table class="meter-table">
            <thead><tr><th scope="col">Phòng</th><th scope="col">Nhóm thuê</th><th scope="col">Chỉ số điện (kWh)</th><th scope="col">Chỉ số nước (m³)</th><th scope="col">Thành tiền tạm tính</th><th scope="col">Trạng thái</th><th scope="col">Thao tác</th></tr></thead>
            <tbody>
              <tr v-for="stay in visible" :key="stay.id">
                <th scope="row">{{ stay.room.room_number }}<small v-if="roomAreas[stay.room.id]">{{ roomAreas[stay.room.id] }}</small></th>
                <td data-label="Nhóm thuê">{{ stay.group }}</td>
                <td v-for="kind in (['electricity', 'water'] as const)" :key="kind" :data-label="kind === 'electricity' ? 'Chỉ số điện (kWh)' : 'Chỉ số nước (m³)'">
                  <span v-if="!cells(stay, kind).length">—</span>
                  <div v-for="row in cells(stay, kind)" :key="row.row_key" class="meter-value">
                    <span v-if="row.month_readings.length">{{ decimalText(row.month_readings[0]!.previous_reading) }} → {{ decimalText(row.month_readings[row.month_readings.length - 1]!.current_reading) }}</span>
                    <span v-else>{{ row.previous_reading === null ? '—' : decimalText(row.previous_reading) }} → —</span>
                    <strong v-if="row.month_readings.length">{{ number.format(consumption(row)) }} {{ kind === 'electricity' ? 'kWh' : 'm³' }}</strong>
                  </div>
                </td>
                <td data-label="Thành tiền tạm tính">{{ estimate(stay) }}</td>
                <td data-label="Trạng thái"><UiBadge :tone="stayStatus(stay) === 'saved' ? 'success' : 'neutral'">{{ statusNames[stayStatus(stay)] }}</UiBadge></td>
                <td data-label="Thao tác"><UiButton :variant="stayStatus(stay) === 'pending' ? 'primary' : 'secondary'" @click="emit('choose', stay.id, month, stayStatus(stay) === 'pending')">{{ stayStatus(stay) === 'pending' ? 'Ghi chỉ số' : 'Xem chỉ số' }}</UiButton></td>
              </tr>
            </tbody>
          </table>
        </div>
        <OwnerPager :page="page" :last-page="lastPage" :total="filtered.length" @change="page = $event" />
      </template>
    </div>
  </section>
</template>

<style scoped>
.meter-overview { display: grid; gap: 1rem; margin-block: 1rem; }
.meter-stats { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 1rem; margin: 0; }
.meter-stats > div { padding: 1rem; background: var(--color-surface, white); border: 1px solid var(--color-input-border, #dfe6ee); border-radius: .75rem; }
.meter-stats dt, .meter-stats small, .meter-table small { color: var(--color-text-muted, #526077); font-size: .8rem; }
.meter-stats dd { margin: .25rem 0 0; font-size: 1.2rem; font-weight: 700; }
.meter-register { min-width: 0; padding: 1rem; }
.meter-register h2 { display: flex; flex-wrap: wrap; align-items: center; gap: .4rem; margin: 0 0 .9rem; font-size: 1rem; }
.meter-controls { display: flex; flex-wrap: wrap; align-items: end; gap: .55rem; margin-bottom: .9rem; }
.meter-controls label { display: grid; gap: .2rem; font-size: .8rem; font-weight: 600; }
.meter-controls .meter-search { position: relative; flex: 1 1 12rem; }
.meter-search .workspace-icon { position: absolute; left: .65rem; top: 50%; transform: translateY(-50%); pointer-events: none; }
.meter-search input { padding-left: 2.15rem; }
.meter-filters { display: flex; flex-wrap: wrap; gap: .2rem; padding: .2rem; border-radius: .5rem; background: var(--color-primary-soft, #edf4fc); }
.meter-filters button { padding: .5rem; border: 1px solid transparent; border-radius: .4rem; background: transparent; color: inherit; font: inherit; font-size: .78rem; cursor: pointer; }
.meter-filters button[aria-pressed='true'] { border-color: var(--color-input-border, #dfe6ee); background: var(--color-surface, white); font-weight: 700; }
.meter-table-scroll { overflow-x: auto; border: 1px solid var(--color-input-border, #dfe6ee); border-radius: .55rem; }
.meter-table { min-width: 49rem; width: 100%; border-collapse: collapse; text-align: left; font-size: .85rem; }
.meter-table th, .meter-table td { padding: .65rem .75rem; vertical-align: middle; }
.meter-table thead { background: var(--color-primary-soft, #edf4fc); }
.meter-table tbody tr { border-top: 1px solid var(--color-input-border, #dfe6ee); }
.meter-table small { display: block; }
.meter-table .ui-button { white-space: nowrap; padding-inline: .65rem; }
.meter-value { display: grid; gap: .2rem; min-width: 7rem; font-variant-numeric: tabular-nums; }
.meter-value + .meter-value { margin-top: .35rem; }
@media (max-width: 620px) {
  .meter-stats { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: .5rem; }
  .meter-stats > :first-child { grid-column: 1 / -1; }
  .meter-register { padding: .75rem; }
}
</style>
