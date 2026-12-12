import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import ts from 'typescript'
import * as vue from 'vue'
import * as pinia from 'pinia'
import { compileScript, parse } from '@vue/compiler-sfc'
import { renderToString } from '@vue/server-renderer'

function evaluate(source, modules) {
    const code = ts.transpileModule(source, {
        compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022 },
    }).outputText
    const module = { exports: {} }
    new Function('require', 'module', 'exports', code)(name => {
        assert.ok(name in modules, `Unexpected import ${name}`)
        return modules[name]
    }, module, module.exports)
    return module.exports
}

const realtime = evaluate(readFileSync(new URL('../src/utils/realtime.ts', import.meta.url), 'utf8'), {})
function harness() {
    const requests = []
    const source = readFileSync(new URL('../src/stores/menu.ts', import.meta.url), 'utf8')
    const { useMenuStore } = evaluate(source, {
        pinia, '@/utils/realtime': realtime,
        '@/api/home': { fetchHomeCategories: async () => [] },
        '@/api/menu': { fetchMenuItems: (filters, page, perPage) => new Promise((resolve, reject) => {
            requests.push({ filters, page, perPage, resolve, reject })
        }) },
    })
    pinia.setActivePinia(pinia.createPinia())
    return { store: useMenuStore(), requests }
}

function page(number, total = 25, category = 'all') {
    return {
        data: Array.from({ length: Math.max(0, Math.min(12, total - (number - 1) * 12)) }, (_, i) => ({
            id: (number - 1) * 12 + i + 1, category_slug: category,
        })),
        meta: { current_page: number, per_page: 12, count: 12, total, last_page: Math.ceil(total / 12) },
    }
}

async function firstPage(store, requests) {
    const loading = store.loadItems()
    requests.at(-1).resolve(page(1))
    await loading
}

test('menu loads 12 at a time, prevents duplicate clicks and stops after final page', async () => {
    const { store, requests } = harness()
    await firstPage(store, requests)
    assert.equal(requests[0].perPage, 12)
    assert.equal(store.items.length, 12)
    assert.equal(store.totalCount, 25)
    assert.equal(store.hasMore, true)
    const more = store.loadMore()
    await store.loadMore()
    assert.equal(requests.length, 2)
    assert.equal(store.items.length, 12)
    requests[1].resolve(page(2))
    await more
    assert.equal(store.items.length, 24)
    const last = store.loadMore()
    requests[2].resolve(page(3))
    await last
    assert.equal(store.items.length, 25)
    assert.equal(store.hasMore, false)
    await store.loadMore()
    assert.equal(requests.length, 3)
})

test('failed load more preserves cards and retries the same page', async () => {
    const { store, requests } = harness()
    await firstPage(store, requests)
    const more = store.loadMore()
    requests[1].reject(new Error('timeout'))
    await more
    assert.equal(store.items.length, 12)
    assert.equal(store.currentPage, 1)
    assert.equal(store.loadingMore, false)
    assert.match(store.loadMoreError, /thử lại/)
    const retry = store.loadMore()
    assert.equal(requests[2].page, 2)
    requests[2].resolve(page(2))
    await retry
    assert.equal(store.loadMoreError, null)
    assert.equal(store.items.length, 24)
})

test('changing filters discards an older load-more response and starts from page one', async () => {
    const { store, requests } = harness()
    await firstPage(store, requests)
    const more = store.loadMore()
    const filtered = store.setFilter('category', 'drinks')
    assert.equal(requests[2].page, 1)
    requests[1].resolve(page(2))
    await more
    assert.equal(store.items.length, 12)
    assert.equal(store.items[0].id, 1)
    requests[2].resolve(page(1, 5, 'drinks'))
    await filtered
    assert.equal(store.items.length, 5)
    assert.ok(store.items.every(item => item.category_slug === 'drinks'))
    assert.equal(store.loadingMore, false)
    assert.equal(store.hasMore, false)
})

test('background refresh preserves all opened pages and skips refresh during load more', async () => {
    const { store, requests } = harness()
    await firstPage(store, requests)
    const more = store.loadMore()
    await store.loadItems(true)
    assert.equal(requests.length, 2)
    requests[1].resolve(page(2))
    await more
    const refresh = store.loadItems(true)
    requests[2].resolve(page(1))
    for (let i = 0; i < 8; i++) await Promise.resolve()
    assert.equal(requests[3].page, 2)
    assert.equal(store.items.length, 24)
    requests[3].resolve(page(2))
    await refresh
    assert.equal(store.items.length, 24)
    assert.equal(store.currentPage, 2)
})

