<script setup lang="ts">
import { ref, watch } from 'vue'

const props = defineProps<{ src: string; alt: string; lazy?: boolean }>()
const status = ref<'loading' | 'ready' | 'error'>('loading')
watch(() => props.src, src => { status.value = src ? 'loading' : 'error' }, { immediate: true })
</script>

<template>
    <span class="async-photo" :aria-busy="status === 'loading'">
        <span v-if="status === 'loading'" class="async-photo__loading" role="status" aria-label="Đang tải ảnh"></span>
        <img
            v-if="status !== 'error'"
            :key="src"
            :src="src"
            :alt="alt"
            :loading="lazy ? 'lazy' : 'eager'"
            :class="{ 'async-photo__hidden': status !== 'ready' }"
            @load="status = 'ready'"
            @error="status = 'error'"
        />
        <slot v-else name="fallback"><span class="async-photo__fallback" role="img" :aria-label="`${alt} không tải được`">Không tải được ảnh</span></slot>
    </span>
</template>

<style scoped>
.async-photo {
    display: grid;
    grid-template: minmax(0, 1fr) / minmax(0, 1fr);
    height: var(--photo-size, 100%);
    width: var(--photo-size, 100%);
    overflow: hidden;
    background: var(--color-brand-soft, #f2e8e0);
}
.async-photo > * { grid-area: 1 / 1; }
.async-photo img { display: block; width: 100%; height: 100%; object-fit: cover; }
.async-photo__hidden { opacity: 0; }
.async-photo__loading {
    background: linear-gradient(110deg, transparent 30%, #fff8 50%, transparent 70%);
    background-size: 250% 100%;
    animation: photo-loading 1.4s linear infinite;
}
.async-photo__fallback {
    align-self: center;
    padding: 4px;
    text-align: center;
    font-size: 11px;
}
@keyframes photo-loading { from { background-position: 100% 0; } to { background-position: -100% 0; } }
@media (prefers-reduced-motion: reduce) { .async-photo__loading { animation: none; } }
</style>
