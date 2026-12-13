<template>
    <div class="promotions-page">
        <header class="page-head">
            <div>
                <h2>Khuyến mãi</h2>
            </div>
            <div class="head-cta">
                <button
                    type="button"
                    class="btn secondary"
                    :disabled="store.loading || store.saving || store.campaignLoading || store.campaignSaving"
                    @click="activeTab === 'voucher' ? store.loadList() : store.loadCampaigns()"
                >
                    {{ store.loading || store.campaignLoading ? 'Đang tải…' : 'Làm mới' }}
                </button>
                <button
                    v-if="activeTab === 'voucher'"
                    class="btn primary"
                    :disabled="store.saving"
                    @click="openCreateVoucher"
                >
                    Tạo mã giảm giá
                </button>
                <button
                    v-if="activeTab === 'campaign'"
                    class="btn primary"
                    :disabled="store.campaignSaving"
                    @click="openCreateCampaign"
                >
                    Tạo chương trình
                </button>
            </div>
        </header>

        <nav class="tabs" aria-label="Quản lý khuyến mãi">
            <button
                type="button"
                :aria-pressed="activeTab === 'voucher'"
                :class="{ active: activeTab === 'voucher' }"
                @click="activeTab = 'voucher'"
            >
                Mã giảm giá
            </button>
            <button
                type="button"
                :aria-pressed="activeTab === 'campaign'"
                :class="{ active: activeTab === 'campaign' }"
                @click="activeTab = 'campaign'"
            >
                Chương trình ưu đãi
            </button>
        </nav>

        <!-- ============ TAB: VOUCHER (Phase 3) ============ -->
        <template v-if="activeTab === 'voucher'">
            <div class="layout">
                <section class="main">
                    <form class="filters" @submit.prevent="onSearchVoucher">
                        <input
                            v-model="voucherSearch"
                            placeholder="Tìm theo mã hoặc tên…"
                            aria-label="Tìm voucher"
                            maxlength="100"
                        />
                        <select v-model="voucherFilters.is_active" aria-label="Trạng thái">
                            <option value="">Tất cả trạng thái</option>
                            <option value="active">Đang kích hoạt</option>
                            <option value="inactive">Tạm ngưng</option>
                        </select>
                        <button class="btn" :disabled="store.loading">Lọc</button>
                        <button type="button" class="btn ghost" :disabled="store.loading" @click="resetVoucherFilters">
                            Đặt lại
                        </button>
                    </form>

                    <p v-if="voucherBanner.error" class="alert error" role="alert">{{ voucherBanner.error }}</p>
                    <p v-if="voucherBanner.success" class="alert success" role="status">
                        {{ voucherBanner.success }}
                    </p>
                    <p v-if="store.error" class="alert error" role="alert">{{ store.error }}</p>
                    <p v-if="store.loading" class="state" role="status">Đang tải danh sách…</p>

                    <template v-else>
                        <p class="result-count">{{ store.meta.total }} mã phù hợp</p>

                        <div v-if="store.rows.length" class="table-wrap">
                            <table>
                                <thead>
                                    <tr>
                                        <th>Mã &amp; tên</th>
                                        <th>Loại</th>
                                        <th>Điều kiện</th>
                                        <th>Sử dụng</th>
                                        <th>Hiệu lực</th>
                                        <th>Trạng thái</th>
                                        <th class="actions-col">Thao tác</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr v-for="v in store.rows" :key="v.id" :class="{ dim: !v.is_active }">
                                        <td>
                                            <div class="cell-primary">
                                                <span class="code">{{ v.code }}</span>
                                                <strong>{{ v.name }}</strong>
                                                <small v-if="v.description">{{ v.description }}</small>
                                            </div>
                                        </td>
                                        <td>
                                            <span class="type-pill" :class="v.type.toLowerCase()">{{ v.badge }}</span>
                                        </td>
                                        <td>
                                            <div v-if="v.min_order_subtotal > 0">
                                                Đơn ≥ {{ formatMoney(v.min_order_subtotal) }}
                                            </div>
                                            <div v-else class="muted">Không yêu cầu tối thiểu</div>
                                            <small v-if="v.usage_limit_per_user" class="muted">
                                                {{ v.usage_limit_per_user }} lượt / khách
                                            </small>
                                        </td>
                                        <td>
                                            <div class="quota">
                                                <div class="quota-bar">
                                                    <div
                                                        class="quota-fill"
                                                        :style="{ width: voucherUsagePercent(v) + '%' }"
                                                    />
                                                </div>
                                                <small>{{ v.used_count }} / {{ v.usage_limit || '∞' }}</small>
                                            </div>
                                        </td>
                                        <td>
                                            <div v-if="v.starts_at || v.ends_at" class="muted small">
                                                <span v-if="v.starts_at">{{ formatDate(v.starts_at) }}</span>
                                                <span v-if="v.starts_at && v.ends_at"> → </span>
                                                <span v-if="v.ends_at">{{ formatDate(v.ends_at) }}</span>
                                            </div>
                                            <div v-else class="muted">Không giới hạn</div>
                                            <small
                                                v-if="v.is_within_window === false && v.is_active"
                                                class="warn"
                                            >
                                                Ngoài thời gian
                                            </small>
                                        </td>
                                        <td>
                                            <button
                                                class="status-toggle"
                                                :class="{ on: v.is_active }"
                                                :disabled="store.saving"
                                                @click="onToggleVoucher(v)"
                                            >
                                                <span class="dot" />
                                                {{ v.is_active ? 'Kích hoạt' : 'Tạm ngưng' }}
                                            </button>
                                        </td>
                                        <td class="actions-col">
                                            <div class="row-actions">
                                                <button
                                                    type="button"
                                                    class="btn xs primary"
                                                    :disabled="!v.is_active || v.is_within_window === false || !v.has_global_quota"
                                                    @click="sendingVoucher = v"
                                                >Gửi mã</button>
                                                <button class="btn xs ghost" @click="openEditVoucher(v)">Sửa</button>
                                                <button class="btn xs ghost" @click="openVoucherUsages(v)">
                                                    Lịch sử
                                                </button>
                                                <button
                                                    class="btn xs ghost danger"
                                                    :disabled="store.saving"
                                                    @click="onDeleteVoucher(v)"
                                                >
                                                    Xoá
                                                </button>
                                            </div>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                        <p v-else class="state empty">
                            <strong>Chưa có mã nào.</strong>
                            <small>Tạo mã để gửi cho khách hoặc dùng trong chương trình ưu đãi.</small>
                        </p>

                        <div v-if="store.meta.last_page > 1" class="pagination">
                            <button
                                class="btn ghost"
                                :disabled="store.meta.current_page <= 1"
                                @click="setVoucherPage(store.meta.current_page - 1)"
                            >
                                Trước
                            </button>
                            <span>Trang {{ store.meta.current_page }} / {{ store.meta.last_page }}</span>
                            <button
                                class="btn ghost"
                                :disabled="store.meta.current_page >= store.meta.last_page"
                                @click="setVoucherPage(store.meta.current_page + 1)"
                            >
                                Sau
                            </button>
                        </div>
                    </template>
                </section>

            </div>

            <VoucherFormModal
                ref="voucherFormRef"
                :voucher="editingVoucher"
                :saving="store.saving"
                @save="onSaveVoucher"
                @cancel="onCancelEditVoucher"
            />

            <VoucherSendDialog
                v-if="sendingVoucher"
                :voucher="sendingVoucher"
                @close="sendingVoucher = null"
                @sent="onVoucherSent"
            />

            <VoucherUsagesDrawer
                :open="voucherDrawerOpen"
                :voucher="voucherDrawer"
                :usages="voucherUsages"
                :meta="voucherUsagesMeta"
                :loading="store.loadingUsages"
                :error="store.usagesError"
                :page="voucherUsagesPage"
                @close="closeVoucherUsages"
                @change-page="onVoucherDrawerPage"
            />
        </template>

        <!-- ============ TAB: CAMPAIGN (Phase 5) ============ -->
        <template v-if="activeTab === 'campaign'">
            <div class="layout">
                <section class="main">
                    <form class="filters" @submit.prevent="onSearchCampaign">
                        <input
                            v-model="campaignSearch"
                            placeholder="Tìm theo tên chương trình…"
                            aria-label="Tìm chiến dịch"
                            maxlength="100"
                        />
                        <button class="btn" :disabled="store.campaignLoading">Lọc</button>
                        <button
                            type="button"
                            class="btn ghost"
                            :disabled="store.campaignLoading"
                            @click="resetCampaignFilters"
                        >
                            Đặt lại
                        </button>
                    </form>

                    <p v-if="campaignBanner.error" class="alert error" role="alert">
                        {{ campaignBanner.error }}
                    </p>
                    <p v-if="campaignBanner.success" class="alert success" role="status">
                        {{ campaignBanner.success }}
                    </p>
                    <p v-if="store.campaignError" class="alert error" role="alert">{{ store.campaignError }}</p>
                    <p v-if="store.campaignLoading" class="state" role="status">Đang tải danh sách…</p>

                    <template v-else>
                        <p class="result-count">{{ store.campaignMeta.total }} chiến dịch phù hợp</p>

                        <CampaignListTable
                            v-if="store.campaignRows.length"
                            :rows="store.campaignRows"
                            :saving="store.campaignSaving"
                            @edit="openEditCampaign"
                            @delete="onDeleteCampaign"
                            @toggle="onToggleCampaign"
                        />
                        <p v-else class="state empty">
                            <strong>Chưa có chương trình ưu đãi.</strong>
                            <small>Tạo chương trình để khách lưu mã từ trang Tin khuyến mãi.</small>
                        </p>

                        <div v-if="store.campaignMeta.last_page > 1" class="pagination">
                            <button
                                class="btn ghost"
                                :disabled="store.campaignMeta.current_page <= 1"
                                @click="setCampaignPage(store.campaignMeta.current_page - 1)"
                            >
                                Trước
                            </button>
                            <span>
                                Trang {{ store.campaignMeta.current_page }} /
                                {{ store.campaignMeta.last_page }}
                            </span>
                            <button
                                class="btn ghost"
                                :disabled="store.campaignMeta.current_page >= store.campaignMeta.last_page"
                                @click="setCampaignPage(store.campaignMeta.current_page + 1)"
                            >
                                Sau
                            </button>
                        </div>
                    </template>
                </section>
            </div>

            <CampaignFormModal
                ref="campaignFormRef"
                :campaign="editingCampaign"
                :saving="store.campaignSaving"
                @save="onSaveCampaign"
                @cancel="onCancelEditCampaign"
            />

        </template>

    </div>
