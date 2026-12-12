<template>
    <div class="cashier-page">
        <header class="cashier-heading"><div><h2>Hóa đơn & yêu cầu xuất</h2><p>Theo dõi thanh toán và xuất hóa đơn cho khách.</p></div><button class="refresh-btn" :disabled="loading" @click="refresh()">{{ loading ? 'Đang cập nhật…' : 'Làm mới' }}</button></header>
        <div class="summary-grid">
            <div><span>Yêu cầu chưa xuất</span><strong>{{ requests.length }}</strong></div>
            <div><span>Hóa đơn đã thanh toán</span><strong>{{ invoices.filter(i => i.status === 'PAID').length }}</strong></div>
            <div><span>Đã thu hôm nay</span><strong>{{ formatVND(todayRevenue) }}</strong></div>
        </div>
        <div class="toolbar">
            <nav><button :class="{ active: tab === 'invoices' }" @click="tab = 'invoices'">Hóa đơn</button><button :class="{ active: tab === 'requests' }" @click="tab = 'requests'">Yêu cầu xuất ({{ requests.length }})</button></nav>
            <button type="button" class="create-counter" :disabled="busy" @click="counterOpen = true">+ Tạo đơn tại quầy</button>
            <input v-model="search" placeholder="Tìm mã đơn, hóa đơn, bàn…" aria-label="Tìm hóa đơn" />
            <select v-if="tab === 'invoices'" v-model="status" aria-label="Trạng thái hóa đơn"><option value="">Tất cả trạng thái</option><option value="PAID">Đã thanh toán</option><option value="UNPAID">Chưa thanh toán</option><option value="PARTIAL">Thanh toán một phần</option></select>
        </div>
        <p v-if="error" class="error" role="alert">{{ error }}</p>
        <p v-if="loading && !invoices.length && !orders.length" class="empty">Đang tải dữ liệu…</p>
        <div v-else class="table-wrap">
            <table v-if="tab === 'requests'">
                <thead><tr><th>Đơn hàng</th><th>Bàn / loại đơn</th><th>Phục vụ</th><th>Yêu cầu lúc</th><th>Tổng tiền</th><th>Thao tác</th></tr></thead>
                <tbody><tr v-for="o in visibleRequests" :key="o.id"><td><strong>{{ o.code }}</strong></td><td>{{ o.table_code ? 'Bàn ' + o.table_code : 'Đặt trực tuyến' }}</td><td>{{ o.waiter_name || '—' }}</td><td>{{ formatDateTime(o.invoice_requested_at) }}</td><td>{{ formatVND(o.total_amount) }}</td><td><button :disabled="busy || !exportableOrderStatuses.includes(o.status)" @click="exportOrder(o.id)">Xuất hóa đơn</button><small v-if="!exportableOrderStatuses.includes(o.status)">Chờ hoàn tất phục vụ hoặc giao hàng</small></td></tr></tbody>
            </table>
            <table v-else>
                <thead><tr><th>Hóa đơn / đơn hàng</th><th>Bàn / khách</th><th>Ngày tạo</th><th>Tổng tiền</th><th>Đã thu</th><th>Trạng thái</th><th>Thao tác</th></tr></thead>
                <tbody>
                    <tr v-for="i in visibleInvoices" :key="i.id">
                        <td><strong>{{ i.code }}</strong><small>{{ i.order_code }}</small></td>
                        <td>{{ i.order_type === 'COUNTER' ? 'Tại quầy · Mang đi' : i.table_code ? 'Bàn ' + i.table_code : i.customer_name || 'Khách lẻ' }}</td>
                        <td>{{ formatDateTime(i.issued_at) }}</td>
                        <td>{{ formatVND(i.total) }}</td>
                        <td>{{ formatVND(i.paid) }}</td>
                        <td>
                            <span v-if="closedOrderLabel(i)" class="badge closed">{{ closedOrderLabel(i) }}</span>
                            <small v-if="closedOrderLabel(i)">{{ statusLabel(i.status) }}</small>
                            <template v-else>
                                <span class="badge" :class="{ paid: i.status === 'PAID' }">{{ statusLabel(i.status) }}</span>
                                <small>{{ i.invoice_exported_at ? 'Đã xuất' : 'Chưa xuất' }}</small>
                            </template>
                        </td>
                        <td class="actions">
                            <button :disabled="busy" @click="view(i.id)">Xem</button>
                            <button v-if="canExportInvoice(i)" class="action-print" :disabled="busy" @click="exportOrder(i.order_id)">{{ i.invoice_exported_at ? 'In lại' : 'Xuất / In' }}</button>
                            <button v-if="i.payment_block_reason === null" class="action-pay" :disabled="busy" @click="openPaymentModal(i)">Thu tiền</button>
                            <small v-else-if="!closedOrderLabel(i) && ['UNPAID', 'PARTIAL', 'PENDING'].includes(i.status)">{{ i.payment_block_reason }}</small>
                        </td>
                    </tr>
                </tbody>
            </table>
            <p v-if="!(tab === 'requests' ? visibleRequests.length : visibleInvoices.length)" class="empty">{{ error ? 'Chưa tải được dữ liệu.' : 'Không có dữ liệu phù hợp.' }}</p>
        </div>
        <CounterOrderDialog v-if="counterOpen" @close="counterOpen = false" @saved="onCounterSaved" />
        <Teleport to="body">
            <!-- Receipt detail view -->
            <div v-if="selected && !payment" class="payment-overlay" @click.self="!busy && (selected = null)">
                <section class="payment-dialog payment-dialog--receipt" role="dialog" aria-modal="true" aria-label="Chi tiết hóa đơn">
                    <header class="pay-header">
                        <h2 class="pay-title">Chi tiết hóa đơn</h2>
                        <button class="pay-close" :disabled="busy" @click="selected = null" aria-label="Đóng">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
                        </button>
                    </header>

                    <div class="pay-body">
                        <p v-if="closedOrderLabel(selected)" class="badge closed">{{ closedOrderLabel(selected) }}</p>
                        <SalesInvoiceSheet ref="invoiceSheet" :data="selected" />
                    </div>


                    <footer class="pay-footer">
                        <button class="pay-btn-pay" v-if="selected.payment_block_reason === null" :disabled="busy" @click="openPaymentModal(selected)">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="1" y="4" width="22" height="16" rx="2"/><line x1="1" y1="10" x2="23" y2="10"/></svg>
                            Thu tiền ngay
                        </button>
                        <template v-if="canExportInvoice(selected)">
                            <button class="pay-btn-print" :disabled="busy" @click="exportReceipt()">In</button>
                            <button class="pay-btn-print" :disabled="busy" @click="exportReceipt('pdf')">Tải PDF</button>
                            <button class="pay-btn-print" :disabled="busy" @click="exportReceipt('xlsx')">Tải Excel</button>
                        </template>
                    </footer>
                </section>
            </div>

            <!-- Payment collection modal -->
            <div v-if="payment" class="payment-overlay" @click.self="!busy && (payment = null)">
                <section class="payment-dialog payment-dialog--collect">
                    <header class="pay-header">
                        <div class="pay-header-left">
                            <span class="pay-eyebrow">Thu tiền</span>
                            <h2 class="pay-title">{{ payment.code }}</h2>
                        </div>
                        <div class="pay-header-right">
                            <div class="pay-due-badge">
                                <span class="pay-due-label">Còn lại</span>
                                <strong class="pay-due-amount">{{ formatVND(payment.due) }}</strong>
                            </div>
                            <button class="pay-close" @click="payment = null" aria-label="Đóng" :disabled="busy">
                                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
                            </button>
                        </div>
                    </header>

                    <!-- Quick order summary inside payment -->
                    <div class="pay-collect-summary" v-if="payment.items && payment.items.length">
                        <div class="pay-collect-items">
                            <div class="pay-collect-items-row" v-for="item in payment.items.filter(i => i.status !== 'CANCELLED').slice(0, 4)" :key="item.id">
                                <span class="pay-collect-item-name">{{ item.menu_item_name }}</span>
                                <span class="pay-collect-item-qty">×{{ item.quantity }}</span>
                                <span class="pay-collect-item-price">{{ formatVND(item.subtotal) }}</span>
                            </div>
                            <div class="pay-collect-items-more" v-if="payment.items.filter(i => i.status !== 'CANCELLED').length > 4">
                                +{{ payment.items.filter(i => i.status !== 'CANCELLED').length - 4 }} món khác
                            </div>
                        </div>
                        <div class="pay-collect-totals">
                            <div class="pay-collect-total-row">
                                <span>Tổng cộng</span>
                                <strong>{{ formatVND(payment.total) }}</strong>
                            </div>
                            <div class="pay-collect-total-row" v-if="payment.discount > 0">
                                <span>Giảm giá</span>
                                <strong class="discount-text">−{{ formatVND(payment.discount) }}</strong>
                            </div>
                            <div class="pay-collect-total-row" v-if="payment.paid > 0">
                                <span>Đã thu</span>
                                <strong class="paid-text">−{{ formatVND(payment.paid) }}</strong>
                            </div>
                            <div class="pay-collect-total-row pay-collect-total-row--due">
                                <span>Còn phải thu</span>
                                <strong class="due-text">{{ formatVND(payment.due) }}</strong>
                            </div>
                        </div>
                    </div>

                    <!-- Payment method selector -->
                    <div class="pay-method-section">
                        <h3 class="pay-method-title">Phương thức thanh toán</h3>
                        <div class="pay-method-grid">
                            <button
                                v-for="m in paymentMethods"
                                :key="m.value"
                                class="pay-method-btn"
                                :class="{ 'pay-method-btn--active': method === m.value }"
                                @click="method = m.value"
                                :disabled="busy"
                                type="button"
                            >
                                <span class="pay-method-icon" v-html="m.icon"></span>
                                <span class="pay-method-label">{{ m.label }}</span>
                                <span class="pay-method-check" v-if="method === m.value">
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><polyline points="20 6 9 17 4 12"/></svg>
                                </span>
                            </button>
                        </div>
                    </div>

                    <div class="pay-method-section" v-if="payment.order_type === 'COUNTER'">
                        <label class="pay-ref">
                            Mã giao dịch chuyển khoản (tuỳ chọn)
                            <input v-model.trim="transactionRef" maxlength="100" :disabled="busy || method === 'CASH'" placeholder="Ví dụ: FT26123..." />
                        </label>
                    </div>

                    <!-- Confirmation warning -->
                    <div class="pay-confirm-warning">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
                        <span>Chỉ xác nhận khi đã nhận đủ tiền từ khách hàng.</span>
                    </div>

                    <!-- Actions -->
                    <footer class="pay-footer">
                        <button class="pay-btn-cancel" type="button" :disabled="busy" @click="payment = null">
                            Hủy
                        </button>
                        <button class="pay-btn-confirm" type="button" :disabled="busy" @click="collectPayment">
                            <span v-if="busy" class="pay-spinner"></span>
                            <template v-else>
                                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
                                Xác nhận đã thu đủ
                            </template>
                        </button>
                    </footer>
                </section>
            </div>

            <!-- Success overlay -->
            <Transition name="pay-success-fade">
                <div v-if="showSuccess" class="pay-success-overlay">
                    <div class="pay-success-card">
                        <div class="pay-success-icon">
                            <svg width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
                        </div>
                        <h3>Thanh toán thành công!</h3>
                        <p>Đã ghi nhận thanh toán cho hóa đơn <strong>{{ successCode }}</strong></p>
                        <button class="pay-btn-continue" @click="dismissSuccess">Tiếp tục</button>
                    </div>
                </div>
            </Transition>
        </Teleport>
    </div>
