import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import ts from 'typescript'
import { parse, compileScript } from '@vue/compiler-sfc'
import * as vue from 'vue'
import * as pinia from 'pinia'

function evaluate(source, modules = {}) {
    const code = ts.transpileModule(source, { compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022 } }).outputText
    const module = { exports: {} }
    new Function('require', 'module', 'exports', code)(name => {
        if (!(name in modules)) throw new Error(`Unmocked import: ${name}`)
        return modules[name]
    }, module, module.exports)
    return module.exports
}
const { createPaymentPoller } = evaluate(readFileSync(new URL('../src/utils/paymentPolling.ts', import.meta.url), 'utf8'))
const flush = async () => { for (let i = 0; i < 8; i++) await Promise.resolve(); await vue.nextTick() }

test('network loss, expiry, then backend success; refresh never creates a payment', async () => {
    const results = [], errors = [], scheduled = []
    const responses = [new Error('offline'), { status: 'expired' }, { status: 'paid' }]
    let reads = 0
    const poller = createPaymentPoller({
        read: async () => { reads++; const next = responses.shift(); if (next instanceof Error) throw next; return next },
        currentSession: () => () => true, result: r => results.push(r.status), error: e => errors.push(e), busy: () => {},
        schedule: fn => { scheduled.push(fn); return scheduled.length }, cancel: () => {},
    })
    poller.start('VNP1'); await flush()
    assert.ok(errors.some(Boolean)); assert.deepEqual(results, [])
    scheduled.shift()(); await flush()
    assert.deepEqual(results, ['expired'])
    scheduled.shift()(); await flush()
    assert.deepEqual(results, ['expired', 'paid']); assert.equal(reads, 3); assert.equal(scheduled.length, 0)
    poller.stop()
})

test('back/forward ignores late result from previous payment and blocks overlapping reads', async () => {
    const resolvers = {}, results = []
    let reads = 0
    const poller = createPaymentPoller({
        read: code => { reads++; return new Promise(resolve => { resolvers[code] = resolve }) },
        currentSession: () => () => true, result: r => results.push(r.status), error: () => {}, busy: () => {},
    })
    poller.start('VNPA'); void poller.refresh(); assert.equal(reads, 1)
    poller.start('VNPB'); resolvers.VNPB({ status: 'cancelled' }); await flush()
    resolvers.VNPA({ status: 'paid' }); await flush()
    assert.deepEqual(results, ['cancelled']); poller.stop()
})

test('logout/unmount cannot apply an old success response', async () => {
    let resolve, session = true
    const results = []
    const poller = createPaymentPoller({ read: () => new Promise(r => { resolve = r }),
        currentSession: () => () => session, result: r => results.push(r), error: () => {}, busy: () => {} })
    poller.start('VNP1'); session = false; resolve({ status: 'paid' }); await flush()
    assert.deepEqual(results, []); poller.stop()
})

function node(type, text = '') { return { type, text, props: {}, children: [], parent: null } }
const renderer = vue.createRenderer({
    createElement: type => node(type), createText: text => node('text', text), createComment: text => node('comment', text),
    setText: (n, text) => { n.text = text }, setElementText: (n, text) => { n.text = text; n.children = [] },
    parentNode: n => n.parent, nextSibling: n => n.parent?.children[n.parent.children.indexOf(n) + 1] ?? null,
    patchProp: (n, key, _, value) => { n.props[key] = value },
    insert(n, parent, anchor) { if (n.parent) n.parent.children.splice(n.parent.children.indexOf(n), 1); n.parent = parent; const index = parent.children.indexOf(anchor); parent.children.splice(index < 0 ? parent.children.length : index, 0, n) },
    remove(n) { n.parent?.children.splice(n.parent.children.indexOf(n), 1) },
})
const content = n => (n.type === 'comment' ? '' : n.text) + n.children.map(content).join(' ')
const descendants = n => [n, ...n.children.flatMap(descendants)]
const descriptor = parse(readFileSync(new URL('../src/views/VNPayResultView.vue', import.meta.url), 'utf8')).descriptor
const compiled = compileScript(descriptor, { id: 'payment-test', inlineTemplate: true }).content

