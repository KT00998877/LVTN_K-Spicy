<script setup lang="ts">
import { useRealtimeRefresh } from '@/composables/useRealtimeRefresh'
/**
 * OrderDetailView — Trang chi tiết đơn hàng cho khách.
 *
 * Hỗ trợ 3 loại đơn:
 *  - DINE_IN: tại bàn
 *  - TAKEAWAY: mang đi (chuẩn bị xong → shipper xác nhận đã lấy)
 *  - ONLINE: giao tận nơi (chuẩn bị xong → shipper giao tận nơi)
 *
 * Đơn TAKEAWAY/ONLINE có banner thanh toán mô phỏng + modal chọn phương thức.
 *
 * Không dùng icon — chỉ text + badge màu.
 */

import { nextTick, ref, computed, watch, onUnmounted } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { storeToRefs } from 'pinia'
import { useOrderStore } from '@/stores/orders'
import { useCustomerNotificationsStore } from '@/stores/customerNotifications'
import type { OrderItemStatus, OrderStatus } from '@/types/orders'
import { createPayPal, createVNPay } from '@/api/payments'
import { useAuthStore } from '@/stores/auth'
import { getOrderRoute, reorderMyOrder, type ReorderResult } from '@/api/orders'
import { useShipperTracking } from '@/composables/useShipperTracking'
import { useCartStore } from '@/stores/cart'
import type { DeliveryRoute } from '@/api/staff'
import ShipperRouteMap from '@/components/ShipperRouteMap.vue'

import NavbarHome from '@/components/home/NavbarHome.vue'
import FooterHome from '@/components/home/FooterHome.vue'
import ReviewFormModal from '@/components/review/ReviewFormModal.vue'
import DeliveryRatingSection from '@/components/review/DeliveryRatingSection.vue'
import { fetchReviewEligibility } from '@/api/review'
import type { ReviewEligibility } from '@/types/review'
import type { DeliveryRating } from '@/types/deliveryRating'
import { useAppDialog } from '@/composables/useAppDialog'

const route = useRoute()
const router = useRouter()
const orderStore = useOrderStore()
const authStore = useAuthStore()
const appDialog = useAppDialog()
const cartStore = useCartStore()
const reordering = ref(false)
const reorderResult = ref<ReorderResult | null>(null)
const reorderError = ref('')

async function reorder(): Promise<void> {
    if (!current.value || !canReorder.value || reordering.value || !cartStore.canMutate) return
    reordering.value = true
    reorderResult.value = null
    reorderError.value = ''
    try {
        reorderResult.value = await reorderMyOrder(current.value.id)
        await cartStore.fetchCart(true)
        if (reorderResult.value.added.length) await router.push({ name: 'cart' })
    } catch (err) {
        reorderError.value = (err as { response?: { data?: { message?: string } } }).response?.data?.message
            ?? 'Không thể đặt lại đơn. Vui lòng thử lại.'
    } finally {
        reordering.value = false
    }
}
const { current, loadingDetail, loadingPayment, loadingCancel, error } = storeToRefs(orderStore)
const canReorder = computed(() => current.value?.status === 'COMPLETED' || current.value?.status === 'CANCELLED')
const feedbackPanel = ref<HTMLElement | null>(null)
const feedbackFoodItems = computed(() => {
    if (!current.value) return []
    const comboQuantities = new Map<number, number>()
    for (const combo of current.value.combos ?? []) {
        for (const id of [combo.main_item_id, combo.suggested_item_id]) {
            comboQuantities.set(id, (comboQuantities.get(id) ?? 0) + combo.quantity)
        }
    }
    return current.value.items.map(item => {
        const covered = Math.min(item.quantity, comboQuantities.get(item.menu_item_id) ?? 0)
        comboQuantities.set(item.menu_item_id, (comboQuantities.get(item.menu_item_id) ?? 0) - covered)
        return { ...item, quantity: item.quantity - covered }
    }).filter(item => item.quantity > 0)
})

/* ---------------- Status maps ---------------- */

const STATUS_LABELS: Record<OrderStatus, { label: string; cls: string }> = {
    PENDING:             { label: 'Chờ xác nhận',    cls: 'pill pill-amber'  },
    CONFIRMED:           { label: 'Đã xác nhận',     cls: 'pill pill-blue'   },
    PREPARING:           { label: 'Đang chế biến',   cls: 'pill pill-orange' },
    READY:               { label: 'Sẵn sàng',        cls: 'pill pill-cyan'   },
    READY_NOTIFY_SHIPPER:{ label: 'Sẵn sàng giao',   cls: 'pill pill-cyan'   },
    SERVED:              { label: 'Đã phục vụ',      cls: 'pill pill-green'  },
    DELIVERING:          { label: 'Đang giao',       cls: 'pill pill-blue'   },
    DELIVERED:           { label: 'Chờ bạn xác nhận', cls: 'pill pill-cyan'  },
    COMPLETED:           { label: 'Hoàn thành',       cls: 'pill pill-green'  },
    CANCELLED:           { label: 'Đã hủy',          cls: 'pill pill-red'    },
}

const ITEM_STATUS_LABELS: Record<OrderItemStatus, { label: string; cls: string }> = {
    PENDING:    { label: 'Chờ chế biến',    cls: 'pill pill-amber'  },
    PREPARING:  { label: 'Đang chế biến',    cls: 'pill pill-orange' },
    READY:      { label: 'Đã hoàn thành',    cls: 'pill pill-cyan'   },
    SERVED:     { label: 'Đã lên món',       cls: 'pill pill-green'  },
    CANCELLED:  { label: 'Đã hủy',           cls: 'pill pill-red'    },
}

const TYPE_LABELS = {
    DINE_IN: 'Tại bàn',
    TAKEAWAY: 'Mang đi',
    ONLINE: 'Giao hàng (Online)',
} as const

const PAYMENT_METHOD_OPTIONS = [
    { value: 'VNPAY', label: 'VNPay', desc: 'Thanh toán qua ngân hàng / QR trên VNPay Sandbox.' },
    { value: 'PAYPAL', label: 'PayPal', desc: 'Thanh toán bằng USD với tài khoản PayPal Sandbox.' },
]

/* ---------------- Data fetching ---------------- */

const orderId = computed(() => String(route.params.id || ''))

watch(orderId, async () => {
    if (!orderId.value) {
        router.replace('/tai-khoan')
        return
    }
    await orderStore.fetchDetail(orderId.value)
    await loadReviewEligibilityForItems()
}, { immediate: true })

/* ---------------- Helpers ---------------- */

function formatCurrency(n: number): string {
    return new Intl.NumberFormat('vi-VN', {
        style: 'currency',
        currency: 'VND',
        maximumFractionDigits: 0,
    }).format(n)
}

function formatDate(iso: string | null | undefined): string {
    if (!iso) return '—'
    return new Date(iso).toLocaleString('vi-VN', {
        day: '2-digit', month: '2-digit', year: 'numeric',
        hour: '2-digit', minute: '2-digit',
    })
}

/**
 * Timeline cho đơn ONLINE/TAKEAWAY:
 *   Chờ xác nhận → Đã xác nhận → Đang chế biến → Sẵn sàng → Đang giao
 *     → Đã giao (chờ khách xác nhận) → Hoàn thành
 *
 * Đơn DINE_IN: PENDING → CONFIRMED → PREPARING → READY → SERVED → COMPLETED
 */
const TIMELINE_DINEIN: OrderStatus[] = ['PENDING', 'CONFIRMED', 'PREPARING', 'READY', 'SERVED', 'COMPLETED']
const TIMELINE_DELIVERY: OrderStatus[] = ['PENDING', 'CONFIRMED', 'PREPARING', 'READY', 'DELIVERING', 'DELIVERED', 'COMPLETED']

const timeline = computed<OrderStatus[]>(() => {
    const t = current.value?.order_type
    return t === 'DINE_IN' ? TIMELINE_DINEIN : TIMELINE_DELIVERY
})
const timelineIndex = computed(() => {
    const status = current.value?.status
    if (!status) return -1
    if (status === 'CANCELLED') return -1
    return timeline.value.indexOf(status === 'READY_NOTIFY_SHIPPER' ? 'READY' : status)
})

function stepState(idx: number): 'done' | 'active' | 'todo' {
    if (timelineIndex.value < 0) return 'todo'
    if (current.value?.status === 'COMPLETED') return 'done'
    if (idx < timelineIndex.value) return 'done'
    if (idx === timelineIndex.value) return 'active'
    return 'todo'
}

function timelineStepLabel(idx: number): string {
    const step = timeline.value[idx]
    if (!step) return ''
    if (step === 'READY' && current.value?.status === 'READY_NOTIFY_SHIPPER') {
        return STATUS_LABELS.READY_NOTIFY_SHIPPER.label
    }
    if (step === 'DELIVERING') {
        return current.value?.order_type === 'TAKEAWAY' ? 'Shipper giữ hàng' : 'Đang giao'
    }
    if (step === 'DELIVERED') {
        return 'Đã giao - chờ khách xác nhận'
    }
    if (step === 'COMPLETED') {
        return current.value?.order_type === 'TAKEAWAY' ? 'Khách đã lấy' : 'Hoàn thành'
    }
    return STATUS_LABELS[step].label
}

function backToList() {
    router.push({ name: 'account', query: { tab: 'orders' } })
}

const canCancelOrder = computed(() => isDeliveryOrder.value && (['PENDING', 'CONFIRMED'].includes(current.value?.status ?? '') || !!current.value?.can_request_cancellation))
const needsManagerApproval = computed(() => current.value?.status === 'CONFIRMED' || !!current.value?.can_request_cancellation || isPaidGatewayOrder.value)
const hasCancellationRequest = computed(() => !!current.value?.cancellation_request)
const isPaidGatewayOrder = computed(() => current.value?.payment_method === 'PREPAID'
    && current.value?.payment?.status === 'PAID'
    && !current.value?.payment?.is_simulated)
