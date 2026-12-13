<template>
    <dialog ref="dialogEl" class="campaign-modal" aria-labelledby="campaign-form-title" @cancel.prevent="close" @click="backdrop">
        <form class="modal-form" @submit.prevent="submit">
            <header class="modal-head">
                <div><h3 id="campaign-form-title">{{ editingId ? 'Chỉnh sửa chương trình ưu đãi' : 'Đăng chương trình ưu đãi' }}</h3><p>Chọn mã giảm giá và kiểm tra điều kiện trước khi đăng.</p></div>
                <button type="button" class="icon-btn" :disabled="saving || uploading" aria-label="Đóng hộp thoại" @click="close">×</button>
            </header>
            <div class="modal-body">
                <div class="editor-fields">
                    <p v-if="formError" class="alert error" role="alert">{{ formError }}</p>
                    <section class="form-section" aria-labelledby="campaign-info-title">
                        <h4 id="campaign-info-title">Thông tin chương trình</h4>
                        <label>Tên chương trình <span class="required">Bắt buộc</span><input v-model="form.name" required maxlength="150" :disabled="saving" placeholder="Tên hiển thị trên trang ưu đãi" /></label>
                    </section>
                    <section class="form-section" aria-labelledby="campaign-code-title">
                        <h4 id="campaign-code-title">Mã giảm giá áp dụng</h4>
                        <label for="campaign-voucher-search">Tìm hoặc chọn mã giảm giá</label>
                        <div class="voucher-picker">
                            <input
                                id="campaign-voucher-search"
                                ref="voucherInput"
                                type="text"
                                role="combobox"
                                aria-autocomplete="list"
                                :aria-required="!editingId"
                                :aria-expanded="voucherOpen"
                                :aria-controls="voucherOpen ? 'campaign-voucher-options' : undefined"
                                :aria-activedescendant="voucherOpen && highlightedId !== null ? `campaign-voucher-option-${highlightedId}` : undefined"
                                :value="voucherOpen ? voucherSearch : selected ? `${selected.code} · ${selected.name}` : ''"
                                :disabled="saving"
                                autocomplete="off"
                                maxlength="100"
                                placeholder="Nhập tên hoặc mã, ví dụ SPICY20K"
                                @focus="openVoucherPicker"
                                @click="openVoucherPicker"
                                @blur="closeVoucherPicker"
                                @input="searchVouchers"
                                @compositionend="searchVouchers"
                                @keydown="onVoucherKeydown"
                            />
                            <button type="button" tabindex="-1" class="voucher-toggle" :disabled="saving" :aria-label="voucherOpen ? 'Đóng danh sách mã' : 'Mở danh sách mã'" @pointerdown.prevent @click="toggleVoucherPicker">⌄</button>
                            <div v-if="voucherOpen" class="voucher-popup">
                                <ul id="campaign-voucher-options" role="listbox" aria-label="Mã giảm giá">
                                    <li
                                        v-for="option in options"
                                        :id="`campaign-voucher-option-${option.id}`"
                                        :key="option.id"
                                        role="option"
                                        :aria-selected="form.voucher_id === option.id"
                                        :class="{ highlighted: highlightedId === option.id }"
                                        @pointerdown.prevent
                                        @click="chooseVoucher(option)"
                                    >{{ option.code }} · {{ option.name }}</li>
                                </ul>
                                <p v-if="loadingOptions" role="status" class="field-hint">Đang tìm mã giảm giá…</p>
                                <p v-else-if="optionsError" role="alert" class="error-text">{{ optionsError }}</p>
                                <p v-else-if="!options.length" role="status" class="field-hint">Chưa tìm thấy mã phù hợp.</p>
                            </div>
                        </div>
                    </section>
                    <section class="form-section" aria-labelledby="campaign-schedule-title">
                        <h4 id="campaign-schedule-title">Ngày và giờ đăng chương trình</h4>
                        <div class="grid-2"><label>Bắt đầu hiển thị<input v-model="form.starts_at" type="datetime-local" :disabled="saving" /></label><label>Kết thúc hiển thị<input v-model="form.ends_at" type="datetime-local" :min="form.starts_at || undefined" :disabled="saving" /></label></div>
                        <p class="field-hint">Bỏ trống để hiển thị ngay, không giới hạn lịch đăng. Điều kiện sử dụng mã được đối chiếu ở bên cạnh.</p>
                        <label class="visibility-option"><input type="checkbox" v-model="form.is_active" :disabled="saving" /><span>Hiển thị trên trang Ưu đãi</span></label>
                    </section>
                    <section class="form-section" aria-labelledby="campaign-content-title">
                        <h4 id="campaign-content-title">Nội dung hiển thị</h4>
                        <label>Nội dung ưu đãi<textarea v-model="form.description" maxlength="2000" rows="3" :disabled="saving" placeholder="Giới thiệu ưu đãi và các thông tin khách cần biết" /></label>
                        <label>Ảnh chương trình <span class="optional">Tùy chọn</span><input v-model="form.cover_image_url" maxlength="500" placeholder="https://… hoặc /storage/campaigns/anh.jpg" :disabled="saving || uploading" /></label>
                        <div class="image-upload-actions">
                            <label class="btn ghost" :class="{ 'upload-disabled': saving || uploading }">{{ uploading ? 'Đang tải ảnh…' : 'Chọn ảnh từ máy' }}<input class="image-file-input" type="file" accept="image/jpeg,image/png,image/webp" :disabled="saving || uploading" @change="uploadImage" /></label>
                            <button v-if="form.cover_image_url" type="button" class="btn ghost" :disabled="saving || uploading" @click="form.cover_image_url = null">Bỏ ảnh</button>
                        </div>
                        <p class="field-hint">Ảnh JPG, PNG hoặc WebP, tối đa 2 MB.</p>
                        <p v-if="uploading" role="status" class="field-hint">Đang tải ảnh lên máy chủ…</p>
                        <p v-if="uploadError" role="alert" class="error-text">{{ uploadError }}</p>
                        <img v-if="form.cover_image_url?.trim()" class="uploaded-cover" :src="imageUrl(form.cover_image_url)" alt="Xem trước ảnh chương trình" />
                        <p class="field-hint">Bỏ trống ảnh để dùng logo nhà hàng làm ảnh mặc định.</p>
                        <div v-if="!form.cover_image_url?.trim()" class="default-cover"><img src="/logo/logo.png" alt="Logo Kspicy dùng làm ảnh mặc định" width="80" height="80" /><span>Ảnh mặc định của chương trình</span></div>
                    </section>
                </div>
                <aside class="voucher-review" aria-labelledby="voucher-review-title" aria-live="polite">
                    <header><h4 id="voucher-review-title">Chi tiết ưu đãi</h4><p>Thông tin từ mã giảm giá đã chọn</p></header>
                    <p v-if="detailsLoading" role="status">Đang tải điều kiện của mã…</p>
                    <p v-else-if="detailsError" role="alert">{{ detailsError }} <button type="button" class="btn ghost" @click="loadVoucherDetails(form.voucher_id)">Thử lại</button></p>
                    <template v-else-if="voucherDetails">
                        <div class="review-code"><code>{{ voucherDetails.code }}</code><strong>{{ voucherDetails.name }}</strong></div>
                        <h5>Giá trị và điều kiện sử dụng</h5>
                        <dl class="review-facts">
                            <div><dt>Mức giảm</dt><dd>{{ voucherDetails.type === 'PERCENT' ? `${voucherDetails.value}%` : money(voucherDetails.value) }}</dd></div>
                            <div><dt>Áp dụng cho đơn từ</dt><dd>{{ voucherDetails.min_order_subtotal ? money(voucherDetails.min_order_subtotal) : 'Không yêu cầu tối thiểu' }}</dd></div>
                            <div><dt>Giảm tối đa mỗi đơn</dt><dd>{{ voucherDetails.max_discount_amount !== null ? money(voucherDetails.max_discount_amount) : 'Không đặt trần riêng' }}</dd></div>
                            <div><dt>Lượt dùng mỗi khách</dt><dd>{{ voucherDetails.usage_limit_per_user === null ? 'Không giới hạn' : `${voucherDetails.usage_limit_per_user} lượt` }}</dd></div>
                            <div><dt>Tổng lượt sử dụng</dt><dd>{{ voucherDetails.usage_limit === null ? 'Không giới hạn' : `${voucherDetails.usage_limit} lượt` }}</dd></div>
                            <div><dt>Đã sử dụng</dt><dd>{{ voucherDetails.used_count }} lượt</dd></div>
                        </dl>
                        <h5>Thời gian sử dụng mã</h5>
                        <dl class="review-facts">
                            <div><dt>Giờ hiệu lực của mã</dt><dd>{{ offerScheduleHours(voucherDetails.starts_at, voucherDetails.ends_at).join(' · ') || 'Không giới hạn khung giờ' }}</dd></div>
                            <div><dt>Hiệu lực từ</dt><dd>{{ dateLabel(voucherDetails.starts_at, 'Không giới hạn ngày bắt đầu') }}</dd></div>
                            <div><dt>Hiệu lực đến</dt><dd>{{ dateLabel(voucherDetails.ends_at, 'Không giới hạn ngày kết thúc') }}</dd></div>
                            <div><dt>Ngày đăng sớm nhất</dt><dd>{{ dateLabel(effectiveStart, 'Ngay khi đăng') }}</dd></div>
                            <div><dt>Ngày kết thúc ưu đãi</dt><dd>{{ dateLabel(effectiveEnd, 'Đến khi ngừng chương trình') }}</dd></div>
                        </dl>
                        <p v-if="scheduleConflict" class="alert error" role="alert">Lịch đăng không giao với thời gian hiệu lực của mã. Vui lòng kiểm tra lại.</p>
                        <p v-if="voucherDetails.description" class="voucher-description">{{ voucherDetails.description }}</p>
                        <p class="field-hint">Thay đổi điều kiện sử dụng tại mục Mã giảm giá. Giờ áp dụng luôn nằm trong khoảng hiệu lực của mã.</p>
                    </template>
                    <p v-else class="review-empty">Chọn một mã để xem mức giảm, đơn tối thiểu, lượt dùng và thời gian hiệu lực.</p>
                </aside>
            </div>
            <footer class="modal-foot"><button type="button" class="btn ghost" :disabled="saving || uploading" @click="close">Hủy</button><button type="submit" class="btn primary" :disabled="saving || uploading || detailsLoading || !!detailsError || !form.name.trim() || (!editingId && !form.voucher_id)">{{ saving ? 'Đang lưu…' : editingId ? 'Lưu thay đổi' : form.is_active ? 'Đăng chương trình' : 'Lưu bản nháp' }}</button></footer>
        </form>
    </dialog>
