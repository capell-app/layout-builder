import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { after, before, test } from 'node:test'
import { chromium } from 'playwright'

// Outcome: the script runs in a real browser below, and the tests check what the form does.
const body = readFileSync(
    new URL(
        '../../resources/views/livewire/filament/layout-builder/visual-editor/scripts/page-form.blade.php',
        import.meta.url,
    ),
    'utf8',
).replace(/\{\{--[\s\S]*?--\}\}/g, '')

let browser
before(async () => {
    browser = await chromium.launch({ channel: process.env.PLAYWRIGHT_CHANNEL })
})
after(async () => {
    await browser?.close()
})

// A page form with its header, the line with the date above it, and the editor in it.
const openForm = async (t) => {
    const page = await browser.newPage()
    page.setDefaultTimeout(3000)
    t.after(() => page.close())
    page.on('pageerror', (error) => assert.fail(error))
    await page.setContent(`<div style="height: 3000px">
        <div class="fi-header-actions-ctn"><button id="publish" wire:click="mountAction('publish')">Publish</button></div>
        <p data-page-saving-line><button id="date" wire:click="mountAction('schedulePage')">Change</button><button id="discard" wire:click="mountAction('discardPageDraft')">Discard</button></p>
        <form><div data-layout-builder-lock-scope><div id="editor"><button type="button" id="inside" wire:click="save">Inside</button></div></div></form>
    </div>`)
    await page.evaluate((script) => {
        window.happened = []
        for (const button of document.querySelectorAll('button')) {
            button.addEventListener('click', () =>
                window.happened.push(button.id),
            )
        }
        const root = document.querySelector('#editor')
        // What Alpine does when it starts the component, on arrival and again after some answers of the server.
        window.start = () => {
            window.editor?.pageFormListeners?.abort()
            document.documentElement.classList.remove(
                'layout-builder-full-window-open',
            )
            window.editor = {
                ...new Function(`return {${script}}`)(),
                editorRoot: root,
                $root: root,
                $nextTick: (next) => next(),
                $wire: {
                    inPageForm: true,
                    keepForPageForm: async () => {
                        window.happened.push('kept')
                        return window.keeps
                    },
                },
                unsaved: true,
                hasUnsavedLayoutChanges() {
                    return this.unsaved
                },
                uploadsInInspector: () => false,
                selectedPreviewAction: () => null,
            }
            window.editor.joinPageForm()
        }
        window.keeps = true
        window.start()
    }, body)

    return page
}

const press = async (page, id) => {
    await page.evaluate((button) => {
        window.happened.length = 0
        document.getElementById(button).click()
    }, id)
    await page.waitForTimeout(150)

    return page.evaluate(() => window.happened)
}

test('the editor keeps its work before the form saves, publishes or changes its date', async (t) => {
    const page = await openForm(t)

    assert.deepEqual(await press(page, 'publish'), ['kept', 'publish'])
    assert.deepEqual(await press(page, 'date'), ['kept', 'date'])
    assert.deepEqual(await press(page, 'discard'), ['discard'])
    assert.deepEqual(await press(page, 'inside'), ['inside'])
})

test('the form does not save while the editor could not keep its work', async (t) => {
    const page = await openForm(t)
    await page.evaluate(() => (window.keeps = false))

    assert.deepEqual(await press(page, 'publish'), ['kept'])
})

test('full screen stays when the component starts again, and gives the page back where it stood', async (t) => {
    const page = await openForm(t)
    const isFull = () =>
        page.evaluate(() => [
            window.editor.fullWindow,
            document.documentElement.classList.contains(
                'layout-builder-full-window-open',
            ),
        ])

    await page.evaluate(() => {
        window.scrollTo(0, 400)
        window.editor.toggleFullWindow()
    })
    assert.deepEqual(await isFull(), [true, true])

    await page.evaluate(() => {
        window.scrollTo(0, 0)
        window.start()
    })
    assert.deepEqual(await isFull(), [true, true])

    await page.evaluate(() => window.editor.toggleFullWindow(false))
    assert.deepEqual(await isFull(), [false, false])
    assert.equal(await page.evaluate(() => window.scrollY), 400)

    await page.evaluate(() => window.start())
    assert.deepEqual(await isFull(), [false, false])
})
