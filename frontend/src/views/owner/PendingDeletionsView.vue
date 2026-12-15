<script setup lang="ts">
import { onBeforeUnmount, ref } from 'vue'
import OwnerPager from '@/components/owner/OwnerPager.vue'
import ScheduledDeletionPurgeDialog from '@/components/owner/ScheduledDeletionPurgeDialog.vue'
import UiButton from '@/components/ui/UiButton.vue'
import UiDialog from '@/components/ui/UiDialog.vue'
import UiNotice from '@/components/ui/UiNotice.vue'
import UiPageState from '@/components/ui/UiPageState.vue'
import WorkspaceIcon from '@/components/ui/WorkspaceIcon.vue'
import { useOwnerApi, useOwnerList } from '@/composables/useOwnerApi'
import { toApiError } from '@/lib/api'
import { formatDateTime } from '@/lib/notifications'

type Job = { id: number; label: string; purge_at: string; problem: string | null; cleaning_photos: boolean; impact: { label: string; count: number }[] }
type BulkPreview = {
  eligible: { id: number; label: string; confirmation: string; impact: Job['impact']; archives_monthly_totals: boolean }[]
  blocked: { id: number; label: string; reason: string }[]
}
type BulkResult = { deleted: number[]; blocked: { id: number; reason: string }[] }
const { items, loading, loadError, page, lastPage, total, load } = useOwnerList<Job>('/scheduled-deletions')
const { get, write, busy, error, clearError } = useOwnerApi()
const notice = ref(window.history.state?.deletionConfirmed === true ? 'Đã xóa vĩnh viễn mục đã chọn.' : '')
if (notice.value) window.history.replaceState({ ...window.history.state, deletionConfirmed: null }, '')
const purgeJobId = ref<number | null>(null)
const bulkOpen = ref(false), bulkLoading = ref(false), bulkError = ref('')
const bulkPreview = ref<BulkPreview | null>(null)
const bulkBlocked = ref<BulkPreview['blocked']>([])
let bulkSequence = 0
onBeforeUnmount(() => { bulkSequence++ })

async function cancel(job: Job) {
  if (busy.value) return
  notice.value = ''
  try {
    await write('delete', '/scheduled-deletions/' + job.id)
    notice.value = 'Đã hủy xóa ' + job.label + '.'
    await load()
  } catch { /* The API error is displayed above the list. */ }
}

function openPurge(id: number) {
  notice.value = ''
  clearError()
  purgeJobId.value = id
}

async function onPurged(label: string) {
  purgeJobId.value = null
  notice.value = 'Đã xóa vĩnh viễn ' + label + '.'
  await load()
}

async function openBulk() {
  if (busy.value) return
  const current = ++bulkSequence
  clearError()
  bulkOpen.value = true
  bulkPreview.value = null
  bulkError.value = ''
  bulkLoading.value = true
  try {
    const result = await get<{ data: BulkPreview }>('/scheduled-deletions/purge-batch/preview')
    if (current === bulkSequence) bulkPreview.value = result.data
  } catch (caught) {
    if (current === bulkSequence) bulkError.value = toApiError(caught).message
  } finally {
    if (current === bulkSequence) bulkLoading.value = false
  }
}

function closeBulk() {
  if (busy.value) return
  bulkSequence++
  bulkOpen.value = false
}

async function purgeBulk() {
  const preview = bulkPreview.value
  if (!preview?.eligible.length || busy.value) return
  const current = bulkSequence
  bulkError.value = ''
  try {
    const jobs = preview.eligible.map(({ id, confirmation }) => ({ id, confirmation }))
    const { data } = await write<{ data: BulkResult }>('post', '/scheduled-deletions/purge-batch', { jobs })
    if (current !== bulkSequence) return
    notice.value = data.deleted.length ? `Đã xử lý xóa vĩnh viễn ${data.deleted.length} mục.` : ''
    const labels = new Map(preview.eligible.map(item => [item.id, item.label]))
    bulkBlocked.value = [...preview.blocked, ...data.blocked.map(item => ({ ...item, label: labels.get(item.id) ?? `Mục #${item.id}` }))]
    closeBulk()
  } catch (caught) {
    if (current !== bulkSequence) return
    bulkError.value = toApiError(caught).message
    clearError()
    bulkPreview.value = null
  } finally {
    if (current === bulkSequence || !bulkOpen.value) await load(1)
  }
}

void load()
</script>

