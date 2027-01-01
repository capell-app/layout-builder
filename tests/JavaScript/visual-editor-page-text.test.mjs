import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { after, before, test } from 'node:test'
import { chromium } from 'playwright'

// Outcome: the scripts run in a real browser below, and the tests check what the page shows and sends.
const script = (name) =>
    readFileSync(
        new URL(
            `../../resources/views/livewire/filament/layout-builder/visual-editor/scripts/${name}.blade.php`,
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

// A page that draws one widget as two blocks, and a header that belongs to no widget.
const openCanvas = async (t) => {
    const page = await browser.newPage({
        viewport: { width: 1000, height: 800 },
    })
    page.setDefaultTimeout(3000)
    t.after(() => page.close())

    await page.setContent(
        "<iframe data-url=\"/canvas\" style=\"width: 900px; height: 700px\" srcdoc=\"<header><p id='menu'>Menu</p></header><section id='area'><div id='text'><h1>Terms</h1></div></section><div data-layout-widget-part='text'><p id='body'>Plain summary</p></div>\"></iframe>",
    )
    await page.frames()[1].waitForSelector('#body')
    page.on('pageerror', (error) => assert.fail(error))
    await page.evaluate((body) => {
        window.selected = []
        window.notes = []
        window.FilamentNotification = class {
            title(words) {
                window.notes.push(words)
                return this
            }
            info() {
                return this
            }
            send() {}
        }
        window.editor = {
            editorRoot: {},
            activeBreakpoint: 'desktop',
            hasCanvasFrame: true,
            canvasView: 'preview',
            selectedNode: null,
            ...new Function(`return {${body}}`)(),
            $refs: { canvasFrame: document.querySelector('iframe') },
            previewPayloadElement: () => ({
                dataset: {
                    url: '#',
                    labels: JSON.stringify({ notAWidget: 'Not a widget' }),
                },
            }),
            applyThemePreview() {},
            markSelectedTreeNode() {},
            fitCanvasFrame() {},
            syncPreviewPayload() {},
            selectPreviewNode(handle) {
                window.selected.push(handle)
                this.selectedNode = handle
            },
            previewContainerActions: {
                area: {
                    domId: 'area',
                    containerKey: 'main',
                    label: 'Main',
                    position: 0,
                    widgetCount: 1,
                },
            },
            previewWidgetActions: {
                text: {
                    domId: 'text',
                    containerKey: 'main',
                    widgetIndex: 0,
                    label: 'Page content',
                    canEditLayout: true,
                },
            },
        }
        window.editor.prepareCanvasFrame()
    }, ['canvas', 'drag', 'frame', 'theme'].map(script).join(''))

    return { page, frame: page.frames()[1] }
}

test('a click on any block a widget draws chooses that widget', async (t) => {
    // Bug caught: the text of a page stood beside the element with the widget's id, so a click on it did nothing.
    const { page, frame } = await openCanvas(t)

    await frame.locator('#body').click()

    assert.deepEqual(await page.evaluate(() => window.selected), ['text'])
    assert.equal(
        await page.evaluate(() => window.capellClickedWords),
        'Plain summary',
    )
    assert.deepEqual(await page.evaluate(() => window.notes), [])
})

test('a click on words that belong to no widget says so', async (t) => {
    const { page, frame } = await openCanvas(t)

    await frame.locator('#menu').click()

    assert.deepEqual(await page.evaluate(() => window.selected), [])
    assert.deepEqual(await page.evaluate(() => window.notes), ['Not a widget'])
})
