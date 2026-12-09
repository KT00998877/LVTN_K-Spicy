<script setup lang="ts">
import { defineAsyncComponent, onMounted } from 'vue'
import { storeToRefs } from 'pinia'
import { useHomeStore } from '@/stores/home'
import { useCartStore } from '@/stores/cart'
import { useRealtimeRefresh } from '@/composables/useRealtimeRefresh'

import NavbarHome from '@/components/home/NavbarHome.vue'
import HeroSection from '@/components/home/HeroSection.vue'
import UiLazySection from '@/components/ui/UiLazySection.vue'
import FooterHome from '@/components/home/FooterHome.vue'
import HomeLoading from '@/components/home/HomeLoading.vue'
import PromoBanner from '@/components/customer/PromoBanner.vue'

const CategoriesSection = defineAsyncComponent(() => import('@/components/home/CategoriesSection.vue'))
const FeaturedSection = defineAsyncComponent(() => import('@/components/home/FeaturedSection.vue'))
const SpicyLevelSection = defineAsyncComponent(() => import('@/components/home/SpicyLevelSection.vue'))
const ComboPromotionSection = defineAsyncComponent(() => import('@/components/home/ComboPromotionSection.vue'))
const MenuDiscoverySection = defineAsyncComponent(() => import('@/components/home/MenuDiscoverySection.vue'))
const RestaurantStorySection = defineAsyncComponent(() => import('@/components/home/RestaurantStorySection.vue'))
const ReservationCtaSection = defineAsyncComponent(() => import('@/components/home/ReservationCtaSection.vue'))
const FoodDetailModal = defineAsyncComponent(() => import('@/components/menu/FoodDetailModal.vue'))

import '@/components/home/home.css'

const store = useHomeStore()
const cart = useCartStore()
const { loading, error, isReady } = storeToRefs(store)

onMounted(() => {
    store.load(true)
})
useRealtimeRefresh(() => Promise.all([store.load(true, true), cart.refreshModalItem()]), () => !store.loading, 15000)
</script>

<template>
    <NavbarHome />
    <main>
        <HeroSection />
        <HomeLoading
            :loading="loading && !isReady"
            :error="error"
            @retry="store.refresh()"
        />
        <UiLazySection><CategoriesSection /></UiLazySection>
        <section class="promo-strip">
            <PromoBanner />
        </section>
        <UiLazySection><FeaturedSection /></UiLazySection>
        <UiLazySection><ComboPromotionSection /></UiLazySection>
        <UiLazySection><SpicyLevelSection /></UiLazySection>
        <UiLazySection><MenuDiscoverySection /></UiLazySection>
        <UiLazySection><RestaurantStorySection /></UiLazySection>
        <UiLazySection><ReservationCtaSection /></UiLazySection>
    </main>
    <FooterHome />
    <FoodDetailModal
        v-if="cart.modalVisible"
        v-model:visible="cart.modalVisible"
        :menu-item="cart.modalMenuItem"
        :loading="cart.loadingItem"
        :error="cart.error"
        @submit="cart.addItem"
        @add-combo="payload => cart.addCombo(payload.main, payload.suggestion_id)"
    />
</template>

<style scoped>
main {
    min-height: 100vh;
}

/* Banner ưu đãi: dải nền kem để nổi lên nhưng không cạnh tranh với hero. */
.promo-strip {
    max-width: 1240px;
    margin: 0 auto;
    padding: 28px 20px 8px;
}
</style>
