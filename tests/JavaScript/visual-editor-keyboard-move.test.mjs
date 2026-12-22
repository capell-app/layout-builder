import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { test } from 'node:test'
import { JSDOM } from 'jsdom'

const script = (name) =>
    readFileSync(
        new URL(
            `../../resources/views/livewire/filament/layout-builder/visual-editor/scripts/${name}.blade.php`,
            import.meta.url,
        ),
        'utf8',
    ).replace(/\{\{--[\s\S]*?--\}\}/g, '')

const labels = {
    move: 'Move',
    moveSection: 'Move section',
    moveWidget: 'Move widget',
    moveUp: 'Move up',
    moveDown: 'Move down',
    edit: 'Edit',
    addWidget: 'Add widget',
}

const payloadFor = (order) => {
    const containers = {}
    const widgets = {}

    order.forEach(([key, area, names], position) => {
        containers[key] = {
            domId: `dom-${key}`,
            containerKey: key,
            label: key,
            area,
            position,
            colspan: 12,
            widgetCount: names.length,
            canEditLayout: true,
            isReorderLocked: false,
        }
        names.forEach((name, widgetIndex) => {
            widgets[`${key}-${widgetIndex}`] = {
                domId: `dom-${key}-${widgetIndex}`,
                containerKey: key,
                widgetIndex,
                label: name,
                canEditLayout: true,
            }
        })
    })

    return { containers, widgets }
}

// Waits on the state of the work, never on a fixed delay, so a slow machine cannot make a test fail.
const turn = () => new Promise((resolve) => setImmediate(resolve))

const until = async (condition, what) => {
    const deadline = Date.now() + 10000

    while (!condition()) {
        if (Date.now() > deadline) assert.fail(`Timed out waiting for ${what}`)
        await turn()
    }
}

