<script setup lang="ts">
import { computed, ref } from 'vue'
import OwnerField from '@/components/owner/OwnerField.vue'
import UiBadge from '@/components/ui/UiBadge.vue'
import UiButton from '@/components/ui/UiButton.vue'
import UiDialog from '@/components/ui/UiDialog.vue'
import UiNotice from '@/components/ui/UiNotice.vue'
import UiPageState from '@/components/ui/UiPageState.vue'
import WorkspaceIcon from '@/components/ui/WorkspaceIcon.vue'
import { useLiveRefresh } from '@/composables/useLiveRefresh'
import { useTenantApi, useTenantResource } from '@/composables/useTenantApi'
import { formatDate } from '@/lib/format'
import { useAuthStore } from '@/stores/auth'
import type { MyProfile, MyStay } from '@/types/tenant'

const auth = useAuthStore()
const { data: profile, loading, error, status, load, refresh } = useTenantResource<MyProfile>('/profile')
const { data: stay, load: loadStay, loading: stayLoading, error: stayError, refresh: refreshStay } = useTenantResource<MyStay | null>('/current-stay', false)
type PropertyContact = Pick<NonNullable<MyStay['property']>, 'contact_name' | 'phone'>
const { data: workspaceContact, load: loadContact, loading: contactLoading } = useTenantResource<PropertyContact>('/workspace', false)
const { patch, busy: saving, error: saveError, errors, clearError } = useTenantApi()
const editing = ref(false)
const saveState = ref<'idle' | 'loading' | 'success'>('idle')
const editorLocked = computed(() => saving.value || saveState.value !== 'idle')
const identityHelpOpen = ref(false)
const hometown = ref('')
const notice = ref('')
const selectedProperty = computed(() => auth.user?.properties?.find(property => property.id === auth.user?.property_id))
const property = computed(() => stay.value?.property ?? selectedProperty.value)
const contact = computed(() => stay.value?.property?.phone ? stay.value.property : workspaceContact.value ?? stay.value?.property)
const contactPhone = computed(() => contact.value?.phone?.replace(/[^+\d]/g, '') ?? '')

function openEditor() {
  hometown.value = profile.value?.hometown ?? ''
  notice.value = ''
  clearError()
  editing.value = true
}

function closeEditor() {
  if (!editorLocked.value) editing.value = false
}

function finishSave() {
  editing.value = false
  notice.value = 'Đã cập nhật quê quán.'
}

async function saveHometown() {
  if (editorLocked.value || !profile.value) return
  saveState.value = 'loading'
  try {
    const result = await patch<{ data: MyProfile }>('/profile', { hometown: hometown.value.trim() || null })
    profile.value = result.data
    saveState.value = 'success'
  } catch {
    saveState.value = 'idle'
  }
}

async function loadResidence() {
  await loadStay()
  if (selectedProperty.value && !stay.value?.property?.phone) await loadContact()
}

async function reloadProfile() {
  await Promise.all([load(), loadResidence()])
}

