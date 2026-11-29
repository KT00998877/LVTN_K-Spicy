import { computed, ref } from 'vue'

export type ThemeChoice = 'system' | 'light' | 'dark'
const storageKey = 'kspicy-theme'
const choice = ref<ThemeChoice>('system')
const systemDark = window.matchMedia('(prefers-color-scheme: dark)')

function valid(value: string | null): ThemeChoice {
    return value === 'light' || value === 'dark' ? value : 'system'
}

function apply() {
    const staffRoute = window.location.pathname.startsWith('/staff')
    const dark = !staffRoute && (choice.value === 'dark' || (choice.value === 'system' && systemDark.matches))
    document.documentElement.dataset.theme = dark ? 'dark' : 'light'
    document.documentElement.style.colorScheme = dark ? 'dark' : 'light'
}

export function applyThemeForRoute() { apply() }

try { choice.value = valid(localStorage.getItem(storageKey)) } catch { /* storage unavailable */ }
apply()
systemDark.addEventListener('change', apply)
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