const isRefundConfirmed = computed(() => current.value?.cancellation_request?.status === 'REFUNDED')
const cancelError = ref('')

async function cancelOrder(): Promise<void> {
    if (!current.value || loadingCancel.value) return
    cancelError.value = ''
    const value = await appDialog.prompt({
        title: needsManagerApproval.value ? 'Gửi yêu cầu hủy đơn?' : 'Hủy đơn hàng?',
        message: needsManagerApproval.value
            ? 'Đơn đã được xác nhận hoặc thanh toán. Quản lý sẽ xem xét yêu cầu hủy và thông báo lại cho bạn.'
            : 'Đơn đang chờ nhà hàng xác nhận. Hãy cho nhà hàng biết lý do bạn muốn hủy.',
        label: 'Lý do hủy',
        placeholder: 'Ví dụ: Tôi đặt nhầm món',
        confirmLabel: needsManagerApproval.value ? 'Gửi yêu cầu' : 'Hủy đơn',
        tone: 'danger',
    })
    if (value === null) return

    const reason = value.trim()
    if (reason.length < 3) {
        cancelError.value = 'Vui lòng nhập lý do hủy có ít nhất 3 ký tự.'
        return
    }

    const ok = await orderStore.cancelOrder(current.value.id, reason)
    if (!ok) cancelError.value = orderStore.error ?? 'Không thể hủy đơn. Vui lòng thử lại.'
}

/* ---------------- Payment modal ---------------- */

const paymentModalOpen = ref(false)
const chosenMethod = ref('VNPAY')
const paymentStartError = computed(() => {
    if (route.query.payment_error !== '1') return ''
    const message = window.history.state?.paymentStartError
    return typeof message === 'string' ? message : 'Chưa mở được trang thanh toán. Bạn có thể thử lại trên đơn này.'
})

const needsPayment = computed(() => {
    const order = current.value
    if (!order) return false
    // Cả ONLINE và TAKEAWAY đều cần thanh toán trước khi cửa hàng xác nhận
    if (order.order_type !== 'ONLINE' && order.order_type !== 'TAKEAWAY') return false
    if (order.status !== 'PENDING' || order.payment_method !== 'PREPAID') return false
    return order.payment?.status !== 'PAID'
})

function openPaymentModal() {
    const provider = current.value?.payment?.provider ?? route.query.payment_provider
    chosenMethod.value = provider === 'paypal' && current.value?.order_type === 'ONLINE' ? 'PAYPAL' : 'VNPAY'
    paymentModalOpen.value = true
}
function closePaymentModal() {
    paymentModalOpen.value = false
}

async function confirmPayment() {
    if (!current.value || loadingPayment.value) return
    const auth = useAuthStore()
    const revision = auth.sessionRevision
    const token = auth.token
    orderStore.loadingPayment = true
    orderStore.error = null
    try {
        const createPayment = chosenMethod.value === 'PAYPAL' ? createPayPal : createVNPay
        const payment = await createPayment(current.value.id)
        if (auth.isCurrentSession(revision, token)) window.location.assign(payment.payment_url)
    } catch (e) {
        if (auth.isCurrentSession(revision, token)) orderStore.error = (e as { response?: { data?: { message?: string } } }).response?.data?.message ?? 'Không tạo được giao dịch. Vui lòng thử lại.'
    } finally { if (auth.isCurrentSession(revision, token)) orderStore.loadingPayment = false }
}

/* ---------------- Receipt confirmation (khách bấm "Tôi đã nhận hàng") ----------------
 * Chỉ áp dụng cho đơn ONLINE/TAKEAWAY khi status = DELIVERED (shipper đã giao xong).
 * Khi bấm:
 *  - Backend chuyển status = COMPLETED, cộng điểm thưởng (nếu đơn > 0).
 *  - Trả về `points_awarded` + `loyalty_points` (tổng) → toast thông báo.
 *
 * Nếu khách không bấm: đơn vẫn ở DELIVERED, KHÔNG tích điểm (theo yêu cầu đồ án).
 */
const { loadingConfirm } = storeToRefs(orderStore)
const receiptModalOpen = ref(false)
const lastReceiptSummary = ref<{ pointsAwarded: number; totalPoints: number } | null>(null)

const routeData = ref<DeliveryRoute | null>(null)
const routeLoading = ref(false)
const routeError = ref('')
const routeModalOpen = ref(false)
const routeDialog = ref<HTMLDialogElement | null>(null)
let routeRequest: AbortController | null = null

const trackingOrderId = () => {
    const order = current.value
    return order && order.order_type === 'ONLINE' && order.status === 'DELIVERING' && String(order.id) === orderId.value
        ? orderId.value : null
}
const { location: shipperLocation, status: trackingStatus, failed: locationFailed, loading: locationLoading, refresh: refreshLocation } =
    useShipperTracking(trackingOrderId)

const trackingMessage = computed(() => {
    const status = trackingStatus.value ?? current.value?.status
    if (status === 'CANCELLED') return 'Đơn đã hủy. Đã dừng chia sẻ vị trí.'
    if (status === 'DELIVERED' || status === 'COMPLETED') return 'Đơn đã giao. Đã dừng chia sẻ vị trí.'
    if (status === 'READY_NOTIFY_SHIPPER') return 'Vị trí sẽ hiển thị khi đơn bắt đầu giao.'
    if (shipperLocation.value) return shipperLocation.value.is_fresh
        ? 'Đang hiển thị vị trí GPS của tài xế.'
        : 'Đang hiển thị vị trí ghi nhận gần nhất.'
    if (locationFailed.value) return 'Chưa thể cập nhật vị trí tài xế.'
    if (locationLoading.value) return 'Đang lấy vị trí tài xế…'
    return 'Đang chờ tài xế cập nhật GPS.'
})

/** Khoảng cách còn lại tới khách (km) — hiển thị dạng gọn. */
const remainingDistanceText = computed(() => {
    if (!shipperLocation.value?.is_fresh) return null
    const km = shipperLocation.value?.remaining_distance_km
    if (km === null || km === undefined) return null
    if (km < 1) return `${Math.round(km * 1000)} m`
    return `${km.toFixed(1)} km`
})

async function openRouteModal() {
    const order = current.value
    const dialog = routeDialog.value
    if (!order || !dialog || order.order_type !== 'ONLINE' || String(order.id) !== orderId.value) return
    if (!dialog.open) {
        dialog.showModal()
        routeModalOpen.value = true
        void refreshLocation()
    }
    if (routeRequest || (routeData.value && !routeError.value)) return
    const request = new AbortController()
    routeRequest = request
    routeLoading.value = true
    routeError.value = ''
    try {
        const result = await getOrderRoute(order.id, request.signal)
        if (!request.signal.aborted) routeData.value = result
    } catch (e) {
        if (request.signal.aborted) return
        const err = e as { response?: { status?: number; data?: { message?: string } } }
        const status = err.response?.status ?? 0
        if (![401, 403, 404].includes(status) && order.delivery_latitude != null && order.delivery_longitude != null) {
            // Hardcode theo config/checkout.php — fallback khi API không trả được.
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
            routeError.value = 'Chưa tính được tuyến đường. Bản đồ hiển thị đường nối ước tính từ quán đến điểm giao.'
            return
        }
        routeError.value = err.response?.data?.message
            ?? (err.response?.status === 401 ? 'Phiên đăng nhập đã hết hạn. Vui lòng đăng nhập lại.'
            : err.response?.status === 403 ? 'Bạn không có quyền xem đường đi của đơn này.'
            : err.response?.status === 422 ? 'Đơn này không có toạ độ giao hàng.'
            : 'Chưa tải được tuyến đường.')
    } finally {
        if (routeRequest === request) {
            routeRequest = null
            routeLoading.value = false
        }
    }
}
function closeRouteModal() {
    routeDialog.value?.close()
    routeModalOpen.value = false
}

watch(orderId, () => {
    closeRouteModal()
    routeRequest?.abort()
    routeRequest = null
    routeData.value = null
    routeLoading.value = false
    routeError.value = ''
}, { flush: 'sync' })
onUnmounted(() => routeRequest?.abort())

function googleMapsUrl(lat: number, lng: number): string {
    return `https://www.google.com/maps/dir/?api=1&destination=${lat},${lng}&travelmode=driving`
}
function distanceText(meters: number): string {
    return meters >= 1000 ? `${(meters / 1000).toFixed(2)} km` : `${Math.round(meters)} m`
}
function durationText(seconds: number): string {
    if (seconds < 60) return `${Math.round(seconds)} giây`
    const m = Math.round(seconds / 60)
    return m < 60 ? `${m} phút` : `${Math.floor(m / 60)}h ${m % 60}p`
}

const canConfirmReceipt = computed(() => {
    const o = current.value
    if (!o) return false
    return o.status === 'DELIVERED' && (o.order_type === 'ONLINE' || o.order_type === 'TAKEAWAY')
})

/** Ước tính điểm sẽ nhận = 1 điểm / 10.000đ (làm tròn xuống, tối thiểu 1). */
const estimatedPoints = computed(() => {
    const o = current.value
    if (!o) return 0
    const total = (o.total_amount ?? 0)
    if (total <= 0) return 0
    return Math.max(1, Math.floor(total / 10000))
})

function openReceiptModal() {
    receiptModalOpen.value = true
}
function closeReceiptModal() {
    receiptModalOpen.value = false
}

async function submitReceiptConfirmation() {
    if (!current.value) return
    const res = await orderStore.confirmReceipt(current.value.id)
    if (res.ok) {
        lastReceiptSummary.value = {
            pointsAwarded: res.pointsAwarded,
            totalPoints: res.totalPoints,
        }
        closeReceiptModal()
        await loadReviewEligibilityForItems()
        await nextTick()
        feedbackPanel.value?.scrollIntoView({ behavior: 'smooth', block: 'start' })
        // Tự đóng toast sau 6 giây
        setTimeout(() => {
            if (lastReceiptSummary.value
                && lastReceiptSummary.value.pointsAwarded === res.pointsAwarded
                && lastReceiptSummary.value.totalPoints === res.totalPoints) {
                lastReceiptSummary.value = null
            }
        }, 6000)
    }
}

