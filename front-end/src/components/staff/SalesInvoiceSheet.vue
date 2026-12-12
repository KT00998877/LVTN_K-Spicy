<template>
    <Teleport to="body" :disabled="!printedAt">
        <article class="invoice-sheet" :class="{ 'invoice-print': printedAt }" aria-label="Hóa đơn bán hàng">
            <header class="invoice-header">
                <div class="restaurant">
                    <img ref="logo" src="/logo/logo.png" width="60" height="60" alt="" />
                    <div>
                        <p class="restaurant-name">{{ data.restaurant?.name || 'Mì Cay Hàn Quốc - Korean Spice House' }}</p>
                        <p v-if="data.restaurant?.address">{{ data.restaurant.address }}</p>
                        <p v-if="data.restaurant?.phone">Hotline {{ data.restaurant.phone }}</p>
                    </div>
                </div>
                <div class="invoice-heading">
                    <h2>Hóa đơn bán hàng</h2>
                    <p class="invoice-code">{{ data.code }}</p>
                    <p>{{ invoiceStatuses[data.status] || data.status }}</p>
                </div>
            </header>

            <dl class="invoice-details">
                <div><dt>Khách hàng</dt><dd>{{ data.customer_name || 'Khách lẻ' }}</dd></div>
                <div><dt>Hình thức</dt><dd>{{ orderTypes[data.order_type || ''] || data.order_type || '—' }}</dd></div>
                <div v-if="data.order_code"><dt>Mã đơn hàng</dt><dd>{{ data.order_code }}</dd></div>
                <div><dt>Ngày lập</dt><dd>{{ date(data.issued_at) }}</dd></div>
                <div v-if="data.table_code"><dt>Bàn</dt><dd>{{ data.table_code }}</dd></div>
                <div v-if="data.waiter_name"><dt>Nhân viên phục vụ</dt><dd>{{ data.waiter_name }}</dd></div>
            </dl>

            <div class="invoice-table">
                <table>
                    <thead>
                        <tr>
                            <th scope="col">Món ăn</th>
                            <th scope="col">SL</th>
                            <th scope="col">Đơn giá</th>
                            <th scope="col">Thành tiền</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="item in items" :key="item.id">
                            <td>
                                <strong>{{ item.menu_item_name }}</strong>
                                <small v-for="topping in item.toppings" :key="topping.id">
                                    + {{ topping.name || 'Topping' }} × {{ topping.quantity }}
                                    <template v-if="topping.subtotal > 0"> · {{ money(topping.subtotal) }}</template>
                                </small>
                                <small v-if="item.spicy_level != null">Độ cay {{ item.spicy_level }}</small>
                                <small v-if="item.note">{{ item.note }}</small>
                            </td>
                            <td>{{ item.quantity }}</td>
                            <td>{{ money(item.unit_price) }}</td>
                            <td><strong>{{ money(item.subtotal) }}</strong></td>
                        </tr>
                        <tr v-if="!items.length"><td colspan="4">Hóa đơn chưa có món để hiển thị.</td></tr>
                    </tbody>
                </table>
            </div>

            <div class="invoice-settlement">
                <section v-if="payments.length || data.paid_at" class="invoice-payments">
                    <h3>{{ printedAt ? 'Thanh toán' : 'Lịch sử thanh toán' }}</h3>
                    <ul v-if="payments.length">
                        <li v-for="payment in payments" :key="payment.id">
                            <strong>{{ paymentMethods[payment.method] || payment.method }} · {{ money(payment.amount) }}</strong>
                            <small>
                                <template v-if="!printedAt">{{ paymentStatuses[payment.status] || payment.status }} · </template>
                                {{ date(payment.paid_at) }}
                            </small>
                            <small v-if="!printedAt && payment.transaction_ref">{{ payment.transaction_ref }}</small>
                        </li>
                    </ul>
                    <p v-else>Đã thu lúc {{ date(data.paid_at) }}</p>
                </section>

                <dl class="invoice-totals">
                    <div><dt>Tiền món</dt><dd>{{ money(data.subtotal) }}</dd></div>
                    <div v-if="data.discount"><dt>Giảm giá</dt><dd>−{{ money(data.discount) }}</dd></div>
                    <div v-if="data.shipping_fee"><dt>Phí giao hàng</dt><dd>{{ money(data.shipping_fee) }}</dd></div>
                    <div v-if="data.tax"><dt>Thuế</dt><dd>{{ money(data.tax) }}</dd></div>
                    <div class="invoice-grand"><dt>Tổng cộng</dt><dd>{{ money(data.total ?? 0) }}</dd></div>
                    <div v-if="data.paid"><dt>Đã thanh toán</dt><dd>{{ money(data.paid) }}</dd></div>
                    <div v-if="data.due && data.status !== 'REFUNDED'"><dt>Còn lại</dt><dd>{{ money(data.due) }}</dd></div>
                </dl>
            </div>

            <footer class="invoice-footer">
                <dl class="invoice-details">
                    <div v-if="printer"><dt>Người in</dt><dd>{{ printer }}</dd></div>
                    <div v-if="printedAt"><dt>In lúc</dt><dd>{{ date(printedAt) }}</dd></div>
                </dl>
                <p>Cảm ơn quý khách. Hẹn gặp lại!</p>
            </footer>
        </article>
    </Teleport>
