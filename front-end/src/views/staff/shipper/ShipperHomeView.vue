<script setup lang="ts">
import { useStaffLiveRefresh } from '@/composables/useStaffLiveRefresh'
import { useNotificationOrderTarget } from '@/composables/useNotificationOrderTarget'
/**
 * ShipperHomeView — Trang chính cho nhân viên giao hàng.
 *
 * Luồng giao:
 *   1. Đã lấy món — bấm "Đã lấy món" khi nhận hàng từ bếp
 *   2. Đã tới điểm giao — (chỉ ONLINE) bấm khi đến nơi giao
 *   3. Đã giao xong (chờ khách xác nhận) — bấm khi hoàn tất giao/COD thu tiền
 *      → status = DELIVERED (chờ khách bấm "Tôi đã nhận hàng" để tích điểm)
 *
 * Chỉ đường:
 *   - Đơn ONLINE có nút dẫn đường xe máy bằng Google Maps.
 *   - Bản đồ OSRM trong modal chỉ dùng để xem tuyến ô tô tham khảo.
 *
 * Thanh toán:
 *   - COD: hóa đơn UNPAID → shipper thu tiền khi giao → tự động ghi nhận PAID ở bước 3
 *   - PREPAID: đơn đã thanh toán trước, shipper chỉ xác nhận đã giao
 *
 * Không dùng icon — chỉ text + badge màu.
 */

import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import { storeToRefs } from 'pinia'
import { useDeliveriesStore } from '@/stores/onlineOrders'
import { useStaffStore } from '@/stores/staff'
import { useShipperLocationStore } from '@/stores/shipperLocation'
import { formatVND, formatTime, formatDateTime, useToast } from '@/composables/useStaffUtils'
import { onlineOrders as deliveriesApi, deliveries as deliveriesDeliveryApi, type DeliveryRoute, type DeliveryOrder, type NearbyJob } from '@/api/staff'
// Sử dụng `deliveriesDeliveryApi.route()` vì endpoint nằm trong nhóm deliveries.
// `onlineOrders` là nhóm cho manager/cashier; `deliveries` là nhóm cho shipper.
import ShipperRouteMap from '@/components/ShipperRouteMap.vue'

const deliveriesStore = useDeliveriesStore()
const staffStore = useStaffStore()
const locationStore = useShipperLocationStore()
const { session } = storeToRefs(staffStore)
const { hasFix, watching, lastError: locationError, permissionDenied, lastSentAt } = storeToRefs(locationStore)

const toast = useToast()
const tab = ref<'nearby' | 'assigned' | 'active' | 'awaiting' | 'failed' | 'recent'>('active')
const expandedOrderId = ref<number | null>(null)
const issueOrder = ref<{ id: number; code: string } | null>(null)
const issueChoice = ref('')
const issueReason = ref('')
const issueReasons = [
    'Không liên lạc được với khách hàng.',
    'Khách hàng cung cấp sai địa chỉ giao.',
    'Khách hàng không có mặt tại điểm giao.',
    'Khách hàng từ chối nhận đơn.',
    'Không thể tiếp cận địa điểm giao.',
    'Phương tiện gặp sự cố trên đường giao.',
]

/** Đơn ONLINE đang chờ shipper nhận (Phase 2) — xếp theo khoảng cách. */
const nearbyJobs = ref<NearbyJob[]>([])
const nearbyLoading = ref(false)
const nearbyLoaded = ref(false)
const nearbyError = ref(false)
const acceptingId = ref<number | null>(null)

/** Modal chỉ đường — mở sau khi bấm "Đã lấy món từ bếp". */
const routeOrder = ref<DeliveryOrder | null>(null)
const routeData = ref<DeliveryRoute | null>(null)
const routeLoading = ref(false)
const routeError = ref('')

const { list, loading, busyId, error } = storeToRefs(deliveriesStore)

const active = computed(() => list.value.filter(o => o.status === 'DELIVERING'))
const awaiting = computed(() => list.value.filter(o => o.status === 'DELIVERED'))
const recent = computed(() => list.value.filter(o => o.status === 'COMPLETED'))
const failed = computed(() => list.value.filter(o => o.status === 'CANCELLED' && o.delivery_issue_status === 'FAILED'))

const assigned = computed(() => list.value.filter(order => (order.order_type === 'TAKEAWAY' || order.shipper_accepted_at) && ['CONFIRMED', 'PREPARING', 'READY', 'READY_NOTIFY_SHIPPER'].includes(order.status)))
const route = useNotificationOrderTarget(() => list.value, order => {
    expandedOrderId.value = order.id
    if (['CONFIRMED', 'PREPARING', 'READY', 'READY_NOTIFY_SHIPPER'].includes(order.status)) tab.value = order.order_type === 'TAKEAWAY' || order.shipper_accepted_at ? 'assigned' : 'nearby'
    else if (order.status === 'DELIVERING') tab.value = 'active'
    else if (order.status === 'DELIVERED') tab.value = 'awaiting'
    else if (order.delivery_issue_status === 'FAILED') tab.value = 'failed'
    else tab.value = 'recent'
})
watch(() => route.query.order_id, id => {
    const orderId = Number(id)
    if (orderId) expandedOrderId.value = orderId
}, { immediate: true })

function nextStep(order: DeliveryOrder): string {
    if (order.delivery_issue_status === 'OPEN') return 'Chờ quản lý xử lý sự cố'
    if (order.delivery_issue_status === 'FAILED') return order.picked_up_at && !order.delivery_returned_at ? 'Cần trả hàng về quán' : 'Đã kết thúc giao hàng'
    if (order.status === 'READY_NOTIFY_SHIPPER') return order.shipper_arrived_restaurant_at ? 'Chờ bàn giao món' : 'Đến nhà hàng lấy món'
    if (order.status === 'DELIVERING') return !order.picked_up_at ? 'Xác nhận đã lấy món' : order.order_type === 'ONLINE' && !order.arrived_at ? 'Di chuyển đến điểm giao' : 'Giao món cho khách'
    if (order.status === 'DELIVERED') return 'Chờ khách xác nhận'
    return 'Đã hoàn tất'
}

async function refresh() {
    if (busyId.value !== null) return
    await deliveriesStore.fetch()
}

async function handlePickup(id: number) {
    const ok = await deliveriesStore.pickup(id)
    if (ok) {
        expandedOrderId.value = id
        toast.success('Đã xác nhận lấy món từ bếp.')
        // Sau khi lấy món, shipper chọn dẫn đường xe máy từ thẻ đơn.
        const order = list.value.find(o => o.id === id)
        if (order && order.order_type === 'ONLINE' && order.delivery_latitude != null && order.delivery_longitude != null) {
            toast.success('Bấm “Dẫn đường ” trên đơn để mở Google Maps.')
        }
    } else if (error.value) {
        toast.error(error.value)
    }
}

