import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { test } from 'node:test'
import { JSDOM } from 'jsdom'

const view = (name) =>
    readFileSync(
        new URL(
            `../../resources/views/livewire/filament/layout-builder/${name}.blade.php`,
            import.meta.url,
        ),
        'utf8',
    ).replace(/\{\{--[\s\S]*?--\}\}/g, '')

const hero = (title, extra = '') =>
    `<div id="hero"><section><h1>${title}</h1><p>Text</p>${extra}</section></div>`
const pageWith = (parts, head = '') =>
    `<!doctype html><html><head>${head}</head><body><header>Site</header>${parts}<div id="other"><p data-count="0">Counter</p></div></body></html>`

const settle = async () => {
    for (let turn = 0; turn < 12; turn += 1) await Promise.resolve()
}

// The editor with the widget `hero` open. `server.page` is what the canvas address answers with.
function open(t, { parts = ['hero'], page = pageWith(hero('Stored')) } = {}) {
    const editor = new JSDOM(
        '<div id="editor"><aside data-layout-builder-surface="inspector"><form><input id="heading" type="text" value="Stored"><textarea id="more">Text</textarea></form></aside></div>',
        { pretendToBeVisual: true },
    )
    const frame = new JSDOM(page)
    const doc = frame.window.document
    const overlay = doc.createElement('div')
    const server = { page, asked: [], fetched: 0, answer: null }
    const timers = []
    const reloads = []
    const before = {}

    overlay.id = 'clb-canvas-overlay'
    doc.body.append(overlay)
    doc.getElementById('hero').dataset.clbPreviewNode = 'main:0'
    doc.getElementById('hero').tabIndex = 0

    Object.assign(editor.window, {
        fetch: async () => {
            server.fetched += 1

            return { ok: true, text: async () => server.page }
        },
        setTimeout: (run, wait) => timers.push({ run, wait }),
        clearTimeout: (id) => {
            if (id) timers[id - 1] = null
        },
    })
    ;['window', 'document'].forEach((name) => {
        before[name] = globalThis[name]
        globalThis[name] =
            name === 'window' ? editor.window : editor.window.document
    })
    t.after(() => Object.assign(globalThis, before))

    const root = editor.window.document.getElementById('editor')
    const wire = {
        inspectorWidgetId: 1,
        inspectorWordsData: null,
        inspectorWidgetData: { title: 'Stored' },
        inspectorWordsRevision: 0,
        inspectorWidgetRevision: 1,
        drawInspector: async (words, settings) => {
            server.asked.push({
                words,
                settings,
                title: wire.inspectorWidgetData.title,
            })

            return server.answer
                ? server.answer()
                : { url: '/canvas/1', widgets: parts }
        },
    }
    const scrolled = []
    frame.window.scrollTo = (x, y) => scrolled.push(y)
    const canvasFrame = {
        dataset: { url: '/canvas/1' },
        inert: false,
        contentDocument: doc,
        contentWindow: {
            scrollY: 0,
            location: { reload: () => reloads.push(true) },
        },
    }
    const scope = {
        ...new Function(
            `return {${view('visual-editor/scripts/frame')}${view('visual-editor/scripts/inspector')}${view('visual-editor/scripts/uploads')}${view('visual-editor/scripts/live')}}`,
        )(),
        $wire: wire,
        $refs: { canvasFrame },
        editorRoot: root,
        editorWire: () => wire,
        drawCanvasFrameOverlay: () => {},
    }

    scope.rememberInspectorText()
    scope.followInspector()

    const field = editor.window.document.getElementById('heading')

    return {
        doc,
        canvasFrame,
        field,
        frame,
        reloads,
        root,
        scope,
        server,
        timers,
        wire,
        type(title) {
            field.value = title
            wire.inspectorWidgetData = { ...wire.inspectorWidgetData, title }
            scope.writeTypedLetters(field)
            scope.followInspector()
        },
        async wait() {
            const due = timers.filter(Boolean)
            timers.fill(null)
            due.forEach(({ run }) => run())
            await settle()
        },
        heading: () => doc.querySelector('#hero h1')?.textContent,
    }
}

