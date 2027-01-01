import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { test } from 'node:test'

const view = (name) =>
    readFileSync(
        new URL(
            `../../resources/views/livewire/filament/layout-builder/${name}.blade.php`,
            import.meta.url,
        ),
        'utf8',
    ).replace(/\{\{--[\s\S]*?--\}\}/g, '')

const editor = view('visual-editor')
const shell = editor.slice(
    editor.indexOf('handleEscape()'),
    editor.indexOf('handleGlobalShortcut(event)'),
)

globalThis.HTMLElement ??= class {}
globalThis.document ??= { activeElement: null, querySelector: () => null }

// An editor with the widget `first` open in the panel, and what the person answers when asked.
function open(t, { discard = false } = {}) {
    const asked = []
    const calls = []
    const wire = {
        inspectorWidgetId: 1,
        inspectorContainerKey: 'main',
        inspectorWidgetIndex: 0,
        inspectorAssetIndex: 0,
        inspectorWordsData: { asset: { title: 'Stored' } },
        inspectorWidgetData: { meta: { size: 'small' } },
        inspectorWordsRevision: 1,
        inspectorWidgetRevision: 1,
        layoutModified: false,
        themeRailOpen: false,
        $call: (method) => calls.push(['call', method]),
        showInspectorAsset: (index) => calls.push(['item', index]),
        showInspectorWords: async (words, askFirst = false) => {
            calls.push(['words', words, askFirst])

            return askFirst
        },
    }
    const windowBefore = globalThis.window
    globalThis.window = {
        confirm: (question) => {
            asked.push(question)

            return discard
        },
    }
    t.after(() => {
        globalThis.window = windowBefore
    })

    const root = {}
    const scope = {
        ...new Function(
            `return {${view('visual-editor/scripts/canvas')}${view('visual-editor/scripts/drag')}${view('visual-editor/scripts/inspector')}${view('visual-editor/scripts/uploads')}${view('visual-editor/scripts/top-bar')}${view('visual-editor/scripts/theme')}${shell}}`,
        )(),
        $wire: wire,
        $refs: {},
        $root: root,
        $nextTick: (callback) => callback(),
        editorRoot: root,
        editorWire: () => wire,
        actionLabels: {
            unsavedInspectorWarning: 'Discard?',
            unsavedThemeWarning: 'Drop colours?',
        },
        previewWidgetActions: {
            first: { type: 'widget' },
            second: { type: 'widget' },
        },
        previewContainerActions: {},
        selectedNode: 'first',
        closePreviewMenus: () => false,
        hasUnsavedThemeChanges: () => false,
        previewReorderIsLocked: () => false,
        previewMoveBy: () => ({ method: 'moveWidgetDown', args: [] }),
        canvasKeyboard: () => ({}),
        markSelectedPreviewNode: () => {},
        markSelectedTreeNode: () => {},
        scrollSelectedTreeNodeIntoView: () => {},
        runPreviewAction: (name) => calls.push(['action', name]),
    }

    scope.rememberInspectorText()

    return { asked, calls, scope, wire }
}

const type = (wire) => {
    wire.inspectorWordsData = { asset: { title: 'Typed' } }
}

const leaving = {
    'choosing another widget': (scope) => scope.selectPreviewNode('second'),
    'closing the panel': (scope) => scope.clearSelectedPreviewNode(),
    'pressing Escape': (scope) => scope.handleEscape(),
    'choosing another widget in the tree': (scope) =>
        scope.selectNode('second', () => {}),
    'editing another widget': (scope) => scope.openWidgetEditor('second'),
}

for (const [name, leave] of Object.entries(leaving)) {
    test(`${name} asks before it drops typed text, and keeps it when told to`, (t) => {
        // Bug caught: the panel closed and the typed words were gone with no question asked.
        const { asked, calls, scope, wire } = open(t)
        type(wire)

        leave(scope)

        assert.deepEqual(asked, ['Discard?'])
        assert.equal(scope.selectedNode, 'first')
        assert.deepEqual(calls, [])
    })
}

