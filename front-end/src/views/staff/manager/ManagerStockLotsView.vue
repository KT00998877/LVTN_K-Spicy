<template>
  <section class="lots-view" aria-labelledby="stock-lots-heading">
    <div class="lot-header">
      <div>
        <h2 id="stock-lots-heading">Lô hàng</h2>
        <p>Hệ thống cảnh báo trước 3 ngày và chặn dùng lô từ đầu ngày HSD, theo giờ Việt Nam.</p>
      </div>
      <button v-if="legacy.length" class="manager-button" type="button" @click="open('reconcile')">Đối chiếu tồn cũ</button>
    </div>

    <form class="lot-filters" @submit.prevent="load(1)">
      <label>Tìm lô <input v-model.trim="search" maxlength="150" placeholder="Mã lô, mã bao bì hoặc nguyên liệu" /></label>
      <label>Trạng thái
        <select v-model="status">
          <option value="">Tất cả</option>
          <option v-for="(label, value) in statuses" :key="value" :value="value">{{ label }}</option>
        </select>
      </label>
      <button class="manager-button" type="submit" :disabled="loading">Tra cứu</button>
    </form>

    <p v-if="route.query.action === 'damage'" class="lot-instruction">Chọn đúng lô hư hỏng để ghi nhận số lượng cần loại bỏ.</p>
    <div v-if="expiringCount" class="manager-notice lot-actions">
      <strong>{{ expiringCount }} lô sắp hết hạn.</strong>
      <button type="button" class="manager-button" :disabled="loading" @click="showExpiring">Xem lô sắp hết hạn</button>
    </div>
    <p v-if="notice" class="manager-notice" role="status">{{ notice }}</p>
    <p v-if="error" class="manager-notice error" role="alert">{{ error }}</p>
    <p v-if="loading" role="status">Đang tải lô hàng…</p>
    <p v-else-if="!error && !lots.length">Không có lô hàng phù hợp.</p>
    <div v-else-if="lots.length" class="lot-scroll" tabindex="0" role="region" aria-label="Danh sách lô hàng">
      <table class="lot-table">
        <thead><tr><th scope="col">Lô và nguồn nhập</th><th scope="col">Nguyên liệu</th><th scope="col">HSD</th><th scope="col">Còn lại</th><th scope="col">Trạng thái</th><th scope="col">Thao tác</th></tr></thead>
        <tbody>
          <tr v-for="lot in lots" :key="lot.id">
            <th scope="row">
              <button class="lot-link" type="button" @click="showHistory(lot)">{{ lot.code }}</button>
              <small v-if="lot.supplier_lot_code">Mã bao bì {{ lot.supplier_lot_code }}</small>
              <RouterLink v-if="lot.import_code" :to="{ name: 'manager-stock-imports', query: { q: lot.import_code } }">{{ lot.import_code }}</RouterLink>
              <small v-else>{{ lot.code.startsWith('LO-MAU-') ? 'Dữ liệu mẫu' : 'Đối chiếu tồn cũ' }}</small>
            </th>
            <td>{{ lot.ingredient_name }}</td>
            <td>
              <time class="lot-number" :datetime="lot.expiry_date">{{ lot.expiry_date.split('-').reverse().join('/') }}</time>
              <small class="lot-expiry" :class="'lot-expiry--' + lot.expiry_status">{{ expiryLabel(lot.days_until_expiry) }}</small>
            </td>
            <td class="lot-number">{{ number.format(lot.quantity_remaining) }} {{ lot.unit }}</td>
            <td>
              <strong :class="{ attention: ['expiring', 'expired', 'locked'].includes(lot.status) }">{{ statuses[lot.status] }}</strong>
              <small v-if="lot.lock_reason">{{ lot.lock_reason }}<template v-if="lot.locked_by"> · {{ lot.locked_by }}</template></small>
            </td>
            <td>
              <div class="lot-actions">
                <button v-if="['usable', 'expiring', 'locked'].includes(lot.status)" class="manager-button" type="button" @click="open(lot.status === 'locked' ? 'unlock' : 'lock', lot)">
                  {{ lot.status === 'locked' ? 'Mở khóa' : 'Khóa lô' }}
                </button>
                <button class="manager-button" type="button" @click="open('adjust', lot)">Kiểm kê</button>
                <button v-if="lot.quantity_remaining" class="manager-button" type="button" @click="open('waste', lot)">{{ wasteLabel(lot) }}</button>
              </div>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
    <nav v-if="pages > 1" aria-label="Trang danh sách lô" class="lot-actions">
      <button class="manager-button" type="button" :disabled="loading || page === 1" @click="load(page - 1)">Trước</button>
      <span>Trang {{ page }} / {{ pages }}</span>
      <button class="manager-button" type="button" :disabled="loading || page === pages" @click="load(page + 1)">Sau</button>
    </nav>

    <dialog ref="actionDialog" class="lot-dialog" aria-labelledby="lot-action-heading" @cancel="onCancel">
      <form @submit.prevent="submit">
        <h3 id="lot-action-heading">{{ mode === 'waste' && selected ? wasteLabel(selected) : mode ? actionLabels[mode] : '' }}</h3>
        <p v-if="selected">{{ selected.ingredient_name }} · {{ selected.code }}</p>
        <p v-if="mode === 'waste'">Số lượng xác nhận hủy sẽ được trừ khỏi tồn thực tế của lô.</p>
        <p v-if="mode === 'reconcile'">Chỉ ghi nhận số lượng và HSD đã đối chiếu trực tiếp trên hàng.</p>
        <p v-if="actionError" class="manager-notice error" role="alert">{{ actionError }}</p>
        <template v-if="mode === 'reconcile'">
          <label>Nguyên liệu chưa xác minh
            <select v-model.number="ingredientId" required @change="quantity = null">
              <option :value="0" disabled>Chọn nguyên liệu</option>
              <option v-for="item in legacy" :key="item.id" :value="item.id">{{ item.name }} · {{ number.format(item.unassigned_quantity) }} {{ item.unit }}</option>
            </select>
          </label>
          <label>HSD <input v-model="expiryDate" type="date" required /></label>
          <label>Mã trên bao bì (nếu có) <input v-model.trim="supplierLotCode" maxlength="60" /></label>
        </template>
        <label v-if="mode === 'adjust' || mode === 'reconcile' || mode === 'waste'">
          {{ mode === 'adjust' ? 'Số lượng đếm được' : 'Số lượng' }}
          <input v-model.number="quantity" type="number" :min="mode === 'adjust' ? 0 : 1" :max="maxQuantity" step="1" required />
        </label>
        <label>Lý do <textarea v-model.trim="reason" maxlength="500" rows="3" required /></label>
        <div class="lot-actions">
          <button type="button" class="btn" :disabled="saving" @click="actionDialog?.close()">Đóng</button>
          <button type="submit" class="btn btn-primary" :disabled="saving">{{ saving ? 'Đang lưu…' : 'Xác nhận' }}</button>
        </div>
      </form>
    </dialog>

    <dialog ref="historyDialog" class="lot-dialog" aria-labelledby="lot-history-heading" @close="historyRevision++">
      <h3 id="lot-history-heading">Lịch sử {{ historyLot?.code }}</h3>
      <button type="button" class="manager-button" autofocus @click="historyDialog?.close()">Đóng</button>
      <p v-if="historyLoading" role="status">Đang tải lịch sử…</p>
      <p v-if="historyError" class="manager-notice error" role="alert">{{ historyError }}</p>
      <template v-if="history">
        <h4>Biến động số lượng</h4>
        <ul v-if="history.movements.data.length">
          <li v-for="entry in history.movements.data" :key="entry.id">
            <strong>{{ entry.quantity > 0 ? '+' : '' }}{{ number.format(entry.quantity) }} {{ historyLot?.unit }}</strong>
            · {{ entry.note }} <small>{{ dateTime(entry.at) }} · {{ entry.actor || 'Hệ thống' }}</small>
          </li>
        </ul>
        <p v-else>Chưa có biến động số lượng.</p>
        <div v-if="history.movements.last_page > 1" class="lot-actions">
          <button type="button" class="manager-button" :disabled="historyLoading || history.movements.current_page <= 1" @click="loadHistory(history.movements.current_page - 1)">Trước</button>
          <span>{{ history.movements.current_page }} / {{ history.movements.last_page }}</span>
          <button type="button" class="manager-button" :disabled="historyLoading || history.movements.current_page >= history.movements.last_page" @click="loadHistory(history.movements.current_page + 1)">Sau</button>
        </div>
        <h4>Khóa và đối chiếu gần đây</h4>
        <ul v-if="history.audit.length">
          <li v-for="entry in history.audit" :key="entry.id">
            <strong>{{ auditLabels[entry.action] || entry.action }}</strong> · {{ entry.reason }}
            <small>{{ dateTime(entry.at) }} · {{ entry.actor || 'Hệ thống' }}</small>
          </li>
        </ul>
        <p v-else>Chưa có thao tác.</p>
      </template>
    </dialog>
  </section>
