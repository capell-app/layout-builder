import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { after, before, test } from 'node:test'
import { fileURLToPath } from 'node:url'
import { chromium } from 'playwright'

const repository = fileURLToPath(new URL('../../../../', import.meta.url))
const read = (path) => readFileSync(repository + path, 'utf8')
const styles =
    read('vendor/filament/filament/dist/theme.css') +
    read(
        'packages/layout-builder/resources/css/layout-builder/admin/capell-layout-filament.css',
    )

// The window as Filament draws it for a Width::Screen action with a fixed head and foot.
const window = `
<div class="fi-modal fi-align-start fi-width-screen fi-modal-has-sticky-header fi-modal-has-sticky-footer fi-modal-open">
  <div class="fi-modal-window-ctn">
    <form class="fi-modal-window fi-modal-window-has-content fi-modal-window-has-footer fi-align-start fi-width-screen">
      <div class="fi-modal-header"><div><h2 class="fi-modal-heading">Text of “Club”</h2><p class="fi-modal-description">This is the page's own text.</p></div></div>
      <div class="fi-modal-content"><div style="height:3000px;flex:none"></div><input id="last"></div>
      <div class="fi-modal-footer"><div class="fi-modal-footer-actions"><button>Save changes</button></div></div>
    </form>
  </div>
</div>`

let browser
before(async () => {
    browser = await chromium.launch({ channel: process.env.PLAYWRIGHT_CHANNEL })
})
after(async () => browser?.close())

for (const [width, height] of [
    [1280, 800],
    [390, 844],
    [1280, 360],
])
    test(`the wheel reaches the last field of a full-screen window at ${width} by ${height}`, async () => {
        const page = await browser.newPage({ viewport: { width, height } })
        await page.setContent(`<style>${styles}</style>${window}`)
        await page.mouse.move(width / 2, height / 2)
        await page.mouse.wheel(0, 5000)
        await page.waitForTimeout(200)

        const seen = await page.evaluate(() => {
            const box = (selector) =>
                document.querySelector(selector).getBoundingClientRect()

            return {
                last: box('#last').bottom,
                top: box('#last').top,
                head: box('.fi-modal-header').bottom,
                foot: box('.fi-modal-footer').top,
                footEnd: box('.fi-modal-footer').bottom,
            }
        })

        assert.ok(
            seen.last <= seen.foot && seen.top >= seen.head,
            `the last field is out of reach: ${JSON.stringify(seen)}`,
        )
        assert.ok(seen.footEnd <= height + 1, 'Save stays in sight')
        await page.close()
    })