// Two widgets in one area, with the second one open, and the real way an action starts.
function openSecondOfTwo(t, answer = {}) {
    const editor = open(t, answer)
    const { calls, scope, wire } = editor
    const widget = (widgetIndex, widgetId) => ({
        type: 'widget',
        containerKey: 'main',
        widgetIndex,
        widgetId,
        label: 'Hero',
        canEditLayout: true,
    })

    Object.assign(scope, {
        runPreviewAction: new Function(
            `return {${view('visual-editor/scripts/canvas')}}`,
        )().runPreviewAction,
        markPreviewActionLoading: () => {},
        previewWidgetActions: { first: widget(0, 1), second: widget(1, 2) },
        previewContainerActions: {
            area: {
                type: 'container',
                containerKey: 'main',
                canEditLayout: true,
            },
        },
        selectedNode: 'second',
    })
    Object.assign(wire, {
        inspectorWidgetId: 2,
        inspectorWidgetIndex: 1,
        mountAction: async (name) => calls.push(['mount', name]),
        openInspectorWidget: (...place) => calls.push(['open', ...place]),
        closeInspectorWidget: () => calls.push(['close']),
    })
    scope.syncInspectorFields()

    const control = (action, node) => ({
        dataset: { clbPreviewAction: action },
        closest: () => ({ dataset: { clbPreviewNode: node } }),
    })

    return { ...editor, control, widget }
}

const replacing = {
    'making a separate copy': ({ scope }) =>
        scope.runSelectedPreviewAction('makeIndependentWidgetCopy'),
    'removing the open widget': ({ scope, control }) =>
        scope.handlePreviewControl(control('delete', 'second')),
    'giving the page its own items': ({ scope }) =>
        scope.runSelectedPreviewAction('togglePageAssets'),
    // The new section is chosen at once, and the panel closes on the widget that was open.
    'adding a section': ({ scope, control }) =>
        scope.handlePreviewControl(control('insert-container', 'area')),
}

for (const [name, replace] of Object.entries(replacing)) {
    test(`${name} asks before it drops typed text, and does nothing when told to keep it`, (t) => {
        // Bug caught: the place got another widget and the typed words were gone with no question asked.
        const editor = openSecondOfTwo(t)
        type(editor.wire)

        replace(editor)

        assert.deepEqual(editor.asked, ['Discard?'])
        assert.deepEqual(editor.calls, [])
    })
}

test('adding a section from the structure column asks before it drops typed text', (t) => {
    const { asked, scope, wire } = openSecondOfTwo(t)
    type(wire)

    const listener = view('visual-tree').match(
        /x-on:click\.capture="([^"]*)"/,
    )[1]
    let stopped = 0
    const press = (action) =>
        new Function('$event', `with (this) { ${listener} }`).call(scope, {
            target: {
                closest: (selector) =>
                    selector.includes(`"${action}"`) ? {} : null,
            },
            preventDefault: () => {},
            stopPropagation: () => stopped++,
        })

    // The window for a new widget can still be cancelled, so that button asks later.
    press('add-widget')
    assert.deepEqual(asked, [])

    press('add-container')
    assert.deepEqual(asked, ['Discard?'])
    assert.equal(stopped, 1)
})

test('removing another widget in the area asks nothing, as the panel stays with the open one', (t) => {
    const { asked, calls, control, scope, wire } = openSecondOfTwo(t)
    type(wire)

    scope.handlePreviewControl(control('delete', 'first'))

    assert.deepEqual(asked, [])
    assert.deepEqual(calls, [['mount', 'removeWidget']])
})

for (const [name, move] of Object.entries({
    'by key or button': (scope) =>
        scope.movePreviewNodeBy('second', -1, 'move-up'),
    'by dragging': (scope) =>
        scope.movePreviewNode({
            method: 'reorderWidgets',
            args: ['main', 'main.1', 0],
        }),
})) {
    test(`moving a widget ${name} keeps it in the panel, with what was typed`, async (t) => {
        // Bug caught: the panel closed or opened the neighbour, and the next words went to the wrong widget.
        const { asked, calls, scope, widget, wire } = openSecondOfTwo(t)
        type(wire)
        Object.assign(scope, {
            previewMoveBy: () => ({
                handle: 'first',
                method: 'moveWidgetUp',
                args: ['main', 1],
            }),
            announcePreviewMove: () => {},
            restorePreviewMoveFocus: () => {},
            afterLivewirePreviewMutation: async () => {
                // The panel looks again when the choice changes, and once more when the canvas has the new places.
                scope.syncInspectorFields()
                scope.previewWidgetActions = {
                    first: widget(0, 2),
                    second: widget(1, 1),
                }
                scope.syncInspectorFields()
            },
        })
        wire.selectedPreviewNodeHandle = 'second'
        wire.$call = async (method, ...args) => {
            calls.push([method, ...args])

            if (method === 'moveWidgetUp' || method === 'reorderWidgets') {
                wire.inspectorWidgetIndex = 0
                wire.selectedPreviewNodeHandle = 'first'
                scope.syncInspectorFields()
            }
        }

        await move(scope)
        scope.syncInspectorFields()

        assert.deepEqual(asked, [])
        assert.equal(scope.selectedNode, 'first')
        assert.equal(scope.inspectorFieldsShown(), true)
        assert.equal(scope.hasUnsavedInspectorText(), true)
        assert.deepEqual(calls[0], ['selectPreviewNode', 'second'])
        assert.deepEqual(
            calls.filter(([method]) => ['open', 'close'].includes(method)),
            [],
        )
    })
}