</template>

<script setup lang="ts">
import { beginRead } from '@/utils/realtime'
const liveReads = {}
import { useStaffLiveRefresh } from '@/composables/useStaffLiveRefresh'
import { computed, onMounted, onUnmounted, ref } from 'vue'
import apiClient from '@/api/client'
import { downloadInvoice } from '@/api/report'
import { staffOrders, type Order } from '@/api/staff'
import SalesInvoiceSheet, { type InvoiceDocumentData } from '@/components/staff/SalesInvoiceSheet.vue'
import CounterOrderDialog from '@/components/staff/CounterOrderDialog.vue'
import { formatVND, formatDateTime, useToast } from '@/composables/useStaffUtils'
import type { ReportFormat } from '@/types/report'
interface RequestedOrder extends Order { invoice_requested_at: string | null; invoice_exported_at: string | null }
interface InvoiceSummary extends Omit<InvoiceDocumentData, 'items' | 'restaurant'> {
    id: number; order_id: number; order_code: string | null; issued_at: string | null;
    order_type: string | null; order_status: Order['status'] | null;
    customer_refused_delivery: boolean; payment_block_reason: string | null;
    total: number; paid: number; due: number; invoice_exported_at: string | null;
    payments: NonNullable<InvoiceDocumentData['payments']>;
}
type Invoice = InvoiceSummary & Pick<InvoiceDocumentData, 'items' | 'restaurant'>
type PaymentInvoice = InvoiceSummary & Partial<Pick<Invoice, 'items'>>