test('the words on the page follow what is typed, in the element that was there', async (t) => {
    // Bug caught: the page stays as stored until Save, or is loaded anew and jumps.
    const editor = open(t)
    await editor.scope.rememberCanvasSource()
    const shown = editor.doc.querySelector('#hero h1')

    editor.type('Typed')
    editor.server.page = pageWith(hero('Typed'))
    await editor.wait()

    assert.equal(editor.heading(), 'Typed')
    assert.equal(editor.doc.querySelector('#hero h1'), shown)
    assert.equal(
        editor.doc.getElementById('hero').dataset.clbPreviewNode,
        'main:0',
    )
    assert.equal(editor.reloads.length, 0)
    assert.equal(editor.field.value, 'Typed')
    assert.deepEqual(editor.server.asked, [
        { words: false, settings: true, title: 'Typed' },
    ])
})

test('later letters show at once where the server has shown the first ones, and nowhere else', async (t) => {
    const editor = open(t, {
        page: pageWith(`${hero('Stored')}<p id="same">Stored</p>`),
    })
    await editor.scope.rememberCanvasSource()

    editor.type('Typed')
    assert.equal(editor.heading(), 'Stored', 'not certain yet')
    editor.server.page = pageWith(`${hero('Typed')}<p id="same">Stored</p>`)
    await editor.wait()

    editor.type('Typed on')
    assert.equal(editor.heading(), 'Typed on')
    assert.equal(editor.doc.getElementById('same').textContent, 'Stored')

    editor.server.page = pageWith(`${hero('Typed on')}<p id="same">Stored</p>`)
    await editor.wait()
    assert.equal(editor.heading(), 'Typed on')
})

test('a value the server did not draw is taken off the page again', async (t) => {
    // Bug caught: letters written at once stay on the page when they are refused.
    const editor = open(t)
    await editor.scope.rememberCanvasSource()
    editor.type('Good')
    editor.server.page = pageWith(hero('Good'))
    await editor.wait()

    editor.type('Refused')
    assert.equal(editor.heading(), 'Refused')
    await editor.wait()

    assert.equal(editor.heading(), 'Good')
})

test('two fields that hold the same words are never written at once', async (t) => {
    const editor = open(t)
    await editor.scope.rememberCanvasSource()
    editor.root.querySelector('#more').value = 'Typed'

    editor.type('Typed')
    editor.server.page = pageWith(hero('Typed'))
    await editor.wait()
    editor.type('Typed on')

    assert.equal(editor.heading(), 'Typed')
})

test('one request at a time: what is typed meanwhile goes with the next, and the last one wins', async (t) => {
    // Bug caught: a slow older answer is drawn over a newer one.
    const editor = open(t)
    await editor.scope.rememberCanvasSource()
    let answer = null
    editor.server.answer = () =>
        new Promise((resolve) => {
            answer = () => resolve({ url: '/canvas/1', widgets: ['hero'] })
        })

    editor.type('One')
    await editor.wait()
    editor.type('One two')
    await editor.wait()
    assert.equal(editor.server.asked.length, 1)

    editor.server.page = pageWith(hero('One'))
    answer()
    await settle()
    await editor.wait()
    assert.deepEqual(
        editor.server.asked.map(({ title }) => title),
        ['One', 'One two'],
    )

    editor.server.page = pageWith(hero('One two'))
    answer()
    await settle()
    assert.equal(editor.heading(), 'One two')
})

test('somebody who types on without a pause still sees the page follow', (t) => {
    const editor = open(t)
    let now = 1000
    const clock = Date.now
    Date.now = () => now
    t.after(() => {
        Date.now = clock
    })
    const wait = () => editor.timers.filter(Boolean).at(-1).wait

    editor.field.focus()
    editor.type('a')
    assert.equal(wait(), 150)
    now += 350
    editor.type('ab')
    assert.equal(wait(), 50)
})

test('a choice, a switch or a row does not wait for a pause in the typing', (t) => {
    const editor = open(t)

    editor.wire.inspectorWidgetData = { title: 'Stored', tone: 'night' }
    editor.scope.followInspector()

    assert.equal(editor.timers.filter(Boolean).at(-1).wait, 20)
})

