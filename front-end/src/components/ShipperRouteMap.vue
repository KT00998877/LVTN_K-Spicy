<script setup lang="ts">
/**
 * ShipperRouteMap — Hiển thị bản đồ chỉ đường cho shipper.
 *
 * Vẽ:
 *  - Marker nhà hàng (điểm xuất phát) — bắt buộc hiển thị để shipper biết mình đang ở đâu
 *  - Marker khách (điểm đích)
 *  - Polyline đường đi (giải mã từ Google encoded polyline của OSRM)
 *  - Fit bounds tự động để thấy cả 2 điểm
 */
import { onMounted, onBeforeUnmount, ref, watch } from 'vue'
import L from 'leaflet'
import 'leaflet/dist/leaflet.css'
import { decodePolyline } from '@/utils/geocoding'
import type { DeliveryRoute } from '@/api/staff'

/**
 * Vị trí live của shipper (Phase 2) — dùng để vẽ marker động.
 */
interface ShipperMarker {
    latitude: number
    longitude: number
    shipper_name?: string | null
    is_fresh?: boolean
}

const props = defineProps<{
    routeData: DeliveryRoute | null
    /** Phase 2 — vị trí live của shipper (null nếu chưa có). */
    shipperLocation?: ShipperMarker | null
}>()

const container = ref<HTMLElement>()
let map: L.Map | undefined
let restaurantMarker: L.Marker | undefined
let customerMarker: L.Marker | undefined
let shipperMarker: L.Marker | undefined
let routeLine: L.Polyline | undefined
let followingShipper = true
let movingCamera = false

const restaurantIcon = L.divIcon({
    className: 'route-pin restaurant',
    html: '<span aria-hidden="true">🍜</span>',
    iconSize: [34, 40], iconAnchor: [17, 40],
})
const customerIcon = L.divIcon({
    className: 'route-pin customer',
    html: '<span aria-hidden="true">📍</span>',
    iconSize: [30, 36], iconAnchor: [15, 36],
})
const shipperIcon = L.divIcon({
    className: 'route-pin shipper',
    html: `<svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
        <circle cx="5" cy="18.5" r="2.2"/><circle cx="19" cy="18.5" r="2.2"/>
        <path d="M3 15.7 4.5 13.2H8.6l1.8 4.3H15l2.7-6.5 1.4 5.3"/>
        <circle cx="11" cy="5.2" r="2.2" fill="currentColor" stroke="none"/>
        <path d="m13.3 15.8-.9-2.1-3.2-1 1.7-4.2 3.4 2h4.5" stroke-width="2.2"/>
    </svg>`,
    iconSize: [44, 44], iconAnchor: [22, 22],
})

function clear() {
    restaurantMarker?.remove(); customerMarker?.remove(); routeLine?.remove()
    restaurantMarker = customerMarker = routeLine = undefined
}

function tooltipText(label: string) {
    const element = document.createElement('span')
    element.textContent = label
    return element
}

function moveCamera(move: (map: L.Map) => void) {
    if (!map) return
    movingCamera = true
    try { move(map) }
    finally { movingCamera = false }
}

function fitRoute() {
    const bounds = L.latLngBounds([])
    if (routeLine) bounds.extend(routeLine.getBounds())
    if (restaurantMarker) bounds.extend(restaurantMarker.getLatLng())
    if (customerMarker) bounds.extend(customerMarker.getLatLng())
    if (shipperMarker) bounds.extend(shipperMarker.getLatLng())
    if (bounds.isValid()) {
        moveCamera(map => map.fitBounds(bounds, { padding: [36, 36], maxZoom: 16, animate: false }))
    }
}

function centerOnShipper() {
    const position = shipperMarker?.getLatLng()
    if (!position) return
    followingShipper = true
    moveCamera(map => map.panTo(position, { animate: false }))
}

/** Vẽ/cập nhật marker shipper — cập nhật tọa độ nếu đã có. */
function drawShipper() {
    if (!map) return
    const loc = props.shipperLocation
    if (!loc) {
        shipperMarker?.remove()
        shipperMarker = undefined
        return
    }
    const position = L.latLng(loc.latitude, loc.longitude)
    const previous = shipperMarker?.getLatLng()
    const name = loc.shipper_name ? `Tài xế · ${loc.shipper_name}` : 'Vị trí tài xế'
    const label = loc.is_fresh === false ? `${name} · Vị trí ghi nhận gần nhất` : name
    if (shipperMarker) {
        shipperMarker.setLatLng(position).setTooltipContent(tooltipText(label))
    } else {
        shipperMarker = L.marker(position, { icon: shipperIcon, zIndexOffset: 500 }).addTo(map)
            .bindTooltip(tooltipText(label), { direction: 'top' })
    }
    const marker = shipperMarker.getElement()
    marker?.setAttribute('aria-label', label)
    marker?.classList.toggle('stale', loc.is_fresh === false)

    if (!followingShipper) return
    if (!previous) fitRoute()
    else if (!previous.equals(position)) centerOnShipper()
}