</template>

<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useRoute } from 'vue-router'
import { isAxiosError } from 'axios'
import api from '@/api/client'

const statuses = { usable: 'Còn dùng được', expiring: 'Sắp hết hạn', locked: 'Đã khóa', expired: 'Hết hạn', empty: 'Hết số lượng' }
const actionLabels = { lock: 'Khóa lô', unlock: 'Mở khóa lô', waste: 'Ghi nhận hủy hàng', adjust: 'Cập nhật số lượng theo kiểm kê', reconcile: 'Đối chiếu tồn cũ' }
const auditLabels: Record<string, string> = { LOCK: 'Khóa lô', UNLOCK: 'Mở khóa', RECONCILE: 'Đối chiếu tồn' }
type Mode = keyof typeof actionLabels
type LotStatus = keyof typeof statuses
type ExpiryStatus = Extract<LotStatus, 'usable' | 'expiring' | 'expired'>
interface Lot {
  id: number
  code: string
  supplier_lot_code: string | null
  ingredient_id: number
  ingredient_name: string
  unit: string
  import_code: string | null
  expiry_date: string
  days_until_expiry: number
  expiry_status: ExpiryStatus
  quantity_remaining: number
  status: LotStatus
  locked_by: string | null
  lock_reason: string | null
}
interface Ingredient { id: number; name: string; unit: string; unassigned_quantity: number }
interface Page<T> { data: T[]; current_page: number; last_page: number }
interface HistoryEntry { id: number; at: string | null; actor: string | null }
interface History {
  movements: Page<HistoryEntry & { quantity: number; note: string }>
  audit: (HistoryEntry & { action: string; reason: string })[]
}