/* ---------------- Order events ---------------- */

const eventLabels: Record<string, string> = {
    PLACED: 'Khách đặt đơn',
    SIMULATED_PAYMENT: 'Khách thanh toán mô phỏng',
    CONFIRMED: 'Cửa hàng xác nhận đơn',
    HANDED_OVER: 'Bàn giao cho shipper',
    DELIVERED: 'Shipper xác nhận đã giao xong',
    DELIVERY_ISSUE: 'Báo cáo sự cố',
    DELIVERY_RETRY: 'Nhà hàng cho phép giao tiếp',
    DELIVERY_FAILED: 'Giao hàng không thành công',
    DELIVERY_RETURNED: 'Shipper đã trả hàng về nhà hàng',
    REJECTED: 'Cửa hàng từ chối',
    CUSTOMER_RECEIVED: 'Khách xác nhận đã nhận hàng',
    RECEIPT_AUTO_COMPLETED: 'Hệ thống tự hoàn tất đơn',
    POINTS_AWARDED: 'Cộng điểm thưởng',
    COD_COLLECTED: 'Shipper thu tiền COD',
    PICKED_UP: 'Shipper đã lấy món',
    ARRIVED: 'Shipper đã tới điểm giao',
}
function formatEvent(name: string): string {
    return eventLabels[name] ?? name
}

const isDeliveryOrder = computed(() => {
    const t = current.value?.order_type
    return t === 'ONLINE' || t === 'TAKEAWAY'
})
const isOnlineOrder = computed(() => current.value?.order_type === 'ONLINE')
const isTakeawayOrder = computed(() => current.value?.order_type === 'TAKEAWAY')

/* ---------------- Review per item (chỉ hiển thị khi đơn COMPLETED) ---------------- */
const reviewEligibilityMap = ref<Record<number, ReviewEligibility>>({})
const reviewModalOpen = ref(false)
const reviewMenuItem = ref<{ id: number; name: string; image_url?: string | null } | null>(null)
const reviewExisting = ref<{ id: number; rating: number; comment: string | null; photos: { id: number; url: string }[] } | null>(null)

async function loadReviewEligibilityForItems() {
    if (!current.value || current.value.status !== 'COMPLETED') return
    if (!authStore.isAuthenticated) return
    const items = current.value.items
    for (const it of items) {
        try {
            const data = await fetchReviewEligibility(it.menu_item_id)
            reviewEligibilityMap.value[it.menu_item_id] = data
        } catch {
            // ignore
        }
    }
}

async function openReviewFor(itemId: number, name: string, imageUrl: string | null) {
    reviewMenuItem.value = { id: itemId, name, image_url: imageUrl }
    const eligibility = reviewEligibilityMap.value[itemId]
    reviewExisting.value = eligibility?.existing_review
        ? {
            id: eligibility.existing_review.id,
            rating: eligibility.existing_review.rating,
            comment: eligibility.existing_review.comment,
            photos: eligibility.existing_review.photos,
        }
        : null
    reviewModalOpen.value = true
}

async function onReviewSubmitted() {
    await loadReviewEligibilityForItems()
    // Refresh order detail để cập nhật COMPLETED + trạng thái.
    if (orderId.value) await orderStore.fetchDetail(orderId.value, true)
}

/* Phase 4 — Khách gửi đánh giá dịch vụ giao hàng. */
function onDeliveryRated(result: DeliveryRating) {
    if (!current.value) return
    current.value.delivery_rating = result.rating
    current.value.delivery_comment = result.comment
    current.value.delivery_rated_at = result.rated_at
    current.value.delivery_photos = result.photos
}
const refreshOrder = useRealtimeRefresh(() => orderStore.fetchDetail(orderId.value, true), () => !!orderId.value && !orderStore.loadingDetail && !orderStore.loadingPayment && !orderStore.loadingConfirm && !orderStore.loadingCancel)
const customerNotifications = useCustomerNotificationsStore()
watch(() => customerNotifications.orderUpdate, event => {
    if (event && String(event.order_id) === orderId.value) refreshOrder()
})
</script>

