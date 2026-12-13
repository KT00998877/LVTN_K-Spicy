<template>
  <div class="suggestions-page">
    <header class="manager-heading">
      <div>
        <span class="eyebrow">QUẢN LÝ THỰC ĐƠN</span>
        <h2>Quản lí combo món ăn</h2>
        <p>
          Gợi ý món nên đi kèm với đồ uống cho từng món chính. Khách thấy gợi ý ngay trong
          màn hình tùy chỉnh món và được giảm giá combo khi thanh toán.
        </p>
      </div>
      <button class="manager-button primary" :disabled="loading" @click="openCreate()">
        Thêm gợi ý combo
      </button>
    </header>

    <div class="summary">
      <span>{{ rows.length }} gợi ý</span>
      <span>{{ activeCount }} đang hiển thị</span>
      <span v-if="totalSaving > 0">Tiết kiệm trung bình {{ money(totalSaving) }}/đơn</span>
    </div>

    <div class="filters">
      <input v-model="search" aria-label="Tìm kiếm" placeholder="Tìm theo tên món…" />
      <select v-model="status" aria-label="Trạng thái">
        <option value="all">Tất cả trạng thái</option>
        <option value="active">Đang hiển thị</option>
        <option value="hidden">Đang ẩn</option>
      </select>
      <button class="manager-button" :disabled="loading" @click="load()">Làm mới</button>
    </div>

    <p v-if="error" class="manager-notice error" role="alert">{{ error }}</p>
    <p v-if="loading" class="manager-notice" role="status">Đang tải dữ liệu…</p>

    <template v-else-if="!error">
      <p v-if="!filtered.length" class="manager-notice">
        Chưa có gợi ý combo nào. Bấm “Thêm gợi ý combo” để tạo món chính đi kèm đồ uống.
      </p>

      <div v-else class="table-wrap">
        <table>
          <thead>
            <tr>
              <th>Combo</th>
              <th>Món chính</th>
              <th>Món gợi ý</th>
              <th>Giá combo</th>
              <th>Tiết kiệm</th>
              <th>Trạng thái</th>
              <th>Thao tác</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="row in filtered" :key="row.id">
              <td>
                <strong>{{ row.title }}</strong>
                <small v-if="row.message">{{ row.message }}</small>
              </td>
              <td>{{ row.menu_item?.name ?? '—' }}</td>
              <td>{{ row.suggested_item?.name ?? '—' }}</td>
              <td class="number">
                {{ row.combo_price !== null ? money(row.combo_price) : 'Không ưu đãi' }}
                <small v-if="row.combo_price !== null">tổng {{ money(row.original_price) }}</small>
              </td>
              <td class="number">
                <strong v-if="row.saving > 0" class="saving">-{{ money(row.saving) }}</strong>
                <span v-else>—</span>
              </td>
              <td>
                <span class="status" :class="{ muted: !row.is_active }">
                  {{ row.is_active ? (row.starts_at || row.ends_at ? 'Đã bật theo lịch' : 'Đang hiển thị') : 'Đang ẩn' }}
                </span>
                <small v-if="row.starts_at">Từ {{ displaySchedule(row.starts_at) }}</small>
                <small v-if="row.ends_at">Đến {{ displaySchedule(row.ends_at) }}</small>
                <span v-if="row.sold_out_items.length" class="status sold-out">Đã hết: {{ row.sold_out_items.join(', ') }}</span>
              </td>
              <td class="actions">
                <button class="manager-button" @click="openEdit(row)">Sửa</button>
                <button class="manager-button danger" @click="remove(row)">Xoá</button>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </template>

    <dialog ref="dialog" @cancel="onCancel" @click="onBackdrop">
      <form @submit.prevent="save">
        <header>
          <div><h3>{{ editingId ? 'Chỉnh sửa combo' : 'Tạo combo món ăn' }}</h3><p class="dialog-intro">Chọn hai món và đối chiếu giá trước khi lưu.</p></div>
          <button type="button" class="dialog-close" aria-label="Đóng hộp thoại" :disabled="saving" @click="close">×</button>
        </header>

        <div class="form-body">
          <div class="combo-fields">
          <p v-if="formError" class="manager-notice error" role="alert">{{ formError }}</p>

          <ComboDishSelect id="combo-main" v-model="form.menu_item_id" label="Món chính" :options="mainOptions" :disabled="saving" />
          <ComboDishSelect id="combo-side" v-model="form.suggested_item_id" label="Món đi kèm" :options="sideOptions" :disabled="saving" />
          <p v-if="form.menu_item_id && form.suggested_item_id && form.menu_item_id === form.suggested_item_id" class="manager-notice error">
            Món gợi ý phải khác món chính.
          </p>

          <p v-if="soldOutError" class="manager-notice error" role="alert">{{ soldOutError }}</p>
          <div class="form-grid">
            <label>
              Giá combo (đ)
              <input
                v-model.number="form.combo_price"
                type="number"
                :min="minimumComboPrice"
                :max="retailTotal > 0 ? retailTotal - 1 : 9999999999"
                step="1"
                :aria-invalid="!!priceError"
                aria-describedby="combo-price-help"
                :disabled="saving"
                placeholder="Để trống nếu không ưu đãi"
              />
            </label>
            <label>
              Thứ tự hiển thị
              <input v-model.number="form.sort_order" type="number" min="0" max="65535" :disabled="saving" />
            </label>
          </div>
          <p v-if="comboHint" id="combo-price-help" class="help">{{ comboHint }}</p>
          <p v-if="priceError" class="price-error" role="alert">{{ priceError }}</p>

          <label>
            Tiêu đề hiển thị
            <input v-model="form.title" maxlength="150" :disabled="saving" placeholder="Bỏ trống để tự sinh (VD: Combo Mì cay + Trà đào)" />
          </label>

          <label>
            Mô tả ngắn
            <input v-model="form.message" maxlength="255" :disabled="saving" placeholder="VD: Thêm trà đào chỉ thêm 10.000đ" />
          </label>

          <fieldset class="combo-schedule" aria-describedby="combo-schedule-help">
            <legend>Thời gian áp dụng</legend>
            <div class="form-grid">
              <label>Bắt đầu <input v-model="form.starts_at" type="datetime-local" :disabled="saving" /></label>
              <label>Kết thúc <input v-model="form.ends_at" type="datetime-local" :disabled="saving"
                :aria-invalid="!!scheduleError" :aria-describedby="scheduleError ? 'combo-schedule-error' : undefined" /></label>
            </div>
            <small id="combo-schedule-help">Giờ Việt Nam. Bỏ trống mốc nào nếu không giới hạn mốc đó.</small>
            <p v-if="scheduleError" id="combo-schedule-error" class="manager-notice error" role="alert">{{ scheduleError }}</p>
          </fieldset>

          <label class="check">
            <input v-model="form.is_active" type="checkbox" :disabled="saving" />
            Hiển thị gợi ý cho khách
          </label>
          </div>
          <aside class="price-review" aria-labelledby="combo-price-review-title" aria-live="polite">
            <h4 id="combo-price-review-title">Đối chiếu giá combo</h4>
            <p v-if="!selectedMain || !selectedSide" class="review-empty">Chọn đủ hai món để xem giá bán lẻ và giá vốn.</p>
            <template v-else>
              <div class="selected-dishes"><strong>{{ selectedMain.name }}</strong><span>+</span><strong>{{ selectedSide.name }}</strong></div>
              <dl>
                <div><dt>Tổng giá bán lẻ</dt><dd>{{ money(retailTotal) }}</dd></div>
                <div><dt>Giá vốn món chính</dt><dd>{{ money(selectedMain.cost_price) }}</dd></div>
                <div><dt>Giá vốn món đi kèm</dt><dd>{{ money(selectedSide.cost_price) }}</dd></div>
                <div><dt>Tổng giá vốn</dt><dd>{{ money(totalCost) }}</dd></div>
                <div><dt>Giá combo tối thiểu</dt><dd>{{ money(minimumComboPrice) }}</dd></div>
                <div><dt>Được giảm tối đa</dt><dd>{{ money(Math.max(0, retailTotal - minimumComboPrice)) }}</dd></div>
                <div class="review-price"><dt>Giá combo</dt><dd>{{ hasComboPrice ? money(Number(form.combo_price)) : 'Chưa nhập giá' }}</dd></div>
                <div v-if="hasComboPrice"><dt>Khách tiết kiệm</dt><dd>{{ money(Math.max(0, retailTotal - Number(form.combo_price))) }}</dd></div>
              </dl>
            </template>
          </aside>
        </div>

        <footer>
          <button type="button" class="manager-button" :disabled="saving" @click="close">Hủy</button>
          <button
            class="manager-button primary"
            :disabled="saving || !!priceError || !!soldOutError || !!scheduleError || !form.menu_item_id || !form.suggested_item_id || form.menu_item_id === form.suggested_item_id"
          >
            {{ saving ? 'Đang lưu…' : editingId ? 'Lưu thay đổi' : 'Tạo combo' }}
          </button>
        </footer>
      </form>
    </dialog>
  </div>
