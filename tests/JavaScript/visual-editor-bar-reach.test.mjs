import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { after, before, test } from 'node:test'
import { chromium } from 'playwright'

const script = (name) =>
    readFileSync(
        new URL(
            `../../resources/views/livewire/filament/layout-builder/visual-editor/scripts/${name}.blade.php`,
            import.meta.url,
        ),
        'utf8',
    ).replace(/\{\{--[\s\S]*?--\}\}/g, '')
const labels = { addBelow: 'Add below', more: 'More', move: 'Move' }

let browser
before(async () => {
    browser = await chromium.launch({ channel: process.env.PLAYWRIGHT_CHANNEL })
})
after(async () => {
    await browser?.close()
})

// Two widgets, one above the other, in a real frame. The lower one's bar stands over the upper one.
const openCanvas = async (t) => {
    const page = await browser.newPage({
        viewport: { width: 1000, height: 800 },
    })
    page.setDefaultTimeout(3000)
    t.after(() => page.close())

    await page.setContent(
        "<body style=\"margin: 0\"><iframe data-url=\"/canvas\" style=\"border: 0; width: 1000px; height: 800px\" srcdoc=\"<body style='margin: 0'><section id='area'><div id='upper' style='height: 300px'>Upper</div><div id='lower' style='height: 300px'>Lower</div></section></body>\"></iframe></body>",
    )
    await page.frames()[1].waitForSelector('#lower')
    page.on('pageerror', (error) => assert.fail(error))
    await page.evaluate(
        ([body, words]) => {
            const widget = (domId, widgetIndex) => ({
                domId,
                containerKey: 'main',
                widgetIndex,
                label: domId,
                canEditLayout: true,
            })
            const payload = {
                dataset: { url: '#', labels: JSON.stringify(words) },
            }

            window.editor = {
                editorRoot: {},
                activeBreakpoint: 'desktop',
                hasCanvasFrame: true,
                canvasView: 'preview',
                selectedNode: null,
                ...new Function(`return {${body}}`)(),
                $refs: { canvasFrame: document.querySelector('iframe') },
                previewPayloadElement: () => payload,
                applyThemePreview() {},
                markSelectedTreeNode() {},
                fitCanvasFrame() {},
                syncPreviewPayload() {},
                previewContainerActions: {
                    area: {
                        domId: 'area',
                        containerKey: 'main',
                        label: 'Main',
                        position: 0,
                        widgetCount: 2,
                    },
                },
                previewWidgetActions: {
                    upper: widget('upper', 0),
                    lower: widget('lower', 1),
                },
            }
            window.editor.prepareCanvasFrame()
        },
        [['canvas', 'drag', 'frame', 'theme'].map(script).join(''), labels],
    )

    const bar = page.frames()[1].locator('.clb-canvas-widget')

    return {
        page,
        owner: () => bar.getAttribute('data-clb-preview-node'),
        addBelow: () =>
            bar.locator('[data-clb-preview-action="add-below"]').boundingBox(),
    }
}

for (const [from, x] of [
    ['straight below it', 90],
    ['the middle', 500],
    ['the far side', 950],
]) {
    test(`"Add below" stays while the pointer moves to it from ${from}`, async (t) => {
        // Bug caught: the way to the bar leads over the section above, whose own bar took its place before a click.
        const { page, owner, addBelow } = await openCanvas(t)

        await page.mouse.move(x, 420, { steps: 3 })
        assert.equal(await owner(), 'lower')

        const button = await addBelow()

        await page.mouse.move(
            button.x + button.width / 2,
            button.y + button.height / 2,
            { steps: 40 },
        )
        await page.waitForTimeout(450)

        assert.equal(await owner(), 'lower')
        assert.deepEqual(await addBelow(), button)
    })
}

test('the section above shows its own bar once the pointer rests on it, or passes the bar by', async (t) => {
    const { page, owner } = await openCanvas(t)

    await page.mouse.move(500, 420, { steps: 3 })
    await page.mouse.move(500, 292, { steps: 4 })
    await page.waitForTimeout(450)
    assert.equal(await owner(), 'upper')

    await page.mouse.move(500, 420, { steps: 3 })
    await page.waitForTimeout(450)
    assert.equal(await owner(), 'lower')
    await page.mouse.move(700, 100, { steps: 10 })
    await page.waitForTimeout(450)
    assert.equal(await owner(), 'upper')
})
