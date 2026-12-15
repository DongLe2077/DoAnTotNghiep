<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import UiButton from '@/components/ui/UiButton.vue'
import UiBadge from '@/components/ui/UiBadge.vue'
import UiDialog from '@/components/ui/UiDialog.vue'
import WorkspaceIcon from '@/components/ui/WorkspaceIcon.vue'
import { api, prepareCsrf, toApiError } from '@/lib/api'

interface RoomPhoto { id: number; preview: string; illustration: boolean; public_order: number | null }
const props = defineProps<{ roomId: number; selection?: number[]; disabled?: boolean }>()
const emit = defineEmits<{ 'update:selection': [ids: number[]]; busy: [value: boolean] }>()
const photos = ref<RoomPhoto[]>([]), file = ref<File>(), input = ref<HTMLInputElement>()
const pendingPreview = ref(''), error = ref(''), notice = ref(''), busy = ref(false), loading = ref(false), loaded = ref(false)
const removing = ref<RoomPhoto | null>(null), enlarged = ref<RoomPhoto | null>(null)
const publishing = computed(() => props.selection !== undefined)
const endpoint = computed(() => '/owner/rooms/' + props.roomId + '/photos')
const disabled = computed(() => props.disabled || busy.value || loading.value)
const publicCount = computed(() => photos.value.filter(photo => photo.public_order !== null).length)
let alive = true, version = 0
watch([busy, loading], () => emit('busy', busy.value || loading.value), { immediate: true })
onBeforeUnmount(() => { alive = false; version++; emit('busy', false) })
watch(file, (next, _previous, cleanup) => {
  pendingPreview.value = next ? URL.createObjectURL(next) : ''
  const url = pendingPreview.value
  if (url) cleanup(() => URL.revokeObjectURL(url))
})

async function load() {
  const current = ++version
  loading.value = true
  error.value = ''
  try {
    const result = (await api.get<{ data: RoomPhoto[] }>(endpoint.value)).data.data
    if (!alive || current !== version) return
    photos.value = result
    loaded.value = true
  } catch (e) { if (alive && current === version) error.value = toApiError(e).message }
  finally { if (alive && current === version) loading.value = false }
}
watch(() => props.roomId, () => {
  file.value = undefined
  if (input.value) input.value.value = ''
  photos.value = []
  loaded.value = false
  removing.value = null
  enlarged.value = null
  notice.value = ''
  void load()
}, { immediate: true })
function pickFile(event: Event) {
  error.value = ''
  const next = (event.target as HTMLInputElement).files?.[0]
  if (next && (next.size > 1024 * 1024 || !['image/jpeg','image/png','image/webp'].includes(next.type))) {
    error.value = 'Chọn ảnh JPG, PNG hoặc WebP không quá 1 MB.'
    file.value = undefined
    if (input.value) input.value.value = ''
  } else file.value = next
}
async function mutate(operation: () => Promise<unknown>, message: string) {
  busy.value = true
  error.value = ''
  notice.value = ''
  try {
    await prepareCsrf()
    await operation()
    if (!alive) return
    notice.value = message
    await load()
  } catch (e) {
    if (!alive) return
    const failure = toApiError(e)
    error.value = Object.values(failure.errors).flat()[0] ?? failure.message
  } finally { if (alive) busy.value = false }
}
async function upload() {
  if (!file.value || disabled.value) return
  const body = new FormData()
  body.append('image', file.value)
  const url = endpoint.value
  await mutate(async () => {
    await api.post(url, body)
    file.value = undefined
    if (input.value) input.value.value = ''
  }, 'Đã thêm ảnh nội bộ. Chọn ảnh trong tin phòng nếu muốn công khai.')
}
async function remove() {
  const photo = removing.value
  if (!photo || disabled.value) return
  await mutate(async () => {
    await api.delete(endpoint.value + '/' + photo.id)
    removing.value = null
  }, 'Đã gỡ ảnh. Bộ ảnh và ảnh bìa của tin phòng đã được cập nhật nếu cần.')
}
function select(id: number, checked: boolean) {
  const ids = props.selection ?? []
  emit('update:selection', checked ? [...ids.filter(x => x !== id), id] : ids.filter(x => x !== id))
}
function reorder(index: number, step: number) {
  const ids = [...(props.selection ?? [])]
  const next = index + step
  if (next < 0 || next >= ids.length) return
  const first = ids[index]!
  ids[index] = ids[next]!
  ids[next] = first
  emit('update:selection', ids)
}
function photoName(id: number) {
  const index = photos.value.findIndex(photo => photo.id === id)
  return index < 0 ? 'Ảnh không còn tồn tại' : 'Ảnh ' + (index + 1)
}
</script>

