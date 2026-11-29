<script setup lang="ts">
import { ref } from 'vue'
import { useTheme, type ThemeChoice } from '@/composables/useTheme'
const { choice, setTheme } = useTheme()
const open = ref(false)
const options: { value: ThemeChoice; label: string }[] = [
    { value: 'system', label: 'Theo hệ thống' },
    { value: 'light', label: 'Sáng' },
    { value: 'dark', label: 'Tối' },
]
</script>

<template>
    <div class="theme-choice">
        <button class="theme-choice__icon" type="button" :aria-label="`Giao diện: ${options.find(option => option.value === choice)?.label}. Chọn giao diện`" aria-haspopup="true" @click="open = !open">
            <span aria-hidden="true">{{ choice === 'system' ? '◐' : choice === 'dark' ? '☾' : '☀' }}</span>
        </button>
        <div v-if="open" class="theme-choice__menu" role="group" aria-label="Chọn giao diện">
            <button v-for="option in options" :key="option.value" type="button" :aria-pressed="choice === option.value" @click="setTheme(option.value); open = false">{{ option.label }}</button>
        </div>
    </div>
</template>

<style scoped>
.theme-choice { position: relative; display: inline-flex; color: var(--color-text); }
.theme-choice__icon { width: 44px; height: 44px; border: 1px solid var(--color-border); border-radius: 50%; background: var(--color-surface); color: inherit; font-size: 24px; cursor: pointer; }
.theme-choice__menu { position: absolute; z-index: 100; top: 48px; right: 0; min-width: 150px; padding: 5px; border: 1px solid var(--color-border); border-radius: 10px; background: var(--color-surface); box-shadow: 0 8px 24px #0002; }
.theme-choice__menu button { display: block; width: 100%; padding: 10px; border: 0; border-radius: 6px; background: transparent; color: inherit; text-align: left; cursor: pointer; }
.theme-choice__menu button:hover, .theme-choice__menu button[aria-pressed="true"] { background: var(--color-brand-soft); }
.theme-choice button:focus-visible { outline: 3px solid var(--color-brand-action); outline-offset: 2px; }
</style>