</template>

<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useAppDialog } from '@/composables/useAppDialog'
import { useManagerPromotionsStore } from '@/stores/managerPromotions'
import type { CampaignPayload, ManagerCampaign, ManagerCampaignDetail } from '@/types/campaign'
import type { ManagerVoucher, VoucherPayload } from '@/api/managerVoucher'
import VoucherSendDialog from '@/components/manager/promotions/VoucherSendDialog.vue'
import VoucherFormModal from '@/components/manager/promotions/VoucherFormModal.vue'
import VoucherUsagesDrawer from '@/components/manager/promotions/VoucherUsagesDrawer.vue'
import CampaignFormModal from '@/components/manager/promotions/CampaignFormModal.vue'
import CampaignListTable from '@/components/manager/promotions/CampaignListTable.vue'

const route = useRoute()
const router = useRouter()
type Tab = 'voucher' | 'campaign'
const activeTab = computed<Tab>({
    get() {
        const tab = route.query.tab
        return tab === 'campaign' ? 'campaign' : 'voucher'
    },
    set(tab) {
        void router.replace({ query: { ...route.query, tab: tab === 'voucher' ? undefined : tab } })
    },
})

const store = useManagerPromotionsStore()
const appDialog = useAppDialog()

/* ============================================================
 *  VOUCHER state (giữ nguyên logic Phase 3)
 * ============================================================ */