<template>
  <section class="management-page deletion-page">
    <header class="management-header deletion-heading">
      <div>
        <h1>Chờ xóa <span class="deletion-mark" aria-hidden="true"><WorkspaceIcon name="trash" /><WorkspaceIcon name="clock" /></span></h1>
        <p>Dữ liệu được lên lịch xóa sau 3 ngày. Bạn có thể hủy lịch hoặc xác nhận xóa ngay.</p>
      </div>
      <div class="button-row">
        <UiButton variant="secondary" :loading="loading" :disabled="busy" @click="bulkBlocked = []; load()"><WorkspaceIcon name="refresh" />Làm mới</UiButton>
        <UiButton class="bulk-delete-button" variant="danger" :disabled="loading || busy || !!loadError || !total" aria-haspopup="dialog" @click="openBulk">Xóa tất cả ngay</UiButton>
      </div>
    </header>
    <UiNotice v-if="notice" tone="success">{{ notice }}</UiNotice>
    <UiNotice v-if="error" tone="danger">{{ error }}</UiNotice>
    <UiNotice v-if="bulkBlocked.length" tone="warning" title="Các mục chưa xóa">
      <ul class="bulk-impact"><li v-for="item in bulkBlocked" :key="item.id"><strong>{{ item.label }}</strong> · {{ item.reason }}</li></ul>
    </UiNotice>
    <UiPageState v-if="loading" kind="loading" />
    <UiPageState v-else-if="loadError" kind="error" :description="loadError"><UiButton variant="secondary" @click="load()">Tải lại</UiButton></UiPageState>
    <section v-else-if="!items.length" class="record-card deletion-empty" aria-labelledby="deletion-empty-title">
      <div class="deletion-art" aria-hidden="true">
        <WorkspaceIcon class="empty-document" name="invoice" />
        <WorkspaceIcon class="empty-clock" name="clock" />
        <WorkspaceIcon class="empty-trash" name="trash" />
        <span class="empty-shine"></span>
      </div>
      <h2 id="deletion-empty-title">Chưa có mục chờ xóa</h2>
      <p>Phòng, hóa đơn và dữ liệu đã lên lịch xóa sẽ xuất hiện tại đây trong thời gian chờ 3 ngày.</p>
      <div class="deletion-info"><WorkspaceIcon name="clock" /><span>Bạn có thể hủy lịch trong thời gian chờ. Dữ liệu đã xóa vĩnh viễn sẽ không thể khôi phục.</span></div>
    </section>
    <div v-else class="rb7-record-list">
      <article v-for="job in items" :key="job.id" class="record-card rb7-record-row">
        <div class="deletion-summary">
          <h2>{{ job.label }}</h2>
          <p v-if="job.cleaning_photos" class="help-text">Đã xóa dữ liệu, đang dọn ảnh.</p>
          <p v-else-if="job.problem" class="form-error">{{ job.problem }}</p>
          <p v-else class="help-text">Thời điểm xóa <time :datetime="job.purge_at">{{ formatDateTime(job.purge_at) }}</time></p>
        </div>
        <ul class="deletion-impact" aria-label="Phạm vi đã lên lịch">
          <li v-for="item in job.impact" :key="item.label">{{ item.label }} · {{ item.count }}</li>
        </ul>
        <footer v-if="!job.cleaning_photos">
          <UiButton variant="secondary" :disabled="busy" @click="cancel(job)">Hủy xóa</UiButton>
          <UiButton v-if="!job.problem" variant="danger" :disabled="busy" @click="openPurge(job.id)">Xóa vĩnh viễn ngay</UiButton>
        </footer>
      </article>
    </div>
    <OwnerPager v-if="lastPage > 1" :page="page" :last-page="lastPage" :total="total" :loading="loading" @change="load($event)" />
    <ScheduledDeletionPurgeDialog :job-id="purgeJobId" @close="purgeJobId = null" @deleted="onPurged" />
    <UiDialog :open="bulkOpen" title="Xóa vĩnh viễn các mục chờ xóa" @update:open="value => { if (!value) closeBulk() }">
      <p v-if="bulkLoading" role="status">Đang kiểm tra phạm vi xóa…</p>
      <p v-else-if="bulkError" class="form-error" role="alert">{{ bulkError }}</p>
      <template v-else-if="bulkPreview">
        <template v-if="bulkPreview.eligible.length">
          <p>{{ bulkPreview.eligible.length }} mục đủ điều kiện. Sau khi xác nhận, dữ liệu và các mục liên quan dưới đây sẽ bị xóa vĩnh viễn.</p>
          <ul class="bulk-impact">
            <li v-for="item in bulkPreview.eligible" :key="item.id">
              <strong>{{ item.label }}</strong>
              <span>{{ item.impact.map(impact => impact.label + ' · ' + impact.count).join(' / ') }}</span>
            </li>
          </ul>
          <p v-if="bulkPreview.eligible.some(item => item.archives_monthly_totals)" class="help-text">Hệ thống giữ số liệu tổng hợp theo tháng để đối chiếu sau khi xóa.</p>
          <p v-if="bulkPreview.eligible.some(item => item.impact.some(impact => impact.label === 'Phiếu thu'))" class="help-text">Xóa phiếu thu trong RentBase không hoàn tiền đã chuyển qua ngân hàng.</p>
        </template>
        <p v-else>Hiện chưa có mục đủ điều kiện xóa ngay.</p>
        <ul v-if="bulkPreview.blocked.length" class="bulk-impact">
          <li v-for="item in bulkPreview.blocked" :key="item.id"><strong>{{ item.label }}</strong>{{ item.reason }}</li>
        </ul>
      </template>
      <template #actions>
        <UiButton variant="secondary" :disabled="busy" @click="closeBulk">Quay lại</UiButton>
        <UiButton v-if="bulkError" variant="secondary" @click="openBulk">Kiểm tra lại</UiButton>
        <UiButton v-if="bulkPreview?.eligible.length" variant="danger" :loading="busy" @click="purgeBulk">Xác nhận xóa {{ bulkPreview.eligible.length }} mục</UiButton>
      </template>
    </UiDialog>
  </section>
