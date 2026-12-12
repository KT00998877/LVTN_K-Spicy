<template>
    <div class="stock-page">
        <header class="manager-heading"><div><span class="eyebrow">KHO & NGUYÊN LIỆU</span><h2>{{ ingredientsMode ? 'Quản lý nguyên liệu' : 'Quản lý kho hàng' }}</h2><p>{{ ingredientsMode ? 'Danh sách nguyên liệu, đơn vị tính và ngưỡng tồn tối thiểu.' : 'Nhập theo phiếu, ghi nhận xuất và hao hụt, xem số tồn đã ghi nhận.' }}</p></div><button v-if="ingredientsMode" class="manager-button primary" :disabled="loading" @click="edit()">Thêm nguyên liệu</button><RouterLink v-else class="manager-button primary" to="/staff/manager/purchase-orders">Tạo yêu cầu nhập</RouterLink></header>
        <p v-if="!ingredientsMode" class="manager-notice">Tồn thực tế gồm cả lô bị khóa, hết hạn và hàng chưa xác minh. Tồn có thể dùng chỉ tính các lô còn hạn và chưa khóa. <RouterLink to="/staff/manager/daily-stock">Xem sổ kho ngày</RouterLink>.</p>
        <p v-if="expiringCount || expiredCount" class="stock-expiry-alert" role="status">
            <strong>{{ expiredCount ? expiredCount + ' lô đã hết hạn' : '' }}{{ expiredCount && expiringCount ? ' · ' : '' }}{{ expiringCount ? expiringCount + ' lô sắp hết hạn' : '' }}.</strong>
            Nguyên liệu hết hạn không thể dùng để bán. <RouterLink to="/staff/manager/inventory/lots">Kiểm tra lô hàng</RouterLink>.
        </p>
        <p v-if="outOfStockCount && !loading" class="stock-out-alert" role="status"><strong>{{ outOfStockCount }} nguyên liệu đã hết hàng.</strong> Danh sách đã đưa chúng lên đầu để bạn kiểm tra và <RouterLink to="/staff/manager/purchase-orders">tạo yêu cầu nhập hàng</RouterLink>.</p>
        <div class="metrics"><div><span>Nguyên liệu đang sử dụng</span><strong>{{ items.filter(i => i.is_active).length }}</strong></div><div><span>Dưới ngưỡng / hết hàng</span><strong>{{ items.filter(i => i.is_active && i.usable_quantity <= i.min_stock_level).length }}</strong></div><div><span>Nguyên liệu đã hết</span><strong>{{ items.filter(i => i.is_active && i.usable_quantity === 0).length }}</strong></div></div>
        <div class="filters"><input v-model="search" placeholder="Tìm mã hoặc tên nguyên liệu…" aria-label="Tìm nguyên liệu" /><select v-model="status" aria-label="Lọc tồn kho"><option value="all">Tất cả nguyên liệu</option><option value="active">Đang sử dụng</option><option value="low">Dưới ngưỡng / hết hàng</option><option value="inactive">Ngừng sử dụng</option></select><button class="manager-button" :disabled="loading" @click="refresh()">Làm mới</button><RouterLink :to="ingredientsMode ? '/staff/manager/inventory' : '/staff/manager/ingredients'">{{ ingredientsMode ? 'Xem kho hàng' : 'Danh sách nguyên liệu' }}</RouterLink></div>
        <p v-if="success" class="manager-notice" role="status">{{ success }}</p><p v-if="actionError" class="manager-notice error" role="alert">{{ actionError }}</p><p v-if="error" class="manager-notice error" role="alert">{{ error }}</p><p v-if="loading" class="manager-notice" role="status">Đang tải dữ liệu…</p>
        <template v-else-if="!error"><p v-if="!filtered.length" class="manager-notice">Không có nguyên liệu phù hợp.</p><div v-else class="table-wrap"><table><thead><tr><th>Nguyên liệu</th><th>Đơn vị</th><th>Tồn thực tế</th><th>Có thể dùng</th><th>Tối thiểu</th><th v-if="ingredientsMode">Nhà cung cấp</th><th>HSD gần nhất</th><th>Trạng thái</th><th>Thao tác</th></tr></thead><tbody><tr v-for="i in visible" :key="i.id" :class="{ 'stock-out-row': i.is_active && i.usable_quantity === 0, 'stock-expired-row': i.is_active && i.expired_quantity > 0 }"><td><strong>{{ i.name }}</strong><small>{{ i.code }}</small></td><td>{{ i.unit }}</td><td class="number">{{ number(i.quantity_in_stock) }}<small v-if="i.unassigned_quantity">{{ number(i.unassigned_quantity) }} chưa xác minh</small></td><td class="number">{{ number(i.usable_quantity) }}</td><td class="number">{{ number(i.min_stock_level) }}</td><td v-if="ingredientsMode">{{ i.supplier_name || 'Chưa chọn' }}</td><td><template v-if="i.nearest_expiry"><time :datetime="i.nearest_expiry">{{ vnDate(i.nearest_expiry) }}</time><small v-if="i.expired_quantity" class="expiry-note expiry-note--expired">{{ number(i.expired_quantity) }} {{ i.unit }} đã hết hạn</small><small v-else-if="i.expiring_quantity" class="expiry-note expiry-note--expiring">{{ number(i.expiring_quantity) }} {{ i.unit }} sắp hết hạn</small></template><span v-else class="muted">—</span></td><td><span class="tag" :class="{ danger: i.is_active && i.usable_quantity === 0, warn: i.is_active && i.usable_quantity > 0 && i.usable_quantity <= i.min_stock_level }">{{ !i.is_active ? 'Ngừng sử dụng' : i.usable_quantity === 0 ? 'Hết hàng' : i.usable_quantity <= i.min_stock_level ? 'Cần bổ sung' : 'Đủ hàng' }}</span></td><td><div class="actions"><template v-if="ingredientsMode"><button class="manager-button" @click="edit(i)">Chỉnh sửa</button><button v-if="i.is_active" class="manager-button delete-button" :disabled="deletingId === i.id" @click="removeIngredient(i)">{{ deletingId === i.id ? 'Đang xóa…' : 'Xóa' }}</button></template><template v-else><RouterLink class="manager-button" :to="{ name: 'manager-stock-lots', query: { ingredient_id: i.id, action: 'damage' } }">Ghi nhận hỏng</RouterLink><RouterLink class="manager-button" :to="{ name: 'manager-stock-lots', query: { ingredient_id: i.id } }">Xem lô</RouterLink></template></div></td></tr></tbody></table></div><div v-if="filtered.length > 15" class="pagination"><button :disabled="page === 1" @click="page--">Trước</button><span>{{ page }} / {{ Math.ceil(filtered.length / 15) }}</span><button :disabled="page * 15 >= filtered.length" @click="page++">Sau</button></div></template>
        <section v-if="!ingredientsMode" class="history"><h3>Lịch sử nhập xuất và kiểm kê</h3><p class="help">Phiếu đã ghi nhận được giữ nguyên. Khi cần sửa số tồn, lập phiếu kiểm kê kèm lý do.</p><div class="filters"><select v-model="historyFilter.ingredient_id" aria-label="Nguyên liệu trong lịch sử"><option value="">Tất cả nguyên liệu</option><option v-for="i in items" :key="i.id" :value="i.id">{{ i.code }} · {{ i.name }}</option></select><select v-model="historyFilter.type" aria-label="Loại phiếu"><option value="">Tất cả loại phiếu</option><option v-for="(label, type) in types" :key="type" :value="type">{{ label }}</option></select><label>Từ ngày<input v-model="historyFilter.from" type="date" /></label><label>Đến ngày<input v-model="historyFilter.to" type="date" /></label><button class="manager-button" :disabled="historyLoading" @click="loadHistory(1)">Tra cứu</button></div><p v-if="historyError" class="manager-notice error" role="alert">{{ historyError }}</p><p v-if="historyLoading" role="status">Đang tải lịch sử…</p><template v-else-if="!historyError"><div v-if="transactions.length" class="table-wrap"><table><thead><tr><th>Phiếu / thời gian</th><th>Nguyên liệu</th><th>Loại phiếu</th><th>Số lượng</th><th>Tồn trước → sau</th><th>Người thực hiện / lý do</th></tr></thead><tbody><tr v-for="t in transactions" :key="t.id"><td><strong>NK-{{ String(t.id).padStart(6, '0') }}</strong><small>{{ date(t.transacted_at) }}</small></td><td>{{ t.name }}<small>{{ t.code }} · {{ t.unit }}</small></td><td>{{ types[t.type] }}</td><td>{{ Number(t.quantity) > 0 ? '+' : '−' }}{{ number(Math.abs(Number(t.quantity))) }}</td><td>{{ t.stock_before == null ? '—' : number(t.stock_before) }} → {{ t.stock_after == null ? '—' : number(t.stock_after) }}</td><td>{{ t.performed_name || 'Không xác định' }}<small class="note">{{ t.reason_code ? (reasonLabels[t.reason_code] || t.reason_code) + ' · ' : '' }}{{ t.note }}</small></td></tr></tbody></table></div><p v-else class="manager-notice">Chưa có phiếu trong khoảng tra cứu.</p><div v-if="lastPage > 1" class="pagination"><button :disabled="historyPage <= 1" @click="loadHistory(historyPage - 1)">Trước</button><span>{{ historyPage }} / {{ lastPage }}</span><button :disabled="historyPage >= lastPage" @click="loadHistory(historyPage + 1)">Sau</button></div></template></section>
        <dialog ref="dialog" @cancel="cancel"><form @submit.prevent="save"><header><h3>{{ editId ? 'Sửa nguyên liệu' : 'Thêm nguyên liệu' }}</h3><button type="button" :disabled="saving" @click="close">Đóng</button></header><div class="form-body"><p v-if="formError" class="manager-notice error" role="alert">{{ formError }}</p><fieldset :disabled="saving"><label>Mã nguyên liệu<input v-model="form.code" required maxlength="30" pattern="[A-Za-z0-9_-]+" /></label><label>Tên nguyên liệu<input v-model="form.name" required maxlength="150" /></label><label>Đơn vị tính<input v-model="form.unit" required maxlength="20" placeholder="kg, lít, gói, quả…" /></label><label>Tồn tối thiểu<input v-model.number="form.min_stock_level" type="number" min="0" step="1" max="9999999999" required /></label><label>Nhà cung cấp<select v-model="form.supplier_id"><option :value="null">Chưa chọn</option><option v-for="s in suppliers" :key="s.id" :value="s.id">{{ s.name }}</option></select></label><label class="check"><input v-model="form.is_active" type="checkbox" /> Đang sử dụng</label><p class="help">Nguyên liệu mới có tồn bằng 0. Dùng Nhập kho để ghi nhận số lượng ban đầu và lịch sử.</p></fieldset></div><footer><button type="button" class="manager-button" :disabled="saving" @click="close">Hủy</button><button class="manager-button primary" :disabled="saving">{{ saving ? 'Đang lưu…' : 'Lưu' }}</button></footer></form></dialog>
    </div>