</template>
<script setup lang="ts">
import { offerScheduleHours } from '@/utils/offerSchedule'
import { computed, nextTick, onUnmounted, reactive, ref, watch } from 'vue'
import { getManagerVoucher, listManagerVouchers, type ManagerVoucher } from '@/api/managerVoucher'
import type { CampaignPayload, ManagerCampaignDetail } from '@/types/campaign'
import { uploadCampaignImage } from '@/api/campaign'
import { imageUrl } from '@/utils/image'

interface Props {
    campaign: ManagerCampaignDetail | null
    saving: boolean
}
const props = defineProps<Props>()
const emit = defineEmits<{
    save: [CampaignPayload & { id?: number }]
    cancel: []
}>()

const dialogEl = ref<HTMLDialogElement | null>(null)
const formError = ref('')
const uploading = ref(false)
const uploadError = ref('')
async function uploadImage(event: Event): Promise<void> {
    const input = event.target as HTMLInputElement
    const file = input.files?.[0]
    input.value = ''
    if (!file || uploading.value || props.saving) return
    uploadError.value = ''
    if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type) || file.size > 2 * 1024 * 1024) {
        uploadError.value = 'Chọn ảnh JPG, PNG hoặc WebP có dung lượng tối đa 2 MB.'
        return
    }
    uploading.value = true
    try {
        form.cover_image_url = await uploadCampaignImage(file)
    } catch (error) {
        const data = (error as { response?: { data?: { errors?: { file?: string[] }; message?: string } } }).response?.data
        uploadError.value = data?.errors?.file?.[0] ?? data?.message ?? 'Chưa tải được ảnh. Vui lòng thử lại.'
    } finally { uploading.value = false }
}
const editingId = computed(() => props.campaign?.id ?? null)