const voucherFilters = reactive({
    is_active: '' as '' | 'active' | 'inactive',
})
const voucherSearch = ref('')

watch(
    () => voucherFilters.is_active,
    () => {
        store.filters = { ...store.filters, ...voucherFilters }
        store.meta = { ...store.meta, current_page: 1 }
        void store.loadList()
    },
)

function onSearchVoucher(): void {
    store.filters.search = voucherSearch.value
    void store.loadList()
}
function resetVoucherFilters(): void {
    voucherSearch.value = ''
    voucherFilters.is_active = ''
    store.resetFilters()
}
function setVoucherPage(p: number): void {
    store.setPage(p)
}

const voucherFormRef = ref<InstanceType<typeof VoucherFormModal> | null>(null)
const editingVoucher = ref<ManagerVoucher | null>(null)
const sendingVoucher = ref<ManagerVoucher | null>(null)
const voucherBanner = reactive({ error: '', success: '' })

function openCreateVoucher(): void {
    editingVoucher.value = null
    voucherFormRef.value?.open()
}
function openEditVoucher(v: ManagerVoucher): void {
    editingVoucher.value = v
    voucherFormRef.value?.open(v)
}
function onCancelEditVoucher(): void {
    editingVoucher.value = null
}

async function onSaveVoucher(payload: VoucherPayload & { id?: number }): Promise<void> {
    voucherBanner.error = ''
    try {
        if (payload.id) {
            await store.update(payload.id, payload)
            voucherBanner.success = 'Đã cập nhật mã ' + payload.code
        } else {
            await store.create(payload)
            voucherBanner.success = 'Đã tạo mã ' + payload.code
        }
        voucherFormRef.value?.close()
    } catch (e: unknown) {
        const err = e as { response?: { data?: { message?: string } } }
        voucherFormRef.value?.showError(err.response?.data?.message || 'Lưu thất bại. Vui lòng thử lại.')
    }
}

