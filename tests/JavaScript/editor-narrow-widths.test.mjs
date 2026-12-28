import assert from 'node:assert/strict'
import { execFileSync } from 'node:child_process'
import { readFileSync } from 'node:fs'
import { after, before, test } from 'node:test'
import { fileURLToPath } from 'node:url'
import { chromium } from 'playwright'

const repository = fileURLToPath(new URL('../../../../', import.meta.url))
const read = (path) => readFileSync(repository + path, 'utf8')
const script = (name) =>
    read(
        `packages/layout-builder/resources/views/livewire/filament/layout-builder/visual-editor/scripts/${name}.blade.php`,
    ).replace(/\{\{--[\s\S]*?--\}\}/g, '')
const styles =
    read('vendor/filament/filament/dist/theme.css') +
    read(
        'packages/layout-builder/resources/css/layout-builder/admin/capell-layout-filament.css',
    )

// The shipped Blade, so a renamed class or a moved button is measured as it is.
const render = (options) =>
    JSON.parse(
        execFileSync(
            process.env.PHP_BINARY ?? 'php',
            ['packages/layout-builder/tests/Support/render-editor.php'],
            {
                cwd: repository,
                input: JSON.stringify(options),
                encoding: 'utf8',
            },
        ),
    )

const LONG =
    'A very long widget name that goes on past two whole lines of any narrow column on any screen there is'
const WORD = 'Donaudampfschifffahrtsgesellschaftskapitän'
const area = (name, extra = {}) => ({
    name,
    widgets: [
        {
            name: 'Latest Articles',
            heading: 'Latest articles ',
            summary: 'Latest Articles',
        },
        { name: 'Publications', heading: 'Read our papers', summary: 'Assets' },
        { name: LONG },
        { name: WORD },
    ],
    ...extra,
})
const three = [
    area('Sidebar'),
    area(LONG),
    area('Hidden one', { hidden: true }),
]

let browser
before(async () => {
    browser = await chromium.launch({ channel: process.env.PLAYWRIGHT_CHANNEL })
})
after(async () => {
    await browser?.close()
})

const openEditor = async (
    t,
    { html, dark = false, rtl = false, touch = false },
) => {
    const context = await browser.newContext({
        hasTouch: touch,
        isMobile: touch,
        viewport: { width: 1440, height: 900 },
    })
    t.after(() => context.close())

    const page = await context.newPage()

    await page.setContent(`<!doctype html>
        <html class="${dark ? 'dark' : ''}" dir="${rtl ? 'rtl' : 'ltr'}"><head><style>${styles}
            body { margin: 0; font-family: Arial, sans-serif; }
            .h-4 { height: 1rem; } .w-4 { width: 1rem; } [x-cloak] { display: none; }
        </style></head><body>
        <section class="layout-builder-visual-editor">${html.toolbar}</section>
        <div id="canvas"></div><template id="rows">${html.canvas}</template></body></html>`)
    await page.addScriptTag({
        content: `window.editor = {${script('canvas-styles')}${script('top-bar')}};
            const root = document.getElementById('canvas').attachShadow({ mode: 'open' });
            root.innerHTML = '<style>' + editor.shadowStyles() + '</style>' + document.getElementById('rows').innerHTML;
            editor.mountToolbar?.(document.querySelector('.layout-builder-visual-toolbar'));`,
    })

    return page
}

const measureAreas = (page, width) =>
    page.evaluate((areaWidth) => {
        const root = document.getElementById('canvas').shadowRoot
        const box = (element) => {
            const { left, right, top, bottom, width, height } =
                element.getBoundingClientRect()

            return { left, right, top, bottom, width, height }
        }

        root.querySelector('.clb-preview-container-list').style.cssText =
            `grid-template-columns: repeat(3, ${areaWidth}px); width: max-content`

        return [...root.querySelectorAll('.clb-preview-container')].map(
            (container) => {
                container.style.gridColumn = 'auto'

                const header = container.querySelector(
                    '.clb-preview-container-header',
                )
                const add = header.querySelector(
                    '[data-clb-preview-action="add-widget"]',
                )

                return {
                    width: container.offsetWidth,
                    header: box(header),
                    title: header.querySelector('h3').title,
                    corners: [container, header].map((element) => {
                        const style = getComputedStyle(element)

                        return [
                            style.borderTopLeftRadius,
                            style.borderTopRightRadius,
                        ]
                    }),
                    lowerCorner:
                        getComputedStyle(container).borderBottomLeftRadius,
                    add: {
                        ...box(add),
                        title: add.title,
                        name: add.getAttribute('aria-label'),
                        words: add.querySelector('span').offsetWidth > 0,
                    },
                    names: [
                        ...container.querySelectorAll('.clb-preview-row-name'),
                    ].map((name) => {
                        const text = name.firstChild
                        const pen = document
                            .createElement('canvas')
                            .getContext('2d')

                        pen.font = getComputedStyle(name).font

                        return {
                            text: name.textContent,
                            title: name.title,
                            width: name.clientWidth,
                            lines: Math.round(
                                name.clientHeight /
                                    Number.parseFloat(
                                        getComputedStyle(name).lineHeight,
                                    ),
                            ),
                            longestWord: Math.max(
                                ...name.textContent
                                    .split(/\s+/)
                                    .map((word) => pen.measureText(word).width),
                            ),
                            brokenWords: [
                                ...name.textContent.matchAll(/\S+/g),
                            ].filter((match) => {
                                const range = document.createRange()

                                range.setStart(text, match.index)
                                range.setEnd(
                                    text,
                                    match.index + match[0].length,
                                )

                                return (
                                    new Set(
                                        [...range.getClientRects()].map(
                                            (rect) => Math.round(rect.top),
                                        ),
                                    ).size > 1
                                )
                            }).length,
                            others: [...name.parentElement.children]
                                .slice(1)
                                .map((line) => line.textContent.trim()),
                        }
                    }),
                }
            },
        )
    }, width)

