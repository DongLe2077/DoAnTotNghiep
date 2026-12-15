<script setup lang="ts">
import { useLiveRefresh } from '@/composables/useLiveRefresh'
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import MaintenancePhotos from '@/components/maintenance/MaintenancePhotos.vue'
import UiButton from '@/components/ui/UiButton.vue'
import UiBadge from '@/components/ui/UiBadge.vue'
import UiNotice from '@/components/ui/UiNotice.vue'
import UiPageState from '@/components/ui/UiPageState.vue'
import WorkspaceIcon from '@/components/ui/WorkspaceIcon.vue'
import OwnerPager from '@/components/owner/OwnerPager.vue'
import { useTenantApi, useTenantList, useTenantResource } from '@/composables/useTenantApi'
import { toApiError } from '@/lib/api'
import { formatDateTime } from '@/lib/notifications'
import { useAuthStore } from '@/stores/auth'
import { maintenanceStatusLabel, maintenanceStatuses, maintenanceStatusTone, type MaintenanceStatus } from '@/types/maintenance'
import type { EligibleStay, MyMaintenance } from '@/types/tenant'
const route = useRoute(), router = useRouter(), q = ref('')
const selectedStatus = computed(() => maintenanceStatuses.find(status => status === route.query.status) ?? '')
const statusChoices: { key: MaintenanceStatus | ''; label: string }[] = [
  { key: '', label: 'Tất cả' },
  { key: 'in_progress', label: 'Đang xử lý' },
  { key: 'resolved', label: 'Đã sửa xong' },
  { key: 'submitted', label: 'Chờ tiếp nhận' },
]
const hasFilters = computed(() => Boolean(selectedStatus.value || String(route.query.q ?? '').trim()))
const filtersOpen = ref(false)
const { items, page, lastPage, total, loading, error, load, refresh } = useTenantList<MyMaintenance>('/maintenance-requests')
const client = useTenantApi(), eligible = ref<EligibleStay[]>([]), eligibilityError = ref(''), checking = ref(true)
const auth = useAuthStore()
const { data: contact, load: loadContact, refresh: refreshContact } = useTenantResource<{ contact_name: string | null; phone: string | null }>('/workspace', false)
const contactPhone = computed(() => contact.value?.phone?.replace(/[^+\d]/g, '') ?? '')
let alive = true, sequence = 0
onBeforeUnmount(() => { alive = false; sequence++ })
async function checkEligibility() {
  const current = ++sequence; checking.value = true; eligible.value = []; eligibilityError.value = ''
  try { const result = await client.get<{ data: EligibleStay[] }>('/maintenance-requests/eligible-occupancies'); if (alive && current === sequence) eligible.value = result.data }
  catch (caught) { if (alive && current === sequence) eligibilityError.value = toApiError(caught).message }
  finally { if (alive && current === sequence) checking.value = false }
}
function filters(status = selectedStatus.value, search = q.value) {
  return { ...(search.trim() ? { q: search.trim() } : {}), ...(status ? { status } : {}) }
}
function filter(status = selectedStatus.value, search = q.value) {
  const applied = filters(status, search)
  const next = router.resolve({ path: route.path, query: applied })
  if (next.fullPath === route.fullPath) void load(1, applied)
  else void router.replace(next.fullPath)
}
watch(() => route.query, query => {
  q.value = typeof query.q === 'string' ? query.q.slice(0, 150) : ''
  if (q.value.trim()) filtersOpen.value = true
  void load(1, filters())
}, { immediate: true })
void checkEligibility()
if (auth.user?.properties) void loadContact()
useLiveRefresh('property', () => {
  if (loading.value) return false
  return auth.user?.properties ? Promise.all([refresh(), refreshContact()]) : refresh()
})
</script>
<template>
  <section class="tenant-activity tenant-maintenance">
    <header class="activity-intro">
      <div>
        <span class="activity-kicker"><WorkspaceIcon name="repair" />Hỗ trợ nơi ở</span>
        <h1>Báo hỏng của tôi</h1>
        <p>Báo sự cố cho chủ trọ và theo dõi tiến độ sửa chữa của từng yêu cầu.</p>
      </div>
      <RouterLink v-if="eligible.length" class="rb7-action" to="/tenant/maintenance/new"><WorkspaceIcon name="repair" />Gửi báo hỏng</RouterLink>
    </header>
    <UiNotice v-if="eligibilityError" tone="warning">Chưa kiểm tra được quyền gửi báo hỏng. {{ eligibilityError }} <UiButton variant="ghost" @click="checkEligibility">Kiểm tra lại quyền</UiButton></UiNotice>
    <UiNotice v-else-if="!checking && !eligible.length" tone="info" title="Ai có thể gửi báo hỏng?">Người đại diện đang cư trú gửi yêu cầu cho phòng. Bạn có thể theo dõi những yêu cầu mình đã gửi trước đây.</UiNotice>
    <div class="activity-filters">
      <div class="activity-filter-bar maintenance-filter-bar">
        <button class="activity-filter-toggle" type="button" :aria-expanded="filtersOpen" aria-controls="tenant-maintenance-filters" @click="filtersOpen = !filtersOpen">
          <span class="activity-chevron" aria-hidden="true"></span>Tìm và lọc báo hỏng
        </button>
        <div class="maintenance-chips" role="group" aria-label="Trạng thái báo hỏng">
          <button v-for="status in statusChoices" :key="status.key" type="button" :aria-pressed="status.key === selectedStatus" @click="filter(status.key)">{{ status.label }}</button>
        </div>
      </div>
      <form v-show="filtersOpen" id="tenant-maintenance-filters" class="activity-filter-fields maintenance-filter-fields" @submit.prevent="filter()">
        <label>Tìm yêu cầu<input v-model="q" class="ui-input" maxlength="150" type="search" placeholder="Nhập tiêu đề hoặc nội dung" /></label>
        <UiButton type="submit" variant="secondary" :loading="loading">Lọc yêu cầu</UiButton>
        <UiButton variant="ghost" :loading="loading || checking" @click="load(); checkEligibility()">Làm mới yêu cầu</UiButton>
        <RouterLink v-if="hasFilters" class="activity-plain" :to="route.path" @click="filtersOpen = false">Xóa bộ lọc</RouterLink>
      </form>
    </div>
    <UiPageState v-if="loading" kind="loading" skeleton="cards" title="Đang tải báo hỏng…" />
    <UiPageState v-else-if="error" kind="error" :description="error"><UiButton @click="load()">Tải lại</UiButton></UiPageState>
    <UiPageState v-else-if="!items.length" :title="hasFilters ? 'Chưa có yêu cầu phù hợp' : 'Bạn chưa gửi báo hỏng nào'" :description="hasFilters ? 'Xóa bộ lọc để xem tất cả báo hỏng của bạn.' : 'Các yêu cầu bạn gửi sẽ xuất hiện tại đây để theo dõi tiến độ.'" />
    <section v-else aria-labelledby="tenant-reports-heading">
      <header class="activity-results-heading">
        <h2 id="tenant-reports-heading">Yêu cầu đã gửi</h2><span>{{ items.length }} yêu cầu đang hiển thị</span>
      </header>
      <div class="activity-list">
        <article v-for="report in items" :key="report.id" class="activity-row maintenance-row">
          <header>
            <span class="maintenance-room">Phòng {{ report.room.room_number }}</span>
            <h3>{{ report.title }}</h3>
            <UiBadge :tone="maintenanceStatusTone(report.status)">{{ maintenanceStatusLabel(report.status) }}</UiBadge>
          </header>
          <div class="maintenance-row-facts">
            <p><WorkspaceIcon name="calendar" />Gửi lúc {{ formatDateTime(report.submitted_at) }}</p>
            <p v-if="report.resolution"><WorkspaceIcon name="repair" /><span>Chủ trọ cập nhật · {{ report.resolution }}</span></p>
            <MaintenancePhotos v-if="report.photos.length" :request-id="report.id" :photos="report.photos" audience="tenant" thumbnail />
          </div>
          <footer class="activity-row-actions">
            <RouterLink class="record-link" :to="`/tenant/maintenance/${report.id}`" :aria-label="`Xem tiến độ và ảnh: ${report.title}`">Xem tiến độ và ảnh <WorkspaceIcon name="arrow-right" /></RouterLink>
          </footer>
        </article>
      </div>
    </section>
    <OwnerPager v-if="!error && lastPage > 1" :page="page" :last-page="lastPage" :total="total" :loading="loading" @change="load($event)" />
    <aside v-if="contactPhone" class="activity-contact">
      <WorkspaceIcon name="phone" />
      <p>Cần hỗ trợ gấp tại khu trọ? Liên hệ {{ contact?.contact_name || 'chủ trọ' }} qua <a :href="'tel:' + contactPhone">{{ contact?.phone }}</a>.</p>
    </aside>
  </section>
</template>

<style scoped src="./tenant-activity.css" />