function mountResult(status, query = { payment_code: 'VNPTEST', vnp_ResponseCode: '00' }, name = 'vnpay-result') {
    const route = vue.reactive({ query, name })
    let reads = 0, creates = 0
    const paypalRequests = []
    const listeners = new Map(), redirects = []
    const previousWindow = globalThis.window
    globalThis.window = { addEventListener: (key, fn) => listeners.set(key, fn), removeEventListener: key => listeners.delete(key), location: { assign: url => redirects.push(url) } }
    const auth = vue.reactive({ sessionRevision: 1, token: 'test', isCurrentSession: (revision, token) => revision === auth.sessionRevision && token === auth.token })
    const component = evaluate(compiled, {
        vue, 'vue-router': { useRoute: () => route }, '@/stores/auth': { useAuthStore: () => auth },
        '@/api/payments': {
            paymentStatus: async () => { reads++; return { status, order_id: 1, order_code: 'ORD-TEST', order_status: 'CONFIRMED', amount: 20000, paid_at: null, transaction_id: null, can_retry: ['failed', 'cancelled'].includes(status) } },
            createVNPay: async () => { creates++; return { payment_url: 'https://sandbox.vnpayment.vn/test' } },
            resolvePayPal: async (...request) => {
                paypalRequests.push(request)
                return { status, order_id: 1, amount: 20000, sandbox_amount: '0.80', can_retry: status === 'cancelled' }
            },
            createPayPal: async () => { creates++; return { payment_url: 'https://www.sandbox.paypal.com/checkoutnow?token=RETRY' } },
        },
        '@/utils/paymentPolling': { createPaymentPoller },
        '@/components/home/NavbarHome.vue': { __esModule: true, default: { render: () => vue.h('nav') } },
        '@/components/ui/UiButton.vue': { __esModule: true, default: { props: ['loading', 'disabled'], setup: (props, { attrs, slots }) => () => vue.h('button', { ...attrs, disabled: props.loading || props.disabled }, slots.default?.()) } },
    }).default
    const app = renderer.createApp(component)
    app.component('RouterLink', { setup: (_, { slots }) => () => vue.h('a', {}, slots.default?.()) })
    const root = node('root'); app.mount(root)
    return { root, route, auth, redirects, listeners, paypalRequests, reads: () => reads, creates: () => creates,
        stop: () => { app.unmount(); globalThis.window = previousWindow } }
}

test('PayPal Sandbox resolves with its own token and shows the USD amount for a cancelled payment', async () => {
    const code = 'PPL' + 'a'.repeat(32)
    const page = mountResult('cancelled', { payment_code: code, token: 'SHOPPER-ORDER', cancelled: '1' }, 'paypal-result')
    try {
        await flush()
        assert.deepEqual(page.paypalRequests, [[code, 'SHOPPER-ORDER', true]])
        assert.equal(page.reads(), 0)
        assert.match(content(page.root), /PayPal Sandbox/)
        assert.match(content(page.root), /0\.80 USD/)
        const retry = descendants(page.root).find(n => n.type === 'button' && content(n).includes('Thanh toán lại'))
        retry.props.onClick()
        await flush()
        assert.deepEqual(page.redirects, ['https://www.sandbox.paypal.com/checkoutnow?token=RETRY'])
    } finally { page.stop() }
})

for (const status of ['paid', 'pending', 'failed', 'cancelled', 'expired', 'refunded']) {
    test(`Vue renders backend ${status}, never URL success; repeat mount does not create order/payment`, async () => {
        const page = mountResult(status)
        try {
            await flush()
            const text = content(page.root)
            if (status === 'paid') {
                assert.match(text, /đã được thanh toán thành công/)
                assert.match(text, /ORD-TEST/); assert.match(text, /20\.000 VNĐ/)
                assert.match(text, /Xem đơn hàng/); assert.match(text, /Về trang chủ/)
            } else assert.doesNotMatch(text, /đã được thanh toán thành công/)
            if (status === 'cancelled') assert.match(text, /Bạn đã hủy thanh toán/)
            if (status === 'failed') assert.match(text, /Vui lòng thử lại/)
            assert.equal(page.creates(), 0)
        } finally { page.stop() }
    })
}