test('letting the text go for a new widget still counts it as typed while the window is open', (t) => {
    // Cancelling that window leaves the text in the panel, so the next step asks again.
    const editor = openSecondOfTwo(t, { discard: true })
    type(editor.wire)

    replacing['making a separate copy'](editor)

    assert.deepEqual(editor.calls, [['mount', 'makeIndependentWidgetCopy']])
    assert.equal(editor.scope.hasUnsavedInspectorText(), true)
})

test('adding a widget asks when one is chosen, and cancelling the window costs nothing', (t) => {
    // The panel opens the new widget, wherever it was added, so typed text goes at that moment and not before.
    const { asked, calls, control, scope, wire } = openSecondOfTwo(t)
    type(wire)

    scope.handlePreviewControl(control('add-below', 'first'))
    assert.deepEqual(asked, [])
    assert.deepEqual(calls, [['mount', 'addWidget']])

    const listener = view('visual-editor-markup').match(
        /x-on:capell-widget-picked\.window="([^"]*)"/,
    )[1]
    const picked = (answer) => {
        globalThis.window.confirm = (question) => {
            asked.push(question)

            return answer
        }
        let refused = false
        new Function('$event', `with (this) { ${listener} }`).call(scope, {
            preventDefault: () => (refused = true),
        })

        return !refused
    }

    assert.equal(picked(false), false)
    assert.equal(picked(true), true)
    assert.equal(asked.length, 2)
})

test('the panel opens again when another widget stands in the same place', (t) => {
    // Bug caught: only the place was compared, so the panel stayed on the old widget, empty and without Save.
    const { calls, scope, widget, wire } = openSecondOfTwo(t)

    scope.syncInspectorFields()
    assert.deepEqual(calls, [])

    scope.previewWidgetActions = { first: widget(0, 1), second: widget(1, 3) }
    assert.equal(scope.inspectorFieldsShown(), false)
    scope.syncInspectorFields()
    scope.syncInspectorFields()
    assert.deepEqual(calls, [['open', 'main', 1, '', false]])

    wire.inspectorWidgetId = 3
    assert.equal(scope.inspectorFieldsShown(), true)
})

test('nothing is asked when nothing was typed', (t) => {
    const { asked, scope } = open(t)

    scope.selectPreviewNode('second')

    assert.deepEqual(asked, [])
    assert.equal(scope.selectedNode, 'second')
})

test('letting the text go is asked once, then the next widget opens', (t) => {
    const { asked, scope, wire } = open(t, { discard: true })
    type(wire)

    assert.equal(scope.selectPreviewNode('second'), true)
    scope.clearSelectedPreviewNode()

    assert.equal(asked.length, 1)
    assert.equal(scope.selectedNode, null)
})

test('saving the words leaves unsaved settings asked about', (t) => {
    const { asked, scope, wire } = open(t)
    type(wire)
    wire.inspectorWidgetData = { meta: { size: 'large' } }

    // The save filled the words again and left the settings as typed.
    wire.inspectorWordsRevision++
    scope.rememberInspectorText()

    assert.equal(scope.hasUnsavedInspectorText(['Words']), false)
    assert.equal(scope.hasUnsavedInspectorText(['Widget']), true)
    scope.clearSelectedPreviewNode()
    assert.equal(asked.length, 1)
})

