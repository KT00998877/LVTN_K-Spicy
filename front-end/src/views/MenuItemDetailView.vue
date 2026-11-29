<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { fetchMenuItemBySlug } from '@/api/menu'
import FooterHome from '@/components/home/FooterHome.vue'
import NavbarHome from '@/components/home/NavbarHome.vue'
import ReviewSection from '@/components/review/ReviewSection.vue'
import ComboReviews from '@/components/menu/ComboReviews.vue'
import FoodDetailModal from '@/components/menu/FoodDetailModal.vue'
import { useCartStore } from '@/stores/cart'
import { useAuthStore } from '@/stores/auth'
import { imageUrl } from '@/utils/image'
import '@/components/home/home.css'

const route = useRoute()
const router = useRouter()
const cartStore = useCartStore()
const authStore = useAuthStore()
const slug = computed(() => String(route.params.slug ?? ''))
const comboId = computed(() => Number(route.query.combo))
const wantsCombo = computed(() => route.query.combo !== undefined)
const item = ref<Awaited<ReturnType<typeof fetchMenuItemBySlug>> | null>(null)
const combo = computed(() => wantsCombo.value
    ? item.value?.suggestions?.find(suggestion => suggestion.id === comboId.value) ?? null
    : null)
const showBuyModal = ref(false)
const buyError = ref('')
const loading = ref(true)
const notFound = ref(false)
const retry = ref(0)

watch([slug, retry], async ([value], _previous, onCleanup) => {
    let active = true
    onCleanup(() => { active = false })
    item.value = null
    notFound.value = false
    loading.value = true
    try {
        const detail = await fetchMenuItemBySlug(value)
        if (active) item.value = detail
    } catch (error) {
        if (active) notFound.value = (error as { response?: { status?: number } })?.response?.status === 404
    } finally {
        if (active) loading.value = false
    }
}, { immediate: true })

async function addCombo(payload: {
    main: { menu_item_id: number; quantity: number; spicy_level: number; note: string; topping_ids: number[] }
    suggestion_id: number
}) {
    if (!authStore.isAuthenticated) {
        showBuyModal.value = false
        await router.push({ name: 'login', query: { redirect: route.fullPath } })
        return
    }
    buyError.value = ''
    if (!await cartStore.addCombo(payload.main, payload.suggestion_id)) {
        buyError.value = cartStore.error ?? 'Không thêm được combo vào giỏ. Vui lòng thử lại.'
    } else {
        showBuyModal.value = false
    }
}
</script>

<template>
    <NavbarHome />
    <main class="dish-page hp-container">
        <RouterLink class="dish-back" :to="{ name: 'menu' }">← Thực đơn</RouterLink>
        <p v-if="loading" role="status">Đang tải chi tiết…</p>
        <template v-else-if="item && (!wantsCombo || combo)">
            <div class="dish-intro" :class="{ 'dish-intro--combo': combo }">
                <div class="dish-photos">
                    <img class="dish-photo" :src="imageUrl(item.image_url)" :alt="item.name" />
                    <img v-if="combo?.suggested_item.image_url" class="dish-photo" :src="imageUrl(combo.suggested_item.image_url)" :alt="combo.suggested_item.name" />
                </div>
                <div class="dish-copy">
                    <p class="dish-category">{{ combo ? 'Combo món và nước' : item.category_name }}</p>
                    <h1>{{ combo?.title ?? item.name }}</h1>
                    <p v-if="combo" class="dish-description">Gồm 1 {{ item.name }} và 1 {{ combo.suggested_item.name }}.</p>
                    <p class="dish-price">{{ combo?.combo_price_formatted ?? item.price_formatted }}</p>
                    <p v-if="combo" class="dish-saving">Giá mua riêng {{ combo.original_price_formatted }} · Tiết kiệm {{ combo.saving_formatted }}</p>
                    <p v-if="!item.is_available" class="dish-availability">{{ item.sold_out_reason || 'Món đang tạm hết' }}</p>
                    <p v-if="item.description" class="dish-description">{{ item.description }}</p>
                    <p v-if="combo?.message" class="dish-description">{{ combo.message }}</p>
                    <button v-if="combo" type="button" class="dish-buy" :disabled="!item.is_available || !combo.suggested_item.is_available" @click="showBuyModal = true">Tùy chọn và thêm combo vào giỏ</button>
                    <p v-if="buyError" role="alert">{{ buyError }}</p>
                </div>
            </div>
            <ComboReviews v-if="combo" :key="combo.id" :combo-id="combo.id" />
            <ReviewSection v-else :key="item.id" :menu-item="item" />
        </template>
        <p v-else-if="item && wantsCombo" role="status">Không tìm thấy combo này.</p>
        <p v-else-if="notFound" role="status">Không tìm thấy món này.</p>
        <div v-else>
            <p role="alert">Không tải được chi tiết món.</p>
            <button type="button" class="hp-btn hp-btn-outline" @click="retry++">Thử lại</button>
        </div>
    </main>
    <FooterHome />
    <FoodDetailModal
        v-if="item && combo"
        v-model:visible="showBuyModal"
        :menu-item="{ ...item, description: item.description ?? undefined, default_spicy: item.spicy_level }"
        :combo-suggestion-id="combo.id"
        :loading="cartStore.loadingItem"
        @add-combo="addCombo"
    />
</template>

<style scoped>
.dish-page { max-width: 1120px; min-height: 55vh; padding-block: 32px 72px; }
.dish-back { display: inline-block; margin-bottom: 24px; color: var(--color-chili-red); font-weight: 700; }
.dish-intro {
    display: grid;
    grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
    gap: clamp(24px, 5vw, 64px);
    align-items: center;
    margin-bottom: 36px;
    padding-bottom: 36px;
    border-bottom: 1px solid var(--color-gray-200);
}
.dish-photo { display: block; width: 100%; aspect-ratio: 4 / 3; object-fit: cover; border-radius: var(--radius-lg); }
.dish-photos { display: grid; grid-template-columns: 1fr; gap: 12px; }
.dish-intro--combo .dish-photos { grid-template-columns: repeat(2, minmax(0, 1fr)); }
.dish-intro--combo .dish-photo { aspect-ratio: 1 / 1; }
.dish-saving { margin-top: 8px; color: var(--color-gray-600); }
.dish-buy { margin-top: 24px; padding: 14px 22px; border: 0; border-radius: var(--radius-md); background: var(--color-chili-red); color: #fff; font-weight: 700; cursor: pointer; }
.dish-buy:disabled { opacity: .55; cursor: not-allowed; }
.dish-copy h1 { margin: 6px 0 12px; font-size: clamp(28px, 4vw, 44px); line-height: 1.15; }
.dish-category { font-weight: 600; color: var(--color-gray-600); }
.dish-price { color: var(--color-chili-red); font-size: 24px; font-weight: 800; }
.dish-description { margin-top: 16px; line-height: 1.7; white-space: pre-line; }
.dish-availability { margin-top: 8px; font-weight: 600; }
@media (max-width: 700px) {
    .dish-page { padding-block: 20px 48px; }
    .dish-intro { grid-template-columns: 1fr; gap: 20px; margin-bottom: 24px; padding-bottom: 24px; }
    .dish-intro--combo .dish-photos { gap: 8px; }
}
</style>