function draw(data: DeliveryRoute | null) {
    if (!map) return
    clear()
    if (!data) return
    const r = data.restaurant, c = data.customer

    restaurantMarker = L.marker([r.latitude, r.longitude], { icon: restaurantIcon, title: r.name }).addTo(map)
        .bindTooltip(tooltipText(`Quán · ${r.name}`), { direction: 'top' })
    customerMarker = L.marker([c.latitude, c.longitude], { icon: customerIcon, title: 'Vị trí khách' }).addTo(map)
        .bindTooltip(tooltipText(c.name ? `Điểm giao · ${c.name}` : 'Điểm giao'), { direction: 'top' })

    if (data.route.polyline) {
        const pts = decodePolyline(data.route.polyline)
        if (pts.length > 1) {
            routeLine = L.polyline(pts, {
                color: '#d71920', weight: 5, opacity: 0.85, lineJoin: 'round',
            }).addTo(map)
        }
    }

    // Nếu fallback Haversine (không có polyline) → vẽ đường thẳng đứt nối để modal không trống.
    if (!routeLine) {
        routeLine = L.polyline(
            [[r.latitude, r.longitude], [c.latitude, c.longitude]],
            { color: '#d71920', weight: 4, opacity: 0.55, dashArray: '8 8' },
        ).addTo(map)
    }

    if (followingShipper) fitRoute()
}

onMounted(() => {
    if (!container.value) return
    map = L.map(container.value).setView([10.0308, 105.7689], 14)
    map.on('movestart', () => { if (!movingCamera) followingShipper = false })
    map.on('dragstart', () => { followingShipper = false })
    L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
        attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OSM</a>',
        maxZoom: 19,
    }).addTo(map)
    draw(props.routeData)
    drawShipper()
})
watch(() => props.routeData, draw)
// Phase 2 — vị trí shipper thay đổi → cập nhật marker (không vẽ lại cả map).
watch(() => props.shipperLocation, () => drawShipper(), { deep: true })
onBeforeUnmount(() => { clear(); shipperMarker?.remove(); map?.remove() })
</script>

<template>
    <div class="shipper-route-map">
        <div ref="container" class="map" role="region" aria-label="Bản đồ giao hàng"></div>
        <div v-if="routeData || shipperLocation" class="map-toolbar">
            <div class="legend">
                <template v-if="routeData">
                    <span><span class="dot restaurant" aria-hidden="true">🍜</span> Quán</span>
                    <span><span class="dot customer" aria-hidden="true">📍</span> Điểm giao</span>
                    <span><span class="line" aria-hidden="true"></span> {{ routeData.route.polyline ? 'Tuyến đường' : 'Đường nối ước tính' }}</span>
                </template>
                <span v-if="shipperLocation" class="driver-legend">
                    <span class="driver-dot" :class="{ stale: shipperLocation.is_fresh === false }" aria-hidden="true"></span>
                    Tài xế
                </span>
            </div>
            <button v-if="shipperLocation" type="button" class="recenter" @click="centerOnShipper">
                Về vị trí tài xế
            </button>
        </div>
    </div>
</template>

<style scoped>
.shipper-route-map { display: grid; gap: 8px; }
.map { height: clamp(230px, 44dvh, 400px); border-radius: 12px; z-index: 0; border: 1px solid var(--color-gray-200, #eee); }
.map-toolbar { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 8px 12px; }
.legend {
    display: flex; align-items: center; gap: 14px; font-size: 12px;
    color: var(--color-gray-600, #555); flex-wrap: wrap;
}
.legend .dot { font-size: 18px; }
.legend .line {
    display: inline-block; width: 24px; height: 3px; background: #d71920;
    border-radius: 2px;
}
.legend > span, .driver-legend { display: inline-flex; align-items: center; gap: 5px; }
.driver-dot { width: 11px; height: 11px; border-radius: 50%; background: var(--color-brand-ink, #861923); }
.recenter {
    min-height: 44px; padding: 6px 12px; border: 1px solid currentColor; border-radius: 8px;
    background: var(--color-surface, #fff); color: var(--color-brand-ink, #861923);
    font: inherit; font-weight: 700; cursor: pointer;
}
.recenter:hover { background: #fff3ef; }
.recenter:focus-visible, .map:focus-visible { outline: 2px solid var(--color-brand-ink, #861923); outline-offset: 2px; }
:deep(.route-pin) { font-size: 22px; background: none; border: 0; }
:deep(.route-pin.restaurant) { filter: drop-shadow(0 1px 2px rgba(0,0,0,.2)); }
:deep(.route-pin.shipper) {
    display: grid; place-items: center; box-sizing: border-box;
    background: var(--color-brand-ink, #861923); color: white; border: 3px solid white;
    border-radius: 50%; box-shadow: 0 2px 5px rgba(0, 0, 0, .35);
}
:deep(.route-pin.shipper svg) { width: 29px; height: 29px; }
:deep(.route-pin.shipper.stale), .driver-dot.stale { background: #625550; }
</style>
