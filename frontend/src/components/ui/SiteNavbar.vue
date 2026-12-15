<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import NotificationBell from '@/components/notifications/NotificationBell.vue'
import PwaInstallButton from '@/components/pwa/PwaInstallButton.vue'
import PageBackButton from '@/components/ui/PageBackButton.vue'
import UiDialog from '@/components/ui/UiDialog.vue'
import WorkspaceIcon from '@/components/ui/WorkspaceIcon.vue'
import { useAuthStore } from '@/stores/auth'
import {
  account, chooseProperty, findRooms, listingDirectory, myProperty, myRequests, myStays,
  ownerDirectory, ownerMain, tenantDirectory, tenantMain, type NavbarLink, type NavbarSection,
} from '@/router/navbar-navigation'

const auth = useAuthStore()
const route = useRoute()
const router = useRouter()
const menuOpen = ref(false)
const search = ref('')
const signingOut = ref(false)
const logoutError = ref('')
let backdropPressed = false

const isOwner = computed(() => auth.user?.role === 'owner')
const property = computed(() => auth.user?.properties?.find(item => item.id === auth.user?.property_id))
const isMarketplace = computed(() => ['market-home', 'room-marketplace', 'public-room'].includes(String(route.name)))
const isDiscovery = computed(() => isMarketplace.value || route.name === 'my-room-requests' || route.name === 'properties')
const isAuthPage = computed(() => route.name === 'login' || route.name === 'register')
const showBack = computed(() => route.name === 'public-room'
  || route.name === 'properties' || route.path === '/owner/members')
const canOpenRoom = computed(() => !auth.user?.properties || auth.user.tenant_id !== null)
const workspace = computed(() => {
  if (auth.user?.needs_property) return chooseProperty
  if (isOwner.value) return ownerMain[0]!
  return auth.user?.properties ? myProperty : tenantMain[0]!
})
const brandLink = computed(() => auth.user && !isDiscovery.value ? workspace.value.to : findRooms.to)
const propertyLabel = computed(() => property.value?.name ?? 'Đổi khu trọ')

const primaryLinks = computed<NavbarLink[]>(() => {
  if (!auth.user) return []
  if (isDiscovery.value || auth.user.needs_property) return [findRooms, workspace.value, myRequests]
  if (isOwner.value) return ownerMain
  if (!canOpenRoom.value) return [myProperty, findRooms, myRequests]
  const currentSection = [myProperty, myStays].find(link => link.to === route.path)
  return currentSection ? [...tenantMain, currentSection] : tenantMain
})
const quickLinks = computed<NavbarLink[]>(() => {
  if (!auth.user) return []
  return [
    account,
    ...(!isOwner.value && auth.user.properties && !auth.user.needs_property ? [myProperty] : []),
    ...(auth.user.properties ? [{ ...chooseProperty, label: 'Đổi khu trọ' }, findRooms, myRequests] : []),
  ]
})
const directory = computed<NavbarSection[]>(() => {
  if (!auth.user || auth.user.needs_property) return []
  if (isOwner.value) return auth.user.properties ? [...ownerDirectory, listingDirectory] : ownerDirectory
  return canOpenRoom.value ? [tenantDirectory] : []
})

function normalize(value: string) {
  return value.toLocaleLowerCase('vi').normalize('NFD').replace(/\p{M}/gu, '').replaceAll('đ', 'd').trim()
}
const searchQuery = computed(() => normalize(search.value))
const filteredQuickLinks = computed(() => quickLinks.value.filter(link => normalize(link.label).includes(searchQuery.value)))
const filteredDirectory = computed(() => directory.value.map(section => ({
  ...section,
  items: section.items.filter(link => normalize(section.label + ' ' + link.label).includes(searchQuery.value)),
})).filter(section => section.items.length))

function isActive(to: string) {
  return route.path === to || (to === '/find-rooms' && isMarketplace.value)
    || (!['/owner', '/tenant'].includes(to) && route.path.startsWith(to + '/'))
}

function primaryActive(to: string) {
  return isActive(to)
    || (to === '/owner/finance' && /^\/owner\/(invoices|payments|cash|receivables)(\/|$)/.test(route.path))
    || (to === '/owner/work' && /^\/owner\/maintenance(\/|$)/.test(route.path))
}

function isMenuBackdrop(event: MouseEvent) {
  const dialog = event.currentTarget
  if (!(dialog instanceof HTMLDialogElement) || event.target !== dialog) return false
  const bounds = dialog.getBoundingClientRect()
  return event.clientX < bounds.left || event.clientX >= bounds.right
    || event.clientY < bounds.top || event.clientY >= bounds.bottom
}

function onMenuPointerDown(event: Event) {
  backdropPressed = event instanceof MouseEvent && isMenuBackdrop(event)
}

function onMenuClick(event: Event) {
  if (backdropPressed && event instanceof MouseEvent && isMenuBackdrop(event)) menuOpen.value = false
  backdropPressed = false
}

watch(() => route.path, () => {
  menuOpen.value = false
  logoutError.value = ''
})
watch(menuOpen, open => { if (!open) search.value = '' })

