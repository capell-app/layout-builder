import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { test } from 'node:test'
import { JSDOM } from 'jsdom'

const script = (name) =>
    readFileSync(
        new URL(
            `../../resources/views/livewire/filament/layout-builder/visual-editor/scripts/${name}.blade.php`,
            import.meta.url,
        ),
        'utf8',
    ).replace(/\{\{--[\s\S]*?--\}\}/g, '')

const labels = {
    move: 'Move',
    moveSection: 'Move section',
    moveWidget: 'Move widget',
    moveUp: 'Move up',
    moveDown: 'Move down',
    edit: 'Edit',
    addWidget: 'Add widget',
    addSection: '+ Add section',
    addBelow: 'Add below',
    hiddenWidget: 'Hidden from visitors: :widget',
    showAgain: 'Show it again',
    more: 'More',
    tips: { 'add-below': 'Add a widget below this one' },
}

const BUTTON_WIDTH = 64

// The canvas as the browser runs it, with the layout a browser would give the bars: jsdom has none, so a bar is as wide
// as its buttons, or as the max-width the editor gives it, whichever is smaller.
const openCanvas = (t, frameWidth, { hidden = false, phone = false } = {}) => {
    const page = new JSDOM('<p></p>', { pretendToBeVisual: true })
    page.window.matchMedia = () => ({ matches: phone })
    const dom = new JSDOM(
        '<body><section id="dom-hero"><div id="dom-hero-0">Hero</div><div id="dom-hero-1">More</div></section></body>',
        { pretendToBeVisual: true },
    )
    const win = dom.window
    const px = (value) => Number.parseFloat(value || '0') || 0

    Object.defineProperty(win.document.documentElement, 'clientWidth', {
        value: frameWidth,
    })
    Object.defineProperty(win.HTMLElement.prototype, 'offsetWidth', {
        get() {
            if (!this.classList.contains('clb-canvas-bar')) return 0

            const natural =
                this.querySelectorAll('button').length * BUTTON_WIDTH
            const max = this.style.maxWidth ? px(this.style.maxWidth) : Infinity

            return Math.min(natural, max)
        },
    })
    Object.defineProperty(win.HTMLElement.prototype, 'offsetHeight', {
        get() {
            if (!this.classList.contains('clb-canvas-bar')) return 0

            const natural =
                this.querySelectorAll('button').length * BUTTON_WIDTH
            const rows = Math.ceil(natural / (this.offsetWidth || 1))

            return rows * 28
        },
    })
    Object.defineProperty(win.HTMLElement.prototype, 'offsetLeft', {
        get: function () {
            return px(this.style.left)
        },
    })
    Object.defineProperty(win.HTMLElement.prototype, 'offsetTop', {
        get: function () {
            return px(this.style.top)
        },
    })
    win.HTMLElement.prototype.getBoundingClientRect = function () {
        return this.id === 'dom-hero'
            ? {
                  left: 0,
                  right: frameWidth,
                  top: 100,
                  bottom: 600,
                  width: frameWidth,
                  height: 500,
              }
            : this.id === 'dom-hero-0'
              ? {
                    left: 0,
                    right: frameWidth,
                    top: 100,
                    bottom: 300,
                    width: frameWidth,
                    height: 200,
                }
              : { left: 0, right: 0, top: 0, bottom: 0, width: 0, height: 0 }
    }
    win.scrollTo = () => {}

    const frame = { dataset: { url: 'x' }, style: {} }

    frame.contentDocument = win.document
    frame.contentWindow = win

    const windowBefore = globalThis.window

    globalThis.window = page.window
    t.after(() => {
        globalThis.window = windowBefore
    })

    const canvas = {
        editorRoot: {},
        ...new Function(
            `return {${script('canvas')}${script('drag')}${script('frame')}${script('theme')}${script('top-bar')}}`,
        )(),
        $refs: { canvasFrame: frame, canvasFramePayload: { dataset: {} } },
        activeBreakpoint: 'mobile',
        actionLoading: false,
        hasCanvasFrame: true,
        canvasView: 'preview',
        selectedNode: null,
        canvasFrameLabels: () => labels,
        previewPayloadElement: (name) => canvas.$refs[name],
        fitCanvasFrame: () => {},
        handleEscape: () => {},
        syncPreviewPayload() {
            this.previewContainerActions = {
                hero: {
                    domId: 'dom-hero',
                    containerKey: 'hero',
                    label: 'Hero',
                    position: 1,
                    widgetCount: 2,
                    canEditLayout: true,
                    canToggleHidden: true,
                    isLinkedToPreset: false,
                    isHidden: false,
                    isReorderLocked: false,
                },
            }
            this.previewWidgetActions = {
                'hero-0': {
                    domId: 'dom-hero-0',
                    containerKey: 'hero',
                    widgetIndex: 0,
                    label: 'Hero text',
                    canEditLayout: true,
                    canToggleHidden: true,
                    isHidden: hidden,
                },
                'hero-1': {
                    domId: 'dom-hero-1',
                    containerKey: 'hero',
                    widgetIndex: 1,
                    label: 'More text',
                    canEditLayout: true,
                },
            }
        },
    }

    canvas.prepareCanvasFrame()

    const point = (id) =>
        win.document
            .getElementById(id)
            .dispatchEvent(new win.MouseEvent('mouseover', { bubbles: true }))

    return { canvas, doc: win.document, point }
}