const invoices = ref<InvoiceSummary[]>([])
const orders = ref<RequestedOrder[]>([])
const selected = ref<Invoice | null>(null)
const invoiceSheet = ref<InstanceType<typeof SalesInvoiceSheet>>()
const payment = ref<PaymentInvoice | null>(null)
const method = ref('CASH')
const transactionRef = ref('')
const showSuccess = ref(false)
const successCode = ref('')
const search = ref('')
const status = ref('')
const tab = ref('invoices')
const counterOpen = ref(false)
const loading = ref(false)
const busy = ref(false)
const error = ref('')
const toast = useToast()
const exportableOrderStatuses: Order['status'][] = ['DELIVERED', 'COMPLETED']

const paymentMethods = [
    {
        value: 'CASH',
        label: 'Tiền mặt',
        icon: `<svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="2" y="6" width="20" height="12" rx="2"/><circle cx="12" cy="12" r="3"/><path d="M2 10h2M20 10h2M2 14h2M20 14h2"/></svg>`,
    },
    {
        value: 'TRANSFER',
        label: 'Chuyển khoản',
        icon: `<svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M22 12h-4l-3 9L9 3l-3 9H2"/></svg>`,
    },
]

let stopped = false
const requests = computed(() => orders.value.filter(o => o.invoice_requested_at && !o.invoice_exported_at && o.status !== 'CANCELLED').sort((a, b) => Date.parse(a.invoice_requested_at!) - Date.parse(b.invoice_requested_at!)))
function matches(...values: (string | null | undefined)[]) { return values.join(' ').toLocaleLowerCase('vi').includes(search.value.trim().toLocaleLowerCase('vi')) }
const visibleRequests = computed(() => requests.value.filter(o => matches(o.code, o.table_code, o.waiter_name)))
const visibleInvoices = computed(() => invoices.value.filter(i => (!status.value || i.status === status.value) && matches(i.code, i.order_code, i.table_code, i.customer_name)))
const todayRevenue = computed(() => invoices.value.reduce((sum, i) => sum + i.payments.filter(p => p.status === 'SUCCESS' && p.paid_at && new Date(p.paid_at).toDateString() === new Date().toDateString()).reduce((n, p) => n + p.amount, 0), 0))
function statusLabel(value: string) { return ({ PAID: 'Đã thanh toán', UNPAID: 'Chưa thanh toán', PARTIAL: 'Thanh toán một phần', PENDING: 'Chờ thanh toán', FAILED: 'Thất bại', REFUNDED: 'Đã hoàn tiền' } as Record<string, string>)[value] || value }
function closedOrderLabel(invoice: InvoiceSummary) {
    if (invoice.customer_refused_delivery) return 'Bom hàng'
    return invoice.order_status === 'CANCELLED' ? 'Đã hủy đơn' : ''
}
function canExportInvoice(invoice: InvoiceSummary) {
    return invoice.status === 'PAID' && invoice.order_status !== null && exportableOrderStatuses.includes(invoice.order_status)
}
async function refresh(quiet = false) {
    if (loading.value || stopped) return
    if (!quiet) loading.value = true
    const fresh = beginRead(liveReads, 'list', quiet); try {
        const [list, orderList] = await Promise.all([apiClient.get<{ data: InvoiceSummary[] }>('/staff/invoices'), staffOrders.list()])
        if (!fresh()) return
        if (!stopped) {
            invoices.value = list.data.data
            orders.value = orderList as RequestedOrder[]
            if (payment.value && !busy.value) {
                const summary = invoices.value.find(i => i.id === payment.value?.id)
                if (summary?.payment_block_reason) {
                    payment.value = null
                    toast.warning(summary.payment_block_reason)
                } else if (summary) {
                    payment.value = { ...payment.value, ...summary }
                }
            }
            if (selected.value && !busy.value) {
                const summary = invoices.value.find(i => i.id === selected.value?.id)
                if (summary) selected.value = { ...selected.value, ...summary }
            }
            error.value = ''
        }
    } catch (refreshError) { if (quiet) throw refreshError; if (!stopped) error.value = 'Không tải được dữ liệu hóa đơn. Vui lòng thử lại.' }
    finally { if (!quiet) loading.value = false }
}
async function action(fn: () => Promise<void>) {
    if (busy.value) return
    busy.value = true
    try { await fn() } catch (e: any) { toast.error(e?.response?.data?.message || e?.message || 'Không thể xử lý hóa đơn.') }
    finally { busy.value = false }
}
async function view(id: number) { await action(async () => { selected.value = (await apiClient.get<{ data: Invoice }>('/staff/invoices/' + id)).data.data }) }
function openPaymentModal(invoice: PaymentInvoice) {
    if (invoice.payment_block_reason !== null) return
    payment.value = invoice
    transactionRef.value = ''
}
async function exportOrder(id: number) {
    await action(async () => {
        selected.value = (await apiClient.post<{ data: Invoice }>('/staff/invoices/export-order/' + id)).data.data
        toast.success('Hóa đơn đã sẵn sàng để in hoặc tải xuống.')
        await refresh()
    })
}
async function exportReceipt(format?: ReportFormat) {
    const invoice = selected.value
    if (!invoice || !invoiceSheet.value) return
    let ready = false
    await action(async () => {
        if (format) {
            await downloadInvoice(invoice.order_id, invoice.code, format)
        } else {
            selected.value = (await apiClient.post<{ data: Invoice }>('/staff/invoices/export-order/' + invoice.order_id)).data.data
            await invoiceSheet.value?.print()
        }
        ready = true
    })
    if (ready) void refresh()
}
async function collectPayment() {
    if (!payment.value) return
    await action(async () => {
        const updated = (await apiClient.patch<{ data: Invoice }>('/staff/invoices/' + payment.value!.id + '/pay', { method: method.value, amount: payment.value!.due, transaction_ref: transactionRef.value || undefined })).data.data
        successCode.value = updated.code
        payment.value = null
        selected.value = updated
        showSuccess.value = true
        // Cập nhật tại chỗ, không tải lại danh sách. Các máy khác nhận realtime tự làm mới;
        // thu ngân xem/in hoá đơn ngay tại bảng khi cần.
        const index = invoices.value.findIndex(i => i.id === updated.id)
        if (index !== -1) invoices.value[index] = { ...invoices.value[index], ...updated }
    })
}
function dismissSuccess() {
    showSuccess.value = false
    successCode.value = ''
}
async function onCounterSaved(payload: { orderId: number }) {
    await refresh()
    toast.success('Đã tạo đơn tại quầy. Món đã được gửi xuống bếp, thu tiền sau khi bếp hoàn thành.')
}
onMounted(() => { void refresh() })
onUnmounted(() => { stopped = true })
useStaffLiveRefresh(() => refresh(true), () => !busy.value && !loading.value)
</script>

