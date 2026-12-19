import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { test } from 'node:test'

const script = (name) =>
    readFileSync(
        new URL(
            `../../resources/views/livewire/filament/layout-builder/visual-editor/scripts/${name}.blade.php`,
            import.meta.url,
        ),
        'utf8',
    ).replace(/\{\{--[\s\S]*?--\}\}/g, '')

const element = (dataset = {}) => ({
    dataset,
    children: [],
    style: {},
    listeners: {},
    offsetWidth: 10,
    offsetHeight: 10,
    offsetLeft: 100,
    classList: { add: () => {}, remove: () => {}, toggle: () => {} },
    addEventListener(name, listener) {
        this.listeners[name] = listener
    },
    appendChild(child) {
        this.children.push(child)
    },
    append() {},
    setAttribute() {},
    contains: () => false,
    prepend(...children) {
        this.children.unshift(...children)
    },
    replaceChildren() {
        this.children = []
    },
    getBoundingClientRect: () => ({
        top: 100,
        left: 0,
        right: 100,
        bottom: 200,
        width: 100,
    }),
})

// Draws the bars of a hovered section, as the canvas does, and returns its Move handle.
const hoverSection = (state) => {
    const section = element({
        clbPreviewNode: 's',
        clbPreviewNodeType: 'container',
    })
    const overlay = element()
    const doc = {
        defaultView: { scrollX: 0, scrollY: 0 },
        documentElement: { clientWidth: 1000 },
        getElementById: () => overlay,
        querySelectorAll: (selector) =>
            selector === '[data-clb-drop]' ? [] : [section],
        createElement: () => Object.assign(element(), { ownerDocument: doc }),
    }
    const canvas = {
        ...new Function(`return {${script('drag')}${script('frame')}}`)(),
        $refs: { canvasFrame: { contentDocument: doc } },
        actionLoading: false,
        editorRoot: {},
        canvasFrameHovered: 's',
        canvasFrameLabels: () => ({ move: 'Move' }),
        activeBreakpoint: 'desktop',
        closePreviewMenus: () => {},
        syncPreviewPayload: () => {},
        previewWidgetActions: {},
        previewContainerActions: {
            s: {
                containerKey: 'section',
                position: 1,
                canEditLayout: true,
                ...state,
            },
        },
    }

    canvas.drawCanvasFrameOverlay()

    return {
        canvas,
        handle: overlay.children
            .flatMap((bar) => bar.children)
            .find((child) => child.className === 'clb-canvas-handle'),
    }
}

test('a section is dragged by the handle in its bar', () => {
    // Bug caught: widgets fill their section, so nothing on the canvas starts a section drag.
    const { canvas, handle } = hoverSection({})

    assert.equal(handle?.draggable, true)

    handle.listeners.dragstart({
        stopPropagation: () => {},
        preventDefault: () => assert.fail('the drag was refused'),
        dataTransfer: { setData: () => {} },
    })

    assert.deepEqual(canvas.previewDrag, {
        type: 'container',
        containerKey: 'section',
    })

    handle.listeners.dragend()

    assert.equal(canvas.previewDrag, null)
})

test('a section that cannot move shows no handle', () => {
    assert.equal(hoverSection({ isReorderLocked: true }).handle, undefined)
    assert.equal(hoverSection({ isLinkedToPreset: true }).handle, undefined)
    assert.equal(hoverSection({ canEditLayout: false }).handle, undefined)
})

test('the handle stays draggable in Chromium although the bar resets its buttons', () => {
    // Bug caught: `all: unset` also clears the drag behaviour that draggable="true" gives a button, so no drag starts.
    const styles = new Function(
        `return {${script('frame')}}`,
    )().canvasFrameStyles()

    assert.match(styles, /button \{ all: unset/)
    assert.match(
        styles,
        /\.clb-canvas-handle \{[^}]*-webkit-user-drag: element/,
    )
})
