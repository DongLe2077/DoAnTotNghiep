<script setup lang="ts">
import { computed } from 'vue'
import { useRoute } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import PageBackButton from '@/components/ui/PageBackButton.vue'
import WorkspaceIcon from '@/components/ui/WorkspaceIcon.vue'
import '@/redesign/owner-preview.css'
import '@/redesign/owner-operations.css'

const auth = useAuthStore()
const route = useRoute()
const isOwner = computed(() => auth.user?.role === 'owner')
const tenantHome = computed(() => auth.user?.needs_property ? '/properties'
  : auth.user?.properties ? '/tenant/workspace' : '/tenant')
const home = computed(() => isOwner.value ? '/owner/work' : tenantHome.value)
const property = computed(() => auth.user?.properties?.find(p => p.id === auth.user?.property_id))
const title = computed(() => String(route.meta.title ?? 'RentBase'))
const isWorkPage = computed(() => route.name === 'owner-work-preview')
const isRoomsPage = computed(() => route.path === '/owner/rooms')
const isMembersPage = computed(() => route.path === '/owner/members')
const isDashboardPage = computed(() => route.path === '/owner')
const isCashPage = computed(() => route.path === '/owner/cash')
const isMaintenancePage = computed(() => route.path === '/owner/maintenance')
const isReceivablesPage = computed(() => route.path === '/owner/receivables')
const isAnnouncementsPage = computed(() => route.path === '/owner/announcements')
const isPropertyPage = computed(() => route.path === '/owner/property')
const isStayHistory = computed(() => route.path === '/tenant/stays')
const isTenantProfile = computed(() => route.path === '/tenant/profile')
const isTenantProperty = computed(() => route.path === '/tenant/workspace')
const isTenantRoom = computed(() => route.path === '/tenant')
const isTenantActivity = computed(() => ['/tenant/invoices', '/tenant/maintenance'].includes(route.path))
const isTenantSummaryPage = computed(() => isTenantRoom.value || isTenantProperty.value || isTenantActivity.value || isTenantProfile.value || isStayHistory.value)
const isSettingsPage = computed(() => isPropertyPage.value || route.path === '/owner/pending-deletions')
const isOwnerLedger = computed(() => isCashPage.value || isMaintenancePage.value || isReceivablesPage.value || isAnnouncementsPage.value)
const isMarketRequests = computed(() => route.path === '/owner/marketplace/requests')
const isOwnerMarket = computed(() => isMarketRequests.value || route.path === '/owner/marketplace/listings')
const isSecondaryNav = computed(() => isOwnerLedger.value || isMarketRequests.value)
const backFallback = computed(() => {
  if (isTenantProperty.value) return '/properties'
  if (route.path === '/owner/payments') return '/owner/invoices'
  if (['/owner/invoices', '/owner/cash', '/owner/receivables'].includes(route.path)) return '/owner/finance'
  return home.value
})
const refreshedLayout = computed(() => {
  const path = route.path
  if (['/owner/finance', '/owner/meters', '/owner/services', '/owner/invoices', '/owner/payments'].includes(path)) return 'operations'
  if (path === '/owner/announcements/new') return 'compose'
  if (['/owner/tenants', '/owner/groups', '/owner/stays'].includes(path)) return 'list'
  if (['/owner/stays/new', '/owner/meters/bulk', '/owner/invoices/new', '/tenant/maintenance/new'].includes(path)) return 'form'
  if (/^\/owner\/(tenants|stays|invoices|maintenance|announcements)\/\d+$/.test(path)
    || /^\/tenant\/(invoices|maintenance|announcements)\/\d+$/.test(path)) return 'detail'
  if (path === '/account') return 'account'
  if (path === '/notifications') return 'inbox'
  return ''
})
</script>

<template>
  <div class="rb7 rb7-theme rb7-workspace" :class="[isOwner ? 'owner-shell' : 'tenant-shell', refreshedLayout && ['rb7-refresh', 'rb7-refresh-' + refreshedLayout], { 'rb7-work-shell': isWorkPage, 'rb7-rooms-shell': isRoomsPage, 'rb7-market-owner-shell': isOwnerMarket, 'rb7-members-shell': isMembersPage, 'rb7-dashboard-shell': isDashboardPage, 'rb7-owner-ledger-shell': isOwnerLedger, 'rb7-announcements-shell': isAnnouncementsPage, 'rb7-settings-shell': isSettingsPage, 'rb7-property-shell': isPropertyPage, 'rb7-residence-shell': isTenantSummaryPage, 'rb7-tenant-property-shell': isTenantProperty, 'rb7-tenant-activity-shell': isTenantActivity, 'rb7-tenant-invoice-list-shell': route.path === '/tenant/invoices' }]">
    <main id="main-content" class="rb7-content" tabindex="-1">
      <div v-if="!isWorkPage && !isDashboardPage && !isMembersPage" class="rb7-location" :class="{ 'rb7-secondary-location': isSecondaryNav }">
        <PageBackButton v-if="!route.meta.hasPageBackLink" :fallback="backFallback" />
        <div v-else id="page-return" />
          <RouterLink v-if="auth.user?.properties" class="record-link" to="/properties"><WorkspaceIcon v-if="isRoomsPage" name="room" />{{ property?.name ?? 'Chọn khu trọ' }}</RouterLink>
          <span v-else>{{ isOwner ? 'Chủ trọ' : 'Người thuê' }}</span>
          <span class="rb7-location-separator" aria-hidden="true">/</span><span>{{ title }}</span>
      </div>
      <div :key="route.path" class="rb7-view">
        <RouterView :key="auth.user ? auth.user.id + ':' + auth.user.role + ':' + (auth.user.property_id ?? '') : 'anonymous'" />
      </div>
    </main>
    <footer class="rb7-footer"><span>RentBase</span></footer>
  </div>
</template>

<style scoped>
.rb7-residence-shell .rb7-content { padding-top: clamp(20px, 2.1vw, 30px); }
.rb7-tenant-activity-shell .rb7-location { width: min(100%, 1064px); margin-inline: auto; }
.rb7-tenant-invoice-list-shell .rb7-location { width: min(100%, 1020px); margin-inline: auto; }
.rb7-tenant-property-shell .rb7-location { width: min(100%, 1004px); margin-inline: auto; }
</style>
