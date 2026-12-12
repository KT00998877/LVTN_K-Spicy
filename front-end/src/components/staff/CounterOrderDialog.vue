<template>
    <Teleport to="body">
        <div class="co-overlay" @click.self="!busy && close()">
            <section class="co-dialog" role="dialog" aria-modal="true" aria-label="Tạo đơn tại quầy">
                <header class="co-header">
                    <div>
                        <span class="co-eyebrow">Thu ngân</span>
                        <h2>Tạo đơn tại quầy · Mang đi</h2>
                    </div>
                    <button class="co-close" type="button" :disabled="busy" aria-label="Đóng" @click="close()">✕</button>
                </header>

                <div class="co-body">
                    <div class="co-col">
                        <!-- Customer lookup -->
                        <section class="co-block">
                            <h3>Tích điểm khách hàng</h3>
                            <div class="co-phone-row">
                                <input v-model.trim="phone" type="tel" inputmode="tel" maxlength="20" placeholder="Nhập số điện thoại khách…" aria-label="Số điện thoại khách hàng" @keyup.enter="lookup" />
                                <button type="button" :disabled="busy || lookingUp || !phone" @click="lookup">{{ lookingUp ? 'Đang tìm…' : 'Tìm' }}</button>
                            </div>
                            <p v-if="customer" class="co-customer">
                                <strong>{{ customer.name }}</strong>
                                <span>{{ customer.tier_name || 'Đồng' }} · {{ customer.loyalty_points.toLocaleString('vi-VN') }} điểm</span>
                                <button type="button" class="co-link" @click="clearCustomer">Bỏ chọn</button>
                            </p>
                            <p v-else-if="lookupDone" class="co-hint">SĐT chưa có tài khoản khách hàng — đơn vẫn được tạo nhưng không tích điểm.</p>
                        </section>

                        <!-- Menu -->
                        <section class="co-block co-block--menu">
                            <h3>Chọn món</h3>
                            <input v-model="search" type="search" placeholder="Tìm món…" aria-label="Tìm món" />
                            <div class="co-menu">
                                <button v-for="m in filteredMenu" :key="m.id" type="button" class="co-menu-item" :disabled="m.is_available === false" @click="addToCart(m)">
                                    <img v-if="m.image_url" :src="m.image_url" :alt="m.name" loading="lazy" />
                                    <span class="co-menu-info">
                                        <strong>{{ m.name }}</strong>
                                        <small>{{ m.category_name }}</small>
                                    </span>
                                    <span class="co-menu-price">{{ formatVND(m.price) }}</span>
                                </button>
                                <p v-if="!filteredMenu.length" class="co-hint">{{ menuLoading ? 'Đang tải thực đơn…' : 'Không có món phù hợp.' }}</p>
                            </div>
                        </section>
                    </div>

                    <!-- Cart -->
                    <section class="co-block co-cart">
                        <h3>Đơn hiện tại <span class="co-count" v-if="cart.length">{{ cart.length }} món</span></h3>
                        <p v-if="!cart.length" class="co-hint">Chưa có món. Chọn món bên trái để thêm.</p>
                        <div class="co-cart-lines">
                            <div v-for="(line, index) in cart" :key="line.key" class="co-cart-line">
                                <div class="co-cart-head">
                                    <div class="co-cart-name">
                                        <strong>{{ line.name }}</strong>
                                        <small>{{ formatVND(line.price) }} / phần</small>
                                    </div>
                                    <div class="co-qty">
                                        <button type="button" :disabled="busy" aria-label="Giảm" @click="decrease(index)">−</button>
                                        <span>{{ line.quantity }}</span>
                                        <button type="button" :disabled="busy" aria-label="Tăng" @click="increase(index)">+</button>
                                    </div>
                                    <strong class="co-line-total">{{ formatVND(line.price * line.quantity) }}</strong>
                                    <button type="button" class="co-link" :disabled="busy" @click="cart.splice(index, 1)">Xoá</button>
                                </div>
                                <fieldset v-if="line.isNoodle" class="co-spicy">
                                    <legend>Độ cay</legend>
                                    <button v-for="level in spiceLevels" :key="level.value" type="button"
                                        class="co-spicy-chip" :class="{ active: line.spicyLevel === level.value }"
                                        :style="{ '--chip': level.color }"
                                        :aria-pressed="line.spicyLevel === level.value"
                                        @click="line.spicyLevel = level.value">
                                        {{ level.label }}
                                    </button>
                                </fieldset>
                            </div>
                        </div>
                        <label class="co-note">
                            Ghi chú đơn
                            <input v-model.trim="note" maxlength="500" placeholder="Ví dụ: ít cay, lấy sau 15 phút…" />
                        </label>
                        <div class="co-total">
                            <span>Tổng cộng</span>
                            <strong>{{ formatVND(cartTotal) }}</strong>
                        </div>
                        <p class="co-hint">Không áp voucher. Khách chỉ tích điểm theo số điện thoại. Đơn mang đi.</p>
                    </section>
                </div>

                <p v-if="error" class="co-error" role="alert">{{ error }}</p>

                <footer class="co-footer">
                    <button type="button" :disabled="busy" @click="close()">Huỷ</button>
                    <button type="button" class="co-primary" :disabled="busy || !cart.length || !menuReady" @click="save">
                        {{ busy ? 'Đang gửi bếp…' : 'Lưu và gửi bếp' }}
                    </button>
                </footer>
            </section>
        </div>
    </Teleport>