</template>

<script lang="ts">
import type { OrderItem } from '@/api/staff'
import type { RestaurantInfo } from '@/types/home'

export interface InvoiceDocumentData {
    code: string
    status: string
    order_code?: string | null
    order_type: string | null
    table_code: string | null
    customer_name: string | null
    waiter_name: string | null
    issued_at?: string | null
    paid_at?: string | null
    subtotal: number
    discount: number
    shipping_fee?: number
    tax?: number
    total?: number
    paid?: number
    due?: number
    items: OrderItem[]
    restaurant?: Pick<RestaurantInfo, 'name' | 'address' | 'phone'>
    payments?: {
        id: number
        method: string
        status: string
        amount: number
        paid_at: string | null
        transaction_ref?: string | null
    }[]
}
</script>

<script setup lang="ts">
import { computed, nextTick, ref, useTemplateRef } from 'vue'
import { useStaffStore } from '@/stores/staff'

const props = defineProps<{ data: InvoiceDocumentData }>()
const staff = useStaffStore()
const logo = useTemplateRef<HTMLImageElement>('logo')
const printedAt = ref<string | null>(null)
const printer = computed(() => staff.user?.full_name?.trim() || staff.user?.name || staff.session?.name)
const items = computed(() => props.data.items.filter(item => item.status !== 'CANCELLED'))
const payments = computed(() => (props.data.payments ?? []).filter(payment => !printedAt.value || payment.status === 'SUCCESS'))

const orderTypes: Record<string, string> = { DINE_IN: 'Tại bàn', TAKEAWAY: 'Mang đi', ONLINE: 'Trực tuyến', COUNTER: 'Tại quầy · Mang đi' }
const invoiceStatuses: Record<string, string> = {
    PAID: 'Đã thanh toán', UNPAID: 'Chưa thanh toán', PARTIAL: 'Thanh toán một phần',
    PENDING: 'Chờ thanh toán', FAILED: 'Thanh toán thất bại', REFUNDED: 'Đã hoàn tiền',
}
const paymentMethods: Record<string, string> = {
    CASH: 'Tiền mặt', TRANSFER: 'Chuyển khoản', QR: 'Quét QR',
    ONLINE_GATEWAY: 'Thanh toán trực tuyến', OTHER: 'Khác',
}
const paymentStatuses: Record<string, string> = {
    SUCCESS: 'Thành công', PENDING: 'Đang chờ', FAILED: 'Thất bại', REFUNDED: 'Đã hoàn tiền',
}
const currency = new Intl.NumberFormat('vi-VN', { style: 'currency', currency: 'VND', maximumFractionDigits: 2 })
const dateTime = new Intl.DateTimeFormat('vi-VN', {
    day: '2-digit', month: '2-digit', year: 'numeric',
    hour: '2-digit', minute: '2-digit', timeZone: 'Asia/Ho_Chi_Minh',
})
const money = (value: number) => currency.format(value)
const date = (value?: string | null) => value ? dateTime.format(new Date(value)) : '—'

async function print() {
    await nextTick()
    await Promise.all([document.fonts.ready, logo.value?.decode().catch(() => undefined)])
    printedAt.value = new Date().toISOString()
    try {
        await nextTick()
        window.print()
    } finally {
        printedAt.value = null
    }
}

defineExpose({ print })
</script>