for (const [title, options] of Object.entries({
    light: {},
    'dark, German': { dark: true, locale: 'de' },
    'right to left': { rtl: true },
    'a touch screen': { touch: true },
})) {
    test(`an item's name keeps its words whole at every area width: ${title}`, async (t) => {
        const page = await openEditor(t, {
            ...options,
            html: render({ locale: options.locale, areas: three }),
        })

        for (const width of [150, 250, 400, 700, 1200]) {
            // All of the row but its padding, the icon where there is one, and the button that stays in sight on touch.
            const room =
                width - (width < 208 ? 36 : 80) - (options.touch ? 26 : 0)

            for (const box of await measureAreas(page, width)) {
                assert.equal(box.width, width)

                for (const name of box.names) {
                    const at = `"${name.text}" at ${width}px`

                    assert.equal(name.brokenWords, 0, `${at} breaks a word`)
                    assert.ok(name.lines <= 2, `${at} has ${name.lines} lines`)
                    assert.equal(name.title, name.text)
                    assert.ok(
                        name.width >= Math.min(name.longestWord, room),
                        `${at} has ${name.width}px for a word of ${name.longestWord}px`,
                    )
                }

                assert.deepEqual(
                    box.names.map((name) => name.others),
                    [[], ['Read our papers', 'Assets'], [], []],
                    'a second line repeats the name, or a line is lost',
                )

                // The plus stands at the end of the header's one line, and the coloured line above it is straight.
                const gap = options.rtl
                    ? box.add.left - box.header.left
                    : box.header.right - box.add.right

                assert.ok(gap >= 0 && gap <= 16, `Add is ${gap}px from the end`)
                assert.equal(box.add.words, width >= 400)
                assert.ok(box.add.name && box.add.title)
                assert.ok(box.title)
                assert.deepEqual(box.corners.flat(), Array(4).fill('0px'))
                assert.equal(box.lowerCorner, '12px')
            }

            const [plain] = await measureAreas(page, width)

            assert.ok(
                plain.header.height <= 52,
                `the header is ${plain.header.height}px tall at ${width}px`,
            )
        }
    })
}

test("an item's actions work by keyboard in a narrow area, and stay in sight on touch", async (t) => {
    const html = render({ areas: three })
    const page = await openEditor(t, { html })
    const opacity = (target, selector) =>
        target.evaluate(
            (_, query) =>
                Number(
                    getComputedStyle(
                        document
                            .getElementById('canvas')
                            .shadowRoot.querySelector(query),
                    ).opacity,
                ),
            selector,
        )

    await measureAreas(page, 150)

    const menu = page
        .locator('.clb-preview-widget-actions [data-clb-preview-action="menu"]')
        .first()

    assert.equal(
        await opacity(page.locator('body'), '.clb-preview-widget-actions'),
        0,
    )
    await menu.focus()
    await page.waitForTimeout(250)
    assert.equal(
        await opacity(page.locator('body'), '.clb-preview-widget-actions'),
        1,
    )

    const touch = await openEditor(t, { html, touch: true })

    await measureAreas(touch, 150)
    for (const selector of [
        '.clb-preview-widget-actions',
        '.clb-preview-section-menu',
    ]) {
        assert.equal(await opacity(touch.locator('body'), selector), 1)
    }

    const overlaps = await touch.evaluate(() => {
        const root = document.getElementById('canvas').shadowRoot

        return [...root.querySelectorAll('.clb-preview-widget')].filter(
            (widget) =>
                widget
                    .querySelector('.clb-preview-row-name')
                    .getBoundingClientRect().right >
                widget
                    .querySelector('.clb-preview-widget-actions')
                    .getBoundingClientRect().left,
        ).length
    })

    assert.equal(overlaps, 0, 'the button that stays lies over a name')
})

