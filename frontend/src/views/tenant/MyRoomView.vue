<script setup lang="ts">
import { computed, watch } from 'vue'
import { useRoute } from 'vue-router'
import { useLiveRefresh } from '@/composables/useLiveRefresh'
import PdfDownloadButton from '@/components/billing/PdfDownloadButton.vue'
import UiButton from '@/components/ui/UiButton.vue'
import UiBadge from '@/components/ui/UiBadge.vue'
import UiNotice from '@/components/ui/UiNotice.vue'
import UiPageState from '@/components/ui/UiPageState.vue'
import WorkspaceIcon from '@/components/ui/WorkspaceIcon.vue'
import MyCheckoutRequests from '@/components/tenancy/MyCheckoutRequests.vue'
import { useTenantResource } from '@/composables/useTenantApi'
import { formatMoney } from '@/lib/format'
import { formatUnitPrice } from '@/lib/unit-price'
import { formatDateTime } from '@/lib/notifications'
import type { MyStay } from '@/types/tenant'
const route = useRoute()
const occupancyId = computed(() => typeof route.query.occupancy_id === 'string' && /^[1-9]\d*$/.test(route.query.occupancy_id)
  ? route.query.occupancy_id : '')
const { data: stay, loading, error, status, load, refresh } = useTenantResource<MyStay | null>(
  () => occupancyId.value ? `/current-stay?occupancy_id=${occupancyId.value}` : '/current-stay', false)
