<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import type { RouteLocationRaw } from 'vue-router'
import { imageUrl } from '@/utils/image'

const props = defineProps<{
    title: string
    image?: string | null
    logoFallback?: boolean
    description?: string | null
    startsAt?: string | null
    endsAt?: string | null
    hours?: string[]
    to: RouteLocationRaw
}>()
const imageFailed = ref(false)
const showLogo = computed(() => props.logoFallback && (!props.image || imageFailed.value))
watch(() => props.image, () => { imageFailed.value = false })
const date = (value: string) => new Date(value).toLocaleDateString('vi-VN', { timeZone: 'Asia/Ho_Chi_Minh' })
const period = computed(() => {
    if (props.startsAt && props.endsAt) return `${date(props.startsAt)} – ${date(props.endsAt)}`
    if (props.startsAt) return `Từ ${date(props.startsAt)}`
    if (props.endsAt) return `Đến ${date(props.endsAt)}`
    return 'Đến khi có thông báo mới'
})
</script>

<template>
    <article class="offer-row" :class="{ 'without-image': !showLogo && (!image || imageFailed) }">
        <RouterLink v-if="showLogo || (image && !imageFailed)" :to="to" class="offer-image" :class="{ 'offer-image--logo': showLogo }" :aria-label="`Xem ${title}`">
            <img :src="showLogo ? '/logo/logo.png' : imageUrl(image)" :alt="showLogo ? 'Logo nhà hàng Kspicy' : title" width="720" height="400" loading="lazy" @error="imageFailed = true" />
        </RouterLink>
        <div class="offer-content">
            <h3><RouterLink :to="to">{{ title }}</RouterLink></h3>
            <p v-if="description" class="offer-description">{{ description }}</p>
            <dl>
                <div><dt>Khung giờ áp dụng</dt><dd><template v-if="hours?.length"><span v-for="hour in hours" :key="hour">{{ hour }}</span></template><template v-else>Không giới hạn khung giờ</template></dd></div>
                <div><dt>Thời gian áp dụng</dt><dd>{{ period }}</dd></div>
            </dl>
            <RouterLink :to="to" class="offer-detail">Xem chi tiết <span aria-hidden="true">→</span></RouterLink>
            <slot />
        </div>
    </article>
</template>

<style scoped>
.offer-row { display: grid; grid-template-columns: minmax(0, 1.05fr) minmax(0, 1fr); gap: clamp(24px, 5vw, 72px); padding-block: 32px; border-bottom: 1px dashed var(--color-border-strong, var(--color-border)); }
.offer-image { display: block; align-self: start; overflow: hidden; border-radius: 14px; aspect-ratio: 1.85; }
.offer-image img { display: block; width: 100%; height: 100%; object-fit: cover; }
.offer-image--logo { background: var(--color-surface); }
.offer-image--logo img { box-sizing: border-box; object-fit: contain; padding: 32px; }
.offer-content { display: flex; flex-direction: column; justify-content: center; align-items: flex-start; min-width: 0; }
h3 { margin: 0; font: 800 clamp(22px, 2.3vw, 30px)/1.4 var(--font-display); text-transform: uppercase; overflow-wrap: anywhere; }
h3 a { color: inherit; text-decoration: none; }
.offer-description { margin: 14px 0 0; font-size: 16px; line-height: 1.65; color: var(--color-text-muted); white-space: pre-line; overflow-wrap: anywhere; }
dl { align-self: stretch; display: grid; gap: 14px; margin: 28px 0; font-size: 16px; }
dl div { display: flex; justify-content: space-between; align-items: baseline; gap: 20px; }
dt { flex-shrink: 0; }
dd { margin: 0; text-align: right; }
dd span { display: block; }
.offer-detail { display: inline-flex; align-items: center; gap: 24px; min-height: 44px; color: var(--color-text); font-size: 16px; font-weight: 750; text-underline-offset: 4px; }
.offer-detail span { font-size: 26px; }
.offer-detail:hover { color: var(--promo-link, var(--color-brand-primary)); }
a:focus-visible { outline: 3px solid var(--color-text); outline-offset: 4px; }
.without-image { grid-template-columns: minmax(0, 1fr); }
.without-image .offer-content { max-width: 850px; width: 100%; }
@media(max-width: 760px) { .offer-row { grid-template-columns: 1fr; gap: 22px; } }
@media(max-width: 480px) { dl div { flex-direction: column; gap: 4px; } dd { text-align: left; } }
</style>