</template>

<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { useAppDialog } from '@/composables/useAppDialog'
import ComboDishSelect from '@/components/manager/promotions/ComboDishSelect.vue'
import {
  createMenuSuggestion,
  deleteMenuSuggestion,
  listMenuSuggestions,
  listSuggestionOptions,
  updateMenuSuggestion,
  type ManagerMenuSuggestion,
  type MenuSuggestionPayload,
  type SuggestionOption,
} from '@/api/menuSuggestion'

const rows = ref<ManagerMenuSuggestion[]>([])
const appDialog = useAppDialog()
const options = ref<SuggestionOption[]>([])
const loading = ref(false)
const error = ref('')
const formError = ref('')
const saving = ref(false)

const search = ref('')
const status = ref<'all' | 'active' | 'hidden'>('all')

const dialog = ref<HTMLDialogElement>()
const editingId = ref<number | null>(null)

const defaults = () => ({
  menu_item_id: 0,
  suggested_item_id: 0,
  title: '',
  message: '',
  combo_price: null as number | null,
  starts_at: '',
  ends_at: '',
  is_active: true,
  sort_order: 0,
})
const form = reactive(defaults())

const money = (n: number) => n.toLocaleString('vi-VN') + ' đ'
const displaySchedule = (value: string) => `${value.slice(11, 16)} ${value.slice(0, 10).split('-').reverse().join('/')}`
const scheduleError = computed(() => form.starts_at && form.ends_at && form.ends_at <= form.starts_at
  ? 'Thời điểm kết thúc phải sau thời điểm bắt đầu.'
  : '')

