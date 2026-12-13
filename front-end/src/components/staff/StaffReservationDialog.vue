<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import { staffReservations, type Reservation, type ReservationEditInput, type RestaurantTable } from '@/api/staff'
import { restaurantNow } from '@/utils/reservation'

const props = defineProps<{ timezone: string | null }>()
const emit = defineEmits<{ saved: [reservation: Reservation, created: boolean] }>()
const dialog = ref<HTMLDialogElement>()
const editing = ref<Reservation | null>(null)
const visible = ref(false)
const saving = ref(false)
const saveError = ref('')
const times = ref<string[]>([])
const loadingTimes = ref(false)
const timesError = ref('')
const refreshTimes = ref(0)
const tables = ref<RestaurantTable[]>([])
const loadingTables = ref(false)
const tablesError = ref('')
const refreshTables = ref(0)
const form = reactive({
    customer_name: '', customer_phone: '', reserved_date: '', reserved_time: '',
    guest_count: 2, table_id: null as number | null, note: '',
})
let requestKey = ''
let requestPayload = ''

const selectedUnavailable = computed(() => form.table_id !== null && !tables.value.some(table => table.id === form.table_id))
const legacyTime = computed(() => {
    const current = editing.value
    return current?.reserved_date === form.reserved_date && !/:(00|30)$/.test(current.reserved_time)
        ? current.reserved_time : ''
})

function errorMessage(error: unknown, fallback: string): string {
    const data = (error as { response?: { data?: { errors?: Record<string, string[]>; message?: string } } })?.response?.data
    const fieldError = data?.errors ? Object.values(data.errors).flat()[0] : undefined
    return fieldError || data?.message || fallback
}

watch(
    [visible, () => form.reserved_date, () => form.guest_count, refreshTimes],
    async ([isVisible, date, guests], _, onCleanup) => {
        times.value = []
        timesError.value = ''
        loadingTimes.value = false
        if (!isVisible || !date || !Number.isInteger(guests) || guests < 1) return
        const request = new AbortController()
        onCleanup(() => request.abort())
        loadingTimes.value = true
        try {
            const result = await staffReservations.availableTimes(date, guests, editing.value?.id, request.signal)
            if (request.signal.aborted) return
            times.value = result
            if (!result.includes(form.reserved_time) && form.reserved_time !== legacyTime.value) {
                form.reserved_time = ''
            }
        } catch (error) {
            if (!request.signal.aborted) timesError.value = errorMessage(error, 'Chưa tải được khung giờ đặt bàn.')
        } finally {
            if (!request.signal.aborted) loadingTimes.value = false
        }
    },
)

watch(
    [visible, () => form.reserved_date, () => form.reserved_time, () => form.guest_count, loadingTimes, refreshTables],
    async ([isVisible, date, time, guests, checkingTimes], _, onCleanup) => {
        tables.value = []
        tablesError.value = ''
        loadingTables.value = false
        if (!isVisible || checkingTimes || timesError.value || !date || !Number.isInteger(guests) || guests < 1
            || !time || (!times.value.includes(time) && time !== legacyTime.value)) return
        const request = new AbortController()
        onCleanup(() => request.abort())
        loadingTables.value = true
        try {
            const result = await staffReservations.availableTables(
                { reserved_date: date, reserved_time: time, guest_count: guests }, editing.value?.id, request.signal,
            )
            if (!request.signal.aborted) tables.value = result
        } catch (error) {
            if (!request.signal.aborted) tablesError.value = errorMessage(error, 'Chưa tải được danh sách bàn. Vui lòng thử lại.')
        } finally {
            if (!request.signal.aborted) loadingTables.value = false
        }
    },
)

function open(reservation: Reservation | null = null): void {
    editing.value = reservation
    saveError.value = ''
    requestKey = ''
    requestPayload = ''
    Object.assign(form, {
        customer_name: reservation?.customer_name ?? '',
        customer_phone: reservation?.customer_phone ?? '',
        reserved_date: reservation?.reserved_date ?? (props.timezone ? restaurantNow(props.timezone).slice(0, 10) : ''),
        reserved_time: reservation?.reserved_time ?? '',
        guest_count: reservation?.guest_count ?? 2,
        table_id: reservation?.table_id ?? null,
        note: reservation?.note ?? '',
    })
    visible.value = true
    dialog.value?.showModal()
}