<template>
    <NavbarHome />

    <main class="order-detail-page">
        <div style="max-width: 880px; margin: 0 auto;">
            <p v-if="paymentStartError && needsPayment" role="alert">{{ paymentStartError }}</p>
            <button type="button" class="back-link" @click="backToList">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m15 18-6-6 6-6" /></svg>
                <span>Quay lại đơn hàng của tôi</span>
            </button>

            <div v-if="loadingDetail" class="state-box">Đang tải chi tiết đơn hàng...</div>

            <div v-else-if="!current" class="state-box">
                <p>{{ error || 'Không tìm thấy đơn hàng.' }}</p>
                <button class="au-btn au-btn-primary" @click="backToList">Về danh sách đơn</button>
            </div>

            <template v-else>
                <section v-if="canReorder" class="detail-card" aria-label="Đặt lại đơn cũ">
                    <button type="button" class="au-btn au-btn-primary" :disabled="reordering || !cartStore.canMutate" @click="reorder">
                        {{ reordering ? 'Đang kiểm tra món...' : 'Đặt lại' }}
                    </button>
                    <p v-if="reorderError" role="alert">{{ reorderError }}</p>
                    <div v-if="reorderResult" role="status">
                        <p v-if="reorderResult.added.length">Đã thêm {{ reorderResult.added.length }} món vào giỏ hàng theo giá hiện tại.</p>
                        <p v-else>{{ reorderResult.skipped.length ? 'Không thêm được món nào vào giỏ hàng.' : 'Đơn cũ không có món để đặt lại.' }}</p>
                        <p v-for="(item, index) in reorderResult.skipped" :key="index">{{ item.name }}: {{ item.reason }}.</p>
                        <p v-for="(item, index) in reorderResult.price_changes" :key="index">
                            {{ item.name }}: giá {{ formatCurrency(item.old_price) }} → {{ formatCurrency(item.new_price) }}.
                        </p>
                        <router-link v-if="reorderResult.added.length" :to="{ name: 'cart' }">Xem giỏ hàng</router-link>
                    </div>
                </section>
                <!-- ====== Header ====== -->
                <div class="detail-header">
                    <div>
                        <h1 style="margin: 0 0 4px; color: var(--hp-dark); font-size: 24px;">
                            Đơn hàng #{{ current.code }}
                        </h1>
                        <div style="color: var(--hp-muted); font-size: 14px;">
                            Đặt lúc {{ formatDate(current.placed_at) }}
                        </div>
                    </div>
                    <span :class="STATUS_LABELS[current.status].cls" style="font-size: 14px; padding: 8px 14px;">
                        {{ STATUS_LABELS[current.status].label }}
                    </span>
                </div>

                <section
                    v-if="current.cancellation_request"
                    class="refund-progress"
                    :class="`is-${current.cancellation_request.status.toLowerCase()}`"
                    aria-labelledby="refund-progress-title"
                    aria-live="polite"
                >
                    <div class="refund-progress-copy">
                        <span class="refund-kicker">YÊU CẦU HỦY ĐƠN</span>
                        <h2 id="refund-progress-title">
                            <template v-if="current.cancellation_request.status === 'PENDING'">Đang chờ quản lý duyệt</template>
                            <template v-else-if="current.cancellation_request.status === 'APPROVED'">{{ isPaidGatewayOrder ? 'Đã duyệt hủy, đang chờ hoàn tiền' : 'Đã duyệt hủy đơn' }}</template>
                            <template v-else-if="isRefundConfirmed">Đã hủy đơn và hoàn tiền</template>
                            <template v-else>Đã hủy đơn</template>
                        </h2>
                        <p>
                            <template v-if="current.cancellation_request.status === 'PENDING'">Nhà hàng đã nhận yêu cầu và sẽ phản hồi ngay trên tài khoản của bạn.</template>
                            <template v-else-if="current.cancellation_request.status === 'APPROVED'">{{ isPaidGatewayOrder ? 'Quản lý đã hủy đơn và đang xử lý hoàn tiền qua cổng đã thanh toán.' : 'Quản lý đã hủy đơn theo yêu cầu của bạn.' }}</template>
                            <template v-else-if="isRefundConfirmed">
                                Yêu cầu hoàn tiền đã được xác nhận<template v-if="current.cancellation_request.refunded_at"> lúc {{ formatDate(current.cancellation_request.refunded_at) }}</template>.
                            </template>
                            <template v-else>Yêu cầu hủy đã được quản lý xử lý.</template>
                        </p>
                        <p class="refund-reason"><strong>Lý do:</strong> {{ current.cancellation_request.reason }}</p>
                    </div>
                    <ol class="refund-steps" aria-label="Tiến trình hủy đơn">
                        <li class="done"><span>1</span>Đã gửi yêu cầu</li>
                        <li :class="{ done: current.cancellation_request.status !== 'PENDING' }"><span>2</span>Quản lý duyệt hủy</li>
                        <li v-if="isPaidGatewayOrder || isRefundConfirmed" :class="{ done: isRefundConfirmed }"><span>3</span>{{ isRefundConfirmed ? 'Đã hoàn tiền' : 'Hoàn tiền' }}</li>
                    </ol>
                </section>

                <section v-if="current.delivery_issue_status === 'OPEN'" class="detail-card" role="status">
                    <h2 class="card-title">Đơn đang được hỗ trợ giao hàng</h2>
                    <p>Shipper đã báo sự cố: {{ current.delivery_issue }}. Nhà hàng đang liên hệ để xác minh và sẽ cập nhật quyết định giao tiếp hoặc kết thúc đơn.</p>
                </section>
                <section v-else-if="current.delivery_issue_status === 'FAILED'" class="detail-card" role="status">
                    <h2 class="card-title">Giao hàng không thành công</h2>
                    <p>Đơn đã được kết thúc vì: {{ current.delivery_issue }}. {{ current.delivery_issue === 'Khách hàng từ chối nhận đơn.' ? current.payment_method === 'COD' ? 'COD đã bị khóa đến khi quản lý mở lại; điểm tương ứng đơn đã được trừ nếu còn số dư. Đơn đặt tiếp theo có phụ phí 20.000đ.' : 'Khoản thanh toán online không được hoàn lại; tài khoản không bị phạt thêm.' : current.cancellation_request?.status === 'APPROVED' ? 'Khoản thanh toán trước đang chờ xác nhận hoàn tiền.' : 'Vui lòng liên hệ nhà hàng nếu bạn cần hỗ trợ.' }}</p>
                </section>

                <!-- ====== Payment banner (chỉ cho ONLINE/TAKEAWAY chưa hủy) ====== -->
                <div v-if="isDeliveryOrder && current.status !== 'CANCELLED'" class="payment-banner" :class="current.payment?.status === 'PAID' ? 'paid' : 'unpaid'">
                    <div>
                        <strong>
                            <template v-if="current.payment?.status === 'PAID'">Đã thanh toán</template>
                            <template v-else>Chờ thanh toán</template>
                        </strong>
                        <span v-if="current.payment">
                            · Hóa đơn <code>{{ current.payment.invoice_code }}</code>
                            · Tổng {{ formatCurrency(current.payment.total) }}
                            <span v-if="current.payment.is_simulated"> · (mô phỏng)</span>
                        </span>
                        <span v-else>Hóa đơn sẽ được tạo khi đơn hoàn tất.</span>
                    </div>
                    <button
                        v-if="needsPayment"
                        class="au-btn au-btn-primary"
                        :disabled="loadingPayment"
                        @click="openPaymentModal"
                    >
                        {{ loadingPayment ? 'Đang xử lý…' : 'Thanh toán ngay' }}
                    </button>
                </div>

                <section v-if="canCancelOrder && !hasCancellationRequest" class="cancel-order-card" aria-labelledby="cancel-order-title">
                    <div>
                        <strong id="cancel-order-title">Bạn cần thay đổi đơn?</strong>
                        <p>{{ needsManagerApproval ? 'Đơn đã xác nhận cần quản lý duyệt yêu cầu hủy.' : 'Đơn có thể tự hủy trước khi nhà hàng xác nhận.' }}</p>
                        <p v-if="cancelError" class="cancel-order-error" role="alert">{{ cancelError }}</p>
                    </div>
                    <button type="button" class="au-btn au-btn-danger" :disabled="loadingCancel" @click="cancelOrder">
                        {{ loadingCancel ? 'Đang gửi…' : needsManagerApproval ? 'Gửi yêu cầu hủy đơn' : 'Hủy đơn' }}
                    </button>
                </section>

                <!-- ====== Timeline (cho đơn chưa hủy) ====== -->
                <section v-if="current.status !== 'CANCELLED'" class="detail-card">
                    <h2 class="card-title">Tiến trình đơn hàng</h2>
                    <div class="timeline">
                        <div
                            v-for="(step, idx) in timeline"
                            :key="step"
                            class="timeline-step"
                            :class="stepState(idx)"
                        >
                            <div class="step-dot">
                                {{ stepState(idx) === 'done' ? '✓' : idx + 1 }}
                            </div>
                            <div class="step-label">{{ timelineStepLabel(idx) }}</div>
                            <div v-if="idx < timeline.length - 1" class="step-line" :class="stepState(idx)"></div>
                        </div>
                    </div>
                </section>

                <!-- ====== Tracking card (đơn ONLINE chờ bàn giao hoặc đang giao) ====== -->
                <section v-if="isOnlineOrder && (current.status === 'DELIVERING' || current.status === 'READY_NOTIFY_SHIPPER')" class="tracking-card" aria-label="Theo dõi tài xế">
                    <div class="tracking-head">
                        <strong>Theo dõi tài xế</strong>
                        <button type="button" class="tracking-btn" @click="openRouteModal">
                            Xem bản đồ
                        </button>
                    </div>
                    <p class="muted small tracking-note">{{ trackingMessage }}</p>

                    <div v-if="shipperLocation" class="shipper-live">
                        <div class="shipper-live-row">
                            <span class="shipper-live-label">Tài xế</span>
                            <strong>{{ shipperLocation.shipper_name || 'Tài xế giao hàng' }}</strong>
                        </div>
                        <div v-if="remainingDistanceText" class="shipper-live-row">
                            <span class="shipper-live-label">Còn cách bạn</span>
                            <strong>{{ remainingDistanceText }}</strong>
                        </div>
                        <div v-if="shipperLocation.last_seen_at" class="shipper-live-row">
                            <span class="shipper-live-label">Cập nhật lúc</span>
                            <strong>{{ formatDate(shipperLocation.last_seen_at) }}</strong>
                        </div>
                    </div>
                </section>

                <!-- ====== Receipt confirmation CTA (chỉ DELIVERED) ====== -->
                <section v-if="canConfirmReceipt" class="receipt-card" role="region" aria-label="Xác nhận đã nhận hàng">
                    <div class="receipt-copy">
                        <strong>Shipper đã giao đơn của bạn.</strong>
                        <span>
                            Bấm <em>"Tôi đã nhận hàng"</em> để hoàn tất đơn
                            và nhận <strong>{{ estimatedPoints }}</strong> điểm thưởng.
                        </span>
                        <small>Sau 24 giờ kể từ lúc giao hàng, đơn sẽ tự hoàn tất và không cộng điểm.</small>
                    </div>
                    <button
                        class="au-btn au-btn-primary"
                        :disabled="loadingConfirm"
                        @click="openReceiptModal"
                    >
                        {{ loadingConfirm ? 'Đang xử lý…' : 'Tôi đã nhận hàng' }}
                    </button>
                </section>

                <!-- ====== Điểm thưởng sau khi xác nhận ====== -->
                <section
                    v-else-if="isDeliveryOrder && current.status === 'COMPLETED' && (current.points_awarded ?? 0) > 0"
                    class="points-card"
                    role="status"
                >
                    <div class="points-icon" aria-hidden="true">★</div>
                    <div>
                        <strong>+{{ current.points_awarded }} điểm thưởng</strong>
                        <span>Bạn đã nhận điểm cho đơn này. Điểm dùng để đổi ưu đãi ở lần sau.</span>
                    </div>
                </section>

                <section v-if="current.status === 'COMPLETED' && authStore.isAuthenticated" ref="feedbackPanel" class="order-feedback" aria-labelledby="order-feedback-title">
                    <div class="order-feedback-head">
                        <span class="order-feedback-eyebrow">ĐƠN HÀNG ĐÃ HOÀN THÀNH</span>
                        <h2 id="order-feedback-title">Bữa ăn của bạn thế nào?</h2>
                        <p>K-SPICY rất mong nghe cảm nhận của bạn về món ăn và trải nghiệm giao hàng. Bạn có thể đánh giá từng phần khi thuận tiện.</p>
                    </div>
                    <div class="order-feedback-body">
                        <section class="feedback-food" aria-labelledby="feedback-food-title">
                            <div class="feedback-section-heading"><span aria-hidden="true">01</span><div><h3 id="feedback-food-title">Món ăn & combo</h3><p>Chọn món hoặc combo bạn muốn nhận xét.</p></div></div>
                            <div class="feedback-choices">
                                <div v-for="item in feedbackFoodItems" :key="'dish-' + item.id" class="feedback-choice">
                                    <div><strong>{{ item.name }}</strong><small>Món ăn · × {{ item.quantity }}</small></div>
                                    <button v-if="reviewEligibilityMap[item.menu_item_id]?.has_reviewed" type="button" class="feedback-action" @click="openReviewFor(item.menu_item_id, item.name, null)">Sửa đánh giá</button>
                                    <button v-else-if="reviewEligibilityMap[item.menu_item_id]?.can_review" type="button" class="feedback-action primary" @click="openReviewFor(item.menu_item_id, item.name, null)">Viết đánh giá</button>
                                    <span v-else class="feedback-pending">{{ reviewEligibilityMap[item.menu_item_id] ? 'Chưa thể đánh giá' : 'Đang kiểm tra…' }}</span>
                                </div>
                                <div v-for="combo in current.combos || []" :key="'combo-' + combo.suggestion_id" class="feedback-choice">
                                    <div><strong>{{ combo.main_item_name }} + {{ combo.suggested_item_name }}</strong><small>Combo · × {{ combo.quantity }}</small></div>
                                    <RouterLink class="feedback-action primary" :to="{ name: 'menu-item-detail', params: { slug: combo.main_item_slug }, query: { combo: combo.suggestion_id, review: '1' } }">Đánh giá combo</RouterLink>
                                </div>
                            </div>
                        </section>
                        <section v-if="current.order_type === 'ONLINE'" class="feedback-delivery" aria-label="Đánh giá giao hàng">
                            <div class="feedback-section-heading"><span aria-hidden="true">02</span><div><h3>Dịch vụ giao hàng</h3><p>Chia sẻ cảm nhận về thời gian giao và cách phục vụ.</p></div></div>
                            <DeliveryRatingSection
                                :order-id="current.id"
                                :rating="current.delivery_rating"
                                :comment="current.delivery_comment"
                                :rated-at="current.delivery_rated_at"
                                :photos="current.delivery_photos"
                                :shipper-name="current.shipper_name"
                                @submitted="onDeliveryRated"
                            />
                        </section>
                    </div>
                </section>

                <!-- ====== Thông tin giao hàng / người nhận ====== -->
                <section v-if="isDeliveryOrder" class="detail-card">
                    <h2 class="card-title">
                        {{ isOnlineOrder ? 'Thông tin giao hàng' : 'Thông tin người nhận (mang đi)' }}
                    </h2>
                    <div class="info-grid">
                        <div class="info-item">
                            <label>Người nhận</label>
                            <span>{{ current.recipient_name || '—' }}</span>
                        </div>
                        <div class="info-item">
                            <label>Số điện thoại</label>
                            <span>{{ current.recipient_phone || '—' }}</span>
                        </div>
                        <div v-if="isOnlineOrder" class="info-item" style="grid-column: span 2;">
                            <label>Địa chỉ giao hàng</label>
                            <span>{{ current.delivery_address || '—' }}</span>
                            <a v-if="current.delivery_latitude != null && current.delivery_longitude != null"
                                :href="`https://www.google.com/maps/search/?api=1&query=${current.delivery_latitude},${current.delivery_longitude}`"
                                target="_blank" rel="noopener noreferrer">Xem vị trí đã ghim</a>
                        </div>
                        <div v-else class="info-item" style="grid-column: span 2;">
                            <label>Hình thức nhận</label>
                            <span>Khách đến quán nhận món — không cần giao tận nơi</span>
                        </div>
                        <div class="info-item">
                            <label>Xác nhận lúc</label>
                            <span>{{ formatDate(current.confirmed_at) }}</span>
                        </div>
                        <div class="info-item">
                            <label>Bàn giao shipper</label>
                            <span>{{ formatDate(current.handed_over_at) }}</span>
                        </div>
                        <div class="info-item">
                            <label>Shipper</label>
                            <span>{{ current.shipper_name || '—' }}</span>
                        </div>
                        <div class="info-item">
                            <label>{{ isTakeawayOrder ? 'Khách đã lấy' : 'Giao thành công' }}</label>
                            <span>{{ formatDate(current.delivered_at) }}</span>
                        </div>
                        <div class="info-item" v-if="current.customer_received_at">
                            <label>Khách xác nhận nhận hàng</label>
                            <span>{{ formatDate(current.customer_received_at) }}</span>
                        </div>
                        <div class="info-item" v-if="current.points_awarded">
                            <label>Điểm thưởng đã cộng</label>
                            <span style="color: var(--color-success, #16a34a); font-weight: 700;">
                                +{{ current.points_awarded }} điểm
                            </span>
                        </div>
                        <div v-if="current.delivery_issue" class="info-item" style="grid-column: span 2;">
                            <label>Sự cố giao hàng</label>
                            <span style="color:#b91c1c;">{{ current.delivery_issue }}</span>
                        </div>
                    </div>
                </section>

                <!-- ====== Thông tin chung ====== -->
                <section class="detail-card">
                    <h2 class="card-title">Thông tin đơn</h2>
                    <div class="info-grid">
                        <div class="info-item">
                            <label>Mã đơn</label>
                            <span>#{{ current.code }}</span>
                        </div>
                        <div class="info-item">
                            <label>Loại đơn</label>
                            <span>{{ TYPE_LABELS[current.order_type] }}</span>
                        </div>
                        <div class="info-item">
                            <label>Thời gian đặt</label>
                            <span>{{ formatDate(current.placed_at) }}</span>
                        </div>
                        <div class="info-item">
                            <label>Hoàn thành</label>
                            <span>{{ formatDate(current.completed_at) }}</span>
                        </div>
                        <div v-if="current.note" class="info-item" style="grid-column: span 2;">
                            <label>Ghi chú</label>
                            <span>{{ current.note }}</span>
                        </div>
                    </div>
                </section>

                <!-- ====== Danh sách món ====== -->
                <section class="detail-card">
                    <h2 class="card-title">Danh sách món ({{ current.items.length }})</h2>
                    <div class="item-list">
                        <article v-for="item in current.items" :key="item.id" class="item-row">
                            <div class="item-main">
                                <div class="item-name">
                                    {{ item.name }}
                                    <span v-if="item.quantity > 1" class="qty">× {{ item.quantity }}</span>
                                </div>

                                <div v-if="item.spicy_level !== null && item.spicy_level !== undefined" class="item-meta-row">
                                    <span class="spicy-chip">
                                        {{ item.spicy_level === 0 ? 'Không cay' : 'Cấp ' + item.spicy_level }}
                                    </span>
                                </div>

                                <div v-if="item.toppings && item.toppings.length > 0" class="item-meta-row">
                                    <span class="topping-chip">
                                        {{ item.toppings.map(t => `${t.name ?? 'Topping'} +${formatCurrency(t.subtotal)}`).join(' · ') }}
                                    </span>
                                </div>

                                <div v-if="item.note" class="item-note">Ghi chú: {{ item.note }}</div>
                                <div v-if="item.cancellation_reason" class="item-note item-note-cancel">
                                    Lý do hủy: {{ item.cancellation_reason }}
                                </div>
                                

                            </div>
                            <div class="item-price">
                                <div v-if="item.quantity > 1 || item.toppings?.length" style="color: var(--hp-muted); font-size: 13px;">
                                    {{ item.quantity }} × {{ formatCurrency(item.unit_price) }}
                                </div>
                                <div>
                                    <span v-if="item.quantity > 1 || item.toppings?.length">Thành tiền </span>{{ formatCurrency(item.subtotal) }}
                                </div>
                            </div>
                        </article>
                    </div>
                </section>

                <!-- ====== Tổng tiền ====== -->
                <section class="detail-card">
                    <h2 class="card-title">Tổng thanh toán</h2>
                    <div class="total-block">
                        <div class="total-row">
                            <span>Tạm tính</span>
                            <span>{{ formatCurrency(current.subtotal) }}</span>
                        </div>
                        <div v-if="current.discount > 0" class="total-row" style="color: #16a34a;">
                            <span>Giảm giá</span>
                            <span>− {{ formatCurrency(current.discount) }}</span>
                        </div>
                        <div v-if="isOnlineOrder && current.shipping_fee" class="total-row">
                            <span>Phí giao hàng</span>
                            <span>{{ formatCurrency(current.shipping_fee) }}</span>
                        </div>
                        <div v-if="current.cod_penalty_fee" class="total-row">
                            <span>Phụ phí do đơn COD trước bị từ chối nhận</span>
                            <span>{{ formatCurrency(current.cod_penalty_fee) }}</span>
                        </div>
                        <div class="total-row total-final">
                            <span>Tổng cộng</span>
                            <span style="color: #e63946;">
                                {{ formatCurrency(current.total_amount) }}
                            </span>
                        </div>
                    </div>
                </section>
                
            </template>
        </div>

        <!-- ========== Payment Modal ========== -->
        <Teleport to="body">
            <div v-if="paymentModalOpen" class="modal-overlay" @click.self="closePaymentModal">
                <div class="modal" role="dialog" aria-modal="true" aria-labelledby="payment-modal-title">
                    <header class="modal-head">
                        <h3 id="payment-modal-title">Chọn phương thức thanh toán</h3>
                        <button class="close-btn" aria-label="Đóng" @click="closePaymentModal">Đóng</button>
                    </header>
                    <p class="modal-sub">
                        Đơn <strong>#{{ current?.code }}</strong> ·
                        Tổng <strong style="color:#e63946;">{{ current?.payment ? formatCurrency(current.payment.total) : formatCurrency((current?.total_amount ?? 0)) }}</strong>
                        <br />
                        Bạn sẽ được chuyển đến cổng đã chọn để thanh toán.
                    </p>

                    <fieldset class="method-list">
                        <legend class="visually-hidden">Phương thức</legend>
                        <label v-for="opt in PAYMENT_METHOD_OPTIONS.filter(option => isOnlineOrder || option.value === 'VNPAY')" :key="opt.value" class="method-card" :class="{ active: chosenMethod === opt.value }">
                            <input type="radio" name="pm-method" :value="opt.value" v-model="chosenMethod" :disabled="loadingPayment" />
                            <span class="method-meta">
                                <strong>{{ opt.label }}</strong>
                                <span>{{ opt.desc }}</span>
                            </span>
                        </label>
                    </fieldset>

                    <p v-if="error" class="modal-error" role="alert">{{ error }}</p>

                    <footer class="modal-actions">
                        <button type="button" class="au-btn au-btn-ghost" :disabled="loadingPayment" @click="closePaymentModal">
                            Huỷ
                        </button>
                        <button
                            type="button"
                            class="au-btn au-btn-primary"
                            :disabled="loadingPayment"
                            @click="confirmPayment"
                        >
                            {{ loadingPayment ? 'Đang xử lý…' : 'Xác nhận thanh toán' }}
                        </button>
                    </footer>
                </div>
            </div>
        </Teleport>

        <!-- ========== Receipt confirmation modal ========== -->
        <Teleport to="body">
            <div v-if="receiptModalOpen" class="modal-overlay" @click.self="closeReceiptModal">
                <div class="modal" role="dialog" aria-modal="true" aria-labelledby="receipt-modal-title">
                    <header class="modal-head">
                        <h3 id="receipt-modal-title">Xác nhận đã nhận hàng</h3>
                        <button class="close-btn" aria-label="Đóng" @click="closeReceiptModal">Đóng</button>
                    </header>
                    <p class="modal-sub">
                        Đơn <strong>#{{ current?.code }}</strong> đã được shipper giao xong.
                        Sau khi bạn xác nhận, đơn sẽ hoàn tất và bạn được
                        <strong style="color: #16a34a;">+{{ estimatedPoints }} điểm thưởng</strong>.
                    </p>

                    <ul class="receipt-summary">
                        <li>
                            <span>Tổng đơn</span>
                            <strong>{{ formatCurrency((current?.total_amount ?? 0)) }}</strong>
                        </li>
                        <li>
                            <span>Điểm ước tính</span>
                            <strong>+{{ estimatedPoints }} điểm</strong>
                        </li>
                    </ul>

                    <p v-if="error" class="modal-error" role="alert">{{ error }}</p>

                    <footer class="modal-actions">
                        <button type="button" class="au-btn au-btn-ghost" :disabled="loadingConfirm" @click="closeReceiptModal">
                            Để sau
                        </button>
                        <button
                            type="button"
                            class="au-btn au-btn-primary"
                            :disabled="loadingConfirm"
                            @click="submitReceiptConfirmation"
                        >
                            {{ loadingConfirm ? 'Đang xử lý…' : 'Tôi đã nhận hàng' }}
                        </button>
                    </footer>
                </div>
            </div>
        </Teleport>

        <!-- ========== Receipt success toast (auto hide) ========== -->
        <Teleport to="body">
            <transition name="toast-fade">
                <div v-if="lastReceiptSummary" class="receipt-toast" role="status">
                    <div class="receipt-toast-icon">✓</div>
                    <div>
                        <strong>Đã ghi nhận đơn hoàn tất</strong>
                        <span v-if="lastReceiptSummary.pointsAwarded > 0">
                            Bạn vừa nhận <strong>+{{ lastReceiptSummary.pointsAwarded }} điểm</strong>.
                            Tổng điểm hiện tại: <strong>{{ lastReceiptSummary.totalPoints }}</strong>.
                        </span>
                        <span v-else-if="!current?.customer_received_at">Đơn đã tự hoàn tất sau 24 giờ và không được cộng điểm.</span>
                    </div>
                    <button class="receipt-toast-close" aria-label="Đóng" @click="lastReceiptSummary = null">×</button>
                </div>
            </transition>
        </Teleport>

        <!-- ========== Theo dõi tài xế ========== -->
        <Teleport to="body">
            <dialog
                ref="routeDialog"
                class="modal route-modal"
                aria-labelledby="tracking-dialog-title"
                @close="routeModalOpen = !!routeDialog?.open"
                @click.self="closeRouteModal"
            >
                <div class="route-modal-content">
                    <header class="modal-head">
                        <h3 id="tracking-dialog-title">Theo dõi tài xế</h3>
                        <button type="button" class="close-btn" autofocus @click="closeRouteModal">Đóng</button>
                    </header>
                    <template v-if="routeModalOpen">
                        <div class="route-live">
                            <p role="status">{{ trackingMessage }}</p>
                            <ul v-if="shipperLocation" class="route-live-meta" aria-label="Thông tin tài xế">
                                <li v-if="shipperLocation.shipper_name">{{ shipperLocation.shipper_name }}</li>
                                <li v-if="remainingDistanceText">Cách điểm giao khoảng {{ remainingDistanceText }}</li>
                                <li v-if="shipperLocation.last_seen_at">
                                    Cập nhật lúc <time :datetime="shipperLocation.last_seen_at">{{ formatDate(shipperLocation.last_seen_at) }}</time>
                                </li>
                            </ul>
                        </div>
                        <ShipperRouteMap
                            v-if="routeData || shipperLocation"
                            :route-data="routeData"
                            :shipper-location="shipperLocation"
                        />
                        <p v-if="routeLoading" class="route-feedback" role="status">Đang tải tuyến đường…</p>
                        <p v-else-if="routeError" class="route-feedback" role="status">
                            {{ routeError }}
                            <button type="button" class="au-btn au-btn-ghost" @click="openRouteModal">Tải lại tuyến đường</button>
                        </p>
                    </template>
                    <template v-if="routeModalOpen && routeData">
                        <section class="route-addresses">
                            <div class="route-row">
                                <span class="route-pin-icon">🍜</span>
                                <div>
                                    <strong>Xuất phát</strong>
                                    <p>{{ routeData.restaurant.name }} · {{ routeData.restaurant.address }}</p>
                                </div>
                            </div>
                            <div class="route-divider" aria-hidden="true"></div>
                            <div class="route-row">
                                <span class="route-pin-icon">📍</span>
                                <div>
                                    <strong>Điểm giao</strong>
                                    <p>{{ routeData.customer.address || '—' }}</p>
                                    <p class="muted small">{{ routeData.customer.latitude.toFixed(5) }}, {{ routeData.customer.longitude.toFixed(5) }}</p>
                                </div>
                            </div>
                        </section>
                        <section class="route-summary">
                            <div v-if="routeData.route.distance_km > 0" class="metric">
                                <span>Khoảng cách đường bộ</span>
                                <strong>{{ routeData.route.distance_km.toFixed(2) }} km</strong>
                            </div>
                            <div v-if="routeData.route.duration_min > 0" class="metric">
                                <span>Thời gian ước tính</span>
                                <strong>{{ routeData.route.duration_min }} phút</strong>
                            </div>
                            <a class="au-btn au-btn-primary external"
                                :href="googleMapsUrl(routeData.customer.latitude, routeData.customer.longitude)"
                                target="_blank" rel="noopener noreferrer">
                                Mở Google Maps
                            </a>
                        </section>
                        <section v-if="routeData.route.steps.length" class="route-steps">
                            <h4>Chỉ dẫn đường đi (ô tô)</h4>
                            <ol>
                                <li v-for="(step, idx) in routeData.route.steps" :key="idx">
                                    <span class="step-idx">{{ idx + 1 }}</span>
                                    <div>
                                        <p class="step-instruction">{{ step.instruction }}</p>
                                        <p class="step-meta">
                                            {{ distanceText(step.distance_m) }} · {{ durationText(step.duration_s) }}
                                            <span v-if="step.name" class="step-road">· {{ step.name }}</span>
                                        </p>
                                    </div>
                                </li>
                            </ol>
                        </section>
                    </template>
                    <footer class="modal-actions">
                        <button type="button" class="au-btn au-btn-ghost" @click="closeRouteModal">Đóng</button>
                    </footer>
                </div>
            </dialog>
        </Teleport>

        <!-- ========== Review Modal (cho từng item trong đơn COMPLETED) ========== -->
        <ReviewFormModal
            v-model:visible="reviewModalOpen"
            :menu-item="reviewMenuItem"
            :existing="reviewExisting ? {
                id: reviewExisting.id,
                rating: reviewExisting.rating,
                comment: reviewExisting.comment,
                photos: reviewExisting.photos,
                user: { id: 0, name: '' },
                menu_item_id: reviewMenuItem?.id ?? 0,
                is_hidden: false,
                created_at: null,
                updated_at: null,
            } : null"
            @submitted="onReviewSubmitted"
        />
    </main>

    <FooterHome />
