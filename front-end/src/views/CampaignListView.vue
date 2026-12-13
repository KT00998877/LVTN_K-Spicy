<script setup lang="ts">
import { onMounted, ref } from 'vue'
import NavbarHome from '@/components/home/NavbarHome.vue'
import FooterHome from '@/components/home/FooterHome.vue'
import CampaignVoucherShelf from '@/components/customer/CampaignVoucherShelf.vue'
import { usePublicCampaignsStore } from '@/stores/publicCampaigns'
import OfferListRow from '@/components/customer/OfferListRow.vue'
import { listPublicComboOffers } from '@/api/campaign'
import type { PublicComboOffer } from '@/types/campaign'
import { offerScheduleHours } from '@/utils/offerSchedule'

const store = usePublicCampaignsStore()
const combos = ref<PublicComboOffer[]>([])
const combosLoading = ref(false)
const combosError = ref('')
function reload() { void store.loadList({ without_voucher: true }) }
async function loadCombos() {
    combosLoading.value = true
    combosError.value = ''
    try { combos.value = await listPublicComboOffers() }
    catch { combosError.value = 'Chưa tải được ưu đãi combo.' }
    finally { combosLoading.value = false }
}
onMounted(() => { reload(); void loadCombos() })
</script>

<template>
    <NavbarHome />
    <main id="main-content" class="campaign-list">
        <div class="campaign-container">
            <header class="page-heading">
                <h1>Ưu đãi</h1>
                <div class="heading-aside">
                    <p>Những cuộc hẹn ngon hơn cùng Kspicy.</p>
                </div>
            </header>
            <CampaignVoucherShelf />
            <section v-if="store.loading || store.error || store.rows.length" class="campaign-stories" aria-labelledby="campaign-stories-title">
                <div class="stories-heading"><h2 id="campaign-stories-title">Chương trình ưu đãi</h2><p>Các chương trình đang diễn ra</p></div>
                <p v-if="store.loading" class="state" role="status">Đang cập nhật chương trình ưu đãi…</p>
                <div v-else-if="store.error" class="state" role="alert"><p>{{ store.error }}</p><button type="button" class="page-button" @click="reload">Thử lại</button></div>
                <div v-else-if="!store.rows.length" class="state"><p>Kspicy đang chuẩn bị những ưu đãi mới. Hẹn bạn quay lại nhé!</p><RouterLink class="page-button" to="/thuc-don">Khám phá thực đơn</RouterLink></div>
                <template v-else>
                    <OfferListRow v-for="campaign in store.rows" :key="campaign.id" :title="campaign.name" :image="campaign.cover_image_url" logo-fallback :description="campaign.description" :hours="campaign.application_hours" :starts-at="campaign.starts_at" :ends-at="campaign.ends_at" :to="{ name: 'campaign-detail', params: { slug: campaign.slug } }" />
                </template>
                <nav v-if="store.meta.last_page > 1" class="pagination" aria-label="Trang chương trình ưu đãi">
                    <button class="page-button" :disabled="store.loading || store.meta.current_page <= 1" @click="store.loadList({ page: store.meta.current_page - 1, without_voucher: true })">Trước</button>
                    <span>Trang {{ store.meta.current_page }} / {{ store.meta.last_page }}</span>
                    <button class="page-button" :disabled="store.loading || store.meta.current_page >= store.meta.last_page" @click="store.loadList({ page: store.meta.current_page + 1, without_voucher: true })">Sau</button>
                </nav>
            </section>
            <section class="combo-offers" aria-labelledby="combo-offers-title">
                <div class="stories-heading"><h2 id="combo-offers-title">Ưu đãi combo</h2></div>
                <p v-if="combosLoading" role="status">Đang tải combo…</p>
                <p v-else-if="combosError" role="alert">{{ combosError }} <button type="button" class="page-button" @click="loadCombos">Thử lại</button></p>
                <p v-else-if="!combos.length">Chưa có combo ưu đãi đang áp dụng.</p>
                <OfferListRow v-for="combo in combos" v-else :key="combo.id"
                    :title="`${combo.title} · ${combo.combo_price_formatted}`"
                    :image="combo.main_item.image_url || combo.suggested_item.image_url"
                    :description="combo.message" :hours="offerScheduleHours(combo.starts_at, combo.ends_at)"
                    :starts-at="combo.starts_at" :ends-at="combo.ends_at"
                    :to="{ name: 'menu-item-detail', params: { slug: combo.main_item.slug }, query: { combo: combo.id } }" />
            </section>
        </div>
    </main>
    <FooterHome />
</template>

<style scoped>

.campaign-list { --promo-accent: #ae1824; --promo-link: #ae1824; --promo-accent-hover: #88131c; --promo-on-accent: #fff8ee; --promo-feature-bg: #f3e8db; --promo-feature-text: #35211c; --promo-feature-muted: #69534b; min-height: 65vh; padding-block: var(--navbar-height, 72px) 64px; background: var(--color-cream); color: var(--color-text); font-family: var(--font-display); }
:global(:root[data-theme='dark']) .campaign-list { --promo-link: #ff9a8a; --promo-feature-bg: #35272a; --promo-feature-text: #f5edeb; --promo-feature-muted: #cab8b5; }
.campaign-container { max-width: 1200px; padding-inline: 24px; margin-inline: auto; }
.page-heading { display: flex; align-items: flex-end; justify-content: space-between; gap: 28px; padding-block: 44px 30px; border-bottom: 1px solid var(--color-border); }
h1 { margin: 0; font-size: clamp(36px, 5.5vw, 66px); line-height: 1.12; font-weight: 850; letter-spacing: -.055em; color: var(--promo-link); }
.heading-aside { padding-bottom: 4px; }
.heading-aside p { margin: 0 0 18px; color: var(--color-text-muted); font-size: 16px; }
.stories-heading { display: flex; justify-content: space-between; align-items: baseline; gap: 16px; margin-bottom: 22px; }
.stories-heading h2 { margin: 0; font-size: clamp(24px, 3vw, 32px); line-height: 1.25; letter-spacing: -.04em; font-weight: 800; }
.stories-heading p { margin: 0; font-size: 16px; color: var(--color-text-muted); }
.combo-offers { margin-top: 48px; }
.state { min-height: 180px; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 16px; text-align: center; }
.state p { margin: 0; }
.page-button { display: inline-flex; justify-content: center; padding: 12px 20px; background: var(--color-surface); border: 1px solid var(--color-border); border-radius: 10px; font: 650 16px/1.4 var(--font-display); color: var(--color-text); cursor: pointer; text-decoration: none; }
.page-button:hover:not(:disabled) { color: var(--promo-link); }
.page-button:disabled { opacity: .5; cursor: default; }
.pagination { display: flex; align-items: center; justify-content: center; gap: 16px; margin-top: 36px; }
:is(a, button):focus-visible { outline: 3px solid var(--promo-link); outline-offset: 4px; }
@media(max-width: 800px) { .page-heading { display: block; } .heading-aside { margin-top: 24px; } .heading-aside p { display: none; }  }
@media(max-width: 560px) { .campaign-container { padding-inline: 16px; } .page-heading { padding-top: 28px; } .stories-heading { display: block; } .stories-heading p { margin-top: 8px; }  .pagination { gap: 8px; font-size: 14px; } }

</style>