void reloadProfile()
useLiveRefresh('property', () => {
  if (loading.value || stayLoading.value || saving.value || editing.value || identityHelpOpen.value) return false
  return Promise.all([refresh(), refreshStay()])
})
</script>
<template>
  <section class="tenant-profile">
    <header class="profile-intro">
      <div><h1>Thông tin cá nhân</h1><p>Liên hệ chủ trọ để cập nhật họ tên, số điện thoại hoặc giấy tờ tùy thân.</p></div>
      <UiButton variant="secondary" :loading="loading || stayLoading" :disabled="saving" @click="reloadProfile"><WorkspaceIcon name="refresh" />Làm mới hồ sơ</UiButton>
    </header>
    <UiPageState v-if="loading" kind="loading" />
    <UiPageState v-else-if="error" :kind="status === 404 ? 'not-found' : 'error'"
      :title="status === 404 ? 'Chưa có hồ sơ liên kết' : 'Chưa tải được hồ sơ'"
      :description="status === 404 ? 'Liên hệ chủ trọ để kiểm tra hồ sơ gắn với tài khoản của bạn.' : error">
      <UiButton @click="reloadProfile">Tải lại</UiButton>
    </UiPageState>
    <div v-else-if="profile" class="profile-grid">
      <article class="profile-card">
        <header class="profile-identity">
          <div class="profile-avatar-group">
            <span class="profile-avatar" aria-hidden="true"><WorkspaceIcon name="person" /></span>
            <span class="profile-linked">Đã liên kết</span>
          </div>
          <div>
            <span class="profile-kicker">Hồ sơ người thuê</span>
            <h2>{{ profile.full_name }}</h2>
            <div v-if="stay?.is_active" class="profile-badges">
              <span>Phòng {{ stay.room.room_number }}</span><span>Đang cư trú</span>
            </div>
          </div>
        </header>
        <dl class="profile-facts">
          <div class="profile-fact">
            <span class="profile-fact-icon"><WorkspaceIcon name="phone" /></span>
            <div><dt>Số điện thoại</dt><dd :class="{ 'profile-missing': !profile.phone_number }">{{ profile.phone_number || 'Chưa được bổ sung' }}</dd><small>Liên hệ chủ trọ để đổi</small></div>
          </div>
          <div class="profile-fact">
            <span class="profile-fact-icon"><WorkspaceIcon name="ticket" /></span>
            <div><dt>Số giấy tờ <span class="profile-document-type">(CCCD / Hộ chiếu)</span></dt><dd :class="{ 'profile-missing': !profile.identity_number }">{{ profile.identity_number || 'Chưa được bổ sung' }}</dd></div>
            <UiBadge v-if="!profile.identity_number" class="profile-doc-status" tone="warning"><WorkspaceIcon name="warning" />Chờ bổ sung</UiBadge>
          </div>
          <div class="profile-fact">
            <span class="profile-fact-icon"><WorkspaceIcon name="person" /></span>
            <div><dt>Tên đăng nhập</dt><dd>{{ profile.account.username }}</dd></div>
          </div>
          <div class="profile-fact">
            <span class="profile-fact-icon"><WorkspaceIcon name="pin" /></span>
            <div><dt>Quê quán</dt><dd :class="{ 'profile-missing': !profile.hometown }">{{ profile.hometown || 'Chưa được bổ sung' }}</dd></div>
            <UiButton variant="secondary" @click="openEditor"><WorkspaceIcon name="edit" />Cập nhật quê quán</UiButton>
          </div>
        </dl>
        <div v-if="!profile.identity_number" class="profile-document-help">
          <WorkspaceIcon name="warning" />
          <p><strong>Giấy tờ tùy thân chưa được cập nhật.</strong><span>Liên hệ chủ trọ để bổ sung giấy tờ vào hồ sơ cư trú.</span></p>
          <UiButton variant="secondary" aria-haspopup="dialog" @click="identityHelpOpen = true"><WorkspaceIcon name="plus" />Bổ sung giấy tờ</UiButton>
        </div>
        <UiNotice v-if="notice" tone="success" class="profile-notice">{{ notice }}</UiNotice>
      </article>
      <aside class="profile-card profile-residence">
        <h2>Khu trọ hiện tại</h2>
        <div v-if="property">
          <strong>{{ property.name }}</strong>
          <p v-if="property.address">{{ property.address }}</p>
        </div>
        <p v-else-if="!stayLoading && !stayError">Chưa có thông tin khu trọ.</p>
        <dl>
          <div v-if="contact?.contact_name || contactPhone"><dt>Chủ trọ / Quản lý</dt><dd>{{ contact?.contact_name }}<template v-if="contactPhone"><br v-if="contact?.contact_name" /><a :href="'tel:' + contactPhone">{{ contact?.phone }}</a></template></dd></div>
          <div>
            <dt>Tình trạng cư trú</dt>
            <dd v-if="stay?.is_active"><strong>Đang ở phòng {{ stay.room.room_number }}</strong><span>Từ {{ formatDate(stay.moved_in_at.slice(0, 10)) }}</span></dd>
            <dd v-else-if="stayLoading">Đang tải thông tin…</dd>
            <dd v-else-if="stayError">Chưa tải được thông tin cư trú.</dd>
            <dd v-else>Hiện chưa có phòng đang ở.</dd>
          </div>
        </dl>
        <RouterLink class="profile-text-link" to="/tenant/stays">Xem lịch sử cư trú <WorkspaceIcon name="arrow-right" /></RouterLink>
      </aside>
    </div>
    <UiDialog :open="editing && !!profile" title="Cập nhật quê quán" @update:open="value => { if (!value) closeEditor() }">
      <form class="form-grid" @submit.prevent="saveHometown">
        <p v-if="saveError && !errors.hometown" class="form-error" role="alert">{{ saveError }}</p>
        <fieldset class="form-grid" :disabled="editorLocked">
          <OwnerField v-model="hometown" label="Quê quán" name="hometown" :errors="errors" :max-length="150" hint="Có thể để trống." />
        </fieldset>
        <UiButton v-model:confirm-state="saveState" type="submit" @complete="finishSave">Lưu quê quán</UiButton>
      </form>
      <template #actions><UiButton variant="secondary" :disabled="editorLocked" @click="closeEditor">Đóng</UiButton></template>
    </UiDialog>
    <UiDialog :open="identityHelpOpen && !!profile" title="Bổ sung giấy tờ" @update:open="identityHelpOpen = $event">
      <p>Liên hệ chủ trọ để đối chiếu giấy tờ và cập nhật hồ sơ cư trú của bạn.</p>
      <a v-if="contactPhone" class="record-link profile-contact-link" :href="'tel:' + contactPhone"><WorkspaceIcon name="phone" />{{ contact?.contact_name || 'Chủ trọ' }} · {{ contact?.phone }}</a>
      <p v-else-if="selectedProperty && contactLoading" role="status">Đang tải thông tin liên hệ…</p>
      <RouterLink v-else-if="selectedProperty" class="record-link" to="/tenant/workspace">Xem thông tin khu trọ</RouterLink>
      <template #actions><UiButton variant="secondary" @click="identityHelpOpen = false">Đóng</UiButton></template>
    </UiDialog>
    <nav class="tenant-profile-links" aria-label="Các mục cá nhân">
      <RouterLink class="record-card" to="/account"><strong>Tài khoản / Đổi mật khẩu</strong><span aria-hidden="true">→</span></RouterLink>
      <RouterLink v-if="!profile" class="record-card" to="/tenant/stays"><strong>Lịch sử cư trú</strong><span aria-hidden="true">→</span></RouterLink>
      <RouterLink class="record-card" to="/notifications"><strong>Thông báo của bạn</strong><span aria-hidden="true">→</span></RouterLink>
    </nav>
  </section>
</template>

<style scoped src="./tenant-profile.css" />
