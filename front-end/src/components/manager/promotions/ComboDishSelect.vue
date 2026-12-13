<script setup lang="ts">
import { computed, nextTick, ref } from 'vue'
import type { SuggestionOption } from '@/api/menuSuggestion'

const props = defineProps<{
  id: string
  label: string
  options: SuggestionOption[]
  disabled: boolean
}>()
const selectedId = defineModel<number>({ required: true })
const input = ref<HTMLInputElement>()
const open = ref(false)
const query = ref('')
const highlighted = ref<number | null>(null)

const normalize = (value: string) => value.toLowerCase().normalize('NFD')
  .replace(/\p{Mark}/gu, '').replace(/đ/g, 'd').trim()
const selected = computed(() => props.options.find(item => item.id === selectedId.value))
const matches = computed(() => {
  const keyword = normalize(query.value)
  return props.options.filter(item => normalize(item.name).includes(keyword))
})

function show() {
  if (props.disabled || open.value) return
  query.value = ''
  highlighted.value = null
  open.value = true
}

function select(item: SuggestionOption) {
  if (!item.is_available) return
  selectedId.value = item.id
  open.value = false
  void nextTick(() => input.value?.select())
}

function toggle() {
  if (open.value) {
    open.value = false
  } else {
    show()
    input.value?.focus()
  }
}

function onInput(event: Event) {
  show()
  query.value = (event.target as HTMLInputElement).value
  highlighted.value = matches.value.find(item => item.is_available)?.id ?? null
}

function onKeydown(event: KeyboardEvent) {
  if (event.isComposing) return
  if (event.key === 'Escape' && open.value) {
    event.preventDefault()
    event.stopPropagation()
    open.value = false
  } else if (event.key === 'Enter' && open.value) {
    event.preventDefault()
    const item = matches.value.find(option => option.id === highlighted.value)
    if (item) select(item)
  } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
    event.preventDefault()
    show()
    const available = matches.value.filter(item => item.is_available)
    if (!available.length) return
    const index = available.findIndex(item => item.id === highlighted.value)
    const step = event.key === 'ArrowDown' ? 1 : -1
    const next = index === -1 ? (step === 1 ? 0 : available.length - 1) : (index + step + available.length) % available.length
    highlighted.value = available[next]!.id
    void nextTick(() => document.getElementById(`${props.id}-option-${highlighted.value}`)?.scrollIntoView({ block: 'nearest' }))
  }
}
</script>

<template>
  <div class="dish-select">
    <label :for="id">{{ label }}</label>
    <div class="dish-control">
      <input
        :id="id"
        ref="input"
        type="text"
        role="combobox"
        aria-autocomplete="list"
        aria-required="true"
        :aria-expanded="open"
        :aria-controls="`${id}-options`"
        :aria-activedescendant="open && highlighted !== null ? `${id}-option-${highlighted}` : undefined"
        :disabled="disabled"
        :value="open ? query : selected ? `${selected.name} — ${selected.price_formatted}` : ''"
        placeholder="Tìm hoặc chọn món"
        autocomplete="off"
        @focus="show"
        @click="show"
        @blur="open = false"
        @input="onInput"
        @keydown="onKeydown"
      />
      <button type="button" tabindex="-1" :disabled="disabled" :aria-label="`Danh sách ${label.toLowerCase()}`"
        @pointerdown.prevent @click="toggle">⌄</button>
      <div v-if="open" class="dish-popup">
        <ul :id="`${id}-options`" role="listbox" :aria-label="label">
          <li v-for="item in matches" :id="`${id}-option-${item.id}`" :key="item.id" role="option"
            :aria-selected="selectedId === item.id" :aria-disabled="!item.is_available"
            :class="{ highlighted: highlighted === item.id }" @pointerdown.prevent @click="select(item)">
            {{ item.name }} — {{ item.price_formatted }}{{ item.is_available ? '' : ' (đã hết)' }}
          </li>
        </ul>
        <p v-if="!matches.length" role="status">Không tìm thấy món.</p>
      </div>
    </div>
  </div>
</template>

<style scoped>
.dish-select { display: grid; gap: 8px; min-width: 0; }
.dish-control { position: relative; }
input { width: 100%; min-height: 46px; box-sizing: border-box; padding: 11px 38px 11px 11px; border: 1px solid var(--color-border-strong); border-radius: 10px; background: var(--color-surface); color: var(--color-text); font: inherit; }
button { position: absolute; right: 0; top: 0; height: 100%; width: 36px; border: 0; background: transparent; color: inherit; font: inherit; cursor: pointer; }
.dish-popup { position: absolute; z-index: 2; inset: calc(100% + 4px) 0 auto; max-height: 14rem; overflow-y: auto; background: var(--color-surface); border: 1px solid var(--color-border-strong); border-radius: 10px; box-shadow: 0 8px 20px #0002; }
ul { list-style: none; margin: 0; padding: 4px; }
li, p { padding: 9px 10px; margin: 0; }
li { cursor: pointer; border-radius: 6px; }
li[aria-disabled='true'] { color: var(--color-text-muted); cursor: default; }
li[aria-selected='true'] { font-weight: 650; }
li:not([aria-disabled='true']):hover, .highlighted { background: var(--color-surface-muted, #fbefeb); }
</style>
