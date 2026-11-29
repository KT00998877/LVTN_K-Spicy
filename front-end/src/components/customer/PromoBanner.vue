<script setup lang="ts">
/**
 * PromoBanner — banner ưu đãi kiểu ShopeeFood (Phase 1).
 *
 * Mỗi banner hiện tên chiến dịch, nội dung, mã voucher trong khung viền đứt
 * và nút sao chép. Nếu chưa có ảnh banner thì dùng gradient theo màu nhấn
 * (accent_color) — sau này quản lý chỉ cần thay URL ảnh trong Manager.
 */
import { computed, onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import axios from 'axios'
import { claimPromotion, fetchFeaturedPromotions, type FeaturedPromotion } from '@/api/promotions'
import { useAuthStore } from '@/stores/auth'
import { useRealtimeRefresh } from '@/composables/useRealtimeRefresh'

const router = useRouter()
const authStore = useAuthStore()
const promos = ref<FeaturedPromotion[]>([])
const loading = ref(true)
const activeIndex = ref(0)
const copyState = ref<Record<number, 'idle' | 'copied' | 'failed'>>({})
const claimState = ref<Record<number, 'idle' | 'loading' | 'claimed'>>({})
const claimErrors = ref<Record<number, string>>({})

const active = computed<FeaturedPromotion | null>(() => promos.value[activeIndex.value] ?? null)

async function refreshPromos() {
    try {
        const updatedPromos = await fetchFeaturedPromotions()
        const activeId = active.value?.id
        promos.value = updatedPromos
        activeIndex.value = Math.max(0, updatedPromos.findIndex(promo => promo.id === activeId))
    } catch {
        // Giữ banner đang hiển thị khi lần làm mới tạm thời thất bại.
    } finally {
        loading.value = false
    }
}

onMounted(refreshPromos)
useRealtimeRefresh(refreshPromos, () => !loading.value, 10000)

function changePromo(direction: -1 | 1) {
    const count = promos.value.length
    activeIndex.value = (activeIndex.value + direction + count) % count
}

async function copyCode(code: string, promoId: number) {
    try {
        await navigator.clipboard.writeText(code)
        copyState.value = { ...copyState.value, [promoId]: 'copied' }
    } catch {
        copyState.value = { ...copyState.value, [promoId]: 'failed' }
    }
    setTimeout(() => {
        copyState.value = { ...copyState.value, [promoId]: 'idle' }
    }, 2200)
}

async function claim(promo: FeaturedPromotion): Promise<void> {
    if (!authStore.isAuthenticated) {
        await router.push({ name: 'login', query: { redirect: router.currentRoute.value.fullPath } })
        return
    }
    if (claimState.value[promo.id] === 'loading') return

    claimErrors.value = { ...claimErrors.value, [promo.id]: '' }
    claimState.value = { ...claimState.value, [promo.id]: 'loading' }
    try {
        const claimed = await claimPromotion(promo.id)
        claimState.value = { ...claimState.value, [promo.id]: 'claimed' }
        await copyCode(claimed.voucher_code, promo.id)
    } catch (error) {
        claimState.value = { ...claimState.value, [promo.id]: 'idle' }
        const message = axios.isAxiosError(error)
            ? error.response?.data?.errors?.promotion?.[0] ?? error.response?.data?.message ?? 'Không thể nhận ưu đãi.'
            : 'Không thể nhận ưu đãi.'
        claimErrors.value = { ...claimErrors.value, [promo.id]: message }
    }
}
</script>

<template>
    <section v-if="loading" class="promo-banner promo-banner--skeleton" aria-hidden="true" />

    <section
        v-else-if="active"
        class="promo-banner"
        :style="{ '--promo-accent': active.accent_color || '#E83A14' }"
        aria-label="Ưu đãi đang chạy"
    >
        <div
            class="promo-visual"
            :style="active.banner_image_url
                ? { backgroundImage: `url(${active.banner_image_url})` }
                : undefined"
        >
            <img v-if="!active.banner_image_url" class="promo-logo" src="/logo/logo.png" alt="Logo K-SPICY" />
            <span v-if="active.discount_label" class="promo-discount">{{ active.discount_label }}</span>
        </div>

        <div class="promo-body">
            <p class="promo-kicker">Ưu đãi đặc biệt</p>
            <h3 class="promo-title">{{ active.name }}</h3>
            <p class="promo-message">{{ active.message }}</p>

            <div class="promo-code-row">
                <code class="promo-code">{{ active.voucher_code }}</code>
                <button
                    class="promo-copy"
                    type="button"
                    :aria-label="`Sao chép mã ${active.voucher_code}`"
                    @click="copyCode(active.voucher_code, active.id)"
                >
                    {{ copyState[active.id] === 'copied' ? 'Đã sao chép' : copyState[active.id] === 'failed' ? 'Thử lại' : 'Sao chép mã' }}
                </button>
            </div>

            <div class="promo-actions">
                <button class="promo-cta" type="button" :disabled="claimState[active.id] === 'loading'" @click="claim(active)">
                    {{ claimState[active.id] === 'loading' ? 'Đang nhận…' : claimState[active.id] === 'claimed' ? 'Đã nhận mã' : active.cta_text || 'Nhận ưu đãi' }}
                </button>
                <div v-if="promos.length > 1" class="promo-navigation" role="group" aria-label="Chuyển ưu đãi">
                    <button type="button" aria-label="Ưu đãi trước" @click="changePromo(-1)">
                        <span class="promo-chevron promo-chevron--previous" aria-hidden="true" />
                        Trước
                    </button>
                    <span class="promo-position" role="status" aria-atomic="true">
                        <span aria-hidden="true">{{ activeIndex + 1 }}/{{ promos.length }}</span>
                        <span class="promo-sr-only">Ưu đãi {{ activeIndex + 1 }} trên {{ promos.length }}. {{ active.name }}</span>
                    </span>
                    <button type="button" aria-label="Ưu đãi tiếp theo" @click="changePromo(1)">
                        Tiếp
                        <span class="promo-chevron" aria-hidden="true" />
                    </button>
                </div>
            </div>
            <p v-if="claimErrors[active.id]" class="promo-error" role="alert">{{ claimErrors[active.id] }}</p>
        </div>
    </section>
</template>

<style scoped>
.promo-banner {
    position: relative;
    display: grid;
    grid-template-columns: minmax(120px, 34%) 1fr;
    gap: 0;
    overflow: hidden;
    border-radius: 16px;
    background: var(--promo-accent, #e83a14);
    color: #fff;
}

.promo-banner--skeleton {
    min-height: 150px;
    background: linear-gradient(90deg, #f0ece7 25%, #f7f4f1 50%, #f0ece7 75%);
    background-size: 200% 100%;
    animation: shimmer 1.4s infinite;
}
@keyframes shimmer {
    from { background-position: 200% 0; }
    to { background-position: -200% 0; }
}

.promo-visual {
    position: relative;
    min-height: 150px;
    background-color: rgba(0, 0, 0, 0.14);
    background-size: cover;
    background-position: center;
}
.promo-visual::after {
    content: '';
    position: absolute;
    inset: 0;
    background: linear-gradient(100deg, rgba(0, 0, 0, 0.25), transparent 70%);
}
.promo-logo {
    position: absolute;
    top: 50%;
    left: 50%;
    z-index: 1;
    width: min(42%, 132px);
    max-height: 72%;
    object-fit: contain;
    transform: translate(-50%, -50%);
    filter: drop-shadow(0 5px 12px rgba(0, 0, 0, 0.18));
}

.promo-discount {
    position: absolute;
    top: 12px;
    left: 12px;
    z-index: 1;
    padding: 5px 10px;
    border-radius: 8px;
    background: #fff;
    color: var(--promo-accent, #e83a14);
    font-size: 14px;
    font-weight: 800;
    box-shadow: 0 2px 8px rgba(0, 0, 0, 0.18);
}

.promo-body {
    display: flex;
    flex-direction: column;
    justify-content: center;
    gap: 8px;
    padding: 18px 20px;
}

.promo-kicker {
    margin: 0;
    font-size: 11px;
    font-weight: 700;
    letter-spacing: 0.12em;
    text-transform: uppercase;
    opacity: 0.85;
}

.promo-title {
    margin: 0;
    font-size: 20px;
    font-weight: 800;
    line-height: 1.2;
}

.promo-message {
    margin: 0;
    font-size: 14px;
    line-height: 1.45;
    opacity: 0.92;
}

.promo-code-row {
    display: flex;
    align-items: stretch;
    gap: 8px;
    margin-top: 4px;
    flex-wrap: wrap;
}

.promo-code {
    flex: 1 1 160px;
    min-width: 0;
    padding: 9px 12px;
    border: 2px dashed #fff;
    border-radius: 10px;
    background: rgba(255, 255, 255, 0.14);
    color: #fff;
    font-size: 15px;
    font-weight: 800;
    letter-spacing: 0.08em;
    text-align: center;
    overflow-wrap: anywhere;
}

.promo-copy {
    flex: 0 0 auto;
    min-height: 42px;
    padding: 10px 16px;
    border: 0;
    border-radius: 10px;
    background: #fff;
    color: var(--promo-accent, #e83a14);
    font-size: 14px;
    font-weight: 700;
    cursor: pointer;
}
.promo-copy:hover { filter: brightness(0.95); }

.promo-actions {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 8px 12px;
    margin-top: 2px;
}

.promo-cta {
    min-height: 42px;
    padding: 10px 20px;
    border: 0;
    border-radius: 10px;
    background: rgba(0, 0, 0, 0.22);
    color: #fff;
    font-size: 14px;
    font-weight: 700;
    cursor: pointer;
}
.promo-cta:hover { background: rgba(0, 0, 0, 0.32); }
.promo-cta:disabled { cursor: not-allowed; opacity: .65; }
.promo-error { margin: 0; color: #fff; font-size: 13px; font-weight: 700; }

.promo-navigation {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    margin-inline-start: auto;
    padding: 2px;
    border-radius: 12px;
    background: #fff5ee;
    color: var(--color-brand-ink, #861923);
}
.promo-navigation button {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 7px;
    min-width: 44px;
    min-height: 44px;
    padding: 0 10px;
    border: 0;
    border-radius: 10px;
    background: transparent;
    color: inherit;
    font: inherit;
    font-size: 0.875rem;
    font-weight: 700;
    cursor: pointer;
}
.promo-navigation button:hover { background: #f2ddd8; }
.promo-position {
    font-size: 0.875rem;
    font-weight: 700;
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
}
.promo-chevron {
    width: 7px;
    height: 7px;
    border: solid currentColor;
    border-width: 2px 2px 0 0;
    transform: rotate(45deg);
}
.promo-chevron--previous { transform: rotate(-135deg); }
.promo-sr-only {
    position: absolute;
    width: 1px;
    height: 1px;
    padding: 0;
    overflow: hidden;
    clip-path: inset(50%);
    white-space: nowrap;
}

button:focus-visible { outline: 3px solid #fff; outline-offset: 2px; }
.promo-navigation button:focus-visible { outline: 2px solid currentColor; outline-offset: -2px; }

@media (prefers-reduced-motion: reduce) {
    .promo-banner--skeleton { animation: none; }
}

@media (max-width: 560px) {
    .promo-banner { grid-template-columns: 1fr; }
    .promo-visual { min-height: 110px; }
    .promo-logo { width: 76px; max-height: 76px; }
    .promo-title { font-size: 18px; }
    .promo-body { padding: 16px; }
}
</style>
