<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import * as L from 'leaflet'
import 'leaflet/dist/leaflet.css'
import { formatMoney } from '@/lib/format'
import type { MapPoint, MapRoom } from '@/types/marketplace'

const props = defineProps<{
  mode: 'preview' | 'results' | 'picker'
  rooms?: MapRoom[]
  point?: MapPoint | null
}>()
const emit = defineEmits<{ pick: [point: MapPoint] }>()
const router = useRouter()
const canvas = ref<HTMLDivElement | null>(null)
const tilesUnavailable = ref(false)
const initialCenter: L.LatLngTuple = [16.4637, 107.5909]
const maxZoom = 19
let map: L.Map | undefined
let markers: L.LayerGroup | undefined
let observer: ResizeObserver | undefined
let viewportKey = ''

function pick(point: L.LatLng) {
  // Leaflet permits panning into copies of the world on either side of ±180°.
  const wrapped = point.wrap()
  emit('pick', { latitude: Math.max(-85, Math.min(85, wrapped.lat)), longitude: wrapped.lng })
}

function pickCenter() {
  if (map) pick(map.getCenter())
}

function openRoom(room: MapRoom, book = false) {
  const route = { name: 'public-room', params: { id: room.id }, query: book ? { request: 'viewing' } : undefined }
  const link = document.createElement('a')
  link.href = router.resolve(route).href
  link.textContent = book ? 'Đặt lịch xem' : 'Xem chi tiết'
  link.addEventListener('click', event => {
    if (event.button || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return
    event.preventDefault()
    void router.push(route)
  })
  return link
}

function popup(rooms: MapRoom[]) {
  const content = document.createElement('div')
  content.className = 'room-map-popup'
  for (const room of rooms) {
    const card = document.createElement('article')
    if (room.has_photo) {
      const photo = document.createElement('img')
      photo.src = `/api/marketplace/listings/${room.id}/photo`
      photo.alt = ''
      photo.loading = 'lazy'
      photo.decoding = 'async'
      photo.width = 220
      photo.height = 104
      card.append(photo)
    }
    const title = document.createElement('h3')
    title.textContent = room.title
    const details = document.createElement('p')
    details.textContent = `${room.area} · Còn ${room.spots} chỗ`
    const price = document.createElement('strong')
    price.textContent = room.monthly_rent === null ? 'Liên hệ chủ trọ' : formatMoney(room.monthly_rent) + ' / tháng'
    const actions = document.createElement('div')
    actions.className = 'room-map-popup-links'
    actions.append(openRoom(room), openRoom(room, true))
    card.append(title, details, price)
    if (room.location_precision === 'approximate') {
      const precision = document.createElement('small')
      precision.textContent = 'Vị trí gần đúng'
      card.append(precision)
    }
    card.append(actions)
    content.append(card)
  }
  return content
}

function pinIcon(count = 1) {
  const size = count > 1 ? 35 : 22
  return L.divIcon({
    className: count > 1 ? 'room-map-pin room-map-pin--cluster' : 'room-map-pin',
    html: count > 1 ? String(count) : '',
    iconSize: [size, size],
  })
}

function pointOf(room: MapPoint): L.LatLngTuple {
  return [room.latitude, room.longitude]
}

function renderMarkers() {
  if (!map || !markers) return
  const currentMap = map
  markers.clearLayers()
  if (props.mode === 'picker') {
    if (props.point) L.marker(pointOf(props.point), { icon: pinIcon(), interactive: false, keyboard: false }).addTo(markers)
    return
  }

  const size = props.mode === 'preview' ? 42 : 54
  const groups: { anchor: L.Point; rooms: MapRoom[] }[] = []
  for (const room of props.rooms ?? []) {
    const point = currentMap.project(pointOf(room))
    const nearby = groups.find(group => group.anchor.distanceTo(point) <= size)
    if (nearby) nearby.rooms.push(room)
    else groups.push({ anchor: point, rooms: [room] })
  }
  for (const { rooms: group } of groups) {
    const first = group[0]!
    const bounds = L.latLngBounds(group.map(pointOf))
    const label = group.length === 1 ? first.title : `${group.length} phòng trọ`
    const interactive = props.mode === 'results'
    const marker = L.marker(bounds.getCenter(), {
      icon: pinIcon(group.length), interactive, keyboard: interactive, title: label, alt: label,
    }).addTo(markers)
    if (!interactive) continue
    marker.getElement()?.setAttribute('aria-label', label)
    if (group.length > 1 && !bounds.getSouthWest().equals(bounds.getNorthEast()) && currentMap.getZoom() < maxZoom) {
      marker.on('click', () => {
        const zoom = Math.max(currentMap.getZoom() + 1, currentMap.getBoundsZoom(bounds, false, L.point(32, 32)))
        currentMap.setView(bounds.getCenter(), Math.min(maxZoom, zoom))
      })
    } else {
      marker.bindPopup(() => popup(group), { maxWidth: 250, maxHeight: 300 })
    }
  }
}

function fitRooms() {
  if (!map) return
  const rooms = props.rooms ?? []
  const key = rooms.map(room => [room.id, room.latitude, room.longitude].join(',')).join('|')
  if (key === viewportKey) return
  viewportKey = key
  if (rooms.length) {
    map.fitBounds(L.latLngBounds(rooms.map(pointOf)), { maxZoom: props.mode === 'preview' ? 13 : 15, padding: [24, 24] })
  } else {
    map.setView(initialCenter, 12)
  }
}

onMounted(() => {
  if (!canvas.value) return
  const preview = props.mode === 'preview'
  map = L.map(canvas.value, {
    center: props.point ? pointOf(props.point) : initialCenter,
    zoom: props.point ? 16 : 12,
    maxZoom,
    zoomControl: !preview,
    dragging: !preview,
    touchZoom: !preview,
    doubleClickZoom: !preview,
    boxZoom: !preview,
    keyboard: !preview,
    scrollWheelZoom: false,
    attributionControl: true,
  })
  map.attributionControl.setPrefix(false)
  const tiles = L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
    attribution: '© <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a>',
    maxZoom,
    referrerPolicy: 'origin',
  }).addTo(map)
  tiles.on('tileerror', () => { tilesUnavailable.value = true })
  tiles.on('tileload', () => { tilesUnavailable.value = false })
  markers = L.layerGroup().addTo(map)
  if (props.mode === 'picker') map.on('click', event => pick(event.latlng))
  else {
    map.on('zoomend', renderMarkers)
    fitRooms()
  }
  renderMarkers()
  observer = new ResizeObserver(() => map?.invalidateSize({ pan: false }))
  observer.observe(canvas.value)
})

