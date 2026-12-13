<script setup lang="ts">
import { onMounted, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { listPublicVoucherOffers, savePublicCampaignVoucher } from '@/api/campaign'
import { fetchMyVouchers } from '@/api/promotions'
import { useAuthStore } from '@/stores/auth'
import type { PublicVoucherOffer } from '@/types/campaign'
import OfferListRow from '@/components/customer/OfferListRow.vue'
import { offerScheduleHours } from '@/utils/offerSchedule'

const auth = useAuthStore()
const route = useRoute()
const offers = ref<PublicVoucherOffer[]>([])
const saved = ref(new Set<string>())
const loading = ref(true)
const loadError = ref('')
const saveError = ref('')
const notice = ref('')
const saving = ref<number | null>(null)
async function load() {
    loading.value = true
    loadError.value = ''
    try { offers.value = await listPublicVoucherOffers() }
    catch { loadError.value = 'Chưa tải được mã giảm giá.' }
    finally { loading.value = false }
}

watch(() => auth.sessionRevision, async (revision) => {
    saved.value = new Set()
    notice.value = ''
    saveError.value = ''
    const token = auth.token
    if (!token) return
    try {
        const wallet = await fetchMyVouchers()
        if (auth.isCurrentSession(revision, token)) {
            saved.value = new Set([...saved.value, ...wallet.map(item => item.voucher_code)])
        }
    } catch { /* The save endpoint also accepts codes already in the wallet. */ }
}, { immediate: true })

async function save(offer: PublicVoucherOffer) {
    if (saving.value !== null) return
    const revision = auth.sessionRevision
    const token = auth.token
    if (!auth.isCurrentSession(revision, token)) return
    saving.value = offer.id
    saveError.value = ''
    notice.value = ''
    try {
        await savePublicCampaignVoucher(offer.campaign_slug, offer.id)
        if (auth.isCurrentSession(revision, token)) {
            saved.value.add(offer.code)
            notice.value = `Đã lưu mã ${offer.code} vào tài khoản.`
        }
    } catch (error) {
        if (auth.isCurrentSession(revision, token)) saveError.value = (error as { response?: { data?: { message?: string } } }).response?.data?.message || 'Chưa lưu được mã. Vui lòng thử lại.'
    } finally { saving.value = null }
}

onMounted(load)
</script>

<template>
    <section class="voucher-offers" aria-labelledby="voucher-offers-title">
        <h2 id="voucher-offers-title">Ưu đãi mã giảm giá</h2>
        <p v-if="loading" class="offer-state" role="status">Đang tải ưu đãi…</p>
        <p v-else-if="loadError" class="offer-state" role="alert">{{ loadError }} <button type="button" @click="load">Thử lại</button></p>
        <p v-else-if="!offers.length" class="offer-state">Các mã giảm giá mới sẽ được cập nhật tại đây.</p>
        <OfferListRow v-for="offer in offers" v-else :key="offer.id" :title="offer.campaign_name || offer.name"
            :image="offer.cover_image_url" logo-fallback :description="offer.description"
            :starts-at="offer.starts_at" :ends-at="offer.ends_at" :hours="offerScheduleHours(offer.starts_at, offer.ends_at)"
            :to="{ name: 'campaign-detail', params: { slug: offer.campaign_slug } }">
            <div class="save-row">
                <code>{{ offer.code }}</code>
                <RouterLink v-if="!auth.isAuthenticated" :to="{ name: 'login', query: { redirect: route.fullPath } }" class="save-button" :aria-label="`Đăng nhập để lưu mã ${offer.code}`">Lưu mã</RouterLink>
                <RouterLink v-else-if="saved.has(offer.code)" class="saved-link" :to="{ name: 'account', query: { tab: 'promotions' } }">Đã lưu ✓</RouterLink>
                <button v-else type="button" class="save-button" :disabled="saving !== null" :aria-label="`Lưu mã ${offer.code}`" @click="save(offer)">{{ saving === offer.id ? 'Đang lưu…' : 'Lưu mã' }}</button>
            </div>
        </OfferListRow>
        <p v-if="saveError" role="alert">{{ saveError }}</p>
        <p v-if="notice" role="status">{{ notice }}</p>
    </section>
</template>

<style scoped>
.voucher-offers { padding-block: 36px; }
h2 { margin: 0; font: 800 clamp(24px, 3vw, 32px)/1.3 var(--font-display); }
.offer-state { padding-block: 24px; color: var(--color-text-muted); }
.save-row { display: flex; flex-wrap: wrap; align-items: center; gap: 16px; margin-top: 16px; }
code { font-size: 16px; font-weight: 750; overflow-wrap: anywhere; }
.save-button { display: inline-flex; align-items: center; justify-content: center; min-height: 44px; padding: 10px 18px; border: 0; border-radius: 8px; background: var(--promo-accent); color: var(--promo-on-accent); font: 700 15px/1.5 var(--font-display); text-decoration: none; cursor: pointer; }
.save-button:hover { background: var(--promo-accent-hover); }
.save-button:disabled { opacity: .6; cursor: wait; }
.saved-link { color: var(--color-text); font-weight: 700; }
:is(a, button):focus-visible { outline: 3px solid var(--color-text); outline-offset: 3px; }
</style>
