import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { test } from 'node:test'

const partial = readFileSync(
    new URL(
        '../../resources/views/livewire/filament/layout-builder/visual-editor/scripts/drag.blade.php',
        import.meta.url,
    ),
    'utf8',
).replace(/\{\{--[\s\S]*?--\}\}/g, '')

const editor = (overrides = {}) => ({
    ...new Function(`return {${partial}}`)(),
    activeBreakpoint: 'desktop',
    previewContainerActions: {
        a: {
            containerKey: 'a',
            area: 'main',
            position: 0,
            colspan: 12,
            widgetCount: 3,
            canEditLayout: true,
        },
        b: {
            containerKey: 'b',
            area: 'main',
            position: 1,
            colspan: 12,
            widgetCount: 1,
            canEditLayout: true,
        },
        c: {
            containerKey: 'c',
            area: 'main',
            position: 2,
            colspan: 6,
            widgetCount: 0,
            canEditLayout: true,
        },
        s: {
            containerKey: 's',
            area: 'sidebar',
            position: 3,
            colspan: 12,
            widgetCount: 0,
            canEditLayout: true,
        },
        p: {
            containerKey: 'p',
            area: 'main',
            position: 4,
            colspan: 12,
            widgetCount: 1,
            canEditLayout: true,
            isLinkedToPreset: true,
        },
    },
    previewWidgetActions: {
        a0: { containerKey: 'a', widgetIndex: 0, canEditLayout: true },
        a1: { containerKey: 'a', widgetIndex: 1, canEditLayout: true },
        a2: { containerKey: 'a', widgetIndex: 2, canEditLayout: true },
        b0: { containerKey: 'b', widgetIndex: 0, canEditLayout: true },
        p0: { containerKey: 'p', widgetIndex: 0, canEditLayout: true },
    },
    ...overrides,
})
const node = (handle, type) => ({
    dataset: { clbPreviewNode: handle, clbPreviewNodeType: type },
    getBoundingClientRect: () => ({ top: 0, left: 0, width: 100, height: 100 }),
})
const above = { clientX: 10, clientY: 10 }
const below = { clientX: 90, clientY: 90 }
const section = (containerKey) => ({ type: 'container', containerKey })
const widget = (containerKey, widgetIndex) => ({
    type: 'widget',
    containerKey,
    widgetIndex,
})
const drop = (source, handle, type, point) =>
    editor().previewDropTarget(source, node(handle, type), point)

test('a section moves to the position it is dropped at, counted without itself', () => {
    assert.deepEqual(drop(section('a'), 'b', 'container', below).args, ['a', 1])
    assert.deepEqual(drop(section('b'), 'a', 'container', above).args, ['b', 0])
    assert.equal(drop(section('a'), 'b', 'container', above), null)
})

test('sections that share a row use the horizontal half', () => {
    assert.deepEqual(
        drop(section('a'), 'c', 'container', { clientX: 90, clientY: 10 }).args,
        ['a', 2],
    )
    assert.deepEqual(
        drop(section('a'), 'c', 'container', { clientX: 10, clientY: 90 }).args,
        ['a', 1],
    )
})

test('a section cannot be dropped into another area', () => {
    assert.equal(drop(section('a'), 's', 'container', below), null)
})

test('a widget reorders inside its section, counted without itself', () => {
    assert.deepEqual(drop(widget('a', 0), 'a2', 'widget', below).args, [
        'a',
        'a.0',
        2,
    ])
    assert.deepEqual(drop(widget('a', 2), 'a0', 'widget', above).args, [
        'a',
        'a.2',
        0,
    ])
    assert.equal(drop(widget('a', 0), 'a1', 'widget', above), null)
})

test('a widget moves into another section, next to a widget or at the end', () => {
    assert.deepEqual(drop(widget('a', 1), 'b0', 'widget', above).args, [
        'b',
        'a.1',
        0,
    ])
    assert.deepEqual(drop(widget('a', 1), 'c', 'container', above).args, [
        'c',
        'a.1',
        0,
    ])
    assert.deepEqual(drop(widget('a', 1), 'b', 'container', above).args, [
        'b',
        'a.1',
        1,
    ])
})

test('a linked preset neither gives up nor takes widgets', () => {
    assert.equal(drop(widget('a', 1), 'p0', 'widget', above), null)
    assert.equal(drop(widget('a', 1), 'p', 'container', above), null)
    assert.equal(editor().previewDragSource(node('p0', 'widget')), null)
    assert.equal(editor().previewDragSource(node('p', 'container')), null)
})

test('no drag starts while the page is locked, and dragging returns once it is released', () => {
    // Bug caught: a locked page still lets an editor drag sections into an order that can never be saved.
    const start = (handle, type, isReorderLocked) => {
        const listeners = {}
        const dragged = {
            ...node(handle, type),
            addEventListener: (name, listener) => (listeners[name] = listener),
            classList: { add: () => {}, remove: () => {} },
        }
        const canvas = editor({
            actionLoading: false,
            closePreviewMenus: () => {},
            // The lock changes after the canvas is drawn, so it only arrives with the next payload.
            syncPreviewPayload() {
                this.previewContainerActions.a.isReorderLocked = isReorderLocked
            },
        })
        let prevented = false

        canvas.preparePreviewDrag({ querySelectorAll: () => [dragged] })
        listeners.dragstart({
            stopPropagation: () => {},
            preventDefault: () => (prevented = true),
            dataTransfer: { setData: () => {} },
        })

        return { prevented, drag: canvas.previewDrag }
    }

    for (const [handle, type] of [
        ['b', 'container'],
        ['b0', 'widget'],
    ]) {
        assert.deepEqual(start(handle, type, true), {
            prevented: true,
            drag: null,
        })
        assert.equal(start(handle, type, false).prevented, false)
        assert.equal(start(handle, type, false).drag.containerKey, 'b')
    }
})

test('nothing is draggable without layout permission', () => {
    const readOnly = editor({
        previewContainerActions: {
            a: { containerKey: 'a', canEditLayout: false },
        },
        previewWidgetActions: {
            a0: { containerKey: 'a', widgetIndex: 0, canEditLayout: false },
        },
    })

    assert.equal(readOnly.previewDragSource(node('a', 'container')), null)
    assert.equal(readOnly.previewDragSource(node('a0', 'widget')), null)
})
