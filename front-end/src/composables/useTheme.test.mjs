import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { runInNewContext } from 'node:vm'
import { test } from 'node:test'

const bootstrap = readFileSync(new URL('../../public/theme-bootstrap.js', import.meta.url), 'utf8')

for (const [saved, systemDark, pathname, expected] of [
  ['dark', false, '/', 'light'],
  ['light', true, '/', 'light'],
  ['system', true, '/', 'light'],
  ['system', false, '/', 'light'],
  ['dark', false, '/staff/manager/dashboard', 'light'],
  ['system', true, '/staff/shipper', 'light'],
]) {
  test(`saved ${saved} on ${pathname} chooses ${expected} before render`, () => {
    const root = { dataset: {}, style: {} }
    runInNewContext(bootstrap, {
      localStorage: { getItem: () => saved },
      matchMedia: () => ({ matches: systemDark }),
      document: { documentElement: root },
      location: { pathname },
    })
    assert.equal(root.dataset.theme, expected)
    assert.equal(root.style.colorScheme, expected)
  })
}
