import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { test } from 'node:test'

const source = ['canvas', 'inspector', 'uploads']
    .map((name) =>
        readFileSync(
            new URL(
                `../../resources/views/livewire/filament/layout-builder/visual-editor/scripts/${name}.blade.php`,
                import.meta.url,
            ),
            'utf8',
        ),
    )
    .join('')
    .replace(/\{\{--[\s\S]*?--\}\}/g, '')

function staleScope(calls) {
    const root = {}
    const liveWire = {
        $call: async (...args) => calls.push(args),
        mountAction: async (...args) => calls.push(args),
    }
    const window = {
        getSelection: () => null,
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

test('a heading that could not be saved keeps its words, and can be tried again', async () => {
    // Bug caught: when a save was refused, the old heading came back and what was typed was gone.
    const element = () =>
        Object.assign(new EventTarget(), {
            attributes: new Map(),
            dataset: {},
            getAttribute(name) {
                return this.attributes.get(name) ?? null
            },
            setAttribute(name, value) {
                this.attributes.set(name, value)
            },
            removeAttribute(name) {
                this.attributes.delete(name)
            },
            focus() {},
        })
    const [heading, node] = [element(), element()]
    const answers = [false, true]
    const sent = []
    const scope = {
        ...staleScope([]),
        previewWidgetActions: {
            hero: { canEditLayout: true, containerKey: 'main', widgetIndex: 0 },
        },
        editorWire: () => ({
            saveCanvasWidgetHeading: async (...args) => {
                sent.push(args.at(-1))

                return answers.shift()
            },
        }),
    }
    heading.textContent = 'Stored'
    heading.dataset.clbPreviewHeading = '7'
    node.dataset.clbPreviewNode = 'hero'
    const leave = async () => {
        heading.dispatchEvent(new Event('blur'))
        await new Promise((resolve) => setTimeout(resolve))
    }

    scope.typeIntoPreviewHeading(heading, node)
    heading.textContent = 'Typed'
    await leave()

    assert.equal(heading.textContent, 'Typed')
    assert.equal(heading.getAttribute('contenteditable'), 'plaintext-only')

    await leave()

    assert.deepEqual(sent, ['Typed', 'Typed'])
    assert.equal(heading.getAttribute('contenteditable'), null)
})

for (const isTaken of [true, false]) {
    test(`Cmd+S while a heading is typed on the page ${isTaken ? 'saves with it' : 'saves nothing when it is refused'}`, async () => {
        // Bug caught: the heading kept the keys to itself, so the browser offered to save the web page.
        const element = () =>
            Object.assign(new EventTarget(), {
                dataset: {},
                getAttribute: () => null,
                setAttribute() {},
                removeAttribute() {},
                focus() {},
            })
        const [heading, node] = [element(), element()]
        const done = []
        const scope = {
            ...staleScope([]),
            previewWidgetActions: {
                hero: {
                    canEditLayout: true,
                    containerKey: 'main',
                    widgetIndex: 0,
                },
            },
            editorWire: () => ({
                savesInPageDraft: true,
                typeCanvasWidgetHeading: async (...args) => {
                    done.push(args.at(-1))

                    return isTaken
                },
            }),
            saveFromKeyboard: () => done.push('saved'),
        }
        heading.textContent = 'Stored'
        heading.dataset.clbPreviewHeading = '7'
        node.dataset.clbPreviewNode = 'hero'

        scope.typeIntoPreviewHeading(heading, node)
        heading.textContent = 'Typed'

        const press = Object.assign(
            new Event('keydown', { cancelable: true }),
            {
                key: 's',
                metaKey: true,
            },
        )
        heading.dispatchEvent(press)
        await new Promise((resolve) => setTimeout(resolve))

        assert.equal(press.defaultPrevented, true)
        assert.deepEqual(done, isTaken ? ['Typed', 'saved'] : ['Typed'])
    })
}
