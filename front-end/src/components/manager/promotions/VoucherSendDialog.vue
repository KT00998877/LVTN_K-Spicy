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
        const count = await sendManagerVoucher(props.voucher.id, audience.value === 'all'
            ? { audience: 'all' } : { audience: 'customer', customer_id: customerId.value! })
        emit('sent', count)
        dialog.value?.close()
    } catch (err) {
        const response = (err as { response?: { data?: { message?: string } } }).response?.data
        error.value = response?.message || 'Không gửi được mã. Vui lòng thử lại.'
    } finally {
        saving.value = false
    }
}
</script>

<template>
    <dialog ref="dialog" class="send-dialog" aria-labelledby="voucher-send-title" @close="emit('close')" @cancel="saving && $event.preventDefault()">
        <form @submit.prevent="send">
            <h3 id="voucher-send-title">Gửi mã {{ voucher.code }}</h3>
            <fieldset :disabled="saving">
                <legend>Người nhận</legend>
                <label><input v-model="audience" type="radio" value="customer" /> Một khách hàng</label>
                <label><input v-model="audience" type="radio" value="all" /> Tất cả khách hàng đang hoạt động</label>
            </fieldset>

            <div v-if="audience === 'customer'" class="customer-search">
                <label for="voucher-customer-search">Tên, email hoặc số điện thoại</label>
                <div class="search-row">
                    <input id="voucher-customer-search" v-model="search" maxlength="150" :disabled="saving || loading" @keydown.enter.prevent="findCustomers" />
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
            <p v-else>Mã sẽ xuất hiện trong chuông thông báo và ví mã giảm giá của khách.</p>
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
.send-dialog { width: min(460px, calc(100vw - 32px)); border: 1px solid var(--color-border); border-radius: 16px; color: var(--color-text); background: var(--color-surface); }
.send-dialog::backdrop { background: rgb(26 14 6 / 55%); }
form, .customer-search, .customer-search label { display: grid; gap: 10px; }
h3, p { margin: 0; }
fieldset { display: grid; gap: 8px; border: 1px solid var(--color-border); border-radius: 8px; }
legend, .customer-search label { font-weight: 600; }
.search-row, footer { display: flex; gap: 8px; }
footer { justify-content: flex-end; }
input:not([type='radio']), select { width: 100%; min-width: 0; }
button, input:not([type='radio']), select { min-height: 44px; padding: 0 10px; border: 1px solid var(--color-border); border-radius: 8px; background: var(--color-surface); color: var(--color-text); font: inherit; }
button { cursor: pointer; }
button:disabled { opacity: .6; cursor: default; }
.primary { background: var(--color-brand-action); color: var(--color-text-inverse); border-color: transparent; }
.error { color: var(--chili, #b5121b); }
</style>