const bar = (doc, className) => doc.querySelector(`.${className}`)
const actions = (element) =>
    [...element.querySelectorAll('button')].map(
        (button) => button.dataset.clbPreviewAction,
    )
const box = (element) => ({
    left: element.offsetLeft,
    top: element.offsetTop,
    right: element.offsetLeft + element.offsetWidth,
    bottom: element.offsetTop + element.offsetHeight,
})

test('the strip on a widget keeps only move, add below and More, and the section keeps its own to itself', (t) => {
    // Bug caught: one click put two strips of nine buttons over the page.
    const { doc, point } = openCanvas(t, 1200)

    point('dom-hero-0')

    const widget = bar(doc, 'clb-canvas-widget')

    assert.deepEqual(actions(widget), [undefined, 'add-below', 'more'])
    assert.ok(widget.querySelector('.clb-canvas-handle'))
    assert.equal(bar(doc, 'clb-canvas-section'), null)
    assert.equal(doc.querySelectorAll('.clb-canvas-insert').length, 1)
    // The page's share of the twenty controls in view; VisualEditorControlsInViewTest counts the bar and the panel.
    assert.ok(
        doc.querySelectorAll('#clb-canvas-overlay button').length <= 4,
        'more than four buttons over the page',
    )
    assert.equal(
        widget.querySelector('[data-clb-preview-action="add-below"]').title,
        'Add a widget below this one',
    )

    point('dom-hero')

    assert.deepEqual(actions(bar(doc, 'clb-canvas-section')), [
        undefined,
        'add-widget',
        'more',
    ])
    assert.equal(bar(doc, 'clb-canvas-widget'), null)
})

test('a widget whose words alone may be changed has no buttons over it, and Enter opens its panel', (t) => {
    // Bug caught: More stood over every widget for people who may not arrange the page, and opened nothing.
    const { canvas, doc, point } = openCanvas(t, 1200)
    const opened = []
    const widget = doc.getElementById('dom-hero-0')

    canvas.previewContainerActions.hero.canEditLayout = false
    Object.assign(canvas.previewWidgetActions['hero-0'], {
        canEditLayout: false,
        canEditContent: true,
        canToggleHidden: false,
    })
    canvas.selectPreviewNode = (node) => opened.push(node) > 0
    canvas.wantInspectorField = (wanted) => opened.push(wanted)
    point('dom-hero-0')

    assert.equal(doc.querySelectorAll('#clb-canvas-overlay button').length, 0)

    widget.focus()
    widget.dispatchEvent(
        new doc.defaultView.KeyboardEvent('keydown', {
            key: 'Enter',
            bubbles: true,
            cancelable: true,
        }),
    )

    assert.deepEqual(opened, ['hero-0', '*'])
})

