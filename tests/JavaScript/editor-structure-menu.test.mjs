import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { after, before, test } from 'node:test'
import { chromium } from 'playwright'

const read = (path) =>
    readFileSync(new URL(`../../../../${path}`, import.meta.url), 'utf8')
const tree = read(
    'packages/layout-builder/resources/views/livewire/filament/layout-builder/visual-tree.blade.php',
)
const styles =
    read('vendor/filament/filament/dist/theme.css') +
    read(
        'packages/layout-builder/resources/css/layout-builder/admin/capell-layout-filament.css',
    )
const dropdown = tree.match(
    /<x-filament::dropdown\s+class="layout-builder-layout-actions-dropdown"([\s\S]*?)>\n/,
)[1]

// Filament's own dropdown, with what the Structure panel asks of it.
const float = [
    'x-float',
    `placement.${dropdown.match(/placement="([^"]+)"/)[1]}`,
    dropdown.includes(':flip="false"') ? null : 'flip',
    dropdown.includes(':shift="true"') ? 'shift' : null,
    'offset',
]
    .filter(Boolean)
    .join('.')
const width = dropdown.match(/\bwidth="([^"]+)"/)[1]
const label = (language, key) =>
    read(`packages/layout-builder/resources/lang/${language}/button.php`).match(
        new RegExp(`^    '${key}' => '([^']+)'`, 'm'),
    )[1]
const entry = (words) =>
    `<button type="button" class="fi-dropdown-list-item"><svg class="fi-icon fi-size-md"></svg><span class="fi-dropdown-list-item-label">${words}</span></button>`
const panel = (language) => `<div class="layout-builder-tree">
    <div class="layout-builder-tree-header">
        <div><h2>Layout structure</h2><p class="layout-builder-tree-counts">3 areas, 12 widgets</p></div>
        <div class="layout-builder-tree-header-actions">
            <div class="fi-dropdown layout-builder-layout-actions-dropdown" x-data="filamentDropdown({ isMenu: true })">
                <div class="fi-dropdown-trigger" x-on:mousedown="toggle($event)"><button type="button" class="fi-icon-btn fi-size-sm" style="width: 2rem; height: 2rem">+</button></div>
                <div x-cloak ${float}="{ offset: 8 }" x-ref="panel" role="menu" class="fi-dropdown-panel ${width.startsWith('!') ? width : `fi-width-${width}`}"><div class="fi-dropdown-list">
                    ${['add_widget', 'add_container', 'browse_starter_layouts'].map((key) => entry(label(language, key))).join('')}
                </div></div>
            </div>
            <button type="button" class="layout-builder-tree-collapse-button" style="width: 2rem; height: 2rem">x</button>
        </div>
    </div>
    <label class="layout-builder-tree-search"><input type="search"></label>
</div>`

let browser
before(async () => {
    browser = await chromium.launch({ channel: process.env.PLAYWRIGHT_CHANNEL })
})
after(async () => {
    await browser?.close()
})

for (const [width, place, language] of [
    [1440, 'the panel beside the page', 'en'],
    [1440, 'the panel beside the page', 'de'],
    [1115, 'the drawer over the page', 'en'],
    [360, 'the drawer on a phone', 'en'],
    [360, 'the drawer on a phone', 'de'],
]) {
    test(`the "+" menu of Structure can be read and pressed at ${width}, in ${place}, in "${language}"`, async (t) => {
        // Bugs caught: the menu opened off the left edge, the search box lay over its first entries, and below 1152px the
        // editor's bar lay over the drawer's own buttons. The last entry read "Browse starter l…".
        const page = await browser.newPage({ viewport: { width, height: 800 } })
        t.after(() => page.close())

        const inPanel = `<aside class="layout-builder-visual-panel layout-builder-visual-panel-tree">${panel(language)}</aside><main class="layout-builder-visual-canvas"></main>`
        const inDrawer = `<aside class="layout-builder-responsive-drawer layout-builder-responsive-drawer-left">${panel(language)}</aside>`

        await page.setContent(`<!doctype html><html><head><style>${styles}
            .\\!w-auto { width: auto !important; } body { margin: 0; font-family: Arial, sans-serif; } [x-cloak] { display: none !important; }</style></head><body>
            <div class="layout-builder-fullscreen"><header class="layout-builder-fullscreen-bar"></header><div class="layout-builder-fullscreen-body"><div>
                <section class="layout-builder-visual-editor"><div class="layout-builder-visual-grid">${width > 1152 ? inPanel : inDrawer}</div></section>
            </div></div></div></body></html>`)
        await page.addScriptTag({
            content: read('vendor/filament/support/dist/index.js'),
        })
        await page.addScriptTag({
            content: read('vendor/livewire/livewire/dist/livewire.js'),
        })
        await page.evaluate(() => window.Alpine.start())
        await page
            .locator('.fi-dropdown-trigger button')
            .click({ timeout: 2000 })
        await page
            .locator('.fi-dropdown-list-item')
            .first()
            .waitFor({ timeout: 2000 })

        const covered = await page.evaluate(() =>
            [...document.querySelectorAll('.fi-dropdown-list-item')]
                .filter((entry) => {
                    const box = entry.getBoundingClientRect()
                    const words = entry.lastElementChild

                    if (words.scrollWidth > words.clientWidth) {
                        return true
                    }

                    return [box.left + 1, box.right - 1].some(
                        (x) =>
                            document
                                .elementFromPoint(x, (box.top + box.bottom) / 2)
                                .closest('button') !== entry,
                    )
                })
                .map((entry) => entry.textContent),
        )

        assert.deepEqual(covered, [])
    })
}
