<template>
    <dialog ref="dialogEl" class="campaign-modal" aria-labelledby="campaign-form-title" @cancel.prevent="close" @click="backdrop">
        <form class="modal-form" @submit.prevent="submit">
            <header class="modal-head">
                <div>
                    <h3 id="campaign-form-title">{{ editingId ? 'Sửa chương trình ưu đãi' : 'Đăng chương trình ưu đãi' }}</h3>
                </div>
                <button type="button" class="icon-btn" :disabled="saving" aria-label="Đóng" @click="close">
                    ×
                </button>
            </header>

            <div class="modal-body">
                <p v-if="formError" class="alert error" role="alert">{{ formError }}</p>

                <label>
                    Tên chương trình
                    <input v-model="form.name" required maxlength="150" :disabled="saving" />
                </label>

                <label for="campaign-voucher-search">Tìm mã giảm giá</label>
                <div class="voucher-search">
                    <input id="campaign-voucher-search" v-model="voucherSearch" maxlength="100" :disabled="saving || loadingOptions" @keydown.enter.prevent="loadOptions" />
                    <button class="btn ghost" type="button" :disabled="saving || loadingOptions" @click="loadOptions">Tìm</button>
                </div>
                <label>
                    Mã khách có thể lưu
                    <select v-model="form.voucher_id" :required="!editingId" :disabled="saving || loadingOptions">
                        <option :value="undefined" :disabled="!editingId">Chọn mã giảm giá</option>
                        <option v-for="option in voucherOptions" :key="option.id" :value="option.id">{{ option.code }} · {{ option.name }}</option>
                    </select>
                </label>
                <p v-if="loadingOptions" role="status">Đang tải mã…</p>
                <p v-else-if="optionsError" role="alert">{{ optionsError }}</p>
                <p v-else-if="!voucherOptions.length">Chưa tìm thấy mã phù hợp. Bạn có thể tạo mã ở mục Mã giảm giá.</p>

                <label>
                    Nội dung ưu đãi (tùy chọn)
                    <textarea
                        v-model="form.description"
                        maxlength="2000"
                        rows="3"
                        :disabled="saving"
                        placeholder="Mô tả ngắn cho trang chiến dịch (tuỳ chọn)"
                    />
                </label>

                <label>
                    Liên kết ảnh bìa (tùy chọn)
                    <input
                        v-model="form.cover_image_url"
                        maxlength="500"
                        placeholder="https://… hoặc /storage/campaigns/anh-bia.jpg"
                        :disabled="saving"
                    />
                </label>

                <details class="schedule">
                    <summary>Lịch đăng (tùy chọn)</summary>
                    <div class="grid-2">
                    <label>
                        Bắt đầu
                        <input v-model="form.starts_at" type="datetime-local" :disabled="saving" />
                    </label>
                    <label>
                        Kết thúc
                        <input v-model="form.ends_at" type="datetime-local" :disabled="saving" />
                    </label>
                    </div>
                </details>

                <label class="row">
                    <input type="checkbox" v-model="form.is_active" :disabled="saving" />
                    Hiển thị trong Tin khuyến mãi
                </label>
            </div>

            <footer class="modal-foot">
                <button type="button" class="btn ghost" :disabled="saving" @click="close">Huỷ</button>
                <button type="submit" class="btn primary" :disabled="saving || !form.name.trim() || (!editingId && !form.voucher_id)">
                    {{ saving ? 'Đang lưu…' : editingId ? 'Lưu thay đổi' : form.is_active ? 'Đăng chương trình' : 'Lưu bản nháp' }}
                </button>
            </footer>
        </form>
    </dialog>
</template>

<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { listManagerVouchers } from '@/api/managerVoucher'
import type { CampaignPayload, ManagerCampaignDetail } from '@/types/campaign'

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
const voucherSearch = ref('')
const options = ref<Array<{ id: number; code: string; name: string }>>([])
const selected = ref<{ id: number; code: string; name: string } | null>(null)
const loadingOptions = ref(false)
const optionsError = ref('')
let optionRequest = 0
const voucherOptions = computed(() => selected.value && !options.value.some(option => option.id === selected.value?.id)
    ? [selected.value, ...options.value] : options.value)

async function loadOptions(): Promise<void> {
    const request = ++optionRequest
    selected.value = voucherOptions.value.find(option => option.id === form.voucher_id) ?? null
    loadingOptions.value = true
    optionsError.value = ''
    try {
        const result = await listManagerVouchers({ is_active: true, search: voucherSearch.value.trim(), per_page: 50 })
        if (request === optionRequest) {
            options.value = result.data.filter(option => option.has_global_quota && (!option.ends_at || new Date(option.ends_at) >= new Date()))
        }
    } catch {
        if (request === optionRequest) optionsError.value = 'Không tải được mã giảm giá. Thử tìm lại.'
    } finally {
        if (request === optionRequest) loadingOptions.value = false
    }
}