function onVoucherSent(count: number): void {
    voucherBanner.error = ''
    voucherBanner.success = count > 0
        ? `Đã gửi mã cho ${count} khách hàng.`
        : 'Không có khách hàng mới nhận mã.'
}

async function onToggleVoucher(v: ManagerVoucher): Promise<void> {
    try {
        await store.toggle(v.id)
        voucherBanner.success = v.is_active ? `Đã tạm ngưng mã ${v.code}` : `Đã kích hoạt mã ${v.code}`
        setTimeout(() => (voucherBanner.success = ''), 3000)
    } catch {
        voucherBanner.error = 'Không thể đổi trạng thái. Vui lòng thử lại.'
    }
}

async function onDeleteVoucher(v: ManagerVoucher): Promise<void> {
    if (!await appDialog.confirm({ title: 'Xóa mã ưu đãi?', message: `Mã ${v.code} đã có lượt dùng sẽ chỉ bị tạm ngưng.`, confirmLabel: 'Xóa mã', tone: 'danger' })) return
    try {
        const msg = await store.remove(v.id)
        voucherBanner.success = msg
        setTimeout(() => (voucherBanner.success = ''), 4000)
    } catch {
        voucherBanner.error = 'Xoá thất bại. Vui lòng thử lại.'
    }
}

const voucherDrawerOpen = ref(false)
const voucherDrawer = ref<ManagerVoucher | null>(null)
const voucherUsagesPage = ref(1)
const voucherUsages = computed(() =>
    voucherDrawer.value ? store.usagesByVoucher[voucherDrawer.value.id] ?? [] : [],
)
const voucherUsagesMeta = computed(() =>
    voucherDrawer.value ? store.usagesMeta[voucherDrawer.value.id] ?? null : null,
)

async function openVoucherUsages(v: ManagerVoucher): Promise<void> {
    voucherDrawer.value = v
    voucherDrawerOpen.value = true
    voucherUsagesPage.value = 1
    await store.loadUsages(v.id, 1)
}
function closeVoucherUsages(): void {
    voucherDrawerOpen.value = false
    setTimeout(() => {
        voucherDrawer.value = null
    }, 250)
}
async function onVoucherDrawerPage(p: number): Promise<void> {
    if (!voucherDrawer.value) return
    voucherUsagesPage.value = p
    await store.loadUsages(voucherDrawer.value.id, p)
}

