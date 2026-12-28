import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { test } from 'node:test'
import { JSDOM } from 'jsdom'

const script = readFileSync(
    new URL(
        '../../resources/views/livewire/filament/layout-builder/visual-editor/scripts/tree.blade.php',
        import.meta.url,
    ),
    'utf8',
).replace(/\{\{--[\s\S]*?--\}\}/g, '')

// The rows as visual-tree.blade.php nests them: a widget's row stands inside its area's, and both listen for keys.
const openTree = () => {
    const { window } = new JSDOM(`<nav>
        <section id="main" role="treeitem" tabindex="0" data-layout-builder-tree-container>
            <button id="main-row" class="layout-builder-tree-row-container" tabindex="-1">Main</button>
            <div class="layout-builder-tree-widgets">
                <button id="first" role="treeitem" tabindex="0" data-layout-builder-tree-widget>First</button>
                <button id="second" role="treeitem" tabindex="0" data-layout-builder-tree-widget>Second</button>
                <button id="third" role="treeitem" tabindex="0" data-layout-builder-tree-widget>Third</button>
            </div>
        </section></nav>`)
    const { document } = window
    const selected = []

    Object.defineProperty(window.HTMLElement.prototype, 'offsetParent', {
        get() {
            return this.parentElement
        },
    })

    const editor = {
        ...new Function(`return {${script}}`)(),
        treeSearchScope: () => document,
    }

    document.querySelectorAll('[role="treeitem"]').forEach((item) => {
        item.addEventListener('keydown', (event) =>
            editor.handleTreeKeydown(event, item),
        )
    })
    document.querySelectorAll('button').forEach((button) => {
        button.addEventListener('click', () => selected.push(button.id))
    })

    return {
        selected,
        focused: () => document.activeElement.id,
        press: (id, key) => {
            document.getElementById(id).focus()
            document.activeElement.dispatchEvent(
                new window.KeyboardEvent('keydown', {
                    key,
                    bubbles: true,
                    cancelable: true,
                }),
            )
        },
    }
}

test("Enter and Space on a widget's row select that widget, and not its area", () => {
    // Bug caught: the area's row handled the same key press again, so the panel opened on the area.
    const { press, selected } = openTree()

    press('second', 'Enter')
    press('third', ' ')
    press('main', 'Enter')

    assert.deepEqual(selected, ['second', 'third', 'main-row'])
})

test("the arrow keys move one row from a widget's row", () => {
    const { press, focused } = openTree()

    press('second', 'ArrowDown')
    assert.equal(focused(), 'third')
    press('third', 'ArrowUp')
    assert.equal(focused(), 'second')
    press('second', 'ArrowLeft')
    assert.equal(focused(), 'main')
    press('main', 'ArrowRight')
    assert.equal(focused(), 'first')
})