function blankForm(): CampaignPayload {
    return {
        name: '',
        voucher_id: undefined,
        description: null,
        cover_image_url: null,
        starts_at: null,
        ends_at: null,
        is_active: true,
    }
}

const form = reactive<CampaignPayload>(blankForm())
const voucherDetails = ref<ManagerVoucher | null>(null)
const detailsLoading = ref(false)
const detailsError = ref('')
let detailRequest = 0
const money = (value: number) => value.toLocaleString('vi-VN') + 'đ'
function dateLabel(value: string | null, empty: string): string {
    return value ? new Date(value).toLocaleString('vi-VN', { timeZone: 'Asia/Ho_Chi_Minh', dateStyle: 'short', timeStyle: 'short' }) : empty
}
const effectiveStart = computed(() => {
    const dates = [form.starts_at, voucherDetails.value?.starts_at].filter((value): value is string => !!value)
    return dates.length ? new Date(Math.max(...dates.map(value => new Date(value).getTime()))).toISOString() : null
})
const effectiveEnd = computed(() => {
    const dates = [form.ends_at, voucherDetails.value?.ends_at].filter((value): value is string => !!value)
    return dates.length ? new Date(Math.min(...dates.map(value => new Date(value).getTime()))).toISOString() : null
})
const scheduleConflict = computed(() => !!effectiveStart.value && !!effectiveEnd.value && effectiveStart.value > effectiveEnd.value)