const activeCount = computed(() => rows.value.filter((r) => r.is_active).length)
const totalSaving = computed(() => rows.value.reduce((sum, r) => sum + (r.is_active ? r.saving : 0), 0))

const filtered = computed(() =>
  rows.value.filter((r) => {
    const keyword = search.value.trim().toLocaleLowerCase('vi')
    const matchesSearch =
      !keyword ||
      r.title.toLocaleLowerCase('vi').includes(keyword) ||
      (r.menu_item?.name ?? '').toLocaleLowerCase('vi').includes(keyword) ||
      (r.suggested_item?.name ?? '').toLocaleLowerCase('vi').includes(keyword)
    const matchesStatus =
      status.value === 'all' ||
      (status.value === 'active' ? r.is_active : !r.is_active)
    return matchesSearch && matchesStatus
  }),
)

/** Món chính: mọi món. Món gợi ý: ưu tiên nhóm đồ uống, cho phép chọn mọi món. */
const mainOptions = computed(() => options.value)
const sideOptions = computed(() => {
  const drinks = options.value.filter((o) => o.category_slug === 'do-uong')
  const rest = options.value.filter((o) => o.category_slug !== 'do-uong')
  return [...drinks, ...rest]
})

const selectedMain = computed(() => options.value.find(item => item.id === form.menu_item_id))
const selectedSide = computed(() => options.value.find(item => item.id === form.suggested_item_id))
/** Món đã chọn nhưng hết hàng → chặn lưu và báo lý do. */
const soldOutError = computed(() => {
  if (selectedMain.value && !selectedMain.value.is_available) return `“${selectedMain.value.name}” đã hết hàng. Vui lòng chọn món chính khác.`
  if (selectedSide.value && !selectedSide.value.is_available) return `“${selectedSide.value.name}” đã hết hàng. Vui lòng chọn món đi kèm khác.`
  return ''
})
const retailTotal = computed(() => (selectedMain.value?.price ?? 0) + (selectedSide.value?.price ?? 0))
const totalCost = computed(() => (Math.round((selectedMain.value?.cost_price ?? 0) * 100) + Math.round((selectedSide.value?.cost_price ?? 0) * 100)) / 100)
const hasComboPrice = computed(() => form.combo_price !== null && String(form.combo_price) !== '')
const minimumComboPrice = computed(() => Math.ceil(totalCost.value))
const priceError = computed(() => {
  if (!hasComboPrice.value || !selectedMain.value || !selectedSide.value) return ''
  const price = Number(form.combo_price)
  if (price < minimumComboPrice.value) return `Giá combo tối thiểu là ${money(minimumComboPrice.value)}, bằng tổng giá vốn hai món.`
  if (price >= retailTotal.value) return `Giá combo phải thấp hơn tổng giá bán lẻ ${money(retailTotal.value)}.`
  return ''
})

