<script setup lang="ts">
import PageReturnLink from '@/components/ui/PageReturnLink.vue'
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import UiButton from '@/components/ui/UiButton.vue'
import UiNotice from '@/components/ui/UiNotice.vue'
import WorkspaceIcon from '@/components/ui/WorkspaceIcon.vue'
import OwnerField from '@/components/owner/OwnerField.vue'
import RemotePicker from '@/components/owner/RemotePicker.vue'
import { useOwnerApi } from '@/composables/useOwnerApi'
import { useAuthStore } from '@/stores/auth'
import { toApiError } from '@/lib/api'
import { announcementDraft, pendingAnnouncement } from '@/lib/announcements'
import type { Announcement, AnnouncementPayload, AnnouncementPreview } from '@/types/announcements'
const client = useOwnerApi(), auth = useAuthStore(), router = useRouter(), route = useRoute(), ownerId = auth.user?.id
const key = `rental:pending-announcement:${ownerId}${auth.user?.property_id ? ':' + auth.user.property_id : ''}`, pending = ref<AnnouncementPayload | null>(pendingAnnouncement(key))
const title = ref(pending.value?.title ?? ''), body = ref(pending.value?.body ?? ''), audience = ref<'all' | 'rooms' | 'members'>(pending.value?.audience ?? 'all'), rooms = ref<number[]>(pending.value?.room_ids ?? [])
const preview = ref<AnnouncementPreview | null>(null), confirmed = ref(false), storageError = ref('')
const reviewHeading = ref<HTMLElement | null>(null)
const sourceId = typeof route.query.from === 'string' && /^[1-9]\d*$/.test(route.query.from) ? route.query.from : null
const draftMode = route.query.mode === 'correction' ? 'correction' : 'reminder'
const draftHeading = computed(() => {
  if (pending.value) return 'Lượt gửi đang chờ'
  if (!sourceId) return 'Soạn thông báo chung'
  return draftMode === 'correction' ? 'Soạn thông báo đính chính' : 'Soạn lại thông báo'
})
const sourceLoading = ref(false), sourceError = ref('')
const sourceRoomChoices = ref<{ id: number; label: string }[]>([])
let alive = true, sequence = 0
onBeforeUnmount(() => { alive = false; sequence++ })
watch([title, body, audience, () => JSON.stringify(rooms.value)], () => { sequence++; preview.value = null; confirmed.value = false; client.clearError() })
const canPreview = computed(() => title.value.trim() && body.value.trim() && (audience.value !== 'rooms' || rooms.value.length))
async function loadSource() {
  if (!sourceId || pending.value || sourceLoading.value) return
  sourceLoading.value = true; sourceError.value = ''
  try {
    const result = await client.get<{ data: Announcement }>(`/announcements/${sourceId}`)
    if (!alive) return
    const original = result.data
    const prefix = draftMode === 'correction' ? 'Đính chính: ' : 'Nhắc lại: '
    title.value = (prefix + original.title).slice(0, 160)
    body.value = original.body
    audience.value = original.audience
    rooms.value = original.audience === 'rooms' ? original.rooms.map(room => room.id) : []
    sourceRoomChoices.value = original.audience === 'rooms' ? original.rooms.map(room => ({ id: room.id, label: room.room_number })) : []
  } catch (error) { if (alive) sourceError.value = toApiError(error).message }
  finally { if (alive) sourceLoading.value = false }
}
void loadSource()
async function review() {
  if (!canPreview.value || pending.value) return
  const current = ++sequence; preview.value = null; confirmed.value = false
  try { const result = await client.write<{ data: AnnouncementPreview }>('post', '/announcements/preview', announcementDraft(title.value, body.value, audience.value, rooms.value)); if (alive && current === sequence) { preview.value = result.data; await nextTick(); reviewHeading.value?.focus() } } catch { /* Keep the draft for correction. */ }
}
function clearPending() { pending.value = null; try { sessionStorage.removeItem(key) } catch { /* No automatic resend. */ } }
async function send() {
  if (client.busy.value || (!pending.value && (!preview.value?.can_send || !confirmed.value))) return
  if (!pending.value) {
    pending.value = { ...announcementDraft(title.value, body.value, audience.value, rooms.value), preview_token: preview.value!.preview_token, idempotency_key: crypto.randomUUID() }
    try { sessionStorage.setItem(key, JSON.stringify(pending.value)) } catch { storageError.value = 'Chưa lưu được yêu cầu trong trình duyệt. Giữ trang mở nếu mất kết nối.' }
  }
  try {
    const result = await client.write<{ data: Announcement; replayed: boolean }>('post', '/announcements', { ...pending.value })
    clearPending()
    if (alive) await router.push(`/owner/announcements/${result.data.id}?sent=1`)
  } catch (caught) {
    const error = toApiError(caught)
    if ([409, 419, 422].includes(error.status)) { clearPending(); preview.value = null; confirmed.value = false }
    // Unknown/expired-session results retain exactly the reviewed request for manual reconciliation.
  }
}
</script>
<template>
  <section class="management-page compose-announcement-page">
    <PageReturnLink to="/owner/announcements" keep-list-query>Thông báo chung</PageReturnLink>
    <header class="management-header"><div><span class="eyebrow">Liên lạc với người thuê</span><h1><WorkspaceIcon name="megaphone" />{{ draftHeading }}</h1><p>Kiểm tra nội dung và danh sách người nhận trước khi gửi.</p></div></header>
    <ol class="compose-steps" aria-label="Tiến độ soạn thông báo">
      <li :aria-current="!preview && !pending ? 'step' : undefined"><span>1</span><div><strong>Soạn nội dung</strong><small>Tiêu đề, nội dung, đối tượng</small></div></li>
      <li :aria-current="preview && !pending ? 'step' : undefined"><span>2</span><div><strong>Kiểm tra người nhận</strong><small>Xem trước thông báo</small></div></li>
      <li :aria-current="pending ? 'step' : undefined"><span>3</span><div><strong>Gửi thông báo</strong><small>Xác nhận lượt gửi</small></div></li>
    </ol>
    <UiNotice v-if="pending" tone="warning" title="Lượt gửi đang chờ xác nhận">Yêu cầu có thể đã được ghi nhận. Giữ nguyên nội dung và gửi lại để kiểm tra; hệ thống không tạo thêm thông báo cho lượt gửi này. Sau khi đóng toàn bộ phiên trình duyệt, hãy kiểm tra danh sách đã gửi trước khi tạo lượt mới.</UiNotice>
    <UiNotice v-if="storageError" tone="warning">{{ storageError }}</UiNotice><p v-if="client.error.value" class="form-error" role="alert">{{ client.error.value }}</p>
    <p v-if="sourceLoading" role="status">Đang tải nội dung thông báo…</p>
    <UiNotice v-if="sourceError" tone="warning">{{ sourceError }} <UiButton variant="ghost" @click="loadSource">Tải lại nội dung gốc</UiButton></UiNotice>
    <div v-if="!sourceLoading && !sourceError" class="compose-layout">
      <form class="record-card form-grid compose-editor-card" @submit.prevent="review">
        <header class="compose-card-heading"><span class="compose-heading-icon"><WorkspaceIcon name="edit" /></span><div><h2>Nội dung thông báo</h2><p class="help-text">Thông tin hiển thị cho người nhận.</p></div></header>
        <fieldset class="form-grid compose-fields" :disabled="client.busy.value || !!pending">
          <OwnerField v-model="title" label="Tiêu đề thông báo" name="title" required :max-length="160" :errors="client.errors.value" />
          <label>Nội dung thông báo<textarea v-model="body" class="ui-input announcement-editor" required maxlength="8000" rows="6" placeholder="Ví dụ: lịch kiểm tra hệ thống nước, thời gian thực hiện và hướng dẫn cho người thuê." /><span class="help-text">{{ body.length }}/8000 ký tự · Nội dung hiển thị dưới dạng văn bản.</span><span v-if="client.errors.value.body" class="field-error">{{ client.errors.value.body[0] }}</span></label>
          <label>Gửi đến<select v-model="audience" class="ui-select"><option value="all">Toàn bộ người thuê đang ở</option><option v-if="auth.user?.properties" value="members">Tất cả thành viên đã duyệt</option><option value="rooms">Người đang ở các phòng đã chọn</option></select></label>
          <RemotePicker v-if="audience === 'rooms'" v-model="rooms" multiple label="Phòng nhận thông báo" path="/rooms" label-key="room_number" :initial="sourceRoomChoices" :error="client.errors.value.room_ids?.[0]" />
        </fieldset>
        <footer v-if="!pending" class="compose-footer"><UiButton type="submit" :loading="client.busy.value" :disabled="!canPreview">Xem trước và người nhận <WorkspaceIcon name="arrow-right" /></UiButton></footer>
      </form>
      <aside v-if="!preview && !pending" class="record-card compose-guide" aria-labelledby="compose-guide-title">
        <header class="compose-card-heading"><span class="compose-heading-icon"><WorkspaceIcon name="bell" /></span><div><h2 id="compose-guide-title">Xem trước nội dung</h2><p class="help-text">Bản nháp, chưa gửi</p></div></header>
        <div class="compose-message">
          <h3>{{ title.trim() || 'Tiêu đề thông báo' }}</h3>
          <p class="announcement-body" :class="{ 'compose-placeholder': !body.trim() }">{{ body.trim() || 'Nội dung bạn nhập sẽ hiển thị tại đây.' }}</p>
        </div>
        <div class="compose-guide-note"><WorkspaceIcon name="check-circle" /><p>Chưa có thông báo nào được gửi. Hãy bấm <strong>Xem trước và người nhận</strong> để kiểm tra đối tượng, sau đó xác nhận gửi.</p></div>
      </aside>
      <section v-else class="record-card compose-review" aria-labelledby="compose-review-title">
        <header class="compose-card-heading"><span class="compose-heading-icon"><WorkspaceIcon name="check-circle" /></span><div><h2 id="compose-review-title" ref="reviewHeading" tabindex="-1">{{ pending ? 'Nội dung lượt gửi đang chờ' : 'Kiểm tra trước khi gửi' }}</h2><p class="help-text">Xem lại nội dung và người nhận.</p></div></header>
        <div class="compose-message"><h3>{{ pending?.title ?? preview?.title }}</h3><p class="announcement-body">{{ pending?.body ?? preview?.body }}</p></div>
        <template v-if="preview && !pending">
          <p class="compose-recipient-count"><WorkspaceIcon name="people" /><strong>{{ preview.recipient_count }} người nhận</strong></p><p class="help-text">{{ preview.audience === 'members' ? 'Tất cả thành viên đã duyệt' : preview.audience === 'all' ? 'Toàn bộ người đang ở có tài khoản hoạt động' : 'Phòng ' + preview.rooms.map(item => item.room_number).join(', ') }}</p>
          <UiNotice v-if="!preview.can_send" tone="warning">Chưa có người nhận hợp lệ. Kiểm tra phòng đang thuê và tài khoản người thuê trước khi gửi.</UiNotice>
          <ul v-else class="announcement-recipients detail-items"><li v-for="recipient in preview.recipients" :key="recipient.user_id"><strong>{{ recipient.full_name }}</strong><span class="help-text"> · {{ recipient.username }}<template v-if="recipient.room_numbers.length"> · Phòng {{ recipient.room_numbers.join(', ') }}</template></span></li></ul>
          <p class="help-text">Danh sách được chốt lúc gửi. Thành viên mới không nhận các thông báo đã gửi trước đó.</p>
          <label v-if="preview.can_send" class="announcement-confirm"><input v-model="confirmed" type="checkbox" /> Tôi đã kiểm tra nội dung và người nhận.</label>
        </template>
        <UiButton :loading="client.busy.value" :disabled="!pending && (!preview?.can_send || !confirmed)" @click="send"><WorkspaceIcon name="send" />{{ pending ? 'Gửi lại lượt đang chờ' : 'Xác nhận gửi thông báo' }}</UiButton>
        <p class="help-text">Thông báo đã gửi được giữ nguyên để đối chiếu. Nếu cần sửa nội dung, hãy gửi thông báo đính chính mới.</p>
      </section>
    </div>
  </section>
</template>
<style scoped>
.announcement-editor { resize: vertical; min-height: 145px; }
.announcement-body { white-space: pre-wrap; overflow-wrap: anywhere; line-height: 1.7; }
.announcement-recipients { max-height: 260px; overflow-y: auto; margin: 12px 0; border: 1px solid var(--color-border); border-radius: 8px; padding-inline: 12px; }
.announcement-recipients li { padding-block: 10px; }
.announcement-confirm { display: flex; gap: 9px; align-items: flex-start; padding: 12px; margin: 15px 0; border-radius: 8px; background: var(--color-primary-soft); font-size: 14px; cursor: pointer; }
.announcement-confirm input { width: 20px; height: 20px; flex-shrink: 0; accent-color: var(--color-primary); }
</style>