async function loadVoucherDetails(id?: number): Promise<void> {
    const request = ++detailRequest
    voucherDetails.value = null
    detailsError.value = ''
    detailsLoading.value = !!id
    if (!id) return
    try {
        const details = await getManagerVoucher(id)
        if (request === detailRequest) {
            voucherDetails.value = details
            selected.value = details
        }
    } catch {
        if (request === detailRequest) detailsError.value = 'Chưa tải được điều kiện của mã. Vui lòng thử lại.'
    } finally {
        if (request === detailRequest) detailsLoading.value = false
    }
}
type VoucherOption = Pick<ManagerVoucher, 'id' | 'code' | 'name'>
const voucherInput = ref<HTMLInputElement>()
const voucherOpen = ref(false)
const voucherSearch = ref('')
const options = ref<VoucherOption[]>([])
const selected = ref<VoucherOption | null>(null)
const highlightedId = ref<number | null>(null)
const loadingOptions = ref(false)
const optionsError = ref('')
let optionRequest = 0
let searchTimer: ReturnType<typeof setTimeout> | undefined
watch(() => form.voucher_id, loadVoucherDetails, { flush: 'sync' })

async function loadOptions(): Promise<void> {
    const request = ++optionRequest
    loadingOptions.value = true
    optionsError.value = ''
    try {
        const result = await listManagerVouchers({ is_active: true, search: voucherSearch.value.trim(), per_page: 50 })
        if (request === optionRequest) {
            options.value = result.data.filter(option => option.has_global_quota && (!option.ends_at || new Date(option.ends_at) >= new Date()))
        }
    } catch {
        if (request === optionRequest) optionsError.value = 'Không tải được mã giảm giá. Nhấn Enter để thử lại.'
    } finally {
        if (request === optionRequest) loadingOptions.value = false
    }
}

