<script setup lang="ts">
import ScheduledDeleteButton from '@/components/owner/ScheduledDeleteButton.vue'
import { computed, reactive, ref } from 'vue'
import { useRoute } from 'vue-router'
import UiButton from '@/components/ui/UiButton.vue'
import UiBadge from '@/components/ui/UiBadge.vue'
import UiDialog from '@/components/ui/UiDialog.vue'
import RoomPhotos from '@/components/owner/RoomPhotos.vue'
import UiNotice from '@/components/ui/UiNotice.vue'
import UiPageState from '@/components/ui/UiPageState.vue'
import WorkspaceIcon from '@/components/ui/WorkspaceIcon.vue'
import OwnerField from './OwnerField.vue'
import OwnerPager from './OwnerPager.vue'
import { useOwnerApi, useOwnerList } from '@/composables/useOwnerApi'
import { formatMoney } from '@/lib/format'
import { formatUnitPrice } from '@/lib/unit-price'
import { toApiError } from '@/lib/api'
import type { Room, Service } from '@/types/owner'
const props = defineProps<{ kind: 'rooms' | 'services' }>()
const isRoom = props.kind === 'rooms', path = `/${props.kind}`
const route = useRoute()
const { get, write, busy, error, errors, clearError } = useOwnerApi()
const roomPageSize = 10
const { items, loading, loadError, page, lastPage, total, load } = useOwnerList<Room | Service>(path, isRoom ? {} : { is_active: '1' }, isRoom ? roomPageSize : 15)
const rooms = computed(() => isRoom ? items.value as Room[] : [])
const services = computed(() => !isRoom ? items.value as Service[] : [])
const search = ref(''), status = ref(isRoom ? '' : '1'), method = ref(''), notice = ref(''), openError = ref('')
const area = ref('')
const roomView = ref<'list' | 'grid'>('list')
const savedRoomId = ref<number | null>(null)
const mode = ref<'' | 'create' | 'detail' | 'edit' | 'disable' | 'rate'>(''), opening = ref(false), review = ref(false)
const room = ref<Room | null>(null), service = ref<Service | null>(null)
const form = reactive({ room_number: '', area_label: '', amenities: '', capacity: '1', default_monthly_rent: '', operational_status: 'available', service_code: '', name: '', unit: '', billing_method: 'per_room', default_unit_price: '', is_active: true })
const subject = isRoom ? 'phòng' : 'dịch vụ'
const title = computed(() => {
  switch (mode.value) {
    case 'rate': return 'Giá thuê mặc định chung'
    case 'disable': return 'Tắt áp dụng mới'
    case 'create': return `Thêm ${subject}`
    case 'edit': return `Sửa ${subject}`
    default: return `Chi tiết ${subject}`
  }
})
function filter() { savedRoomId.value = null; void load(1, { q: search.value.trim(), ...(isRoom && area.value.trim() ? { area: area.value.trim() } : {}), ...(status.value ? { [isRoom ? 'occupancy_status' : 'is_active']: status.value } : {}), ...(!isRoom && method.value ? { billing_method: method.value } : {}) }) }
function create() {
  openSequence++; opening.value = false
  clearError(); openError.value = ''; room.value = null; service.value = null; review.value = false
  Object.assign(form, { room_number: '', area_label: '', amenities: '', capacity: '1', default_monthly_rent: '', operational_status: 'available', service_code: '', name: '', unit: '', billing_method: 'per_room', default_unit_price: '', is_active: true })
  mode.value = 'create'
}
let openSequence = 0
async function detail(id: number, editing = false) {
  const sequence = ++openSequence
  opening.value = true; openError.value = ''; clearError(); room.value = null; service.value = null; mode.value = 'detail'
  try {
    const result = await get<{ data: Room | Service }>(`${path}/${id}`)
    if (sequence !== openSequence || !mode.value) return
    if (isRoom) room.value = result.data as Room
    else service.value = result.data as Service
    if (editing) edit()
  } catch (caught) { if (sequence === openSequence) openError.value = toApiError(caught).message }
  finally { if (sequence === openSequence) opening.value = false }
}
function edit() {
  clearError()
  if (room.value) Object.assign(form, room.value, { capacity: String(room.value.capacity), area_label: room.value.area_label ?? '', amenities: room.value.amenities ?? '' })
  if (service.value) Object.assign(form, service.value)
  mode.value = 'edit'
}
function confirmDisable(item: Service) {
  clearError()
  openError.value = ''
  room.value = null
  service.value = item
  mode.value = 'disable'
}
async function rate() {
  const sequence = ++openSequence
  mode.value = 'rate'; review.value = false; opening.value = true; clearError(); openError.value = ''
  try {
    const result = await get<{ data: { default_monthly_rent: string | null; room_count: number } }>('/rooms/rental-rate')
    if (sequence !== openSequence || mode.value !== 'rate') return
    form.default_monthly_rent = result.data.default_monthly_rent ?? ''
    if (!result.data.room_count) openError.value = 'Hãy tạo phòng đầu tiên kèm giá thuê mặc định trước.'
  } catch (caught) { if (sequence === openSequence) openError.value = toApiError(caught).message }
  finally { if (sequence === openSequence) opening.value = false }
}
function close() { if (!busy.value) { mode.value = ''; openSequence++; opening.value = false; clearError() } }
async function save() {
  if (busy.value) return
  if (mode.value === 'rate' && !review.value) { review.value = true; return }
  try {
    let updatedRoomId: number | null = null
    if (mode.value === 'disable' && service.value) await write('patch', `${path}/${service.value.id}`, { is_active: false })
    else if (mode.value === 'rate') await write('put', '/rooms/rental-rate', { default_monthly_rent: form.default_monthly_rent })
    else {
      const payload = isRoom ? { room_number: form.room_number, capacity: Number(form.capacity), operational_status: form.operational_status, area_label: form.area_label.trim() || null, amenities: form.amenities.trim() || null, ...(form.default_monthly_rent ? { default_monthly_rent: form.default_monthly_rent } : {}) }
        : { service_code: form.service_code, name: form.name, unit: form.unit, billing_method: form.billing_method, default_unit_price: form.default_unit_price, is_active: form.is_active }
      const result = await write<{ data: Room | Service }>(mode.value === 'create' ? 'post' : 'put', mode.value === 'create' ? path : `${path}/${(room.value ?? service.value)!.id}`, payload)
      if (isRoom) updatedRoomId = result.data.id
    }
    savedRoomId.value = updatedRoomId
    notice.value = mode.value === 'disable' ? 'Đã tắt áp dụng mới cho dịch vụ.'
      : mode.value === 'rate' ? 'Đã cập nhật giá mặc định. Giá của các đợt thuê hiện có được giữ nguyên.'
      : 'Đã lưu thông tin.'
    close(); await load()
  } catch { /* The form keeps its values and displays server field errors. */ }
}
void load()
if (isRoom && route.query.create === '1') create()
</script>
<template>
  <section class="management-page" :class="isRoom ? 'rooms-page' : 'services-page'">
    <header class="management-header">
      <div><span class="eyebrow">Không gian chủ trọ</span><h1><WorkspaceIcon v-if="!isRoom" name="overview" />{{ isRoom ? 'Quản lý phòng' : 'Dịch vụ' }}</h1><p>{{ isRoom ? 'Theo dõi sức chứa, người đang ở và tình trạng từng phòng.' : 'Danh mục dịch vụ và mức giá mặc định cho lần áp dụng mới.' }}</p></div>
      <div class="button-row">
        <RouterLink v-if="!isRoom" class="ui-button ui-button--secondary service-history-link" to="/owner/stays"><WorkspaceIcon name="calendar" />Quá trình thuê</RouterLink>
        <UiButton v-if="isRoom" variant="secondary" @click="rate"><WorkspaceIcon name="settings" />Giá thuê chung</UiButton>
        <UiButton :aria-label="isRoom ? 'Thêm phòng' : undefined" @click="create"><WorkspaceIcon v-if="!isRoom" name="plus" />{{ isRoom ? 'Thêm phòng mới' : 'Thêm dịch vụ' }}<WorkspaceIcon v-if="isRoom" name="plus" /></UiButton>
      </div>
    </header>
    <UiNotice v-if="notice" tone="success">{{ notice }}</UiNotice>
    <details v-if="!isRoom" class="service-help"><summary>Hướng dẫn áp dụng dịch vụ</summary>
      <p class="help-text">Chọn trạng thái Đã tắt để xem các dịch vụ đã ngừng áp dụng mới.</p>
      <p class="help-text">Để ngừng tính dịch vụ cho một phòng, mở <RouterLink class="record-link" to="/owner/stays">Quá trình thuê</RouterLink>, chọn đợt thuê của phòng rồi bấm Ngừng ở dòng dịch vụ.</p>
    </details>
    
    <form class="management-toolbar" :class="{ 'rooms-toolbar': isRoom }" @submit.prevent="filter">
      <label class="catalog-search-field">{{ isRoom ? 'Tìm số phòng' : 'Tìm tên hoặc mã dịch vụ' }}
        <span class="room-search"><WorkspaceIcon name="search" /><input v-model="search" class="ui-input" :placeholder="isRoom ? 'Tìm theo số phòng' : 'Tìm tên hoặc mã dịch vụ…'" maxlength="100" /></span>
      </label>
      <label>Trạng thái<select v-model="status" class="ui-select"><option value="">{{ isRoom ? 'Tất cả trạng thái' : 'Tất cả' }}</option><template v-if="isRoom"><option value="vacant">Phòng trống</option><option value="occupied">Đang có người ở</option><option value="maintenance">Bảo trì</option></template><template v-else><option value="1">Đang áp dụng mới</option><option value="0">Đã tắt</option></template></select></label>
      <label v-if="isRoom">Tầng / Khu vực<input v-model="area" class="ui-input" placeholder="Ví dụ: Tầng 2, Dãy A" maxlength="100" /></label>
      <label v-else>Cách tính<select v-model="method" class="ui-select"><option value="">Tất cả</option><option value="metered">Theo chỉ số</option><option value="per_room">Theo phòng</option></select></label>
      <UiButton type="submit" :variant="isRoom ? 'secondary' : 'primary'" :loading="loading"><WorkspaceIcon v-if="isRoom" name="settings" />Tìm và lọc</UiButton>
      <UiButton v-if="!isRoom" type="button" variant="ghost" @click="search = ''; status = '1'; method = ''; filter()">Làm mới</UiButton>
    </form>
    <UiPageState v-if="loading" kind="loading" skeleton="cards" />
    <UiPageState v-else-if="loadError" kind="error" :description="loadError"><UiButton @click="load()">Tải lại</UiButton></UiPageState>
    <UiPageState v-else-if="!items.length" title="Chưa có kết quả phù hợp" description="Bạn có thể thay đổi bộ lọc hoặc thêm mới." />
    <section v-else-if="isRoom" class="room-register" :class="{ 'room-register--cards': roomView === 'grid' }" aria-labelledby="room-register-title">
      <header class="room-register-title">
        <div><h2 id="room-register-title">Danh sách phòng</h2><span>{{ total }} phòng</span></div>
        <div class="room-view-switch" role="group" aria-label="Hiển thị phòng">
          <button type="button" aria-label="Dạng danh sách" title="Dạng danh sách" :aria-pressed="roomView === 'list'" @click="roomView = 'list'"><WorkspaceIcon name="list" /></button>
          <button type="button" aria-label="Dạng lưới" title="Dạng lưới" :aria-pressed="roomView === 'grid'" @click="roomView = 'grid'"><WorkspaceIcon name="overview" /></button>
        </div>
      </header>
      <div v-if="roomView === 'list'" class="room-register-grid room-column-labels" aria-hidden="true">
        <span>Số phòng</span><span>Trạng thái</span><span>Người ở</span><span>Giá mặc định / tháng</span><span>Tiện ích</span><span>Thao tác</span>
      </div>
      <div class="room-register-results">
        <article v-for="item in rooms" :key="item.id" class="room-register-grid room-register-row" :class="{ 'recently-saved': item.id === savedRoomId }">
          <div class="room-register-name">
            <h3><WorkspaceIcon name="room" />Phòng {{ item.room_number }}</h3>
            <small v-if="item.area_label">{{ item.area_label }}</small>
          </div>
          <UiBadge :tone="item.occupancy_status === 'occupied' ? 'success' : item.occupancy_status === 'maintenance' ? 'warning' : 'info'">{{ { vacant: 'Còn trống', occupied: 'Có người ở', maintenance: 'Bảo trì' }[item.occupancy_status] }}</UiBadge>
          <div class="room-residents"><span class="room-mobile-label">Người ở</span><WorkspaceIcon name="people" />{{ item.resident_count }} / {{ item.capacity }} người</div>
          <div><span class="room-mobile-label">Giá / tháng</span><strong>{{ formatMoney(item.default_monthly_rent) }}</strong></div>
          <div class="room-amenities"><span class="room-mobile-label">Tiện ích</span>{{ item.amenities || '–' }}</div>
          <div class="button-row room-actions">
            <UiButton variant="secondary" :aria-label="'Xem phòng ' + item.room_number" @click="detail(item.id)">Xem chi tiết</UiButton>
            <RouterLink v-if="!item.can_delete" class="record-link" :to="{ path: '/owner/stays', query: { room_id: item.id } }">Lịch sử thuê</RouterLink>
            <RouterLink v-if="item.occupancy_status === 'vacant'" class="record-link" :to="{ path: '/owner/stays/new', query: { room_id: item.id } }">Cho thuê ngay</RouterLink>
            <UiButton variant="secondary" :aria-label="'Sửa phòng ' + item.room_number" @click="detail(item.id, true)">{{ item.occupancy_status === 'maintenance' ? 'Cập nhật' : 'Sửa' }}</UiButton>
            <ScheduledDeleteButton kind="rooms" :id="item.id" :label="item.room_number" variant="ghost" />
          </div>
        </article>
      </div>
      <nav class="rooms-pager" aria-label="Phân trang phòng">
        <span>Hiển thị {{ (page - 1) * roomPageSize + 1 }}–{{ (page - 1) * roomPageSize + rooms.length }} trong số {{ total }} phòng</span>
        <div class="button-row">
          <UiButton variant="secondary" :disabled="page <= 1" @click="load(page - 1)">Trang trước</UiButton>
          <span aria-current="page">{{ page }} / {{ lastPage }}</span>
          <UiButton variant="secondary" :disabled="page >= lastPage" @click="load(page + 1)">Trang sau</UiButton>
        </div>
      </nav>
    </section>
    <div v-else class="management-grid rb7-record-list service-register">
      <div class="operations-list-heading"><h2>Danh sách dịch vụ</h2><span>{{ total }} dịch vụ theo bộ lọc</span></div>
      <article v-for="item in services" :key="item.id" class="record-card rb7-record-row service-catalog-row">
        <header><span class="service-catalog-icon" :class="item.billing_method === 'metered' ? 'service-catalog-icon--metered' : undefined"><WorkspaceIcon :name="item.billing_method === 'metered' ? 'meter' : 'overview'" /></span><div class="service-catalog-name"><h2>{{ item.name }}</h2><span class="help-text">{{ item.service_code }}</span></div><UiBadge :tone="item.is_active ? 'success' : 'neutral'">{{ item.is_active ? 'Đang áp dụng mới' : 'Đã tắt' }}</UiBadge></header>
        <dl class="record-facts"><div><dt>Cách tính</dt><dd>{{ item.billing_method === 'metered' ? `Theo chỉ số (${item.unit})` : 'Theo phòng' }}</dd></div><div><dt>Đơn giá mặc định</dt><dd>{{ formatUnitPrice(item.default_unit_price) }} / {{ item.unit }}</dd></div></dl>
        <footer class="button-row">
          <UiButton variant="secondary" :aria-label="`Xem dịch vụ ${item.name}`" @click="detail(item.id)">Xem chi tiết</UiButton>
          <ScheduledDeleteButton kind="services" :id="item.id" :label="item.name" button-label="Xóa dịch vụ" variant="ghost" />
          <UiButton variant="secondary" :aria-label="`Sửa dịch vụ ${item.name}`" @click="detail(item.id, true)"><WorkspaceIcon name="edit" />Sửa</UiButton>
          <UiButton v-if="item.is_active && !item.can_delete" variant="ghost" :aria-label="`Tắt áp dụng mới cho dịch vụ ${item.name}`" @click="confirmDisable(item)">Tắt áp dụng mới</UiButton>
        </footer>
      </article>
    </div>
    <OwnerPager v-if="!isRoom && !loadError && total > 0" :page="page" :last-page="lastPage" :total="total" :loading="loading" @change="load($event)" />
    <UiDialog :open="!!mode" :title="title" :class="{ 'room-album-dialog': mode === 'detail' && !!room }" @update:open="value => { if (!value) close() }">
      <UiPageState v-if="opening" kind="loading" />
      <UiPageState v-else-if="openError" kind="error" :description="openError" />
      <template v-else-if="mode === 'detail'">
        <dl v-if="room" class="record-facts"><div><dt>Số phòng</dt><dd>{{ room.room_number }}</dd></div><div v-if="room.area_label"><dt>Tầng / Khu vực</dt><dd>{{ room.area_label }}</dd></div><div v-if="room.amenities"><dt>Tiện ích</dt><dd>{{ room.amenities }}</dd></div><div><dt>Sức chứa</dt><dd>{{ room.capacity }} người</dd></div><div><dt>Người đang ở</dt><dd>{{ room.resident_count }} người</dd></div><div><dt>Giá mặc định / tháng</dt><dd>{{ formatMoney(room.default_monthly_rent) }}</dd></div><div><dt>Vận hành</dt><dd>{{ room.operational_status === 'available' ? 'Sẵn sàng sử dụng' : 'Bảo trì' }}</dd></div></dl>
        <dl v-if="service" class="record-facts"><div><dt>Tên dịch vụ</dt><dd>{{ service.name }}</dd></div><div><dt>Mã</dt><dd>{{ service.service_code }}</dd></div><div><dt>Đơn vị</dt><dd>{{ service.unit }}</dd></div><div><dt>Cách tính</dt><dd>{{ service.billing_method === 'metered' ? 'Theo chỉ số' : 'Theo phòng' }}</dd></div><div><dt>Giá mặc định</dt><dd>{{ formatUnitPrice(service.default_unit_price) }}</dd></div><div><dt>Áp dụng mới</dt><dd>{{ service.is_active ? 'Đang bật' : 'Đã tắt' }}</dd></div></dl>
        <div class="button-row">
          <UiButton @click="edit">Sửa thông tin</UiButton>
          <ScheduledDeleteButton v-if="room" kind="rooms" :id="room.id" :label="room.room_number" />
          <ScheduledDeleteButton v-if="service" kind="services" :id="service.id" :label="service.name" />
          <UiButton v-if="service?.is_active" variant="secondary" @click="confirmDisable(service)">Tắt áp dụng mới</UiButton>
        </div>
        <RoomPhotos v-if="room" :key="room.id" :room-id="room.id" />
      </template>
      <form v-else class="form-grid" @submit.prevent="save">
        <p v-if="error" class="form-error" role="alert">{{ error }}</p>
        <p v-if="mode === 'disable'">Tắt áp dụng mới cho {{ service?.name }}? Các phòng đang dùng dịch vụ sẽ tiếp tục tính phí đến thời điểm ngừng trong đợt thuê.</p>
        <template v-else-if="mode === 'rate'">
          <OwnerField min="0" currency v-if="!review" v-model="form.default_monthly_rent" label="Giá thuê mặc định (VNĐ/tháng)" name="default_monthly_rent" :errors="errors" required hint="Nhập số tiền theo đơn vị đồng." />
          <div v-else class="review-box"><h3>Xem lại giá thuê chung</h3><p>Giá mới: <strong>{{ formatMoney(form.default_monthly_rent) }} / tháng</strong></p><p>Áp dụng mặc định cho tất cả phòng. Giá của các đợt thuê đã nhận được giữ nguyên.</p></div>
          <p v-if="review && errors.default_monthly_rent" class="field-error">{{ errors.default_monthly_rent[0] }}</p>
        </template>
        <fieldset v-else :disabled="busy" class="form-grid">
          <template v-if="isRoom"><OwnerField v-model="form.room_number" label="Số phòng" name="room_number" :errors="errors" :max-length="30" required /><OwnerField v-model="form.area_label" label="Tầng / Khu vực" name="area_label" :errors="errors" :max-length="100" /><OwnerField v-model="form.amenities" label="Tiện ích" name="amenities" :errors="errors" :max-length="500" hint="Ví dụ: Điều hòa, Wifi, kệ bếp." /><OwnerField v-model="form.capacity" label="Sức chứa (người)" name="capacity" :errors="errors" type="number" min="1" max="65535" step="1" required /><OwnerField min="0" currency v-model="form.default_monthly_rent" label="Giá thuê mặc định (VNĐ/tháng)" name="default_monthly_rent" :errors="errors" hint="Nhập giá riêng cho phòng. Khi thêm phòng, có thể để trống nếu các phòng đang dùng cùng một giá." /><label>Vận hành<select v-model="form.operational_status" class="ui-select"><option value="available">Sẵn sàng sử dụng</option><option value="maintenance">Bảo trì</option></select><span v-if="errors.operational_status" class="field-error">{{ errors.operational_status[0] }}</span></label><p class="help-text">Bảo trì không tự chuyển người thuê đi hoặc kết thúc đợt thuê.</p></template>
          <template v-else><OwnerField v-model="form.service_code" label="Mã dịch vụ" name="service_code" :errors="errors" :max-length="40" required /><OwnerField v-model="form.name" label="Tên dịch vụ" name="name" :errors="errors" :max-length="100" required /><OwnerField v-model="form.unit" label="Đơn vị tính" name="unit" :errors="errors" :max-length="30" required hint="Ví dụ: kWh, m³, phòng/tháng" /><label>Cách tính<select v-model="form.billing_method" class="ui-select"><option value="per_room">Theo phòng</option><option value="metered">Theo chỉ số</option></select><span v-if="errors.billing_method" class="field-error">{{ errors.billing_method[0] }}</span></label><OwnerField min="0" unit-price currency v-model="form.default_unit_price" label="Đơn giá mặc định (VNĐ)" name="default_unit_price" :errors="errors" required hint="Đơn giá có thể có tối đa 4 chữ số thập phân." /><label><span><input v-model="form.is_active" type="checkbox" /> Cho phép áp dụng mới</span></label></template>
        </fieldset>
        <div class="button-row"><UiButton v-if="review" variant="secondary" :disabled="busy" @click="review = false">Chỉnh lại</UiButton><UiButton type="submit" :loading="busy">{{ mode === 'disable' ? 'Xác nhận tắt' : mode === 'rate' && !review ? 'Xem lại thay đổi' : 'Lưu thông tin' }}</UiButton></div>
      </form>
      <template #actions><UiButton variant="secondary" :disabled="busy" @click="close">Đóng</UiButton></template>
    </UiDialog>
  </section>