</template>

<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { fetchMenuItems } from '@/api/menu'
import { staffCounterOrders, type CounterCustomer } from '@/api/staff'
import type { MenuItemCard } from '@/types/home'
import { formatVND } from '@/composables/useStaffUtils'

const emit = defineEmits<{
    close: []
    saved: [{ orderId: number }]
}>()

interface CartLine {
    key: string
    menuItemId: number
    name: string
    price: number
    quantity: number
    spicyLevel: number
    isNoodle: boolean
}

const spiceLevels = [
    { value: 0, label: 'Không cay', color: '#22C55E' },
    { value: 1, label: 'Cấp 1', color: '#FFB000' },
    { value: 2, label: 'Cấp 2', color: '#FF7A00' },
    { value: 3, label: 'Cấp 3', color: '#FF7A00' },
    { value: 4, label: 'Cấp 4', color: '#E83A14' },
    { value: 5, label: 'Cấp 5', color: '#E83A14' },
    { value: 6, label: 'Cấp 6', color: '#A80F17' },
    { value: 7, label: 'Cấp 7', color: '#A80F17' },
] as const

const menu = ref<MenuItemCard[]>([])
const menuLoading = ref(false)
const menuReady = ref(false)
const search = ref('')
const cart = ref<CartLine[]>([])
const phone = ref('')
const customer = ref<CounterCustomer | null>(null)
const lookupDone = ref(false)
const lookingUp = ref(false)
const note = ref('')
const busy = ref(false)
const error = ref('')
/** Khoá chống tạo trùng: giữ nguyên cho tới khi đơn được tạo thành công. */
const clientRequestId = ref(newRequestId())

function newRequestId(): string {
    return typeof crypto !== 'undefined' && 'randomUUID' in crypto
        ? crypto.randomUUID()
        : `req-${Date.now()}-${Math.random().toString(36).slice(2, 10)}`
}

const filteredMenu = computed(() => {
    const keyword = search.value.trim().toLocaleLowerCase('vi')
    return menu.value.filter((m) => !keyword || m.name.toLocaleLowerCase('vi').includes(keyword)).slice(0, 80)
})
const cartTotal = computed(() => cart.value.reduce((sum, line) => sum + line.price * line.quantity, 0))

onMounted(async () => {
    menuLoading.value = true
    try {
        const res = await fetchMenuItems({ category: null, search: '', size: null, min_price: null, max_price: null, sort: 'default' }, 1, 200)
        menu.value = res.data
        menuReady.value = true
    } catch {
        error.value = 'Không tải được thực đơn. Vui lòng thử lại.'
    } finally {
        menuLoading.value = false
    }
})

/** Món mì cay mới cần chọn độ cay (theo tên hoặc nhóm mì). */
function isNoodleItem(item: MenuItemCard): boolean {
    return /(^|\s)mì(\s|$)/iu.test(item.name) || (item.category_slug || '').startsWith('mi-')
}

function addToCart(item: MenuItemCard) {
    const isNoodle = isNoodleItem(item)
    const spicy = isNoodle ? 0 : 0
    const existing = cart.value.find((line) => line.menuItemId === item.id && line.spicyLevel === spicy)
    if (existing) {
        existing.quantity += 1
        return
    }
    cart.value.push({
        key: `${item.id}-${spicy}-${Date.now()}-${cart.value.length}`,
        menuItemId: item.id,
        name: item.name,
        price: item.price,
        quantity: 1,
        spicyLevel: spicy,
        isNoodle,
    })
}

function increase(index: number) {
    const line = cart.value[index]
    if (line) line.quantity += 1
}