watch(() => props.rooms, () => { fitRooms(); renderMarkers() })
watch(() => props.point, point => {
  if (map && point && !map.getBounds().contains(pointOf(point))) map.setView(pointOf(point), 16)
  renderMarkers()
})
onBeforeUnmount(() => { observer?.disconnect(); map?.remove() })
</script>

<template>
  <div class="room-map">
    <div ref="canvas" class="room-map-canvas" :aria-label="mode === 'picker' ? 'Bản đồ chọn vị trí phòng' : 'Bản đồ phòng trọ'" />
    <button v-if="mode === 'picker'" type="button" class="room-map-set-center" @click="pickCenter">Đặt ghim tại tâm bản đồ</button>
    <p v-if="tilesUnavailable && mode !== 'preview'" class="room-map-status" role="status">Chưa tải được nền bản đồ.</p>
  </div>
</template>

<style>
.room-map { position: relative; isolation: isolate; height: 100%; min-width: 0; }
.room-map-canvas { width: 100%; height: 100%; background: #edf2f8; }
.room-map-pin {
  display: grid; place-items: center; box-sizing: border-box;
  border: 2px solid #fff; border-radius: 50%;
  background: #2454d7; color: #fff; box-shadow: 0 2px 7px #12346c66;
  font-weight: 700; font-size: 12px;
}
.room-map-pin:focus-visible { outline: 3px solid #152135; outline-offset: 2px; }
.room-map-pin:not(.room-map-pin--cluster)::before { content: ''; width: 6px; height: 6px; border-radius: 50%; background: #fff; }
.room-map-popup { display: grid; gap: .75rem; }
.room-map-popup article + article { border-top: 1px solid #dbe3ee; padding-top: .65rem; }
.room-map-popup img { max-width: 100%; object-fit: cover; border-radius: 6px; }
.room-map-popup h3 { margin: .35rem 0; font-size: .95rem; line-height: 1.3; }
.room-map-popup small { display: block; margin-top: 3px; }
.room-map-popup article p { margin: .35rem 0; }
.room-map-popup-links { display: flex; gap: .65rem; flex-wrap: wrap; margin-top: .45rem; }
.room-map-set-center, .room-map-status {
  position: absolute; z-index: 600; inset: 8px 8px auto auto; margin: 0; padding: .4rem .6rem;
  border: 1px solid #dbe3ee; border-radius: 6px; background: #fff; color: #172943; font-size: .8rem;
}
.room-map-set-center { cursor: pointer; inset: auto auto 24px 8px; }
</style>
