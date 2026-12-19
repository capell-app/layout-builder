import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { test } from 'node:test'

const source = readFileSync(
    new URL(
        '../../resources/views/livewire/filament/layout-builder/visual-editor/scripts/canvas.blade.php',
        import.meta.url,
    ),
    'utf8',
).replace(/\{\{--[\s\S]*?--\}\}/g, '')

function staleScope(calls) {
    const root = {}
    const liveWire = {
        $call: async (...args) => calls.push(args),
        mountAction: async (...args) => calls.push(args),
    }
    const window = {
        Alpine: {
            evaluate(element, expression) {
                assert.equal(element, root)
                assert.equal(expression, '$wire')

                return liveWire
            },
        },
    }
    const members = new Function('window', `return {${source}}`)(window)

    return {
        ...members,
        editorRoot: root,
        // What a detached preview host resolves: calls resolve and nothing is sent.
        $wire: { $call: async () => {}, mountAction: async () => {} },
        markPreviewActionLoading() {},
        afterLivewirePreviewMutation: async () => {},
    }
}

for (const [action, args, expected] of [
    [
        'duplicateContainer',
        { containerKey: 'main' },
        ['duplicateContainer', 'main'],
    ],
    [
        'toggleContainerHidden',
        { containerKey: 'main' },
        ['toggleContainerHidden', 'main'],
    ],
]) {
    test(`${action} still reaches the server after the preview host has been replaced`, async () => {
        const calls = []

        await staleScope(calls).dispatchPreviewAction(action, args)

        assert.deepEqual(calls, [expected, ['refreshVisualPreview']])
    })
}

test('mounted actions still reach the server after the preview host has been replaced', async () => {
    const calls = []

    await staleScope(calls).dispatchPreviewAction('addContainer', {
        position: 1,
    })

    assert.deepEqual(calls, [['addContainer', { position: 1 }]])
})

for (const [action, args, expected] of [
    [
        'removeWidget',
        { containerKey: 'main', widgetIndex: 2 },
        ['removeWidget', { containerKey: 'main', widgetIndex: 2 }],
    ],
    [
        'removeContainer',
        { containerKey: 'main' },
        ['removeContainer', { containerKey: 'main' }],
    ],
]) {
    test(`${action} from the canvas or inspector asks for confirmation first`, async () => {
        const calls = []
        const scope = staleScope(calls)

        await scope.runPreviewAction(action, args)

        assert.deepEqual(calls, [expected])
    })
}
