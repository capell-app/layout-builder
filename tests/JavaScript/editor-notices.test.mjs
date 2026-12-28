import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { after, before, test } from 'node:test'
import { chromium } from 'playwright'

const read = (path) =>
    readFileSync(new URL(`../../../../${path}`, import.meta.url), 'utf8')
const styles =
    read('vendor/filament/filament/dist/theme.css') +
    read(
        'packages/layout-builder/resources/css/layout-builder/admin/capell-layout-filament.css',
    )

let browser
before(async () => {
    browser = await chromium.launch({ channel: process.env.PLAYWRIGHT_CHANNEL })
})
after(async () => {
    await browser?.close()
})

const notice =
    '<div class="fi-no-notification"><div class="fi-no-notification-main"><div class="fi-no-notification-text"><h3 class="fi-no-notification-title">Widget updated successfully</h3></div></div></div>'

for (const dir of ['ltr', 'rtl']) {
    for (const width of [1440, 1115, 360]) {
        test(`a message covers no button of the bar or the panel at ${width}px, ${dir}`, async (t) => {
            // Bug caught: "Widget updated successfully" lay over Save Layout, and later over the panel's Close.
            const page = await browser.newPage({
                viewport: { width, height: 900 },
            })
            t.after(() => page.close())

            await page.setContent(`<!doctype html><html dir="${dir}"><head><style>${styles}
                body { margin: 0; font-family: Arial, sans-serif; }</style></head><body>
                <div class="layout-builder-fullscreen">
                    <header class="layout-builder-fullscreen-bar"><button class="layout-builder-save">Save Layout</button></header>
                    <div class="layout-builder-fullscreen-body"><div><section class="layout-builder-visual-editor" data-inspector-open="true"><div class="layout-builder-visual-grid">
                        <aside class="layout-builder-visual-panel layout-builder-visual-panel-tree"></aside><main class="layout-builder-visual-canvas"></main>
                        <aside class="layout-builder-inspector-panel"><div class="layout-builder-inspector-header"><h2>Quote hero</h2><div class="layout-builder-inspector-header-actions"><button>More</button><button>Close</button></div></div></aside>
                    </div></section></div></div>
                </div>
                <div class="fi-no fi-align-end fi-vertical-align-start">${notice}${notice}</div></body></html>`)

            const { covered, outOfSight } = await page.evaluate(() => {
                const box = (element) => element.getBoundingClientRect()
                const notices = [
                    ...document.querySelectorAll('.fi-no-notification'),
                ].map(box)

                return {
                    covered: [...document.querySelectorAll('button')]
                        .filter((button) =>
                            notices.some(
                                (notice) =>
                                    box(button).left < notice.right &&
                                    box(button).right > notice.left &&
                                    box(button).top < notice.bottom &&
                                    box(button).bottom > notice.top,
                            ),
                        )
                        .map((button) => button.textContent),
                    outOfSight: notices.filter(
                        (notice) =>
                            notice.width < 200 ||
                            notice.left < 0 ||
                            notice.right > window.innerWidth,
                    ).length,
                }
            })

            assert.deepEqual(covered, [])
            assert.equal(outOfSight, 0)
        })
    }
}
