<template>
  <main class="access-page">
    <header class="access-heading">
      <div>
        <span class="eyebrow">NHÂN SỰ · K-SPICY</span>
        <h1>{{ permissionsMode ? 'Tài khoản & phân quyền' : 'Quản lý tài khoản' }}</h1>
        <p>Quản lý tài khoản, vai trò và quyền thao tác của nhân viên tại một nơi.</p>
      </div>
      <button class="manager-button primary" type="button" :disabled="loading" @click="edit()">+ Thêm tài khoản</button>
    </header>

    <section class="access-overview" aria-label="Tổng quan tài khoản">
      <div class="overview-lead">
        <span class="overview-caption">PHẠM VI TRUY CẬP</span>
        <strong>Đúng người, đúng thao tác.</strong>
        <p>Vai trò xác định khu vực làm việc. Quyền riêng cho tài khoản Bếp kiểm soát nhập sổ, chốt sổ và báo hết món.</p>
      </div>
      <div class="overview-stat"><strong>{{ total }}</strong><span>Tài khoản phù hợp</span></div>
      <div class="overview-stat"><strong>{{ roles.length }}</strong><span>Vai trò hệ thống</span></div>
    </section>

    <section class="access-workspace" aria-label="Danh sách tài khoản">
      <div class="workspace-heading">
        <div>
          <h2>Danh sách tài khoản</h2>
          <p>Chọn một tài khoản để xem và chỉnh quyền.</p>
        </div>
        <span class="workspace-count">{{ total }} kết quả</span>
      </div>

      <div v-if="!permissionsMode" class="scope-switch" aria-label="Loại tài khoản">
        <button type="button" :class="{ selected: filter.staff !== '1' }" :aria-pressed="filter.staff !== '1'" @click="setScope(false)">Tất cả tài khoản</button>
        <button type="button" :class="{ selected: filter.staff === '1' }" :aria-pressed="filter.staff === '1'" @click="setScope(true)">Chỉ nhân viên</button>
      </div>

      <form class="filters" @submit.prevent="load(1)">
        <label class="search-field">
          <span class="sr-only">Tìm tài khoản</span>
          <span aria-hidden="true">⌕</span>
          <input v-model="filter.search" type="search" placeholder="Tìm tên, email hoặc số điện thoại" maxlength="150" />
        </label>
        <label class="select-field"><span class="sr-only">Vai trò</span><select v-model="filter.role"><option value="">Tất cả vai trò</option><option v-for="role in roles" :key="role.code" :value="role.code">{{ role.name }}</option></select></label>
        <label class="select-field"><span class="sr-only">Trạng thái</span><select v-model="filter.active"><option value="">Tất cả trạng thái</option><option value="1">Đang hoạt động</option><option value="0">Đã khóa</option></select></label>
        <button class="manager-button" type="submit" :disabled="loading">Áp dụng</button>
      </form>

      <div v-if="permissionsMode" class="role-strip" aria-label="Lọc nhanh theo vai trò">
        <button type="button" :class="{ selected: !filter.role }" :aria-pressed="!filter.role" @click="selectRole('')">Tất cả</button>
        <button v-for="role in roles" :key="role.code" type="button" :class="{ selected: filter.role === role.code }" :aria-pressed="filter.role === role.code" @click="selectRole(role.code)">
          {{ role.name }} <span>{{ role.users_count }}</span>
        </button>
      </div>

      <p v-if="success" class="feedback success" role="status">{{ success }}</p>
      <div v-if="error" class="feedback error" role="alert">{{ error }} <button type="button" @click="load(page)">Thử lại</button></div>
      <p v-if="loading" class="loading-state" role="status">Đang tải tài khoản…</p>
      <template v-else-if="!error">
        <div v-if="accounts.length" class="table-wrap">
          <table>
            <thead><tr><th scope="col">Nhân sự</th><th scope="col">Vai trò</th><th scope="col">Quyền thao tác riêng</th><th scope="col">Trạng thái</th><th scope="col"><span class="sr-only">Thao tác</span></th></tr></thead>
            <tbody>
              <tr v-for="account in accounts" :key="account.id">
                <td data-label="Nhân sự"><div class="person"><span class="avatar" aria-hidden="true">{{ initials(account.name) }}</span><div><strong>{{ account.name }}</strong><small>{{ account.email }}</small><small v-if="account.phone">{{ account.phone }}</small></div></div></td>
                <td data-label="Vai trò"><span class="role-badge">{{ account.roles.map(roleName).join(', ') || 'Chưa gán' }}</span></td>
                <td data-label="Quyền riêng">
                  <div v-if="account.roles.includes('KITCHEN')" class="permission-list">
                    <span v-if="account.can_edit_daily_stock">Nhập sổ kho</span>
                    <span v-if="account.can_close_daily_stock">Chốt sổ kho</span>
                    <span v-if="account.can_report_sold_out">Báo hết món</span>
                    <span v-if="!account.can_edit_daily_stock && !account.can_close_daily_stock && !account.can_report_sold_out" class="muted">Chưa cấp quyền riêng</span>
                  </div>
                  <div v-else-if="account.roles.includes('CUSTOMER') && (account.cod_blocked || account.cod_penalty_pending)" class="permission-list"><span v-if="account.cod_blocked" class="status inactive">COD bị khóa</span><span v-if="account.cod_penalty_pending">Chờ thu phụ phí 20.000đ</span></div>
                  <span v-else class="muted">Theo vai trò</span>
                </td>
                <td data-label="Trạng thái"><span class="status" :class="{ inactive: !account.is_active }">{{ account.is_active ? 'Hoạt động' : 'Đã khóa' }}</span></td>
                <td class="action-cell"><button class="manager-button" type="button" :aria-label="`Chỉnh quyền tài khoản ${account.name}`" @click="edit(account)">{{ permissionsMode ? 'Chỉnh quyền' : 'Chỉnh sửa' }}</button></td>
              </tr>
            </tbody>
          </table>
        </div>
        <div v-else class="empty-state"><strong>Không tìm thấy tài khoản</strong><p>Thử thay đổi từ khóa hoặc bộ lọc để xem thêm kết quả.</p><button class="manager-button" type="button" @click="resetFilters">Xóa bộ lọc</button></div>
        <nav v-if="lastPage > 1" class="pagination" aria-label="Phân trang tài khoản"><button class="manager-button" type="button" :disabled="page <= 1" @click="load(page - 1)">Trước</button><span>Trang {{ page }} / {{ lastPage }}</span><button class="manager-button" type="button" :disabled="page >= lastPage" @click="load(page + 1)">Sau</button></nav>
      </template>
    </section>

    <dialog ref="dialog" class="account-dialog" @cancel="cancel">
      <form @submit.prevent="save">
        <header class="dialog-heading">
          <div><span class="eyebrow">{{ editingId ? `TÀI KHOẢN #${editingId}` : 'TÀI KHOẢN MỚI' }}</span><h2>{{ editingId ? 'Chỉnh sửa tài khoản' : 'Thêm tài khoản' }}</h2><p>Thông tin nhân sự và phạm vi truy cập.</p></div>
          <button class="close-button" type="button" :disabled="saving" aria-label="Đóng" @click="dialog?.close()">×</button>
        </header>
        <div class="dialog-body">
          <p v-if="formError" class="feedback error" role="alert">{{ formError }}</p>
          <fieldset :disabled="saving">
            <section class="form-section" aria-labelledby="identity-title">
              <div class="section-title"><span>01</span><div><h3 id="identity-title">Thông tin tài khoản</h3><p>Thông tin dùng để nhận diện và đăng nhập.</p></div></div>
              <div class="field-grid">
                <label>Họ tên<input v-model="form.name" required maxlength="100" autocomplete="off" /></label>
                <label>Email<input v-model="form.email" type="email" required maxlength="150" autocomplete="off" :readonly="editingCustomer" /></label>
                <label>Số điện thoại<input v-model="form.phone" type="tel" maxlength="20" /></label>
                <label>Vai trò<select v-model="form.role" required :disabled="editingCustomer || editingId === staff.currentUserId"><option value="" disabled>Chọn vai trò</option><option v-for="role in roles" :key="role.code" :value="role.code">{{ role.name }}</option></select></label>
              </div>
            </section>

            <section class="form-section" aria-labelledby="permission-title">
              <div class="section-title"><span>02</span><div><h3 id="permission-title">Phạm vi & quyền thao tác</h3><p>Chỉ cấp quyền cần thiết cho công việc của tài khoản này.</p></div></div>
              <div v-if="selectedRole" class="role-summary"><strong>{{ selectedRole.name }}</strong><p>{{ selectedRole.scopes.join(' · ') }}</p></div>
              <div v-if="form.role === 'KITCHEN'" class="permission-options">
                <label class="permission-option"><input v-model="form.can_edit_daily_stock" type="checkbox" /><span><strong>Nhập sổ kho</strong><small>Ghi số lượng thực nhận và chỉnh bản nháp sổ ngày.</small></span></label>
                <label class="permission-option"><input v-model="form.can_close_daily_stock" type="checkbox" /><span><strong>Chốt sổ kho</strong><small>Hoàn tất đối chiếu kho. Quyền này đồng thời cho phép nhập sổ.</small></span></label>
                <label class="permission-option"><input v-model="form.can_report_sold_out" type="checkbox" /><span><strong>Báo hết món</strong><small>Tạm ngừng bán món hoặc mở bán lại khi bếp đã sẵn sàng.</small></span></label>
              </div>
              <label v-else-if="editingId && form.role === 'CUSTOMER'" class="active-check"><input v-model="form.cod_blocked" type="checkbox" /><span><strong>Khóa thanh toán COD</strong><small>Chỉ quản lý được mở lại COD sau khi khách boom hàng. Phụ phí của đơn online đầu tiên vẫn được áp dụng nếu chưa thanh toán.</small></span></label>
              <p v-else-if="form.role" class="scope-note">Vai trò này hiện sử dụng phạm vi chức năng cố định. Quyền thao tác riêng đang áp dụng cho tài khoản Bếp.</p>
              <p v-else class="scope-note">Chọn vai trò để xem phạm vi truy cập.</p>
              <label class="active-check"><input v-model="form.is_active" type="checkbox" :disabled="editingId === staff.currentUserId" /><span><strong>Cho phép đăng nhập</strong><small>Tắt để khóa quyền truy cập của tài khoản.</small></span></label>
            </section>

            <section v-if="canSetPassword" class="form-section" aria-labelledby="security-title">
              <div class="section-title"><span>03</span><div><h3 id="security-title">Bảo mật</h3><p>{{ editingId ? 'Bỏ trống nếu giữ mật khẩu hiện tại.' : 'Đặt mật khẩu đăng nhập ban đầu.' }}</p></div></div>
              <div class="field-grid"><label>{{ editingId ? 'Mật khẩu mới' : 'Mật khẩu' }}<input v-model="form.password" type="password" :required="!editingId" minlength="8" maxlength="128" autocomplete="new-password" /></label><label>Xác nhận mật khẩu<input v-model="form.password_confirmation" type="password" :required="!!form.password" maxlength="128" autocomplete="new-password" /></label></div>
              <p class="field-hint">Tối thiểu 8 ký tự, gồm chữ và số. Đổi vai trò, quyền hoặc mật khẩu sẽ thu hồi phiên đăng nhập cũ.</p>
            </section>
          </fieldset>
        </div>
        <footer class="dialog-actions"><button class="manager-button" type="button" :disabled="saving" @click="dialog?.close()">Hủy</button><button class="manager-button primary" type="submit" :disabled="saving">{{ saving ? 'Đang lưu…' : 'Lưu tài khoản' }}</button></footer>
      </form>
    </dialog>
  </main>