<template>
  <section class="photos-panel" aria-label="Bộ ảnh phòng">
    <header class="photos-heading">
      <span class="photos-icon"><WorkspaceIcon name="image" /></span>
      <div><h3>{{ publishing ? 'Chọn ảnh công khai trong tin' : 'Quản lý album ảnh phòng' }}</h3><p class="help-text">{{ publishing ? 'Tích ảnh được phép xuất hiện trên tin. Ảnh đầu tiên là ảnh bìa. Bấm Lưu tin để áp dụng.' : 'Ảnh mới là nội bộ. Chỉ ảnh được chọn công khai trên tin mới hiển thị cho khách.' }}</p></div>
      <span class="photos-count">{{ photos.length }}/3 ảnh</span>
    </header>
    <p v-if="error" class="form-error" role="alert">{{ error }}</p>
    <p v-if="notice" class="photos-notice" role="status">{{ notice }}</p>
    <UiButton v-if="!loaded && error" variant="secondary" :disabled="disabled" @click="load">Tải lại ảnh</UiButton>
    <p v-else-if="loading && !loaded" role="status" class="help-text">Đang tải bộ ảnh…</p>
    <p v-else-if="loaded && !photos.length" class="photos-empty"><WorkspaceIcon name="image" />Chưa có ảnh phòng. Thêm ảnh để bắt đầu.</p>
    <p v-if="loaded && !publishing && photos.length" class="help-text"><strong>{{ publicCount }}</strong> ảnh đã chọn cho tin · <strong>{{ photos.length - publicCount }}</strong> ảnh nội bộ. Khách chỉ xem được khi tin đang nhận khách.</p>
    <ul v-if="photos.length" class="photos-grid">
      <li v-for="(photo, index) in photos" :key="photo.id" :class="{ 'photo-selected': publishing && selection?.includes(photo.id) }">
        <button class="photo-preview" type="button" :aria-label="'Phóng to ảnh ' + (index + 1)" @click="enlarged = photo"><img :src="photo.preview" :alt="'Ảnh phòng ' + (index + 1)" /><span><WorkspaceIcon name="expand" /></span></button>
        <div class="photo-copy"><strong>Ảnh {{ index + 1 }}</strong><span v-if="photo.illustration" class="help-text">Ảnh minh họa</span>
          <template v-if="publishing">
            <label class="photo-public-select"><input type="checkbox" :checked="selection?.includes(photo.id)" :disabled="disabled" @change="select(photo.id, ($event.target as HTMLInputElement).checked)" /> Công khai ảnh {{ index + 1 }}</label>
            <UiBadge v-if="selection?.includes(photo.id)" tone="success">{{ selection?.[0] === photo.id ? 'Ảnh bìa' : 'Ảnh công khai' }}</UiBadge>
            <UiBadge v-else tone="neutral">Không công khai</UiBadge>
          </template>
          <template v-else>
            <UiBadge :tone="photo.public_order !== null ? 'info' : 'neutral'">{{ photo.public_order === 1 ? 'Ảnh bìa đã chọn' : photo.public_order !== null ? 'Đã chọn cho tin' : 'Nội bộ' }}</UiBadge>
            <UiButton variant="ghost" :disabled="disabled" :aria-label="'Gỡ ảnh ' + (index + 1)" @click="removing = photo"><WorkspaceIcon name="trash" />Gỡ ảnh</UiButton>
          </template>
        </div>
      </li>
    </ul>
    <section v-if="publishing && selection?.length" class="photo-order" aria-label="Thứ tự ảnh công khai">
      <h4>Thứ tự ảnh công khai · {{ selection.length }} ảnh</h4>
      <ol>
        <li v-for="(id, index) in selection" :key="id"><span><strong>{{ index + 1 }}.</strong> {{ photoName(id) }}<small v-if="index === 0"> · Ảnh bìa</small></span><div class="photo-order-actions"><button type="button" :aria-label="'Đưa ' + photoName(id) + ' lên'" :disabled="disabled || index === 0" @click="reorder(index, -1)">↑</button><button type="button" :aria-label="'Đưa ' + photoName(id) + ' xuống'" :disabled="disabled || index === selection.length - 1" @click="reorder(index, 1)">↓</button></div></li>
      </ol>
    </section>
    <div v-if="loaded && photos.length < 3" class="photos-upload">
      <label>Thêm ảnh nội bộ (JPG, PNG, WebP · tối đa 1 MB)<input ref="input" class="ui-input" type="file" accept="image/jpeg,image/png,image/webp" :disabled="disabled" @change="pickFile" /></label>
      <img v-if="pendingPreview" :src="pendingPreview" alt="Xem trước ảnh mới" class="pending-photo" />
      <UiButton type="button" variant="secondary" :disabled="!file || disabled" :loading="busy" @click="upload"><WorkspaceIcon name="plus" />Thêm ảnh</UiButton>
    </div>
    <p v-else-if="loaded" class="help-text">Đã đủ 3 ảnh. Gỡ ảnh ở chi tiết phòng nếu cần thêm ảnh khác.</p>
    <UiDialog :open="!!enlarged" :title="enlarged ? photoName(enlarged.id) : 'Ảnh phòng'" close-label="Đóng ảnh lớn" @update:open="value => { if (!value) enlarged = null }">
      <img v-if="enlarged" class="photo-large" :src="enlarged.preview" alt="Ảnh phòng phóng to" /><p v-if="enlarged?.illustration" class="help-text">Ảnh minh họa</p>
    </UiDialog>
    <UiDialog :open="!!removing" title="Gỡ ảnh khỏi phòng?" description="Ảnh sẽ bị gỡ khỏi bộ ảnh. Nếu đang được chọn trên tin, ảnh đó cũng bị gỡ khỏi tin và ảnh bìa sẽ được cập nhật." @update:open="value => { if (!value && !busy) removing = null }">
      <img v-if="removing" class="photo-large" :src="removing.preview" alt="Ảnh chuẩn bị gỡ" />
      <p v-if="error" class="form-error" role="alert">{{ error }}</p>
      <template #actions><UiButton variant="secondary" :disabled="busy" @click="removing = null">Giữ lại</UiButton><UiButton variant="danger" :loading="busy" @click="remove">Xác nhận gỡ ảnh</UiButton></template>
    </UiDialog>
  </section>
