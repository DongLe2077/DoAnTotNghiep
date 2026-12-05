<script setup lang="ts">
import { computed, onBeforeUnmount, ref, useId, watch } from 'vue'
import UiButton from '@/components/ui/UiButton.vue'
import RemotePicker from '@/components/owner/RemotePicker.vue'
import { useOwnerApi } from '@/composables/useOwnerApi'
import { toApiError } from '@/lib/api'
import { formatDateTime } from '@/lib/notifications'
import type { Occupancy, PageResult } from '@/types/owner'
const props = defineProps<{ modelValue: number | null; billingMonth?: string }>()
const emit = defineEmits<{ 'update:modelValue': [value: number | null]; choose: [value: Occupancy] }>()
const client = useOwnerApi(), id = useId(), rooms = ref<number[]>([]), status = ref(''), items = ref<Occupancy[]>([]), loading = ref(false), error = ref(''), page = ref(1), last = ref(1)
const selected = ref<Occupancy | null>(null), expanded = ref(!props.modelValue)
let sequence = 0, detailSequence = 0, alive = true
let filterWhenDetailArrives = false
const label = computed(() => selected.value ? `Phòng ${selected.value.room.room_number} · Nhóm ${selected.value.group.group_code} · từ ${formatDateTime(selected.value.started_at)}` : '')
async function load(next = 1, selectOnlyMatch = false) {
  const current = ++sequence
  loading.value = true
  error.value = ''
  items.value = []
  try {
    const result = await client.get<PageResult<Occupancy>>('/occupancies', {
      per_page: 15, page: next,
      room_id: rooms.value[0] || undefined,
      status: status.value || undefined,
      billing_month: props.billingMonth || undefined,
    })
    if (!alive || current !== sequence) return
    items.value = result.data
    page.value = result.meta.current_page
    last.value = result.meta.last_page
    if (selectOnlyMatch && result.meta.last_page === 1 && result.data.length === 1) choose(result.data[0]!)
  } catch (caught) {
    if (alive && current === sequence) error.value = toApiError(caught).message
  } finally {
    if (alive && current === sequence) loading.value = false
  }
}
function choose(item: Occupancy) {
  selected.value = item
  emit('update:modelValue', item.id)
  emit('choose', item)
  expanded.value = false
}

function clearSelection() {
  selected.value = null
  expanded.value = true
  emit('update:modelValue', null)
}

watch(() => rooms.value[0], () => {
  clearSelection()
  status.value = ''
  void load(1, Boolean(props.billingMonth && rooms.value[0]))
})
function filterForMonth() {
  const roomId = selected.value?.room_id
  if (roomId && rooms.value[0] !== roomId) {
    rooms.value = [roomId]
    return
  }
  clearSelection()
  void load(1, Boolean(props.billingMonth && rooms.value[0]))
}

watch(() => props.billingMonth, () => {
  if (props.modelValue && !selected.value) {
    filterWhenDetailArrives = true
    return
  }
  filterForMonth()
})

watch(() => props.modelValue, async value => {
  const current = ++detailSequence
  filterWhenDetailArrives = false
  if (!value) {
    selected.value = null
    expanded.value = true
    return
  }
  if (selected.value?.id === value) return
  error.value = ''
  selected.value = null
  try {
    const result = await client.get<{ data: Occupancy }>(`/occupancies/${value}`)
    if (!alive || current !== detailSequence || props.modelValue !== value) return
    selected.value = result.data
    if (filterWhenDetailArrives) {
      filterWhenDetailArrives = false
      filterForMonth()
      return
    }
    emit('choose', result.data)
  } catch (caught) {
    if (!alive || current !== detailSequence || props.modelValue !== value) return
    clearSelection()
    error.value = toApiError(caught).message
  }
}, { immediate: true })
void load()
onBeforeUnmount(() => { alive = false; sequence++; detailSequence++ })
</script>
<template><fieldset class="remote-picker" :aria-describedby="id + '-help'"><legend>{{ billingMonth === undefined ? 'Đợt thuê cần ghi chỉ số' : 'Đợt thuê cần tính tiền' }}</legend><p :id="id + '-help'" class="help-text">{{ billingMonth === undefined ? 'Chọn đợt thuê để ghi chỉ số điện nước cho đúng phòng và thời gian ở.' : 'Chọn đợt thuê trùng thời gian ở trong tháng tính tiền. Hóa đơn lấy giá phòng, dịch vụ và chỉ số điện nước của đợt được chọn.' }}</p><div v-if="selected" class="picker-selected">{{ label }} <UiButton variant="ghost" @click="expanded = !expanded">Đổi đợt thuê</UiButton></div><div v-if="expanded" class="form-grid"><RemotePicker v-model="rooms" label="Tìm phòng" path="/rooms" label-key="room_number" /><label>Trạng thái đợt thuê<select v-model="status" class="ui-select"><option value="">Tất cả</option><option value="active">Đang thuê</option><option value="ended">Đã kết thúc</option></select></label><UiButton variant="secondary" :loading="loading" @click="load()">Tìm đợt thuê</UiButton><p v-if="loading" role="status">Đang tải đợt thuê…</p><p v-else-if="!items.length && !error">{{ rooms.length && billingMonth ? 'Phòng này chưa có đợt thuê trong tháng đã chọn.' : 'Chưa có đợt thuê phù hợp.' }}</p><div class="picker-options"><label v-for="item in items" :key="item.id"><input type="radio" :name="id" :checked="modelValue === item.id" @change="choose(item)" /><span>Phòng {{ item.room.room_number }} · Nhóm {{ item.group.group_code }}<small> · {{ formatDateTime(item.started_at) }} → {{ item.ended_at ? formatDateTime(item.ended_at) : 'Hiện tại' }}</small></span></label></div><div class="button-row"><UiButton variant="ghost" :disabled="loading || page <= 1" @click="load(page - 1)">Đợt trước</UiButton><span>{{ page }} / {{ last }}</span><UiButton variant="ghost" :disabled="loading || page >= last" @click="load(page + 1)">Đợt sau</UiButton></div></div><p v-if="error" class="field-error" role="alert">{{ error }} <UiButton variant="ghost" @click="load()">Tải lại</UiButton></p></fieldset></template>