function close(): void {
    if (saving.value) return
    visible.value = false
    dialog.value?.close()
}

function newRequestKey(): string {
    if (typeof crypto.randomUUID === 'function') return crypto.randomUUID()
    const bytes = crypto.getRandomValues(new Uint8Array(16))
    bytes[6] = (bytes[6]! & 0x0f) | 0x40
    bytes[8] = (bytes[8]! & 0x3f) | 0x80
    const hex = Array.from(bytes, byte => byte.toString(16).padStart(2, '0')).join('')
    return [hex.slice(0, 8), hex.slice(8, 12), hex.slice(12, 16), hex.slice(16, 20), hex.slice(20)].join('-')
}

async function save(): Promise<void> {
    if (saving.value || loadingTables.value || !tables.value.length || selectedUnavailable.value) return
    saveError.value = ''
    saving.value = true
    const id = editing.value?.id
    const schedule: ReservationEditInput = {
        reserved_date: form.reserved_date, reserved_time: form.reserved_time, guest_count: form.guest_count,
        table_id: form.table_id, note: form.note.trim() || null,
    }
    try {
        let reservation: Reservation
        if (id !== undefined) {
            reservation = await staffReservations.update(id, schedule)
        } else {
            const payload = { ...schedule, customer_name: form.customer_name.trim(), customer_phone: form.customer_phone.trim() }
            const signature = JSON.stringify(payload)
            if (signature !== requestPayload) {
                requestKey = newRequestKey()
                requestPayload = signature
            }
            reservation = await staffReservations.create({ ...payload, request_key: requestKey })
        }
        emit('saved', reservation, id === undefined)
        saving.value = false
        close()
    } catch (error) {
        saveError.value = errorMessage(error, 'Chưa lưu được lịch đặt bàn. Vui lòng thử lại.')
        const errors = (error as { response?: { data?: { errors?: Record<string, string[]> } } })?.response?.data?.errors
        if (errors?.table_id || errors?.guest_count) refreshTables.value++
    } finally {
        saving.value = false
    }
}

defineExpose({ open })
</script>