/**
 * Mở modal chỉ đường + load route từ backend (OSRM).
 * - Backend route: /api/staff/deliveries/{id}/route (đã cache 24h).
 * - Polyline sẽ được giải mã trong ShipperRouteMap để vẽ lên Leaflet.
 */
async function openRouteModal(order: DeliveryOrder) {
    routeOrder.value = order
    routeData.value = null
    routeError.value = ''
    routeLoading.value = true
    try {
        console.info('[route] requesting route for order', order.id)
        routeData.value = await deliveriesDeliveryApi.route(order.id)
        console.info('[route] success:', routeData.value)
    } catch (e) {
        const err = e as { response?: { status?: number; data?: { message?: string } }; message?: string }
        console.error('[route API] failed:', err.response?.status, err.response?.data, err.message)
        // Fallback: vẽ modal với đường thẳng nối — dùng dữ liệu đơn đã có.
        if (order.delivery_latitude != null && order.delivery_longitude != null) {
            routeData.value = {
                restaurant: {
                    name: 'Mì Cay Đại học Cần Thơ',
                    address: 'Đại học Cần Thơ, Khu II, đường 3/2, phường Ninh Kiều, TP. Cần Thơ',
                    latitude: 10.0308, longitude: 105.7689,
                },
                customer: {
                    name: order.recipient_name ?? null,
                    phone: order.recipient_phone ?? null,
                    address: order.delivery_address ?? null,
                    latitude: Number(order.delivery_latitude),
                    longitude: Number(order.delivery_longitude),
                    note: order.note ?? null,
                },
                route: {
                    distance_km: 0, duration_min: 0, polyline: null, steps: [], source: 'haversine_fallback',
                },
            }
            routeError.value = 'Không tính được đường đi. Hiển thị đường thẳng nối 2 điểm — bạn có thể bấm "Mở Google Maps" để dẫn đường thực tế.'
            return
        }
        routeError.value = err.response?.data?.message
            ?? (err.response?.status === 401 ? 'Phiên đăng nhập đã hết hạn. Vui lòng đăng nhập lại.'
            : err.response?.status === 403 ? 'Bạn không có quyền xem đường đi của đơn này.'
            : err.response?.status === 422 ? 'Đơn này không có toạ độ giao hàng.'
            : 'Không tải được chỉ đường. Bạn vẫn có thể dùng Google Maps.')
    } finally {
        routeLoading.value = false
    }
}
function closeRouteModal() {
    routeOrder.value = null
    routeData.value = null
    routeError.value = ''
}

function googleMapsUrl(lat: number, lng: number): string {
    return `https://www.google.com/maps/dir/?api=1&destination=${lat},${lng}&travelmode=two-wheeler&dir_action=navigate`
}
function distanceText(meters: number): string {
    return meters >= 1000 ? `${(meters / 1000).toFixed(2)} km` : `${Math.round(meters)} m`
}
function durationText(seconds: number): string {
    if (seconds < 60) return `${Math.round(seconds)} giây`
    const m = Math.round(seconds / 60)
    return m < 60 ? `${m} phút` : `${Math.floor(m / 60)}h ${m % 60}p`
}

async function handleArrived(id: number) {
    const ok = await deliveriesStore.arrived(id)
    if (ok) {
        expandedOrderId.value = id
        toast.success('Đã xác nhận đã tới điểm giao.')
    }
    else if (error.value) toast.error(error.value)
}

async function handleComplete(id: number, paymentMethod: string) {
    const ok = await deliveriesStore.complete(id)
    if (ok) {
        tab.value = 'awaiting'
        expandedOrderId.value = id
        if (paymentMethod === 'COD') {
            toast.success('Đã thu COD và xác nhận giao xong. Đang chờ khách xác nhận đã nhận.')
        } else {
            toast.success('Đã giao xong. Đang chờ khách xác nhận đã nhận.')
        }
    } else if (error.value) toast.error(error.value)
}

function openIssue(id: number, code: string) {
    issueOrder.value = { id, code }
    issueChoice.value = ''
    issueReason.value = ''
}

async function submitIssue() {
    if (!issueOrder.value) return
    const reason = issueChoice.value === 'other' ? issueReason.value.trim() : issueChoice.value
    if (!reason) {
        toast.warning(issueChoice.value === 'other' ? 'Vui lòng mô tả lý do khác.' : 'Vui lòng chọn lý do sự cố.')
        return
    }
    const ok = await deliveriesStore.reportIssue(issueOrder.value.id, reason)
    if (ok) {
        toast.success('Đã báo cáo sự cố. Đơn tạm dừng giao và đang chờ quản lý xử lý.')
        issueOrder.value = null
    } else if (error.value) {
        toast.error(error.value)
    }
}

async function handleReturn(id: number) {
    const ok = await deliveriesStore.confirmReturn(id)
    if (ok) toast.success('Đã ghi nhận bạn bàn giao hàng về nhà hàng. Quản lý sẽ đối soát hàng và tiền.')
    else if (error.value) toast.error(error.value)
}

function pillFor(status: string): { label: string; cls: string } {
    switch (status) {
        case 'CONFIRMED': return { label: 'Chờ chế biến', cls: 'pill pill-amber' }
        case 'PREPARING': return { label: 'Đang chế biến', cls: 'pill pill-orange' }
        case 'READY': return { label: 'Món đã xong', cls: 'pill pill-cyan' }
        case 'READY_NOTIFY_SHIPPER': return { label: 'Vui lòng đến lấy hàng', cls: 'pill pill-cyan' }
        case 'DELIVERING': return { label: 'Đang giao', cls: 'pill pill-blue' }
        case 'DELIVERED':  return { label: 'Chờ khách xác nhận', cls: 'pill pill-cyan' }
        case 'COMPLETED':  return { label: 'Đã hoàn tất', cls: 'pill pill-green' }
        case 'CANCELLED':  return { label: 'Đã hủy', cls: 'pill pill-red' }
        default:           return { label: status, cls: 'pill pill-gray' }
    }
}

function typeLabel(t: string | undefined): string {
    return t === 'TAKEAWAY' ? 'MANG ĐI' : 'GIAO TẬN NƠI'
}
function typeBadgeCls(t: string | undefined): string {
    return t === 'TAKEAWAY' ? 'pill pill-amber' : 'pill pill-blue'
}
function paymentMethodLabel(m: string | undefined): string {
    return m === 'COD' ? 'COD - Thu tiền khi giao' : 'Đã thanh toán trước'
}

onMounted(() => {
    void refresh()

    // Phase 2 — Theo dõi vị trí định kỳ để hệ thống gán đơn gần nhất.
    locationStore.watchPosition()
    void loadNearbyJobs()
})