/* ============================================================
 *  CAMPAIGN state (Phase 5)
 * ============================================================ */

const campaignSearch = ref('')

function onSearchCampaign(): void {
    store.campaignFilters.search = campaignSearch.value
    void store.loadCampaigns()
}
function resetCampaignFilters(): void {
    campaignSearch.value = ''
    store.campaignFilters = { search: '', from: '', to: '' }
    store.campaignMeta = { ...store.campaignMeta, current_page: 1 }
    void store.loadCampaigns()
}
function setCampaignPage(p: number): void {
    store.setCampaignPage(p)
}

const campaignFormRef = ref<InstanceType<typeof CampaignFormModal> | null>(null)
const editingCampaign = ref<ManagerCampaignDetail | null>(null)
const campaignBanner = reactive({ error: '', success: '' })

function openCreateCampaign(): void {
    editingCampaign.value = null
    campaignFormRef.value?.open()
}
async function openEditCampaign(c: ManagerCampaign): Promise<void> {
    try {
        const full = await store.fetchCampaignDetail(c.id)
        editingCampaign.value = full
        campaignFormRef.value?.open(full)
    } catch {
        campaignBanner.error = 'Không tải được chi tiết chiến dịch.'
    }
}
function onCancelEditCampaign(): void {
    editingCampaign.value = null
}

async function onSaveCampaign(payload: CampaignPayload & { id?: number }): Promise<void> {
    campaignBanner.error = ''
    try {
        if (payload.id) {
            await store.updateCampaign(payload.id, payload)
            campaignBanner.success = 'Đã cập nhật chương trình.'
        } else {
            const campaign = await store.createCampaign(payload)
            const scheduled = campaign.is_active && campaign.starts_at && new Date(campaign.starts_at) > new Date()
            campaignBanner.success = campaign.is_live ? 'Đã đăng trong Tin khuyến mãi.'
                : scheduled ? 'Đã lưu. Chương trình sẽ hiển thị khi đến ngày bắt đầu.' : 'Đã lưu chương trình.'
        }
        campaignFormRef.value?.close()
    } catch (e: unknown) {
        const err = e as { response?: { data?: { message?: string } } }
        campaignFormRef.value?.showError(err.response?.data?.message || 'Lưu thất bại. Vui lòng thử lại.')
    }
}

async function onToggleCampaign(c: ManagerCampaign): Promise<void> {
    try {
        await store.toggleCampaign(c.id)
        campaignBanner.success = c.is_active ? 'Đã tạm ngưng chiến dịch.' : 'Đã kích hoạt chiến dịch.'
        setTimeout(() => (campaignBanner.success = ''), 3000)
    } catch {
        campaignBanner.error = 'Không thể đổi trạng thái.'
    }
}

async function onDeleteCampaign(c: ManagerCampaign): Promise<void> {
    if (
        !await appDialog.confirm({ title: 'Xóa chiến dịch?', message: `“${c.name}” có khuyến mãi đang chạy thì không thể xóa. Hãy tắt hoặc chuyển khuyến mãi trước.`, confirmLabel: 'Xóa chiến dịch', tone: 'danger' })
    )
        return
    try {
        const msg = await store.removeCampaign(c.id)
        campaignBanner.success = msg
        setTimeout(() => (campaignBanner.success = ''), 4000)
    } catch (e: unknown) {
        const err = e as { response?: { data?: { message?: string } } }
        campaignBanner.error = err.response?.data?.message || 'Xoá thất bại.'
    }
}

/* ============================================================
 *  Helpers
 * ============================================================ */

function formatMoney(n: number): string {
    return (n || 0).toLocaleString('vi-VN') + 'đ'
}
function formatDate(iso: string): string {
    return new Date(iso).toLocaleDateString('vi-VN')
}
function voucherUsagePercent(v: ManagerVoucher): number {
    if (!v.usage_limit) return 0
    return Math.min(100, Math.round((v.used_count / v.usage_limit) * 100))
}