async function logout() {
  if (signingOut.value) return
  signingOut.value = true
  logoutError.value = ''
  try {
    await auth.logout()
    await router.replace({ name: 'login', query: { reason: 'logged-out' } })
  } catch {
    logoutError.value = 'Chưa thể đăng xuất. Vui lòng kiểm tra kết nối rồi thử lại.'
  } finally {
    signingOut.value = false
  }
}
</script>

<template>
  <header class="site-navbar rb7-top rb7-theme">
    <div class="site-toolbar">
      <div class="site-identity">
        <PageBackButton v-if="showBack" class="site-back" :fallback="route.path === '/owner/members' ? '/owner/work' : '/find-rooms'" />
        <RouterLink class="site-brand rb7-brand" :to="brandLink" aria-label="RentBase, trang chính">
          <img src="/icons/rentbase-mark.svg" width="32" height="32" alt="" />
          <span>RentBase</span>
        </RouterLink>
        <RouterLink v-if="auth.user?.properties && !auth.user.needs_property" class="site-property" to="/properties" :aria-label="'Đổi khu trọ: ' + propertyLabel">
          <WorkspaceIcon name="home" /><span>{{ propertyLabel }}</span><span class="site-chevron" aria-hidden="true"></span>
        </RouterLink>
      </div>
      <div class="site-session rb7-session">
        <PwaInstallButton v-if="!isAuthPage" compact />
        <template v-if="auth.user">
          <NotificationBell v-if="!auth.user.needs_property || isDiscovery || route.name === 'notifications'" />
          <RouterLink class="site-account" :to="account.to" :aria-label="'Tài khoản ' + auth.user.username">
            <WorkspaceIcon name="person" /><span>{{ auth.user.username }}</span>
          </RouterLink>
          <button class="site-command" type="button" :disabled="signingOut" :aria-label="signingOut ? 'Đang đăng xuất…' : 'Đăng xuất'" title="Đăng xuất" @click="logout">
            <WorkspaceIcon name="signout" /><span>{{ signingOut ? 'Đang đăng xuất…' : 'Đăng xuất' }}</span>
          </button>
        </template>
        <RouterLink v-else-if="!isAuthPage" class="site-command site-login" :to="{ name: 'login', query: isMarketplace ? { redirect: route.fullPath } : undefined }">
          <WorkspaceIcon name="person" /><span>Đăng nhập</span>
        </RouterLink>
      </div>
    </div>
    <div v-if="auth.user" class="site-navigation">
      <nav class="site-navigation-inner" aria-label="Các mục thường dùng">
        <div class="site-destinations">
          <RouterLink v-for="link in primaryLinks" :key="link.to" class="site-destination" :to="link.to"
            :aria-current="primaryActive(link.to) ? 'page' : undefined">
            <WorkspaceIcon :name="link.icon" /><span>{{ link.label }}</span>
          </RouterLink>
        </div>
        <button class="site-menu-trigger" type="button" aria-label="Mở menu" aria-haspopup="dialog" :aria-expanded="menuOpen" @click="menuOpen = true">
          <WorkspaceIcon name="list" /><span>Danh mục</span>
        </button>
      </nav>
    </div>
    <p v-if="logoutError" class="site-logout-error" role="alert">
      {{ logoutError }} <button type="button" @click="logoutError = ''">Đóng thông báo lỗi</button>
    </p>

    <UiDialog v-if="auth.user" v-model:open="menuOpen" title="Điều hướng chính" close-label="Đóng menu" class="site-directory"
      reset-scroll @pointerdown="onMenuPointerDown" @click="onMenuClick">
      <label class="site-menu-search"><WorkspaceIcon name="search" /><input v-model="search" type="search" placeholder="Tìm mục điều hướng" aria-label="Tìm mục điều hướng" /></label>
      <div v-if="filteredQuickLinks.length" class="site-directory-quick">
        <strong v-if="!searchQuery">{{ auth.user.username }}</strong>
        <RouterLink v-for="link in filteredQuickLinks" :key="link.to" :to="link.to"
          :aria-current="isActive(link.to) ? 'page' : undefined" @click="menuOpen = false">
          <WorkspaceIcon :name="link.icon" />{{ link.label }}
        </RouterLink>
      </div>
      <nav v-if="filteredDirectory.length" class="site-directory-grid" aria-label="Điều hướng chính">
        <section v-for="section in filteredDirectory" :key="section.label">
          <h3>{{ section.label }}</h3>
          <RouterLink v-for="link in section.items" :key="link.to" :to="link.to"
            :aria-current="isActive(link.to) ? 'page' : undefined" @click="menuOpen = false">
            <span class="site-menu-icon"><WorkspaceIcon :name="link.icon" /></span><span>{{ link.label }}</span>
            <WorkspaceIcon name="chevron-right" class="site-menu-arrow" />
          </RouterLink>
        </section>
      </nav>
      <p v-if="!filteredDirectory.length && !filteredQuickLinks.length" class="site-no-results" role="status">Không tìm thấy mục phù hợp.</p>
    </UiDialog>
  </header>
</template>

<style scoped src="./site-navbar.css" />