onUnmounted(() => {
    locationStore.stopWatching()
})

/**
 * Dừng theo dõi GPS khi tab ẩn để tiết kiệm pin; bật lại khi quay vào.
 */
function onVisibilityChange() {
    if (document.hidden) {
        locationStore.stopWatching()
    } else {
        locationStore.watchPosition()
        void loadNearbyJobs()
    }
}

document.addEventListener('visibilitychange', onVisibilityChange)

onUnmounted(() => {
    document.removeEventListener('visibilitychange', onVisibilityChange)
})

/** Tải danh sách đơn đang chờ shipper nhận, xếp theo khoảng cách. */
async function loadNearbyJobs() {
    if (!nearbyLoaded.value) nearbyLoading.value = true
    try {
        const jobs = await deliveriesDeliveryApi.nearbyJobs()
        if (JSON.stringify(jobs) !== JSON.stringify(nearbyJobs.value)) nearbyJobs.value = jobs
        nearbyError.value = false
    } catch {
        // Giữ danh sách hiện tại nếu lần cập nhật nền mất kết nối.
        nearbyError.value = true
    } finally {
        nearbyLoaded.value = true
        nearbyLoading.value = false
    }
}

/** Shipper bấm "Nhận đơn" — chỉ 1 shipper nhận được đơn đó. */
async function handleAccept(job: NearbyJob) {
    if (acceptingId.value !== null) return
    acceptingId.value = job.id
    try {
        await deliveriesDeliveryApi.accept(job.id)
        toast.success(`Đã nhận đơn ${job.code}.`)
        await loadNearbyJobs()
        await refresh()
        tab.value = 'assigned'
        expandedOrderId.value = job.id
    } catch (e) {
        const err = e as { response?: { status?: number; data?: { message?: string } } }
        toast.error(err.response?.data?.message ?? 'Đơn này đã có shipper khác nhận.')
        await loadNearbyJobs()
    } finally {
        acceptingId.value = null
    }
}

async function handleArrivedRestaurant(id: number) {
    const updated = await deliveriesStore.arrivedRestaurant(id)
    if (updated) toast.success('Đã xác nhận đến nhà hàng. Vui lòng chờ bàn giao món.')
    else if (error.value) toast.error(error.value)
}

useStaffLiveRefresh(async () => {
    await deliveriesStore.fetch(true)
    if (tab.value === 'nearby') await loadNearbyJobs()
}, () => !loading.value && busyId.value === null && acceptingId.value === null)
</script>

