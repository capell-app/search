import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import vm from 'node:vm'

const script = readFileSync(
    process.argv[2] ??
        new URL('../../resources/dist/search-modal.js', import.meta.url),
    'utf8',
)

const hintIn = (userAgent) => {
    const hint = { textContent: 'Ctrl K' }
    const document = new EventTarget()
    document.querySelector = () => null
    document.querySelectorAll = (selector) =>
        selector === '[data-site-search-shortcut]' ? [hint] : []
    const window = new EventTarget()
    window.navigator = { userAgent }
    vm.runInContext(script, vm.createContext({ window, document }))

    return hint.textContent
}

assert.equal(hintIn('Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)'), '⌘K')
assert.equal(hintIn('Mozilla/5.0 (Windows NT 10.0; Win64; x64)'), 'Ctrl K')
