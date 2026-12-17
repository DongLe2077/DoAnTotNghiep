<script setup lang="ts">
import PageReturnLink from '@/components/ui/PageReturnLink.vue'
import ScheduledDeleteButton from '@/components/owner/ScheduledDeleteButton.vue'
import { ref } from 'vue'
import UiButton from '@/components/ui/UiButton.vue'
import UiBadge from '@/components/ui/UiBadge.vue'
import UiDialog from '@/components/ui/UiDialog.vue'
import UiPageState from '@/components/ui/UiPageState.vue'
import OwnerPager from '@/components/owner/OwnerPager.vue'
import OwnerField from '@/components/owner/OwnerField.vue'
import { useOwnerApi, useOwnerList } from '@/composables/useOwnerApi'
import { formatDateTime } from '@/lib/notifications'
import type { Group, Occupancy } from '@/types/owner'
const { write, busy, error, errors, clearError } = useOwnerApi()
const { items, loading, loadError, page, lastPage, total, load } = useOwnerList<Group>('/rental-groups')
const search = ref(''), open = ref(false), selected = ref<Group | null>(null), code = ref('')
const saveState = ref<'idle' | 'loading' | 'success'>('idle')
const viewedGroup = ref<Group | null>(null)
const stays = useOwnerList<Occupancy>('/occupancies', {}, 5)

function viewMembers(group: Group) {
  viewedGroup.value = group
  void stays.load(1, { rental_group_id: group.id, include_members: 1 })
}

function edit(group: Group | null) { selected.value = group; code.value = group?.group_code ?? ''; clearError(); open.value = true }
async function save() {
  if (busy.value || saveState.value !== 'idle') return
  const group = selected.value
  saveState.value = 'loading'
  try {
    await write(group ? 'put' : 'post', group ? `/rental-groups/${group.id}` : '/rental-groups', { group_code: code.value })
    saveState.value = 'success'
  } catch {
    saveState.value = 'idle'
  }
}

function finishSave() {
  open.value = false
  void load()
}
void load()
</script>
<template><section class="management-page"><PageReturnLink to="/owner/stays">Quá trình thuê</PageReturnLink><header class="management-header"><div><h1>Nhóm thuê</h1><p>Nhóm có thể gồm một người. Các thành viên được ghi theo từng đợt thuê.</p></div><UiButton @click="edit(null)">Tạo nhóm thuê</UiButton></header><form class="management-toolbar" @submit.prevent="load(1, { q: search })"><label>Tìm mã nhóm<input v-model="search" class="ui-input" maxlength="100" /></label><UiButton type="submit" variant="secondary">Tìm</UiButton></form><UiPageState v-if="loading" kind="loading" /><UiPageState v-else-if="loadError" kind="error" :description="loadError"><UiButton @click="load()">Tải lại</UiButton></UiPageState><UiPageState v-else-if="!items.length" title="Chưa có nhóm phù hợp" /><div v-else class="management-grid group-register"><div class="directory-results-heading"><h2>Danh sách nhóm thuê</h2><span>{{ total }} nhóm</span></div><article v-for="group in items" :key="group.id" class="record-card"><h2>{{ group.group_code }}</h2><p class="help-text">{{ group.history_count }} đợt thuê</p><footer class="button-row">
  <UiButton @click="viewMembers(group)" :aria-label="'Xem thành viên nhóm ' + group.group_code">Xem thành viên</UiButton>
  <UiButton variant="secondary" @click="edit(group)" :aria-label="'Sửa nhóm thuê ' + group.group_code">Sửa nhóm</UiButton>
  <ScheduledDeleteButton kind="groups" :id="group.id" :label="group.group_code" button-label="Xóa nhóm thuê" variant="ghost" />
</footer></article></div><OwnerPager v-if="total" :page="page" :last-page="lastPage" :total="total" :loading="loading" @change="load($event)" /><UiDialog :open="open" :title="selected ? 'Sửa nhóm thuê' : 'Tạo nhóm thuê'" @update:open="value => { if (saveState === 'idle') open = value }"><form class="form-grid" @submit.prevent="save"><p v-if="error" class="form-error" role="alert">{{ error }}</p><OwnerField v-model="code" label="Mã nhóm" name="group_code" :errors="errors" :max-length="40" required /><div class="button-row"><UiButton type="submit" v-model:confirm-state="saveState" @complete="finishSave">Lưu nhóm</UiButton><ScheduledDeleteButton v-if="selected && saveState === 'idle'" kind="groups" :id="selected.id" :label="selected.group_code" button-label="Xóa nhóm thuê" /></div></form><template #actions><UiButton variant="secondary" :disabled="saveState !== 'idle'" @click="open = false">Đóng</UiButton></template></UiDialog>
  <UiDialog :open="!!viewedGroup" :title="'Thành viên nhóm ' + (viewedGroup?.group_code ?? '')" reset-scroll
    @update:open="value => { if (!value) viewedGroup = null }">
    <UiPageState v-if="stays.loading.value" kind="loading" />
    <UiPageState v-else-if="stays.loadError.value" kind="error" :description="stays.loadError.value">
      <UiButton @click="stays.load()">Tải lại</UiButton>
    </UiPageState>
    <UiPageState v-else-if="!stays.items.value.length" title="Nhóm chưa có đợt thuê" />
    <div v-else class="group-stays">
      <article v-for="stay in stays.items.value" :key="stay.id" class="record-card">
        <header class="button-row">
          <h3>Phòng {{ stay.room.room_number }}</h3>
          <UiBadge :tone="stay.is_active ? 'success' : 'neutral'">{{ stay.is_active ? 'Đang thuê' : 'Đã kết thúc' }}</UiBadge>
        </header>
        <p class="help-text">{{ formatDateTime(stay.started_at) }} → {{ stay.ended_at ? formatDateTime(stay.ended_at) : 'Hiện tại' }}</p>
        <ul v-if="stay.members?.length" class="detail-items">
          <li v-for="member in stay.members" :key="member.id">
            <strong>{{ member.tenant?.full_name }}</strong>
            <p class="help-text">{{ formatDateTime(member.moved_in_at) }} → {{ member.moved_out_at ? formatDateTime(member.moved_out_at) : 'Hiện tại' }}</p>
            <UiBadge :tone="member.is_active ? 'success' : 'neutral'">{{ member.is_active ? 'Đang ở' : 'Đã rời' }}</UiBadge>
          </li>
        </ul>
        <p v-else class="help-text">Đợt thuê chưa có thành viên.</p>
        <RouterLink class="record-link" :to="'/owner/stays/' + stay.id">Xem đợt thuê</RouterLink>
      </article>
    </div>
    <OwnerPager v-if="stays.total.value" :page="stays.page.value" :last-page="stays.lastPage.value"
      :total="stays.total.value" :loading="stays.loading.value" @change="stays.load($event)" />
    <template #actions><UiButton variant="secondary" @click="viewedGroup = null">Đóng</UiButton></template>
  </UiDialog>
</section></template>

<style scoped>
.group-stays { display: grid; gap: 12px; }
.group-stays h3 { margin: 0; }
</style>