test('Vue rejects invalid return and missing reference without reading a payment', async () => {
    for (const query of [{ error: 'invalid_signature' }, { vnp_ResponseCode: '00' }]) {
        const page = mountResult('paid', query)
        try { await flush(); assert.equal(page.reads(), 0); assert.doesNotMatch(content(page.root), /đã được thanh toán thành công/) }
        finally { page.stop() }
    }
})

test('Vue retry double-click creates one payment and redirects once', async () => {
    const page = mountResult('cancelled')
    try {
        await flush()
        const button = descendants(page.root).find(n => n.type === 'button' && content(n).includes('Thanh toán lại'))
        assert.ok(button)
        button.props.onClick(); button.props.onClick(); await flush()
        assert.equal(page.creates(), 1); assert.equal(page.redirects.length, 1)
    } finally { page.stop() }
})

test('checkout retry after reload preserves the original idempotency key and chosen method', async () => {
    const memory = new Map(), requests = []
    const priorStorage = globalThis.sessionStorage
    globalThis.sessionStorage = { getItem: key => memory.get(key) ?? null, setItem: (key, value) => memory.set(key, value), removeItem: key => memory.delete(key) }
    const auth = { user: { id: 1 }, isAuthenticated: true, sessionRevision: 1, token: 'test', isCurrentSession: () => true }
    let fail = true
    const { useCartStore } = evaluate(readFileSync(new URL('../src/stores/cart.ts', import.meta.url), 'utf8'), {
        pinia, '@/utils/realtime': { beginRead: () => () => true }, './auth': { useAuthStore: () => auth },
        './orders': { useOrderStore: () => ({ resetList() {} }) },
        '@/api/cart': { checkout: async data => { requests.push(data); if (fail) throw new Error('lost response'); return { order_id: 1, order_code: 'ORD-TEST' } } },
        '@/api/menu': { fetchMenuItemBySlug() {} },
    })
    try {
        pinia.setActivePinia(pinia.createPinia())
        let cart = useCartStore()
        cart.cart = { items: [{ id: 1 }], version: 3 }
        await cart.checkout({ order_type: 'ONLINE', payment_method: 'PREPAID', recipient_name: 'Test', recipient_phone: '0912345678', delivery_address: 'Địa chỉ giao hàng', delivery_latitude: 10.03, delivery_longitude: 105.78 })
        assert.ok(cart.pendingCheckout)
        pinia.setActivePinia(pinia.createPinia()); cart = useCartStore(); cart.restoreCheckout()
        fail = false
        const result = await cart.checkout({ order_type: 'ONLINE', payment_method: 'COD' })
        assert.equal(result.order_id, 1)
        assert.deepEqual(requests[0], requests[1])
        assert.equal(requests[1].payment_method, 'PREPAID')
        assert.equal(cart.pendingCheckout, null)
    } finally { globalThis.sessionStorage = priorStorage; pinia.setActivePinia(undefined) }
})

test('checkout GPS initialization cannot discard an uncertain order after refresh', () => {
    const checkout = parse(readFileSync(new URL('../src/views/CheckoutView.vue', import.meta.url), 'utf8')).descriptor.scriptSetup.content
    const ast = ts.createSourceFile('checkout.ts', checkout, ts.ScriptTarget.Latest, true)
    const fn = ast.statements.find(n => ts.isFunctionDeclaration(n) && n.name?.text === 'autoLocateDelivery')
    assert.ok(fn)
    const code = ts.transpileModule(fn.getText(ast), { compilerOptions: { target: ts.ScriptTarget.ES2022 } }).outputText
    const pending = { idempotency_key: 'original-key' }
    const cartStore = { pendingCheckout: pending, clearPendingCheckout: () => { throw new Error('must preserve checkout') } }
    new Function('cartStore', 'location', 'navigator', code + ';autoLocateDelivery();')(
        cartStore, { value: null }, { geolocation: { getCurrentPosition: () => { throw new Error('must resolve pending checkout first') } } },
    )
    assert.equal(cartStore.pendingCheckout, pending)
})

