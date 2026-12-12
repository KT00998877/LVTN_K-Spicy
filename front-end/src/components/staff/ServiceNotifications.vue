<template>
    <div class="service-bell" @keydown.escape="open = false">
        <button
            type="button"
            class="bell-button"
            :aria-label="`Món chờ bưng, ${items.length} món`"
            aria-haspopup="dialog"
            :aria-expanded="open"
            @click="open = !open"
        >
            <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                <path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9M10 21h4" />
            </svg>
            <span v-if="items.length" class="count">{{ items.length > 99 ? '99+' : items.length }}</span>
        </button>

        <div v-if="open" class="bell-backdrop" aria-hidden="true" @click="open = false"></div>
        <section v-if="open" class="bell-panel" role="dialog" aria-label="Món chờ bưng">
            <header>
                <h3>Món đã xong</h3>
                <button type="button" class="plain-button" aria-label="Đóng" @click="open = false">✕</button>
            </header>
            <p v-if="error" role="alert" class="error">{{ error }}</p>
            <p v-if="!items.length" class="empty">Chưa có món nào chờ bưng.</p>
            <div v-else class="alerts-list">
                <RouterLink
                    v-for="item in items"
                    :key="item.id"
                    :to="'/staff/waiter/orders/' + item.order_id"
                    :class="{ overdue: isOverdue(item) }"
                    @click="open = false"
                >
                    <strong>Bàn {{ item.table_code }} · {{ item.quantity }} × {{ item.name }}</strong>
                    <span>{{ item.order_code }} · {{ waitMinutes(item) }} phút chờ{{ item.reminded_at ? ' · Bếp đã nhắc' : '' }} · Xem đơn / Bưng món</span>
                </RouterLink>
            </div>
        </section>
    </div>
</template>

<script setup lang="ts">
import { useRealtimeRefresh } from '@/composables/useRealtimeRefresh'
import { onMounted, onUnmounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import apiClient from '@/api/client'
import { useToast } from '@/composables/useStaffUtils'
interface ReadyItem { id: number; order_id: number; order_code: string; table_code: string; name: string; quantity: number; ready_at: string | null; reminded_at: string | null }
const items = ref<ReadyItem[]>([])
const open = ref(false)
const error = ref('')
const clock = ref(Date.now())
const toast = useToast()
let stopped = false
let inFlight = false
const seen = new Map<number, string>()
function waitMinutes(item: ReadyItem) { return Math.max(0, Math.floor((clock.value - Date.parse(item.ready_at ?? '')) / 60000)) || 0 }
function isOverdue(item: ReadyItem) { return waitMinutes(item) >= 5 }
async function poll() {
    if (stopped || inFlight) return
    inFlight = true
    try {
        const response = await apiClient.get<{ data: ReadyItem[] }>('/staff/service-notifications')
        if (stopped) return
        clock.value = Date.now()
        items.value = response.data.data.filter(item => !!item.table_code)
        error.value = ''
        const changed = items.value.filter(item => seen.get(item.id) !== (item.reminded_at ?? item.ready_at ?? 'ready'))
        if (changed.length) {
            const first = changed[0]!
            const label = 'Bàn ' + first.table_code
            toast.warning((first.reminded_at ? 'Bếp nhắc bưng món: ' : 'Món đã xong: ') + label + ' · ' + first.name + (changed.length > 1 ? ' và ' + (changed.length - 1) + ' món khác' : ''), 7000)
        }
        for (const item of items.value) seen.set(item.id, item.reminded_at ?? item.ready_at ?? 'ready')
        for (const id of seen.keys()) if (!items.value.some(item => item.id === id)) seen.delete(id)
    } catch {
        if (!stopped) error.value = 'Chưa cập nhật được thông báo bếp. Đang kết nối lại…'
    } finally {
        inFlight = false
    }
}
onMounted(() => { void poll() })
onUnmounted(() => { stopped = true })
useRealtimeRefresh(poll)
</script>

<style scoped>
.service-bell { position: relative; display: flex; align-items: center; }
.bell-button { position: relative; display: flex; align-items: center; justify-content: center; min-width: 42px; min-height: 42px; border: 1.5px solid var(--color-gray-200); border-radius: var(--radius-md); background: var(--color-surface); color: var(--color-charcoal-black); cursor: pointer; transition: background var(--dur-fast) var(--ease-out), border-color var(--dur-fast) var(--ease-out); }
.bell-button:hover { background: var(--color-gray-100); border-color: var(--color-gray-300); }
.count { position: absolute; top: -6px; right: -6px; min-width: 18px; padding: 1px 5px; border-radius: 12px; background: var(--color-chili-red); color: #fff; font-size: 11px; font-weight: 700; line-height: 16px; text-align: center; }
.bell-backdrop { position: fixed; inset: 0; z-index: 90; }
.bell-panel { position: absolute; top: calc(100% + 8px); right: 0; z-index: 100; width: min(400px, calc(100vw - 32px)); max-height: min(480px, calc(100vh - 120px)); overflow-y: auto; padding: 16px; background: var(--color-surface); border: 1px solid var(--color-gray-200); border-radius: var(--radius-lg); box-shadow: var(--shadow-lg); }
header { display: flex; align-items: center; justify-content: space-between; gap: 12px; }
h3 { margin: 0; font-size: 16px; font-weight: 700; color: var(--color-charcoal-black); }
.plain-button { border: 0; background: transparent; color: var(--color-gray-500); cursor: pointer; min-width: 32px; min-height: 32px; border-radius: var(--radius-sm); }
.plain-button:hover { background: var(--color-gray-100); }
.error { color: var(--color-error); font-size: 13px; }
.empty { color: var(--color-gray-500); font-size: 13px; margin: 12px 0 0; }
.alerts-list { display: grid; gap: 8px; margin-top: 12px; }
.alerts-list a { display: flex; flex-direction: column; gap: 5px; background: #ecfdf5; border: 1px solid #86efac; padding: 10px 12px; border-radius: var(--radius-md); color: #166534; text-decoration: none; font-size: 13px; }
.alerts-list a:hover { filter: brightness(.97); }
.alerts-list a.overdue { border-color: #fb923c; background: #fff7ed; color: #9a3412; }
.alerts-list span { color: var(--color-gray-500); font-size: 12px; }
a:focus-visible, button:focus-visible { outline: 2px solid var(--color-chili-red); outline-offset: 2px; }
</style>
