<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import apiClient from '@/api/client'

type Period = 'today' | 'week' | 'month'
interface Earning {
    order_id: number
    code: string
    order_type: 'ONLINE' | 'TAKEAWAY'
    actual_distance_km: string | null
    billable_distance_km: string
    rate_per_km: number
    amount: number
    earned_at: string
}
interface EarningsResponse {
    data: { data: Earning[]; current_page: number; last_page: number }
    summary: { order_count: number; total_amount: number }
}

const period = ref<Period>('month')
const periodOptions: { value: Period; label: string }[] = [
    { value: 'today', label: 'Hôm nay' },
    { value: 'week', label: 'Tuần này' },
    { value: 'month', label: 'Tháng này' },
]
const page = ref(1)
const rows = ref<Earning[]>([])
const lastPage = ref(1)
const summary = ref({ order_count: 0, total_amount: 0 })
const loading = ref(false)
const error = ref('')

const numberFormat = new Intl.NumberFormat('vi-VN')
const distanceFormat = new Intl.NumberFormat('vi-VN', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
const dayFormat = new Intl.DateTimeFormat('vi-VN', { day: '2-digit', month: '2-digit', year: 'numeric' })
const timeFormat = new Intl.DateTimeFormat('vi-VN', { hour: '2-digit', minute: '2-digit' })
const money = (amount: number) => `${numberFormat.format(amount)} đ`
const dateKey = (date: Date) => `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`
const selectedRange = computed(() => {
    const { from, to } = dates()
    return `${from.split('-').reverse().join('/')} – ${to.split('-').reverse().join('/')}`
})

function dates() {
    const now = new Date()
    const from = new Date(now)
    if (period.value === 'week') from.setDate(now.getDate() - ((now.getDay() + 6) % 7))
    if (period.value === 'month') from.setDate(1)
    return { from: dateKey(from), to: dateKey(now) }
}

async function load(nextPage = 1) {
    if (loading.value) return
    loading.value = true
    error.value = ''
    try {
        const response = await apiClient.get<EarningsResponse>('/staff/deliveries/earnings', {
            params: { ...dates(), page: nextPage },
        })
        rows.value = response.data.data.data
        page.value = response.data.data.current_page
        lastPage.value = response.data.data.last_page
        summary.value = response.data.summary
    } catch {
        error.value = 'Chưa tải được thu nhập. Vui lòng thử lại.'
    } finally {
        loading.value = false
    }
}

function changePeriod(value: Period) {
    if (loading.value || period.value === value) return
    period.value = value
    page.value = 1
    void load(1)
}

onMounted(() => { void load() })
</script>

<template>
    <section class="earnings-page" aria-labelledby="earnings-title">
        <header class="earnings-heading">
            <div>
                <h1 id="earnings-title">Thu nhập giao hàng</h1>
                <p>Theo dõi tiền công và xem lại từng chuyến giao đã hoàn tất.</p>
            </div>
            <button class="earnings-button" type="button" :disabled="loading" @click="load(page)">{{ loading ? 'Đang tải…' : 'Làm mới' }}</button>
        </header>

        <div class="earnings-toolbar">
            <div class="earnings-periods" role="group" aria-label="Khoảng thời gian">
                <button v-for="option in periodOptions" :key="option.value" type="button" :disabled="loading"
                    :aria-pressed="period === option.value" @click="changePeriod(option.value)">{{ option.label }}</button>
            </div>
            <p class="earnings-range">{{ selectedRange }}</p>
        </div>

        <div v-if="error" class="earnings-error" role="alert">
            <div><strong>Chưa thể hiển thị thu nhập</strong><p>{{ error }}</p></div>
            <button class="earnings-button" type="button" @click="load(page)">Thử lại</button>
        </div>
        <div v-else-if="loading" class="earnings-loading" role="status" aria-live="polite">
            <p>Đang tải thu nhập và chi tiết đơn giao…</p>
            <div class="earnings-skeleton-summary" aria-hidden="true"><span></span><span></span></div>
            <div class="earnings-skeleton-rows" aria-hidden="true"><span v-for="index in 4" :key="index"></span></div>
        </div>
        <template v-else>
            <dl class="earnings-summary" aria-label="Tổng kết thu nhập trong khoảng thời gian đã chọn">
                <div class="earnings-total">
                    <dt>Tổng tiền công</dt>
                    <dd class="earnings-value">{{ money(summary.total_amount) }}</dd>
                    <dd class="earnings-summary-note">Tiền công được ghi nhận trong khoảng thời gian đã chọn</dd>
                </div>
                <div class="earnings-count">
                    <dt>Đơn giao hoàn tất</dt>
                    <dd class="earnings-value">{{ numberFormat.format(summary.order_count) }} <span>đơn</span></dd>
                    <dd class="earnings-summary-note">Tổng số đơn có ghi nhận tiền công</dd>
                </div>
            </dl>

            <section class="earnings-history" aria-labelledby="earnings-history-title">
                <header class="earnings-history-heading">
                    <div><h2 id="earnings-history-title">Chi tiết từng đơn</h2><p>Tiền công của từng chuyến giao, theo thời gian mới nhất.</p></div>
                    <span class="earnings-order-count">{{ numberFormat.format(summary.order_count) }} đơn</span>
                </header>

                <div v-if="!rows.length" class="earnings-empty" role="status">
                    <h3>Chưa có thu nhập trong khoảng này</h3>
                    <p>Tiền công sẽ hiển thị sau khi bạn hoàn tất giao đơn. Bạn cũng có thể chọn khoảng thời gian khác để xem lại.</p>
                    <RouterLink class="earnings-button" to="/staff/shipper">Xem đơn giao</RouterLink>
                </div>
                <table v-else class="earnings-table">
                    <caption class="earnings-sr-only">Bảng tiền công giao hàng từ {{ selectedRange }}</caption>
                    <thead><tr><th scope="col">Đơn hàng</th><th scope="col">Giao hoàn tất</th><th scope="col" class="earnings-numeric">Quãng đường thực</th><th scope="col" class="earnings-numeric">Quãng đường tính công</th><th scope="col" class="earnings-numeric">Đơn giá / km</th><th scope="col" class="earnings-numeric">Tiền công</th></tr></thead>
                    <tbody><tr v-for="row in rows" :key="row.order_id">
                        <td class="earnings-order-cell" data-label="Đơn hàng"><strong>{{ row.code }}</strong><span>{{ row.order_type === 'TAKEAWAY' ? 'Mang đi' : 'Giao tận nơi' }}</span></td>
                        <td data-label="Giao hoàn tất"><strong>{{ dayFormat.format(new Date(row.earned_at)) }}</strong><span>{{ timeFormat.format(new Date(row.earned_at)) }}</span></td>
                        <td class="earnings-numeric" data-label="Quãng đường thực">{{ row.actual_distance_km === null ? 'Chưa ghi nhận' : `${distanceFormat.format(Number(row.actual_distance_km))} km` }}</td>
                        <td class="earnings-numeric" data-label="Quãng đường tính công">{{ distanceFormat.format(Number(row.billable_distance_km)) }} km</td>
                        <td class="earnings-numeric" data-label="Đơn giá / km">{{ money(row.rate_per_km) }}</td>
                        <td class="earnings-numeric earnings-amount" data-label="Tiền công"><strong>{{ money(row.amount) }}</strong></td>
                    </tr></tbody>
                </table>

                <nav v-if="lastPage > 1" class="earnings-pagination" aria-label="Phân trang thu nhập">
                    <span>Trang {{ page }} / {{ lastPage }}</span>
                    <div><button class="earnings-button" type="button" :disabled="page <= 1" @click="load(page - 1)">Trang trước</button><button class="earnings-button" type="button" :disabled="page >= lastPage" @click="load(page + 1)">Trang sau</button></div>
                </nav>
            </section>
            <p class="earnings-footnote">Số tiền hiển thị là tiền công giao hàng, không bao gồm tiền hàng thu hộ.</p>
        </template>
    </section>
</template>

<style scoped>
.earnings-page {
    --earnings-body-size: 16px;
    --earnings-title-size: 28px;
    --earnings-section-size: 20px;
    --earnings-value-size: 40px;
    display: grid;
    gap: 24px;
    width: 100%;
    max-width: 1360px;
    min-width: 0;
    margin-inline: auto;
    color: var(--color-text);
    font: var(--earnings-body-size) / 1.6 var(--font-family-base);
}
.earnings-page h1, .earnings-page h2, .earnings-page h3, .earnings-page p, .earnings-page dl, .earnings-page dd { margin: 0; }
.earnings-page h1 { font: 800 var(--earnings-title-size) / 1.3 var(--font-display); }
.earnings-page h2, .earnings-page h3 { font: 700 var(--earnings-section-size) / 1.4 var(--font-display); }
.earnings-heading, .earnings-toolbar, .earnings-history-heading { display: flex; align-items: center; justify-content: space-between; gap: 20px; }
.earnings-heading p, .earnings-history-heading p { margin-top: 8px; color: var(--color-text-muted); }
.earnings-button, .earnings-periods button { min-height: 44px; padding: 10px 18px; border: 0; border-radius: 10px; font: 600 var(--earnings-body-size) / 1.5 var(--font-family-base); cursor: pointer; }
.earnings-button { display: inline-flex; align-items: center; justify-content: center; color: var(--color-brand-ink); background: var(--color-background-alt); text-decoration: none; white-space: nowrap; }
.earnings-button:hover { background: var(--color-background-deep); }
.earnings-button:active, .earnings-periods button:active { transform: translateY(1px); }
.earnings-button:disabled, .earnings-periods button:disabled { opacity: .55; cursor: default; transform: none; }
.earnings-button:focus-visible, .earnings-periods button:focus-visible { outline: 3px solid var(--color-brand-ink); outline-offset: 3px; }
.earnings-toolbar { flex-wrap: wrap; padding-block: 4px; }
.earnings-periods { display: flex; flex-wrap: wrap; gap: 4px; background: var(--color-background-alt); padding: 4px; border-radius: 12px; }
.earnings-periods button { color: var(--color-text-muted); background: transparent; }
.earnings-periods button:hover { color: var(--color-brand-ink); background: var(--color-background-deep); }
.earnings-periods button[aria-pressed="true"] { color: var(--color-surface); background: var(--color-brand-ink); }
.earnings-range { color: var(--color-text-muted); font-variant-numeric: tabular-nums; }
.earnings-summary { display: grid; grid-template-columns: 1.5fr 1fr; border-radius: 20px; overflow: hidden; background: var(--color-surface); }
.earnings-summary > div { display: grid; align-content: center; gap: 8px; padding: 28px 32px; min-width: 0; }
.earnings-total { color: var(--color-brand-muted-inverse); background: var(--color-brand-dark); }
.earnings-total .earnings-value { color: var(--color-text-inverse); }
.earnings-count dt, .earnings-count .earnings-summary-note { color: var(--color-text-muted); }
.earnings-value { color: var(--color-brand-ink); font: 800 var(--earnings-value-size) / 1.35 var(--font-display); font-variant-numeric: tabular-nums; overflow-wrap: anywhere; }
.earnings-value span { font: 600 var(--earnings-body-size) / 1.5 var(--font-family-base); }
.earnings-history { min-width: 0; overflow: hidden; border-radius: 20px; background: var(--color-surface); }
.earnings-history-heading { padding: 24px; }
.earnings-order-count { color: var(--color-brand-ink); background: var(--color-background-alt); border-radius: 8px; padding: 6px 12px; white-space: nowrap; font-variant-numeric: tabular-nums; }
.earnings-table { width: 100%; border-collapse: collapse; text-align: left; font-size: var(--earnings-body-size); }
.earnings-table th { background: var(--color-background-alt); color: var(--color-text-muted); font-weight: 600; padding: 14px 20px; }
.earnings-table td { padding: 20px; vertical-align: middle; border-bottom: 1px solid var(--color-border); overflow-wrap: anywhere; }
.earnings-table tbody tr:last-child td { border-bottom: 0; }
.earnings-table tbody tr:hover { background: var(--color-background); }
.earnings-table td strong { font-weight: 600; }
.earnings-table td span { display: block; margin-top: 4px; color: var(--color-text-muted); }
.earnings-numeric { text-align: right; font-variant-numeric: tabular-nums; }
.earnings-amount { color: var(--color-brand-ink); }
.earnings-table .earnings-amount strong { font-weight: 800; white-space: nowrap; }
.earnings-empty { display: grid; justify-items: center; gap: 16px; padding: 48px 24px; text-align: center; }
.earnings-empty p { color: var(--color-text-muted); max-width: 52ch; }
.earnings-empty .earnings-button { margin-top: 4px; }
.earnings-pagination { display: flex; justify-content: space-between; align-items: center; gap: 16px; padding: 20px 24px; border-top: 1px solid var(--color-border); color: var(--color-text-muted); }
.earnings-pagination > div { display: flex; gap: 8px; }
.earnings-footnote { color: var(--color-text-muted); }
.earnings-error { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 16px; padding: 24px; border-radius: 16px; color: var(--status-error-text); background: var(--status-error-bg); }
.earnings-error p { margin-top: 6px; }
.earnings-loading { display: grid; gap: 24px; min-height: 380px; color: var(--color-text-muted); }
.earnings-skeleton-summary { display: grid; grid-template-columns: 1.5fr 1fr; gap: 16px; }
.earnings-skeleton-summary span { min-height: 160px; border-radius: 20px; background: var(--color-background-alt); }
.earnings-skeleton-rows { display: grid; gap: 12px; }
.earnings-skeleton-rows span { height: 48px; border-radius: 10px; background: var(--color-background-alt); }
.earnings-sr-only { position: absolute; width: 1px; height: 1px; padding: 0; margin: -1px; overflow: hidden; clip-path: inset(50%); white-space: nowrap; }
@media (max-width: 1100px) {
    .earnings-table, .earnings-table tbody { display: block; }
    .earnings-table thead { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); }
    .earnings-table tr { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 20px; padding: 24px; border-bottom: 1px solid var(--color-border); }
    .earnings-table tr:last-child { border-bottom: 0; }
    .earnings-table td { display: block; text-align: left; padding: 0; border: 0; }
    .earnings-table td::before { content: attr(data-label); display: block; margin-bottom: 6px; color: var(--color-text-muted); font-weight: 400; }
    .earnings-table .earnings-order-cell { grid-column: 1 / -1; }
    .earnings-table .earnings-order-cell::before { display: none; }
    .earnings-order-cell strong { font-size: var(--earnings-section-size); }
    .earnings-table .earnings-amount { display: flex; grid-column: 1 / -1; justify-content: space-between; gap: 16px; padding-top: 16px; border-top: 1px solid var(--color-border); }
    .earnings-table .earnings-amount::before { margin: 0; }
}
@media (max-width: 700px) {
    .earnings-page { --earnings-title-size: 24px; --earnings-value-size: 32px; gap: 20px; }
    .earnings-heading { align-items: flex-start; flex-direction: column; gap: 16px; }
    .earnings-toolbar { align-items: stretch; gap: 12px; }
    .earnings-periods { width: 100%; display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); }
    .earnings-periods button { min-width: 0; padding-inline: 2px; white-space: nowrap; }
    .earnings-range { width: 100%; }
    .earnings-summary { grid-template-columns: minmax(0, 1fr); }
    .earnings-summary > div { padding: 24px; }
    .earnings-history-heading { padding: 20px; flex-wrap: wrap; }
    .earnings-table tr { padding: 20px; gap: 16px; }
    .earnings-pagination { padding: 20px; flex-wrap: wrap; }
    .earnings-pagination > div { flex-wrap: wrap; }
    .earnings-pagination .earnings-button { padding-inline: 12px; }
    .earnings-empty { padding: 28px 20px 36px; }
    .earnings-skeleton-summary { grid-template-columns: minmax(0, 1fr); }
}
</style>