<template>
    <section class="shipper-home">
        <header class="page-head">
            <div>
                <span class="eyebrow">K-SPICY · GIAO HÀNG</span>
                <h1>Đơn của {{ session?.name }}</h1>
                <p class="subtitle">Chọn đơn cần xử lý, sau đó xác nhận đúng bước giao.</p>
            </div>
        </header>

        <div class="workload" aria-label="Tổng quan đơn cần xử lý">
            <span><strong>{{ active.length }}</strong> đang giao</span>
            <span><strong>{{ active.filter(o => o.delivery_issue_status === 'OPEN').length }}</strong> chờ xử lý sự cố</span>
            <span><strong>{{ failed.filter(o => o.picked_up_at && !o.delivery_returned_at).length }}</strong> cần trả hàng</span>
        </div>

        <!-- Phase 2 — Trạng thái chia sẻ vị trí -->
        <div class="location-bar">
            <div class="location-status">
                <span class="dot" :class="{ on: hasFix }" aria-hidden="true" />
                <span v-if="permissionDenied" class="location-text location-text--warn">
                    Trình duyệt đang chặn vị trí. Bật quyền để nhận đơn gần nhất.
                </span>
                <span v-else-if="locationError" class="location-text location-text--warn">{{ locationError }}</span>
                <span v-else-if="hasFix" class="location-text">
                    Đang chia sẻ vị trí{{ lastSentAt ? ` — cập nhật ${formatTime(lastSentAt)}` : '' }}
                </span>
                <span v-else class="location-text">Đang lấy vị trí…</span>
            </div>
            <button class="btn-ghost" type="button" :disabled="locationStore.sending" @click="locationStore.requestOnce()">
                {{ locationStore.sending ? 'Đang gửi…' : 'Cập nhật vị trí' }}
            </button>
        </div>

        <nav class="tabs" aria-label="Lọc trạng thái đơn">
            <button type="button" :class="{ active: tab === 'nearby' }" :aria-pressed="tab === 'nearby'" @click="tab = 'nearby'; expandedOrderId = null; void loadNearbyJobs()">
                Được phân công ({{ nearbyJobs.length }})
            </button>
            <button type="button" :class="{ active: tab === 'assigned' }" :aria-pressed="tab === 'assigned'" @click="tab = 'assigned'; expandedOrderId = null">
                Đơn đã nhận ({{ assigned.length }})
            </button>
            <button type="button" :class="{ active: tab === 'active' }" :aria-pressed="tab === 'active'" @click="tab = 'active'; expandedOrderId = null">
                Đang giao ({{ active.length }})
            </button>
            <button type="button" :class="{ active: tab === 'awaiting' }" :aria-pressed="tab === 'awaiting'" @click="tab = 'awaiting'; expandedOrderId = null">
                Chờ khách xác nhận ({{ awaiting.length }})
            </button>
            <button type="button" :class="{ active: tab === 'failed' }" :aria-pressed="tab === 'failed'" @click="tab = 'failed'; expandedOrderId = null">
                Giao thất bại ({{ failed.length }})
            </button>
            <button type="button" :class="{ active: tab === 'recent' }" :aria-pressed="tab === 'recent'" @click="tab = 'recent'; expandedOrderId = null">
                Đã hoàn tất ({{ recent.length }})
            </button>
        </nav>

        <p v-if="error" class="alert error" role="alert">{{ error }}</p>
        <p v-if="loading && !list.length" class="empty">Đang tải đơn giao hàng…</p>

        <!-- Phase 2 — Danh sách đơn đang chờ shipper nhận, xếp theo khoảng cách -->
        <div v-if="tab === 'nearby'">
            <p v-if="nearbyError && nearbyJobs.length" class="sync-note" role="status">Đang hiển thị danh sách đã tải trước đó. <button type="button" @click="loadNearbyJobs">Tải lại</button></p>
            <p v-if="nearbyLoading" class="empty">Đang tải đơn được phân công…</p>
            <p v-else-if="nearbyError && !nearbyJobs.length" class="alert error" role="alert">Chưa tải được đơn được phân công. <button type="button" @click="loadNearbyJobs">Thử lại</button></p>
            <div v-else-if="!nearbyJobs.length" class="empty">
                <p>Chưa có đơn nào được phân công đang chờ bạn nhận.</p>
            </div>
            <ul v-else class="nearby-list">
                <li v-for="job in nearbyJobs" :key="job.id" class="nearby-item">
                    <div class="nearby-info">
                        <strong>{{ job.code }}</strong>
                        <span>{{ job.recipient_name }} — {{ job.delivery_address }}</span>
                        <span class="nearby-meta">
                            {{ formatVND(job.total_amount) }} · {{ job.payment_method === 'COD' ? 'Thu COD' : 'Đã thanh toán' }}
                            <template v-if="job.distance_km !== null">
                                · cách bạn {{ job.distance_km.toFixed(2) }} km
                            </template>
                        </span>
                    </div>
                    <button
                        class="btn-primary"
                        type="button"
                        :disabled="acceptingId !== null"
                        @click="handleAccept(job)"
                    >
                        {{ acceptingId === job.id ? 'Đang nhận…' : job.is_mine ? 'Nhận đơn này' : 'Nhận đơn' }}
                    </button>
                </li>
            </ul>
        </div>

        <div v-else-if="tab === 'assigned' && !assigned.length" class="empty"><p>Bạn chưa nhận đơn nào đang chờ chế biến hoặc lấy hàng.</p></div>
        <div v-else-if="tab === 'active' && !active.length" class="empty">
            <p>Hiện chưa có đơn nào được bàn giao cho bạn. Hãy chờ quản lý / thu ngân phân công.</p>
        </div>

        <div v-else-if="tab === 'awaiting' && !awaiting.length" class="empty">
            <p>Chưa có đơn nào đang chờ khách xác nhận đã nhận hàng.</p>
        </div>

        <div v-else-if="tab === 'recent' && !recent.length" class="empty">
            <p>Chưa có đơn giao thành công nào trong danh sách gần đây.</p>
        </div>

        <div v-else-if="tab === 'failed' && !failed.length" class="empty"><p>Chưa có đơn giao thất bại.</p></div>

        <div v-else class="orders">
            <article
                v-for="o in (tab === 'assigned' ? assigned : tab === 'active' ? active : tab === 'awaiting' ? awaiting : tab === 'failed' ? failed : recent)"
                :key="o.id"
                class="order-card" :id="`staff-order-${o.id}`" tabindex="-1"
                :class="{ linked: Number(route.query.order_id) === o.id, 'order-awaiting': o.status === 'DELIVERED' }"
            >
                <button class="order-toggle" type="button" :aria-expanded="expandedOrderId === o.id" :aria-controls="expandedOrderId === o.id ? `order-detail-${o.id}` : undefined" @click="expandedOrderId = expandedOrderId === o.id ? null : o.id">
                    <span class="order-primary">
                        <span class="order-code">{{ o.code }}</span>
                        <span :class="o.delivery_issue_status === 'OPEN' ? 'pill pill-amber' : o.delivery_issue_status === 'FAILED' ? 'pill pill-red' : pillFor(o.status).cls">{{ o.delivery_issue_status === 'OPEN' ? 'Chờ xử lý sự cố' : o.delivery_issue_status === 'FAILED' ? 'Giao thất bại' : pillFor(o.status).label }}</span>
                        <span class="order-step">{{ nextStep(o) }}</span>
                    </span>
                    <span class="order-toggle-end"><strong>{{ formatVND(o.total_amount) }}</strong><span aria-hidden="true">{{ expandedOrderId === o.id ? 'Thu gọn ↑' : 'Chi tiết ↓' }}</span></span>
                </button>
                <div class="order-glance">
                    <span><strong>{{ o.recipient_name || 'Khách hàng' }}</strong> · {{ typeLabel(o.order_type) }} · {{ paymentMethodLabel(o.payment_method) }}</span>
                    <span v-if="o.order_type === 'ONLINE'">{{ o.delivery_address || 'Chưa có địa chỉ giao' }}</span>
                </div>

                <div v-if="expandedOrderId === o.id" :id="`order-detail-${o.id}`" class="order-detail">

                <!-- Timeline 3 bước (chỉ hiển thị khi còn đang xử lý) -->
                <section v-if="o.status === 'DELIVERING'" class="ship-steps">
                    <div class="step" :class="{ done: !!o.picked_up_at, active: !o.picked_up_at }">
                        <div class="step-dot">{{ o.picked_up_at ? '✓' : '1' }}</div>
                        <div class="step-label">
                            <strong>Đã lấy món</strong>
                            <span v-if="o.picked_up_at">Lúc {{ formatTime(o.picked_up_at) }}</span>
                        </div>
                    </div>
                    <div class="step-line" :class="{ done: !!o.arrived_at }"></div>
                    <div class="step" :class="{ done: !!o.arrived_at, disabled: !o.picked_up_at && o.order_type === 'ONLINE' }">
                        <div class="step-dot">{{ o.arrived_at ? '✓' : '2' }}</div>
                        <div class="step-label">
                            <strong>Đã tới điểm giao</strong>
                            <span v-if="o.arrived_at">Lúc {{ formatTime(o.arrived_at) }}</span>
                            <span v-else-if="o.order_type === 'TAKEAWAY'">Chỉ với đơn giao tận nơi</span>
                        </div>
                    </div>
                    <div class="step-line" :class="{ done: !!o.delivered_at }"></div>
                    <div class="step" :class="{ done: !!o.delivered_at }">
                        <div class="step-dot">{{ o.delivered_at ? '✓' : '3' }}</div>
                        <div class="step-label">
                            <strong>Đã giao xong</strong>
                            <span v-if="o.delivered_at">Lúc {{ formatTime(o.delivered_at) }}</span>
                        </div>
                    </div>
                </section>

                <!-- Banner trạng thái chờ khách xác nhận -->
                <section v-else-if="o.status === 'DELIVERED'" class="awaiting-banner" role="status">
                    <strong>Đã giao xong </strong>
                    <!-- <span>
                        Đơn sẽ hoàn tất khi khách bấm <em>"Tôi đã nhận hàng"</em>.
                        Nếu khách không xác nhận, đơn vẫn ở trạng thái này và không được tích điểm.
                    </span> -->
                </section>

                <section class="recipient">
                    <h3>Thông tin người nhận</h3>
                    <p>
                        <strong>{{ o.recipient_name || '—' }}</strong>
                        <a v-if="o.recipient_phone" :href="'tel:' + o.recipient_phone" class="phone">
                            {{ o.recipient_phone }}
                        </a>
                    </p>
                    <p v-if="o.order_type === 'ONLINE'" class="address">
                        {{ o.delivery_address || '—' }}
                    </p>
                    <p v-else class="address muted">
                        Khách sẽ đến quán nhận — không cần giao tận nơi.
                    </p>
                    <p v-if="o.note" class="note">Ghi chú khách: {{ o.note }}</p>
                    <div class="recipient-actions" v-if="o.order_type === 'ONLINE' && o.delivery_latitude != null && o.delivery_longitude != null">
                        <button type="button" class="btn-ghost-sm" @click="openRouteModal(o)">
                            🗺️ Xem tuyến tham khảo
                        </button>
                        <a class="btn-ghost-sm"
                            :href="googleMapsUrl(Number(o.delivery_latitude), Number(o.delivery_longitude))"
                            target="_blank" rel="noopener noreferrer">
                            🛵 Dẫn đường
                        </a>
                    </div>
                </section>

                <section class="items">
                    <h3>Món trong đơn ({{ o.items.length }})</h3>
                    <ul>
                        <li v-for="it in o.items.filter(i => i.status !== 'CANCELLED')" :key="it.id">
                            <span>
                                {{ it.menu_item_name }}
                                <span v-if="it.spicy_level" class="spicy">Cấp {{ it.spicy_level }}</span>
                            </span>
                            <span>x {{ it.quantity }}</span>
                        </li>
                    </ul>
                </section>

                <section v-if="o.payment" class="payment">
                    <span>
                        Thanh toán:
                        <strong>{{ o.payment.status === 'PAID' ? 'Đã thanh toán' : 'Chưa thanh toán' }}</strong>
                    </span>
                    <span>{{ formatVND(o.payment.total) }}</span>
                </section>
                <section v-if="o.delivery_cash_flow" class="payment" aria-label="Tiền giao nhận">
                    <span v-if="o.payment_method === 'COD'">Trả quán: <strong>{{ formatVND(o.delivery_cash_flow.pay_to_restaurant) }}</strong></span>
                    <span v-else>Thu quán: <strong>{{ formatVND(o.delivery_cash_flow.collect_from_restaurant) }}</strong></span>
                    <span v-if="o.payment_method === 'COD'">Thu khách: <strong>{{ formatVND(o.delivery_cash_flow.collect_from_customer) }}</strong></span>
                    <span v-if="o.payment_method === 'COD' && o.delivery_cash_flow.collect_from_restaurant > 0">Thu quán: <strong>{{ formatVND(o.delivery_cash_flow.collect_from_restaurant) }}</strong></span>
                </section>

                <section v-if="o.delivery_issue" class="issue">
                    <strong>{{ o.delivery_issue_status === 'OPEN' ? 'Tạm dừng giao · chờ quản lý xử lý' : 'Sự cố đã xử lý' }}</strong><br />
                    {{ o.delivery_issue }}
                </section>

                <footer class="meta">
                    <span>Bàn giao: {{ formatDateTime(o.handed_over_at) }}</span>
                    <span v-if="o.delivered_at">Giao lúc: {{ formatDateTime(o.delivered_at) }}</span>
                </footer>
                </div>

                <footer v-if="o.order_type === 'ONLINE' && o.status === 'READY_NOTIFY_SHIPPER'" class="actions">
                    <span v-if="o.shipper_arrived_restaurant_at" class="done-label">Đã đến nhà hàng lúc {{ formatTime(o.shipper_arrived_restaurant_at) }} · Chờ bàn giao món</span>
                    <button v-else class="btn-primary" type="button" :disabled="busyId === o.id" @click="handleArrivedRestaurant(o.id)">
                        {{ busyId === o.id ? 'Đang xác nhận…' : 'Tôi đã đến nhà hàng' }}
                    </button>
                </footer>

                <!-- Actions: 3 bước -->
                <footer v-if="o.status === 'DELIVERING'" class="actions">
                    <span v-if="o.delivery_issue_status === 'OPEN'" class="note-info">Không xác nhận giao thành công khi sự cố chưa được xử lý. Hãy chờ quản lý liên hệ.</span>
                    <!-- Chưa lấy món -->
                    <template v-else-if="!o.picked_up_at">
                        <button class="btn-ghost" :disabled="busyId === o.id" @click="openIssue(o.id, o.code)">
                            Báo cáo sự cố
                        </button>
                        <button class="btn-primary" :disabled="busyId === o.id" @click="handlePickup(o.id)">
                            Xác nhận đã lấy món
                        </button>
                    </template>

                    <!-- Đã lấy, chưa tới (ONLINE: cần bấm arrived; TAKEAWAY: skip sang complete -->
                    <template v-else-if="o.picked_up_at && !o.arrived_at && o.order_type === 'ONLINE'">
                        <button class="btn-ghost" :disabled="busyId === o.id" @click="openIssue(o.id, o.code)">
                            Báo cáo sự cố
                        </button>
                        <button class="btn-primary" :disabled="busyId === o.id" @click="handleArrived(o.id)">
                            Đã tới điểm giao
                        </button>
                    </template>

                    <!-- Đã tới, chưa giao -->
                    <template v-else-if="o.picked_up_at && (o.arrived_at || o.order_type === 'TAKEAWAY') && !o.delivered_at">
                        <button class="btn-ghost" :disabled="busyId === o.id" @click="openIssue(o.id, o.code)">
                            Báo cáo sự cố
                        </button>
                        <button class="btn-primary" :disabled="busyId === o.id" @click="handleComplete(o.id, o.payment_method)">
                            {{ o.payment_method === 'COD' ? 'Thu COD và đã giao xong' : 'Đã giao xong (chờ khách xác nhận)' }}
                        </button>
                    </template>

                    <!-- Tất cả bước xong -->
                    <template v-else>
                        <span class="done-label">Đã giao xong </span>
                    </template>
                </footer>

                <!-- Actions: đơn đang chờ khách xác nhận (DELIVERED) -->
                <footer v-else-if="o.status === 'DELIVERED'" class="actions">
                    <span class="done-label">
                       Đơn đã giao xong
                    </span>
                </footer>
                <footer v-else-if="o.delivery_issue_status === 'FAILED'" class="actions">
                    <span v-if="!o.picked_up_at" class="done-label">Đơn đã kết thúc trước khi bạn lấy hàng.</span>
                    <span v-else-if="o.delivery_returned_at" class="done-label">Đã xác nhận bàn giao hàng về nhà hàng lúc {{ formatDateTime(o.delivery_returned_at) }}.</span>
                    <button v-else class="btn-primary" :disabled="busyId === o.id" @click="handleReturn(o.id)">Xác nhận đã trả hàng về quán</button>
                </footer>
            </article>
        </div>

        <Teleport to="body">
            <div v-if="issueOrder" class="modal-layer" @click.self="issueOrder = null">
                <form class="modal" @submit.prevent="submitIssue">
                    <h3>Báo cáo sự cố - {{ issueOrder.code }}</h3>
                    <p class="modal-sub">Chọn lý do phù hợp để quản lý theo dõi và hỗ trợ.</p>
                    <fieldset class="issue-options"><legend>Lý do sự cố</legend>
                        <label v-for="reason in issueReasons" :key="reason" class="issue-option" :class="{ selected: issueChoice === reason }"><input v-model="issueChoice" type="radio" name="issue-reason" :value="reason" />{{ reason }}</label>
                        <label class="issue-option" :class="{ selected: issueChoice === 'other' }"><input v-model="issueChoice" type="radio" name="issue-reason" value="other" />Lý do khác</label>
                    </fieldset>
                    <div v-if="issueChoice === 'other'" class="issue-other">
                        <label for="issue-other-reason">Mô tả lý do khác</label>
                        <textarea id="issue-other-reason" v-model="issueReason" rows="3" maxlength="500" placeholder="Mô tả ngắn gọn sự cố để quản lý hỗ trợ" required />
                        <p class="counter">{{ issueReason.length }}/500</p>
                    </div>
                    <footer class="modal-actions">
                        <button type="button" class="btn-ghost" @click="issueOrder = null">Hủy</button>
                        <button type="submit" class="btn-primary" :disabled="busyId !== null || !issueChoice || (issueChoice === 'other' && !issueReason.trim())">Gửi báo cáo</button>
                    </footer>
                </form>
            </div>

            <!-- Modal chỉ đường cho shipper -->
            <div v-if="routeOrder" class="modal-layer" @click.self="closeRouteModal">
                <div class="modal route-modal" role="dialog" aria-modal="true" :aria-label="'Chỉ đường đến khách - ' + routeOrder.code">
                    <header class="modal-head">
                        <div>
                            <h3>🗺️ Chỉ đường đến khách · {{ routeOrder.code }}</h3>
                            <p class="modal-sub">{{ routeOrder.recipient_name }} · <a v-if="routeOrder.recipient_phone" :href="'tel:' + routeOrder.recipient_phone">{{ routeOrder.recipient_phone }}</a></p>
                        </div>
                        <button type="button" class="close-btn" aria-label="Đóng" @click="closeRouteModal">✕</button>
                    </header>

                    <section class="route-addresses">
                        <div class="route-row">
                            <span class="route-pin-icon">🍜</span>
                            <div>
                                <strong>Xuất phát</strong>
                                <p v-if="routeData">{{ routeData.restaurant.name }} · {{ routeData.restaurant.address }}</p>
                                <p v-else class="muted">Đang tải…</p>
                            </div>
                        </div>
                        <div class="route-divider" aria-hidden="true"></div>
                        <div class="route-row">
                            <span class="route-pin-icon">📍</span>
                            <div>
                                <strong>Điểm giao</strong>
                                <p>{{ routeOrder.delivery_address || '—' }}</p>
                                <p v-if="routeData" class="muted small">{{ routeData.customer.latitude.toFixed(5) }}, {{ routeData.customer.longitude.toFixed(5) }}</p>
                            </div>
                        </div>
                    </section>

                    <div v-if="routeLoading" class="loading">Đang tải tuyến đường tham khảo…</div>
                    <p v-else-if="routeError" class="alert error" role="alert">{{ routeError }}</p>

                    <template v-else-if="routeData">
                        <section class="route-summary">
                            <div class="metric">
                                <span>Khoảng cách đường bộ</span>
                                <strong>{{ routeData.route.distance_km.toFixed(2) }} km</strong>
                            </div>
                            <div class="metric">
                                <span>Thời gian ước tính</span>
                                <strong>{{ routeData.route.duration_min > 0 ? routeData.route.duration_min + ' phút' : '—' }}</strong>
                            </div>
                            <a class="btn-primary external"
                                :href="googleMapsUrl(routeData.customer.latitude, routeData.customer.longitude)"
                                target="_blank" rel="noopener noreferrer">
                                Dẫn đường  bằng Google Maps
                            </a>
                        </section>

                        <p class="muted small">Bản đồ bên dưới dùng tuyến ô tô để tham khảo. Hãy dùng Google Maps để đi theo tuyến xe máy.</p>
                        <ShipperRouteMap :route-data="routeData" />

                        <section v-if="routeData.route.steps.length" class="route-steps">
                            <h4>Chỉ dẫn tuyến tham khảo (ô tô)</h4>
                            <ol>
                                <li v-for="(step, idx) in routeData.route.steps" :key="idx">
                                    <span class="step-idx">{{ idx + 1 }}</span>
                                    <div class="step-body">
                                        <p class="step-instruction">{{ step.instruction }}</p>
                                        <p class="step-meta">
                                            {{ distanceText(step.distance_m) }} · {{ durationText(step.duration_s) }}
                                            <span v-if="step.name" class="step-road">· {{ step.name }}</span>
                                        </p>
                                    </div>
                                </li>
                            </ol>
                        </section>
                        <p v-else class="muted small">Không có chỉ dẫn chi tiết. Bạn có thể mở Google Maps để dẫn đường.</p>
                    </template>

                    <footer class="modal-actions">
                        <button type="button" class="btn-ghost" @click="closeRouteModal">Đóng</button>
                    </footer>
                </div>
            </div>
        </Teleport>
    </section>
</template>

<style scoped>
.order-card.linked { outline: 3px solid var(--color-spicy-2, #ff7a00); outline-offset: 3px; }
.shipper-home { padding: 24px; max-width: 920px; margin: 0 auto; }
.page-head { display: flex; justify-content: space-between; align-items: flex-start; gap: 16px; margin-bottom: 18px; flex-wrap: wrap; }
.page-head h1 { margin: 4px 0; font-size: 28px; color: var(--color-charcoal-black, #222); }
.eyebrow { display: inline-block; font-size: 11px; letter-spacing: .12em; color: var(--color-chili-red, #d71920); font-weight: 700; }
.subtitle { margin: 0; color: var(--color-gray-600, #555); font-size: 14px; }

.workload { display: flex; flex-wrap: wrap; gap: 8px 20px; padding: 14px 18px; margin-bottom: 14px; background: #fff; border: 1px solid #ecd9d2; border-radius: 12px; color: #604b48; font-size: 13px; }
.workload span { display: inline-flex; align-items: baseline; gap: 5px; }
.workload strong { color: #8b1722; font-size: 20px; font-variant-numeric: tabular-nums; }

.tabs { display: flex; gap: 4px; margin-bottom: 16px; border-bottom: 1px solid #eadbd6; overflow-x: auto; scrollbar-width: thin; }
.tabs button { flex: 0 0 auto; padding: 11px 14px; border: none; background: none; cursor: pointer; font-weight: 600; color: #604b48; border-bottom: 3px solid transparent; margin-bottom: -1px; white-space: nowrap; }
.tabs button.active { color: var(--color-chili-red, #d71920); border-bottom-color: var(--color-chili-red, #d71920); }
.tabs button:focus-visible, .order-toggle:focus-visible, .actions button:focus-visible { outline: 3px solid #d71920; outline-offset: 2px; }

/* Phase 2 — Thanh trạng thái chia sẻ vị trí */
.location-bar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    flex-wrap: wrap;
    margin-bottom: 16px;
    padding: 10px 14px;
    border: 1px solid var(--color-gray-200, #eee);
    border-radius: 10px;
    background: white;
}
.location-status { display: flex; align-items: center; gap: 8px; min-width: 0; }
.location-status .dot { width: 9px; height: 9px; flex: 0 0 auto; border-radius: 50%; background: var(--color-gray-400, #bbb); }
.location-status .dot.on { background: #10b981; }
.location-text { font-size: 13px; color: var(--color-gray-600, #555); }
.location-text--warn { color: #b45309; }

/* Phase 2 — Danh sách đơn gần nhất */
.nearby-list { list-style: none; margin: 0; padding: 0; display: grid; gap: 10px; }
.nearby-item {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    padding: 16px;
    border: 1px solid var(--color-gray-200, #eee);
    border-left: 4px solid var(--color-chili-red, #d71920);
    border-radius: 12px;
    background: white;
}
.nearby-info { display: flex; flex-direction: column; gap: 4px; min-width: 0; }
.nearby-info strong { font-size: 15px; }
.nearby-info span { font-size: 13px; color: var(--color-gray-600, #555); overflow-wrap: anywhere; }
.nearby-meta { font-size: 12px; color: var(--color-gray-500, #777); }
.nearby-item .btn-primary { flex: 0 0 auto; min-width: 96px; padding: 10px 14px; border-radius: 8px; font-weight: 600; cursor: pointer; border: 1px solid var(--color-chili-red, #d71920); background: var(--color-chili-red, #d71920); color: white; }
.nearby-item .btn-primary:disabled { opacity: .6; cursor: not-allowed; }

.alert { padding: 12px 16px; border-radius: 8px; }
.alert.error { background: #fee2e2; color: #991b1b; border: 1px solid #fecaca; }
.sync-note { margin: 0 0 10px; color: #755b4b; font-size: 13px; }
.sync-note button { border: 0; background: transparent; color: #aa1822; font: inherit; font-weight: 700; cursor: pointer; text-decoration: underline; }
.empty { text-align: center; padding: 48px 24px; color: var(--color-gray-500, #777); }

.orders { display: grid; gap: 10px; }
.order-card { background: #fff; border-radius: 14px; border: 1px solid #eadbd6; display: flex; flex-direction: column; overflow: hidden; }
.order-card.linked { outline-color: #d71920; }
.order-card.order-awaiting { border-color: #b8ddd9; }
.order-toggle { width: 100%; display: flex; align-items: flex-start; justify-content: space-between; gap: 16px; padding: 15px 18px 9px; border: 0; background: transparent; color: #251719; cursor: pointer; text-align: left; font: inherit; }
.order-toggle:hover { background: #fff7f5; }
.order-primary { display: flex; align-items: center; flex-wrap: wrap; gap: 7px 10px; min-width: 0; }
.order-step { flex-basis: 100%; color: #624f4b; font-size: 13px; }
.order-toggle-end { display: grid; gap: 4px; flex: 0 0 auto; text-align: right; }
.order-toggle-end strong { color: #a71620; font-size: 16px; font-variant-numeric: tabular-nums; }
.order-toggle-end > span { color: #725b56; font-size: 12px; }
.order-glance { display: grid; gap: 3px; padding: 0 18px 13px; color: #65514d; font-size: 13px; }
.order-glance > span:last-child { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.order-detail { display: grid; gap: 13px; padding: 16px 18px; border-top: 1px solid #f0e2dd; background: #fffaf8; }
.order-code { font-variant-numeric: tabular-nums; }
.order-code { font-weight: 700; font-size: 15px; }

/* 3-step timeline */
.ship-steps {
    display: flex; align-items: center; gap: 0; padding: 12px; background: #f9fafb;
    border-radius: 8px; border: 1px solid var(--color-gray-200, #eee); overflow-x: auto;
}
.step {
    display: flex; flex-direction: column; align-items: center; gap: 4px; min-width: 80px;
}
.step.disabled { opacity: .4; }
.step-dot {
    width: 32px; height: 32px; border-radius: 50%; background: var(--color-gray-200, #eee);
    color: var(--color-gray-600, #777); display: flex; align-items: center; justify-content: center;
    font-weight: 700; font-size: 13px;
}
.step.done .step-dot { background: var(--color-chili-red, #d71920); color: white; }
.step.active .step-dot { background: white; border: 2px solid var(--color-chili-red, #d71920); color: var(--color-chili-red, #d71920); }
.step-label { text-align: center; font-size: 11px; color: var(--color-gray-600, #777); }
.step-label strong { display: block; color: var(--color-charcoal-black, #222); font-size: 12px; margin-bottom: 2px; }
.step-line {
    flex: 1; min-width: 24px; height: 2px; background: var(--color-gray-200, #eee); margin: 0 -2px; align-self: flex-start; margin-top: 15px;
}
.step-line.done { background: var(--color-chili-red, #d71920); }

.pill { display: inline-block; padding: 3px 10px; border-radius: 999px; font-size: 12px; font-weight: 600; }
.pill-blue { background: #dbeafe; color: #1e40af; }
.pill-green { background: #d1fae5; color: #065f46; }
.pill-red { background: #fee2e2; color: #991b1b; }
.pill-amber { background: #fef3c7; color: #92400e; }
.pill-purple { background: #f3e8ff; color: #6b21a8; }
.pill-gray { background: var(--color-gray-200, #eee); color: var(--color-gray-600, #555); }

.recipient h3, .items h3 { margin: 0 0 8px; font-size: 13px; color: var(--color-gray-600, #555); text-transform: uppercase; letter-spacing: .08em; }
.recipient p { margin: 4px 0; font-size: 14px; }
.recipient .phone { color: var(--color-chili-red, #d71920); text-decoration: none; margin-left: 8px; font-weight: 600; }
.recipient .address { color: var(--color-gray-700, #333); }
.recipient .address.muted { color: var(--color-gray-500, #888); font-style: italic; }
.recipient .note { background: #fffbeb; padding: 6px 10px; border-radius: 6px; font-size: 13px; color: #78350f; }

.items ul { list-style: none; padding: 0; margin: 0; display: flex; flex-direction: column; gap: 4px; }
.items li { display: flex; justify-content: space-between; padding: 4px 0; font-size: 14px; border-bottom: 1px dashed var(--color-gray-200, #eee); }
.items li:last-child { border-bottom: none; }
.spicy { background: #fee2e2; color: #991b1b; padding: 1px 6px; border-radius: 4px; font-size: 11px; margin-left: 4px; }

.payment { display: flex; justify-content: space-between; background: #f3f4f6; padding: 10px 12px; border-radius: 8px; font-size: 14px; }

.issue { background: #fef2f2; color: #991b1b; padding: 10px 12px; border-radius: 8px; border: 1px solid #fecaca; font-size: 13px; }

.awaiting-banner {
    background: #ecfeff;
    border: 1px solid #a5f3fc;
    color: #155e75;
    padding: 12px 14px;
    border-radius: 8px;
    display: flex;
    flex-direction: column;
    gap: 4px;
    font-size: 13px;
    line-height: 1.5;
}
.awaiting-banner strong { color: #0e7490; font-size: 14px; }
.awaiting-banner em { font-style: normal; font-weight: 700; }

.meta { display: flex; justify-content: space-between; gap: 8px; flex-wrap: wrap; font-size: 12px; color: var(--color-gray-500, #777); }

.actions { display: flex; gap: 8px; padding: 12px 18px 14px; border-top: 1px solid #f0e2dd; }
.done-label { font-size: 13px; color: #065f46; background: #d1fae5; padding: 10px 14px; border-radius: 8px; font-weight: 600; }
.btn-ghost, .btn-primary { flex: 1; min-height: 42px; padding: 10px; border-radius: 8px; font-weight: 600; cursor: pointer; border: 1px solid #e2ccc5; background: white; }
.btn-primary { background: var(--color-chili-red, #d71920); color: white; border-color: var(--color-chili-red, #d71920); }
.btn-primary:disabled, .btn-ghost:disabled { opacity: .6; cursor: not-allowed; }

.modal-layer { position: fixed; inset: 0; padding: 16px; background: rgba(0, 0, 0, .45); display: flex; align-items: center; justify-content: center; z-index: 1000; }
.modal { max-height: calc(100dvh - 32px); overflow-y: auto; background: white; border-radius: 12px; padding: 24px; max-width: 480px; width: 90%; }
.modal h3 { margin: 0 0 8px; }
.modal-sub { color: var(--color-gray-600, #555); font-size: 13px; margin: 0 0 12px; }
.modal textarea { width: 100%; padding: 10px; border-radius: 8px; border: 1px solid var(--color-gray-200, #eee); font: inherit; resize: vertical; box-sizing: border-box; }
.issue-options { display: grid; gap: 7px; margin: 0; padding: 0; border: 0; }
.issue-options legend { margin-bottom: 8px; font-size: 13px; font-weight: 700; }
.issue-option { display: flex; align-items: center; gap: 10px; min-height: 42px; padding: 8px 11px; border: 1px solid #e8d5cf; border-radius: 9px; font-size: 13px; cursor: pointer; }
.issue-option.selected { border-color: #b52f2e; background: #fff3ee; }
.issue-option input { accent-color: #b52f2e; }
.issue-other { display: grid; gap: 7px; margin-top: 12px; font-size: 13px; font-weight: 700; }
.issue-option:focus-within, .issue-other textarea:focus-visible { outline: 3px solid #cf6b55; outline-offset: 2px; }
.counter { text-align: right; font-size: 12px; color: var(--color-gray-500, #888); margin: 4px 0 0; }
.modal-actions { display: flex; gap: 8px; margin-top: 16px; justify-content: flex-end; }

/* Route modal */
.modal.route-modal { max-width: 640px; max-height: 90vh; overflow-y: auto; padding: 20px; }
.modal-head { display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; margin-bottom: 12px; }
.close-btn { background: none; border: 0; font-size: 20px; cursor: pointer; color: var(--color-gray-600, #555); padding: 4px 10px; }
.route-addresses { background: #fef2f2; border: 1px solid #fecaca; border-radius: 10px; padding: 12px 14px; margin-bottom: 14px; display: grid; gap: 8px; }
.route-row { display: flex; gap: 10px; align-items: flex-start; }
.route-row strong { display: block; font-size: 13px; color: var(--color-charcoal-black, #222); }
.route-row p { margin: 2px 0; font-size: 13px; color: var(--color-gray-700, #333); }
.route-pin-icon { font-size: 22px; line-height: 1; padding-top: 2px; }
.route-divider { border-left: 2px dashed #d71920; margin-left: 11px; min-height: 16px; }

.route-summary { display: grid; grid-template-columns: 1fr 1fr auto; gap: 10px; align-items: center; padding: 12px; background: #f9fafb; border-radius: 10px; margin-bottom: 14px; }
.metric { display: flex; flex-direction: column; gap: 2px; }
.metric span { font-size: 12px; color: var(--color-gray-600, #555); }
.metric strong { font-size: 18px; color: var(--color-chili-red, #d71920); }
.btn-primary.external { padding: 10px 14px; font-size: 13px; }

.route-steps { margin-top: 16px; }
.route-steps h4 { margin: 0 0 10px; font-size: 14px; color: var(--color-gray-700, #333); }
.route-steps ol { list-style: none; padding: 0; margin: 0; display: grid; gap: 8px; counter-reset: step; }
.route-steps li { display: flex; gap: 10px; padding: 10px; background: #f9fafb; border-radius: 8px; border: 1px solid var(--color-gray-200, #eee); }
.step-idx { flex-shrink: 0; width: 24px; height: 24px; border-radius: 50%; background: var(--color-chili-red, #d71920); color: white; font-weight: 700; font-size: 12px; display: flex; align-items: center; justify-content: center; }
.step-body { flex: 1; }
.step-instruction { margin: 0 0 4px; font-size: 13px; color: var(--color-charcoal-black, #222); font-weight: 500; }
.step-meta { margin: 0; font-size: 12px; color: var(--color-gray-500, #777); }
.step-road { color: var(--color-gray-700, #333); font-weight: 500; }

.recipient-actions { display: flex; gap: 8px; flex-wrap: wrap; margin-top: 8px; }
.btn-ghost-sm { padding: 6px 10px; border-radius: 6px; border: 1px solid var(--color-gray-200, #eee); background: white; font-size: 12px; font-weight: 600; cursor: pointer; text-decoration: none; color: var(--color-charcoal-black, #222); }
.btn-ghost-sm:hover { background: #f9fafb; }
.loading { padding: 16px; text-align: center; color: var(--color-gray-600, #555); font-size: 13px; }
.muted { color: var(--color-gray-500, #888); }
.small { font-size: 11px; }

@media (max-width: 640px) {
    .shipper-home { padding: 16px; }
    .page-head h1 { font-size: 22px; }
    .order-toggle { padding: 14px 14px 8px; }
    .order-glance { padding: 0 14px 12px; }
    .order-detail { padding: 14px; }
    .actions { padding: 12px 14px; flex-wrap: wrap; }
    .actions > button { min-width: 150px; }
    .ship-steps { gap: 0; }
    .step { min-width: 60px; }
}
</style>