</template>

<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useStaffStore } from '@/stores/staff'
import { beginRead } from '@/utils/realtime'
import { useRealtimeRefresh } from '@/composables/useRealtimeRefresh'
import api from '@/api/client'

interface Account { id: number; name: string; email: string; phone: string | null; roles: string[]; is_active: boolean; cod_blocked: boolean; cod_penalty_pending: boolean; can_edit_daily_stock: boolean; can_close_daily_stock: boolean; can_report_sold_out: boolean }
interface RoleInfo { code: string; name: string; scopes: string[]; users_count: number }
const route = useRoute()
const router = useRouter()
const staff = useStaffStore()
const permissionsMode = computed(() => route.path.endsWith('/permissions'))
const roles = ref<RoleInfo[]>([])
const accounts = ref<Account[]>([])
const total = ref(0)
const page = ref(1)
const lastPage = ref(1)
const loading = ref(false)
const error = ref('')
const success = ref('')
const filter = reactive({ search: '', role: '', active: '', staff: route.query.staff === '1' ? '1' : '' })
let applied = { ...filter }
let requestId = 0
const liveReads = {}
const dialog = ref<HTMLDialogElement>()
const editingId = ref<number | null>(null)
const editingCustomer = ref(false)
const saving = ref(false)
const formError = ref('')
const form = reactive({ name: '', email: '', phone: '', role: '', is_active: true, cod_blocked: false, can_edit_daily_stock: false, can_close_daily_stock: false, can_report_sold_out: false, password: '', password_confirmation: '' })
const selectedRole = computed(() => roles.value.find(role => role.code === form.role))
const canSetPassword = computed(() => !editingId.value || (!editingCustomer.value && form.role !== 'CUSTOMER'))
const roleName = (code: string) => roles.value.find(role => role.code === code)?.name || code
const initials = (name: string) => name.trim().split(/\s+/).slice(-2).map(word => word[0]?.toUpperCase()).join('')