<style scoped>
/* ============================================
   PAGE LAYOUT
   ============================================ */
.cashier-page { display: flex; flex-direction: column; gap: var(--space-5); font-family: var(--font-family-base); color: var(--color-charcoal-black); background: var(--color-cream); min-height: 100vh; padding: var(--space-6); }

.cashier-heading { display: flex; justify-content: space-between; align-items: flex-start; gap: var(--space-4); }
.cashier-heading h2 { margin: 0; font-size: 22px; font-weight: 700; color: var(--color-charcoal-black); }
.cashier-heading p { color: var(--color-gray-500); font-size: 13px; margin: 6px 0 0; }
.refresh-btn { display: inline-flex; align-items: center; gap: 6px; padding: 8px 16px; border-radius: var(--radius-md); border: 1.5px solid var(--color-gray-300); background: var(--color-surface); font-size: 13px; font-weight: 600; color: var(--color-gray-700); cursor: pointer; flex-shrink: 0; transition: background var(--dur-fast) var(--ease-out), border-color var(--dur-fast) var(--ease-out); }
.refresh-btn:hover:not(:disabled) { background: var(--color-gray-100); }
.refresh-btn:disabled { opacity: .6; cursor: wait; }

/* ============================================
   SUMMARY GRID
   ============================================ */
