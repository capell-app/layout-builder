import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { after, before, test } from 'node:test'
import { chromium } from 'playwright'

const views =
    '../../resources/views/livewire/filament/layout-builder/visual-editor/'
const read = (path) => readFileSync(new URL(path, import.meta.url), 'utf8')
const script = (name) =>
    read(`${views}scripts/${name}.blade.php`).replace(
        /\{\{--[\s\S]*?--\}\}/g,
        '',
    )
const sandbox =
    read(`${views}canvas.blade.php`).match(/sandbox="[^"]*"/)?.[0] ?? ''
const livewire = read('../../../../vendor/livewire/livewire/dist/livewire.js')
const origin = 'http://editor.test'

// A page drawn by its own theme: the list with wire:navigate from the report, and every other thing that acts by itself.
const canvas = `<!doctype html><html><head><style>
        body { margin: 0; } a, button, .card, input, summary { display: block; width: 200px; height: 30px; color: rgb(0, 0, 0); }
        /* Clear of the editor's own bar, which would take the click. */
        #dom-list { padding-top: 60px; }
        a:hover, button:hover { color: rgb(255, 0, 0); }
    </style></head><body>
    <header><a id="logo" href="/left">Home</a></header>
    <main tabindex="0"><section id="dom-main"><div id="dom-list">
        <a id="navigate" href="/left" wire:navigate>Add one capability</a>
        <a id="plain" href="/left">Plain link</a>
        <a id="blank" href="/left" target="_blank">New tab</a>
        <button id="script" type="button" onclick="location.href = '/left'">Script</button>
        <div id="card" class="card" onclick="location.href = '/left'">Card</div>
        <div id="press" class="card" onmousedown="location.href = '/left'">Press</div>
        <form action="/left"><input id="field" name="q" value="words"><button id="submit">Search</button></form>
        <details><summary id="summary">More</summary>Hidden</details>
        <div id="tabstop" class="card" tabindex="0">Tab stop</div>
        <h2 id="linked" style="height: 30px; margin: 0"><a href="/left" wire:navigate><span>Linked heading</span></a></h2>
        <div id="space" style="height: 30px"></div>
    </div></section></main>
    <script>
        window.addEventListener('click', () => { if (window.leaveOnClick) location.href = '/left' }, true);
        setTimeout(() => document.getElementById('dom-list').insertAdjacentHTML('beforeend',
            '<div id="late"><a id="late-link" href="/left" wire:navigate>Late</a><button id="late-button" onclick="location.href = \\'/left\\'">Late button</button></div>'), 50);
    </script>
    <script src="/livewire.js" data-csrf="x" data-update-uri="/livewire/update"></script></body></html>`

const editor = `<!doctype html><html><body style="margin: 0">
    <iframe id="frame" ${sandbox} style="border: 0; width: 1280px; height: 700px"></iframe>
    <script>
        window.leaving = 0;
        window.addEventListener('beforeunload', () => { window.leaving++ });
        const frame = document.getElementById('frame');
        const payload = { dataset: { url: '/canvas', labels: '{}' } };
        window.editor = {
            editorRoot: {}, activeBreakpoint: 'desktop', actionLoading: false, hasCanvasFrame: true, canvasView: 'preview', selectedNode: null,
            layoutModified: true, actionLabels: {},
            ...new Function(\`return {${['canvas', 'drag', 'frame', 'theme']
                .map(script)
                .join('')
                .replace(/[\\`$]/g, '\\$&')
                .replace(/<\/script/g, '<\\/script')}}\`)(),
            $refs: { canvasFrame: frame, canvasFramePayload: payload },
            $nextTick: (callback) => callback(),
            previewPayloadElement: (name) => name === 'canvasFramePayload' ? payload : null,
            // The panel beside the canvas: which words it was asked for, and whose menu.
            wanted: [], menus: [], mayLeaveInspectorText: () => true, closeInspectorMenus() {},
            wantInspectorField(words) { this.wanted.push(words) },
            showMoreFor(element) { this.menus.push(element.dataset.clbPreviewNode) },
            applyThemePreview() {}, mayLeaveThemeRail: () => true, handleEscape() {}, markSelectedTreeNode() {}, scrollSelectedTreeNodeIntoView() {}, fitCanvasFrame() {},
            previewContainerActions: { main: { domId: 'dom-main', containerKey: 'main', label: 'Main', position: 0, widgetCount: 1, canEditLayout: true, canToggleHidden: true } },
            previewWidgetActions: { list: { domId: 'dom-list', containerKey: 'main', widgetIndex: 0, label: 'Site map', canEditLayout: true } },
        };
        frame.addEventListener('load', () => { window.loads = (window.loads || 0) + 1; editor.prepareCanvasFrame() });
        editor.syncCanvasFrame();
    </script></body></html>`