</template>

<style scoped>
.deletion-page > .deletion-heading { align-items: center; gap: 12px 20px; margin-bottom: 36px; }
.deletion-page > .deletion-heading h1 { display: flex; align-items: center; gap: 13px; font-size: clamp(34px, 4vw, 46px); line-height: 1.15; }
.deletion-heading p { margin: 7px 0 0; }
.deletion-mark { position: relative; display: inline-flex; color: #5279bc; }
.deletion-mark > svg:first-child { width: 27px; height: 27px; }
.deletion-mark > svg:last-child { position: absolute; inset-inline-end: -4px; bottom: -2px; width: 15px; height: 15px; padding: 2px; border-radius: 50%; color: #fff; background: #b6525c; }
.deletion-heading .bulk-delete-button:disabled { opacity: 1; color: #647084; background: #e8ebf0; }
.deletion-empty { display: grid; justify-items: center; gap: 10px; min-height: 412px; padding: 41px 26px; text-align: center; }
.deletion-empty h2 { margin: 12px 0 0; font-size: 22px; }
.deletion-empty p { max-width: 465px; margin: 0; font-size: 14px; line-height: 1.65; color: var(--color-text-secondary); }
.deletion-art { position: relative; width: 150px; height: 150px; border-radius: 50%; background: linear-gradient(140deg, #edf4ff 23%, #fef1ef 80%); }
.deletion-art > svg { position: absolute; }
.empty-document { width: 93px; height: 93px; left: 28px; top: 29px; color: #6c8abd; filter: drop-shadow(0 3px 5px #6d89b835); }
.empty-clock, .empty-trash { width: 42px; height: 42px; padding: 4px; border-radius: 12px; }
.empty-clock { left: 19px; top: 23px; color: #376395; background: #e5f0ff; }
.empty-trash { right: 20px; bottom: 20px; color: #b64e4d; background: #ffded9; }
.empty-shine { position: absolute; right: 24px; top: 22px; width: 9px; height: 9px; transform: rotate(45deg); border-radius: 2px; background: #aec4e6; }
.deletion-info { display: flex; align-items: center; gap: 8px; margin-top: 16px; padding: 10px 14px; border-radius: 8px; border: 1px solid #cedeed; color: #304d70; background: #edf5fd; font-size: 13px; text-align: start; }
.bulk-impact { display: grid; gap: 8px; padding-left: 0; list-style: none; }
.bulk-impact li { display: grid; gap: 2px; padding: 7px 0; border-bottom: 1px solid var(--color-border); font-size: 14px; }
.deletion-summary h2 { margin: 0 0 5px; }
.deletion-summary p { margin: 0; }
.deletion-impact { display: flex; flex-wrap: wrap; gap: 6px; padding: 0; list-style: none; }
.deletion-impact li {
  padding: 3px 8px;
  border-radius: 6px;
  color: var(--color-primary);
  background: var(--color-primary-soft);
  font-size: 13px;
}
@media (max-width: 600px) {
  .deletion-page > .deletion-heading { margin-bottom: 21px; }
  .deletion-empty { min-height: 0; padding: 28px 15px; }
  .deletion-art { transform: scale(.86); margin-block: -9px; }
  .deletion-info { align-items: start; }
}
</style>