.summary-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: var(--space-4); }
.summary-grid > div { display: flex; flex-direction: column; gap: 12px; background: var(--color-surface); border: 1px solid var(--color-gray-200); padding: 20px 24px; border-radius: var(--radius-lg); border-top-width: 3px; }
.summary-grid > div:first-child { border-top-color: var(--color-warning); }
.summary-grid > div:nth-child(2) { border-top-color: var(--color-info); }
.summary-grid > div:last-child { border-top-color: var(--color-success); background: var(--color-success-bg); border-color: var(--color-success); }
.summary-grid span { color: var(--color-gray-500); font-size: 13px; }
.summary-grid strong { font-size: 26px; color: var(--color-charcoal-black); font-variant-numeric: tabular-nums; }
.summary-grid > div:last-child strong { color: #166534; }

/* ============================================
   TOOLBAR
   ============================================ */
.toolbar { display: flex; gap: 12px; flex-wrap: wrap; align-items: center; padding: 12px 16px; background: var(--color-surface); border: 1px solid var(--color-gray-200); border-radius: var(--radius-lg); }
.toolbar nav { display: flex; gap: 4px; background: var(--color-gray-100); padding: 4px; border-radius: var(--radius-md); }
.toolbar nav button { border-color: transparent; background: transparent; padding: 8px 16px; font-weight: 600; font-size: 13px; color: var(--color-gray-700); border-radius: 6px; transition: background var(--dur-fast) var(--ease-out), color var(--dur-fast) var(--ease-out); }
.toolbar nav button.active { background: var(--color-chili-red); color: var(--color-white); }
.toolbar input, .toolbar select { padding: 9px 12px; border: 1.5px solid var(--color-gray-300); border-radius: var(--radius-md); font-size: 13px; font-family: inherit; background: var(--color-surface); color: var(--color-charcoal-black); transition: border-color var(--dur-fast) var(--ease-out), box-shadow var(--dur-fast) var(--ease-out); }
.toolbar input { flex: 1; min-width: 180px; }
.toolbar input:focus, .toolbar select:focus { outline: none; border-color: var(--color-chili-red); box-shadow: 0 0 0 3px rgba(215,25,32,0.1); }

/* ============================================
   BUTTONS
   ============================================ */
button { padding: 9px 14px; border: 1.5px solid var(--color-gray-300); border-radius: var(--radius-md); background: var(--color-surface); color: var(--color-gray-700); cursor: pointer; font-family: inherit; font-size: 13px; font-weight: 500; transition: background var(--dur-fast) var(--ease-out), border-color var(--dur-fast) var(--ease-out), box-shadow var(--dur-fast) var(--ease-out), transform var(--dur-fast) var(--ease-out); }
button:hover:not(:disabled) { border-color: var(--color-chili-red); box-shadow: var(--shadow-sm); }
button:active:not(:disabled) { transform: scale(0.98); }
button:disabled { opacity: .5; cursor: not-allowed; }
button:focus-visible { outline: 2px solid var(--color-chili-red); outline-offset: 2px; }
.toolbar > button:not(:last-child) { background: var(--color-chili-red); color: white; border-color: var(--color-chili-red); }
.toolbar > button:not(:last-child):hover:not(:disabled) { background: var(--color-dark-red); border-color: var(--color-dark-red); }
.actions button { margin: 2px; }
.actions button.action-pay { background: var(--color-chili-red); color: white; border-color: var(--color-chili-red); font-weight: 600; }
.actions button.action-pay:hover:not(:disabled) { background: var(--color-dark-red); border-color: var(--color-dark-red); }
.actions button.action-print { background: var(--color-charcoal-black); color: white; border-color: var(--color-charcoal-black); font-weight: 600; }
.actions button.action-print:hover:not(:disabled) { background: #000; border-color: #000; }

/* ============================================
   DATA TABLE
   ============================================ */
.table-wrap { background: var(--color-surface); border: 1px solid var(--color-gray-200); border-radius: var(--radius-lg); overflow-x: auto; }
table { width: 100%; border-collapse: collapse; text-align: left; font-size: 13px; }
th { background: var(--color-gray-50); color: var(--color-gray-500); font-weight: 600; font-size: 11px; text-transform: uppercase; letter-spacing: 0.5px; }
th, td { padding: 14px 16px; border-bottom: 1px solid var(--color-gray-100); vertical-align: middle; }
.table-wrap tbody tr:hover { background: var(--color-gray-50); }
.table-wrap td:first-child strong { color: var(--color-charcoal-black); font-size: 13px; }
.table-wrap small { display: block; color: var(--color-gray-400); font-size: 11px; margin-top: 3px; }
td { white-space: nowrap; }

/* ============================================
   BADGES
   ============================================ */
.badge { display: inline-flex; align-items: center; padding: 4px 10px; border-radius: var(--radius-full); font-size: 11px; font-weight: 700; background: var(--color-warning-bg); color: #92400E; }
.badge.paid { background: var(--color-success-bg); color: #166534; }
.badge.closed { background: #fee2e2; color: #991b1b; }

/* ============================================
   EMPTY / ERROR
   ============================================ */
.empty { padding: 40px; text-align: center; color: var(--color-gray-400); }
.error { color: var(--color-error); font-size: 13px; padding: 8px 0; }

/* ============================================
   PAYMENT OVERLAY
   ============================================ */
.payment-overlay { position: fixed; inset: 0; background: rgba(17, 17, 17, 0.55); backdrop-filter: blur(3px); z-index: var(--z-modal); display: flex; justify-content: center; align-items: center; padding: 20px; font-family: var(--font-family-base); }
.payment-dialog { background: var(--color-surface); border-radius: var(--radius-xl); box-shadow: var(--shadow-xl); display: flex; flex-direction: column; overflow: hidden; max-height: 92vh; }
.payment-dialog--receipt { width: 740px; max-width: 100%; }
.payment-dialog--collect { width: 520px; max-width: 100%; }

/* ============================================
   DIALOG HEADER
   ============================================ */
.pay-header { display: flex; justify-content: space-between; align-items: center; padding: 20px 24px; background: var(--color-gray-50); border-bottom: 1px solid var(--color-gray-200); gap: 16px; flex-shrink: 0; }
.pay-header-left { display: flex; flex-direction: column; gap: 4px; min-width: 0; }
.pay-eyebrow { font-size: 11px; font-weight: 600; color: var(--color-gray-400); text-transform: uppercase; letter-spacing: 0.5px; }
.pay-title { font-size: 20px; font-weight: 800; color: var(--color-charcoal-black); margin: 0; overflow-wrap: break-word; }
.pay-header-right { display: flex; align-items: center; gap: 12px; flex-shrink: 0; }
.pay-close { background: var(--color-gray-100); border: none; border-radius: 50%; width: 36px; height: 36px; display: flex; align-items: center; justify-content: center; padding: 0; color: var(--color-gray-500); cursor: pointer; transition: background var(--dur-fast) var(--ease-out), color var(--dur-fast) var(--ease-out); }
.pay-close:hover:not(:disabled) { background: var(--color-gray-200); color: var(--color-charcoal-black); }
.pay-close:focus-visible { outline: 2px solid var(--color-chili-red); outline-offset: 2px; }

/* ============================================
   DIALOG BODY
   ============================================ */
.pay-body { overflow-y: auto; flex: 1; }


/* Dialog footer */
.pay-footer { display: flex; gap: 12px; padding: 16px 24px; background: var(--color-gray-50); border-top: 1px solid var(--color-gray-200); flex-shrink: 0; }
.pay-btn-pay { flex: 1; background: var(--color-chili-red); color: white; border-color: var(--color-chili-red); font-size: 15px; font-weight: 700; padding: 13px 20px; border-radius: var(--radius-lg); display: flex; align-items: center; justify-content: center; gap: 8px; }
.pay-btn-pay:hover:not(:disabled) { background: var(--color-dark-red); border-color: var(--color-dark-red); box-shadow: var(--shadow-red); }
.pay-btn-print { background: var(--color-gray-100); border-color: var(--color-gray-300); color: var(--color-gray-700); font-size: 13px; font-weight: 600; padding: 11px 18px; border-radius: var(--radius-lg); display: flex; align-items: center; gap: 6px; }
.pay-btn-print:hover:not(:disabled) { background: var(--color-gray-200); }

/* ============================================
   PAYMENT COLLECTION MODAL
   ============================================ */

/* Due badge */
.pay-due-badge { display: flex; flex-direction: column; align-items: flex-end; gap: 2px; }
.pay-due-label { font-size: 10px; font-weight: 600; color: var(--color-gray-400); text-transform: uppercase; letter-spacing: 0.3px; }
.pay-due-amount { font-size: 18px; font-weight: 800; color: var(--color-chili-red); font-variant-numeric: tabular-nums; }

/* Quick order summary */
.pay-collect-summary { border-bottom: 1px solid var(--color-gray-100); }
.pay-collect-items { padding: 14px 20px; }
.pay-collect-items-row { display: flex; align-items: center; gap: 8px; padding: 5px 0; font-size: 13px; }
.pay-collect-item-name { flex: 1; color: var(--color-gray-700); min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.pay-collect-item-qty { font-weight: 600; color: var(--color-gray-400); font-size: 12px; white-space: nowrap; }
.pay-collect-item-price { font-variant-numeric: tabular-nums; font-weight: 600; color: var(--color-charcoal-black); white-space: nowrap; }
.pay-collect-items-more { font-size: 12px; color: var(--color-gray-400); padding: 4px 0 0; }
.pay-collect-totals { padding: 12px 20px; background: var(--color-gray-50); border-top: 1px solid var(--color-gray-100); }
.pay-collect-total-row { display: flex; justify-content: space-between; align-items: center; padding: 4px 0; font-size: 13px; color: var(--color-gray-500); }
.pay-collect-total-row strong { color: var(--color-charcoal-black); font-variant-numeric: tabular-nums; }
.pay-collect-total-row--due { padding-top: 8px; margin-top: 4px; border-top: 1px solid var(--color-gray-200); font-weight: 700; font-size: 14px; color: var(--color-charcoal-black); }
.discount-text { color: var(--color-success) !important; }
.paid-text { color: var(--color-gray-400) !important; text-decoration: line-through; }
.due-text { color: var(--color-chili-red) !important; }

/* Payment method selector */
.pay-method-section { padding: 20px 24px; border-bottom: 1px solid var(--color-gray-100); }
.pay-method-title { font-size: 13px; font-weight: 700; color: var(--color-gray-700); margin: 0 0 12px; text-transform: uppercase; letter-spacing: 0.3px; }
.pay-method-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 10px; }
.pay-method-btn { display: flex; flex-direction: column; align-items: center; gap: 8px; padding: 16px 8px; border-radius: var(--radius-lg); border: 2px solid var(--color-gray-200); background: var(--color-surface); color: var(--color-gray-700); cursor: pointer; transition: border-color var(--dur-fast) var(--ease-out), background var(--dur-fast) var(--ease-out), box-shadow var(--dur-fast) var(--ease-out); position: relative; font-family: inherit; font-size: 12px; font-weight: 600; }
.pay-method-btn:hover:not(:disabled) { border-color: var(--color-chili-red); background: var(--color-cream-deep); }
.pay-method-btn--active { border-color: var(--color-chili-red); background: var(--color-cream-deep); color: var(--color-chili-red); box-shadow: 0 0 0 3px rgba(215,25,32,0.15); }
.pay-method-btn:disabled { opacity: 0.5; cursor: not-allowed; }
.pay-method-icon { color: var(--color-gray-400); transition: color var(--dur-fast) var(--ease-out); }
.pay-method-btn--active .pay-method-icon { color: var(--color-chili-red); }
.pay-method-label { font-size: 12px; font-weight: 600; }
.pay-method-check { position: absolute; top: 6px; right: 6px; background: var(--color-chili-red); color: white; border-radius: 50%; width: 20px; height: 20px; display: flex; align-items: center; justify-content: center; }
.pay-method-check svg { width: 12px; height: 12px; }
.pay-ref { display: flex; flex-direction: column; gap: 6px; font-size: 13px; font-weight: 600; color: var(--color-gray-700); }
.pay-ref input { border: 1.5px solid var(--color-gray-300); border-radius: var(--radius-md); padding: 9px 12px; font: inherit; font-size: 13px; background: #fff; color: var(--color-charcoal-black); }
.pay-ref input:focus-visible { outline: none; border-color: var(--color-chili-red); box-shadow: 0 0 0 3px rgba(215,25,32,0.1); }
.toolbar > button.create-counter { background: var(--color-charcoal-black); color: #fff; border-color: var(--color-charcoal-black); font-weight: 700; }
.toolbar > button.create-counter:hover:not(:disabled) { background: #000; border-color: #000; }

/* Warning */
.pay-confirm-warning { display: flex; align-items: center; gap: 10px; padding: 12px 24px; background: var(--color-warning-bg); border-bottom: 1px solid #FDE68A; font-size: 13px; color: #92400E; }
.pay-confirm-warning svg { flex-shrink: 0; color: #D97706; }

/* Collection modal footer */
.pay-btn-cancel { background: var(--color-gray-100); border-color: var(--color-gray-300); color: var(--color-gray-700); font-size: 14px; font-weight: 600; padding: 12px 20px; border-radius: var(--radius-lg); }
.pay-btn-cancel:hover:not(:disabled) { background: var(--color-gray-200); }
.pay-btn-confirm { flex: 1; background: var(--color-success); color: white; border-color: var(--color-success); font-size: 14px; font-weight: 700; padding: 13px 20px; border-radius: var(--radius-lg); display: flex; align-items: center; justify-content: center; gap: 8px; }
.pay-btn-confirm:hover:not(:disabled) { background: #16A34A; border-color: #16A34A; box-shadow: 0 8px 24px rgba(34,197,94,0.35); }
.pay-spinner { width: 18px; height: 18px; border: 2.5px solid rgba(255,255,255,0.4); border-top-color: white; border-radius: 50%; animation: spin 600ms linear infinite; }
@keyframes spin { to { transform: rotate(360deg); } }

/* ============================================
   SUCCESS OVERLAY
   ============================================ */
.pay-success-overlay { position: fixed; inset: 0; background: rgba(17,17,17,0.7); backdrop-filter: blur(6px); z-index: var(--z-toast); display: flex; align-items: center; justify-content: center; padding: 20px; }
.pay-success-card { background: var(--color-surface); border-radius: var(--radius-xl); padding: 40px 36px; text-align: center; max-width: 400px; width: 100%; box-shadow: var(--shadow-xl); }
.pay-success-icon { width: 72px; height: 72px; background: var(--color-success-bg); border-radius: 50%; display: flex; align-items: center; justify-content: center; margin: 0 auto 20px; color: var(--color-success); }
.pay-success-card h3 { font-size: 22px; font-weight: 800; color: var(--color-charcoal-black); margin: 0 0 8px; }
.pay-success-card p { font-size: 14px; color: var(--color-gray-500); margin: 0 0 24px; }
.pay-success-card strong { color: var(--color-chili-red); }
.pay-btn-continue { background: var(--color-chili-red); color: white; border: none; border-radius: var(--radius-md); padding: 14px 32px; font-size: 15px; font-weight: 700; cursor: pointer; font-family: inherit; transition: background var(--dur-fast) var(--ease-out), box-shadow var(--dur-fast) var(--ease-out); }
.pay-btn-continue:hover { background: var(--color-dark-red); box-shadow: var(--shadow-red); }
.pay-success-fade-enter-active { transition: opacity 200ms ease; }
.pay-success-fade-leave-active { transition: opacity 150ms ease; }
.pay-success-fade-enter-from, .pay-success-fade-leave-to { opacity: 0; }


/* ============================================
   RESPONSIVE
   ============================================ */
@media (max-width: 700px) {
    .summary-grid { grid-template-columns: 1fr; }
    .cashier-heading { flex-wrap: wrap; }
    .pay-method-grid { grid-template-columns: 1fr; }
    .pay-footer { flex-wrap: wrap; }
    .pay-btn-pay { flex: none; width: 100%; }
    .payment-overlay { padding: 8px; align-items: flex-end; }
    .payment-dialog { border-radius: var(--radius-xl) var(--radius-xl) 0 0; max-height: 95vh; }
}
@media (max-width: 500px) {
    .cashier-page { padding: 12px; gap: 12px; }
    .pay-header { padding: 14px 16px; }
    .pay-title { font-size: 17px; }
    .pay-method-section { padding: 14px 16px; }
    .pay-footer { padding: 12px 16px; }
}
@media (prefers-reduced-motion: reduce) {
    button, .pay-method-btn, .pay-btn-pay, .pay-close { transition: none !important; }
    .pay-spinner { animation: none !important; }
}
</style>