function reset(): void {
    Object.assign(form, blankForm())
    formError.value = ''
}

function dateInput(iso: string | null): string {
    if (!iso) return ''
    const date = new Date(iso)
    date.setMinutes(date.getMinutes() - date.getTimezoneOffset())
    return date.toISOString().slice(0, 16)
}

function open(c: ManagerCampaignDetail | null = null): void {
    reset()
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
    if (props.saving) return
    dialogEl.value?.close()
    emit('cancel')
}
function backdrop(e: MouseEvent): void {
    if (e.target === dialogEl.value) close()
}

function submit(): void {
    formError.value = ''
    if (props.saving || !form.name.trim() || (!editingId.value && !form.voucher_id)) return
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
.campaign-modal {
    border: none;
    border-radius: 16px;
    padding: 0;
    background: transparent;
    width: min(560px, calc(100vw - 32px));
    color: #1a1a1a;
}
.campaign-modal::backdrop {
    background: rgba(26, 14, 6, 0.55);
    backdrop-filter: blur(2px);
}
.modal-form {
    background: #fff;
    border-radius: 16px;
    display: flex;
    flex-direction: column;
    max-height: calc(100vh - 32px);
    overflow: hidden;
}
.modal-head {
    display: flex;
    align-items: flex-end;
    justify-content: space-between;
    padding: 18px 22px 12px;
    border-bottom: 1px solid rgba(26, 14, 6, 0.06);
}
.eyebrow {
    display: inline-block;
    font-size: 11px;
    font-weight: 700;
    letter-spacing: 1.4px;
    color: var(--chili, #d71920);
    margin-bottom: 4px;
}
.modal-head h3 {
    margin: 0;
    font-size: 18px;
    font-weight: 800;
}
.icon-btn {
    background: transparent;
    border: 0;
    font-size: 22px;
    line-height: 1;
    color: #6b5f54;
    cursor: pointer;
    width: 30px;
    height: 30px;
    border-radius: 8px;
}
.icon-btn:hover {
    background: rgba(26, 14, 6, 0.06);
}
.modal-body {
    padding: 18px 22px;
    overflow-y: auto;
    flex: 1;
    display: flex;
    flex-direction: column;
    gap: 14px;
}
.grid-2 {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 12px;
}
.voucher-search { display: flex; gap: 8px; }
.voucher-search input { flex: 1; min-width: 0; }
.schedule .grid-2 { margin-top: 10px; }
.modal-body label {
    display: flex;
    flex-direction: column;
    gap: 4px;
    font-size: 12px;
    font-weight: 600;
}
.modal-body label.row {
    flex-direction: row;
    align-items: center;
    gap: 8px;
    font-weight: 500;
}
.modal-body input,
.modal-body textarea {
    padding: 8px 10px;
    border: 1px solid #d6cdc1;
    border-radius: 8px;
    font: inherit;
    background: #fff;
}
.modal-body textarea {
    resize: vertical;
    min-height: 64px;
}
.modal-body input:focus,
.modal-body textarea:focus {
    outline: none;
    border-color: var(--chili, #d71920);
    box-shadow: 0 0 0 3px rgba(215, 25, 32, 0.18);
}
.modal-body small {
    color: #6b5f54;
    font-size: 11px;
}
.alert.error {
    background: rgba(217, 25, 32, 0.08);
    color: var(--chili, #d71920);
    border-radius: 8px;
    padding: 8px 10px;
    font-size: 12px;
    margin: 0;
}
.modal-foot {
    display: flex;
    gap: 8px;
    justify-content: flex-end;
    padding: 12px 22px;
    border-top: 1px solid rgba(26, 14, 6, 0.06);
    background: rgba(26, 14, 6, 0.02);
}
.btn {
    cursor: pointer;
    padding: 9px 16px;
    border-radius: 10px;
    font: inherit;
    font-weight: 600;
    border: 1px solid transparent;
}
.btn:disabled {
    opacity: 0.5;
    cursor: not-allowed;
}
.btn.primary {
    background: var(--chili, #d71920);
    color: #fff;
}
.btn.ghost {
    background: transparent;
    border-color: rgba(26, 14, 6, 0.12);
    color: #2a221c;
}
@media (max-width: 600px) {
    .grid-2 {
        grid-template-columns: 1fr;
    }
}
</style>