// The canvas as the browser runs it: a page in a frame that reloads when the server accepts a new order.
const openCanvas = (t, order, { takenOnArrival = false } = {}) => {
    const page = new JSDOM('<p id="announcer"></p>', {
        pretendToBeVisual: true,
    })
    const frame = { dataset: { url: 'order-0' }, style: {} }
    const payloadElement = { dataset: {} }
    const reloads = []
    const calls = []
    let busy = 0
    let payload = payloadFor(order)

    const load = () => {
        const html = order
            .map(
                ([key, , names]) =>
                    `<section id="dom-${key}">${names.map((name, index) => `<div id="dom-${key}-${index}">${name}<button>Theme button</button></div>`).join('')}</section>`,
            )
            .join('')

        const dom = new JSDOM(`<body>${html}</body>`, {
            pretendToBeVisual: true,
        })
        // A browser does not count focus set by a script in a page that has just loaded as :focus-visible.
        const matches = dom.window.Element.prototype.matches
        const query = dom.window.Element.prototype.querySelector
        dom.window.Element.prototype.matches = function (selector) {
            return selector !== ':focus-visible' && matches.call(this, selector)
        }
        dom.window.Element.prototype.querySelector = function (selector) {
            return selector === ':focus-visible'
                ? null
                : query.call(this, selector)
        }
        dom.window.scrollTo = () => {}
        frame.contentDocument = dom.window.document
        frame.contentWindow = dom.window
        canvas.prepareCanvasFrame()
    }
    const move = (method, [key, argument]) => {
        calls.push([method, key, argument])

        if (takenOnArrival) {
            Object.values(payload.containers).forEach(
                (action) => (action.isReorderLocked = true),
            )

            return
        }

        const direction = method.endsWith('Up') ? -1 : 1

        if (method.startsWith('moveWidget')) {
            const names = order.find(([name]) => name === key)[2]
            names.splice(argument + direction, 0, ...names.splice(argument, 1))
        } else {
            const index = order.findIndex(([name]) => name === key)
            const to =
                method === 'reorderContainers' ? argument : index + direction
            order.splice(to, 0, ...order.splice(index, 1))
        }

        payload = payloadFor(order)
        reloads.push(`order-${calls.length}`, `order-${calls.length}-refreshed`)
    }

    const editorRoot = {}
    // Livewire rebuilds the component after a move, so nothing may be remembered in it.
    const component = () => ({
        editorRoot,
        ...new Function(
            `return {${script('canvas')}${script('drag')}${script('frame')}${script('theme')}}`,
        )(),
        $refs: {
            canvasFrame: frame,
            canvasFramePayload: payloadElement,
            moveAnnouncer: page.window.document.querySelector('#announcer'),
        },
        actionLabels: {
            moved: ':item moved. Position :position of :total.',
            moveEdge: ':item cannot move any further.',
            moveRefused: 'Nothing was moved.',
        },
        activeBreakpoint: 'desktop',
        actionLoading: false,
        hasCanvasFrame: true,
        canvasView: 'preview',
        selectedNode: null,
        canvasFrameLabels: () => labels,
        previewPayloadElement: (name) => canvas.$refs[name],
        fitCanvasFrame: () => {},
        handleEscape: () => {},
        syncPreviewPayload() {
            this.previewContainerActions = payload.containers
            this.previewWidgetActions = payload.widgets
        },
        editorWire: () => ({
            $call: async (method, ...args) => {
                busy++

                try {
                    if (method !== 'refreshVisualPreview') move(method, args)
                } finally {
                    busy--
                }
            },
        }),
        afterLivewirePreviewMutation: async () => {
            busy++

            try {
                // The frame loads once for the move and once more for the refresh that follows it.
                for (const url of reloads.splice(0)) {
                    canvas = component()
                    payloadElement.dataset.url = url
                    canvas.syncCanvasFrame()
                    load()
                }
            } finally {
                busy--
            }
        },
    })
    let canvas = component()

    const windowBefore = globalThis.window
    globalThis.window = page.window
    t.after(() => {
        globalThis.window = windowBefore
    })
    load()

    const active = () => frame.contentDocument.activeElement
    // Done once no move is in flight and the event loop has stayed idle for a few turns in a row.
    const settle = async () => {
        for (let quiet = 0; quiet < 3;) {
            await turn()
            quiet = busy === 0 ? quiet + 1 : 0
        }
    }
    const said = () =>
        page.window.document.querySelector('#announcer').textContent

    return {
        calls,
        get canvas() {
            return canvas
        },
        active,
        focus: (id) => frame.contentDocument.getElementById(id).focus(),
        redraw: () => canvas.drawCanvasFrameOverlay(),
        point: (id) =>
            frame.contentDocument.getElementById(id).dispatchEvent(
                new frame.contentWindow.MouseEvent('mouseover', {
                    bubbles: true,
                }),
            ),
        press: async (key) => {
            active().dispatchEvent(
                new frame.contentWindow.KeyboardEvent('keydown', {
                    key,
                    bubbles: true,
                    cancelable: true,
                }),
            )
            await settle()
        },
        click: async (name) => {
            const button = [
                ...active()
                    .closest('.clb-canvas-bar')
                    .querySelectorAll('button'),
            ].find((item) => item.getAttribute('aria-label') === name)
            button.focus()
            button.click()
            await settle()
        },
        owner: () =>
            active().closest('[data-clb-preview-node]')?.dataset.clbPreviewNode,
        name: () => active().getAttribute('aria-label'),
        settle,
        said,
        // The announcement is spoken a moment after the move, so wait for it rather than for a set time.
        announced: async (text) => {
            await until(() => said() === text, `the announcement "${text}"`)
            assert.equal(said(), text)
        },
    }
}
const sections = () => [
    ['intro', 'main', ['Banner', 'Text']],
    ['related', 'sidebar', []],
    ['offers', 'main', []],
    ['terms', 'main', []],
]

test('the Move handle is a button named for what it moves', async (t) => {
    // Bug caught: a handle that only a mouse can reach, with the glyph read out as its name.
    for (const [id, name] of [
        ['dom-offers', 'Move section'],
        ['dom-intro-0', 'Move widget'],
    ]) {
        const canvas = openCanvas(t, sections())

        canvas.focus(id)
        await canvas.press('Enter')

        assert.equal(canvas.active().tagName, 'BUTTON')
        assert.equal(canvas.name(), name)
        assert.equal(canvas.active().draggable, true)
        assert.equal(
            canvas.active().querySelector('[aria-hidden="true"]').textContent,
            '⠿',
        )

        await canvas.press('Escape')
        assert.equal(canvas.active().id, id)
    }
})

