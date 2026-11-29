import { computed, ref, shallowRef, watch } from 'vue'
import { isAxiosError } from 'axios'
import { getShipperLocation, type ShipperLocationInfo } from '@/api/orders'
import type { OrderStatus } from '@/types/orders'
import { useRealtimeRefresh } from './useRealtimeRefresh'

export function useShipperTracking(orderId: () => string | null) {
    const lastLocation = shallowRef<ShipperLocationInfo | null>(null)
    const status = ref<OrderStatus | null>(null)
    const failed = ref(false)
    const loading = ref(false)
    const denied = ref(false)
    let pending: AbortController | null = null

    const enabled = () => !!orderId() && !denied.value && (status.value === null || status.value === 'DELIVERING')
    const location = computed(() => lastLocation.value && {
        ...lastLocation.value,
        is_fresh: lastLocation.value.is_fresh && !failed.value,
    })

    async function refresh() {
        const id = orderId()
        if (!id || pending || !enabled()) return
        const request = new AbortController()
        pending = request
        loading.value = true
        try {
            const result = await getShipperLocation(id, request.signal)
            if (request.signal.aborted) return
            lastLocation.value = result.location
            status.value = result.status
            failed.value = false
        } catch (error) {
            if (request.signal.aborted) return
            failed.value = true
            if (isAxiosError(error) && [401, 403, 404].includes(error.response?.status ?? 0)) {
                lastLocation.value = null
                denied.value = true
            }
        } finally {
            if (pending === request) {
                pending = null
                loading.value = false
            }
        }
    }

    watch(orderId, (id, _, onCleanup) => {
        lastLocation.value = null
        status.value = null
        failed.value = false
        denied.value = false
        loading.value = false
        onCleanup(() => {
            pending?.abort()
            pending = null
        })
        if (id) void refresh()
    }, { immediate: true, flush: 'sync' })

    useRealtimeRefresh(refresh, enabled, 10_000)
    return { location, status, failed, loading, refresh }
}