test('a hidden widget is one line that says so, with a button that shows it again', async (t) => {
    const { canvas, doc } = openCanvas(t, 1200, { hidden: true })
    const calls = []
    const line = () => bar(doc, 'clb-canvas-hidden-line')

    canvas.runPreviewAction = (...call) => calls.push(call.slice(0, 2))
    canvas.previewWidgetActions['hero-0'].label = 'Hero <b>text</b>'
    canvas.drawCanvasFrameOverlay()

    assert.equal(doc.querySelectorAll('.clb-canvas-hidden-line').length, 1)
    assert.equal(
        line().querySelector('span').textContent,
        'Hidden from visitors: Hero <b>text</b>',
    )
    assert.equal(line().querySelector('b'), null)
    assert.ok(doc.getElementById('dom-hero-0').hasAttribute('data-clb-hidden'))
    assert.match(
        canvas.canvasFrameStyles(),
        /\[data-clb-hidden\] > \* \{ display: none/,
    )

    // By keyboard: the line's button takes the focus, keeps it when the bars are drawn again, and works.
    line().querySelector('button').focus()
    canvas.drawCanvasFrameOverlay()
    assert.equal(doc.activeElement.textContent, 'Show it again')
    doc.activeElement.click()

    assert.deepEqual(calls, [
        ['toggleWidgetHidden', { containerKey: 'hero', widgetIndex: 0 }],
    ])

    // Once the page is drawn without the line, the focus is on the widget and not lost.
    canvas.canvasKeyboard().active = true
    line().querySelector('button').click()
    doc.getElementById('dom-hero-0').tabIndex = 0
    canvas.previewWidgetActions['hero-0'].isHidden = false
    doc.getElementById('dom-hero-0').removeAttribute('data-clb-hidden')
    canvas.restorePreviewMoveFocus()
    assert.equal(
        doc.activeElement.closest('[data-clb-preview-node]').dataset
            .clbPreviewNode,
        'hero-0',
    )
    canvas.canvasKeyboard().active = false
    doc.getElementById('dom-hero-0').setAttribute('data-clb-hidden', '')

    canvas.previewWidgetActions['hero-0'].canToggleHidden = false
    canvas.drawCanvasFrameOverlay()
    assert.equal(line().querySelector('button'), null)
})

test('a phone has no buttons over the page, apart from the one that shows a hidden widget again', (t) => {
    const { doc, point } = openCanvas(t, 390, { hidden: true, phone: true })

    point('dom-hero-0')

    assert.deepEqual(
        [...doc.querySelectorAll('#clb-canvas-overlay button')].map(
            (button) => button.textContent,
        ),
        ['Show it again'],
    )
})

test('the strip sits above its item, and at the foot of the first item of the page', (t) => {
    // Bug caught: the strip covered the heading of the first item, or the logo in the site header above it.
    const { canvas, doc, point } = openCanvas(t, 375)
    const place = (id, top, bottom) => {
        doc.getElementById(id).getBoundingClientRect = () => ({
            left: 0,
            right: 375,
            top,
            bottom,
            width: 375,
            height: bottom - top,
        })
    }

    place('dom-hero-1', 300, 600)
    point('dom-hero-1')

    let widget = box(bar(doc, 'clb-canvas-widget'))

    assert.ok(widget.bottom <= 300, JSON.stringify(widget))
    assert.ok(widget.left >= 0 && widget.right <= 375, JSON.stringify(widget))

    // With a site header of 100 pixels above it, and with nothing above it.
    for (const top of [100, 0]) {
        place('dom-hero', top, 600)
        place('dom-hero-0', top, 300)
        point('dom-hero-0')
        canvas.drawCanvasFrameOverlay()
        widget = box(bar(doc, 'clb-canvas-widget'))

        assert.ok(
            widget.top > top + 100 && widget.bottom <= 300,
            JSON.stringify(widget),
        )
    }

    assert.match(
        canvas.canvasFrameStyles(),
        /\.clb-canvas-bar\s*\{[^}]*flex-wrap:\s*wrap/,
    )
})