</template>

<style scoped>
.order-detail-page { min-height: 70vh; padding: var(--navbar-height) 20px 40px; background: var(--color-background); color: var(--color-text); }
.back-link {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    min-height: 44px;
    margin-bottom: 18px;
    padding: 10px 16px;
    border: 1px solid var(--color-border);
    border-radius: 10px;
    background: var(--color-background);
    color: var(--color-text);
    box-shadow: 0 4px 12px rgba(94, 32, 28, .08);
    cursor: pointer;
    font: inherit;
    font-size: 14px;
    font-weight: 700;
    transition: background-color .18s ease, border-color .18s ease, color .18s ease, transform .18s ease, box-shadow .18s ease;
}
.back-link svg { width: 18px; height: 18px; fill: none; stroke: currentColor; stroke-width: 2; stroke-linecap: round; stroke-linejoin: round; }
.back-link:hover { border-color: #c9988f; background: var(--color-background-alt); color: var(--color-chili-red, #d71920); transform: translateY(-1px); box-shadow: 0 6px 16px rgba(94, 32, 28, .12); }
.back-link:active { transform: translateY(0); box-shadow: 0 2px 8px rgba(94, 32, 28, .08); }
.back-link:focus-visible { outline: 3px solid var(--color-chili-red, #d71920); outline-offset: 2px; }

.state-box {
    background: var(--color-surface);
    border-radius: 14px;
    padding: 60px 20px;
    text-align: center;
    box-shadow: 0 4px 12px rgba(0,0,0,0.04);
    color: var(--hp-muted);
}

.detail-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 18px;
    gap: 12px;
    flex-wrap: wrap;
}

/* ===== Payment banner ===== */
.payment-banner {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 16px;
    background: var(--color-surface);
    border-radius: 14px;
    padding: 18px 22px;
    margin-bottom: 16px;
    box-shadow: 0 4px 12px rgba(0,0,0,0.04);
    border: 1px solid;
}
.payment-banner.paid    { background: #f0fdf4; border-color: #bbf7d0; color: #166534; }
.payment-banner.unpaid  { background: #fef3c7; border-color: #fde68a; color: #92400e; }
.payment-banner strong { display: inline-block; margin-right: 8px; }
.payment-banner code { background: rgba(0,0,0,.06); padding: 2px 6px; border-radius: 4px; font-size: 12px; }

/* ===== Cards ===== */
.detail-card {
    background: var(--color-surface);
    border-radius: 14px;
    padding: 24px;
    margin-bottom: 16px;
    box-shadow: 0 4px 12px rgba(0,0,0,0.04);
}

/* Bọc ngoài có padding riêng → phần trong không cần padding thêm. */
.detail-card-flush {
    padding: 0;
    background: transparent;
    box-shadow: none;
}

.card-title {
    margin: 0 0 16px;
    font-size: 16px;
    color: var(--hp-dark);
}

/* ===== Timeline ===== */
.timeline {
    display: flex;
    gap: 0;
    overflow-x: auto;
    padding-bottom: 8px;
}
.timeline-step {
    flex: 1;
    display: flex;
    flex-direction: column;
    align-items: center;
    position: relative;
    min-width: 90px;
}
.step-dot {
    width: 36px;
    height: 36px;
    border-radius: 50%;
    background: var(--color-gray-200, #eee);
    color: var(--color-gray-600, #777);
    display: flex;
    align-items: center;
    justify-content: center;
    font-weight: 700;
    font-size: 14px;
    z-index: 2;
    position: relative;
}
.step-label {
    font-size: 12px;
    margin-top: 8px;
    color: var(--color-gray-600, #555);
    text-align: center;
}
.step-line {
    position: absolute;
    top: 18px;
    left: 50%;
    width: 100%;
    height: 2px;
    background: var(--color-gray-200, #eee);
    z-index: 1;
}
.timeline-step.done .step-dot { background: var(--color-chili-red, #d71920); color: white; }
.timeline-step.done .step-line { background: var(--color-chili-red, #d71920); }
.timeline-step.done .step-label { color: var(--color-brand-ink); font-weight: 600; }
.timeline-step.active .step-dot { background: var(--color-surface); border: 3px solid var(--color-chili-red, #d71920); color: var(--color-chili-red, #d71920); }
.timeline-step.active .step-label { color: var(--color-brand-ink); font-weight: 700; }

/* ===== Info grid ===== */
.info-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
    gap: 16px;
}
.info-item {
    display: flex;
    flex-direction: column;
    gap: 4px;
}
.info-item label {
    font-size: 12px;
    color: var(--hp-muted);
    text-transform: uppercase;
    letter-spacing: .04em;
}
.info-item span {
    font-size: 14px;
    color: var(--hp-dark);
    font-weight: 500;
}

/* ===== Items ===== */
.item-list { display: flex; flex-direction: column; gap: 12px; }
.item-row {
    display: flex;
    justify-content: space-between;
    gap: 16px;
    padding: 14px;
    background: var(--color-background-alt);
    border-radius: 10px;
}
.item-main { display: flex; flex-direction: column; gap: 6px; flex: 1; }
.item-name { font-weight: 600; color: var(--hp-dark); font-size: 15px; }
.qty { color: var(--hp-muted); margin-left: 8px; }
.item-meta-row { display: flex; flex-wrap: wrap; gap: 6px; }
.spicy-chip { background: #fee2e2; color: #991b1b; padding: 2px 10px; border-radius: 999px; font-size: 12px; }
.topping-chip { background: #dbeafe; color: #1e40af; padding: 2px 10px; border-radius: 999px; font-size: 12px; }
.item-note { font-size: 13px; color: var(--color-text); background: var(--color-warning-bg); padding: 4px 10px; border-radius: 6px; }
.item-note-cancel { background: #fee2e2; color: #991b1b; }
.item-status-row { display: flex; }
.item-price { text-align: right; min-width: 120px; }

/* ===== Pills ===== */
.pill { display: inline-block; padding: 3px 10px; border-radius: 999px; font-size: 12px; font-weight: 600; }
.pill-blue { background: #dbeafe; color: #1e40af; }
.pill-cyan { background: #cffafe; color: #155e75; }
.pill-green { background: #d1fae5; color: #065f46; }
.pill-red { background: #fee2e2; color: #991b1b; }
.pill-amber { background: #fef3c7; color: #92400e; }
.pill-orange { background: #ffedd5; color: #9a3412; }
.pill-gray { background: #f3f4f6; color: #374151; }

/* ===== Receipt confirmation CTA ===== */
.receipt-card {
    background: linear-gradient(135deg, #ecfeff 0%, #cffafe 100%);
    border: 1px solid #67e8f9;
    border-radius: 14px;
    padding: 22px;
    margin-bottom: 16px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 16px;
    box-shadow: 0 4px 12px rgba(8, 145, 178, 0.12);
    flex-wrap: wrap;
}
.receipt-copy { display: flex; flex-direction: column; gap: 4px; flex: 1; min-width: 240px; }
.receipt-copy strong { font-size: 16px; color: #0e7490; }
.receipt-copy span { font-size: 14px; color: #155e75; }
.receipt-copy small { font-size: 12px; color: #475569; margin-top: 2px; font-style: italic; }
.receipt-copy em { font-style: normal; font-weight: 700; color: #0e7490; }

/* ===== Points awarded banner (sau khi xác nhận) ===== */
.points-card {
    background: linear-gradient(135deg, #fef3c7 0%, #fde68a 100%);
    border: 1px solid #f59e0b;
    border-radius: 14px;
    padding: 18px 22px;
    margin-bottom: 16px;
    display: flex;
    align-items: center;
    gap: 16px;
    box-shadow: 0 4px 12px rgba(245, 158, 11, 0.15);
}
.points-icon {
    width: 48px; height: 48px; border-radius: 50%;
    background: #f59e0b; color: #fff;
    display: flex; align-items: center; justify-content: center;
    font-size: 24px; font-weight: 800;
}
.points-card strong { display: block; color: #92400e; font-size: 16px; }
.points-card span { color: #78350f; font-size: 13px; }

/* ===== Receipt modal ===== */
.receipt-summary {
    list-style: none; padding: 12px; margin: 0 0 16px;
    background: var(--color-background-alt); border-radius: 10px; border: 1px solid var(--color-border);
    display: flex; flex-direction: column; gap: 6px;
}
.receipt-summary li { display: flex; justify-content: space-between; font-size: 14px; }
.receipt-summary li:first-child { color: var(--color-text-muted); }
.receipt-summary li:last-child strong { color: #16a34a; font-size: 16px; }

/* ===== Receipt toast ===== */
.receipt-toast {
    position: fixed; top: 24px; right: 24px;
    background: #f0fdf4;
    border: 1px solid #16a34a;
    border-left: 5px solid #16a34a;
    border-radius: 12px;
    padding: 16px 20px;
    box-shadow: 0 10px 25px rgba(22, 163, 74, 0.18);
    z-index: 1100;
    display: flex;
    align-items: flex-start;
    gap: 12px;
    max-width: 380px;
}
.receipt-toast-icon {
    width: 32px; height: 32px;
    background: #16a34a; color: white;
    border-radius: 50%;
    display: flex; align-items: center; justify-content: center;
    font-weight: 800; font-size: 16px;
    flex-shrink: 0;
}
.receipt-toast strong { display: block; color: #166534; font-size: 14px; margin-bottom: 4px; }
.receipt-toast span { color: #15803d; font-size: 13px; line-height: 1.5; }
.receipt-toast-close {
    background: transparent; border: 0; cursor: pointer;
    color: #166534; font-size: 18px; line-height: 1; padding: 0;
    margin-left: auto; flex-shrink: 0;
}
.toast-fade-enter-active, .toast-fade-leave-active {
    transition: all 250ms ease;
}
.toast-fade-enter-from, .toast-fade-leave-to {
    opacity: 0;
    transform: translateX(20px);
}

/* ===== Total ===== */
.total-block { display: flex; flex-direction: column; gap: 10px; }
.total-row { display: flex; justify-content: space-between; padding: 8px 0; border-bottom: 1px dashed var(--color-gray-200, #eee); }
.total-final { font-size: 18px; font-weight: 700; border-bottom: none; }

/* ===== Events ===== */
.events { list-style: none; padding: 0; margin: 0; display: flex; flex-direction: column; gap: 10px; }
.events li { display: flex; gap: 12px; padding: 10px; background: var(--color-background-alt); border-radius: 8px; align-items: center; flex-wrap: wrap; }
.event-label { font-weight: 600; color: var(--hp-dark); }
.event-time { color: var(--hp-muted); font-size: 13px; }
.event-note { color: var(--hp-muted); font-size: 13px; font-style: italic; }

/* ===== Buttons ===== */
.au-btn { padding: 10px 18px; border-radius: 8px; font-weight: 600; cursor: pointer; border: 1px solid var(--color-gray-200, #eee); background: var(--color-surface); }
.au-btn-primary { background: var(--color-chili-red, #d71920); color: white; border-color: var(--color-chili-red, #d71920); }
.au-btn-ghost { background: var(--color-surface); color: var(--hp-dark); }
.au-btn-danger { background: var(--color-surface); color: var(--status-error-text); border-color: var(--status-error-text); }
.au-btn-danger:hover:not(:disabled) { background: #b91c1c; color: white; }
.au-btn:focus-visible { outline: 2px solid var(--color-chili-red, #d71920); outline-offset: 3px; }
.au-btn:disabled { opacity: .6; cursor: not-allowed; }

.cancel-order-card {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 20px;
    margin-bottom: 16px;
    padding: 18px 22px;
    background: var(--color-background-alt);
    border-radius: 8px;
}
.cancel-order-card strong { color: var(--hp-dark); }
.cancel-order-card p { margin: 4px 0 0; color: var(--hp-muted); font-size: 14px; }
.cancel-order-card .cancel-order-error { color: var(--status-error-text); }

.refund-progress { --refund-text: #713f12; display: grid; grid-template-columns: minmax(0, 1fr) minmax(260px, .8fr); gap: 24px; margin-bottom: 16px; padding: 22px; border-radius: 14px; background: #fff4e5; color: var(--refund-text); box-shadow: 0 8px 24px rgba(113, 63, 18, .08); }
.refund-progress.is-approved { --refund-text: #881337; background: #fff1f2; }
.refund-progress.is-refunded { --refund-text: #166534; background: #ecfdf3; }
.refund-kicker { display: block; margin-bottom: 6px; font-size: 12px; font-weight: 800; letter-spacing: .09em; }
.refund-progress h2 { margin: 0; color: inherit; font-size: 20px; }
.refund-progress p { margin: 7px 0 0; color: inherit; line-height: 1.55; }
.refund-reason { font-size: 14px; }
.refund-steps { display: grid; gap: 9px; align-content: center; margin: 0; padding: 0; list-style: none; }
.refund-steps li { display: flex; align-items: center; gap: 10px; min-height: 38px; color: rgba(51, 33, 30, .62); font-size: 14px; font-weight: 700; }
.refund-steps li span { display: grid; place-items: center; width: 28px; height: 28px; flex: 0 0 auto; border-radius: 50%; background: rgba(255,255,255,.72); box-shadow: inset 0 0 0 1px rgba(83, 52, 45, .14); }
.refund-steps li.done { color: inherit; }
.refund-steps li.done span { background: var(--refund-text); color: white; box-shadow: none; }

.detail-actions { display: flex; gap: 12px; justify-content: space-between; margin-top: 24px; }

/* ===== Modal ===== */
.modal-overlay {
    position: fixed; inset: 0; background: rgba(0,0,0,.45);
    display: flex; align-items: center; justify-content: center; z-index: 1000;
}
.modal {
    background: var(--color-surface); border-radius: 14px; padding: 24px;
    max-width: 520px; width: 92%; max-height: 90vh; overflow-y: auto;
}
.modal-head { display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px; }
.modal-head h3 { margin: 0; }
.close-btn { background: transparent; border: 0; cursor: pointer; color: var(--hp-muted); font-size: 14px; padding: 4px 10px; }
.modal-sub { color: var(--hp-muted); font-size: 13px; margin-bottom: 16px; line-height: 1.5; }
.method-list { border: 0; padding: 0; margin: 0 0 16px; display: flex; flex-direction: column; gap: 8px; }
.method-card {
    display: flex; gap: 12px; align-items: center;
    padding: 12px 14px; border: 1px solid var(--color-gray-200, #eee);
    border-radius: 10px; cursor: pointer; transition: all .15s;
}
.method-card:hover { background: var(--color-background-alt); }
.method-card.active { border-color: var(--color-chili-red, #d71920); background: var(--color-background-alt); }
.method-card input { margin: 0; }
.method-meta { display: flex; flex-direction: column; gap: 2px; }
.method-meta strong { color: var(--hp-dark); }
.method-meta span { color: var(--hp-muted); font-size: 12px; }
.modal-error { color: #991b1b; background: #fee2e2; padding: 8px 12px; border-radius: 8px; font-size: 13px; }
.modal-actions { display: flex; gap: 8px; justify-content: flex-end; }

.visually-hidden { position: absolute; width: 1px; height: 1px; padding: 0; margin: -1px; overflow: hidden; clip: rect(0,0,0,0); border: 0; }

/* ===== Tracking card (đơn ONLINE đang giao) ===== */
.tracking-card {
    background: linear-gradient(135deg, #fff7ed 0%, #ffedd5 100%);
    border: 1px solid #fdba74;
    border-radius: 14px;
    padding: 18px 22px;
    margin-bottom: 16px;
    display: flex;
    flex-direction: column;
    gap: 8px;
    box-shadow: 0 4px 12px rgba(251, 146, 60, 0.15);
}
.tracking-head { display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; }
.tracking-head strong { color: #9a3412; font-size: 15px; }
.tracking-note { color: #7c2d12; }
.tracking-btn {
    background: #861923; color: #fff;
    min-height: 44px;
    border: 0; padding: 8px 14px;
    border-radius: 8px; font-weight: 600; cursor: pointer;
    font-size: 13px;
}
.tracking-btn:hover { background: var(--color-brand-dark, #611119); }
.tracking-btn:focus-visible, .route-modal button:focus-visible {
    outline: 2px solid #861923; outline-offset: 2px;
}
.tracking-note { margin: 0; }

/* Phase 2 — Vị trí live của shipper */
.shipper-live {
    margin-top: 4px;
    padding: 12px 14px;
    background: rgba(255, 255, 255, 0.72);
    border: 1px solid rgba(253, 186, 116, 0.85);
    border-radius: 10px;
    display: flex;
    flex-direction: column;
    gap: 6px;
}
.shipper-live-row { display: flex; justify-content: space-between; gap: 12px; font-size: 13px; }
.shipper-live-label { color: #9a3412; }
.shipper-live-row strong { color: #2a2a2a; text-align: right; }
.modal.route-modal {
    max-width: 720px; max-height: calc(100dvh - 32px); margin: auto; padding: 0;
    border: 0; color: var(--color-text, #222); overscroll-behavior: contain;
}
:global(html:has(.route-modal[open])) { overflow: hidden; }
.route-modal::backdrop { background: rgba(33, 18, 18, .54); }
.route-modal-content { display: grid; gap: 14px; padding: clamp(14px, 3vw, 24px); }
.route-modal .modal-head { margin: 0; gap: 8px; }
.route-modal .close-btn { min-height: 44px; color: var(--color-brand-ink, #861923); }
.route-live { border-radius: 10px; background: var(--color-background-alt); color: var(--color-text); padding: 10px 14px; }
.route-live p { margin: 0; font-weight: 700; }
.route-live-meta {
    display: flex; flex-wrap: wrap; gap: 4px 16px; list-style: none; margin: 4px 0 0;
    padding: 0; color: var(--color-text, #222); font-size: .875rem;
}
.route-live-meta li { overflow-wrap: anywhere; }
.route-feedback { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 12px; margin: 0; }
.route-feedback button { min-height: 44px; }

/* ===== Route modal shared ===== */
.route-addresses { background: var(--color-background-alt); border: 1px solid var(--color-border); border-radius: 10px; padding: 12px 14px; display: grid; gap: 8px; }
.route-row { display: flex; gap: 10px; align-items: flex-start; }
.route-row strong { display: block; font-size: 13px; color: var(--hp-dark, #222); }
.route-row p { margin: 2px 0; font-size: 13px; color: var(--hp-muted, #555); }
.route-pin-icon { font-size: 22px; line-height: 1; padding-top: 2px; }
.route-divider { border-left: 2px dashed #d71920; margin-left: 11px; min-height: 16px; }
.route-summary { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 150px), 1fr)); gap: 10px; align-items: center; padding: 12px; background: var(--color-background-alt); border-radius: 10px; }
.metric { display: flex; flex-direction: column; gap: 2px; }
.metric span { font-size: 12px; color: var(--hp-muted, #555); }
.metric strong { font-size: 18px; color: #d71920; }
.au-btn.external { padding: 10px 14px; font-size: 13px; text-decoration: none; text-align: center; }

.route-steps { margin-top: 16px; }
.route-steps h4 { margin: 0 0 10px; font-size: 14px; color: var(--color-text); }
.route-steps ol { list-style: none; padding: 0; margin: 0; display: grid; gap: 8px; }
.route-steps li { display: flex; gap: 10px; padding: 10px; background: var(--color-background-alt); border-radius: 8px; border: 1px solid var(--color-border); }
.step-idx { flex-shrink: 0; width: 24px; height: 24px; border-radius: 50%; background: #d71920; color: white; font-weight: 700; font-size: 12px; display: flex; align-items: center; justify-content: center; }
.step-instruction { margin: 0 0 4px; font-size: 13px; color: var(--color-text); font-weight: 500; }
.step-meta { margin: 0; font-size: 12px; color: var(--hp-muted, #777); }
.step-road { color: var(--color-text); font-weight: 500; }

@media (max-width: 640px) {
    .timeline-step { min-width: 70px; }
    .step-label { font-size: 11px; }
    .info-grid { grid-template-columns: 1fr; }
    .cancel-order-card { align-items: stretch; flex-direction: column; }
    .refund-progress { grid-template-columns: 1fr; padding: 18px; }
}

.order-feedback { margin: 24px 0; overflow: hidden; border: 1px solid var(--color-border); border-radius: 20px; background: var(--color-surface); color: var(--color-text); scroll-margin-top: 96px; }
.order-feedback-head { padding: 25px 28px; background: #7f1f29; color: #fffaf8; }
.order-feedback-eyebrow { color: #ffd9cf; font-size: 11px; font-weight: 800; letter-spacing: .12em; }
.order-feedback-head h2 { margin: 7px 0; font-size: clamp(22px, 3vw, 30px); line-height: 1.2; }
.order-feedback-head p { max-width: 65ch; margin: 0; color: #ffe6df; font-size: 14px; line-height: 1.55; }
.order-feedback-body { display: grid; gap: 22px; padding: 24px 28px; }
.feedback-section-heading { display: flex; align-items: flex-start; gap: 12px; margin-bottom: 16px; }
.feedback-section-heading > span { display: grid; flex: none; place-items: center; width: 32px; height: 32px; border-radius: 9px; background: color-mix(in srgb, var(--color-brand-action) 12%, var(--color-surface)); color: var(--color-brand-action); font-size: 12px; font-weight: 800; }
.feedback-section-heading h3 { margin: 2px 0 4px; font-size: 17px; }
.feedback-section-heading p { margin: 0; color: var(--color-text-muted); font-size: 13px; }
.feedback-choices { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; }
.feedback-choice { display: flex; align-items: center; justify-content: space-between; gap: 14px; min-width: 0; padding: 15px; border: 1px solid var(--color-border); border-radius: 12px; background: var(--color-background); }
.feedback-choice strong, .feedback-choice small { display: block; }
.feedback-choice strong { overflow-wrap: anywhere; font-size: 14px; }
.feedback-choice small { margin-top: 4px; color: var(--color-text-muted); font-size: 12px; }
.feedback-action { flex: none; display: inline-flex; align-items: center; justify-content: center; min-height: 40px; padding: 8px 12px; border: 1px solid var(--color-border-strong); border-radius: 9px; background: var(--color-surface); color: var(--color-text); font: inherit; font-size: 12px; font-weight: 700; text-decoration: none; cursor: pointer; }
.feedback-action.primary { border-color: var(--color-brand-action); background: var(--color-brand-action); color: #fff; }
.feedback-action:hover { filter: brightness(.94); }
.feedback-action:focus-visible { outline: 3px solid var(--color-brand-action); outline-offset: 2px; }
.feedback-pending { color: var(--color-text-muted); font-size: 12px; }
.feedback-delivery { padding-top: 22px; border-top: 1px solid var(--color-border); }
@media (max-width: 760px) { .feedback-choices { grid-template-columns: 1fr; } }
@media (max-width: 600px) { .order-feedback-head, .order-feedback-body { padding-inline: 18px; } .feedback-choice { align-items: flex-start; flex-direction: column; } }
</style>