test('menu API sends pagination together with search and category filters', async () => {
    let params
    const api = evaluate(readFileSync(new URL('../src/api/menu.ts', import.meta.url), 'utf8'), {
        './client': { __esModule: true, default: { get: async (_, config) => {
            params = config.params
            return { data: page(2) }
        } } },
    })
    await api.fetchMenuItems({ category: 'drinks', search: ' tea ', sort: 'price_asc', size: null,
        min_price: null, max_price: null }, 2, 12)
    assert.deepEqual(params, { category: 'drinks', search: 'tea', sort: 'price_asc', page: 2, per_page: 12 })
    const drink = api.parseFiltersFromQuery({ category: 'drinks', size: 'SMALL', max_price: '50000' })
    assert.equal(drink.size, null)
    assert.deepEqual(api.serializeFiltersToQuery(drink), { category: 'drinks', max_price: '50000' })
    assert.equal(api.parseFiltersFromQuery({ category: 'mi-cay-han-quoc', size: 'LARGE' }).size, 'LARGE')
})

test('rating badge uses ratings from menu data, including zero, without another HTTP request', async () => {
    let requests = 0
    const source = readFileSync(new URL('../src/components/review/RatingBadge.vue', import.meta.url), 'utf8')
    const component = evaluate(compileScript(parse(source).descriptor, { id: 'test-rating', inlineTemplate: true }).content, {
        vue, '@/api/review': { fetchReviewSummary: async () => { requests++; return { count: 1, average: 1 } } },
    }).default
    const rated = await renderToString(vue.createSSRApp({ render: () => vue.h(component, {
        menuItemId: 35, ratingSummary: { count: 2, average: 4 },
    }) }))
    assert.match(rated, /4\.0/)
    assert.match(rated, /\(2\)/)
    const unrated = await renderToString(vue.createSSRApp({ render: () => vue.h(component, {
        menuItemId: 36, ratingSummary: { count: 0, average: 0 },
    }) }))
    assert.doesNotMatch(unrated, /rating-badge|rating-text/)
    assert.equal(requests, 0)
})

test('a food modal mounted open loads toppings and submits the selected topping', async () => {
    const source = readFileSync(new URL('../src/components/menu/FoodDetailModal.vue', import.meta.url), 'utf8')
    const requests = []
    const events = []
    const topping = { id: 12, name: 'Phô mai', price: 15000, price_formatted: '15.000 đ' }
    const component = evaluate(compileScript(parse(source).descriptor, { id: 'test-opening-toppings' }).content, {
        vue: { ...vue, useId: () => 'quantity-error' },
        '@/composables/useRealtimeRefresh': { useRealtimeRefresh() {} },
        '@/api/cart': { fetchToppings: () => new Promise(resolve => requests.push(resolve)) },
        '@/utils/image': { imageUrl: value => value },
    }).default
    const scope = vue.effectScope()
    try {
        const modal = scope.run(() => component.setup(vue.reactive({
            visible: true, menuItem: {
                id: 35, name: 'Mì cay bạch tuộc lớn', category_slug: 'mi-cay-han-quoc',
                price: 109000, price_formatted: '109.000 đ', default_spicy: 2,
            },
        }), { expose() {}, emit: (...event) => events.push(event) }))

        assert.equal(requests.length, 1)
        assert.equal(modal.loadingToppings.value, true)
        requests[0]([topping])
        await vue.nextTick()
        assert.deepEqual(modal.toppings.value, [topping])

        modal.toggleTopping(topping.id)
        modal.handleSubmit()
        assert.deepEqual(events, [['submit', {
            menu_item_id: 35, quantity: 1, spicy_level: 2, note: '', topping_ids: [12],
        }]])
    } finally {
        scope.stop()
    }
})

test('sold-out food details show the dish and price without ordering controls', async () => {
    const source = readFileSync(new URL('../src/components/menu/FoodDetailModal.vue', import.meta.url), 'utf8')
    const component = evaluate(compileScript(parse(source).descriptor, { id: 'test-food-detail', inlineTemplate: true }).content, {
        vue, '@/composables/useRealtimeRefresh': { useRealtimeRefresh() {} },
        '@/api/cart': { fetchToppings: async () => [] }, '@/utils/image': { imageUrl: value => value },
    }).default
    const menuItem = { id: 35, name: 'Mandu', price: 50000, price_formatted: '50.000 đ', default_spicy: 0, image_url: '/mandu.jpg' }

    const soldOut = {}
    await renderToString(vue.createSSRApp({ render: () => vue.h(component, {
        visible: true, menuItem: { ...menuItem, is_available: false },
        error: 'Lỗi tồn kho trước đó',
    }) }), soldOut)
    assert.match(soldOut.teleports.body, /Mandu[\s\S]*50\.000 đ[\s\S]*Hết món/)
    assert.doesNotMatch(soldOut.teleports.body, /Thêm vào giỏ|Số lượng|Ghi chú cho bếp|Lỗi tồn kho trước đó/)

    const available = {}
    await renderToString(vue.createSSRApp({ render: () => vue.h(component, {
        visible: true, menuItem: { ...menuItem, is_available: true },
    }) }), available)
    assert.match(available.teleports.body, /Thêm vào giỏ/)
})