test('choosing another item asks about the words and not the settings', (t) => {
    const { asked, calls, scope, wire } = open(t)
    wire.inspectorWidgetData = { meta: { size: 'large' } }

    scope.showInspectorItem(1)
    assert.deepEqual(asked, [])
    assert.deepEqual(calls, [['item', 1]])

    type(wire)
    scope.showInspectorItem(1)
    assert.equal(asked.length, 1)
    assert.equal(calls.length, 1)
})

test('clicking words asks only when they belong to another item', async (t) => {
    const { asked, calls, scope, wire } = open(t)
    type(wire)

    wire.showInspectorWords = async () => false
    await scope.showInspectorWords('Stored')
    assert.deepEqual(asked, [])

    wire.showInspectorWords = async (words, askFirst = false) => {
        calls.push(askFirst)

        return askFirst
    }
    await scope.showInspectorWords('Elsewhere')
    assert.equal(asked.length, 1)
    assert.deepEqual(calls, [true])
})

test('one Save sends each form that was typed in, and what is in front when neither was', (t) => {
    // Bug caught: two Save buttons, and pressing one left the other form's changes unsaved without a word.
    const { scope, wire } = open(t)
    const saved = []
    wire.saveInspector = (words, settings) => saved.push([words, settings])

    scope.saveInspectorPanel()
    type(wire)
    scope.saveInspectorPanel()
    wire.inspectorWidgetData = { meta: { size: 'large' } }
    scope.saveInspectorPanel()
    wire.inspectorWordsData = { asset: { title: 'Stored' } }
    scope.saveInspectorPanel()
    wire.inspectorAssetIndex = null
    wire.inspectorWidgetData = { meta: { size: 'small' } }
    scope.saveInspectorPanel()

    assert.deepEqual(saved, [
        [true, false],
        [true, false],
        [true, true],
        [false, true],
        [false, true],
    ])
})

test('Escape closes an open menu before it closes the panel', (t) => {
    const { scope } = open(t)
    let focused = 0
    const menu = {
        open: true,
        contains: () => true,
        querySelector: () => ({ focus: () => focused++ }),
    }
    scope.editorRoot = { querySelectorAll: () => (menu.open ? [menu] : []) }

    scope.handleEscape()
    assert.equal(menu.open, false)
    assert.equal(focused, 1)
    assert.equal(scope.selectedNode, 'first')

    scope.handleEscape()
    assert.equal(scope.selectedNode, null)
})

test('typed text counts as unsaved when the page is left', (t) => {
    const { scope, wire } = open(t)

    assert.equal(scope.hasUnsavedLayoutChanges(), false)
    type(wire)
    assert.equal(scope.hasUnsavedLayoutChanges(), true)
})

const css = readFileSync(
    new URL(
        '../../resources/css/layout-builder/admin/capell-layout-filament.css',
        import.meta.url,
    ),
    'utf8',
)
const rule = (selector) => {
    const start = css.lastIndexOf(`\n${selector} {`)
    assert.notEqual(start, -1, `${selector} has no rule`)

    return css.slice(start).split('}')[0]
}

test('only the fields scroll, so the page behind the panel never moves', () => {
    // Bug caught: a tall panel made the page taller than the window, and pressing Save scrolled the whole editor.
    const panel = rule('.layout-builder-inspector-panel')
    assert.match(panel, /height: 0;\s+min-height: 100%;\s+overflow: hidden/)
    assert.match(rule('.layout-builder-inspector-scroll'), /overflow-y: auto/)
    // Laid over the fields, it would hide the caret of a long text.
    assert.doesNotMatch(
        rule('.layout-builder-inspector-save'),
        /position: (sticky|fixed|absolute)/,
    )
})

test('a long line in the panel wraps instead of widening it', () => {
    // Bug caught: one long value pushed the panel's Close button off the screen.
    assert.match(
        rule('.layout-builder-inspector-stack'),
        /grid-template-columns: minmax\(0, 1fr\)/,
    )
    assert.match(
        rule('.layout-builder-inspector-group-value'),
        /overflow-wrap: anywhere/,
    )
    assert.match(
        rule(
            '.layout-builder-inspector-panel .layout-builder-inspector-fields .fi-sc',
        ),
        /grid-template-columns: minmax\(0, 1fr\)/,
    )
})

