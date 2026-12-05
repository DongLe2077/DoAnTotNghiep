<script setup lang="ts">
import { ref } from 'vue'
import OwnerField from '@/components/owner/OwnerField.vue'
import UiButton from '@/components/ui/UiButton.vue'
import UiDialog from '@/components/ui/UiDialog.vue'
import UiNotice from '@/components/ui/UiNotice.vue'
import UiPageState from '@/components/ui/UiPageState.vue'
import { useTenantApi, useTenantResource } from '@/composables/useTenantApi'
import type { MyProfile } from '@/types/tenant'
const { data: profile, loading, error, status, load, refresh } = useTenantResource<MyProfile>('/profile')
const { patch, busy: saving, error: saveError, errors, clearError } = useTenantApi()
const editing = ref(false)
const hometown = ref('')
const notice = ref('')

function openEditor() {
  hometown.value = profile.value?.hometown ?? ''
  notice.value = ''
  clearError()
  editing.value = true
}

function closeEditor() {
  if (!saving.value) editing.value = false
}

async function saveHometown() {
  if (saving.value || !profile.value) return
  try {
    const result = await patch<{ data: MyProfile }>('/profile', { hometown: hometown.value.trim() || null })
    profile.value = result.data
    editing.value = false
    notice.value = 'Đã cập nhật quê quán.'
    await refresh()
  } catch { /* Show the API error in the editor. */ }
}

void load()
</script>
<template>
  <section class="management-page tenant-page tenant-workspace">
    <header class="management-header">
      <div><h1>Thông tin cá nhân</h1><p>Liên hệ chủ trọ để cập nhật họ tên, số điện thoại hoặc giấy tờ.</p></div>
      <UiButton variant="secondary" :loading="loading" @click="load">Làm mới hồ sơ</UiButton>
    </header>
    <UiPageState v-if="loading" kind="loading" />
    <UiPageState v-else-if="error" :kind="status === 404 ? 'not-found' : 'error'"
      :title="status === 404 ? 'Chưa có hồ sơ liên kết' : 'Chưa tải được hồ sơ'"
      :description="status === 404 ? 'Liên hệ chủ trọ để kiểm tra hồ sơ gắn với tài khoản của bạn.' : error">
      <UiButton @click="load">Tải lại</UiButton>
    </UiPageState>
    <div v-else-if="profile" class="record-card tenant-profile-card">
      <header><div><span class="tenant-kicker">Hồ sơ người thuê</span><h2>{{ profile.full_name }}</h2></div></header>
      <dl class="tenant-profile-facts">
        <div><dt>Số điện thoại</dt><dd>{{ profile.phone_number || 'Chưa được bổ sung' }}</dd></div>
        <div><dt>Số giấy tờ</dt><dd>{{ profile.identity_number || 'Chưa được bổ sung' }}</dd></div>
        <div><dt>Tên đăng nhập</dt><dd>{{ profile.account.username }}</dd></div>
        <div><dt>Quê quán</dt><dd>{{ profile.hometown || 'Chưa được bổ sung' }}</dd></div>
      </dl>
      <div class="tenant-profile-actions">
        <UiButton variant="secondary" @click="openEditor">Cập nhật quê quán</UiButton>
        <UiNotice v-if="notice" tone="success">{{ notice }}</UiNotice>
      </div>
    </div>
    <UiDialog :open="editing && !!profile" title="Cập nhật quê quán" @update:open="value => { if (!value) closeEditor() }">
      <form class="form-grid" @submit.prevent="saveHometown">
        <p v-if="saveError && !errors.hometown" class="form-error" role="alert">{{ saveError }}</p>
        <fieldset class="form-grid" :disabled="saving">
          <OwnerField v-model="hometown" label="Quê quán" name="hometown" :errors="errors" :max-length="150" hint="Có thể để trống." />
        </fieldset>
        <UiButton type="submit" :loading="saving">Lưu quê quán</UiButton>
      </form>
      <template #actions><UiButton variant="secondary" :disabled="saving" @click="closeEditor">Đóng</UiButton></template>
    </UiDialog>
    <nav class="tenant-profile-links" aria-label="Các mục cá nhân">
      <RouterLink class="record-card" to="/account"><strong>Tài khoản / Đổi mật khẩu</strong><span aria-hidden="true">→</span></RouterLink>
      <RouterLink class="record-card" to="/tenant/stays"><strong>Lịch sử cư trú</strong><span aria-hidden="true">→</span></RouterLink>
      <RouterLink class="record-card" to="/notifications"><strong>Thông báo của bạn</strong><span aria-hidden="true">→</span></RouterLink>
    </nav>
  </section>
</template>

<style scoped>
.tenant-profile-card { padding: 0; }
.tenant-profile-card > header { padding: 20px 24px; margin: 0; background: var(--color-primary-soft); border-radius: var(--radius-card) var(--radius-card) 0 0; }
.tenant-profile-card h2 { margin: 4px 0 0; font-size: 24px; }
.tenant-profile-facts, .tenant-profile-links { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 16px; }
.tenant-profile-facts { grid-template-columns: repeat(2, minmax(0, 1fr)); margin: 0; padding: 20px 24px; }
.tenant-profile-actions { display: grid; justify-items: start; gap: 12px; padding: 0 24px 20px; }
.tenant-profile-facts dt { font-size: 13px; color: var(--color-text-secondary); }
.tenant-profile-facts dd { margin: 4px 0 0; font-weight: 600; overflow-wrap: anywhere; }
.tenant-profile-links { margin-top: 16px; }
.tenant-profile-links a { display: flex; justify-content: space-between; align-items: center; gap: 12px; padding: 16px; color: var(--color-primary); text-decoration: none; font-size: 14px; }
.tenant-profile-links a:hover { background: var(--color-primary-soft); border-color: var(--color-focus); }
@media (max-width: 700px) {
  .tenant-profile-card > header, .tenant-profile-facts, .tenant-profile-actions { padding-inline: 16px; }
  .tenant-profile-facts, .tenant-profile-links { grid-template-columns: 1fr; gap: 8px; }
  .tenant-profile-facts > div { padding-block: 6px; }
  .tenant-profile-facts > div + div { border-top: 1px solid var(--color-border); }
}
</style>