</template>
<script setup lang="ts">
import { beginRead } from '@/utils/realtime'
const liveReads = {}
import { useRealtimeRefresh } from '@/composables/useRealtimeRefresh'
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import api from '@/api/client'
interface Ingredient { id: number; code: string; name: string; unit: string; quantity_in_stock: number; usable_quantity: number; unassigned_quantity: number; min_stock_level: number; supplier_id: number | null; supplier_name: string | null; is_active: boolean; nearest_expiry: string | null; expiry_status: 'usable' | 'expiring' | 'expired' | null; expired_quantity: number; expiring_quantity: number }
type TxType = 'IMPORT' | 'EXPORT' | 'WASTE' | 'ADJUSTMENT'
interface Transaction { id: number; code: string; name: string; unit: string; type: TxType; quantity: number; stock_before: number | null; stock_after: number | null; performed_name: string | null; reason_code: string | null; note: string; transacted_at: string }
const types: Record<TxType, string> = { IMPORT: 'Nhập kho', EXPORT: 'Xuất kho', WASTE: 'Hao hụt / hủy', ADJUSTMENT: 'Kiểm kê' }
const reasonLabels: Record<string, string> = { SUPPLIER_RETURN: 'Trả nhà cung cấp', OTHER_OUT: 'Xuất khác', DAMAGED: 'Hư hỏng', EXPIRED: 'Hết hạn', OTHER_WASTE: 'Hủy khác' }
const route = useRoute(), ingredientsMode = computed(() => route.path.endsWith('/ingredients'))
const items = ref<Ingredient[]>([]), suppliers = ref<{ id: number; name: string }[]>([]), loading = ref(false), error = ref(''), success = ref('')
const actionError = ref(''), deletingId = ref<number | null>(null)
const search = ref(''), status = ref('all'), page = ref(1)
const stockPriority = (i: Ingredient) => !i.is_active ? 3 : i.usable_quantity === 0 ? 0 : i.usable_quantity <= i.min_stock_level ? 1 : 2
const filtered = computed(() => items.value.filter(i => `${i.code} ${i.name}`.toLowerCase().includes(search.value.trim().toLowerCase()) && (status.value === 'all' || (status.value === 'active' ? i.is_active : status.value === 'inactive' ? !i.is_active : i.is_active && i.usable_quantity <= i.min_stock_level))).sort((a, b) => stockPriority(a) - stockPriority(b) || a.name.localeCompare(b.name, 'vi')))
const outOfStockCount = computed(() => items.value.filter(i => i.is_active && i.usable_quantity === 0).length)
const expiringCount = computed(() => items.value.filter(i => i.is_active && i.expiring_quantity > 0).length)
const expiredCount = computed(() => items.value.filter(i => i.is_active && i.expired_quantity > 0).length)
const visible = computed(() => filtered.value.slice((page.value - 1) * 15, page.value * 15))
const dialog = ref<HTMLDialogElement>(), editId = ref<number | null>(null), saving = ref(false), formError = ref('')
const form = reactive({ code: '', name: '', unit: '', min_stock_level: 0, supplier_id: null as number | null, is_active: true })
const transactions = ref<Transaction[]>([]), historyLoading = ref(false), historyError = ref(''), historyPage = ref(1), lastPage = ref(1)
const historyFilter = reactive({ ingredient_id: '' as number | '', type: '', from: '', to: '' })
let appliedFilter = { ...historyFilter }
const number = (n: number | string) => Number(n).toLocaleString('vi-VN', { maximumFractionDigits: 2 })
const date = (s: string) => new Date(s).toLocaleString('vi-VN', { timeZone: 'Asia/Ho_Chi_Minh' })
const vnDate = (s: string) => s.split('-').reverse().join('/')
const message = (e: any) => Object.values(e?.response?.data?.errors || {}).flat().join(' ') || e?.response?.data?.message || 'Không xử lý được. Vui lòng thử lại.'
async function refresh(quiet = false) { if (loading.value) return; if (!quiet) loading.value = true; if (!quiet) error.value = ''; const fresh = beginRead(liveReads, 'list', quiet); try { const r = await api.get<{ data: Ingredient[]; suppliers: { id: number; name: string }[] }>('/staff/dashboard/ingredients'); if (!fresh()) return; error.value = ""; items.value = r.data.data; suppliers.value = r.data.suppliers } catch (e) { if (quiet) throw e; error.value = message(e) } finally { if (!quiet) loading.value = false }; if (!ingredientsMode.value) await loadHistory(quiet ? historyPage.value : 1, quiet) }
async function loadHistory(p = 1, quiet = false) { if (historyLoading.value) return; if (p === 1 && !quiet) appliedFilter = { ...historyFilter }; if (!quiet) historyLoading.value = true; historyError.value = ''; const fresh = beginRead(liveReads, 'history', quiet); try { const params = Object.fromEntries(Object.entries(appliedFilter).filter(([, v]) => v !== '')); const r = await api.get<{ data: Transaction[]; current_page: number; last_page: number }>('/staff/dashboard/inventory-transactions', { params: { ...params, page: p } }); if (!fresh()) return; transactions.value = r.data.data; historyPage.value = r.data.current_page; lastPage.value = r.data.last_page } catch (e) { if (quiet) throw e; historyError.value = message(e) } finally { if (!quiet) historyLoading.value = false } }
function edit(i?: Ingredient) { editId.value = i?.id ?? null; Object.assign(form, { code: '', name: '', unit: '', min_stock_level: 0, supplier_id: null, is_active: true }, i || {}); formError.value = ''; dialog.value?.showModal() }
async function removeIngredient(i: Ingredient) {
    if (!window.confirm(`Xóa ${i.name} khỏi danh sách sử dụng? Lịch sử kho và chứng từ vẫn được giữ.`)) return
    deletingId.value = i.id
    actionError.value = ''
    success.value = ''
    try {
        await api.delete(`/staff/manager/ingredients/${i.id}`)
        success.value = `Đã ngừng sử dụng ${i.name}.`
        await refresh()
    } catch (e) { actionError.value = message(e) }
    finally { deletingId.value = null }
}
function close() { if (!saving.value) dialog.value?.close() }
function cancel(e: Event) { if (saving.value) e.preventDefault() }
async function save() {
    if (saving.value) return
    saving.value = true
    formError.value = ''
    try {
        if (editId.value) await api.patch('/staff/dashboard/ingredients/' + editId.value, form)
        else await api.post('/staff/dashboard/ingredients', form)
        dialog.value?.close()
        success.value = 'Đã lưu nguyên liệu.'
        await refresh()
    } catch (e) {
        formError.value = message(e)
    } finally {
        saving.value = false
    }
}
watch([search, status], () => page.value = 1)
watch(() => route.path, () => { close(); success.value = ''; page.value = 1; void refresh() })
onMounted(refresh)
useRealtimeRefresh(() => refresh(true), () => !loading.value && !historyLoading.value && !saving.value)
</script>
<style scoped>
.stock-page { display: flex; flex-direction: column; gap: 20px; }.metrics { display: grid; grid-template-columns: repeat(3,1fr); gap: 16px; }.metrics>div { padding: 22px; background: white; border: 1px solid var(--color-border); border-radius: 12px; display: flex; flex-direction: column; gap: 12px; }.metrics span { font-size: 13px; color: #64748b; }.metrics strong { font-size: 28px; color: var(--color-brand-ink); }.filters,.actions,.pagination { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }.filters>a { color: var(--color-brand-ink); font-size: 13px; }.filters>input { flex: 1; }.filters label { display: flex; flex-direction: column; gap: 4px; font-size: 12px; }.table-wrap { overflow-x: auto; background: white; border: 1px solid var(--color-border); border-radius: 12px; }table { border-collapse: collapse; width: 100%; min-width: 820px; font-size: 13px; }th,td { text-align: left; padding: 14px; border-bottom: 1px solid #edf1ee; }th { background: var(--color-brand-soft); color: #64748b; font-size: 12px; }small { display: block; color: #64748b; margin-top: 5px; }.number { font-variant-numeric: tabular-nums; }.tag { padding: 5px 8px; border-radius: 5px; background: #edf5ef; white-space: nowrap; }.tag.warn { color: #9a3412; background: #fff2df; }.history { display: flex; flex-direction: column; gap: 16px; }.history h3 { margin: 12px 0 0; }.note { max-width: 280px; white-space: pre-wrap; overflow-wrap: anywhere; }.pagination { justify-content: flex-end; font-size: 13px; }input,select,textarea { border: 1px solid var(--color-border-strong); border-radius: 7px; padding: 10px; font: inherit; min-width: 0; box-sizing: border-box; }.primary { background: var(--color-brand-action); color: white; }dialog { width: min(560px,calc(100% - 32px)); max-height: 90vh; border: 0; border-radius: 14px; padding: 0; color: var(--color-text); font: 14px var(--font-ui); }dialog::backdrop { background: color-mix(in srgb, var(--color-brand-dark) 75%, transparent); }dialog header,dialog footer { padding: 18px 24px; display: flex; align-items: center; justify-content: space-between; gap: 12px; border-bottom: 1px solid #e2e8f0; }dialog h3 { margin: 0; }dialog footer { justify-content: flex-end; border-top: 1px solid #e2e8f0; }.form-body { padding: 24px; }fieldset { display: flex; flex-direction: column; gap: 16px; padding: 0; margin: 0; border: 0; }fieldset label { display: flex; flex-direction: column; gap: 7px; }fieldset .check { flex-direction: row; align-items: center; }.help { color: #64748b; font-size: 12px; line-height: 1.7; margin: 0; }button { cursor: pointer; }button:disabled { opacity: .5; cursor: not-allowed; }@media(max-width:650px) { .metrics { grid-template-columns: 1fr; }.filters>input { width: 100%; } }
.stock-out-alert { margin: 0; padding: 14px 18px; border-radius: 10px; background: var(--status-error-bg); color: var(--status-error-text); line-height: 1.5; }
.stock-out-alert a { color: inherit; font-weight: 700; text-decoration: underline; }
.stock-out-row { background: var(--status-error-bg); }
.stock-expired-row { background: color-mix(in srgb, var(--status-warning-bg, #fff2df) 55%, white); }
.stock-out-row:hover { background: var(--status-error-bg); }
.tag.danger { color: var(--status-error-text); background: var(--status-error-bg); font-weight: 700; }
.stock-expiry-alert { margin: 0; padding: 14px 18px; border-radius: 10px; background: var(--status-warning-bg, #fff2df); color: var(--status-warning-text, #9a3412); line-height: 1.5; }
.stock-expiry-alert a { color: inherit; font-weight: 700; text-decoration: underline; }
.expiry-note { margin-top: 5px; }
.expiry-note--expired { color: var(--status-error-text); font-weight: 600; }
.expiry-note--expiring { color: var(--status-warning-text); font-weight: 600; }
.muted { color: #94a3b8; }
.delete-button { color: var(--status-error-text); border-color: var(--status-error-text); }
</style>
