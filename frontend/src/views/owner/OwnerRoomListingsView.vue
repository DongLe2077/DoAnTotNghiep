<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import RoomMap from '@/components/marketplace/RoomMap.vue'
import OwnerListingPhoto from '@/components/owner/OwnerListingPhoto.vue'
import RoomPhotos from '@/components/owner/RoomPhotos.vue'
import RemotePicker from '@/components/owner/RemotePicker.vue'
import OwnerPager from '@/components/owner/OwnerPager.vue'
import UiButton from '@/components/ui/UiButton.vue'
import UiDialog from '@/components/ui/UiDialog.vue'
import UiBadge from '@/components/ui/UiBadge.vue'
import UiPageState from '@/components/ui/UiPageState.vue'
import WorkspaceIcon from '@/components/ui/WorkspaceIcon.vue'
import { useLiveRefresh } from '@/composables/useLiveRefresh'
import { api, prepareCsrf, toApiError } from '@/lib/api'
import { formatMoney } from '@/lib/format'
import type { LocationPrecision, MapPoint, OwnerListing } from '@/types/marketplace'
import type { Paged } from '@/types/property-onboarding'

const endpoint = '/owner/marketplace/listings'
type ListingPage = Paged<OwnerListing> & { summary: { active: number; inactive: number } }
const results = ref<ListingPage>()
const editing = ref<OwnerListing | 'new' | null>(null)
const hiding = ref<OwnerListing>()
const roomIds = ref<number[]>([])
const photo = ref<File>()
const fileInput = ref<HTMLInputElement>()
const publicSelection = ref<number[]>([])
const selectionDirty = ref(false), albumBusy = ref(false)
const listingRoomId = computed(() => editing.value === 'new' ? roomIds.value[0] ?? null : editing.value?.room_id ?? null)
function chooseAlbum(ids: number[]) {
  publicSelection.value = ids
  selectionDirty.value = true
  photo.value = undefined
  form.remove_photo = false
}
watch(roomIds, () => {
  if (editing.value === 'new') {
    publicSelection.value = []
    selectionDirty.value = false
    albumBusy.value = false
    photo.value = undefined
    form.remove_photo = false
  }
})
const loading = ref(false)
const busy = ref(false)
const error = ref('')
const pageError = ref('')
const success = ref('')
const blank = {
  title: '', area: '', area_m2: '', description: '', amenities: '', fee_notes: '', published: false, sharing: false, remove_photo: false,
  latitude: '' as number | '', longitude: '' as number | '',
}
const form = reactive({ ...blank })
const precision = ref<LocationPrecision>('approximate')
const mapOpen = ref(false)
const mapPoint = computed<MapPoint | null>(() => {
  const { latitude, longitude } = form
  return latitude !== '' && longitude !== '' && Number.isFinite(latitude) && Number.isFinite(longitude)
    && Math.abs(latitude) <= 85 && Math.abs(longitude) <= 180 ? { latitude, longitude } : null
})

function choosePoint(point: MapPoint) {
  form.latitude = Number(point.latitude.toFixed(6))
  form.longitude = Number(point.longitude.toFixed(6))
}

let loadVersion = 0
onBeforeUnmount(() => { loadVersion++ })

async function load(page = 1, background = false) {
  const version = ++loadVersion
  if (!background) { loading.value = true; pageError.value = '' }
  try {
    const { data } = await api.get<ListingPage>(endpoint, { params: { page } })
    if (version !== loadVersion) return
    if (page > data.meta.last_page) return load(data.meta.last_page, background)
    results.value = data
    pageError.value = ''
  } catch (e) {
    if (version !== loadVersion) return
    const failure = toApiError(e)
    if (!background || [401, 403, 404, 409].includes(failure.status)) {
      results.value = undefined
      if ([401, 403, 404, 409].includes(failure.status) && !busy.value) {
        editing.value = null
        hiding.value = undefined
      }
      pageError.value = failure.message
    }
  } finally {
    if (version === loadVersion) loading.value = false
  }
}

function edit(row: OwnerListing | 'new') {
  editing.value = row
  roomIds.value = []
  photo.value = undefined
  publicSelection.value = row === 'new' ? [] : [...(row.public_photo_ids ?? [])]
  selectionDirty.value = false
  albumBusy.value = false
  if (fileInput.value) fileInput.value.value = ''
  error.value = ''
  success.value = ''
  mapOpen.value = false
  precision.value = row === 'new' ? 'approximate' : row.location_precision ?? 'approximate'
  Object.assign(form, blank)
  if (row !== 'new') Object.assign(form, {
    title: row.title, area: row.area, area_m2: row.area_m2 ?? '', description: row.description,
    amenities: row.amenities ?? '', fee_notes: row.fee_notes ?? '', published: row.published, sharing: row.sharing,
    latitude: row.latitude ?? '', longitude: row.longitude ?? '',
  })
}