test('an arrow key moves a section one place and keeps the focus on it', async (t) => {
    // Bug caught: no keyboard way to reorder, or focus lost when the canvas reloads in the new order.
    const canvas = openCanvas(t, sections())

    canvas.focus('dom-offers')
    await canvas.press('Enter')
    await canvas.press('ArrowDown')

    assert.deepEqual(canvas.calls, [['moveContainerDown', 'offers', undefined]])
    assert.equal(canvas.owner(), 'offers')
    assert.equal(canvas.name(), 'Move section')
    await canvas.announced('offers moved. Position 3 of 3.')

    // The canvas redraws its bars as the page settles, and with the pointer still lying over another section.
    canvas.redraw()
    canvas.point('dom-intro')
    assert.equal(canvas.owner(), 'offers')
    assert.equal(canvas.name(), 'Move section')

    await canvas.press('ArrowDown')

    assert.equal(canvas.calls.length, 1)
    await canvas.announced('offers cannot move any further.')
})

test('a section steps over one in another area', async (t) => {
    // Bug caught: the move swaps places with a sidebar section, so nothing changes on the page.
    const canvas = openCanvas(t, sections())

    canvas.focus('dom-offers')
    await canvas.press('Enter')
    await canvas.press('ArrowUp')

    assert.deepEqual(canvas.calls, [['reorderContainers', 'offers', 0]])
    await canvas.announced('offers moved. Position 1 of 3.')
})

test('the buttons move a widget, and focus follows it to its new place', async (t) => {
    const canvas = openCanvas(t, sections())

    canvas.focus('dom-intro-0')
    await canvas.press('Enter')
    await canvas.click('Move down')

    assert.deepEqual(canvas.calls, [['moveWidgetDown', 'intro', 0]])
    assert.equal(canvas.owner(), 'intro-1')
    // Move down is off at the end, so focus falls to the handle.
    assert.equal(canvas.name(), 'Move widget')
    await canvas.announced('Banner moved. Position 2 of 2.')
})

test('a key moves nothing once the page is locked', async (t) => {
    const canvas = openCanvas(t, sections())

    canvas.focus('dom-offers')
    await canvas.press('Enter')
    canvas.canvas.previewContainerActions.intro.isReorderLocked = true
    await canvas.press('ArrowDown')

    assert.deepEqual(canvas.calls, [])
    await canvas.announced('Nothing was moved.')
})

test('a move the server refuses is not announced as done, and focus stays on the item', async (t) => {
    // Bug caught: the page was taken in the meantime, and a screen reader still hears that the widget moved.
    const canvas = openCanvas(t, sections(), { takenOnArrival: true })

    canvas.focus('dom-intro-0')
    await canvas.press('Enter')
    await canvas.press('ArrowDown')

    assert.equal(canvas.calls.length, 1)
    await canvas.announced('Nothing was moved.')
    assert.equal(canvas.owner(), 'intro-0')
    assert.deepEqual(canvas.canvas.canvasKeyboard(), {
        focus: null,
        moving: false,
        active: true,
    })
})

test('the rows view moves from the same buttons and turns off the ones that lead nowhere', async (t) => {
    const { canvas, calls, announced, settle } = openCanvas(t, sections())
    const rows = new JSDOM('<div id="host"></div>')
    const button = (handle, action) =>
        `<section data-clb-preview-node="${handle}" data-clb-preview-node-type="container"><button data-clb-preview-action="${action}"></button></section>`
    const host = rows.window.document.querySelector('#host')

    Object.assign(canvas, {
        canvasView: 'rows',
        syncCanvasFrame: () => {},
        shadowStyles: () => '',
        previewTemplateElement: () => ({
            innerHTML: button('intro', 'move-up') + button('terms', 'move-up'),
        }),
    })
    canvas.$refs.previewHost = host
    canvas.afterLivewirePreviewMutation = async () => canvas.renderPreview()
    canvas.renderPreview()

    const [first, last] = host.shadowRoot.querySelectorAll('button')
    assert.equal(first.disabled, true)
    assert.equal(last.disabled, false)

    last.click()
    await settle()

    assert.deepEqual(calls, [['moveContainerUp', 'terms', undefined]])
    await announced('terms moved. Position 2 of 3.')
    assert.equal(
        host.shadowRoot.activeElement?.closest('section').dataset
            .clbPreviewNode,
        'terms',
    )
})

test('this file waits on state, never on a fixed delay', () => {
    // Bug caught: 80 ms waits let a loaded machine fail the file at random. Use settle() or announced() instead.
    const source = readFileSync(new URL(import.meta.url), 'utf8')

    assert.doesNotMatch(source, /setTimeout\(/)
})
