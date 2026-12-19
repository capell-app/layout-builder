import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { test } from 'node:test'

const source = readFileSync(
    new URL(
        '../../resources/views/livewire/filament/layout-builder/visual-editor.blade.php',
        import.meta.url,
    ),
    'utf8',
)
const start = source.indexOf('handleGlobalShortcut(event)')
const end = source.indexOf('isEditableTarget(target)')
const members = new Function(
    `return {${source.slice(start, end)}\n isEditableTarget(t){return t.tagName === 'TEXTAREA' || t.tagName === 'INPUT'}}`,
)()

function press(target, init) {
    const calls = []
    let prevented = false
    const scope = {
        ...members,
        $wire: { layoutModified: true, $call: (name) => calls.push(name) },
    }
    const el = { tagName: target }
    Object.setPrototypeOf(
        el,
        globalThis.HTMLElement?.prototype ?? Object.prototype,
    )
    globalThis.HTMLElement ??= class {}
    Object.setPrototypeOf(el, globalThis.HTMLElement.prototype)
    scope.handleGlobalShortcut({
        target: el,
        preventDefault: () => (prevented = true),
        ...init,
    })

    return { calls, prevented }
}

test('Cmd+Z in a text field is left to the field, not the editor history', () => {
    const result = press('TEXTAREA', { key: 'z', metaKey: true })

    assert.deepEqual(result.calls, [])
    assert.equal(result.prevented, false)
})

test('Ctrl+Shift+Z in a text field does not redo the editor history', () => {
    assert.deepEqual(
        press('INPUT', { key: 'z', ctrlKey: true, shiftKey: true }).calls,
        [],
    )
})

test('Cmd+Z outside a text field still undoes the layout', () => {
    const result = press('DIV', { key: 'z', metaKey: true })

    assert.deepEqual(result.calls, ['undoLayoutMutation'])
    assert.equal(result.prevented, true)
})

test('undo, redo and save shortcuts do nothing while someone else holds the page', () => {
    // Bug caught: Cmd+Z rewinds the canvas of an editor Admin's page lock has made read-only.
    const original = globalThis.document
    globalThis.document = {
        querySelector: (selector) =>
            selector.includes('data-capell-content-lock-read-only') ? {} : null,
    }

    try {
        for (const init of [
            { key: 'z', metaKey: true },
            { key: 'z', metaKey: true, shiftKey: true },
            { key: 'y', ctrlKey: true },
            { key: 's', metaKey: true },
        ]) {
            const result = press('DIV', init)

            assert.deepEqual(result.calls, [])
        }
    } finally {
        globalThis.document = original
    }
})
