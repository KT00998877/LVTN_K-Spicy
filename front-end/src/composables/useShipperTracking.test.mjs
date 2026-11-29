import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import ts from 'typescript'
import * as vue from 'vue'
import * as axios from 'axios'

function load(path, modules) {
    const source = readFileSync(new URL(path, import.meta.url), 'utf8')
    const code = ts.transpileModule(source, {
        compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022 },
    }).outputText
    const module = { exports: {} }
    new Function('require', 'module', 'exports', code)(name => modules[name], module, module.exports)
    return module.exports
}

const point = { latitude: 10.039, longitude: 105.77, is_fresh: true, status: 'DELIVERING' }

test('GPS API accepts valid coordinates and discards positions outside delivery', async () => {
    let payload = { data: point }
    const signal = new AbortController().signal
    const { getShipperLocation } = load('../api/orders.ts', {
        './client': { __esModule: true, default: { get: async (path, options) => {
            assert.equal(path, '/orders/me/17/shipper-location')
            assert.equal(options.signal, signal)
            return { data: payload }
        } } },
    })
    assert.deepEqual(await getShipperLocation(17, signal), { status: 'DELIVERING', location: point })
    payload = { status: 'DELIVERED', data: point }
    assert.deepEqual(await getShipperLocation(17, signal), { status: 'DELIVERED', location: null })
    payload = { status: 'DELIVERING', data: { ...point, latitude: NaN } }
    assert.deepEqual(await getShipperLocation(17, signal), { status: 'DELIVERING', location: null })
})

test('tracking refresh keeps the last known point on failure and stops after delivery', async () => {
    let result = { status: 'DELIVERING', location: point }
    let failure
    let enabled
    let calls = 0
    const { useShipperTracking } = load('./useShipperTracking.ts', {
        vue, axios,
        '@/api/orders': { getShipperLocation: async () => {
            calls++
            if (failure) throw failure
            return result
        } },
        './useRealtimeRefresh': { useRealtimeRefresh: (_, canRefresh, interval) => {
            enabled = canRefresh
            assert.equal(interval, 10_000)
        } },
    })
    const scope = vue.effectScope()
    try {
        const tracking = scope.run(() => useShipperTracking(() => '17'))
        await Promise.resolve()
        assert.deepEqual(tracking.location.value, point)

        failure = Error('temporary connection error')
        await tracking.refresh()
        assert.deepEqual(tracking.location.value, { ...point, is_fresh: false })
        assert.equal(enabled(), true)

        failure = null
        result = { status: 'DELIVERED', location: null }
        await tracking.refresh()
        assert.equal(tracking.location.value, null)
        assert.equal(tracking.status.value, 'DELIVERED')
        assert.equal(enabled(), false)
        await tracking.refresh()
        assert.equal(calls, 3)
    } finally {
        scope.stop()
    }
})

test('switching orders aborts old GPS requests and access loss removes the marker', async () => {
    const requests = []
    const { useShipperTracking } = load('./useShipperTracking.ts', {
        vue, axios,
        '@/api/orders': { getShipperLocation: (id, signal) => new Promise((resolve, reject) => {
            requests.push({ id, signal, resolve, reject })
        }) },
        './useRealtimeRefresh': { useRealtimeRefresh() {} },
    })
    const scope = vue.effectScope()
    try {
        const id = vue.ref('17')
        const tracking = scope.run(() => useShipperTracking(() => id.value))
        id.value = '18'
        assert.deepEqual(requests.map(request => request.id), ['17', '18'])
        assert.equal(requests[0].signal.aborted, true)

        const currentPoint = { ...point, latitude: 10.04 }
        requests[1].resolve({ status: 'DELIVERING', location: currentPoint })
        requests[0].resolve({ status: 'DELIVERING', location: point })
        await Promise.resolve()
        assert.deepEqual(tracking.location.value, currentPoint)

        const refresh = tracking.refresh()
        requests[2].reject({ isAxiosError: true, response: { status: 404 } })
        await refresh
        assert.equal(tracking.location.value, null)
        await tracking.refresh()
        assert.equal(requests.length, 3)
    } finally {
        scope.stop()
    }
})
