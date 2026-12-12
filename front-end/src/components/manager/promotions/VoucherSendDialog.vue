<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { findVoucherRecipients, sendManagerVoucher, type ManagerVoucher, type VoucherRecipient } from '@/api/managerVoucher'

const props = defineProps<{ voucher: ManagerVoucher }>()
const emit = defineEmits<{ close: []; sent: [count: number] }>()
const dialog = ref<HTMLDialogElement>()
const audience = ref<'all' | 'customer'>('customer')
const search = ref('')
const results = ref<VoucherRecipient[]>([])
const customerId = ref<number | null>(null)
const note = ref('')
const loading = ref(false)
const searched = ref(false)
const saving = ref(false)
const error = ref('')

onMounted(() => dialog.value?.showModal())

async function findCustomers(): Promise<void> {
    if (loading.value || !search.value.trim()) return
    loading.value = true
    error.value = ''
    customerId.value = null
    results.value = []
    searched.value = false
    try {
        results.value = await findVoucherRecipients(search.value.trim())
        customerId.value = results.value.length === 1 ? results.value[0]?.id ?? null : null
        searched.value = true
    } catch {
        error.value = 'Không tìm được khách hàng. Vui lòng thử lại.'
    } finally {
        loading.value = false
    }
}

async function send(): Promise<void> {
    if (saving.value || loading.value || (audience.value === 'customer' && customerId.value === null)) return
    saving.value = true
    error.value = ''
    try {
        const message = note.value.trim() || undefined
        const count = await sendManagerVoucher(props.voucher.id, audience.value === 'all'
            ? { audience: 'all', note: message }
            : { audience: 'customer', customer_id: customerId.value!, note: message })
        emit('sent', count)
        dialog.value?.close()
    } catch (err) {
        const response = (err as { response?: { data?: { message?: string; errors?: { note?: string[] } } } }).response?.data
        error.value = response?.errors?.note?.[0] || response?.message || 'Không gửi được mã. Vui lòng thử lại.'
    } finally {
        saving.value = false
    }
}
</script>

<template>
    <dialog ref="dialog" class="send-dialog" aria-labelledby="voucher-send-title" @close="emit('close')" @cancel="saving && $event.preventDefault()">
        <form @submit.prevent="send">
            <header class="dialog-header">
                <div>
                    <h3 id="voucher-send-title">Gửi mã giảm giá</h3>
                    <p class="voucher-code">{{ voucher.code }}</p>
                </div>
                <button type="button" class="close-button" aria-label="Đóng hộp thoại" :disabled="saving" @click="dialog?.close()">×</button>
            </header>
            <fieldset :disabled="saving">
                <legend>Người nhận</legend>
                <label class="audience-option" :class="{ selected: audience === 'customer' }"><input v-model="audience" type="radio" value="customer" name="voucher-audience" /> Một khách hàng</label>
                <label class="audience-option" :class="{ selected: audience === 'all' }"><input v-model="audience" type="radio" value="all" name="voucher-audience" /> Tất cả khách hàng đang hoạt động</label>
            </fieldset>

            <div v-if="audience === 'customer'" class="customer-search">
                <label for="voucher-customer-search">Tên, email hoặc số điện thoại</label>
                <div class="search-row">
                    <input id="voucher-customer-search" v-model="search" placeholder="Nhập thông tin khách hàng" maxlength="150" :disabled="saving || loading" @keydown.enter.prevent="findCustomers" />
                    <button type="button" :disabled="!search.trim() || loading || saving" @click="findCustomers">{{ loading ? 'Đang tìm…' : 'Tìm' }}</button>
                </div>
                <label v-if="results.length">
                    Chọn khách nhận mã
                    <select v-model="customerId" :disabled="saving">
                        <option :value="null" disabled>Chọn khách hàng</option>
                        <option v-for="customer in results" :key="customer.id" :value="customer.id">
                            {{ customer.name }} · {{ customer.email || customer.phone || customer.id }}
                        </option>
                    </select>
                </label>
                <p v-else-if="searched" role="status">Không tìm thấy khách hàng đang hoạt động.</p>
            </div>
            <p v-else class="delivery-note">Mã sẽ xuất hiện trong chuông thông báo và ví mã giảm giá của tất cả khách hàng đang hoạt động.</p>
            <div class="note-field">
                <label for="voucher-send-note">Lời nhắn cho khách <span>(không bắt buộc)</span></label>
                <textarea id="voucher-send-note" v-model="note" rows="3" maxlength="500" :disabled="saving"
                    aria-describedby="voucher-send-note-help" placeholder="Nhà hàng xin lỗi vì trải nghiệm chưa tốt của bạn." />
                <small id="voucher-send-note-help">Mô tả mã giảm giá được thêm tự động sau lời nhắn.</small>
            </div>
            <p v-if="error" class="error" role="alert">{{ error }}</p>
            <footer>
                <button type="button" :disabled="saving" @click="dialog?.close()">Hủy</button>
                <button class="primary" type="submit" :disabled="saving || loading || (audience === 'customer' && customerId === null)">
                    {{ saving ? 'Đang gửi…' : 'Gửi mã' }}
                </button>
            </footer>
        </form>
    </dialog>