async function save() {
  const row = editing.value
  if (!row || busy.value || albumBusy.value) return
  if (row === 'new' && !roomIds.value[0]) {
    error.value = 'Hãy chọn phòng cần đăng tin.'
    return
  }
  if ((form.latitude !== '' || form.longitude !== '') && !mapPoint.value) {
    error.value = 'Hãy nhập đủ tọa độ hợp lệ hoặc xoá ghim vị trí.'
    mapOpen.value = true
    return
  }
  const data = new FormData()
  for (const [name, value] of Object.entries(form)) {
    data.set(name, typeof value === 'boolean' ? (value ? '1' : '0') : String(value))
  }
  data.set('location_precision', mapPoint.value ? precision.value : '')
  if (row === 'new') data.set('room_id', String(roomIds.value[0]))
  if (selectionDirty.value) data.set('public_photo_ids', publicSelection.value.join(','))
  if (photo.value) data.set('photo', photo.value)
  await mutate(async () => {
    await api.post(row === 'new' ? endpoint : endpoint + '/' + row.id, data)
    editing.value = null
    success.value = 'Đã lưu tin phòng.'
  }, row === 'new' ? 1 : results.value?.meta.current_page)
}

async function hide() {
  const row = hiding.value
  if (!row) return
  await mutate(async () => {
    await api.delete(endpoint + '/' + row.id)
    hiding.value = undefined
    success.value = 'Đã ẩn tin phòng.'
  }, results.value?.meta.current_page)
}

async function publish(row: OwnerListing) {
  await mutate(async () => {
    await api.patch(endpoint + '/' + row.id + '/publish')
    success.value = 'Tin phòng đã được kích hoạt lại.'
  }, results.value?.meta.current_page)
}

async function mutate(operation: () => Promise<void>, page = 1) {
  if (busy.value) return
  busy.value = true
  error.value = ''
  success.value = ''
  try {
    await prepareCsrf()
    await operation()
    await load(page)
  } catch (e) {
    const failure = toApiError(e)
    error.value = Object.values(failure.errors).flat().join(' ') || failure.message
  } finally {
    busy.value = false
  }
}

onMounted(() => load())
useLiveRefresh('property', () => busy.value || loading.value ? false : load(results.value?.meta.current_page, true))
</script>