test('checkout fills the address from the map and explicit GPS, and uses the customer phone', async () => {
    const compile = path => compileScript(
        parse(readFileSync(new URL(path, import.meta.url), 'utf8')).descriptor,
        { id: path, inlineTemplate: true },
    ).content
    const gps = []
    const oldNavigator = Object.getOwnPropertyDescriptor(globalThis, 'navigator')
    Object.defineProperty(globalThis, 'navigator', {
        configurable: true, value: { geolocation: { getCurrentPosition: success => gps.push(success) } },
    })
    const handlers = new Map()
    const map = { setView: () => map, on: (event, handler) => handlers.set(event, handler), panTo() {}, remove() {} }
    const marker = { addTo: () => marker, on() {}, setLatLng() {} }
    const tile = { addTo: () => tile, on() {} }
    const leaflet = { map: () => map, marker: () => marker, tileLayer: () => tile, divIcon() {} }
    const lookups = []
    const picker = evaluate(compile('../src/components/DeliveryLocationPicker.vue'), {
        vue, leaflet: { __esModule: true, default: leaflet }, 'leaflet/dist/leaflet.css': {},
        '@/utils/geocoding': {
            reverseGeocode: (latitude, longitude, signal) => new Promise(resolve => lookups.push({ latitude, longitude, signal, resolve })),
        },
    }).default
    const auth = vue.reactive({
        isAuthenticated: true,
        user: { name: 'Khách', phone: null },
        async refreshLiveProfile() { this.user = { ...this.user, phone: '0912345678' } },
    })
    const cart = vue.reactive({
        cart: { version: 1, items: [{ id: 1, quantity: 1, subtotal: 50000, menu_item: { name: 'Mì cay' }, toppings: [] }] },
        async fetchCart() {},
    })
    const stub = { render: () => null }
    const textModel = { mounted: (el, binding) => { el.value = binding.value }, beforeUpdate: (el, binding) => { el.value = binding.value } }
    const checkout = evaluate(compile('../src/views/CheckoutView.vue'), {
        vue: { ...vue, vModelText: textModel, vModelRadio: textModel }, pinia: { storeToRefs: vue.toRefs },
        'vue-router': { useRoute: () => ({ name: 'checkout', query: {} }), useRouter: () => ({}) },
        '@/api/client': { __esModule: true, default: { get: async () => ({ data: {} }) } },
        '@/api/payments': {},
        '@/stores/cart': { useCartStore: () => cart },
        '@/stores/auth': { useAuthStore: () => auth },
        '@/components/DeliveryLocationPicker.vue': { __esModule: true, default: picker },
        '@/components/home/NavbarHome.vue': { __esModule: true, default: stub },
        '@/components/home/FooterHome.vue': { __esModule: true, default: stub },
        '@/components/menu/FoodDetailModal.vue': { __esModule: true, default: stub },
        '@/components/VoucherInput.vue': { __esModule: true, default: stub },
        '@/composables/useAppDialog': { useAppDialog: () => ({}) },
        '@/composables/useRealtimeRefresh': { useRealtimeRefresh() {} },
        '@/utils/image': { imageUrl: value => value },
    }).default
    const app = renderer.createApp(checkout)
    app.component('RouterLink', stub)
    const root = node('root')
    const element = id => descendants(root).find(n => n.props.id === id)
    function type(id, value) {
        const input = element(id)
        input.props['onUpdate:modelValue'](value)
        input.props.onInput()
    }
    function point(lat, lng) { handlers.get('click')({ latlng: { lat, lng } }) }

    try {
        app.mount(root)
        await flush()
        assert.equal(element('recipient-phone').value, '0912345678')
        type('recipient-phone', '0987654321')
        auth.user.phone = '0933333333'
        await flush()
        assert.equal(element('recipient-phone').value, '0987654321')

        type('delivery-address', 'Địa chỉ giao hàng cũ')
        const gpsButton = descendants(root).find(n => n.type === 'button' && content(n).includes('Dùng vị trí hiện tại của tôi'))
        gpsButton.props.onClick()
        gps[0]({ coords: { latitude: 10.01, longitude: 105.76 } })
        await flush()
        lookups[0].resolve({ display: 'Địa chỉ tự định vị' })
        await flush()
        assert.equal(element('delivery-address').value, 'Địa chỉ giao hàng cũ')
        gps[1]({ coords: { latitude: 10.04, longitude: 105.79 } })
        lookups[1].resolve({ display: 'Địa chỉ GPS mới' })
        await flush()
        assert.equal(element('delivery-address').value, 'Địa chỉ GPS mới')

        type('delivery-address', 'Địa chỉ nhập trước')
        point(10.03, 105.78)
        lookups[2].resolve({ display: 'Địa chỉ từ bản đồ' })
        await flush()
        assert.equal(element('delivery-address').value, 'Địa chỉ từ bản đồ')

        point(10.05, 105.80)
        point(10.06, 105.81)
        assert.equal(lookups[3].signal.aborted, true)
        lookups[4].resolve({ display: 'Địa chỉ điểm cuối' })
        lookups[3].resolve({ display: 'Địa chỉ trả về trễ' })
        await flush()
        assert.equal(element('delivery-address').value, 'Địa chỉ điểm cuối')

        point(10.07, 105.82)
        type('delivery-address', 'Bổ sung địa chỉ khi chờ')
        lookups[5].resolve({ display: 'Địa chỉ từ bản đồ' })
        await flush()
        assert.equal(element('delivery-address').value, 'Bổ sung địa chỉ khi chờ')
    } finally {
        app.unmount()
        if (oldNavigator) Object.defineProperty(globalThis, 'navigator', oldNavigator)
        else delete globalThis.navigator
    }
})

