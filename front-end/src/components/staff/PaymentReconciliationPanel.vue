<template>
    <section class="rec-panel" aria-labelledby="rec-title">
        <header class="rec-heading">
            <div>
                <h3 id="rec-title">Đối soát giao dịch</h3>
                <p>Thống kê số hoá đơn và số tiền theo phương thức trong khoảng thời gian đã chọn.</p>
            </div>
            <button type="button" :disabled="loading" @click="load()">{{ loading ? 'Đang tải…' : 'Làm mới' }}</button>
        </header>

        <div class="rec-filters">
            <nav class="rec-presets" aria-label="Chọn nhanh khoảng thời gian">
                <button v-for="preset in presets" :key="preset.key" type="button" :class="{ active: activePreset === preset.key }" @click="applyPreset(preset.key)">
                    {{ preset.label }}
                </button>
            </nav>
            <label>Từ
                <input v-model="from" type="datetime-local" :max="to" />
            </label>
            <label>Đến
                <input v-model="to" type="datetime-local" :min="from" />
            </label>
            <label>Phương thức
                <select v-model="method" aria-label="Lọc phương thức thanh toán">
                    <option value="">Tất cả</option>
                    <option v-for="m in methodOptions" :key="m.code" :value="m.code">{{ m.label }}</option>
                </select>
            </label>
            <button type="button" class="rec-apply" :disabled="loading || !from || !to || from >= to" @click="load()">Xem</button>
        </div>

        <p v-if="error" class="rec-error" role="alert">{{ error }}</p>

        <template v-if="summary">
            <div class="rec-summary">
                <div><span>Tổng thu</span><strong>{{ money(summary.totals.amount) }}</strong></div>
                <div><span>Số giao dịch</span><strong>{{ summary.totals.payment_count }}</strong></div>
                <div><span>Số hoá đơn</span><strong>{{ summary.totals.invoice_count }}</strong></div>
                <div v-if="summary.refunded.amount > 0" class="rec-refund"><span>Đã hoàn</span><strong>{{ money(summary.refunded.amount) }}</strong></div>
            </div>

            <div class="rec-methods">
                <div v-for="m in summary.by_method.filter(m => m.payment_count > 0)" :key="m.code" class="rec-method">
                    <span>{{ m.label }}</span>
                    <strong>{{ money(m.amount) }}</strong>
                    <small>{{ m.payment_count }} giao dịch · {{ m.invoice_count }} hoá đơn</small>
                </div>
            </div>

            <details class="rec-days" open>
                <summary>Theo ngày ({{ summary.by_day.length }} ngày)</summary>
                <div class="rec-table-scroll">
                    <table>
                        <thead><tr><th>Ngày</th><th class="amount">Tiền mặt</th><th class="amount">Chuyển khoản</th><th class="amount">QR</th><th class="amount">Cổng online</th><th class="amount">Khác</th><th class="amount">Tổng</th></tr></thead>
                        <tbody>
                            <tr v-for="day in summary.by_day" :key="day.date">
                                <td>{{ day.date }}</td>
                                <td class="amount">{{ money(day.methods.CASH || 0) }}</td>
                                <td class="amount">{{ money(day.methods.BANK_TRANSFER || 0) }}</td>
                                <td class="amount">{{ money(day.methods.QR || 0) }}</td>
                                <td class="amount">{{ money(day.methods.ONLINE_GATEWAY || 0) }}</td>
                                <td class="amount">{{ money(day.methods.OTHER || 0) }}</td>
                                <td class="amount"><strong>{{ money(day.total) }}</strong></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </details>

            <details class="rec-details">
                <summary>Chi tiết giao dịch ({{ summary.meta.total }})</summary>
                <div class="rec-table-scroll">
                    <table>
                        <thead><tr><th>Thời gian</th><th>Hoá đơn</th><th>Đơn</th><th>Người thu</th><th>Phương thức</th><th class="amount">Số tiền</th></tr></thead>
                        <tbody>
                            <tr v-for="p in summary.payments" :key="p.id">
                                <td>{{ dateTime(p.processed_at) }}</td>
                                <td>{{ p.invoice_code }}</td>
                                <td>{{ p.order_code }}</td>
                                <td>{{ p.collector || '—' }}</td>
                                <td>{{ methodLabel(p.method) }}</td>
                                <td class="amount">{{ money(p.amount) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <div v-if="summary.meta.last_page > 1" class="rec-pagination">
                    <button type="button" :disabled="loading || page <= 1" @click="goPage(-1)">Trước</button>
                    <span>Trang {{ summary.meta.current_page }} / {{ summary.meta.last_page }}</span>
                    <button type="button" :disabled="loading || page >= summary.meta.last_page" @click="goPage(1)">Sau</button>
                </div>
            </details>
        </template>
        <p v-else-if="!error && !loading" class="rec-empty">Chọn khoảng thời gian rồi bấm “Xem”.</p>
    </section>
</template>

<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { staffPayments, type PaymentSummary } from '@/api/staff'

const methodOptions = [
    { code: 'CASH', label: 'Tiền mặt' },
    { code: 'BANK_TRANSFER', label: 'Chuyển khoản' },
    { code: 'QR', label: 'QR' },
    { code: 'ONLINE_GATEWAY', label: 'Cổng thanh toán' },
    { code: 'OTHER', label: 'Khác' },
]

/** Định dạng local theo giờ máy, khớp input datetime-local. */
function toLocalInput(d: Date): string {
    const pad = (n: number) => String(n).padStart(2, '0')
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`
}

function startOfDay(d: Date): Date {
    const copy = new Date(d)
    copy.setHours(0, 0, 0, 0)
    return copy
}

const now = new Date()
const from = ref(toLocalInput(startOfDay(now)))
const to = ref(toLocalInput(now))
const method = ref('')
const page = ref(1)
const summary = ref<PaymentSummary | null>(null)
const loading = ref(false)
const error = ref('')
const activePreset = ref('today')

const presets = [
    { key: 'today', label: 'Hôm nay' },
    { key: 'week', label: 'Tuần này' },
    { key: 'month', label: 'Tháng này' },
    { key: 'all', label: 'Tất cả hôm nay' },
    { key: 'custom', label: 'Khoảng bất kỳ' },
]

function applyPreset(key: string) {
    activePreset.value = key
    const current = new Date()
    const toValue = toLocalInput(current)
    if (key === 'today') {
        from.value = toLocalInput(startOfDay(current))
        to.value = toValue
    } else if (key === 'week') {
        const monday = startOfDay(current)
        const day = monday.getDay() || 7
        monday.setDate(monday.getDate() - (day - 1))
        from.value = toLocalInput(monday)
        to.value = toValue
    } else if (key === 'month') {
        from.value = toLocalInput(new Date(current.getFullYear(), current.getMonth(), 1))
        to.value = toValue
    } else if (key === 'all') {
        from.value = '2024-01-01T00:00'
        to.value = toValue
    }
    if (key !== 'custom') void load()
}

async function load(targetPage = 1) {
    if (loading.value || !from.value || !to.value || from.value >= to.value) return
    loading.value = true
    error.value = ''
    page.value = targetPage
    try {
        summary.value = await staffPayments.summary({
            from: from.value,
            to: to.value,
            methods: method.value ? [method.value] : undefined,
            page: targetPage,
        })
    } catch (e: any) {
        summary.value = null
        error.value = e?.response?.data?.message || 'Không tải được dữ liệu đối soát.'
    } finally {
        loading.value = false
    }
}

function goPage(delta: number): void {
    void load(page.value + delta)
}

function methodLabel(code: string): string {
    return methodOptions.find((m) => m.code === code)?.label || code
}

function money(n = 0): string {
    return Number(n).toLocaleString('vi-VN') + ' đ'
}

function dateTime(s: string): string {
    return new Date(s).toLocaleString('vi-VN', { hour: '2-digit', minute: '2-digit', day: '2-digit', month: '2-digit', year: 'numeric' })
}

onMounted(() => { void load() })
</script>

<style scoped>
.rec-panel { display: flex; flex-direction: column; gap: 16px; padding: 20px 24px; background: var(--color-surface); border: 1px solid var(--color-gray-200); border-radius: var(--radius-lg); }
.rec-heading { display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; }
.rec-heading h3 { margin: 0; font-size: 17px; color: var(--color-charcoal-black); }
.rec-heading p { margin: 4px 0 0; font-size: 13px; color: var(--color-gray-500); }
.rec-filters { display: flex; flex-wrap: wrap; align-items: flex-end; gap: 10px; }
.rec-presets { display: flex; flex-wrap: wrap; gap: 4px; background: var(--color-gray-100); padding: 4px; border-radius: var(--radius-md); }
.rec-presets button { border: none; background: transparent; padding: 7px 12px; border-radius: 6px; font-size: 12px; font-weight: 600; color: var(--color-gray-700); cursor: pointer; }
.rec-presets button.active { background: var(--color-chili-red); color: #fff; }
label { display: flex; flex-direction: column; gap: 4px; font-size: 12px; font-weight: 600; color: var(--color-gray-500); }
input, select { border: 1.5px solid var(--color-gray-300); border-radius: var(--radius-md); padding: 8px 10px; font: inherit; font-size: 13px; background: #fff; color: var(--color-charcoal-black); }
button { border: 1.5px solid var(--color-gray-300); background: var(--color-surface); border-radius: var(--radius-md); padding: 8px 14px; font: inherit; font-size: 13px; font-weight: 600; color: var(--color-gray-700); cursor: pointer; }
button:disabled { opacity: .5; cursor: not-allowed; }
.rec-apply { background: var(--color-chili-red); border-color: var(--color-chili-red); color: #fff; }
.rec-error { margin: 0; color: var(--color-error, #B91C1C); font-size: 13px; }
.rec-empty { margin: 0; color: var(--color-gray-400); font-size: 13px; }
.rec-summary { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 10px; }
.rec-summary > div { display: flex; flex-direction: column; gap: 4px; padding: 12px 14px; background: var(--color-gray-50); border-radius: var(--radius-md); }
.rec-summary span { font-size: 12px; color: var(--color-gray-500); }
.rec-summary strong { font-size: 19px; font-variant-numeric: tabular-nums; color: var(--color-charcoal-black); }
.rec-summary .rec-refund strong { color: var(--color-warning, #B45309); }
.rec-methods { display: flex; flex-wrap: wrap; gap: 10px; }
.rec-method { display: flex; flex-direction: column; gap: 2px; padding: 10px 14px; border: 1px solid var(--color-gray-200); border-radius: var(--radius-md); min-width: 150px; }
.rec-method span { font-size: 12px; color: var(--color-gray-500); }
.rec-method strong { font-size: 16px; font-variant-numeric: tabular-nums; }
.rec-method small { font-size: 11px; color: var(--color-gray-400); }
details summary { cursor: pointer; font-weight: 600; font-size: 13px; color: var(--color-brand-ink, var(--color-charcoal-black)); }
.rec-table-scroll { overflow-x: auto; margin-top: 8px; }
table { width: 100%; border-collapse: collapse; font-size: 13px; }
th, td { text-align: left; padding: 10px 12px; border-bottom: 1px solid var(--color-gray-100); white-space: nowrap; }
th { background: var(--color-gray-50); font-size: 11px; text-transform: uppercase; letter-spacing: .5px; color: var(--color-gray-500); }
.amount { text-align: right; font-variant-numeric: tabular-nums; }
.rec-pagination { display: flex; justify-content: flex-end; align-items: center; gap: 10px; margin-top: 10px; font-size: 13px; }
@media (max-width: 700px) {
    .rec-panel { padding: 14px; }
    .rec-filters label { flex: 1 1 100%; }
}
</style>