<template>
  <section class="owner-listings">
    <header class="management-header market-listings-header">
      <div><h1><WorkspaceIcon name="megaphone" />Tin phòng cho thuê</h1><p>Đăng các phòng đang nhận người thuê lên trang tìm phòng.</p></div>
      <div class="button-row">
        <RouterLink class="record-link" to="/find-rooms" target="_blank" rel="noopener">Xem trang tìm phòng <WorkspaceIcon name="external" /></RouterLink>
        <UiButton :disabled="busy" aria-haspopup="dialog" @click="edit('new')">Thêm tin phòng <WorkspaceIcon name="plus" /></UiButton>
      </div>
    </header>
    <p v-if="success" class="rb7-status" role="status">{{ success }}</p>
    <p v-if="error && !editing && !hiding" class="form-error" role="alert">{{ error }}</p>
    <UiDialog :open="Boolean(editing)" class="listing-album-dialog" :title="editing === 'new' ? 'Tin phòng mới' : 'Sửa tin · ' + (editing?.room_number ?? '')"
      @update:open="value => { if (!value && !busy && !albumBusy) { editing = null; error = '' } }">
      <form v-if="editing" class="listing-editor form-grid" @submit.prevent="save">
        <p v-if="error" class="form-error" role="alert">{{ error }}</p>
        <RemotePicker v-if="editing === 'new'" v-model="roomIds" label="Chọn phòng" path="/rooms" label-key="room_number" />
        <div class="listing-fields">
          <label>Tiêu đề<input v-model.trim="form.title" class="ui-input" maxlength="120" required /></label>
          <label>Khu vực<input v-model.trim="form.area" class="ui-input" maxlength="150" required /></label>
          <label>Diện tích (m²)<input v-model="form.area_m2" class="ui-input" type="number" min="1" max="99999" step=".01" /></label>
        </div>
        <RoomPhotos v-if="listingRoomId" :key="listingRoomId" :room-id="listingRoomId" :selection="publicSelection" :disabled="busy" @update:selection="chooseAlbum" @busy="albumBusy = $event" />
        <details v-if="!publicSelection.length && !selectionDirty" class="owner-location-picker">
          <summary>Ảnh bìa riêng (tương thích tin cũ)</summary>
          <div class="form-grid"><p class="help-text">Bộ ảnh ở trên được ưu tiên. Bạn vẫn có thể dùng ảnh bìa riêng nếu không chọn bộ ảnh công khai.</p>
            <label>Ảnh bìa (tối đa 1 MB)<input ref="fileInput" class="ui-input" type="file" accept="image/jpeg,image/png,image/webp" @change="photo = ($event.target as HTMLInputElement).files?.[0]" /></label>
            <label v-if="editing !== 'new' && editing.has_photo && !photo"><input v-model="form.remove_photo" type="checkbox" /> Gỡ ảnh bìa riêng hiện tại</label>
          </div>
        </details>
        <details class="owner-location-picker" :open="mapOpen" @toggle="mapOpen = ($event.target as HTMLDetailsElement).open">
          <summary>Vị trí trên bản đồ <span v-if="mapPoint">· Đã đặt ghim</span></summary>
          <div v-if="mapOpen" class="form-grid">
            <p class="help-text">Bấm trên bản đồ hoặc nhập tọa độ. Nếu chọn vị trí gần đúng, hệ thống làm tròn tọa độ trước khi lưu và hiển thị công khai.</p>
            <div class="owner-listing-map"><RoomMap mode="picker" :point="mapPoint" @pick="choosePoint" /></div>
            <div class="listing-fields">
              <label>Vĩ độ<input v-model="form.latitude" class="ui-input" type="number" min="-85" max="85" step="any" /></label>
              <label>Kinh độ<input v-model="form.longitude" class="ui-input" type="number" min="-180" max="180" step="any" /></label>
              <label>Vị trí công khai
                <select v-model="precision" class="ui-select"><option value="approximate">Gần đúng</option><option value="exact">Chính xác</option></select>
              </label>
            </div>
            <div v-if="form.latitude !== '' || form.longitude !== ''">
              <UiButton variant="ghost" @click="form.latitude = ''; form.longitude = ''">Xoá ghim vị trí</UiButton>
            </div>
          </div>
        </details>
        <label>Mô tả<textarea v-model.trim="form.description" class="ui-input" rows="3" maxlength="3000" required /></label>
        <div class="listing-fields">
          <label>Tiện nghi<textarea v-model.trim="form.amenities" class="ui-input" rows="2" maxlength="500" /></label>
          <label>Phí dịch vụ<textarea v-model.trim="form.fee_notes" class="ui-input" rows="2" maxlength="500" /></label>
        </div>
        <label><input v-model="form.sharing" type="checkbox" /> Cho thuê chỗ còn trống trong phòng đang có người ở</label>
        <label><input v-model="form.published" type="checkbox" /> Công khai khi phòng còn chỗ</label>
        <div class="button-row"><UiButton type="submit" :disabled="albumBusy" :loading="busy">Lưu tin</UiButton><UiButton variant="secondary" :disabled="busy || albumBusy" @click="editing = null; error = ''">Đóng</UiButton></div>
      </form>
    </UiDialog>
    <UiDialog :open="Boolean(hiding)" title="Ẩn tin phòng?" description="Tin sẽ được gỡ khỏi trang tìm phòng. Bạn có thể kích hoạt lại khi phòng đủ điều kiện."
      @update:open="value => { if (!value && !busy) { hiding = undefined; error = '' } }">
      <p v-if="hiding">{{ hiding.title }}</p>
      <p v-if="error" class="form-error" role="alert">{{ error }}</p>
      <template #actions>
        <UiButton variant="secondary" :disabled="busy" @click="hiding = undefined; error = ''">Quay lại</UiButton>
        <UiButton :loading="busy" @click="hide">Xác nhận ẩn tin</UiButton>
      </template>
    </UiDialog>
    <UiPageState v-if="loading" kind="loading" />
    <UiPageState v-else-if="pageError" kind="error" :description="pageError"><UiButton @click="load()">Tải lại</UiButton></UiPageState>
    <UiPageState v-else-if="!results?.data.length" title="Chưa có tin phòng" />
    <div v-else class="listing-grid">
      <article v-for="row in results?.data" :key="row.id" class="listing-card">
        <div class="listing-cover">
          <OwnerListingPhoto :listing-id="row.id" :has-photo="row.has_photo" :revision="(row.updated_at ?? '') + ':' + (row.public_photo_ids ?? []).join(',')" />
          <div class="listing-cover-status">
            <UiBadge :tone="row.accepting ? 'success' : row.published ? 'warning' : 'danger'">
              {{ row.accepting ? 'Đang nhận khách' : row.published ? 'Tạm ngừng nhận khách' : 'Đang ẩn' }}
            </UiBadge>
            <span v-if="row.accepting" class="listing-spots">Còn {{ row.spots }} chỗ</span>
          </div>
        </div>
        <div class="listing-content">
          <h2>{{ row.title }}</h2>
          <p class="listing-address"><WorkspaceIcon name="pin" />{{ row.room_number ? 'Phòng ' + row.room_number : 'Phòng đã xóa' }} · {{ row.area }}</p>
          <p class="listing-facts"><template v-if="row.monthly_rent"><strong>{{ formatMoney(row.monthly_rent) }}</strong> / tháng</template><template v-if="row.area_m2"> · {{ row.area_m2 }} m²</template><template v-if="row.amenities"> · {{ row.amenities }}</template></p>
          <div class="button-row listing-actions">
            <UiButton v-if="row.room_id" variant="secondary" :disabled="busy" @click="edit(row)">Sửa tin</UiButton>
            <UiButton v-if="row.published" variant="secondary" :disabled="busy" @click="hiding = row; error = ''">Ẩn tin</UiButton>
            <RouterLink v-if="row.accepting" class="rb7-action listing-open" :to="'/find-rooms/' + row.id">Xem tin <WorkspaceIcon name="arrow-right" /></RouterLink>
            <UiButton v-else-if="!row.published && row.can_publish" class="listing-open" variant="ghost" :disabled="busy" @click="publish(row)">Kích hoạt lại</UiButton>
          </div>
        </div>
      </article>
    </div>
    <p v-if="results?.summary && results.meta.total && !loading" class="listing-summary">
      Hiển thị {{ results.data.length }} tin đăng phòng · {{ results.summary.active }} đang nhận khách, {{ results.summary.inactive }} tạm ngừng hoặc đã ẩn
    </p>
    <OwnerPager v-if="results && results.meta.last_page > 1" :page="results.meta.current_page" :last-page="results.meta.last_page" :total="results.meta.total" :loading="loading" @change="load" />
  </section>