const route = useRoute()
const endpoint = '/staff/dashboard/stock-lots'
const search = ref(typeof route.query.q === 'string' ? route.query.q : '')
const status = ref<LotStatus | ''>('')
const lots = ref<Lot[]>([])
const legacy = ref<Ingredient[]>([])
const notice = ref('')
const error = ref('')
const loading = ref(false)
const expiringCount = ref(0)
const page = ref(1)
const pages = ref(1)
let filters = { q: search.value, status: '' as LotStatus | '' }
const number = new Intl.NumberFormat('vi-VN')
const date = new Intl.DateTimeFormat('vi-VN', { timeZone: 'Asia/Ho_Chi_Minh', dateStyle: 'short', timeStyle: 'short' })
const dateTime = (value: string | null) => value ? date.format(new Date(value)) : ''

const actionDialog = ref<HTMLDialogElement>()
const mode = ref<Mode>()
const selected = ref<Lot>()
const ingredientId = ref(0)
const quantity = ref<number | null>(null)
const reason = ref('')
const expiryDate = ref('')
const supplierLotCode = ref('')
const requestKey = ref('')
const actionError = ref('')
const saving = ref(false)
const maxQuantity = computed(() => mode.value === 'waste' ? selected.value?.quantity_remaining
  : mode.value === 'reconcile' ? legacy.value.find(item => item.id === ingredientId.value)?.unassigned_quantity : 9999999999)

