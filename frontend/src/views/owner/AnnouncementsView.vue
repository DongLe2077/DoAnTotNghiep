<script setup lang="ts">
import { ref } from 'vue'
import UiButton from '@/components/ui/UiButton.vue'
import UiBadge from '@/components/ui/UiBadge.vue'
import UiPageState from '@/components/ui/UiPageState.vue'
import OwnerPager from '@/components/owner/OwnerPager.vue'
import ScheduledDeleteButton from '@/components/owner/ScheduledDeleteButton.vue'
import WorkspaceIcon from '@/components/ui/WorkspaceIcon.vue'
import { useOwnerList } from '@/composables/useOwnerApi'
import { formatDateTime } from '@/lib/notifications'
import type { Announcement } from '@/types/announcements'
const query = ref(''), audience = ref('')
const { items, page, lastPage, total, loading, loadError, load } = useOwnerList<Announcement>('/announcements')
function filter() { void load(1, { ...(query.value.trim() ? { q: query.value.trim() } : {}), ...(audience.value ? { audience: audience.value } : {}) }) }
void load()
</script>
<template>
  <section class="management-page owner-ledger announcements-page">
    <header class="management-header ledger-heading announcements-heading">
      <div>
        <span class="eyebrow"><WorkspaceIcon name="megaphone" /> Kết nối với người thuê</span>
        <h1>Thông báo chung</h1>
        <p>Gửi nội quy, lịch bảo trì hoặc thông tin sinh hoạt. Theo dõi người nhận và trạng thái đã đọc.</p>
      </div>
      <RouterLink class="ledger-link ledger-link--primary compose-announcement" to="/owner/announcements/new"><WorkspaceIcon name="plus" /><span class="sr-only">+ </span>Soạn thông báo</RouterLink>
    </header>
    <form class="ledger-filters announcement-filters" @submit.prevent="filter">
      <div class="ledger-filter-main">
        <label>Tìm thông báo<span class="ledger-search"><WorkspaceIcon name="search" /><input v-model="query" class="ui-input" type="search" maxlength="160" placeholder="Tiêu đề hoặc nội dung..." /></span></label>
        <label>Phạm vi gửi<span class="ledger-search"><WorkspaceIcon name="globe" /><select v-model="audience" class="ui-select"><option value="">Tất cả phạm vi</option><option value="all">Toàn bộ người đang ở</option><option value="members">Thành viên đã duyệt</option><option value="rooms">Theo phòng đã chọn</option></select></span></label>
        <UiButton type="submit" :loading="loading">Tìm thông báo</UiButton>
        <UiButton variant="ghost" :loading="loading" @click="load()">Làm mới</UiButton>
      </div>
    </form>
    <UiPageState v-if="loading" kind="loading" title="Đang tải thông báo…" />
    <UiPageState v-else-if="loadError" kind="error" :description="loadError"><UiButton @click="load()">Tải lại</UiButton></UiPageState>
    <UiPageState v-else-if="!items.length" title="Chưa có thông báo phù hợp" description="Soạn thông báo mới hoặc thay đổi bộ lọc." />
    <template v-else>
      <div class="management-grid announcement-cards">
        <article v-for="item in items" :key="item.id" class="record-card announcement-card" :aria-labelledby="`announcement-card-${item.id}`">
          <header>
            <h2 :id="`announcement-card-${item.id}`">{{ item.title }}</h2>
            <UiBadge tone="info">{{ item.audience === 'members' ? 'Thành viên đã duyệt' : item.audience === 'all' ? 'Toàn bộ khu trọ' : 'Theo phòng' }}</UiBadge>
          </header>
          <p class="announcement-excerpt">{{ item.body }}</p>
          <p class="announcement-meta"><WorkspaceIcon name="clock" /><time :datetime="item.created_at.replace(' ', 'T')">{{ formatDateTime(item.created_at) }}</time><template v-if="item.created_by"> · Đăng bởi {{ item.created_by }}</template></p>
          <footer>
            <div class="announcement-links">
              <RouterLink class="announcement-action" :to="`/owner/announcements/${item.id}`"><WorkspaceIcon name="invoice" /> Xem chi tiết</RouterLink>
              <RouterLink class="announcement-action" :to="{ path: '/owner/announcements/new', query: { from: item.id, mode: 'reminder' } }"><WorkspaceIcon name="send" /> Gửi lại nhắc nhở</RouterLink>
            </div>
            <div class="announcement-tools">
              <RouterLink class="announcement-action" title="Soạn bản đính chính" :aria-label="`Soạn bản đính chính cho ${item.title}`" :to="{ path: '/owner/announcements/new', query: { from: item.id, mode: 'correction' } }"><WorkspaceIcon name="edit" /></RouterLink>
              <ScheduledDeleteButton kind="announcements" :id="item.id" :label="item.title" button-label="Xóa thông báo" variant="ghost" icon-only />
            </div>
          </footer>
        </article>
      </div>
      <OwnerPager v-if="lastPage > 1" :page="page" :last-page="lastPage" :total="total" :loading="loading" @change="load($event)" />
      <p v-else class="announcement-count">Hiển thị {{ total }} thông báo</p>
    </template>
  </section>
