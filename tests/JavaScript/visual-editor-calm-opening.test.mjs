import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { test } from 'node:test'

const read = (name) =>
    readFileSync(
        new URL(
            `../../resources/views/livewire/filament/layout-builder/${name}.blade.php`,
            import.meta.url,
        ),
        'utf8',
    )
const script = ['tree', 'top-bar', 'inspector']
    .map((name) =>
        read(`visual-editor/scripts/${name}`).replace(
            /\{\{--[\s\S]*?--\}\}/g,
            '',
        ),
    )
    .join('')

const inBrowser = (t, { storage = new Map(), phone = false } = {}) => {
    const before = globalThis.window

    globalThis.window = {
        matchMedia: () => ({ matches: phone }),
        localStorage: storage && {
            getItem: (key) => storage.get(key) ?? null,
            setItem: (key, value) => storage.set(key, value),
        },
    }
    if (storage === null) {
        Object.defineProperty(globalThis.window, 'localStorage', {
            get: () => {
                throw new Error('Storage is switched off')
            },
        })
    }
    t.after(() => {
        globalThis.window = before
    })
}

// The component as it starts, also after a request that draws the editor again on the same root element.
const start = (root = {}) => {
    const editor = {
        ...new Function(`return {${script}}`)(),
        structureStorageKey: 'structure:7',
        activeBreakpoint: 'desktop',
        editorRoot: root,
        applyPreviewBreakpoint() {},
        fitCanvasFrame() {},
    }

    editor.treeCollapsed = !editor.readStructureOpen()
    editor.activeBreakpoint = editor.readBreakpoint()

    return editor
}

test('Structure is closed on a first visit, and the browser remembers what somebody chose', (t) => {
    const storage = new Map()
    inBrowser(t, { storage })

    const first = start()
    assert.equal(first.treeCollapsed, true)

    first.toggleTreeCollapsed()
    assert.equal(first.treeCollapsed, false)
    assert.equal(start().treeCollapsed, false)

    start().toggleTreeCollapsed()
    assert.equal(start().treeCollapsed, true)
})

test('the choice lasts for the visit where the browser stores nothing', (t) => {
    inBrowser(t, { storage: null })

    const root = {}
    start(root).toggleTreeCollapsed()

    assert.equal(start(root).treeCollapsed, false)
    assert.equal(start().treeCollapsed, true)
})

test('the editor starts with what the browser remembers', () => {
    // The page's own script calls the two readers above, so the tests above are about what people get.
    const editor = read('visual-editor')

    assert.match(editor, /treeCollapsed: true,/)
    assert.match(editor, /this\.treeCollapsed = !this\.readStructureOpen\(\)/)
    assert.match(editor, /this\.activeBreakpoint = this\.readBreakpoint\(\)/)
})

test('a phone opens on the page as a phone shows it, and keeps another choice after a request', (t) => {
    inBrowser(t, { phone: true })

    const root = {}
    const editor = start(root)
    assert.equal(editor.activeBreakpoint, 'mobile')

    editor.setActiveBreakpointPreview('desktop')
    assert.equal(start(root).activeBreakpoint, 'desktop')
})

test('a computer opens on the page as a computer shows it', (t) => {
    inBrowser(t)

    assert.equal(start().activeBreakpoint, 'desktop')
})

test('what the page has no buttons for on a phone can be done from the panel', (t) => {
    inBrowser(t, { phone: true })

    const calls = []
    const editor = start()
    editor.actionLabels = {
        hideWidget: 'Hide on the page',
        showWidget: 'Show it again',
        hideContainer: 'Hide this area',
    }
    editor.previewContainerActions = {
        main: {
            type: 'container',
            containerKey: 'main',
            position: 2,
            canEditLayout: true,
            canToggleHidden: true,
        },
    }
    editor.previewWidgetActions = {
        hero: {
            type: 'widget',
            containerKey: 'main',
            widgetIndex: 1,
            canEditLayout: true,
            canToggleHidden: true,
        },
    }
    editor.runPreviewAction = (name, action) =>
        calls.push([
            name,
            action.containerKey,
            action.position,
            action.widgetIndex,
        ])

    editor.selectedNode = 'hero'
    assert.equal(editor.selectedHideLabel(), 'Hide on the page')
    editor.toggleSelectedHidden()
    editor.addBelowSelected('add-widget-below')
    editor.addBelowSelected('add-section-below')
    editor.previewWidgetActions.hero.isHidden = true
    assert.equal(editor.selectedHideLabel(), 'Show it again')

    editor.selectedNode = 'main'
    assert.equal(editor.selectedHideLabel(), 'Hide this area')
    editor.toggleSelectedHidden()
    editor.addBelowSelected('add-widget-below')

    editor.previewContainerActions.main.isLinkedToPreset = true
    assert.equal(editor.mayAddBelowSelected('add-section-below'), false)
    editor.addBelowSelected('add-section-below')

    assert.deepEqual(calls, [
        ['toggleWidgetHidden', 'main', undefined, 1],
        ['addWidget', 'main', 2, undefined],
        ['addContainer', undefined, 3, undefined],
        ['toggleContainerHidden', 'main', 2, undefined],
        ['addWidget', 'main', undefined, undefined],
    ])
})