test('table payment asks before sending an invoice request and retries only the request', async () => {
    const source = readFileSync(new URL('../src/views/staff/waiter/WaiterOrderDetailView.vue', import.meta.url), 'utf8')
    const script = compileScript(parse(source).descriptor, { id: 'table-payment' }).content
    const scenarios = [
        { accept: false, requestResults: [], expected: ['pay', 'ask', 'tables', 'leave'] },
        { accept: true, requestResults: [true], expected: ['pay', 'ask', 'request', 'tables', 'leave'] },
        { accept: true, requestResults: [false, true], expected: ['pay', 'ask', 'request', 'retry', 'request', 'tables', 'leave'] },
    ]

    for (const { accept, requestResults, expected } of scenarios) {
        const calls = []
        const paidOrder = { id: 12, status: 'COMPLETED' }
        let answer
        const firstChoice = new Promise(resolve => { answer = resolve })
        const page = evaluate(script, {
            vue: { ...vue, onMounted() {}, onUnmounted() {} },
            'vue-router': {
                onBeforeRouteLeave() {}, onBeforeRouteUpdate() {},
                useRoute: () => ({ params: { id: 12 } }),
                useRouter: () => ({ replace: async () => { calls.push('leave') } }),
            },
            '@/api/staff': { staffOrders: {
                async collectTablePayment(id) { assert.equal(id, 12); calls.push('pay'); return paidOrder },
                async requestInvoice(id) {
                    assert.equal(id, 12)
                    calls.push('request')
                    if (!requestResults.shift()) throw new Error('offline')
                    return { ...paidOrder, invoice_requested_at: 'now' }
                },
            } },
            '@/api/menu': {},
            '@/composables/useAppDialog': { useAppDialog: () => ({ confirm(options) {
                if (options.confirmLabel === 'Thử gửi lại') { calls.push('retry'); return Promise.resolve(true) }
                assert.equal(options.cancelLabel, 'Không cần')
                calls.push('ask')
                return firstChoice
            } }) },
            '@/composables/useStaffUtils': { useToast: () => ({ success() {} }) },
            '@/composables/useRealtimeRefresh': { useRealtimeRefresh() {} },
            '@/stores/staffTables': { useTablesStore: () => ({ fetchAll: async () => { calls.push('tables') } }) },
            '@/utils/image': {}, '@/utils/realtime': {},
        }).default
        const scope = vue.effectScope()
        try {
            const state = scope.run(() => page.setup({}, { expose() {} }))
            state.order.value = { id: 12, status: 'SERVED', total_amount: 160000, items: [{ status: 'SERVED' }] }
            state.openPayment()
            state.confirmedReceived.value = true
            const payment = state.pay()
            await flush()
            assert.deepEqual(calls, ['pay', 'ask'])
            assert.equal(state.paymentOpen.value, false)
            assert.equal(state.busy.value, true)
            answer(accept)
            await payment
            assert.deepEqual(calls, expected)
        } finally {
            scope.stop()
        }
    }
})