function openVoucherPicker(): void {
    if (voucherOpen.value || props.saving) return
    voucherOpen.value = true
    if (!voucherSearch.value && !optionsError.value && (options.value.length || loadingOptions.value)) return
    voucherSearch.value = ''
    options.value = []
    void loadOptions()
}

function closeVoucherPicker(): void {
    voucherOpen.value = false
    highlightedId.value = null
    if (searchTimer === undefined) return
    clearTimeout(searchTimer)
    searchTimer = undefined
    loadingOptions.value = false
}

function toggleVoucherPicker(): void {
    if (voucherOpen.value) closeVoucherPicker()
    else {
        openVoucherPicker()
        voucherInput.value?.focus()
    }
}

function searchVouchers(event: Event): void {
    if ((event as InputEvent).isComposing) return
    const query = (event.target as HTMLInputElement).value
    openVoucherPicker()
    clearTimeout(searchTimer)
    optionRequest++
    voucherSearch.value = query
    options.value = []
    optionsError.value = ''
    highlightedId.value = null
    loadingOptions.value = true
    searchTimer = setTimeout(() => {
        searchTimer = undefined
        void loadOptions()
    }, 250)
}

function chooseVoucher(option: VoucherOption): void {
    selected.value = option
    form.voucher_id = option.id
    closeVoucherPicker()
}

function onVoucherKeydown(event: KeyboardEvent): void {
    if (event.isComposing) return
    if (event.key === 'Escape' && voucherOpen.value) {
        event.preventDefault()
        event.stopPropagation()
        closeVoucherPicker()
    } else if (event.key === 'Enter') {
        event.preventDefault()
        if (!voucherOpen.value) {
            openVoucherPicker()
            return
        }
        const option = options.value.find(item => item.id === highlightedId.value)
        if (option) chooseVoucher(option)
        else if (optionsError.value) void loadOptions()
    } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
        event.preventDefault()
        openVoucherPicker()
        const count = options.value.length
        if (!count) return
        const index = options.value.findIndex(option => option.id === highlightedId.value)
        const next = event.key === 'ArrowDown' ? (index + 1) % count : (index < 0 ? count - 1 : (index - 1 + count) % count)
        highlightedId.value = options.value[next]?.id ?? null
        void nextTick(() => document.getElementById(`campaign-voucher-option-${highlightedId.value}`)?.scrollIntoView({ block: 'nearest' }))
    }
}

onUnmounted(() => clearTimeout(searchTimer))

function reset(): void {
    Object.assign(form, blankForm())
    formError.value = ''
    uploadError.value = ''
}

function dateInput(iso: string | null): string {
    if (!iso) return ''
    const date = new Date(iso)
    date.setMinutes(date.getMinutes() - date.getTimezoneOffset())
    return date.toISOString().slice(0, 16)
}

function open(c: ManagerCampaignDetail | null = null): void {
    reset()
    closeVoucherPicker()
    voucherSearch.value = ''
    options.value = []
    selected.value = c?.voucher_id && c.voucher_code ? { id: c.voucher_id, code: c.voucher_code, name: 'Mã đã chọn' } : null
    if (c) {
        form.name = c.name
        form.description = c.description
        form.cover_image_url = c.cover_image_url
        form.starts_at = dateInput(c.starts_at)
        form.ends_at = dateInput(c.ends_at)
        form.is_active = c.is_active
        form.voucher_id = c.voucher_id ?? undefined
    }
    void loadOptions()
    dialogEl.value?.showModal()
}
function close(): void {
    if (props.saving || uploading.value) return
    closeVoucherPicker()
    optionRequest++
    detailRequest++
    dialogEl.value?.close()
    emit('cancel')
}
function backdrop(e: MouseEvent): void {
    if (e.target === dialogEl.value) close()
}