</template>

<style scoped>
.owner-listings .market-listings-header { border: 0; padding: 0; margin-bottom: 25px; align-items: center; }
.market-listings-header h1 { display: flex; align-items: center; gap: 8px; font-size: clamp(27px, 3vw, 35px); }
.market-listings-header h1 svg { width: .95em; height: .95em; }
.market-listings-header .record-link, .market-listings-header .ui-button { gap: 7px; }
.listing-editor { min-width: 0; overflow-wrap: anywhere; }
.listing-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 16px; }
.listing-fields { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 180px), 1fr)); gap: 12px; }
.listing-editor label { min-width: 0; }
.listing-editor .ui-input { display: block; width: 100%; margin-top: 4px; }
.owner-location-picker { padding: 10px; border: 1px solid var(--color-border); border-radius: 9px; }
.owner-location-picker summary { cursor: pointer; font-weight: 600; }
.owner-location-picker summary span { color: var(--color-text-secondary); font-weight: 400; }
.owner-location-picker > div { margin-top: 10px; }
.owner-listing-map { height: 260px; overflow: hidden; border: 1px solid var(--color-border); border-radius: 8px; }
.listing-card { display: flex; flex-direction: column; min-width: 0; overflow: hidden; border: 1px solid var(--color-border); border-radius: 12px; background: var(--color-surface); }
.listing-cover { position: relative; overflow: hidden; aspect-ratio: 1.83; background: #edf3ff; }
.listing-cover-status { position: absolute; inset: 11px 11px auto; display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 4px; }
.listing-cover-status .ui-badge, .listing-spots { border-radius: 99px; padding: 4px 9px; line-height: 1.35; }
.listing-spots { color: #264775; background: #ecf3fb; font-size: 12px; font-weight: 600; }
.listing-content { display: flex; flex: 1; flex-direction: column; gap: 6px; padding: 15px; overflow-wrap: anywhere; }
.listing-content h2 { margin: 0; font-size: 18px; }
.listing-content p { margin: 0; color: var(--color-text-secondary); font-size: 13px; }
.listing-address { display: flex; align-items: flex-start; gap: 5px; }
.listing-address svg { margin-top: 1px; }
.listing-facts strong { color: var(--color-text); }
.listing-actions { gap: 6px; margin-top: auto; padding-top: 8px; }
.listing-actions :is(.ui-button,.rb7-action) { min-height: 37px; padding: 5px 10px; font-size: 13px; }
.listing-open { margin-left: auto; gap: 6px; }
.listing-summary { margin: 20px 0 0; color: var(--color-text-secondary); text-align: center; font-size: 13px; }
@media (max-width: 940px) { .listing-grid { grid-template-columns: repeat(2, minmax(0,1fr)); } }
@media (max-width: 590px) {
  .listing-grid { grid-template-columns: minmax(0,1fr); }
  .listing-actions :is(.ui-button,.rb7-action) { min-height: 44px; }
}
</style>