</template>

<style scoped>
.send-dialog {
    position: fixed;
    inset: 0;
    margin: auto;
    box-sizing: border-box;
    width: min(540px, calc(100vw - 32px));
    max-width: none;
    max-height: calc(100dvh - 32px);
    padding: 28px;
    overflow-y: auto;
    border: 1px solid var(--color-border, #e5dfdb);
    border-radius: 20px;
    color: var(--color-text, #292322);
    background: var(--color-surface, #fff);
    box-shadow: 0 24px 80px rgb(32 17 12 / 22%);
}
.send-dialog::backdrop { background: rgb(26 14 6 / 48%); }
form { display: grid; gap: 24px; }
.dialog-header { display: flex; align-items: flex-start; justify-content: space-between; gap: 16px; }
h3, p { margin: 0; }
h3 { font-size: 22px; line-height: 1.3; font-weight: 750; }
.voucher-code { margin-top: 8px; color: var(--color-brand-action, #b5121b); font-weight: 700; overflow-wrap: anywhere; }
fieldset { display: grid; gap: 10px; min-width: 0; padding: 0; margin: 0; border: 0; }
legend { padding: 0 0 12px; font-weight: 650; }
.audience-option { display: flex; align-items: center; gap: 12px; min-height: 50px; padding: 12px 14px; border: 1px solid var(--color-border, #e5dfdb); border-radius: 10px; line-height: 1.5; cursor: pointer; }
.audience-option.selected { border-color: var(--color-brand-action, #b5121b); background: color-mix(in srgb, var(--color-brand-action, #b5121b) 5%, var(--color-surface, #fff)); }
input[type='radio'] { width: 18px; height: 18px; flex-shrink: 0; margin: 0; accent-color: var(--color-brand-action, #b5121b); }
.customer-search, .customer-search > label { display: grid; gap: 10px; }
.customer-search label { font-weight: 600; }
.note-field { display: grid; gap: 8px; }
.note-field label { font-weight: 600; }
.note-field label span, .note-field small { color: var(--color-text-muted, #685b56); font-weight: 400; }
.note-field textarea { resize: vertical; }
.search-row { display: flex; gap: 10px; }
.search-row input { flex: 1; }
.search-row button { flex-shrink: 0; }
footer { display: flex; justify-content: flex-end; gap: 10px; padding-top: 20px; border-top: 1px solid var(--color-border, #e5dfdb); }
input:not([type='radio']), select, textarea { box-sizing: border-box; width: 100%; min-width: 0; }
button, input:not([type='radio']), select, textarea { min-height: 44px; padding: 10px 14px; border: 1px solid var(--color-border, #e5dfdb); border-radius: 10px; background: var(--color-surface, #fff); color: inherit; font: inherit; }
button { cursor: pointer; font-weight: 600; }
button:hover:not(:disabled) { background: var(--color-bg, #f6f3f1); }
button:disabled { opacity: .55; cursor: default; }
button:focus-visible, input:focus-visible, select:focus-visible, textarea:focus-visible { outline: 2px solid var(--color-brand-action, #b5121b); outline-offset: 3px; }
button.close-button { display: grid; place-items: center; width: 44px; flex-shrink: 0; padding: 0; border: 0; font-size: 28px; line-height: 1; }
footer button { min-width: 96px; }
button.primary { background: var(--color-brand-action, #b5121b); color: #fff; border-color: transparent; }
button.primary:hover:not(:disabled) { background: color-mix(in srgb, var(--color-brand-action, #b5121b) 88%, #000); }
.delivery-note { padding: 14px; border-radius: 10px; background: var(--color-bg, #f6f3f1); line-height: 1.6; }
.error { color: var(--chili, #b5121b); line-height: 1.5; }
@media (max-width: 480px) {
    .send-dialog { padding: 20px; border-radius: 16px; }
    h3 { font-size: 20px; }
    footer button { flex: 1; }
}
</style>