/** Nhắc giá combo so với tổng giá 2 món. */
const comboHint = computed(() => {
  if (!form.menu_item_id || !form.suggested_item_id) return ''
  const main = options.value.find((o) => o.id === form.menu_item_id)
  const side = options.value.find((o) => o.id === form.suggested_item_id)
  if (!main || !side) return ''
  const total = main.price + side.price
  if (!hasComboPrice.value) {
    return `Giá gốc khi mua riêng: ${money(total)}. Để trống nếu chỉ gợi ý mà không ưu đãi.`
  }
  const price = Number(form.combo_price)
  if (price >= total) {
    return `Giá combo phải thấp hơn ${money(total)} để khách thấy ưu đãi.`
  }
  return `Khách tiết kiệm ${money(total - price)} khi mua theo combo.`
})

async function load() {
  loading.value = true
  error.value = ''
  try {
    const [list, opts] = await Promise.all([listMenuSuggestions({ per_page: 100 }), listSuggestionOptions()])
    rows.value = list.data
    options.value = opts
  } catch (e: any) {
    error.value =
      Object.values(e?.response?.data?.errors || {}).flat().join(' ') ||
      e?.response?.data?.message ||
      'Không tải được danh sách gợi ý. Vui lòng thử lại.'
  } finally {
    loading.value = false
  }
}

function openCreate() {
  editingId.value = null
  Object.assign(form, defaults())
  formError.value = ''
  dialog.value?.showModal()
}

function openEdit(row: ManagerMenuSuggestion) {
  editingId.value = row.id
  Object.assign(form, {
    menu_item_id: row.menu_item_id,
    suggested_item_id: row.suggested_item_id,
    title: row.title ?? '',
    message: row.message ?? '',
    combo_price: row.combo_price,
    starts_at: row.starts_at ?? '',
    ends_at: row.ends_at ?? '',
    is_active: row.is_active,
    sort_order: row.sort_order,
  })
  formError.value = ''
  dialog.value?.showModal()
}

function close() {
  if (!saving.value) dialog.value?.close()
}

function onCancel(e: Event) {
  if (saving.value) e.preventDefault()
}

function onBackdrop(e: MouseEvent) {
  if (e.target === dialog.value) close()
}

