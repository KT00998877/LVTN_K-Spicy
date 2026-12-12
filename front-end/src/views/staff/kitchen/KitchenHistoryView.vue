<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { staffKitchen, type KitchenHistory } from '@/api/staff'

const dateFormat = new Intl.DateTimeFormat('sv-SE', { timeZone: 'Asia/Ho_Chi_Minh', year: 'numeric', month: '2-digit', day: '2-digit' })
const timeFormat = new Intl.DateTimeFormat('vi-VN', { timeZone: 'Asia/Ho_Chi_Minh', day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' })
const numberFormat = new Intl.NumberFormat('vi-VN', { maximumFractionDigits: 3 })
const today = dateFormat.format(new Date())
const from = ref(today)
const to = ref(today)
const report = ref<KitchenHistory | null>(null)
const loading = ref(false)
const error = ref('')

function daysAgo(days: number): string {
    const date = new Date(`${today}T12:00:00+07:00`)
    date.setUTCDate(date.getUTCDate() - days)
    return dateFormat.format(date)
}

const presets = [
    { label: 'Hôm nay', from: today, to: today },
    { label: 'Hôm qua', from: daysAgo(1), to: daysAgo(1) },
    { label: '7 ngày qua', from: daysAgo(6), to: today },
    { label: 'Tháng này', from: `${today.slice(0, 7)}-01`, to: today },
]
const statuses = {
    PENDING: 'Chờ chế biến lại', PREPARING: 'Đang chế biến', READY: 'Đã hoàn thành', SERVED: 'Đã phục vụ', CANCELLED: 'Đã hủy',
}
const orderTypes = { DINE_IN: 'Tại bàn', COUNTER: 'Tại quầy', ONLINE: 'Giao hàng', TAKEAWAY: 'Mang đi' }
const unitTotals = computed(() => {
    const totals = new Map<string, number>()
    for (const ingredient of report.value?.ingredients ?? []) {
        totals.set(ingredient.unit, (totals.get(ingredient.unit) ?? 0) + ingredient.used_quantity)
    }
    return Array.from(totals, ([unit, quantity]) => ({ unit, quantity }))
})

function formatTime(value: string | null): string {
    return value ? timeFormat.format(new Date(value)) : '—'
}

function formatDate(value: string): string {
    return value.split('-').reverse().join('/')
}

async function load(page = 1, start = from.value, end = to.value): Promise<void> {
    if (loading.value) return
    if (!start || !end || start > end) {
        error.value = 'Vui lòng chọn ngày kết thúc từ ngày bắt đầu trở đi.'
        return
    }
    loading.value = true
    error.value = ''
    try {
        report.value = await staffKitchen.history(start, end, page)
    } catch {
        error.value = 'Không tải được lịch sử chế biến. Vui lòng thử lại.'
    } finally {
        loading.value = false
    }
}

function choosePreset(preset: typeof presets[number]): void {
    from.value = preset.from
    to.value = preset.to
    void load()
}

function changePage(page: number): void {
    if (report.value) void load(page, report.value.period.from, report.value.period.to)
}

onMounted(() => load())
</script>

<template>
    <section class="history-page" aria-label="Lịch sử chế biến">
        <header class="page-intro">
            <div>
                <h2>Lịch sử chế biến</h2>
                <p>Xem các món bếp đã làm và tổng nguyên liệu đã sử dụng trong khoảng thời gian bạn chọn.</p>
            </div>
            <button class="button button-secondary" type="button" :disabled="loading" @click="load()">Làm mới</button>
        </header>

        <form class="filters" @submit.prevent="load()">
            <div class="presets" role="group" aria-label="Chọn nhanh thời gian">
                <button v-for="preset in presets" :key="preset.label" class="preset" type="button"
                    :aria-pressed="from === preset.from && to === preset.to" :disabled="loading" @click="choosePreset(preset)">
                    {{ preset.label }}
                </button>
            </div>
            <div class="date-fields">
                <label for="history-from">Từ ngày
                    <input id="history-from" v-model="from" type="date" required :disabled="loading" aria-describedby="history-date-help" />
                </label>
                <label for="history-to">Đến ngày
                    <input id="history-to" v-model="to" type="date" required :min="from" :disabled="loading" aria-describedby="history-date-help" />
                </label>
                <button class="button button-primary" type="submit" :disabled="loading">{{ loading ? 'Đang tải…' : 'Xem lịch sử' }}</button>
            </div>
            <p id="history-date-help" class="muted">Theo ngày bắt đầu chế biến; món xác nhận xong trực tiếp tính theo giờ hoàn thành. Giờ Việt Nam (UTC+7).</p>
        </form>

        <div v-if="error" class="feedback" role="alert">
            <p>{{ error }}</p>
            <button class="button button-secondary" type="button" @click="load()">Thử lại</button>
        </div>
        <div v-else-if="loading" class="loading-state" role="status" aria-live="polite">
            <p>Đang tải lịch sử và thống kê nguyên liệu…</p>
            <div class="loading-lines" aria-hidden="true"><span></span><span></span><span></span></div>
        </div>
        <template v-else-if="report">
            <p class="period" role="status">Kết quả từ <strong>{{ formatDate(report.period.from) }}</strong> đến <strong>{{ formatDate(report.period.to) }}</strong></p>
            <dl class="summary">
                <div><dt>Tổng số phần món</dt><dd>{{ numberFormat.format(report.summary.total_quantity) }}</dd><dd class="summary-note">{{ numberFormat.format(report.summary.total_orders) }} đơn hàng</dd></div>
                <div><dt>Đã hoàn thành</dt><dd>{{ numberFormat.format(report.summary.completed_quantity) }}</dd><dd class="summary-note">{{ numberFormat.format(report.summary.preparing_quantity) }} đang làm · {{ numberFormat.format(report.summary.cancelled_quantity) }} đã hủy</dd></div>
                <div><dt>Nguyên liệu đã dùng</dt><dd>{{ numberFormat.format(report.summary.ingredient_count) }} <span>loại</span></dd><dd class="summary-note">Đã trừ lượng hoàn kho</dd></div>
            </dl>

            <div class="data-layout">
                <section class="data-panel" aria-labelledby="history-title">
                    <header class="panel-heading"><h3 id="history-title">Chi tiết chế biến</h3><span class="muted">{{ numberFormat.format(report.history.total) }} lượt món</span></header>
                    <div v-if="!report.history.data.length" class="empty-state" role="status">
                        <strong>Chưa có lịch sử chế biến</strong><p>Không có món được chế biến trong khoảng thời gian này. Hãy chọn khoảng thời gian khác.</p>
                    </div>
                    <table v-else class="history-table">
                        <caption class="sr-only">Các món được chế biến trong khoảng thời gian đã chọn</caption>
                        <thead><tr><th scope="col">Món / Số phần</th><th scope="col">Đơn hàng</th><th scope="col">Bắt đầu</th><th scope="col">Hoàn thành</th><th scope="col">Trạng thái</th></tr></thead>
                        <tbody>
                            <tr v-for="item in report.history.data" :key="item.id">
                                <td data-label="Món / Số phần" class="dish-cell"><strong>{{ item.item_name }}</strong><span class="muted">{{ item.quantity }} phần</span><span v-for="(topping, index) in item.toppings" :key="index" class="muted">+ {{ topping.name || 'Topping' }} × {{ topping.quantity }} / phần</span></td>
                                <td data-label="Đơn hàng"><strong class="order-code">{{ item.order.code }}</strong><span class="muted">{{ item.order.table_code ? `Bàn ${item.order.table_code}` : orderTypes[item.order.order_type] }}</span></td>
                                <td data-label="Bắt đầu" class="time-cell">{{ formatTime(item.started_at) }}</td>
                                <td data-label="Hoàn thành" class="time-cell">{{ formatTime(item.ready_at) }}</td>
                                <td data-label="Trạng thái"><span class="status" :class="`status-${item.status.toLowerCase()}`">{{ statuses[item.status] }}</span></td>
                            </tr>
                        </tbody>
                    </table>
                    <nav v-if="report.history.last_page > 1" class="pagination" aria-label="Phân trang lịch sử">
                        <button class="button button-secondary" type="button" :disabled="report.history.current_page <= 1" @click="changePage(report.history.current_page - 1)">Trước</button>
                        <span>Trang {{ report.history.current_page }} / {{ report.history.last_page }}</span>
                        <button class="button button-secondary" type="button" :disabled="report.history.current_page >= report.history.last_page" @click="changePage(report.history.current_page + 1)">Sau</button>
                    </nav>
                </section>

                <section class="data-panel ingredients-panel" aria-labelledby="ingredients-title">
                    <header class="panel-heading"><h3 id="ingredients-title">Nguyên liệu đã sử dụng</h3></header>
                    <p class="panel-note muted">Tổng của toàn bộ khoảng thời gian đã chọn, gồm nguyên liệu của topping.</p>
                    <div v-if="!report.ingredients.length" class="empty-state" role="status"><strong>Chưa ghi nhận tiêu hao</strong><p>Chưa có nguyên liệu xuất dùng cho các món trong khoảng thời gian này.</p></div>
                    <template v-else>
                        <table class="ingredients-table">
                            <caption class="sr-only">Tổng lượng sử dụng theo từng nguyên liệu</caption>
                            <thead><tr><th scope="col">Nguyên liệu</th><th scope="col" class="numeric">Đã dùng</th><th scope="col">Đơn vị</th></tr></thead>
                            <tbody><tr v-for="ingredient in report.ingredients" :key="ingredient.ingredient_id"><td><strong>{{ ingredient.name }}</strong><span class="muted">{{ ingredient.code }}</span></td><td class="numeric">{{ numberFormat.format(ingredient.used_quantity) }}</td><td>{{ ingredient.unit }}</td></tr></tbody>
                        </table>
                        <div class="unit-totals"><strong>Tổng theo đơn vị</strong><dl><div v-for="total in unitTotals" :key="total.unit"><dt>{{ total.unit }}</dt><dd>{{ numberFormat.format(total.quantity) }}</dd></div></dl></div>
                    </template>
                    <p class="panel-note muted">Lượng xuất kho thực tế sau khi trừ hoàn kho. Các món cũ chưa có ghi nhận xuất kho sẽ chưa có số liệu nguyên liệu.</p>
                </section>
            </div>
        </template>
    </section>
</template>

<style scoped>
.history-page { display: grid; gap: 24px; max-width: 1600px; margin-inline: auto; color: var(--color-text); font-size: 16px; line-height: 1.6; }
.page-intro, .panel-heading { display: flex; align-items: center; justify-content: space-between; gap: 16px; }
h2, h3, p, dl, dd { margin: 0; }
h2 { font-size: 28px; line-height: 1.3; }
h3 { font-size: 20px; line-height: 1.4; }
.page-intro p { color: var(--color-text-muted); margin-top: 8px; max-width: 70ch; }
.muted { color: var(--color-text-muted); }
.filters { display: grid; gap: 16px; padding: 24px; background: var(--color-surface); border-radius: 16px; }
.presets { display: flex; flex-wrap: wrap; gap: 8px; }
.button, .preset, input { min-height: 44px; border-radius: 8px; font: inherit; }
.button, .preset { cursor: pointer; padding: 8px 16px; border: 0; font-weight: 600; }
.button { white-space: nowrap; }
.button-primary { background: var(--color-brand-action); color: var(--color-text-inverse); }
.button-primary:hover { background: var(--color-brand-action-hover); }
.button-secondary, .preset { background: var(--color-background-alt); color: var(--color-brand-ink); }
.button-secondary:hover, .preset:hover { background: var(--color-background-deep); }
.preset[aria-pressed="true"] { background: var(--color-brand-ink); color: var(--color-surface); }
.button:active, .preset:active { transform: translateY(1px); }
.button:disabled, .preset:disabled { opacity: .6; cursor: default; transform: none; }
.button:focus-visible, .preset:focus-visible, input:focus-visible { outline: 3px solid var(--color-brand-ink); outline-offset: 3px; }
.date-fields { display: flex; flex-wrap: wrap; align-items: flex-end; gap: 16px; }
label { display: grid; gap: 6px; font-weight: 600; flex: 0 1 240px; min-width: 0; }
input { width: 100%; min-width: 0; padding: 8px 12px; border: 1px solid var(--color-border-strong); color: var(--color-text); background: var(--color-surface); box-sizing: border-box; }
.period { color: var(--color-text-muted); }
.summary { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 24px; padding-block: 4px 16px; border-bottom: 1px solid var(--color-border); }
.summary dt { color: var(--color-text-muted); }
.summary dd { font-size: 36px; font-weight: 800; font-variant-numeric: tabular-nums; color: var(--color-brand-ink); line-height: 1.5; }
.summary .summary-note { color: var(--color-text-muted); font-size: 16px; font-weight: 400; }
.summary dd span { font-size: 16px; font-weight: 600; }
.data-layout { display: grid; grid-template-columns: minmax(0, 1.8fr) minmax(340px, 1fr); align-items: start; gap: 24px; }
.data-panel { min-width: 0; background: var(--color-surface); border-radius: 16px; overflow: hidden; }
.panel-heading { padding: 20px; flex-wrap: wrap; }
.panel-note { padding: 0 20px 20px; }
table { width: 100%; border-collapse: collapse; text-align: left; font-size: 16px; }
th { padding: 12px; color: var(--color-text-muted); background: var(--color-background-alt); font-weight: 600; }
td { padding: 16px 12px; border-bottom: 1px solid var(--color-border); vertical-align: top; overflow-wrap: anywhere; }
td strong { display: block; font-weight: 600; }
td .muted { display: block; margin-top: 4px; }
tbody tr:hover { background: var(--color-background); }
.time-cell { font-variant-numeric: tabular-nums; }
.order-code { word-break: normal; overflow-wrap: normal; }
.numeric { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
.status { display: inline-block; padding: 4px 8px; border-radius: 8px; font-weight: 600; background: var(--color-background-alt); color: var(--color-text); }
.status-ready, .status-served { color: var(--status-success-text); background: var(--status-success-bg); }
.status-preparing { color: var(--status-warning-text); background: var(--status-warning-bg); }
.status-cancelled { color: var(--status-error-text); background: var(--status-error-bg); }
.unit-totals { padding: 20px; background: var(--color-background-alt); margin: 20px; border-radius: 8px; }
.unit-totals dl { display: grid; gap: 8px; margin-top: 8px; }
.unit-totals dl div { display: flex; justify-content: space-between; gap: 16px; }
.unit-totals dd { font-weight: 700; font-variant-numeric: tabular-nums; }
.empty-state, .feedback, .loading-state { padding: 32px 20px; }
.empty-state p { margin-top: 8px; color: var(--color-text-muted); }
.feedback { display: flex; align-items: center; flex-wrap: wrap; gap: 16px; color: var(--status-error-text); background: var(--status-error-bg); border-radius: 16px; }
.loading-state { background: var(--color-surface); border-radius: 16px; min-height: 240px; }
.loading-lines { display: grid; gap: 16px; margin-top: 24px; }
.loading-lines span { height: 32px; border-radius: 8px; background: var(--color-background-alt); }
.pagination { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 20px; }
.sr-only { position: absolute; width: 1px; height: 1px; padding: 0; margin: -1px; overflow: hidden; clip-path: inset(50%); white-space: nowrap; }
@media (max-width: 1500px) { .data-layout { grid-template-columns: minmax(0, 1fr); } }
@media (max-width: 700px) {
    .history-page { gap: 20px; }
    .page-intro { align-items: flex-start; flex-direction: column; }
    h2 { font-size: 24px; }
    .filters { padding: 16px; }
    .date-fields { flex-direction: column; align-items: stretch; }
    label { flex-basis: auto; }
    .summary { grid-template-columns: 1fr; gap: 16px; }
    .summary > div { display: grid; grid-template-columns: 1fr auto; align-items: center; column-gap: 16px; }
    .summary .summary-note { grid-column: 1 / -1; }
    .summary dd { font-size: 28px; }
    .history-table, .history-table tbody { display: block; }
    .history-table thead { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); }
    .history-table tr { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); padding: 16px; gap: 12px; border-bottom: 1px solid var(--color-border); }
    .history-table td { display: block; border: 0; padding: 0; }
    .history-table td::before { content: attr(data-label); display: block; color: var(--color-text-muted); margin-bottom: 4px; }
    .history-table .dish-cell { grid-column: 1 / -1; }
    .pagination { padding: 16px; gap: 8px; flex-wrap: wrap; }
    .ingredients-table th, .ingredients-table td { padding-inline: 10px; }
    .ingredients-table th { overflow-wrap: anywhere; }
}
</style>
