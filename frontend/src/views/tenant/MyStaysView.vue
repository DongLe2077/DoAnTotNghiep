<script setup lang="ts">
import OwnerPager from '@/components/owner/OwnerPager.vue'
import PdfDownloadButton from '@/components/billing/PdfDownloadButton.vue'
import PageReturnLink from '@/components/ui/PageReturnLink.vue'
import UiBadge from '@/components/ui/UiBadge.vue'
import UiButton from '@/components/ui/UiButton.vue'
import UiPageState from '@/components/ui/UiPageState.vue'
import WorkspaceIcon from '@/components/ui/WorkspaceIcon.vue'
import { useTenantList } from '@/composables/useTenantApi'
import { formatMoney } from '@/lib/format'
import { formatDateTime } from '@/lib/notifications'
import type { MyStay } from '@/types/tenant'

const { items, page, lastPage, total, loading, error, status, load } = useTenantList<MyStay>('/stays')
void load()

function stayDuration(duration: MyStay['duration']) {
  if (!duration) return '—'
  const { years, months, days } = duration
  return [years && `${years} năm`, months && `${months} tháng`, days && `${days} ngày`]
    .filter(Boolean).join(' ') || 'Dưới 1 ngày'
}
</script>

<template>
  <section class="stay-history">
    <PageReturnLink to="/tenant/profile">Thông tin cá nhân</PageReturnLink>
    <header class="stay-intro">
      <div>
        <h1><WorkspaceIcon name="calendar" />Lịch sử cư trú</h1>
        <p>Xem các lần thuê phòng, thời gian cư trú và thông tin đợt thuê tại khu trọ.</p>
      </div>
      <UiButton variant="secondary" :loading="loading" @click="load()"><WorkspaceIcon name="refresh" />Làm mới lịch sử</UiButton>
    </header>
    <UiPageState v-if="loading" kind="loading" />
    <UiPageState v-else-if="error" :kind="status === 404 ? 'not-found' : 'error'"
      :title="status === 404 ? 'Chưa có hồ sơ liên kết' : 'Chưa tải được lịch sử'" :description="error">
      <UiButton @click="load()">Tải lại</UiButton>
    </UiPageState>
    <UiPageState v-else-if="!items.length" title="Bạn chưa có lịch sử cư trú" description="Các lần nhận, chuyển và trả phòng sẽ hiển thị tại đây." />
    <div v-else class="stay-list">
      <article v-for="stay in items" :key="stay.id" class="stay-card">
        <header class="stay-card-heading">
          <div>
            <h2><WorkspaceIcon name="room" />Phòng {{ stay.room.room_number }}</h2>
            <p>{{ ['Nhóm ' + stay.group.group_code, stay.property?.name, stay.property?.address].filter(Boolean).join(' · ') }}</p>
          </div>
          <UiBadge :tone="stay.is_active ? 'success' : 'neutral'">{{ stay.is_active ? 'Đang cư trú' : 'Đã rời phòng' }}</UiBadge>
        </header>
        <dl class="stay-facts">
          <div>
            <WorkspaceIcon name="calendar" />
            <div><dt>Thời gian vào ở</dt><dd>{{ formatDateTime(stay.moved_in_at) }}</dd></div>
          </div>
          <div>
            <WorkspaceIcon name="calendar" />
            <div><dt>Thời gian rời phòng</dt><dd>
              {{ stay.moved_out_at || stay.occupancy_ended_at ? formatDateTime(stay.moved_out_at || stay.occupancy_ended_at) : 'Chưa kết thúc (đang tiếp diễn)' }}
            </dd></div>
          </div>
          <div>
            <WorkspaceIcon name="wallet" />
            <div><dt>Giá thuê phòng / tháng</dt><dd>{{ formatMoney(stay.monthly_room_rent) }}</dd></div>
          </div>
          <div>
            <WorkspaceIcon name="person" />
            <div>
              <dt>Chủ trọ / Quản lý</dt>
              <dd v-if="stay.property?.contact_name || stay.property?.phone">
                {{ stay.property.contact_name }}<template v-if="stay.property.phone">{{ stay.property.contact_name ? ' ' : '' }}<a :href="'tel:' + stay.property.phone.replace(/[^+\d]/g, '')">{{ stay.property.contact_name ? '(' + stay.property.phone + ')' : stay.property.phone }}</a></template>
              </dd>
              <dd v-else>Chưa có thông tin liên hệ</dd>
            </div>
          </div>
        </dl>
        <div class="stay-actions">
          <RouterLink v-if="stay.is_active" class="stay-room-link" :to="{ path: '/tenant', query: { occupancy_id: stay.occupancy_id } }">Xem phòng hiện tại <WorkspaceIcon name="arrow-right" /></RouterLink>
          <PdfDownloadButton :path="`/tenant/stays/${stay.id}/pdf`" :filename="`thong-tin-cu-tru-${stay.id}.pdf`" label="Tải thông tin cư trú (PDF)">
            <WorkspaceIcon name="invoice" />
          </PdfDownloadButton>
        </div>
        <footer class="stay-summary">
          <WorkspaceIcon name="clock" />
          <span>Thời gian cư trú <strong>{{ stayDuration(stay.duration) }}</strong></span>
          <span>Trạng thái <strong>{{ stay.is_active ? 'Đợt thuê đang diễn ra' : 'Đợt cư trú đã kết thúc' }}</strong></span>
        </footer>
      </article>
    </div>
    <OwnerPager v-if="!error && lastPage > 1" :page="page" :last-page="lastPage" :total="total" :loading="loading" @change="load($event)" />
  </section>
</template>

<style scoped src="./stay-history.css" />