const measureToolbar = async (page, width) => {
    await page.evaluate((editorWidth) => {
        document.querySelector('.layout-builder-visual-editor').style.width =
            `${editorWidth}px`
    }, width)
    // The step is set in the frame after the one that sees the new width.
    await page.evaluate(
        () =>
            new Promise((resolve) => {
                let frames = 4
                const next = () =>
                    frames-- ? requestAnimationFrame(next) : resolve()

                next()
            }),
    )

    return page.evaluate(() => {
        const toolbar = document.querySelector('.layout-builder-visual-toolbar')
        const bounds = toolbar.getBoundingClientRect()

        return [
            ...toolbar.querySelectorAll(
                'button, .layout-builder-editor-status',
            ),
        ]
            .filter((control) => control.offsetWidth > 0)
            .map((control) => {
                const rect = control.getBoundingClientRect()
                const label = control.querySelector('span')
                const range = document.createRange()

                range.selectNodeContents(label ?? control)

                return {
                    name:
                        control.getAttribute('aria-label') ??
                        control.textContent.trim(),
                    hint: control.title || control.hasAttribute('x-tooltip'),
                    left: rect.left,
                    right: rect.right,
                    top: rect.top,
                    bottom: rect.bottom,
                    inside:
                        rect.left >= bounds.left && rect.right <= bounds.right,
                    words: label
                        ? label.offsetWidth > 1
                        : Number.parseFloat(
                              getComputedStyle(control).fontSize,
                          ) > 0,
                }
            })
    })
}

for (const [title, options] of Object.entries({
    'in a page': {},
    'in a page, German': { locale: 'de' },
    'in a page with unsaved changes': { modified: true },
    'in a page with unsaved changes, German, right to left': {
        locale: 'de',
        modified: true,
        rtl: true,
    },
})) {
    test(`no two toolbar controls overlap from 320px up: ${title}`, async (t) => {
        const page = await openEditor(t, {
            ...options,
            html: render({ areas: [], ...options }),
        })
        const steps = new Set()

        for (let width = 320; width <= 1400; width += 30) {
            const controls = await measureToolbar(page, width)
            const named = (pattern) =>
                controls.filter((control) => pattern.test(control.name))

            controls.forEach((control, index) => {
                const at = `${control.name} at ${width}px`

                assert.ok(control.name && control.hint, `${at} has no title`)
                assert.ok(control.inside, `${at} leaves the toolbar`)
                assert.ok(control.bottom - control.top <= 36, `${at} wraps`)
                controls.slice(index + 1).forEach((other) => {
                    assert.ok(
                        control.right <= other.left + 0.5 ||
                            other.right <= control.left + 0.5 ||
                            control.bottom <= other.top + 0.5 ||
                            other.bottom <= control.top + 0.5,
                        `${at} overlaps ${other.name}`,
                    )
                })
            })

            for (const control of named(
                /^(Undo|Redo|Rückgängig|Wiederholen)/,
            )) {
                assert.equal(Math.round(control.right - control.left), 34)
            }

            assert.ok(named(/^(Save Layout|Layout speichern)$/)[0].words)

            const devices = named(/^(Desktop|Tablet|Mobile|Mobil)$/)
            const rest = named(
                /^(Show as rows|Structure|Theme|Als Zeilen zeigen|Struktur|Design)$/,
            )

            assert.equal(devices.length, 3)
            assert.equal(rest.length, 3)
            assert.equal(new Set(devices.map(({ words }) => words)).size, 1)
            assert.equal(new Set(rest.map(({ words }) => words)).size, 1)
            assert.ok(
                !devices[0].words || rest[0].words,
                'the device names go first',
            )

            const middles = new Set(
                controls.map(({ top, bottom }) =>
                    Math.round((top + bottom) / 2),
                ),
            )

            assert.ok(
                middles.size <= (width < 600 ? 2 : 1),
                `${width}px: ${middles.size} rows`,
            )
            steps.add(`${devices[0].words} ${rest[0].words}`)
        }

        assert.deepEqual([...steps], ['false false', 'false true', 'true true'])
    })
}

test('the toolbar makes room for a badge that appears, and after a redraw', async (t) => {
    const page = await openEditor(t, { html: render({ areas: [] }) })
    const step = () =>
        page.evaluate(
            () =>
                document.querySelector('.layout-builder-visual-toolbar').dataset
                    .compact,
        )

    let width = 1400
    while ((await step()) === '0') await measureToolbar(page, (width -= 10))
    await measureToolbar(page, width + 10)
    assert.equal(await step(), '0')

    await page.evaluate(() =>
        document
            .querySelector('.layout-builder-panel-toggle')
            .insertAdjacentHTML(
                'afterend',
                '<span class="layout-builder-editor-status">Unsaved changes</span>',
            ),
    )
    assert.equal(await step(), '1')

    // Livewire takes off what its own HTML does not have.
    await page.evaluate(() =>
        document
            .querySelector('.layout-builder-visual-toolbar')
            .removeAttribute('data-compact'),
    )
    assert.equal(await step(), '1')
})