test('closing the panel, or letting the text go, puts the stored page back', async (t) => {
    // Bug caught: words that were never saved stay on the page.
    const editor = open(t)
    await editor.scope.rememberCanvasSource()
    editor.type('Typed')
    editor.server.page = pageWith(hero('Typed'))
    await editor.wait()

    Object.assign(editor.wire, {
        inspectorWidgetId: null,
        inspectorWidgetData: null,
        inspectorWidgetRevision: 2,
    })
    editor.server.page = pageWith(hero('Stored'))
    editor.scope.followInspector()
    await editor.wait()

    assert.equal(editor.heading(), 'Stored')
    assert.equal(editor.server.asked.length, 1, 'the closed panel is not asked')
})

test('an answer that arrives after the panel closed is thrown away', async (t) => {
    const editor = open(t)
    await editor.scope.rememberCanvasSource()
    let answer = null
    editor.server.answer = () =>
        new Promise((resolve) => {
            answer = () => resolve({ url: '/canvas/1', widgets: ['hero'] })
        })
    editor.type('Typed')
    await editor.wait()
    Object.assign(editor.wire, {
        inspectorWidgetId: null,
        inspectorWidgetRevision: 2,
    })
    editor.scope.followInspector()
    editor.server.page = pageWith(hero('Typed'))
    answer()
    await settle()

    assert.equal(editor.heading(), 'Stored')
})

test('a row that came starts the scripts of its own part, and leaves the others running', async (t) => {
    // Bug caught: a carousel is dead after a change, or every counter on the page starts again.
    const editor = open(t)
    await editor.scope.rememberCanvasSource()
    const other = editor.doc.querySelector('#other p')
    other.dataset.count = '7'
    const started = []
    editor.doc.addEventListener('capell:content-ready', (event) =>
        started.push(event.target.id),
    )
    editor.doc.addEventListener('livewire:navigated', () =>
        started.push('page'),
    )

    editor.wire.inspectorWidgetData = { title: 'Stored', actions: ['Book'] }
    editor.scope.followInspector()
    editor.server.page = pageWith(hero('Stored', '<a href="/book">Book</a>'))
    await editor.wait()

    assert.equal(editor.doc.querySelector('#hero a').textContent, 'Book')
    assert.deepEqual(started, ['hero', 'page'])
    assert.equal(editor.doc.querySelector('#other p'), other)
    assert.equal(other.dataset.count, '7')
    assert.equal(editor.doc.getElementById('hero').tabIndex, 0)
})

test('a style is changed where it stands, with the classes the canvas put there kept', async (t) => {
    const styled = (name) =>
        `<div id="hero"><section class="${name}"><h1>Stored</h1></section></div>`
    const editor = open(t, { page: pageWith(styled('light')) })
    await editor.scope.rememberCanvasSource()
    const section = editor.doc.querySelector('#hero section')

    editor.type('Stored ')
    editor.server.page = pageWith(
        styled('dark'),
        '<style>.dark{color:red}</style>',
    )
    await editor.wait()

    assert.equal(section.className, 'dark')
    assert.equal(section.isConnected, true)
    assert.equal(editor.doc.head.querySelectorAll('style').length, 1)
})

test('words that a script has changed are built again with their part, not half written', async (t) => {
    const editor = open(t)
    await editor.scope.rememberCanvasSource()
    editor.doc.querySelector('#hero h1').innerHTML = '<span>S</span>tored'

    editor.type('Typed')
    editor.server.page = pageWith(hero('Typed'))
    await editor.wait()

    assert.equal(
        editor.doc.querySelector('#hero').innerHTML,
        '<section><h1>Typed</h1><p>Text</p></section>',
    )
})

test('the frame loads anew only when a part came or a script is missing, and once for each change', async (t) => {
    const editor = open(t)
    await editor.scope.rememberCanvasSource()

    editor.type('Typed')
    editor.server.page = pageWith(
        hero('Typed'),
        '<script src="/new.js"></script>',
    )
    await editor.wait()
    assert.equal(editor.reloads.length, 1)

    editor.canvasFrame.inert = false
    editor.scope.followCanvasLoad()
    await editor.wait()
    assert.equal(editor.reloads.length, 1)
})

