<script setup lang="ts">
import { useConfirmWave } from '@/composables/useConfirmWave'
const { waveState, startWave, showSuccess } = useConfirmWave()
import { useLiveRefresh } from '@/composables/useLiveRefresh'
import { computed, nextTick, onBeforeUnmount, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import UiButton from '@/components/ui/UiButton.vue'
import PageReturnLink from '@/components/ui/PageReturnLink.vue'
import UiPageState from '@/components/ui/UiPageState.vue'
import UiDialog from '@/components/ui/UiDialog.vue'
import OwnerPager from '@/components/owner/OwnerPager.vue'
import MarketIcon from '@/components/ui/WorkspaceIcon.vue'
import RoomMap from '@/components/marketplace/RoomMap.vue'
import { api, prepareCsrf, toApiError } from '@/lib/api'
import { formatMoney } from '@/lib/format'
import { useAuthStore } from '@/stores/auth'
import { findRooms, getWorkspaceLink } from '@/router/navbar-navigation'
import { marketTimestamp, type MapRoom, type RequestKind, type RoomListing } from '@/types/marketplace'
import type { Paged } from '@/types/property-onboarding'

const auth = useAuthStore()
const router = useRouter()
const route = useRoute()
const id = computed(() => Number(route.params.id) || null)
const listing = ref<RoomListing | null>(null)
const results = ref<Paged<RoomListing> | null>(null)
const emptyFilters = () => ({ area: '', keyword: '', min_price: '', max_price: '', people: '', amenities: [] as string[] })
const filters = reactive(emptyFilters())
const activeFilters = ref<Record<string, string | string[]>>({})
const showAll = ref(false)
const filtersOpen = ref(window.matchMedia('(min-width: 761px)').matches)
const suggestionLimit = 3
const maxAllowedPrice = 1_000_000_000_000
const sliderCeiling = 10_000_000
const amenities = ['Điều hòa', 'Kệ bếp', 'Ban công', 'Máy giặt', 'Giờ giấc tự do', 'Wifi']
const filterError = ref('')
const resultMode = ref<'list' | 'map'>('list')
const resultsHeading = ref<HTMLElement | null>(null)
const minPriceInput = ref<HTMLInputElement | null>(null)
const requestHeading = ref<HTMLElement | null>(null)
const photoIndex = ref(0)
const galleryOpen = ref(false)
const failedPhotos = ref<string[]>([])
const roomPhotos = computed(() => {
  const room = listing.value
  if (!room?.has_photo) return []
  const base = '/api/marketplace/listings/' + room.id
  if (room.photos?.length) return room.photos.map(photo => ({ src: base + '/photos/' + photo.id, illustration: photo.illustration }))
  return [{ src: base + '/photo', illustration: false }]
})
const currentPhoto = computed(() => roomPhotos.value[photoIndex.value])
const roomAmenities = computed(() => [...new Set((listing.value?.amenities ?? '').split(/[,;\n]+/).map(value => value.trim()).filter(Boolean))])
watch(roomPhotos, photos => {
  if (photoIndex.value >= photos.length) photoIndex.value = 0
  if (!photos.length) galleryOpen.value = false
})
function selectPhoto(index: number) {
  const count = roomPhotos.value.length
  if (count) photoIndex.value = (index + count) % count
}
function markPhotoFailed(src: string) {
  if (!failedPhotos.value.includes(src)) failedPhotos.value.push(src)
}
const priceCaption = computed(() => {
  const { min_price: min, max_price: max } = filters
  if (min !== '' && max !== '') return `${formatMoney(String(min))} – ${formatMoney(String(max))}`
  if (min !== '') return `Từ ${formatMoney(String(min))}`
  if (max !== '') return `Đến ${formatMoney(String(max))}`
  return 'Mọi mức giá'
})
const sliderMin = computed(() => Math.min(sliderCeiling, Number(filters.min_price)))
const sliderMax = computed(() => filters.max_price === '' ? sliderCeiling : Math.min(sliderCeiling, Number(filters.max_price)))
const hasFilters = computed(() => Object.keys(activeFilters.value).length > 0)
const hasDraft = computed(() => Object.values(filters).some(value => String(value).length > 0))
const showingSuggestions = computed(() => !hasFilters.value && !showAll.value)
const visibleRooms = computed(() => {
  const rooms = results.value?.data ?? []
  return showingSuggestions.value ? rooms.slice(0, suggestionLimit) : rooms
})
const mapPins = ref<MapRoom[]>([])
const pinsLoading = ref(false)
const pinsError = ref('')
const pinsTruncated = ref(false)
let pinsRequest: AbortController | undefined
const form = reactive({ preferred_at: '', people: 1, contact_name: '', contact_phone: '', note: '' })
const kind = ref<RequestKind | null>(null)
const loading = ref(false)
const busy = ref(false)
const pageError = ref('')
const error = ref('')
let loadVersion = 0

const workspace = computed(() => getWorkspaceLink(auth.user))

async function loadPins(background = false) {
  pinsRequest?.abort()
  if (id.value) return
  const request = new AbortController()
  pinsRequest = request
  if (!background) {
    mapPins.value = []
    pinsTruncated.value = false
    pinsLoading.value = true
  }
  pinsError.value = ''
  try {
    const { data } = await api.get<{ data: MapRoom[]; truncated: boolean }>('/marketplace/map', {
      params: activeFilters.value, signal: request.signal,
    })
    if (request.signal.aborted) return
    mapPins.value = data.data
    pinsTruncated.value = data.truncated
  } catch (caught) {
    if (!request.signal.aborted) pinsError.value = toApiError(caught).message
  } finally {
    if (pinsRequest === request) pinsLoading.value = false
  }
}

async function selectMode(mode: 'list' | 'map', fromHero = false) {
  resultMode.value = mode
  if (fromHero) {
    await nextTick()
    resultsHeading.value?.focus()
  }
}

async function editPrice() {
  filtersOpen.value = true
  await nextTick()
  minPriceInput.value?.focus()
}

function setSliderPrice(bound: 'min_price' | 'max_price', event: Event) {
  const control = event.target as HTMLInputElement
  const price = Math.round(control.valueAsNumber / 50_000) * 50_000
  const next = bound === 'min_price' ? Math.min(price, sliderMax.value) : Math.max(price, sliderMin.value)
  control.value = filters[bound] = String(next)
}

function adjustPeople(change: number) {
  const people = Number(filters.people) || 1
  filters.people = String(Math.max(1, Math.min(50, people + change)))
}

function draftKey(listingId: number, requestKind: RequestKind) {
  return 'rentbase.market.draft.' + listingId + '.' + requestKind
}

function restoreDraft() {
  const requestKind = route.query.request
  if (!id.value || (requestKind !== 'viewing' && requestKind !== 'rent')) return
  kind.value = requestKind
  try {
    const key = draftKey(id.value, requestKind)
    const saved = JSON.parse(sessionStorage.getItem(key) ?? 'null')
    sessionStorage.removeItem(key)
    if (saved && Date.now() < saved.until) Object.assign(form, saved.form)
  } catch { /* Browser storage may be disabled. */ }
}

async function load(page = 1, background = false) {
  const version = ++loadVersion
  if (!background) {
    pageError.value = ''
    loading.value = true
  }
  try {
    if (id.value) {
      const response = await api.get<{ data: RoomListing }>('/marketplace/listings/' + id.value)
      if (version === loadVersion) listing.value = response.data.data
    } else {
      const response = await api.get<Paged<RoomListing>>('/marketplace/listings', {
        params: { ...activeFilters.value, page },
      })
      if (version === loadVersion) results.value = response.data
    }
    if (version === loadVersion) pageError.value = ''
  } catch (e) {
    if (version === loadVersion) {
      const failure = toApiError(e)
      if (route.name === 'market-home' && failure.status === 404) {
        await router.replace(auth.user ? workspace.value.to : '/login')
      } else if (!background || [401, 403, 404, 409].includes(failure.status)) {
        listing.value = null
        results.value = null
        pageError.value = failure.message
      }
    }
  } finally {
    if (version === loadVersion) loading.value = false
  }
}

function applyFilters() {
  filterError.value = ''
  const { amenities: selected, min_price: min, max_price: max, people, ...text } = filters
  if ([min, max].some(price => Number(price) < 0 || Number(price) > maxAllowedPrice)) {
    filterError.value = 'Nhập giá từ 0 đến 1.000.000.000.000 đ.'
  } else if (min !== '' && max !== '' && Number(min) > Number(max)) {
    filterError.value = 'Giá tối đa phải lớn hơn hoặc bằng giá tối thiểu.'
  } else if (people !== '' && (!Number.isInteger(Number(people)) || Number(people) < 1 || Number(people) > 50)) {
    filterError.value = 'Nhập số người từ 1 đến 50.'
  }
  if (filterError.value) {
    filtersOpen.value = true
    return
  }
  activeFilters.value = Object.fromEntries(Object.entries({ ...text, min_price: min, max_price: max, people })
    .map(([key, value]) => [key, String(value).trim()]).filter(([, value]) => value !== ''))
  if (selected.length) activeFilters.value.amenities = [...selected]
  showAll.value = false
  void load()
}

function clearFilters() {
  Object.assign(filters, emptyFilters())
  applyFilters()
}

async function openForm(requestKind: RequestKind) {
  kind.value = requestKind
  error.value = ''
  await nextTick()
  requestHeading.value?.focus()
}

async function submit() {
  if (!listing.value || !kind.value || waveState.value !== 'idle' || busy.value) return
  startWave()
  const requestKind = kind.value
  if (!auth.user) {
    try {
      sessionStorage.setItem(draftKey(listing.value.id, requestKind), JSON.stringify({ form: { ...form }, until: Date.now() + 30 * 60_000 }))
    } catch { /* Return to the listing even without a local draft. */ }
    await router.push({ name: 'login', query: { redirect: '/find-rooms/' + listing.value.id + '?request=' + requestKind } })
    return
  }
  busy.value = true
  error.value = ''
  try {
    await prepareCsrf()
    await api.post('/marketplace/listings/' + listing.value.id + '/requests', {
      ...form, kind: requestKind, preferred_at: marketTimestamp(form.preferred_at),
      contact_phone: form.contact_phone.replace(/\s/g, ''),
    })
    await showSuccess()
    await router.push('/my-room-requests')
  } catch (e) {
    const failure = toApiError(e)
    error.value = Object.values(failure.errors).flat().join(' ') || failure.message
  } finally {
    busy.value = false
  }
}

watch(() => route.fullPath, () => {
  listing.value = null
  photoIndex.value = 0
  galleryOpen.value = false
  failedPhotos.value = []
  kind.value = null
  error.value = ''
  Object.assign(form, { preferred_at: '', people: 1, contact_name: '', contact_phone: '', note: '' })
  restoreDraft()
  void load().then(async () => {
    if (kind.value && listing.value) {
      await nextTick()
      requestHeading.value?.focus()
    }
  })
}, { immediate: true })
watch([id, activeFilters], () => { void loadPins() }, { immediate: true })
onBeforeUnmount(() => pinsRequest?.abort())
useLiveRefresh('market', () => {
  if (busy.value || loading.value) return false
  return Promise.all([load(results.value?.meta.current_page, true), loadPins(true)])
})
</script>

<template>
  <main class="market-page rb7-theme" :class="{ 'market-page--browse': !id }">
    <template v-if="!id">
      <section class="market-hero" aria-labelledby="market-title">
        <div class="market-hero-inner market-width">
          <h1 id="market-title">Tìm phòng trọ lý tưởng</h1>
          <p>Khám phá phòng đang trống, xem trực tiếp và đặt lịch nhanh chóng với chủ trọ.</p>
          <form class="market-quick-search" aria-label="Tìm phòng nhanh" @submit.prevent="applyFilters">
            <label class="market-quick-area">
              <MarketIcon name="pin" />
              <input v-model="filters.area" aria-label="Khu vực tìm nhanh" placeholder="Nhập khu vực, ví dụ: Thuận Hóa, Huế" maxlength="150" />
            </label>
            <button type="button" class="market-quick-price" aria-controls="market-filter-form" @click="editPrice"><MarketIcon name="wallet" />{{ priceCaption }}</button>
            <UiButton type="submit" :loading="loading"><MarketIcon name="search" />Tìm kiếm ngay</UiButton>
          </form>
          <div class="market-map-preview">
            <RoomMap mode="preview" :rooms="mapPins" />
            <button type="button" class="market-map-open" aria-label="Xem khu vực trên bản đồ" @click="selectMode('map', true)">
              <span class="market-map-expand"><MarketIcon name="expand" /></span>
            </button>
          </div>
        </div>
      </section>

      <div class="market-body market-width">
        <aside class="market-filters" aria-label="Bộ lọc phòng">
          <div class="market-filter-header">
            <button type="button" class="market-filter-toggle" :aria-expanded="filtersOpen" aria-controls="market-filter-form" @click="filtersOpen = !filtersOpen">
              <MarketIcon name="filter" />Lọc phòng
            </button>
            <button type="button" class="market-reset" :disabled="!hasDraft && !hasFilters" @click="clearFilters">Xóa bộ lọc</button>
          </div>
          <form id="market-filter-form" v-show="filtersOpen" class="market-filter" novalidate @submit.prevent="applyFilters">
            <div class="market-field">
              <label for="market-area">Khu vực</label>
              <div class="market-input-icon"><MarketIcon name="pin" /><input id="market-area" v-model="filters.area" class="ui-input" placeholder="Tên phường hoặc thành phố" maxlength="150" /></div>
              <div class="market-input-icon"><MarketIcon name="search" /><input v-model="filters.keyword" class="ui-input" aria-label="Tên phòng hoặc khu trọ" placeholder="Tên phòng hoặc khu trọ" maxlength="150" /></div>
            </div>
            <fieldset class="market-field">
              <legend>Khoảng giá</legend>
              <p class="market-price-caption">{{ priceCaption }}</p>
              <div class="market-range" :style="{ '--range-start': (sliderMin / sliderCeiling * 100) + '%', '--range-end': (sliderMax / sliderCeiling * 100) + '%' }">
                <input type="range" :value="sliderMin" min="0" :max="sliderCeiling" step="any" aria-label="Kéo để chọn giá tối thiểu" :aria-valuetext="formatMoney(String(sliderMin))" @input="setSliderPrice('min_price', $event)" />
                <input type="range" :value="sliderMax" min="0" :max="sliderCeiling" step="any" aria-label="Kéo để chọn giá tối đa" :aria-valuetext="formatMoney(String(sliderMax))" @input="setSliderPrice('max_price', $event)" />
              </div>
              <div class="market-price-inputs">
                <input ref="minPriceInput" v-model="filters.min_price" class="ui-input" type="number" inputmode="numeric" min="0" :max="maxAllowedPrice" step="any" aria-label="Giá tối thiểu (đ/tháng)" placeholder="Từ (đ)" />
                <input v-model="filters.max_price" class="ui-input" type="number" inputmode="numeric" min="0" :max="maxAllowedPrice" step="any" aria-label="Giá tối đa (đ/tháng)" placeholder="Đến (đ)" />
              </div>
            </fieldset>
            <div class="market-field">
              <label for="market-people">Số người</label>
              <div class="market-stepper">
                <input id="market-people" v-model="filters.people" type="number" inputmode="numeric" min="1" max="50" placeholder="Bất kỳ" />
                <button type="button" aria-label="Giảm số người" :disabled="Number(filters.people) <= 1" @click="adjustPeople(-1)">−</button>
                <button type="button" aria-label="Tăng số người" :disabled="Number(filters.people) >= 50" @click="adjustPeople(1)">+</button>
              </div>
            </div>
            <fieldset class="market-field">
              <legend>Tiện ích nổi bật</legend>
              <div class="market-amenities">
                <label v-for="amenity in amenities" :key="amenity">
                  <input v-model="filters.amenities" type="checkbox" :value="amenity" />
                  <span>{{ amenity }}</span>
                </label>
              </div>
            </fieldset>
            <p v-if="filterError" class="form-error" role="alert">{{ filterError }}</p>
            <UiButton type="submit" :loading="loading"><MarketIcon name="search" />Tìm phòng</UiButton>
          </form>
        </aside>

        <section class="market-results" aria-labelledby="market-results-title" :aria-busy="loading">
          <div class="market-results-header">
            <div>
              <h2 id="market-results-title" ref="resultsHeading" tabindex="-1">{{ showingSuggestions ? 'Gợi ý phòng trọ nổi bật' : hasFilters ? 'Kết quả tìm phòng' : 'Tất cả phòng đang nhận khách' }}</h2>
              <p v-if="!loading && !pageError && results" aria-live="polite">Có {{ results.meta.total }} {{ hasFilters ? 'phòng phù hợp' : 'phòng đang nhận khách' }}</p>
            </div>
            <div class="market-view-switch" role="group" aria-label="Hiển thị kết quả">
              <button type="button" :aria-pressed="resultMode === 'map'" @click="selectMode('map')"><MarketIcon name="map" />Xem bản đồ</button>
              <button type="button" :aria-pressed="resultMode === 'list'" @click="selectMode('list')"><MarketIcon name="list" />Xem danh sách</button>
            </div>
          </div>
          <UiPageState v-if="loading" kind="loading" heading-level="h3" />
          <UiPageState v-else-if="pageError" kind="error" heading-level="h3" :description="pageError"><UiButton @click="load()">Tải lại</UiButton></UiPageState>
          <div v-else-if="resultMode === 'map'" class="market-map-areas">
            <div class="market-map-results"><RoomMap mode="results" :rooms="mapPins" /></div>
            <p v-if="pinsLoading" role="status">Đang tải ghim vị trí…</p>
            <div v-else-if="pinsError" class="market-map-message">
              <p role="alert">Chưa tải được ghim vị trí. {{ pinsError }}</p><UiButton variant="secondary" @click="loadPins()">Thử lại</UiButton>
            </div>
            <p v-else-if="!results?.meta.total" role="status">{{ hasFilters ? 'Chưa tìm thấy phòng phù hợp' : 'Chưa có phòng đang nhận khách' }}.</p>
            <p v-else-if="!mapPins.length" role="status">Các phòng phù hợp chưa có ghim vị trí. Bạn vẫn có thể tìm phòng trong danh sách.</p>
            <p v-else-if="pinsTruncated" role="status">Bản đồ đang hiển thị 1.000 tin có vị trí mới nhất. Thu hẹp bộ lọc để xem thêm khu vực bạn quan tâm.</p>
            <p v-else-if="mapPins.length < results.meta.total" role="status">Có {{ results.meta.total - mapPins.length }} tin chưa đặt ghim. Bạn có thể xem các tin này trong danh sách.</p>
          </div>
          <UiPageState v-else-if="!visibleRooms.length && hasFilters" heading-level="h3" title="Chưa tìm thấy phòng" description="Thử đổi hoặc xóa bộ lọc." />
          <UiPageState v-else-if="!visibleRooms.length" heading-level="h3" title="Chưa có phòng đang nhận khách" description="Bạn có thể quay lại khi có tin phòng mới." />
          <div v-else class="market-grid">
            <article v-for="room in visibleRooms" :key="room.id" class="room-card">
              <RouterLink class="room-card-media" :to="{ name: 'public-room', params: { id: room.id } }" :aria-label="'Xem phòng: ' + room.title">
                <img v-if="room.has_photo" :src="'/api/marketplace/listings/' + room.id + '/photo'" alt="" loading="lazy" />
                <span v-else class="room-card-placeholder"><MarketIcon name="room" />Chưa có ảnh phòng</span>
                <span class="room-card-badges">
                  <span class="room-badge room-badge--spots">Còn {{ room.spots }} chỗ</span>
                  <span class="room-badge room-badge--type">{{ room.occupied ? 'Ở ghép' : 'Phòng trống' }}</span>
                </span>
              </RouterLink>
              <div class="room-card-content">
                <RouterLink class="room-card-info" :to="{ name: 'public-room', params: { id: room.id } }">
                <h3>{{ room.title }} <span>· {{ room.property_name }}</span></h3>
                <p class="room-card-location"><MarketIcon name="pin" />{{ room.area }}</p>
                <p v-if="room.area_m2 || room.room_number || room.amenities" class="room-card-specs">
                  {{ [room.area_m2 ? room.area_m2 + ' m²' : '', room.room_number ? 'Phòng ' + room.room_number : '', room.amenities].filter(Boolean).join(' · ') }}
                </p>
                <p class="market-price">{{ room.monthly_rent === null ? 'Liên hệ chủ trọ' : formatMoney(room.monthly_rent) }} <small v-if="room.monthly_rent !== null">/ tháng</small></p>
                </RouterLink>
                <div class="room-card-actions">
                  <RouterLink class="market-outline" :to="{ name: 'public-room', params: { id: room.id } }">Xem chi tiết</RouterLink>
                  <RouterLink class="market-book" :to="{ name: 'public-room', params: { id: room.id }, query: { request: 'viewing' } }"><MarketIcon name="calendar" />Đặt lịch xem</RouterLink>
                </div>
              </div>
            </article>
          </div>
          <UiButton v-if="resultMode === 'list' && showingSuggestions && !loading && !pageError && (results?.meta.total ?? 0) > suggestionLimit" class="market-show-all" variant="secondary" @click="showAll = true">Xem tất cả phòng</UiButton>
          <OwnerPager v-if="resultMode === 'list' && !showingSuggestions && results && results.meta.last_page > 1" :page="results.meta.current_page" :last-page="results.meta.last_page" :total="results.meta.total" :loading="loading" @change="load" />
        </section>
      </div>
    </template>

    <template v-else>
      <div class="market-detail-return">
        <PageReturnLink inline :to="findRooms.to">{{ findRooms.label }}</PageReturnLink>
      </div>
      <UiPageState v-if="loading" kind="loading" />
      <UiPageState v-else-if="pageError" kind="error" :description="pageError" />
      <template v-else-if="listing">
        <header class="room-detail-heading">
          <div class="room-detail-heading-main">
            <div class="room-detail-kicker"><MarketIcon name="home" /> CHI TIẾT TIN PHÒNG <span v-if="listing.room_number">· {{ listing.room_number }}</span></div>
            <h1>{{ listing.title }}</h1>
            <p><MarketIcon name="pin" /> {{ listing.property_name }} · {{ listing.area }}</p>
          </div>
          <span class="room-detail-status"><span class="status-dot" />{{ listing.occupied ? 'Đang nhận ở ghép' : 'Phòng đang trống' }}</span>
        </header>
        <div class="market-detail">
          <section class="room-detail-card request-card" :class="{ 'request-card--open': kind }" aria-labelledby="room-booking-title">
            <p id="room-booking-title" class="room-booking-label">GIÁ THUÊ HÀNG THÁNG</p>
            <p class="room-detail-price">{{ listing.monthly_rent === null ? 'Liên hệ chủ trọ' : formatMoney(listing.monthly_rent) }} <small v-if="listing.monthly_rent !== null">/ tháng, cả phòng</small></p>
            <div class="room-booking-facts"><span><MarketIcon name="people" /> Còn <strong>{{ listing.spots }} chỗ</strong></span><span v-if="listing.room_number"><MarketIcon name="room" /> Phòng <strong>{{ listing.room_number }}</strong></span></div>
            <div class="room-booking-actions">
              <UiButton :disabled="busy" :aria-pressed="kind === 'viewing'" @click="openForm('viewing')"><MarketIcon name="calendar" /> Đặt lịch xem phòng</UiButton>
              <UiButton :disabled="busy" :aria-pressed="kind === 'rent'" variant="secondary" @click="openForm('rent')"><MarketIcon name="send" /> Gửi yêu cầu thuê</UiButton>
            </div>
            <p class="room-booking-note"><MarketIcon name="check-circle" /><span>Chủ trọ sẽ liên hệ và xác nhận yêu cầu của bạn.</span></p>
            <form v-if="kind" class="form-grid" @submit.prevent="submit">
              <h2 ref="requestHeading" tabindex="-1">{{ kind === 'viewing' ? 'Chọn giờ xem phòng' : 'Thông tin thuê dự kiến' }}</h2>
              <p class="help-text">Gửi yêu cầu để chủ trọ liên hệ. Phòng chỉ được ghi nhận cho thuê khi chủ trọ xác nhận nhận phòng.</p>
              <label>{{ kind === 'viewing' ? 'Ngày giờ muốn xem' : 'Ngày giờ muốn vào ở' }} (giờ Việt Nam)
                <input v-model="form.preferred_at" class="ui-input" type="datetime-local" required :disabled="busy" />
              </label>
              <label>Số người dự kiến<input v-model.number="form.people" class="ui-input" type="number" inputmode="numeric" min="1" :max="listing.spots" required :disabled="busy" /></label>
              <label>Họ và tên liên hệ<input v-model="form.contact_name" class="ui-input" autocomplete="name" maxlength="150" required :disabled="busy" /></label>
              <label>Số điện thoại<input v-model="form.contact_phone" class="ui-input" type="tel" autocomplete="tel" maxlength="20" required :disabled="busy" /></label>
              <label>Ghi chú (không bắt buộc)<textarea v-model="form.note" class="ui-input" maxlength="500" rows="3" :disabled="busy" /></label>
              <p v-if="error" class="form-error" role="alert">{{ error }} <RouterLink class="record-link" to="/my-room-requests">Xem yêu cầu của tôi</RouterLink></p>
              <UiButton type="submit" :confirm-state="waveState !== 'idle' ? waveState : busy ? 'loading' : 'idle'">{{ auth.user ? 'Gửi yêu cầu' : 'Đăng nhập để tiếp tục' }}</UiButton>
            </form>
          </section>
          <section class="room-detail-card room-gallery" aria-label="Ảnh phòng" @keydown.left.prevent="selectPhoto(photoIndex - 1)" @keydown.right.prevent="selectPhoto(photoIndex + 1)">
            <div class="room-gallery-stage">
              <button v-if="currentPhoto && !failedPhotos.includes(currentPhoto.src)" class="room-gallery-image-button" type="button" aria-label="Phóng to ảnh phòng" @click="galleryOpen = true">
                <img :key="currentPhoto.src" :src="currentPhoto.src" :alt="listing.title + ' – ảnh ' + (photoIndex + 1)" @error="markPhotoFailed(currentPhoto.src)" />
                <span class="room-gallery-expand"><MarketIcon name="expand" /> Xem ảnh lớn</span>
              </button>
              <div v-else class="room-gallery-placeholder"><MarketIcon name="image" /><span>{{ roomPhotos.length ? 'Không tải được ảnh này' : 'Chưa có ảnh phòng' }}</span></div>
              <span v-if="currentPhoto?.illustration" class="room-gallery-illustration">Ảnh minh họa</span>
              <div v-if="roomPhotos.length > 1" class="room-gallery-navigation">
                <button type="button" aria-label="Ảnh trước" @click="selectPhoto(photoIndex - 1)"><MarketIcon class="gallery-arrow-back" name="chevron-right" /></button>
                <button type="button" aria-label="Ảnh tiếp theo" @click="selectPhoto(photoIndex + 1)"><MarketIcon name="chevron-right" /></button>
              </div>
              <span v-if="roomPhotos.length" class="room-gallery-count" aria-live="polite"><MarketIcon name="image" /> {{ photoIndex + 1 }} / {{ roomPhotos.length }}</span>
            </div>
            <div v-if="roomPhotos.length > 1" class="room-gallery-thumbs" role="group" aria-label="Chọn ảnh phòng">
              <button v-for="(photo, index) in roomPhotos" :key="photo.src" type="button" :aria-label="'Xem ảnh ' + (index + 1)" :aria-pressed="photoIndex === index" @click="selectPhoto(index)">
                <img v-if="!failedPhotos.includes(photo.src)" :src="photo.src" alt="" @error="markPhotoFailed(photo.src)" />
                <MarketIcon v-else name="image" />
              </button>
            </div>
            <UiDialog v-model:open="galleryOpen" class="room-gallery-dialog" :title="'Ảnh phòng' + (listing.room_number ? ' ' + listing.room_number : '')" close-label="Đóng ảnh lớn">
              <div class="room-gallery-full" @keydown.left.stop.prevent="selectPhoto(photoIndex - 1)" @keydown.right.stop.prevent="selectPhoto(photoIndex + 1)">
                <img v-if="currentPhoto && !failedPhotos.includes(currentPhoto.src)" :key="currentPhoto.src" :src="currentPhoto.src" :alt="listing.title + ' – ảnh ' + (photoIndex + 1)" @error="markPhotoFailed(currentPhoto.src)" />
                <p v-else>Không tải được ảnh này.</p>
                <p v-if="currentPhoto?.illustration" class="room-gallery-caption">Ảnh minh họa</p>
                <div class="room-gallery-full-controls">
                  <UiButton v-if="roomPhotos.length > 1" variant="secondary" @click="selectPhoto(photoIndex - 1)"><MarketIcon class="gallery-arrow-back" name="chevron-right" /> Ảnh trước</UiButton>
                  <span aria-live="polite">{{ photoIndex + 1 }} / {{ roomPhotos.length }}</span>
                  <UiButton v-if="roomPhotos.length > 1" variant="secondary" @click="selectPhoto(photoIndex + 1)">Ảnh tiếp <MarketIcon name="chevron-right" /></UiButton>
                </div>
              </div>
            </UiDialog>
          </section>
          <article class="room-detail-card room-detail-info">
            <h2>Thông tin phòng</h2>
            <dl class="room-detail-facts">
              <div v-if="listing.room_number"><MarketIcon name="room" /><div><dt>Số phòng</dt><dd>{{ listing.room_number }}</dd></div></div>
              <div v-if="listing.area_m2"><MarketIcon name="expand" /><div><dt>Diện tích</dt><dd>{{ listing.area_m2 }} m²</dd></div></div>
              <div><MarketIcon name="people" /><div><dt>Sức chứa</dt><dd>{{ listing.capacity }} người</dd></div></div>
              <div><MarketIcon name="check-circle" /><div><dt>Chỗ còn trống</dt><dd>{{ listing.spots }} chỗ</dd></div></div>
            </dl>
            <section class="room-detail-section"><h2>Mô tả phòng</h2><p class="room-description">{{ listing.description || 'Chưa có mô tả chi tiết.' }}</p></section>
            <section class="room-detail-section"><h2>Tiện ích</h2><ul v-if="roomAmenities.length" class="room-detail-amenities"><li v-for="amenity in roomAmenities" :key="amenity"><MarketIcon name="check-circle" />{{ amenity }}</li></ul><p v-else>Chưa cập nhật tiện ích. Bạn có thể trao đổi thêm khi xem phòng.</p></section>
            <section class="room-detail-section"><h2>Phí dịch vụ</h2><div class="room-fee-note"><MarketIcon name="wallet" /><p>{{ listing.fee_notes || 'Trao đổi với chủ trọ khi xem phòng.' }}</p></div></section>
          </article>
        </div>
      </template>
    </template>
  </main>
</template>

<style scoped src="./room-marketplace.css" />
