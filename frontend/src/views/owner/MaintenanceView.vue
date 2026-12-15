<script setup lang="ts">
import { useLiveRefresh } from '@/composables/useLiveRefresh'
import { computed, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import UiButton from '@/components/ui/UiButton.vue'
import UiBadge from '@/components/ui/UiBadge.vue'
import UiPageState from '@/components/ui/UiPageState.vue'
import WorkspaceIcon from '@/components/ui/WorkspaceIcon.vue'
import RemotePicker from '@/components/owner/RemotePicker.vue'
import MaintenancePhotos from '@/components/maintenance/MaintenancePhotos.vue'
import OwnerMaintenanceCreate from '@/components/maintenance/OwnerMaintenanceCreate.vue'
import { useOwnerList } from '@/composables/useOwnerApi'
import { formatDateTime } from '@/lib/notifications'
import { maintenanceStatuses, maintenanceStatusLabel, maintenanceStatusTone, type MaintenanceRequest, type MaintenanceStatus } from '@/types/maintenance'

const route = useRoute(), router = useRouter()
const { items, loading, loadError, page, lastPage, total, load, refresh } = useOwnerList<MaintenanceRequest>('/maintenance-requests')
const search = ref(''), status = ref(''), from = ref(''), until = ref('')
const room = ref<number[]>([]), reporter = ref<number[]>([]), submittedBy = ref<number | null>(null), filterError = ref('')
const creating = ref(false)
let sequence = 0
function positive(value: unknown) { const number = Number(value); return Number.isSafeInteger(number) && number > 0 ? number : null }
const savedRequestId = ref(positive(window.history.state?.savedMaintenanceId))
if (savedRequestId.value) window.history.replaceState({ ...window.history.state, savedMaintenanceId: null }, '')
const requestedPage = computed(() => positive(route.query.page) ?? 1)
const activeFilters = computed(() => Object.keys(route.query).some(key => key !== 'page'))
const advancedFilters = computed(() => Boolean(route.query.room_id || route.query.submitted_by || route.query.from || route.query.until))
function latestUpdate(item: MaintenanceRequest) {
  if (item.resolution) return item.resolution
  if (item.status === 'in_progress') return 'Đã tiếp nhận yêu cầu'
  if (item.status === 'resolved') return 'Yêu cầu đã hoàn thành'
  return item.reported_by_owner ? 'Chủ trọ vừa ghi nhận' : 'Người thuê mới gửi'
}
async function created(item: MaintenanceRequest) {
  creating.value = false
  await router.push(`/owner/maintenance/${item.id}`)
}
function chooseReporter(value: Record<string, unknown>) {
  const account = value.account
  submittedBy.value = account && typeof account === 'object' && 'id' in account ? positive(account.id) : null
}
async function applyFilters() {
  filterError.value = ''
  if (from.value && until.value && until.value < from.value) { filterError.value = 'Ngày kết thúc cần từ ngày bắt đầu trở đi.'; return }
  await router.replace({ path: '/owner/maintenance', query: {
    q: search.value.trim() || undefined, status: status.value || undefined,
    room_id: room.value[0] ? String(room.value[0]) : undefined,
    submitted_by: submittedBy.value ? String(submittedBy.value) : undefined,
    from: from.value ? `${from.value} 00:00:00` : undefined,
    until: until.value ? `${until.value} 23:59:59` : undefined,
  } })
}
async function changePage(next: number) { await router.replace({ query: { ...route.query, page: next > 1 ? String(next) : undefined } }) }
watch(reporter, (value, previous) => { if (!value.length && previous.length) submittedBy.value = null })
watch(() => route.fullPath, async (_path, previous) => {
  const current = ++sequence
  if (previous) savedRequestId.value = null
  search.value = typeof route.query.q === 'string' ? route.query.q.slice(0, 150) : ''
  status.value = maintenanceStatuses.includes(route.query.status as MaintenanceStatus) ? String(route.query.status) : ''
  from.value = typeof route.query.from === 'string' ? route.query.from.slice(0, 10) : ''
  until.value = typeof route.query.until === 'string' ? route.query.until.slice(0, 10) : ''
  room.value = positive(route.query.room_id) ? [positive(route.query.room_id)!] : []
  submittedBy.value = positive(route.query.submitted_by)
  if (!submittedBy.value) reporter.value = []
  const filters: Record<string, unknown> = {}
  if (search.value.trim()) filters.q = search.value.trim()
  if (status.value) filters.status = status.value
  for (const key of ['room_id', 'submitted_by', 'occupancy_id', 'rental_group_id']) if (positive(route.query[key])) filters[key] = positive(route.query[key])
  for (const key of ['from', 'until']) if (typeof route.query[key] === 'string' && route.query[key]) filters[key] = route.query[key]
  await load(requestedPage.value, filters)
  if (current === sequence && !loadError.value && page.value !== requestedPage.value) await changePage(page.value)
}, { immediate: true })
useLiveRefresh('property', () => !loading.value ? refresh() : false)
</script>

<template>
  <section class="management-page owner-ledger maintenance-page">
    <header class="management-header workflow-header ledger-heading">
      <div>
        <h1><WorkspaceIcon name="repair" />Yêu cầu sửa chữa</h1>
        <p>Tiếp nhận, theo dõi tiến độ và xử lý các báo hỏng từ người thuê phòng.</p>
      </div>
      <div class="button-row">
        <UiButton aria-haspopup="dialog" @click="creating = true"><WorkspaceIcon name="plus" />Tạo yêu cầu mới</UiButton>
        <UiButton variant="ghost" :loading="loading" @click="load()">Làm mới danh sách</UiButton>
      </div>
    </header>
    <form class="ledger-filters maintenance-filters" @submit.prevent="applyFilters">
      <div class="ledger-filter-main">
        <div class="ledger-search"><WorkspaceIcon name="search" /><input v-model="search" class="ui-input" type="search" aria-label="Tìm yêu cầu" placeholder="Tìm yêu cầu..." maxlength="150" /></div>
        <div class="ledger-control">
          <WorkspaceIcon name="filter" /><span aria-hidden="true">Trạng thái yêu cầu:</span>
          <select v-model="status" aria-label="Trạng thái yêu cầu"><option value="">Tất cả trạng thái</option><option v-for="maintenanceState in maintenanceStatuses" :key="maintenanceState" :value="maintenanceState">{{ maintenanceStatusLabel(maintenanceState) }}</option></select>
        </div>
        <UiButton type="submit" :disabled="loading">Áp dụng bộ lọc</UiButton>
      </div>
      <details class="repair-extra-filters">
        <summary>
          <WorkspaceIcon name="chevron-right" />
          <strong>Bộ lọc thêm</strong>
          <span v-if="advancedFilters" class="repair-filter-chip repair-filter-chip--active">Đang lọc</span>
          <span class="repair-filter-chip">Theo phòng</span>
          <span class="repair-filter-chip">Theo người gửi</span>
          <span class="repair-filter-chip">Khoảng thời gian</span>
        </summary>
        <div class="repair-extra-body">
          <div class="workflow-extra-fields">
            <label>Gửi từ ngày<input v-model="from" type="date" class="ui-input" /></label>
            <label>Gửi đến ngày<input v-model="until" type="date" class="ui-input" :min="from || undefined" /></label>
          </div>
          <div class="management-grid">
            <RemotePicker v-model="room" label="Phòng báo hỏng" path="/rooms" label-key="room_number" />
            <RemotePicker v-model="reporter" label="Người gửi báo hỏng" path="/tenants" label-key="full_name" any-account @choose="chooseReporter" />
          </div>
          <p v-if="submittedBy && !reporter.length" class="help-text">Đang lọc theo người gửi từ đường dẫn.</p>
          <UiButton type="submit" variant="secondary" :disabled="loading">Áp dụng lựa chọn</UiButton>
        </div>
      </details>
      <div v-if="filterError || activeFilters" class="repair-filter-feedback">
        <p v-if="filterError" class="form-error" role="alert">{{ filterError }}</p>
        <UiButton v-if="activeFilters" variant="ghost" :disabled="loading" @click="router.replace('/owner/maintenance')">Xóa bộ lọc</UiButton>
      </div>
    </form>
    <UiPageState v-if="loading" kind="loading" title="Đang tải yêu cầu sửa chữa…" />
    <UiPageState v-else-if="loadError" kind="error" :description="loadError"><UiButton @click="load()">Tải lại</UiButton></UiPageState>
    <UiPageState v-else-if="!items.length" title="Chưa có yêu cầu phù hợp" description="Yêu cầu báo hỏng do người thuê gửi sẽ xuất hiện tại đây. Bạn có thể thay đổi bộ lọc để xem thêm." />
    <template v-else>
      <p class="help-text result-count">{{ total }} yêu cầu{{ activeFilters ? ' phù hợp với bộ lọc' : '' }} · Mới nhất trước</p>
      <div class="repair-list">
        <article v-for="item in items" :key="item.id" class="repair-list-row" :class="{ 'recently-saved': item.id === savedRequestId }" :aria-labelledby="`maintenance-title-${item.id}`">
          <header>
            <div>
              <h2 :id="`maintenance-title-${item.id}`">{{ item.title }}</h2>
              <span class="repair-context">Phòng {{ item.room.room_number }} · {{ formatDateTime(item.submitted_at) }}<template v-if="item.id === savedRequestId"> · Vừa cập nhật</template></span>
            </div>
            <UiBadge :tone="maintenanceStatusTone(item.status)">{{ item.status === 'resolved' ? 'Đã hoàn thành' : maintenanceStatusLabel(item.status) }}</UiBadge>
          </header>
          <p class="repair-update"><strong>Cập nhật gần nhất:</strong> {{ latestUpdate(item) }}</p>
          <div class="repair-attachments">
            <MaintenancePhotos v-if="item.photos.length" :request-id="item.id" :photos="item.photos" thumbnail />
          </div>
          <footer>
            <RouterLink v-if="item.status === 'submitted' && item.can_process" class="ledger-link ledger-link--primary" :to="{ path: `/owner/maintenance/${item.id}`, query: { action: 'receive' } }">Tiếp nhận ngay <WorkspaceIcon name="arrow-right" /></RouterLink>
            <RouterLink v-else class="ledger-link" :to="`/owner/maintenance/${item.id}`" :aria-label="`Xem yêu cầu ${item.title}`">Xem yêu cầu <WorkspaceIcon name="arrow-right" /></RouterLink>
          </footer>
        </article>
      </div>
      <nav v-if="lastPage > 1" class="owner-pagination" aria-label="Phân trang yêu cầu sửa chữa"><span>Trang {{ page }} / {{ lastPage }} · {{ total }} yêu cầu</span><div class="button-row"><UiButton variant="secondary" :disabled="page <= 1 || loading" @click="changePage(page - 1)">Trang trước</UiButton><UiButton variant="secondary" :disabled="page >= lastPage || loading" @click="changePage(page + 1)">Trang sau</UiButton></div></nav>
    </template>
    <OwnerMaintenanceCreate :open="creating" @close="creating = false" @saved="created" />
  </section>
</template>

<style scoped>
.maintenance-filters { margin-bottom: 14px; }
.repair-extra-filters { border-top: 1px solid var(--color-border); }
.repair-extra-filters summary { display: flex; align-items: center; flex-wrap: wrap; gap: 7px; min-height: 50px; padding: 8px 14px; cursor: pointer; font-size: 13px; }
.repair-extra-filters summary::-webkit-details-marker { display: none; }
.repair-extra-filters[open] summary > svg { transform: rotate(90deg); }
.repair-extra-filters summary strong { margin-inline-end: 6px; font-weight: 650; }
.repair-filter-chip { padding: 3px 9px; border: 1px solid var(--color-border); border-radius: 999px; background: #fafbfc; }
.repair-filter-chip--active { background: var(--color-primary-soft); color: var(--color-primary); }
.repair-extra-body { padding: 5px 14px 14px; }
.repair-extra-body .management-grid { margin: 12px 0; }
.repair-filter-feedback { display: flex; align-items: center; flex-wrap: wrap; justify-content: flex-end; gap: 8px; padding: 0 12px; }
.repair-filter-feedback .form-error { margin-inline-end: auto; }
.result-count { margin: 0 0 13px; }
.repair-list { border: 1px solid var(--color-border); border-radius: 12px; background: var(--color-surface); overflow: clip; }
.repair-list-row { display: grid; grid-template-columns: minmax(250px, 33%) minmax(160px, 1fr) minmax(105px, .45fr) minmax(130px, .5fr); align-items: center; gap: 12px; min-height: 74px; padding: 12px 15px; }
.repair-list-row + .repair-list-row { border-top: 1px solid var(--color-border); }
.repair-list-row > header { display: flex; justify-content: space-between; align-items: center; gap: 8px; }
.repair-list-row > header > div { min-width: 0; }
.repair-list-row h2 { margin: 0 0 3px; font-size: 16px; line-height: 1.3; }
.repair-list-row .ui-badge { padding: 2px 8px; border-radius: 999px; }
.repair-context, .repair-update { color: var(--color-text-secondary); font-size: 13px; }
.repair-update { display: -webkit-box; -webkit-box-orient: vertical; -webkit-line-clamp: 2; overflow: hidden; margin: 0; }
.repair-update strong { color: var(--color-text); }
.repair-list-row > footer { display: flex; justify-content: flex-end; }
.repair-list-row > footer a { white-space: nowrap; }
@media (max-width: 900px) {
  .repair-list-row { grid-template-columns: minmax(0, 1fr) auto; gap: 8px 12px; }
  .repair-list-row > header { grid-column: 1 / -1; }
  .repair-attachments { text-align: end; }
  .repair-list-row > footer { grid-column: 1 / -1; }
}
@media (max-width: 500px) {
  .maintenance-filters .ledger-control > span { font-size: 12px; }
  .repair-extra-body .management-grid, .repair-list-row { grid-template-columns: minmax(0, 1fr); }
  .repair-list-row > header { flex-wrap: wrap; }
  .repair-attachments { text-align: start; }
  .repair-attachments:empty { display: none; }
}
</style>