async function save() {
  if (saving.value || priceError.value || soldOutError.value || scheduleError.value ||
      !form.menu_item_id || !form.suggested_item_id || form.menu_item_id === form.suggested_item_id) return
  saving.value = true
  formError.value = ''
  try {
    const payload: MenuSuggestionPayload = {
      menu_item_id: form.menu_item_id,
      suggested_item_id: form.suggested_item_id,
      title: form.title.trim() || null,
      message: form.message.trim() || null,
      combo_price: hasComboPrice.value ? Number(form.combo_price) : null,
      starts_at: form.starts_at || null,
      ends_at: form.ends_at || null,
      is_active: form.is_active,
      sort_order: form.sort_order,
    }
    if (editingId.value) {
      await updateMenuSuggestion(editingId.value, payload)
    } else {
      await createMenuSuggestion(payload)
    }
    dialog.value?.close()
    await load()
  } catch (e: any) {
    formError.value =
      Object.values(e?.response?.data?.errors || {}).flat().join(' ') ||
      e?.response?.data?.message ||
      'Không lưu được gợi ý. Vui lòng thử lại.'
  } finally {
    saving.value = false
  }
}

async function remove(row: ManagerMenuSuggestion) {
  if (!await appDialog.confirm({ title: 'Xóa gợi ý món?', message: `“${row.title}” sẽ bị xóa khỏi danh sách gợi ý.`, confirmLabel: 'Xóa gợi ý', tone: 'danger' })) return
  error.value = ''
  try {
    await deleteMenuSuggestion(row.id)
    await load()
  } catch (e: any) {
    error.value = e?.response?.data?.message || 'Không xoá được gợi ý. Vui lòng thử lại.'
  }
}

onMounted(load)
</script>

<style scoped>
.suggestions-page {
  display: flex;
  flex-direction: column;
  gap: 18px;
}

.summary,
.filters {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 16px;
}

.summary {
  padding: 18px;
  background: #eaf2ed;
  border-radius: 10px;
  font-size: 14px;
}

.filters input {
  flex: 1;
  min-width: 200px;
}

.table-wrap {
  overflow-x: auto;
  background: white;
  border: 1px solid var(--color-border);
  border-radius: 12px;
}

table {
  width: 100%;
  min-width: 900px;
  border-collapse: collapse;
  font-size: 13px;
}

th,
td {
  text-align: left;
  padding: 16px;
  border-bottom: 1px solid #edf1ee;
  vertical-align: top;
}

th {
  background: var(--color-brand-soft);
  color: #63736b;
  font-size: 12px;
}

small {
  display: block;
  color: #64748b;
  margin-top: 4px;
  font-size: 11px;
}

.number {
  white-space: nowrap;
  font-variant-numeric: tabular-nums;
}

.saving {
  color: #166534;
}

.status {
  white-space: nowrap;
  padding: 5px 8px;
  border-radius: 5px;
  background: #eaf5ee;
  color: #166534;
  font-size: 12px;
}

.status.muted {
  background: #f1f5f9;
  color: #64748b;
}

.status.sold-out {
  display: inline-block;
  margin-top: 6px;
  background: #fdecea;
  color: #b42318;
}

.actions {
  display: flex;
  gap: 8px;
}

input,
select,
textarea {
  padding: 11px;
  border: 1px solid var(--color-border-strong);
  border-radius: 7px;
  font: inherit;
  box-sizing: border-box;
  min-width: 0;
}

.primary {
  background: var(--color-brand-action);
  color: white;
}

.danger {
  color: #b42318;
}