let browser
before(async () => {
    browser = await chromium.launch({ channel: process.env.PLAYWRIGHT_CHANNEL })
})
after(async () => {
    await browser?.close()
})

const openCanvas = async (t) => {
    const context = await browser.newContext({
        viewport: { width: 1280, height: 720 },
    })
    const left = []

    t.after(() => context.close())
    await context.route('**/*', (route) => {
        const { pathname } = new URL(route.request().url())
        const body = {
            '/': editor,
            '/canvas': canvas,
            '/livewire.js': livewire,
        }[pathname]

        if (body === undefined) left.push(pathname)

        return route.fulfill({
            contentType: pathname.endsWith('.js')
                ? 'text/javascript'
                : 'text/html',
            body: body ?? '<p>Left</p>',
        })
    })

    const page = await context.newPage()

    await page.goto(`${origin}/`)
    const frame = page.frames()[1]

    await frame.waitForSelector('#late')
    await frame.waitForFunction(() => window.Livewire && window.Alpine)

    return {
        page,
        frame,
        // Long enough for a request, a frame or a new tab to have started.
        stayed: async (what) => {
            await page.waitForTimeout(150)
            assert.deepEqual(left, [], `${what} asked for another page`)
            assert.equal(context.pages().length, 1, `${what} opened a tab`)
            assert.equal(page.frames()[1].url(), `${origin}/canvas`)
            assert.deepEqual(
                await page.evaluate(() => [
                    location.pathname,
                    window.leaving,
                    window.loads,
                    window.editor.layoutModified,
                ]),
                ['/', 0, 1, true],
                `${what} left the editor`,
            )
        },
    }
}

test('while the page loads again, the canvas says so', async (t) => {
    const { page } = await openCanvas(t)
    await page.addStyleTag({
        content: read(
            '../../resources/css/layout-builder/admin/capell-layout-filament.css',
        ),
    })
    const seen = () =>
        page.evaluate(() => {
            const viewport = window.editor.$refs.canvasFrameViewport

            return [
                getComputedStyle(viewport.firstElementChild).visibility,
                viewport.getAttribute('aria-busy'),
                window.editor.$refs.canvasFrame.inert,
            ]
        })

    await page.evaluate(() => {
        const viewport = document.createElement('div')

        viewport.className = 'layout-builder-canvas-frame'
        viewport.innerHTML =
            '<span class="layout-builder-canvas-loading">Loading</span>'
        document.body.append(viewport)
        window.editor.$refs.canvasFrameViewport = viewport
        window.editor.$refs.canvasFramePayload.dataset.url = '/canvas?again'
        window.editor.syncCanvasFrame()
    })

    assert.deepEqual(await seen(), ['visible', 'true', true])
    await page.waitForFunction(() => window.loads === 2)
    assert.deepEqual(await seen(), ['hidden', 'false', false])
})

const middle = async (frame, id) => {
    const box = await frame.locator(`#${id}`).boundingBox()

    return [box.x + 20, box.y + box.height / 2]
}

for (const id of [
    'navigate',
    'plain',
    'blank',
    'script',
    'card',
    'press',
    'submit',
    'late-link',
    'late-button',
]) {
    test(`a click on #${id} in the canvas selects its widget and goes nowhere`, async (t) => {
        const { page, frame, stayed } = await openCanvas(t)
        const [x, y] = await middle(frame, id)

        await page.mouse.click(x, y)
        assert.equal(
            await page.evaluate(() => window.editor.selectedNode),
            'list',
        )
        await page.mouse.click(x, y, { button: 'middle' })
        await page.keyboard.down('ControlOrMeta')
        await page.mouse.click(x, y)
        await page.keyboard.up('ControlOrMeta')
        await page.mouse.dblclick(x, y)
        await stayed(id)
    })
}