function decrease(index: number) {
    const line = cart.value[index]
    if (!line) return
    if (line.quantity <= 1) {
        cart.value.splice(index, 1)
    } else {
        line.quantity -= 1
    }
}

async function lookup() {
    if (!phone.value) return
    lookingUp.value = true
    error.value = ''
    try {
        customer.value = await staffCounterOrders.lookupCustomer(phone.value)
        lookupDone.value = true
    } catch {
        error.value = 'Không tra cứu được số điện thoại.'
    } finally {
        lookingUp.value = false
    }
}

function clearCustomer() {
    customer.value = null
    lookupDone.value = false
    phone.value = ''
}

async function save() {
    if (busy.value || !cart.value.length) return
    busy.value = true
    error.value = ''
    try {
        const result = await staffCounterOrders.create({
            client_request_id: clientRequestId.value,
            phone: customer.value?.phone ?? (phone.value || null),
            note: note.value || null,
            items: cart.value.map((line) => ({
                menu_item_id: line.menuItemId,
                quantity: line.quantity,
                spicy_level: line.isNoodle ? line.spicyLevel : undefined,
            })),
        })
        emit('saved', { orderId: result.order.id })
        emit('close')
    } catch (e: any) {
        const errors = e?.response?.data?.errors
        error.value = (errors ? Object.values(errors).flat()[0] : e?.response?.data?.message) as string || 'Không tạo được đơn. Vui lòng thử lại.'
    } finally {
        busy.value = false
    }
}

function close() {
    if (busy.value) return
    emit('close')
}
</script>