dialog { position: fixed; inset: 0; margin: auto; width: min(1000px, calc(100vw - 32px)); max-width: none; max-height: calc(100dvh - 32px); box-sizing: border-box; padding: 0; border: 1px solid var(--color-border); border-radius: 20px; background: var(--color-surface); color: var(--color-text); font: 15px var(--font-ui); box-shadow: 0 24px 80px rgb(40 18 12 / 24%); }
dialog::backdrop { background: rgb(26 14 6 / 48%); }
dialog form { display: flex; flex-direction: column; max-height: calc(100dvh - 34px); }
dialog header, dialog footer { display: flex; justify-content: space-between; align-items: flex-start; gap: 16px; padding: 24px 28px; border-bottom: 1px solid var(--color-border); }
dialog header h3 { margin: 0; font-size: 22px; line-height: 1.35; }
.dialog-intro { margin: 8px 0 0; color: var(--color-text-muted); line-height: 1.5; }
dialog button { cursor: pointer; min-height: 44px; }
.dialog-close { flex-shrink: 0; width: 44px; padding: 0; border: 0; border-radius: 10px; background: transparent; color: var(--color-text); font-size: 28px; }
.dialog-close:hover { background: var(--color-background); }
.form-body { display: grid; grid-template-columns: minmax(0, 1.3fr) minmax(0, 1fr); gap: 28px; padding: 28px; overflow-y: auto; min-height: 0; }
.combo-fields { display: grid; align-content: start; gap: 18px; min-width: 0; }
.form-body label { display: flex; flex-direction: column; gap: 8px; font-weight: 600; }
.form-body :is(input:not([type='checkbox']), select) { width: 100%; min-height: 46px; background: var(--color-surface); color: var(--color-text); font-weight: 400; border-radius: 10px; }
.form-grid { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); gap: 16px; }
.combo-schedule { min-width: 0; margin: 0; padding: 12px; border: 1px solid var(--color-border-strong); border-radius: 10px; }
.combo-schedule legend { padding: 0 4px; font-weight: 600; }
.combo-schedule small { display: block; margin-top: 8px; color: var(--color-text-muted); }
.form-body .check { flex-direction: row; align-items: center; gap: 10px; }
.check input { width: 18px; height: 18px; accent-color: var(--color-brand-action); }
.help { margin: 0; color: var(--color-text-muted); font-size: 13px; line-height: 1.65; }
.price-error { margin: 0; padding: 12px; border-radius: 10px; background: var(--color-brand-soft); color: var(--color-text); font-size: 14px; line-height: 1.6; }
.price-review { min-width: 0; align-self: start; padding: 24px; border-radius: 16px; background: var(--color-background); }
.price-review h4 { margin: 0 0 20px; font-size: 17px; }
.selected-dishes { display: grid; gap: 8px; line-height: 1.5; padding-bottom: 20px; overflow-wrap: anywhere; }
.selected-dishes span { color: var(--color-text-muted); }
.price-review dl { margin: 0; }
.price-review dl div { display: flex; justify-content: space-between; gap: 16px; padding-block: 12px; border-bottom: 1px solid var(--color-border); line-height: 1.5; }
.price-review dt { color: var(--color-text-muted); }
.price-review dd { margin: 0; font-weight: 700; text-align: right; }
.price-review .review-price { padding-block: 18px; font-size: 18px; }
.review-empty { margin: 0; color: var(--color-text-muted); line-height: 1.65; }
dialog footer { justify-content: flex-end; align-items: center; border-bottom: 0; border-top: 1px solid var(--color-border); padding-block: 18px; }
dialog footer button { padding: 10px 18px; border: 1px solid var(--color-border); border-radius: 10px; background: var(--color-surface); color: var(--color-text); font: inherit; font-weight: 650; }
dialog footer .primary { background: var(--color-brand-action); color: var(--color-text-inverse); border-color: transparent; }
dialog button:disabled { opacity: .55; cursor: default; }
dialog :is(button, input, select):focus-visible { outline: 3px solid var(--color-text); outline-offset: 3px; }
@media(max-width: 800px) { .form-body { grid-template-columns: 1fr; } }
@media(max-width: 500px) { .form-grid { grid-template-columns: 1fr; } dialog header, dialog footer, .form-body { padding: 20px; } dialog footer button { flex: 1; } }
</style>