const historyDialog = ref<HTMLDialogElement>()
const historyLot = ref<Lot>()
const history = ref<History>()
const historyLoading = ref(false)
const historyError = ref('')
let historyRevision = 0

function expiryLabel(days: number) {
  if (days === 0) return 'Hết hạn hôm nay'
  return days > 0 ? 'Còn ' + number.format(days) + ' ngày' : 'Quá hạn ' + number.format(-days) + ' ngày'
}

function wasteLabel(lot: Lot) {
  return lot.expiry_status === 'expired' ? 'Hủy hết hạn' : 'Ghi nhận hỏng'
}

function message(error: unknown) {
  if (isAxiosError<{ message?: string; errors?: Record<string, string[]> }>(error)) {
    const data = error.response?.data
    return Object.values(data?.errors ?? {}).flat()[0] ?? data?.message ?? 'Không xử lý được. Vui lòng thử lại.'
  }
  return 'Không xử lý được. Vui lòng thử lại.'
}

async function load(target: number) {
  if (loading.value) return
  if (target === 1) filters = { q: search.value, status: status.value }
  loading.value = true
  error.value = ''
  try {
    const [result, stock] = await Promise.all([
      api.get<Page<Lot> & { expiring_count: number }>(endpoint, { params: {
        page: target, q: filters.q || undefined, status: filters.status || undefined,
        ingredient_id: typeof route.query.ingredient_id === 'string' ? route.query.ingredient_id : undefined,
      } }),
      api.get<{ data: Ingredient[] }>('/staff/dashboard/ingredients'),
    ])
    lots.value = result.data.data
    expiringCount.value = result.data.expiring_count
    page.value = result.data.current_page
    pages.value = result.data.last_page
    legacy.value = stock.data.data.filter(item => item.unassigned_quantity > 0)
  } catch (e) {
    error.value = message(e)
  } finally {
    loading.value = false
  }
}

function showExpiring() {
  search.value = ''
  status.value = 'expiring'
  void load(1)
}

function open(action: Mode, lot?: Lot) {
  mode.value = action
  selected.value = lot
  ingredientId.value = 0
  quantity.value = action === 'adjust' ? lot?.quantity_remaining ?? null : null
  reason.value = ''
  expiryDate.value = ''
  supplierLotCode.value = ''
  actionError.value = ''
  requestKey.value = crypto.randomUUID()
  actionDialog.value?.showModal()
}

function onCancel(event: Event) {
  if (saving.value) event.preventDefault()
}

async function submit() {
  if (saving.value || !mode.value) return
  const lot = selected.value
  if (!lot && mode.value !== 'reconcile') return
  saving.value = true
  actionError.value = ''
  notice.value = ''
  try {
    switch (mode.value) {
      case 'reconcile': {
        const { data } = await api.post<{ data: { code: string } }>(endpoint + '/reconcile', {
          ingredient_id: ingredientId.value, quantity: quantity.value, expiry_date: expiryDate.value,
          supplier_lot_code: supplierLotCode.value || null, reason: reason.value, request_key: requestKey.value,
        })
        notice.value = 'Đã ghi nhận lô ' + data.data.code + '.'
        break
      }
      case 'adjust':
        await api.patch(endpoint + '/' + lot!.id + '/quantity', { quantity: quantity.value, expected_quantity: lot!.quantity_remaining, reason: reason.value })
        break
      case 'waste':
        await api.post('/staff/dashboard/inventory-transactions', {
          ingredient_id: lot!.ingredient_id, lot_id: lot!.id, quantity: quantity.value, type: 'WASTE',
          reason_code: lot!.expiry_status === 'expired' ? 'EXPIRED' : 'DAMAGED', note: reason.value, request_key: requestKey.value,
        })
        break
      default:
        await api.patch(endpoint + '/' + lot!.id + '/lock', { locked: mode.value === 'lock', reason: reason.value })
    }
    if (!notice.value) notice.value = 'Đã cập nhật lô ' + lot?.code + '.'
    actionDialog.value?.close()
    await load(1)
  } catch (e) {
    actionError.value = message(e)
  } finally {
    saving.value = false
  }
}