async function load(p = 1, quiet = false) {
  const id = ++requestId
  if (p === 1 && !quiet) applied = { ...filter }
  if (!quiet) { loading.value = true; error.value = '' }
  const fresh = beginRead(liveReads, 'list', quiet)
  try {
    const [users, roleResponse] = await Promise.all([
      api.get('/staff/dashboard/accounts', { params: { ...applied, page: p } }),
      api.get('/staff/dashboard/roles'),
    ])
    if (!fresh() || id !== requestId) return
    accounts.value = users.data.data
    total.value = users.data.total
    page.value = users.data.current_page
    lastPage.value = users.data.last_page
    roles.value = roleResponse.data.data
    error.value = ''
  } catch (cause) {
    if (quiet) throw cause
    if (id === requestId) error.value = 'Không tải được tài khoản.'
  } finally {
    if (id === requestId && !quiet) loading.value = false
  }
}
function selectRole(code: string) { filter.role = code; void load(1) }
function setScope(staffOnly: boolean) { void router.replace({ query: { ...route.query, staff: staffOnly ? '1' : undefined } }) }
function resetFilters() { Object.assign(filter, { search: '', role: '', active: '', staff: route.query.staff === '1' ? '1' : '' }); void load(1) }
function edit(account?: Account) {
  editingId.value = account?.id ?? null
  editingCustomer.value = account?.roles.includes('CUSTOMER') ?? false
  Object.assign(form, {
    name: account?.name || '', email: account?.email || '', phone: account?.phone || '',
    role: editingCustomer.value ? 'CUSTOMER' : account?.roles.length === 1 ? account.roles[0] : '',
    is_active: account?.is_active ?? true,
    cod_blocked: account?.cod_blocked ?? false,
    can_edit_daily_stock: account?.can_edit_daily_stock ?? false,
    can_close_daily_stock: account?.can_close_daily_stock ?? false,
    can_report_sold_out: account?.can_report_sold_out ?? false,
    password: '', password_confirmation: '',
  })
  formError.value = account && !editingCustomer.value && account.roles.length > 1 ? 'Tài khoản đang có nhiều vai trò. Hãy chọn một vai trò để chuẩn hóa quyền truy cập.' : ''
  dialog.value?.showModal()
}
function cancel(event: Event) { if (saving.value) event.preventDefault() }
async function save() {
  if (saving.value) return
  if (canSetPassword.value && form.password !== form.password_confirmation) { formError.value = 'Mật khẩu xác nhận chưa khớp.'; return }
  saving.value = true
  formError.value = ''
  try {
    const password = canSetPassword.value ? form.password || undefined : undefined
    const payload = { ...form, phone: form.phone || null, password, password_confirmation: password ? form.password_confirmation : undefined }
    if (editingId.value) await api.patch('/staff/dashboard/accounts/' + editingId.value, payload)
    else await api.post('/staff/dashboard/accounts', payload)
    dialog.value?.close()
    form.password = ''
    form.password_confirmation = ''
    success.value = 'Đã lưu tài khoản và quyền truy cập.'
    await load(page.value)
  } catch (cause: any) {
    formError.value = Object.values(cause?.response?.data?.errors || {}).flat().join(' ') || cause?.response?.data?.message || 'Không lưu được tài khoản.'
  } finally { saving.value = false }
}
watch(() => route.path, () => { dialog.value?.close(); resetFilters(); success.value = '' })
watch(() => route.query.staff, () => { filter.staff = route.query.staff === '1' ? '1' : ''; void load(1) })
onMounted(() => load())
useRealtimeRefresh(() => load(page.value, true), () => !loading.value && !saving.value)
</script>