<style scoped>
.invoice-sheet {
    --invoice-ink: #241d1c;
    --invoice-muted: #625550;
    --invoice-rule: #ded5d1;
    --invoice-accent: var(--color-brand-ink, #861923);
    background: #fff;
    color: var(--invoice-ink);
    padding: 32px;
    font: 14px/1.5 var(--font-ui, Arial, sans-serif);
    font-variant-numeric: tabular-nums;
}

.invoice-sheet :is(h2, h3, p, dl, dd, ul) { margin: 0; }
.invoice-header {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    align-items: start;
    gap: 24px;
    padding-bottom: 20px;
    border-bottom: 2px solid var(--invoice-accent);
}
.restaurant { display: flex; align-items: flex-start; gap: 12px; }
.restaurant img { flex: none; object-fit: contain; }
.restaurant p, .invoice-heading p { overflow-wrap: anywhere; }
.restaurant p { color: var(--invoice-muted); font-size: 0.9em; }
.restaurant .restaurant-name {
    margin-bottom: 4px;
    color: var(--invoice-ink);
    font: 700 1.4em/1.25 var(--font-display, Arial, sans-serif);
}
.invoice-heading { text-align: right; }
.invoice-heading h2 {
    color: var(--invoice-accent);
    font-size: 0.9em;
    font-weight: 700;
    letter-spacing: 0.07em;
    text-transform: uppercase;
}
.invoice-code { padding: 4px 0; font-size: 1.15em; font-weight: 700; }
.invoice-heading p:last-child { color: var(--invoice-muted); }

.invoice-sheet .invoice-details {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 12px 24px;
    margin: 20px 0 24px;
}
.invoice-details dt, .invoice-sheet small { color: var(--invoice-muted); font-size: 0.9em; }
.invoice-details dd { font-weight: 600; overflow-wrap: anywhere; }

.invoice-table { overflow-x: auto; }
.invoice-table table { width: 100%; border-collapse: collapse; }
.invoice-table :is(th, td) { padding: 9px 8px; text-align: left; vertical-align: top; }
.invoice-table th { border-block: 1px solid var(--invoice-rule); font-size: 0.9em; text-transform: uppercase; }
.invoice-table td { border-bottom: 1px solid var(--invoice-rule); }
.invoice-table :is(th, td):first-child { padding-left: 0; overflow-wrap: anywhere; }
.invoice-table :is(th, td):last-child { padding-right: 0; }
.invoice-table :is(th, td):not(:first-child) { text-align: right; white-space: nowrap; }
.invoice-table small, .invoice-payments small { display: block; margin-top: 2px; overflow-wrap: anywhere; }

.invoice-settlement {
    display: grid;
    grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
    gap: 24px;
    margin-top: 24px;
}
.invoice-payments h3 { margin-bottom: 6px; color: var(--invoice-muted); font-size: 0.9em; }
.invoice-payments ul { list-style: none; padding: 0; }
.invoice-payments li + li { margin-top: 8px; }
.invoice-totals { grid-column: 2; }
.invoice-totals > div { display: flex; justify-content: space-between; gap: 12px; padding: 2px 0; }
.invoice-totals dd { text-align: right; white-space: nowrap; }
.invoice-totals .invoice-grand {
    margin: 6px 0 4px;
    padding: 8px 0 3px;
    border-top: 1px solid var(--invoice-rule);
    font-size: 1.25em;
    font-weight: 700;
}
.invoice-grand dd { color: var(--invoice-accent); }
.invoice-footer {
    margin-top: 26px;
    border-top: 1px solid var(--invoice-rule);
    padding-top: 12px;
}
.invoice-footer .invoice-details { margin: 0; }
.invoice-footer p { margin-top: 14px; text-align: center; color: var(--invoice-muted); }

@media screen and (max-width: 560px) {
    .invoice-sheet { padding: 20px 16px; }
    .invoice-header, .invoice-settlement { grid-template-columns: 1fr; gap: 12px; }
    .invoice-heading { text-align: left; }
    .invoice-totals { grid-column: 1; }
    .invoice-table :is(th, td) { padding-inline: 5px; }
}

@media print {
    .invoice-sheet { padding: 0; font-size: 10pt; line-height: 1.4; }
    .invoice-table { overflow: visible; }
    .invoice-table thead { display: table-header-group; }
    .invoice-table :is(th, td) { padding-block: 6px; }
    .invoice-table tr, .invoice-header, .invoice-details, .invoice-settlement, .invoice-footer { break-inside: avoid; }
}
</style>

<style>
.invoice-print { display: none; }

@media print {
    @page sales-invoice { size: A4; margin: 15mm; }

    body:has(> .invoice-print) > :not(.invoice-print) { display: none !important; }
    body > .invoice-print { display: block; page: sales-invoice; }
}
</style>
