<script setup lang="ts">
import { ref, useId, watch } from 'vue'
import UiButton from '@/components/ui/UiButton.vue'
import WorkspaceIcon from '@/components/ui/WorkspaceIcon.vue'
import { api, prepareCsrf, toApiError } from '@/lib/api'

defineProps<{ compact?: boolean }>()
const emit = defineEmits<{ joined: [] }>()
const inputId = useId()
const code = ref('')
const preview = ref<{ property_name: string; code: string } | null>(null)
const error = ref('')
const notice = ref('')
const busy = ref(false)

watch(code, () => { preview.value = null; error.value = '' })

async function lookup() {
  if (busy.value || !code.value.trim()) return
  busy.value = true
  error.value = ''
  notice.value = ''
  const submittedCode = code.value.trim()
  try {
    await prepareCsrf()
    const response = await api.post<{ data: { property_name: string } }>('/properties/join-preview', { code: submittedCode })
    if (code.value.trim() === submittedCode) preview.value = { ...response.data.data, code: submittedCode }
  } catch (caught) {
    const failure = toApiError(caught)
    error.value = failure.errors.code?.[0] ?? failure.message
  } finally {
    busy.value = false
  }
}

async function join() {
  if (busy.value || !preview.value) return
  busy.value = true
  error.value = ''
  try {
    await prepareCsrf()
    await api.post('/properties/join-requests', { code: preview.value.code })
    code.value = ''
    preview.value = null
    notice.value = 'Đã gửi yêu cầu. Bạn có thể theo dõi kết quả duyệt trong danh sách.'
    emit('joined')
  } catch (caught) {
    const failure = toApiError(caught)
    error.value = failure.errors.code?.[0] ?? failure.message
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <section id="join-property" class="record-card invite-form-card" :class="{ 'invite-form-compact': compact }">
    <div>
      <h2>{{ compact ? 'Nhập mã mời mới' : 'Nhập mã mời' }}</h2>
      <p class="help-text">{{ compact ? 'Nhận mã mời từ chủ trọ khác?' : 'Dùng mã do chủ trọ gửi để xin tham gia khu trọ.' }}</p>
    </div>
    <form class="invitation-form" @submit.prevent="lookup">
      <label :for="inputId"><span :class="{ 'sr-only': compact }">Mã mời</span>
        <input :id="inputId" v-model="code" class="ui-input" autocomplete="off" autocapitalize="characters" spellcheck="false" maxlength="64" required :disabled="busy" :placeholder="compact ? 'Nhập mã mời' : 'Dán mã do chủ trọ gửi'" />
      </label>
      <UiButton type="submit" variant="secondary" :loading="busy && !preview" :aria-label="compact ? 'Kiểm tra mã' : undefined">
        <WorkspaceIcon v-if="compact" name="send" /><template v-else>Kiểm tra mã</template>
      </UiButton>
    </form>
    <p v-if="error" class="form-error" role="alert">{{ error }}</p>
    <div v-if="preview" class="invite-preview">
      <div><strong>{{ preview.property_name }}</strong><p class="help-text">Nếu đúng khu trọ, hãy gửi yêu cầu để chủ trọ duyệt.</p></div>
      <UiButton :loading="busy" @click="join">Gửi yêu cầu tham gia</UiButton>
    </div>
    <p v-if="notice" role="status">{{ notice }}</p>
  </section>
</template>

<style scoped>
.invite-form-card { display: grid; gap: 12px; }
.invite-form-card h2, .invite-form-card p { margin: 0; }
.invitation-form, .invite-preview { display: flex; align-items: end; flex-wrap: wrap; gap: 10px; justify-content: space-between; }
.invitation-form label { display: grid; gap: 5px; flex: 1 1 220px; min-width: 0; }
.invite-preview { align-items: center; background: var(--color-primary-soft); border-radius: var(--radius-control); padding: 12px; }
.invite-form-compact { padding: 16px; }
.invite-form-compact h2 { font-size: 17px; }
.invite-form-compact .invitation-form { flex-wrap: nowrap; gap: 6px; }
.invite-form-compact .invitation-form label { flex-basis: auto; }
.invite-form-compact .invitation-form .ui-button { width: 42px; padding-inline: 6px; }
.invite-form-compact .invite-preview > .ui-button { width: 100%; }
</style>