<template>
    <dialog ref="dialog" class="reservation-dialog" aria-labelledby="reservation-dialog-title" @cancel.prevent="close">
        <form @submit.prevent="save">
            <h2 id="reservation-dialog-title">{{ editing ? 'Chỉnh sửa lịch đặt bàn' : 'Tạo lịch đặt bàn' }}</h2>
            <p v-if="editing" class="context">{{ editing.customer_name }} · {{ editing.customer_phone }}</p>
            <p v-else class="context">Lịch đặt qua điện thoại được lưu ở trạng thái Đã xác nhận.</p>
            <fieldset :disabled="saving">
                <template v-if="!editing">
                    <label>Tên khách <input v-model="form.customer_name" autocomplete="name" required maxlength="100" /></label>
                    <label>Số điện thoại <input v-model="form.customer_phone" type="tel" autocomplete="tel" required maxlength="32" /></label>
                </template>
                <label>Ngày đặt <input v-model="form.reserved_date" type="date" required /></label>
                <label>Giờ đặt
                    <select v-model="form.reserved_time" required :disabled="loadingTimes || !!timesError || (!times.length && !legacyTime)" aria-describedby="reservation-table-help">
                        <option value="" disabled>{{ loadingTimes ? 'Đang tải khung giờ…' : 'Chọn khung giờ' }}</option>
                        <option v-if="legacyTime && !times.includes(legacyTime)" :value="legacyTime">{{ legacyTime }} (giờ hiện tại)</option>
                        <option v-for="time in times" :key="time" :value="time">{{ time }}</option>
                    </select>
                </label>
                <label>Số khách <input v-model.number="form.guest_count" type="number" min="1" step="1" required /></label>
                <label>Bàn
                    <select v-model="form.table_id" :disabled="loadingTables || !tables.length" aria-describedby="reservation-table-help">
                        <option :value="null">Tự chọn bàn phù hợp</option>
                        <option v-if="selectedUnavailable" :value="form.table_id" disabled>Bàn đã chọn</option>
                        <option v-for="table in tables" :key="table.id" :value="table.id">
                            {{ table.code }} · {{ table.capacity }} chỗ{{ table.location ? ' · ' + table.location : '' }}
                        </option>
                    </select>
                </label>
                <p id="reservation-table-help" class="wide context" role="status">
                    <template v-if="timesError">{{ timesError }} <button type="button" class="retry-button" @click="refreshTimes++">Thử lại</button></template>
                    <template v-else-if="!form.reserved_date || !form.guest_count">Chọn ngày đặt và số khách để xem khung giờ.</template>
                    <template v-else-if="!loadingTimes && !times.length && !legacyTime">Không còn khung giờ phù hợp. Hãy đổi ngày hoặc số khách.</template>
                    <template v-else-if="loadingTables">Đang kiểm tra bàn trống…</template>
                    <template v-else-if="tablesError">{{ tablesError }} <button type="button" class="retry-button" @click="refreshTables++">Thử lại</button></template>
                    <template v-else-if="!loadingTimes && !form.reserved_time">Chọn khung giờ để xem bàn trống.</template>
                    <template v-else-if="!loadingTimes && !tables.length">Không còn bàn phù hợp. Hãy đổi giờ hoặc số khách.</template>
                    <template v-else-if="selectedUnavailable">Bàn đã chọn không còn phù hợp. Hãy chọn bàn khác.</template>
                </p>
                <label class="wide">Ghi chú <textarea v-model="form.note" rows="2" placeholder="Không bắt buộc" /></label>
            </fieldset>
            <p v-if="saveError" class="form-error" role="alert">{{ saveError }}</p>
            <footer>
                <button type="button" :disabled="saving" @click="close">Hủy</button>
                <button type="submit" class="primary" :disabled="saving || loadingTables || !tables.length || selectedUnavailable">
                    {{ saving ? 'Đang lưu…' : editing ? 'Lưu thay đổi' : 'Tạo lịch' }}
                </button>
            </footer>
        </form>
    </dialog>
</template>

<style scoped>
.reservation-dialog { position: fixed; inset: 0; margin: auto; box-sizing: border-box; width: min(540px, calc(100% - 32px)); max-height: calc(100dvh - 32px); padding: 24px; border: 1px solid var(--color-border); border-radius: 16px; background: var(--color-surface); color: var(--color-text); }
.reservation-dialog::backdrop { background: rgb(26 14 6 / 48%); }
h2 { font-size: 20px; margin: 0 0 8px; }
.context { margin: 0; font-size: 13px; color: var(--color-text-muted); }
fieldset { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; margin: 16px 0; padding: 0; border: 0; min-width: 0; }
label { display: grid; gap: 6px; font-size: 14px; font-weight: 650; }
.wide { grid-column: 1 / -1; }
#reservation-table-help:empty { display: none; }
input, select, textarea { box-sizing: border-box; width: 100%; min-width: 0; min-height: 42px; padding: 8px 10px; border: 1px solid var(--color-border-strong, var(--color-border)); border-radius: 8px; background: var(--color-surface); color: inherit; font: inherit; font-weight: 400; }
textarea { resize: vertical; }
footer { display: flex; justify-content: flex-end; gap: 8px; }
button { min-height: 42px; padding: 8px 16px; border: 1px solid var(--color-border); border-radius: 8px; background: var(--color-surface); color: inherit; font: inherit; font-weight: 650; cursor: pointer; }
button.primary { border-color: transparent; background: var(--color-brand-action); color: var(--color-text-inverse); }
button:disabled { opacity: .55; cursor: default; }
.retry-button { min-height: auto; padding: 2px 4px; border: 0; text-decoration: underline; }
.form-error { color: #991b1b; font-size: 14px; }
@media (max-width: 480px) { fieldset { grid-template-columns: 1fr; } }
</style>