function submit(): void {
    formError.value = ''
    if (props.saving || uploading.value || detailsLoading.value || detailsError.value || !form.name.trim() || (!editingId.value && !form.voucher_id)) return
    emit('save', {
        ...form,
        name: form.name.trim(),
        starts_at: form.starts_at ? new Date(form.starts_at).toISOString() : null,
        ends_at: form.ends_at ? new Date(form.ends_at).toISOString() : null,
        id: editingId.value ?? undefined,
    })
}

function showError(message: string): void {
    formError.value = message
}

defineExpose({ open, close, showError })
</script>

<style scoped>
.campaign-modal { position: fixed; inset: 0; margin: auto; box-sizing: border-box; width: min(1100px, calc(100vw - 32px)); max-width: none; max-height: calc(100dvh - 32px); border: 1px solid var(--color-border); border-radius: 20px; padding: 0; color: var(--color-text); background: var(--color-surface); box-shadow: 0 24px 80px rgb(40 18 12 / 24%); }
.campaign-modal::backdrop { background: rgb(26 14 6 / 48%); }
.modal-form { display: flex; flex-direction: column; max-height: calc(100dvh - 34px); }
.modal-head { display: flex; justify-content: space-between; align-items: flex-start; gap: 20px; padding: 24px 28px; border-bottom: 1px solid var(--color-border); }
.modal-head h3 { margin: 0; font-size: 22px; font-weight: 800; line-height: 1.4; }
.modal-head p { margin: 6px 0 0; color: var(--color-text-muted); line-height: 1.5; }
.icon-btn { flex-shrink: 0; width: 44px; height: 44px; padding: 0; border: 0; border-radius: 10px; color: var(--color-text); background: transparent; font-size: 28px; cursor: pointer; }
.icon-btn:hover { background: var(--color-background); }
.modal-body { display: grid; grid-template-columns: minmax(0, 1.2fr) minmax(0, 1fr); gap: 28px; padding: 28px; overflow-y: auto; min-height: 0; }
.editor-fields { display: grid; gap: 26px; min-width: 0; align-content: start; }
.form-section { display: grid; gap: 12px; padding-bottom: 24px; border-bottom: 1px solid var(--color-border); }
.form-section:last-child { border-bottom: 0; padding-bottom: 0; }
h4 { margin: 0 0 4px; font-size: 17px; font-weight: 750; }
label { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; font-size: 14px; font-weight: 650; }
.required, .optional { color: var(--color-text-muted); font-size: 12px; font-weight: 400; }
input:not([type='checkbox']), select, textarea { box-sizing: border-box; width: 100%; min-width: 0; min-height: 44px; padding: 10px 12px; border: 1px solid var(--color-border-strong, var(--color-border)); border-radius: 10px; background: var(--color-surface); color: var(--color-text); font: inherit; font-size: 15px; font-weight: 400; }
textarea { resize: vertical; line-height: 1.6; }
.voucher-picker { position: relative; }
.voucher-picker input { padding-inline-end: 44px; text-overflow: ellipsis; }
.voucher-toggle { position: absolute; inset: 0 0 auto auto; width: 44px; min-height: 44px; height: 100%; border: 0; background: transparent; color: inherit; font: inherit; cursor: pointer; }
.voucher-popup { position: absolute; z-index: 2; inset: calc(100% + 4px) 0 auto; max-height: 14rem; overflow-y: auto; background: var(--color-surface); border: 1px solid var(--color-border-strong, var(--color-border)); border-radius: 10px; box-shadow: 0 8px 20px rgb(40 18 12 / 16%); }
.voucher-popup ul { list-style: none; margin: 0; padding: 4px; }
.voucher-popup ul:empty { padding: 0; }
.voucher-popup li, .voucher-popup p { padding: 10px 12px; overflow-wrap: anywhere; }
.voucher-popup li { border-radius: 6px; cursor: pointer; }
.voucher-popup li[aria-selected='true'] { font-weight: 650; }
.voucher-popup li:hover, .voucher-popup .highlighted { background: var(--color-background); }
.grid-2 { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; }
.field-hint { margin: 0; font-size: 13px; line-height: 1.65; color: var(--color-text-muted); }
.default-cover { display: flex; align-items: center; gap: 14px; color: var(--color-text-muted); font-size: 13px; }
.default-cover img { object-fit: contain; border-radius: 10px; background: var(--color-surface); }
.image-upload-actions { display: flex; flex-wrap: wrap; gap: 10px; }
.image-upload-actions label { position: relative; cursor: pointer; }
.image-upload-actions input[type='file'] { position: absolute; inset: 0; width: 100%; height: 100%; min-height: 0; padding: 0; opacity: 0; cursor: pointer; }
.image-upload-actions label:focus-within { outline: 3px solid var(--color-text); outline-offset: 3px; }
.upload-disabled { opacity: .55; cursor: default; }
.uploaded-cover { display: block; width: 100%; max-height: 240px; object-fit: contain; border-radius: 12px; background: var(--color-background); }
.visibility-option { padding-top: 6px; gap: 10px; }
input[type='checkbox'] { width: 18px; height: 18px; accent-color: var(--color-brand-action); }
.voucher-review { min-width: 0; align-self: start; padding: 24px; border-radius: 16px; background: var(--color-background); }
.voucher-review header p { margin: 4px 0 22px; color: var(--color-text-muted); font-size: 14px; }
.review-code { display: grid; gap: 8px; margin-bottom: 22px; overflow-wrap: anywhere; }
.review-code code { font-size: 22px; font-weight: 800; color: var(--color-text); }
.review-code strong { font-size: 15px; }
h5 { margin: 24px 0 12px; font-size: 15px; }
.review-facts { display: grid; gap: 0; margin: 0; font-size: 14px; }
.review-facts div { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); gap: 12px; padding: 11px 0; border-bottom: 1px solid var(--color-border); line-height: 1.55; }
dt { color: var(--color-text-muted); }
dd { margin: 0; font-weight: 650; text-align: right; overflow-wrap: anywhere; }
.voucher-description { font-size: 14px; line-height: 1.65; white-space: pre-line; overflow-wrap: anywhere; }
.voucher-review > .field-hint { margin-top: 20px; }
.review-empty { line-height: 1.7; color: var(--color-text-muted); }
.alert { margin: 0; padding: 12px; border-radius: 10px; line-height: 1.6; }
.alert.error { background: var(--color-brand-soft); color: var(--color-text); }
.error-text { margin: 0; color: var(--color-text); }
.modal-foot { display: flex; justify-content: flex-end; gap: 12px; padding: 18px 28px; border-top: 1px solid var(--color-border); background: var(--color-surface); }
.btn { display: inline-flex; align-items: center; justify-content: center; min-height: 44px; padding: 10px 18px; border: 1px solid var(--color-border); border-radius: 10px; background: var(--color-surface); color: var(--color-text); font: inherit; font-weight: 650; cursor: pointer; }
.btn.primary { background: var(--color-brand-action); color: var(--color-text-inverse); border-color: transparent; }
.btn:hover:not(:disabled) { filter: brightness(.95); }
button:disabled { opacity: .55; cursor: default; }
:is(button, input, select, textarea):focus-visible { outline: 3px solid var(--color-text); outline-offset: 3px; }
@media(max-width: 800px) { .modal-body { grid-template-columns: 1fr; } .voucher-review { padding: 20px; } }
@media(max-width: 480px) { .modal-head, .modal-body { padding: 20px; } .modal-head h3 { font-size: 19px; } .grid-2 { grid-template-columns: 1fr; } .modal-foot { padding: 16px 20px; } .modal-foot .btn { flex: 1; } }
</style>
