import { computed, ref } from 'vue'

export type ThemeChoice = 'system' | 'light' | 'dark'
const storageKey = 'kspicy-theme'
const choice = ref<ThemeChoice>('system')

function valid(value: string | null): ThemeChoice {
    return value === 'light' || value === 'dark' ? value : 'system'
}

function apply() {
    document.documentElement.dataset.theme = 'light'
    document.documentElement.style.colorScheme = 'light'
}

export function applyThemeForRoute() { apply() }

try { choice.value = valid(localStorage.getItem(storageKey)) } catch { /* storage unavailable */ }
apply()
window.addEventListener('storage', event => {
    if (event.key === storageKey) { choice.value = valid(event.newValue); apply() }
})

export function useTheme() {
    function setTheme(next: ThemeChoice) {
        choice.value = next
        try { localStorage.setItem(storageKey, next) } catch { /* session choice still works */ }
        apply()
    }
    return { choice: computed(() => choice.value), setTheme }
}