test('the Undo and Redo buttons ask before they drop typed text', (t) => {
    // Bug caught: Undo put another widget in the open place and the typed words were gone.
    const { asked, scope, wire } = open(t)
    let stopped = 0
    const click = (onButton) =>
        scope.askBeforeHistoryStep({
            target: { closest: () => (onButton ? {} : null) },
            preventDefault: () => {},
            stopPropagation: () => (stopped += 1),
        })

    click(true)
    assert.deepEqual([asked.length, stopped], [0, 0])

    type(wire)
    click(false)
    assert.deepEqual([asked.length, stopped], [0, 0])

    click(true)
    assert.deepEqual([asked.length, stopped], [1, 1])
})

test('moving a row gives the focus back to its own menu once the list is drawn again', (t) => {
    // Bug caught: after Move down the focus was at the start of the page.
    const { scope, wire } = open(t)
    const focused = []
    const menu = (row) => ({
        dataset: { inspectorRowMenu: row },
        querySelector: () => ({ focus: () => focused.push(row) }),
        scrollIntoView: () => {},
    })
    let drawn
    let listening = true
    wire.$id = 'editor'
    scope.editorRoot = { querySelectorAll: () => [menu('one'), menu('two')] }
    let giveUp
    globalThis.window.setTimeout = (callback, wait) =>
        wait === 1000 ? (giveUp = callback) : callback()
    globalThis.window.Livewire = {
        hook: (name, callback) => {
            assert.equal(name, 'commit')
            listening = true
            drawn = (id) =>
                callback({ component: { id }, succeed: (done) => done() })

            return () => (listening = false)
        },
    }

    scope.keepFocusOnRow('two')
    drawn('another component')
    assert.deepEqual([focused, listening], [[], true])

    drawn('editor')
    assert.deepEqual([focused, listening], [['two'], false])
    // A click that sent no request must not move the focus at some later one.
    scope.keepFocusOnRow('one')
    giveUp()
    assert.deepEqual([focused, listening], [['two'], false])
})

test('opening the theme closes the panel of the chosen area', (t) => {
    // Bug caught: "Header, an area of the page. It is empty." stayed open beside the colours.
    const { scope } = open(t)

    scope.showThemeRail()

    assert.equal(scope.selectedNode, null)
})

test('the theme waits for an answer about typed text', (t) => {
    const { asked, scope, wire } = open(t)
    const stopped = []
    const press = () =>
        scope.askBeforeThemeRail({
            target: { closest: () => ({}) },
            preventDefault: () => stopped.push('default'),
            stopPropagation: () => stopped.push('click'),
        })

    press()
    assert.deepEqual([asked, stopped], [[], []])

    type(wire)
    press()
    assert.deepEqual(asked, ['Discard?'])
    assert.deepEqual(stopped, ['default', 'click'])
})

for (const [name, choose] of Object.entries({
    'on the page': (scope) => scope.selectPreviewNode('second'),
    'in the tree': (scope) => scope.selectNode('second', () => {}),
    'to edit it': (scope) => scope.openWidgetEditor('second'),
})) {
    test(`choosing a widget ${name} closes the theme, and asks first about unsaved colours`, (t) => {
        const { asked, calls, scope, wire } = open(t)
        scope.selectedNode = null
        wire.themeRailOpen = true
        scope.hasUnsavedThemeChanges = () => true

        choose(scope)
        assert.deepEqual(asked, ['Drop colours?'])
        assert.deepEqual(calls, [])
        assert.equal(scope.selectedNode, null)

        scope.hasUnsavedThemeChanges = () => false
        choose(scope)
        assert.deepEqual(calls[0], ['call', 'closeThemeRail'])
        assert.equal(scope.selectedNode, 'second')
    })
}

test('one click asks about unsaved colours once, also when it comes to the question twice', (t) => {
    // Bug caught: a widget the page lists no actions for asked twice, and "keep them" at the second question came after the colours were gone.
    const { asked, calls, scope, wire } = open(t, { discard: true })
    scope.selectedNode = null
    wire.themeRailOpen = true
    wire.selectPreviewNode = () => calls.push(['select'])
    scope.hasUnsavedThemeChanges = () => true

    scope.openWidgetEditor('unlisted')

    assert.deepEqual(asked, ['Drop colours?'])
    assert.deepEqual(calls, [['call', 'closeThemeRail'], ['select']])
    assert.equal(scope.selectedNode, 'unlisted')
})
