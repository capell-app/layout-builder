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
    duplicate: 'Duplicate',
    hide: 'Hide',
    show: 'Show',
    remove: 'Remove',
}

const BUTTON_WIDTH = 64

// The canvas as the browser runs it, with the layout a browser would give the bars: jsdom has none, so a bar is as wide
// as its buttons, or as the max-width the editor gives it, whichever is smaller.
const openCanvas = (t, frameWidth) => {
    const page = new JSDOM('<p></p>', { pretendToBeVisual: true })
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
            `return {${script('canvas')}${script('drag')}${script('frame')}${script('theme')}}`,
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

test('Hide is never the neighbour of Add widget, and the styles give it a gap', (t) => {
    // Bug caught: Hide acts in one click, so it must not be an easy miss for the button beside it.
    const { canvas, doc, point } = openCanvas(t, 1200)

    point('dom-hero')

    const order = actions(bar(doc, 'clb-canvas-section'))
    const add = order.indexOf('add-widget')
    const hide = order.indexOf('toggle-hidden')

    assert.ok(add >= 0 && hide >= 0)
    assert.ok(Math.abs(hide - add) >= 2, order.join(' '))
    assert.match(
        canvas.canvasFrameStyles(),
        /button\[data-clb-preview-action="toggle-hidden"\]\s*\{[^}]*margin-left:\s*\d+px/,
    )
})

test('on a 375px canvas the section toolbar stays inside the frame and the widget toolbar does not cover it', (t) => {
    // Bug caught: at phone width the section toolbar ran past the right edge (Remove cut off) and the widget toolbar sat on top of it.
    const frameWidth = 375
    const { canvas, doc, point } = openCanvas(t, frameWidth)

    point('dom-hero-0')

    const section = bar(doc, 'clb-canvas-section')
    const widget = bar(doc, 'clb-canvas-widget')

    assert.ok(section && widget)

    for (const element of [section, widget]) {
        const { left, right } = box(element)

        assert.ok(left >= 0, `left ${left}`)
        assert.ok(right <= frameWidth, `right ${right}`)
    }

    const a = box(section)
    const b = box(widget)
    const overlap =
        a.left < b.right &&
        b.left < a.right &&
        a.top < b.bottom &&
        b.top < a.bottom

    assert.equal(overlap, false, JSON.stringify({ a, b }))
    assert.match(
        canvas.canvasFrameStyles(),
        /\.clb-canvas-bar\s*\{[^}]*flex-wrap:\s*wrap/,
    )
})