</template>

<style scoped src="./rooms-catalog.css" />

<style scoped>
.services-page .management-header h1,
.service-history-link {
  display: inline-flex;
  align-items: center;
  gap: .65rem;
}
.services-page .management-header h1 .workspace-icon {
  width: 1em;
  height: 1em;
  color: var(--rb-accent, #2857b6);
}
.services-page .management-header h1 { display: flex; font-size: clamp(1.85rem, 3.2vw, 2.45rem); }
.services-page .service-history-link {
  min-height: 2.65rem;
  padding: .55rem .8rem;
  border: 1px solid var(--color-input-border, #dfe6ee);
  border-radius: .55rem;
  background: var(--color-surface, white);
  text-decoration: none;
}
.services-page :has(> .service-catalog-row) { gap: .75rem; border: 0; background: transparent; }
.services-page .service-catalog-row { border: 1px solid var(--color-input-border, #dfe6ee); border-radius: .75rem; background: var(--color-surface, white); }
.service-help {
  margin-block: .6rem;
  font-size: .875rem;
}
.service-help summary {
  cursor: pointer;
  width: fit-content;
}
.services-page .management-toolbar {
  display: grid;
  grid-template-columns: minmax(12rem, 1.2fr) repeat(2, minmax(8rem, 1fr)) auto auto;
  align-items: end;
  gap: .75rem;
  margin-block: 1rem;
  padding: 1rem;
  border: 1px solid #e0e7ef;
  border-radius: .75rem;
  background: var(--ui-surface, #fff);
}
.services-page .catalog-search-field .room-search {
  position: relative;
  display: block;
}
.services-page .catalog-search-field .workspace-icon {
  position: absolute;
  left: .7rem;
  top: 50%;
  transform: translateY(-50%);
  color: #526077;
  pointer-events: none;
}
.services-page .catalog-search-field input { padding-left: 2.2rem; }
.services-page .service-catalog-row {
  display: grid;
  grid-template-columns: minmax(15rem, 1.12fr) minmax(13rem, 1fr) auto;
  gap: .9rem 1rem;
  align-items: center;
  padding: 1rem;
}
.service-catalog-row header {
  display: flex;
  gap: .75rem;
  align-items: center;
  min-width: 0;
}
.service-catalog-row header > :last-child { margin-left: auto; }
.service-catalog-name { min-width: 0; overflow-wrap: anywhere; }
.service-catalog-name h2 { font-size: 1rem; margin: 0 0 .2rem; }
.service-catalog-icon {
  display: grid;
  place-items: center;
  flex: none;
  width: 2.5rem;
  height: 2.5rem;
  border-radius: .65rem;
  color: #315f9c;
  background: #edf4fc;
}
.service-catalog-icon--metered { color: #925e0b; background: #fff4d9; }
.service-catalog-row .record-facts { display: grid; grid-template-columns: 1fr; gap: .3rem; margin: 0; }
.service-catalog-row .record-facts > div { display: flex; align-items: baseline; justify-content: space-between; gap: .6rem; }
.service-catalog-row .record-facts dd { margin: 0; text-align: right; }
.service-catalog-row footer { display: flex; align-items: center; justify-content: flex-end; gap: .4rem; }
.service-catalog-row footer > :nth-child(2) { order: 4; }
@media (max-width: 1120px) {
  .services-page .service-catalog-row { grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); }
  .service-catalog-row footer { grid-column: 1 / -1; }
}
@media (max-width: 720px) {
  .services-page .management-toolbar { grid-template-columns: repeat(2, minmax(0, 1fr)); }
  .services-page .catalog-search-field { grid-column: 1 / -1; }
  .services-page .service-catalog-row { grid-template-columns: minmax(0, 1fr); }
  .service-catalog-row footer { justify-content: flex-start; flex-wrap: wrap; }
}
</style>