test('the panel tells a screen reader nothing about the letters typed in it', () => {
    const panel = view('visual-editor/inspector')
    const live = panel.slice(
        panel.indexOf('x-effect="followInspector()"') - 80,
        panel.indexOf('x-effect="followInspector()"'),
    )

    assert.match(live, /<span\s+hidden/)
})

const wrapped = (title, { className = 'space-sm', settings = 'none' } = {}) =>
    `<div data-capell-widget-runtime data-capell-widget-settings='{"motion":"${settings}"}' class="${className}">${hero(title)}</div>`

for (const [name, looks, remembered] of [
    ['a motion setting', { settings: 'fade' }, true],
    ['a spacing setting', { className: 'space-xl' }, true],
    [
        'a spacing setting, before the page was read once',
        { className: 'space-xl' },
        false,
    ],
]) {
    test(`${name} loads the frame anew once, and the letters after it do not`, async (t) => {
        // Bug caught: these stand on the wrapper outside the part, so they did not show before Save.
        const editor = open(t, { page: pageWith(wrapped('Stored')) })
        if (remembered) await editor.scope.rememberCanvasSource()

        editor.wire.inspectorWidgetData = { title: 'Stored', look: name }
        editor.scope.followInspector()
        editor.server.page = pageWith(wrapped('Stored', looks))
        await editor.wait()
        assert.equal(editor.reloads.length, 1)

        // The frame comes back as the server drew it.
        editor.doc.querySelector('[data-capell-widget-runtime]').outerHTML =
            wrapped('Stored', looks)
        editor.canvasFrame.inert = false
        editor.scope.followCanvasLoad()
        await editor.wait()

        editor.type('Typed')
        editor.server.page = pageWith(wrapped('Typed', looks))
        await editor.wait()

        assert.equal(editor.reloads.length, 1)
        assert.equal(editor.heading(), 'Typed')
    })
}

test('a heading that somebody types on the page itself is not drawn over', async (t) => {
    // Bug caught: the letters and the caret were gone when a drawing from the panel arrived.
    const editor = open(t)
    await editor.scope.rememberCanvasSource()
    const heading = editor.doc.querySelector('#hero h1')
    heading.dataset.clbPreviewHeading = ''
    heading.setAttribute('contenteditable', 'plaintext-only')
    heading.textContent = 'On the page'

    editor.type('Typed')
    editor.server.page = pageWith(hero('Typed'))
    await editor.wait()

    assert.equal(editor.doc.querySelector('#hero h1'), heading)
    assert.equal(heading.textContent, 'On the page')
    assert.equal(editor.reloads.length, 0)
})

test("only a script the server marked gets the page's nonce, not one that came in with content", async (t) => {
    const part = (scripts) =>
        `<div id="hero" class="layout-widget"><h1>Stored</h1>${scripts}</div>`
    const editor = open(t, {
        page: pageWith(part(''), '<script nonce="shown"></script>'),
    })
    await editor.scope.rememberCanvasSource()

    editor.type('Stored ')
    editor.server.page = pageWith(
        part(
            '<script id="own" nonce="answer"></script><script id="bare"></script><script id="guess" nonce="guess"></script>',
        ),
        '<script nonce="answer"></script>',
    )
    await editor.wait()

    assert.deepEqual(
        ['own', 'bare', 'guess'].map(
            (id) => editor.doc.getElementById(id).nonce,
        ),
        ['shown', '', ''],
    )
})

test('the style of a choice that is taken back goes with it, and the styles of the page stay', async (t) => {
    const page = (title, extra = '') =>
        pageWith(hero(title), `<style>h1{color:red}</style>${extra}`)
    const editor = open(t, { page: page('Stored') })
    const styles = () => editor.doc.head.querySelectorAll('style').length
    await editor.scope.rememberCanvasSource()

    editor.type('One')
    editor.server.page = page('One', '<style>h1{color:blue}</style>')
    await editor.wait()
    assert.equal(styles(), 2)

    editor.type('Two')
    editor.server.page = page('Two')
    await editor.wait()
    assert.equal(styles(), 1)
})