const roomContext = computed(() => [stay.value?.property?.name, stay.value?.room.area_label].filter(Boolean).join(' · '))
const meterFormat = new Intl.NumberFormat('vi-VN', { maximumFractionDigits: 3 })
watch(occupancyId, () => { void load() }, { immediate: true })
useLiveRefresh('property', () => !loading.value ? refresh() : false)
</script>
<template>
  <section class="tenant-residence tenant-room">
    <header class="residence-intro">
      <div>
        <span class="residence-kicker"><WorkspaceIcon name="home" />Nơi ở của bạn</span>
        <h1>Phòng của tôi</h1>
        <p>Xem giá thuê, dịch vụ đang sử dụng và thông tin cư trú.</p>
      </div>
      <div class="residence-actions">
        <RouterLink v-if="stay" class="record-link" to="/tenant/stays">Xem các phòng đã thuê</RouterLink>
        <UiButton variant="secondary" :loading="loading" @click="load"><WorkspaceIcon name="refresh" />Làm mới thông tin</UiButton>
        <RouterLink v-if="stay && !loading" class="rb7-action" to="/tenant/invoices"><WorkspaceIcon name="invoice" />Xem hóa đơn</RouterLink>
      </div>
    </header>
    <UiPageState v-if="loading" kind="loading" skeleton="cards" />
    <UiPageState v-else-if="error" :kind="status === 404 ? 'not-found' : 'error'" :title="status === 404 ? 'Chưa có hồ sơ liên kết' : 'Chưa tải được phòng của bạn'" :description="status === 404 ? 'Hãy liên hệ chủ trọ để liên kết tài khoản với hồ sơ người thuê.' : error"><UiButton @click="load">Tải lại</UiButton></UiPageState>
    <template v-else-if="stay">
      <div class="residence-stack">
        <article class="residence-room-hero">
          <div>
            <UiBadge tone="success">Đang cư trú</UiBadge>
            <h2><WorkspaceIcon name="room" />Phòng {{ stay.room.room_number }}</h2>
            <p v-if="roomContext">{{ roomContext }}</p>
          </div>
          <div class="residence-rent"><span>Giá thuê toàn phòng / tháng</span><strong>{{ formatMoney(stay.monthly_room_rent) }}</strong></div>
        </article>
        <UiNotice v-if="stay.room.operational_status === 'maintenance'" tone="warning">Phòng đang được bảo trì.</UiNotice>
        <div class="residence-grid">
        <section class="residence-card" aria-labelledby="room-services-title">
          <header class="residence-card-heading"><WorkspaceIcon name="settings" /><h2 id="room-services-title">Dịch vụ đang sử dụng</h2></header>
          <p v-if="!stay.services?.length" class="help-text">Phòng chưa có dịch vụ đang áp dụng.</p>
          <dl v-else class="residence-facts residence-services">
            <div v-for="service in stay.services" :key="service.id">
              <dt><WorkspaceIcon :name="service.billing_method === 'metered' ? 'meter' : 'ticket'" />{{ service.service.name }}</dt>
              <dd>
                <strong>{{ formatUnitPrice(service.unit_price) }} / {{ service.unit }}</strong>
                <small v-if="service.latest_meter_value != null">Chỉ số gần nhất {{ meterFormat.format(Number(service.latest_meter_value)) }} {{ service.unit }}</small>
              </dd>
            </div>
          </dl>
          <details v-if="stay.services?.length" class="workflow-disclosure">
            <summary>Cách tính và thời gian áp dụng</summary>
            <div class="workflow-disclosure-body">
              <ul class="detail-items">
                <li v-for="service in stay.services" :key="service.id">
                  <strong>{{ service.service.name }}</strong>
                  <p class="help-text">{{ service.billing_method === 'metered' ? 'Theo lượng sử dụng' : 'Phân bổ theo thời gian sử dụng trong tháng' }} · Từ {{ formatDateTime(service.effective_from) }}</p>
                </li>
              </ul>
            </div>
          </details>
        </section>
        <section class="residence-card" aria-labelledby="room-stay-title">
          <header class="residence-card-heading"><WorkspaceIcon name="invoice" /><h2 id="room-stay-title">Thông tin cư trú</h2></header>
          <dl class="residence-facts residence-occupancy">
            <div><dt>Nhóm thuê</dt><dd><span class="residence-group">{{ stay.group.group_code }}</span></dd></div>
            <div><dt>Ngày vào ở</dt><dd>{{ formatDateTime(stay.moved_in_at) }}</dd></div>
            <div><dt>Trạng thái</dt><dd>Đang cư trú</dd></div>
            <div>
              <dt>Chủ trọ / Quản lý</dt>
              <dd v-if="stay.property?.contact_name || stay.property?.phone">
                {{ stay.property.contact_name }}<template v-if="stay.property.phone">{{ stay.property.contact_name ? ' · ' : '' }}<a :href="'tel:' + stay.property.phone.replace(/[^+\d]/g, '')">{{ stay.property.phone }}</a></template>
              </dd>
              <dd v-else>Chưa có thông tin liên hệ</dd>
            </div>
          </dl>
          <div class="residence-card-actions">
            <RouterLink class="record-link" to="/tenant/stays"><WorkspaceIcon name="arrow-right" />Xem lịch sử cư trú</RouterLink>
            <PdfDownloadButton :path="`/tenant/stays/${stay.id}/pdf`" :filename="`thong-tin-cu-tru-${stay.id}.pdf`" label="Tải thông tin cư trú (PDF)"><WorkspaceIcon name="invoice" /></PdfDownloadButton>
          </div>
          <details class="workflow-disclosure">
            <summary>Quyền trong phòng</summary>
            <div class="workflow-disclosure-body">
              <p class="help-text">{{ stay.is_current_representative ? 'Bạn là đại diện nhóm và có thể gửi báo hỏng.' : 'Bạn là thành viên đang cư trú. Đại diện nhóm gửi báo hỏng cho phòng.' }} Quyền xem hóa đơn do chủ trọ cấp.</p>
            </div>
          </details>
        </section>
        </div>
      </div>
    </template>
    <UiPageState v-else title="Bạn chưa có phòng đang cư trú" description="Khi chủ trọ ghi nhận bạn vào ở, thông tin phòng và dịch vụ sẽ xuất hiện tại đây.">
      <RouterLink class="record-link" to="/tenant/stays">Xem lịch sử cư trú</RouterLink>
    </UiPageState>
    <MyCheckoutRequests :stay="stay" />
  </section>
</template>

<style scoped src="./tenant-residence.css" />