<style scoped>
.access-page { display: grid; gap: 24px; color: var(--color-text); }
.access-heading { display: flex; justify-content: space-between; align-items: end; gap: 20px; }
.access-heading h1 { margin: 8px 0 6px; font-size: clamp(27px, 3vw, 38px); letter-spacing: -.045em; line-height: 1.15; }
.access-heading p, .workspace-heading p, .dialog-heading p { margin: 0; color: var(--color-text-muted); line-height: 1.5; }
.access-overview { display: grid; grid-template-columns: minmax(0, 1fr) repeat(2, 170px); align-items: stretch; overflow: hidden; border-radius: 18px; background: #2d2020; color: #fff8f3; }
.overview-lead { padding: 24px 28px; }
.overview-caption { color: #f7b6aa; font-size: 11px; font-weight: 750; letter-spacing: .14em; }
.overview-lead strong { display: block; margin-top: 8px; font-size: 23px; letter-spacing: -.03em; }
.overview-lead p { max-width: 64ch; margin: 8px 0 0; color: #f1d9d2; font-size: 13px; line-height: 1.55; }
.overview-stat { display: flex; flex-direction: column; justify-content: center; padding: 24px; border-left: 1px solid #594847; }
.overview-stat strong { font-size: 31px; font-variant-numeric: tabular-nums; }
.overview-stat span { color: #f1d9d2; font-size: 12px; }
.access-workspace { overflow: hidden; border: 1px solid var(--color-border); border-radius: 18px; background: var(--color-surface); }
.workspace-heading { display: flex; justify-content: space-between; align-items: center; gap: 16px; padding: 24px 26px 12px; }
.workspace-heading h2 { margin: 0 0 4px; font-size: 19px; }
.workspace-count { padding: 7px 11px; border-radius: 999px; background: #f9eee9; color: #8b2520; font-size: 12px; font-weight: 700; white-space: nowrap; }
.filters { display: flex; gap: 10px; flex-wrap: wrap; padding: 10px 26px 20px; }
.scope-switch { display: flex; gap: 7px; padding: 12px 26px 2px; }
.scope-switch button { padding: 9px 12px; border: 1px solid var(--color-border); border-radius: 8px; background: var(--color-surface); color: var(--color-text); font: inherit; font-size: 12px; font-weight: 700; cursor: pointer; }
.scope-switch button.selected { border-color: #b72e29; background: #fff0e9; color: #8b2520; }
.search-field { display: flex; align-items: center; flex: 1; min-width: 250px; gap: 9px; padding: 0 12px; border: 1px solid var(--color-border-strong); border-radius: 9px; color: var(--color-text-muted); }
.search-field > span[aria-hidden] { font-size: 23px; line-height: 1; }
.search-field input { width: 100%; min-height: 42px; border: 0; outline: 0; background: transparent; color: var(--color-text); font: inherit; }
.select-field select { min-height: 44px; padding: 0 32px 0 12px; border: 1px solid var(--color-border-strong); border-radius: 9px; background: var(--color-surface); color: var(--color-text); font: inherit; }
.role-strip { display: flex; gap: 8px; overflow-x: auto; padding: 0 26px 18px; }
.role-strip button { flex: none; padding: 8px 12px; border: 1px solid var(--color-border); border-radius: 999px; background: var(--color-surface); color: var(--color-text); font: inherit; font-size: 12px; font-weight: 600; cursor: pointer; }
.role-strip button.selected { border-color: #a62e27; background: #fce9e3; color: #8b2520; }
.role-strip span { margin-left: 4px; opacity: .7; font-variant-numeric: tabular-nums; }
.table-wrap { overflow-x: auto; }
table { width: 100%; min-width: 760px; border-collapse: collapse; font-size: 13px; }
th { padding: 13px 18px; border-block: 1px solid var(--color-border); background: #fbf5f1; color: #705b55; font-size: 11px; font-weight: 750; letter-spacing: .06em; text-align: left; text-transform: uppercase; }
td { padding: 16px 18px; border-bottom: 1px solid var(--color-border); vertical-align: middle; }
tbody tr:last-child td { border-bottom: 0; }
tbody tr:hover { background: #fffaf7; }
.person { display: flex; align-items: center; gap: 11px; }
.person strong, .person small { display: block; }
.person small { margin-top: 3px; color: var(--color-text-muted); }
.avatar { display: grid; flex: none; place-items: center; width: 38px; height: 38px; border-radius: 11px; background: #f5e5de; color: #8b2520; font-weight: 750; }
.role-badge, .status { display: inline-block; padding: 6px 10px; border-radius: 999px; background: #f8eee8; color: #6b3932; font-weight: 700; white-space: nowrap; }
.status { background: #e8f5ec; color: #206340; }
.status.inactive { background: #f3eeee; color: #735b5b; }
.permission-list { display: flex; gap: 5px; flex-wrap: wrap; }
.permission-list span:not(.muted) { padding: 5px 8px; border: 1px solid #ead8d0; border-radius: 6px; color: #7b3932; font-size: 11px; white-space: nowrap; }
.muted { color: var(--color-text-muted); }
.action-cell { text-align: right; }
.feedback { margin: 0 26px 16px; padding: 12px 14px; border-radius: 9px; font-size: 13px; }
.feedback.success { background: #e8f5ec; color: #205a39; }
.feedback.error { background: #fff0ee; color: #9b2421; }
.feedback button { margin-left: 8px; border: 0; background: none; color: inherit; font: inherit; font-weight: 700; text-decoration: underline; cursor: pointer; }
.loading-state, .empty-state { padding: 34px 26px; color: var(--color-text-muted); }
.empty-state strong { color: var(--color-text); }
.empty-state p { margin: 6px 0 18px; }
.pagination { display: flex; justify-content: flex-end; align-items: center; gap: 12px; padding: 18px 26px; border-top: 1px solid var(--color-border); font-size: 13px; }
.account-dialog { width: min(780px, calc(100% - 24px)); max-height: min(90vh, 880px); padding: 0; border: 0; border-radius: 16px; background: var(--color-surface); color: var(--color-text); }
.account-dialog::backdrop { background: rgb(25 17 17 / 65%); }
.account-dialog form { display: flex; flex-direction: column; max-height: min(90vh, 880px); }
.dialog-heading { display: flex; justify-content: space-between; gap: 16px; padding: 22px 28px; border-bottom: 1px solid var(--color-border); }
.dialog-heading h2 { margin: 6px 0 4px; font-size: 24px; }
.close-button { align-self: start; width: 36px; height: 36px; border: 1px solid var(--color-border); border-radius: 9px; background: var(--color-surface); color: var(--color-text); font-size: 24px; cursor: pointer; }
.dialog-body { overflow-y: auto; padding: 8px 28px 22px; }
fieldset { margin: 0; padding: 0; border: 0; }
.form-section { padding: 20px 0; border-bottom: 1px solid var(--color-border); }
.form-section:last-child { border-bottom: 0; }
.section-title { display: flex; gap: 12px; margin-bottom: 16px; }
.section-title > span { display: grid; flex: none; place-items: center; width: 30px; height: 30px; border-radius: 9px; background: #f7ebe6; color: #a12c26; font-weight: 750; font-size: 12px; }
.section-title h3 { margin: 2px 0 3px; font-size: 15px; }
.section-title p, .field-hint { margin: 0; color: var(--color-text-muted); font-size: 12px; line-height: 1.5; }
.field-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px; }
.field-grid label { display: grid; gap: 7px; font-size: 12px; font-weight: 700; }
.field-grid input, .field-grid select { width: 100%; min-height: 42px; padding: 9px 11px; border: 1px solid var(--color-border-strong); border-radius: 8px; background: var(--color-surface); color: var(--color-text); font: inherit; font-size: 14px; font-weight: 400; }
.role-summary, .scope-note { padding: 14px; border: 1px solid var(--color-border); border-radius: 9px; background: #fffbf8; font-size: 12px; line-height: 1.5; }
.role-summary p, .scope-note { margin: 4px 0 0; color: var(--color-text-muted); }
.permission-options { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 10px; margin-top: 12px; }
.permission-option { display: flex; gap: 9px; padding: 14px 11px; border: 1px solid var(--color-border); border-radius: 10px; cursor: pointer; }
.permission-option:has(input:checked) { border-color: #c74739; background: #fff5f0; }
.permission-option input, .active-check input { flex: none; accent-color: #b72e29; }
.permission-option strong, .permission-option small, .active-check strong, .active-check small { display: block; }
.permission-option small, .active-check small { margin-top: 5px; color: var(--color-text-muted); font-size: 11px; line-height: 1.45; }
.active-check { display: flex; gap: 10px; margin-top: 16px; align-items: start; cursor: pointer; }
.field-hint { margin-top: 10px; }
.dialog-actions { display: flex; justify-content: flex-end; gap: 10px; padding: 16px 28px; border-top: 1px solid var(--color-border); background: var(--color-surface); }
.manager-button.primary { border-color: #b72e29; background: #b72e29; color: white; }
button:disabled { opacity: .55; cursor: not-allowed; }
button:focus-visible, input:focus-visible, select:focus-visible { outline: 3px solid #c74739; outline-offset: 2px; }
@media (max-width: 800px) { .access-overview { grid-template-columns: 1fr 120px 120px; } .overview-lead { padding: 20px; } .overview-stat { padding: 16px; } }
@media (max-width: 620px) { .access-heading { align-items: start; flex-direction: column; } .access-overview { grid-template-columns: repeat(2, 1fr); } .overview-lead { grid-column: 1 / -1; } .overview-stat { border-top: 1px solid #594847; } .overview-stat:nth-child(2) { border-left: 0; } .filters, .workspace-heading { padding-inline: 16px; } .search-field { flex-basis: 100%; } .role-strip { padding-inline: 16px; } .field-grid, .permission-options { grid-template-columns: 1fr; } .dialog-heading, .dialog-body, .dialog-actions { padding-inline: 18px; } }
@media (max-width: 620px) { table { min-width: 0; } thead { display: none; } tbody { display: grid; gap: 10px; padding: 0 12px 12px; } tbody tr { display: grid; gap: 8px; padding: 14px; border: 1px solid var(--color-border); border-radius: 10px; } td { display: flex; align-items: start; justify-content: space-between; gap: 12px; padding: 0; border: 0; } td:first-child { display: block; padding-bottom: 8px; } td[data-label]::before { content: attr(data-label); flex: none; color: var(--color-text-muted); font-size: 11px; font-weight: 700; } td:first-child::before { display: none; } td.action-cell { justify-content: flex-end; } }
</style>