function showHistory(lot: Lot) {
  historyLot.value = lot
  history.value = undefined
  historyDialog.value?.showModal()
  void loadHistory(1)
}

async function loadHistory(target: number) {
  if (!historyLot.value) return
  const revision = ++historyRevision
  historyLoading.value = true
  historyError.value = ''
  try {
    const { data } = await api.get<History>(endpoint + '/' + historyLot.value.id + '/history', { params: { page: target } })
    if (revision === historyRevision) history.value = data
  } catch (e) {
    if (revision === historyRevision) historyError.value = message(e)
  } finally {
    if (revision === historyRevision) historyLoading.value = false
  }
}

onMounted(() => load(1))
</script>

<style scoped>
.lots-view { display: grid; grid-template-columns: minmax(0, 1fr); gap: 16px; min-width: 0; color: var(--color-text); }
.lot-header, .lot-filters, .lot-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; }
.lot-header { justify-content: space-between; }
.lot-header h2, .lot-dialog h3 { margin: 0; }
.lot-header p { margin: 4px 0 0; }
.lot-filters { align-items: end; }
.lot-filters label, .lot-dialog label { display: grid; gap: 4px; min-width: 0; max-width: 100%; }
.lot-filters label:first-child { flex: 0 1 325px; }
.lot-instruction { margin: 0; color: var(--color-text-muted); }
.lot-filters input, .lot-filters select, .lot-dialog :is(input, select, textarea) {
  color: var(--color-text);
  background: var(--color-surface);
  border: 1px solid var(--color-text-subtle);
  border-radius: 8px;
  padding: 8px 10px;
  min-height: 38px;
  font: inherit;
}
.lot-filters input::placeholder { color: var(--color-text-muted); opacity: 1; }
.lot-filters :is(input, select) { width: 100%; min-width: 0; }
.lot-scroll { overflow-x: auto; border: 1px solid var(--color-border); border-radius: 12px; }
.lot-table { width: 100%; min-width: 730px; border-collapse: collapse; background: var(--color-surface); }
.lot-table :is(th, td) { padding: 11px; border-bottom: 1px solid var(--color-border); text-align: left; vertical-align: top; }
.lot-table thead th { background: var(--color-background-alt); color: var(--color-text-muted); }
.lot-table tbody tr:last-child > * { border-bottom: 0; }
.lot-table a, small { display: block; margin-top: 4px; font-weight: 400; }
.lot-table a { color: var(--color-brand-ink); }
small { color: var(--color-text-muted); }
.lot-number { font-variant-numeric: tabular-nums; white-space: nowrap; }
.lot-link { padding: 0; border: 0; background: transparent; color: var(--color-brand-ink); font-weight: 700; text-decoration: underline; cursor: pointer; }
.attention, .lot-expiry--expired { color: var(--status-error-text); }
.lot-expiry--expiring { color: var(--status-warning-text); }
.lot-expiry:is(.lot-expiry--expiring, .lot-expiry--expired) { font-weight: 600; }
.lot-dialog { width: min(540px, calc(100vw - 32px)); max-height: 85dvh; overflow-y: auto; padding: 20px; border: 1px solid var(--color-border); border-radius: 12px; background: var(--color-surface); color: var(--color-text); }
.lot-dialog::backdrop { background: rgb(0 0 0 / 55%); }
.lot-dialog form { display: grid; gap: 12px; }
.lot-dialog p { margin: 0; }
.lot-dialog li + li { margin-top: 8px; }
:is(button, a, input, select, textarea, .lot-scroll):focus-visible { outline: 2px solid var(--color-brand-ink); outline-offset: 2px; }
</style>