test('a click on linked words asks the panel for those words', async (t) => {
    const { page, frame, stayed } = await openCanvas(t)

    for (const id of ['card', 'linked', 'plain', 'submit', 'space']) {
        await page.mouse.click(...(await middle(frame, id)))
    }

    // The editor's own handle holds words too, and they are not the page's.
    await frame.locator('.clb-canvas-widget .clb-canvas-handle').click()

    // The link itself is out of reach, so the click reports the element around it. Empty space asks for nothing.
    assert.deepEqual(await page.evaluate(() => window.editor.wanted), [
        'Card',
        'Linked heading',
        'Plain link',
        'Search',
        null,
        null,
    ])
    await stayed('linked words')
})

test("the keyboard reaches a widget's menu in the panel", async (t) => {
    const { page, frame, stayed } = await openCanvas(t)

    await frame.locator('#dom-list').focus()
    await page.keyboard.press('Enter')

    for (let press = 0; press < 5; press++) {
        const action = await frame.evaluate(
            () => document.activeElement.dataset.clbPreviewAction,
        )

        if (action === 'more') break
        await page.keyboard.press('Tab')
    }

    await page.keyboard.press('Enter')
    assert.deepEqual(await page.evaluate(() => window.editor.menus), ['list'])
    await stayed('the menu')
})

test('a click outside every widget goes nowhere either', async (t) => {
    const { page, frame, stayed } = await openCanvas(t)

    await page.mouse.click(...(await middle(frame, 'logo')))
    await stayed('the logo')
})

test('only the editor takes keyboard focus on the canvas, and Enter opens nothing', async (t) => {
    const { page, frame, stayed } = await openCanvas(t)
    const focused = new Set()

    await page.evaluate(() => document.getElementById('frame').focus())

    for (let press = 0; press < 25; press++) {
        await page.keyboard.press('Tab')
        focused.add(
            await frame.evaluate(() => {
                const active = document.activeElement

                return active === document.body
                    ? 'nothing'
                    : active.closest('#clb-canvas-overlay')
                      ? 'editor control'
                      : active.id
            }),
        )
    }

    assert.deepEqual([...focused].sort(), [
        'dom-list',
        'dom-main',
        'editor control',
        'nothing',
    ])

    // Neither a script nor a click puts the cursor in a field or on a link.
    for (const id of ['navigate', 'field', 'late-link', 'tabstop']) {
        await frame.evaluate(
            (name) => document.getElementById(name).focus(),
            id,
        )
        await page.keyboard.press('Enter')
        await page.keyboard.type('x')
        assert.notEqual(
            await frame.evaluate(() => document.activeElement.id),
            id,
        )
    }

    assert.equal(await frame.locator('#field').inputValue(), 'words')
    await stayed('the keyboard')
})

test('a link shows no hover colour, and cannot be dragged away', async (t) => {
    const { page, frame, stayed } = await openCanvas(t)
    const [x, y] = await middle(frame, 'navigate')

    await page.mouse.move(x, y)
    assert.equal(
        await frame
            .locator('#navigate')
            .evaluate((link) => getComputedStyle(link).color),
        'rgb(0, 0, 0)',
    )

    await frame.evaluate(() =>
        document.addEventListener('dragstart', (event) => {
            window.dragged = event.target.id
        }),
    )
    await page.mouse.move(...(await middle(frame, 'logo')))
    await page.mouse.down()
    await page.mouse.move(x, y + 90, { steps: 5 })
    await page.mouse.up()
    assert.notEqual(await frame.evaluate(() => window.dragged), 'logo')
    await stayed('dragging a link')
})

test("the page's own scripts cannot leave, and the editor can still redraw", async (t) => {
    const { page, frame, stayed } = await openCanvas(t)

    // Registered before the editor's, so it hears the click first.
    await frame.evaluate(() => {
        window.leaveOnClick = true
    })
    await page.mouse.click(...(await middle(frame, 'card')))
    await stayed('a script that listens first')

    await frame.evaluate(() => {
        HTMLFormElement.prototype.submit.call(document.querySelector('form'))
        window.open('/left')
        window.Livewire.navigate('/left')
    })
    await page.waitForTimeout(150)
    assert.equal(page.context().pages().length, 1)
    assert.equal(page.frames()[1].url(), `${origin}/canvas`)

    await page.evaluate(() => {
        window.editor.$refs.canvasFramePayload.dataset.url = '/canvas?v=2'
        window.editor.syncCanvasFrame()
    })
    await page.waitForFunction(() => window.loads === 2)
    assert.equal(page.frames()[1].url(), `${origin}/canvas?v=2`)
    assert.equal(
        await page.evaluate(() => document.getElementById('frame').inert),
        false,
    )
})