watch(activeTab, (tab) => {
    if (tab === 'voucher') void store.loadList()
    else void store.loadCampaigns()
}, { immediate: true })
</script>

<style scoped>
.promotions-page {
    display: flex;
    flex-direction: column;
    gap: 18px;
    font: 14px/1.5 'Inter', sans-serif;
    color: var(--charcoal, #1a1a1a);
}
.page-head {
    display: flex;
    align-items: flex-end;
    justify-content: space-between;
    gap: 16px;
    flex-wrap: wrap;
}
.page-head h2 {
    margin: 0 0 4px;
    font-size: 24px;
    font-weight: 800;
    letter-spacing: -0.01em;
}
.page-head p {
    margin: 0;
    color: #6b5f54;
    font-size: 14px;
    max-width: 60ch;
}
.head-cta {
    display: flex;
    gap: 8px;
}

.tabs {
    display: flex;
    gap: 6px;
    border-bottom: 1px solid rgba(26, 14, 6, 0.08);
    padding-bottom: 0;
}
.tabs button {
    border: none;
    background: transparent;
    padding: 10px 16px;
    font: inherit;
    font-weight: 600;
    color: #6b5f54;
    border-bottom: 3px solid transparent;
    cursor: pointer;
    transition: color 0.12s, border-color 0.12s;
}
.tabs button:hover:not(:disabled) {
    color: var(--chili, #d71920);
}
.tabs button.active {
    color: var(--chili, #d71920);
    border-bottom-color: var(--chili, #d71920);
}
.tabs button:disabled {
    opacity: 0.45;
    cursor: not-allowed;
}
.layout {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 22px;
    align-items: start;
}
.main {
    display: flex;
    flex-direction: column;
    gap: 14px;
}

.filters {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    align-items: center;
    background: #fff;
    padding: 12px 14px;
    border-radius: 12px;
    border: 1px solid rgba(26, 14, 6, 0.08);
}
.filters input,
.filters select {
    padding: 9px 11px;
    border: 1px solid #d6cdc1;
    border-radius: 8px;
    font: inherit;
    background: #fff;
}
.filters input:focus,
.filters select:focus {
    outline: none;
    border-color: var(--chili, #d71920);
    box-shadow: 0 0 0 3px rgba(215, 25, 32, 0.18);
}
.filters input[placeholder] {
    flex: 1;
    min-width: 200px;
}

.alert {
    padding: 10px 14px;
    border-radius: 8px;
    font-size: 13px;
}
.alert.error {
    background: rgba(215, 25, 32, 0.08);
    color: var(--chili, #d71920);
}
.alert.success {
    background: rgba(34, 139, 80, 0.1);
    color: #166534;
}

.state {
    background: #fff;
    border: 1px dashed rgba(26, 14, 6, 0.14);
    border-radius: 12px;
    padding: 18px;
    text-align: center;
    color: #6b5f54;
    font-size: 13px;
}
.state.empty {
    display: flex;
    flex-direction: column;
    gap: 4px;
}
.state.empty strong {
    font-size: 14px;
    color: #1a1a1a;
}
.state.empty small {
    font-size: 12px;
}

.result-count {
    margin: 0 0 6px;
    font-size: 12px;
    color: #6b5f54;
}

.table-wrap {
    background: #fff;
    border: 1px solid rgba(26, 14, 6, 0.08);
    border-radius: 12px;
    overflow: auto;
}
table {
    width: 100%;
    min-width: 880px;
    border-collapse: collapse;
    font-size: 13px;
}
th,
td {
    padding: 14px 16px;
    text-align: left;
    border-bottom: 1px solid rgba(26, 14, 6, 0.06);
    vertical-align: middle;
}
th {
    background: rgba(26, 14, 6, 0.03);
    color: #6b5f54;
    font-size: 11px;
    text-transform: uppercase;
    letter-spacing: 0.6px;
    font-weight: 700;
}
tbody tr:hover {
    background: rgba(215, 25, 32, 0.03);
}
tbody tr.dim {
    opacity: 0.55;
}
tbody tr:last-child td {
    border-bottom: 0;
}

.cell-primary {
    display: flex;
    flex-direction: column;
    gap: 2px;
    max-width: 280px;
}
.cell-primary .code {
    font-family: 'JetBrains Mono', ui-monospace, monospace;
    background: rgba(215, 25, 32, 0.1);
    color: var(--chili, #d71920);
    padding: 2px 8px;
    border-radius: 4px;
    font-size: 11px;
    font-weight: 700;
    align-self: flex-start;
}
.cell-primary strong {
    font-size: 14px;
}
.cell-primary small {
    color: #6b5f54;
    font-size: 12px;
}

.type-pill {
    display: inline-block;
    padding: 4px 10px;
    border-radius: 999px;
    font-weight: 700;
    font-size: 12px;
}
.type-pill.percent {
    background: rgba(217, 119, 6, 0.12);
    color: #b45309;
}
.type-pill.fixed {
    background: rgba(15, 118, 110, 0.12);
    color: #0f766e;
}

.muted {
    color: #6b5f54;
    font-size: 12px;
}
.muted.small {
    font-size: 11px;
}
.warn {
    color: var(--chili, #d71920);
    font-size: 11px;
    font-weight: 600;
}

.quota {
    display: flex;
    flex-direction: column;
    gap: 4px;
    min-width: 110px;
}
.quota-bar {
    height: 6px;
    background: rgba(26, 14, 6, 0.08);
    border-radius: 999px;
    overflow: hidden;
}
.quota-fill {
    height: 100%;
    background: linear-gradient(90deg, var(--chili, #d71920), #ff574c);
    border-radius: 999px;
    transition: width 0.2s ease;
}
.quota small {
    color: #6b5f54;
    font-size: 11px;
    font-variant-numeric: tabular-nums;
}

.status-toggle {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 5px 10px;
    border-radius: 999px;
    font-size: 12px;
    font-weight: 600;
    border: 1px solid transparent;
    background: rgba(26, 14, 6, 0.06);
    color: #6b5f54;
    cursor: pointer;
    font-family: inherit;
    transition: background 0.12s, color 0.12s;
}
.status-toggle .dot {
    width: 8px;
    height: 8px;
    border-radius: 50%;
    background: #94a3b8;
}
.status-toggle.on {
    background: rgba(34, 139, 80, 0.12);
    color: #166534;
}
.status-toggle.on .dot {
    background: #16a34a;
    box-shadow: 0 0 0 3px rgba(22, 163, 74, 0.18);
}
.status-toggle:disabled {
    opacity: 0.5;
    cursor: not-allowed;
}

.actions-col {
    text-align: right;
    width: 200px;
}
.row-actions {
    display: flex;
    justify-content: flex-end;
    gap: 6px;
}

.btn {
    cursor: pointer;
    padding: 9px 16px;
    border-radius: 10px;
    font: inherit;
    font-weight: 600;
    border: 1px solid transparent;
    transition: background 0.12s, transform 0.06s;
}
.btn:disabled {
    opacity: 0.5;
    cursor: not-allowed;
}
.btn.primary {
    background: var(--chili, #d71920);
    color: #fff;
}
.btn.primary:not(:disabled):hover {
    background: #b5131a;
}
.btn.ghost {
    background: transparent;
    border-color: rgba(26, 14, 6, 0.12);
    color: #2a221c;
}
.btn.ghost:hover {
    background: rgba(26, 14, 6, 0.05);
}
.btn.ghost.danger {
    color: var(--chili, #d71920);
    border-color: rgba(215, 25, 32, 0.25);
}
.btn.ghost.danger:hover {
    background: rgba(215, 25, 32, 0.08);
}
.btn.xs {
    padding: 6px 10px;
    font-size: 12px;
}

.pagination {
    display: flex;
    align-items: center;
    justify-content: flex-end;
    gap: 12px;
    padding: 4px 0;
    font-size: 12px;
}

@media (max-width: 600px) {
    .actions-col {
        width: auto;
    }
    .row-actions {
        flex-wrap: wrap;
    }
}
</style>