</template>

<style scoped>
.photos-panel { display: grid; gap: 12px; margin-block: 16px; padding: 14px; min-width: 0; background: #f5f8fc; border: 1px solid #dce4ef; border-radius: 11px; }
.photos-heading { display: grid; grid-template-columns: 34px minmax(0,1fr) auto; align-items: start; gap: 8px; }
.photos-icon { display: grid; place-items: center; width: 34px; height: 34px; border-radius: 8px; color: #214cc7; background: #e5edff; }
.photos-icon svg { width: 20px; height: 20px; }
.photos-panel h3, .photos-panel h4, .photos-panel p { margin: 0; }
.photos-panel h3 { font-size: 16px; }
.photos-heading .help-text { margin-top: 3px; font-size: 12px; line-height: 1.5; }
.photos-count { font-size: 12px; color: var(--color-text-secondary); font-weight: 650; white-space: nowrap; }
.photos-grid { display: grid; grid-template-columns: repeat(3,minmax(0,1fr)); gap: 8px; padding: 0; margin: 0; list-style: none; }
.photos-grid li { display: grid; gap: 7px; min-width: 0; background: white; border: 1px solid #dce4ef; border-radius: 9px; overflow: hidden; }
.photos-grid li.photo-selected { border-color: #214cc7; box-shadow: 0 0 0 1px #214cc7; }
.photo-preview { display: block; position: relative; width: 100%; aspect-ratio: 4/3; border: 0; padding: 0; background: #e6eaf2; cursor: zoom-in; overflow: hidden; }
.photo-preview img { display: block; width: 100%; height: 100%; object-fit: cover; }
.photo-preview span { position: absolute; bottom: 5px; right: 5px; display: grid; place-items: center; width: 26px; height: 26px; color: #fff; background: #142537bc; border-radius: 5px; }
.photo-copy { display: grid; gap: 5px; padding: 0 8px 8px; align-content: start; min-width: 0; }
.photo-copy strong { font-size: 13px; }
.photo-copy .help-text { font-size: 11px; }
.photo-copy .ui-badge { white-space: normal; justify-self: start; }
.photo-public-select { display: flex; align-items: flex-start; gap: 5px; font-size: 12px; }
.photo-public-select input { flex: none; accent-color: #214cc7; width: 16px; height: 16px; }
.photo-copy .ui-button { min-height: 36px; padding: 5px 4px; font-size: 12px; color: #a13730; }
.photo-order { padding: 10px; border: 1px solid #dce4ef; border-radius: 8px; background: white; }
.photo-order h4 { font-size: 13px; }
.photo-order ol { padding: 0; margin: 6px 0 0; list-style: none; }
.photo-order li { display: flex; align-items: center; justify-content: space-between; gap: 8px; padding: 4px 0; border-top: 1px solid #e5eaf2; font-size: 13px; }
.photo-order small { color: #214cc7; font-size: 12px; }
.photo-order-actions { display: flex; gap: 4px; }
.photo-order-actions button { width: 35px; height: 36px; border: 1px solid #cfd9e7; border-radius: 6px; color: #214cc7; background: #fff; font-size: 18px; }
.photo-order-actions button:disabled { opacity: .4; }
.photos-upload { display: grid; gap: 8px; }
.photos-upload label { display: grid; gap: 5px; min-width: 0; font-size: 12px; }
.photos-upload .ui-input { max-width: 100%; min-width: 0; }
.pending-photo, .photo-large { display: block; width: 100%; max-height: 55vh; object-fit: contain; border-radius: 8px; }
.pending-photo { width: min(100%, 180px); max-height: 135px; }
.photos-notice { padding: 8px; color: #21614b; background: #e7f4ed; border-radius: 7px; font-size: 13px; }
.photos-empty { display: flex; gap: 7px; align-items: center; padding: 15px 10px; border: 1px dashed #cbd6e5; border-radius: 8px; color: var(--color-text-secondary); font-size: 13px; }
@media (max-width: 520px) { .photos-panel { padding: 10px; } .photos-grid { grid-template-columns: repeat(2,minmax(0,1fr)); } .photos-heading { grid-template-columns: 34px minmax(0,1fr); } .photos-count { grid-column: 2; } }
</style>