</template>

<style scoped>
.announcements-page > .announcements-heading { align-items: flex-end; margin-bottom: 22px; }
.announcements-page > .announcements-heading h1 { margin: 9px 0 10px; font-size: clamp(32px, 4vw, 49px); }
.eyebrow { display: inline-flex; align-items: center; gap: 6px; font-size: 12px; letter-spacing: .055em; text-transform: uppercase; }
.compose-announcement { min-height: 44px; padding: 8px 16px; }
.announcement-filters .ledger-filter-main { grid-template-columns: repeat(2, minmax(0, 1fr)) auto auto; gap: 12px; padding: 19px; }
.announcement-filters label { display: grid; gap: 7px; min-width: 0; font-size: 13px; font-weight: 550; }
.announcement-filters :is(.ui-input, .ui-select), .rb7 .announcements-page .announcement-filters .ui-button { min-height: 48px; }
.announcement-filters .ui-select { width: 100%; padding-inline-start: 37px; }
.announcement-filters .ui-button { padding-inline: 15px; }
.announcement-cards { gap: 15px; }
.announcement-card { display: flex; flex-direction: column; min-width: 0; padding: 21px 23px 14px; }
.announcement-card > header { flex-wrap: wrap; align-items: start; gap: 5px 10px; margin: 0; }
.announcement-card h2 { flex: 1 1 200px; margin: 0; font-size: 20px; line-height: 1.35; }
.announcement-card .ui-badge { padding: 2px 8px; border-radius: 999px; }
.announcement-excerpt { display: -webkit-box; -webkit-line-clamp: 3; -webkit-box-orient: vertical; overflow: hidden; white-space: pre-wrap; overflow-wrap: anywhere; font-size: 14px; line-height: 1.55; margin: 9px 0 auto; }
.announcement-meta { display: flex; flex-wrap: wrap; align-items: center; gap: 3px 5px; margin: 13px 0 0; color: var(--color-text-secondary); font-size: 13px; }
.announcement-card > footer { justify-content: space-between; align-items: center; margin-top: 14px; padding-top: 7px; }
.announcement-links, .announcement-tools { display: flex; flex-wrap: wrap; align-items: center; gap: 5px; }
.rb7 .announcement-action { display: inline-flex; align-items: center; justify-content: center; gap: 6px; min-height: 34px; padding: 4px 5px; border-radius: 7px; color: var(--color-text); text-decoration: none; font-size: 13px; }
.announcement-action:hover { background: var(--color-primary-soft); }
.announcement-tools .announcement-action, .announcement-tools :deep(.ui-button) { min-height: 34px; min-width: 34px; padding: 6px; color: var(--color-text-secondary); }
.announcement-count { margin: 19px 0; text-align: center; color: var(--color-text-secondary); font-size: 13px; }
@media (max-width: 760px) {
  .announcement-filters .ledger-filter-main { grid-template-columns: repeat(2, minmax(0, 1fr)); }
  .announcement-cards { grid-template-columns: minmax(0, 1fr); }
  .announcement-card { padding: 16px; }
}
@media (max-width: 520px) {
  .announcement-filters label { grid-column: 1 / -1; }
  .announcement-filters .ledger-filter-main { gap: 8px; padding: 12px; }
}
@media (pointer: coarse) {
  .announcement-tools .announcement-action, .announcement-tools :deep(.ui-button), .rb7 .announcement-action { min-width: 44px; min-height: 44px; }
}
</style>
