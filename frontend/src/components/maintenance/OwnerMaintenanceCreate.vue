<script setup lang="ts">
import { ref, watch } from 'vue'
import RemotePicker from '@/components/owner/RemotePicker.vue'
import UiButton from '@/components/ui/UiButton.vue'
import UiDialog from '@/components/ui/UiDialog.vue'
import UiField from '@/components/ui/UiField.vue'
import { useOwnerApi } from '@/composables/useOwnerApi'
import type { MaintenanceRequest } from '@/types/maintenance'

const props = defineProps<{ open: boolean }>()
const emit = defineEmits<{ close: []; saved: [request: MaintenanceRequest] }>()
const { write, busy, error, errors, clearError } = useOwnerApi()
const room = ref<number[]>([]), title = ref(''), description = ref('')
const roomError = ref('')

watch(() => props.open, open => {
  if (!open) return
  room.value = []
  title.value = ''
  description.value = ''
  roomError.value = ''
  clearError()
})

function close() { if (!busy.value) emit('close') }

async function create() {
  if (busy.value) return
  const roomId = room.value[0]
  roomError.value = roomId ? '' : 'Hãy chọn phòng báo hỏng.'
  if (!roomId) return
  try {
    const result = await write<{ data: MaintenanceRequest }>('post', '/maintenance-requests', {
      room_id: roomId, title: title.value.trim(), description: description.value.trim(),
    })
    emit('saved', result.data)
  } catch { /* Field errors stay with the draft. */ }
}
</script>

<template>
  <UiDialog :open="open" title="Tạo yêu cầu sửa chữa" description="Chọn phòng có đợt thuê đang hoạt động để ghi nhận sự cố." @update:open="value => { if (!value) close() }">
    <form v-if="open" class="form-grid" @submit.prevent="create">
      <p v-if="error && !Object.keys(errors).length" class="form-error" role="alert">{{ error }}</p>
      <RemotePicker v-model="room" label="Chọn phòng" path="/rooms" label-key="room_number" :error="roomError || errors.room_id?.[0]" />
      <UiField id="owner-repair-title" label="Tiêu đề" required :error="errors.title?.[0]" v-slot="field">
        <input id="owner-repair-title" v-model="title" class="ui-input" maxlength="150" :aria-describedby="field.describedBy" :aria-invalid="field.invalid || undefined" required />
      </UiField>
      <UiField id="owner-repair-description" label="Nội dung sự cố" required :error="errors.description?.[0]" v-slot="field">
        <textarea id="owner-repair-description" v-model="description" class="ui-input" rows="4" maxlength="8000" :aria-describedby="field.describedBy" :aria-invalid="field.invalid || undefined" required />
      </UiField>
      <div class="button-row"><UiButton variant="secondary" :disabled="busy" @click="close">Hủy</UiButton><UiButton type="submit" :loading="busy">Tạo yêu cầu</UiButton></div>
    </form>
  </UiDialog>
</template>