test('waiter payment requires every active item to be served, including after opening the payment dialog', async () => {
    const source = readFileSync(new URL('../src/views/staff/waiter/WaiterOrderDetailView.vue', import.meta.url), 'utf8')
    const script = compileScript(parse(source).descriptor, { id: 'table-serving-payment' }).content
    let payments = 0
    const page = evaluate(script, {
        vue: { ...vue, onMounted() {}, onUnmounted() {} },
        'vue-router': {
            onBeforeRouteLeave() {}, onBeforeRouteUpdate() {},
            useRoute: () => ({ params: { id: 12 } }), useRouter: () => ({}),
        },
        '@/api/staff': { staffOrders: { async collectTablePayment() { payments++; throw new Error('Payment must not be called') } } },
        '@/api/menu': {}, '@/composables/useAppDialog': { useAppDialog: () => ({}) },
        '@/composables/useStaffUtils': { useToast: () => ({}) },
        '@/composables/useRealtimeRefresh': { useRealtimeRefresh() {} },
        '@/stores/staffTables': { useTablesStore: () => ({}) },
        '@/utils/image': {}, '@/utils/realtime': {},
    }).default
    const scope = vue.effectScope()
    try {
        const state = scope.run(() => page.setup({}, { expose() {} }))
        for (const status of ['PENDING', 'PREPARING', 'READY']) {
            for (const orderStatus of [status, 'SERVED']) {
                state.order.value = { id: 12, status: orderStatus, total_amount: 160000, items: [{ status: 'SERVED' }, { status }] }
                state.paymentOpen.value = false
                state.openPayment()
                assert.equal(state.paymentOpen.value, false)
                assert.equal(state.canCollectPayment.value, false)
                state.confirmedReceived.value = true
                await state.pay()
                assert.equal(payments, 0)
            }
        }
        for (const items of [[], [{ status: 'CANCELLED' }]]) {
            state.order.value = { id: 12, status: 'SERVED', total_amount: 160000, items }
            assert.equal(state.canCollectPayment.value, false)
        }
        state.order.value = { id: 12, status: 'SERVED', total_amount: 160000, items: [{ status: 'SERVED' }, { status: 'CANCELLED' }] }
        assert.equal(state.canCollectPayment.value, true)
        state.draft.value = [{ quantity: 1 }]
        assert.equal(state.canCollectPayment.value, false)
        state.draft.value = []
        state.openPayment()
        assert.equal(state.paymentOpen.value, true)
        state.order.value.items.push({ status: 'READY' })
        state.confirmedReceived.value = true
        await state.pay()
        assert.equal(state.canCollectPayment.value, false)
        assert.equal(payments, 0)
    } finally {
        scope.stop()
    }
})

test('cashier invoice payment uses one modal state and preserves invoice details on refresh', () => {
    const source = readFileSync(new URL('../src/views/staff/cashier/CashierInvoicesView.vue', import.meta.url), 'utf8')

    assert.doesNotMatch(source, /showPayment/)
    assert.match(source, /v-if="selected && !payment"/)
    assert.match(source, /v-if="payment"/)
    assert.match(source, /@click="openPaymentModal\(selected\)"/)
    assert.match(source, /selected\.value = \{ \.\.\.selected\.value, \.\.\.summary \}/)
    assert.doesNotMatch(source, /selected\.value = invoices\.value\.find/)
})

test('cashier delivery screen does not expose manager-only refund actions', () => {
    const source = readFileSync(new URL('../src/views/staff/manager/ManagerOnlineOrdersView.vue', import.meta.url), 'utf8')

    assert.match(source, /const isManager = computed\(\(\) => staffStore\.hasRole\('MANAGER'\)\)/)
    assert.match(source, /v-if="isManager" class="btn-danger-solid"/)
    assert.match(source, /v-if="isManager && o\.refund_pending"\s+class="btn-primary"[^>]+@click="confirmRefund\(o\)"/)
    assert.match(source, /if \(order\.refund_pending\) return 'refunds'/)
    assert.match(source, /Giải quyết hoàn tiền \(\{\{ ordersByTab\.refunds\.length \}\}\)/)
    assert.match(source, /if \(isManager\.value\) await loadNearestShippers\(\)/)
})
