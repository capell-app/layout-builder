import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { test } from 'node:test'

const source = readFileSync(
    new URL(
        '../../resources/views/livewire/filament/layout-builder/visual-editor/scripts/theme.blade.php',
        import.meta.url,
    ),
    'utf8',
).replace(/\{\{--[\s\S]*?--\}\}/g, '')

/** A canvas document whose head is an ordered list of elements. */
function canvasDocument(children) {
    const head = {
        children,
        appendChild(element) {
            children.push(element)
        },
    }
    const adopt = (element) => {
        element.remove = () => children.splice(children.indexOf(element), 1)
        element.after = (next) =>
            children.splice(children.indexOf(element) + 1, 0, next)

        return element
    }
    children.forEach(adopt)

    return {
        head,
        createElement: () => adopt({}),
        getElementById: (id) => children.find((child) => child.id === id),
        querySelector: () => children.find((child) => child.tokens),
    }
}

function scope(doc, payload) {
    return {
        ...new Function(`return {${source}}`)(),
        canvasFrameDocument: () => doc,
        previewPayloadElement: () => ({ dataset: payload }),
    }
}

test('unsaved colours go straight after the page’s own tokens, so the theme’s later rules still win', () => {
    const doc = canvasDocument([{ tokens: true }, { later: true }])
    const payload = { themePreviewCss: ':root { --theme-primary: #111111; }' }
    const editor = scope(doc, payload)

    editor.applyThemePreview()
    payload.themePreviewCss = ':root { --theme-primary: #222222; }'
    editor.applyThemePreview()

    assert.equal(doc.head.children.length, 3)
    assert.match(doc.head.children[1].textContent, /#222222/)
})

test('closing the rail gives the canvas its saved colours back', () => {
    const doc = canvasDocument([{ tokens: true }])
    const payload = { themePreviewCss: ':root {}' }
    const editor = scope(doc, payload)

    editor.applyThemePreview()
    payload.themePreviewCss = ''
    editor.applyThemePreview()

    assert.equal(doc.head.children.length, 1)
})

test('what the theme writes itself goes last, and leaves with the rest', () => {
    const doc = canvasDocument([{ tokens: true }, { later: true }])
    const payload = {
        themePreviewCss: ':root { --theme-primary: #111111; }',
        themeOwnPreviewCss: ':root { --foundation-accent: #111111; }',
    }
    const editor = scope(doc, payload)

    editor.applyThemePreview()
    payload.themeOwnPreviewCss = ':root { --foundation-accent: #222222; }'
    editor.applyThemePreview()

    assert.equal(doc.head.children.length, 4)
    assert.match(doc.head.children[1].textContent, /--theme-primary/)
    assert.match(
        doc.head.children[3].textContent,
        /--foundation-accent: #222222/,
    )

    payload.themePreviewCss = ''
    payload.themeOwnPreviewCss = ''
    editor.applyThemePreview()

    assert.equal(doc.head.children.length, 2)
})

test('nothing happens before the canvas has loaded', () => {
    assert.doesNotThrow(() => scope(null, {}).applyThemePreview())
})