<style scoped>
.co-overlay { position: fixed; inset: 0; background: rgba(17, 17, 17, 0.55); backdrop-filter: blur(3px); z-index: var(--z-modal); display: flex; align-items: center; justify-content: center; padding: 20px; font-family: var(--font-family-base); }
.co-dialog { background: var(--color-surface); border-radius: var(--radius-xl); box-shadow: var(--shadow-xl); width: min(1080px, 100%); height: min(760px, 92vh); display: flex; flex-direction: column; overflow: hidden; }
.co-header { display: flex; justify-content: space-between; align-items: center; padding: 16px 24px; background: var(--color-gray-50); border-bottom: 1px solid var(--color-gray-200); flex-shrink: 0; }
.co-header h2 { margin: 2px 0 0; font-size: 20px; color: var(--color-charcoal-black); }
.co-eyebrow { font-size: 11px; font-weight: 600; text-transform: uppercase; letter-spacing: .5px; color: var(--color-gray-400); }
.co-close { border: none; background: var(--color-gray-100); border-radius: 50%; width: 34px; height: 34px; cursor: pointer; font-size: 15px; color: var(--color-gray-500); }
.co-body { display: grid; grid-template-columns: minmax(0, 1.15fr) minmax(0, 1fr); gap: 20px; padding: 18px 24px; overflow: hidden; flex: 1; min-height: 0; }
.co-col { display: flex; flex-direction: column; gap: 16px; min-height: 0; }
.co-block { display: flex; flex-direction: column; gap: 10px; min-width: 0; min-height: 0; }
.co-block--menu { flex: 1; min-height: 0; }
.co-block h3 { margin: 0; font-size: 13px; text-transform: uppercase; letter-spacing: .3px; color: var(--color-gray-500); display: flex; align-items: center; gap: 8px; }
.co-count { font-size: 11px; text-transform: none; letter-spacing: 0; background: var(--color-gray-100); color: var(--color-gray-600, #52525B); padding: 2px 8px; border-radius: 999px; }
.co-phone-row { display: flex; gap: 8px; }
input { border: 1.5px solid var(--color-gray-300); border-radius: var(--radius-md); padding: 9px 12px; font: inherit; font-size: 13px; min-width: 0; width: 100%; background: #fff; color: var(--color-charcoal-black); }
input:focus-visible { outline: none; border-color: var(--color-chili-red); box-shadow: 0 0 0 3px rgba(215, 25, 32, .1); }
button { border: 1.5px solid var(--color-gray-300); background: var(--color-surface); border-radius: var(--radius-md); padding: 9px 14px; font: inherit; font-size: 13px; font-weight: 500; color: var(--color-gray-700); cursor: pointer; }
button:disabled { opacity: .5; cursor: not-allowed; }
.co-customer { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; margin: 0; padding: 10px 12px; border-radius: var(--radius-md); background: var(--color-success-bg); font-size: 13px; }
.co-customer span { color: var(--color-gray-500); }
.co-link { border: none; background: none; padding: 0; color: var(--color-chili-red); font-size: 12px; text-decoration: underline; cursor: pointer; }
.co-hint { margin: 0; font-size: 12px; color: var(--color-gray-400); }
.co-menu { display: flex; flex-direction: column; gap: 6px; overflow-y: auto; min-height: 0; flex: 1; padding-right: 4px; }
.co-menu-item { display: flex; align-items: center; gap: 10px; text-align: left; padding: 6px 10px 6px 6px; flex-shrink: 0; }
.co-menu-item img { width: 44px; height: 44px; border-radius: 8px; object-fit: cover; flex-shrink: 0; }
.co-menu-info { display: flex; flex-direction: column; flex: 1; min-width: 0; }
.co-menu-info strong { font-size: 13px; color: var(--color-charcoal-black); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.co-menu-info small { font-size: 11px; color: var(--color-gray-400); }
.co-menu-price { font-size: 13px; font-weight: 600; color: var(--color-chili-red); white-space: nowrap; font-variant-numeric: tabular-nums; }
.co-cart { border-left: 1px solid var(--color-gray-100); padding-left: 20px; }
.co-cart-lines { display: flex; flex-direction: column; gap: 8px; overflow-y: auto; min-height: 0; flex: 1; padding-right: 4px; }
.co-cart-line { border: 1px solid var(--color-gray-200); border-radius: var(--radius-md); padding: 10px 12px; display: flex; flex-direction: column; gap: 8px; }
.co-cart-head { display: flex; align-items: center; gap: 10px; }
.co-cart-name { flex: 1; min-width: 0; display: flex; flex-direction: column; }
.co-cart-name strong { font-size: 13px; color: var(--color-charcoal-black); }
.co-cart-name small { font-size: 11px; color: var(--color-gray-400); }
.co-qty { display: flex; align-items: center; gap: 4px; }
.co-qty button { padding: 2px 8px; font-size: 13px; }
.co-qty span { min-width: 20px; text-align: center; font-weight: 600; font-variant-numeric: tabular-nums; }
.co-line-total { font-size: 13px; white-space: nowrap; font-variant-numeric: tabular-nums; }
.co-spicy { border: none; margin: 0; padding: 0; display: flex; flex-wrap: wrap; gap: 4px; }
.co-spicy legend { font-size: 11px; font-weight: 600; color: var(--color-gray-500); margin-bottom: 4px; }
.co-spicy-chip { padding: 3px 9px; font-size: 11px; border-radius: 999px; border: 1.5px solid var(--color-gray-200); background: #fff; color: var(--color-gray-600, #52525B); }
.co-spicy-chip.active { border-color: var(--chip); background: color-mix(in srgb, var(--chip) 14%, white); color: var(--chip); font-weight: 700; }
.co-note { display: flex; flex-direction: column; gap: 6px; font-size: 12px; font-weight: 600; color: var(--color-gray-500); }
.co-total { display: flex; justify-content: space-between; align-items: center; padding: 12px 14px; background: var(--color-gray-50); border-radius: var(--radius-md); font-size: 14px; }
.co-total strong { font-size: 20px; color: var(--color-chili-red); font-variant-numeric: tabular-nums; }
.co-error { margin: 0 24px; padding: 10px 12px; border-radius: var(--radius-md); background: var(--color-error-bg, #FEF2F2); color: var(--color-error, #B91C1C); font-size: 13px; }
.co-footer { display: flex; justify-content: flex-end; gap: 10px; padding: 14px 24px; background: var(--color-gray-50); border-top: 1px solid var(--color-gray-200); flex-shrink: 0; }
.co-primary { background: var(--color-chili-red); border-color: var(--color-chili-red); color: #fff; font-weight: 700; min-width: 180px; }
.co-primary:hover:not(:disabled) { background: var(--color-dark-red); border-color: var(--color-dark-red); }
@media (max-width: 860px) {
    .co-body { grid-template-columns: 1fr; overflow-y: auto; }
    .co-block--menu { flex: none; }
    .co-menu { max-height: 240px; }
    .co-cart { border-left: none; padding-left: 0; border-top: 1px solid var(--color-gray-100); padding-top: 16px; }
    .co-overlay { padding: 8px; align-items: flex-end; }
    .co-dialog { border-radius: var(--radius-xl) var(--radius-xl) 0 0; height: min(860px, 95vh); }
}
@media (prefers-reduced-motion: reduce) { * { transition: none !important; } }
</style>
