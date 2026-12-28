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

// The shipped Blade of the full-screen page, with every button that one person can be offered at once.
const render = (options) =>
    JSON.parse(
        execFileSync(
            process.env.PHP_BINARY ?? 'php',
            ['packages/layout-builder/tests/Support/render-editor.php'],
            {
                cwd: repository,
                input: JSON.stringify({
                    areas: [],
                    fullScreen: true,
                    shared: true,
                    ...options,
                }),
                encoding: 'utf8',
            },
        ),
    ).page

// The most the bar may hold: Page details, Undo, the main button and its arrow. A new button goes into the menu behind the arrow, in ArrangesTheBar.php.
// The assistant is the one exception, and it is there only for a site that has connected an AI service.
const MOST_CONTROLS = 4

let browser
before(async () => {
    browser = await chromium.launch({ channel: process.env.PLAYWRIGHT_CHANNEL })
})
after(async () => {
    await browser?.close()
})

const openPage = async (t, options = {}) => {
    const context = await browser.newContext({
        viewport: { width: 1440, height: 900 },
    })
    t.after(() => context.close())

    const page = await context.newPage()

    await page.setContent(`<!doctype html>
        <html class="${options.dark ? 'dark' : ''}" dir="${options.rtl ? 'rtl' : 'ltr'}"><head><style>${styles}
            body { margin: 0; font-family: Arial, sans-serif; }
            .h-4 { height: 1rem; } .w-4 { width: 1rem; } [x-cloak] { display: none !important; }
        </style></head><body>${render(options)}</body></html>`)
    await page.addScriptTag({
        content: read('vendor/livewire/livewire/dist/livewire.js'),
    })
    // The menu behind the arrow is Filament's own.
    await page.addScriptTag({
        content: read('vendor/filament/support/dist/index.js'),
    })
    await page.evaluate(
        (body) => {
            const builder = document.querySelector(
                '.layout-builder-fullscreen-body',
            )

            // The builder's own frame, as visual-editor-markup.blade.php and index.blade.php put it round its bar.
            builder.innerHTML = `<div data-layout-builder-lock-scope><div x-data="editor"><section class="layout-builder-visual-editor">${builder.innerHTML}</section></div></div>`
            window.editor = () => ({
                ...new Function(`return {${body}}`)(),
                activeBreakpoint: 'desktop',
                canvasView: 'preview',
                compactPanels: true,
                treeOpen: false,
                treeCollapsed: false,
                actionLoading: false,
                editorRoot: null,
                askBeforeHistoryStep() {},
                init() {
                    this.editorRoot = this.$el
                    window.openedEditor = this
                },
            })
            window.Alpine.start()
        },
        script('top-bar') + script('tree'),
    )
    await page.waitForTimeout(50)

    return page
}

const controlsAt = async (page, width) => {
    await page.setViewportSize({ width, height: 900 })
    // The step of the older toolbar is set in the frame after the one that sees the new width.
    await page.waitForTimeout(60)

    return page.evaluate(() =>
        [
            ...document.querySelectorAll(
                '.layout-builder-fullscreen :is(a, button, input, select)',
            ),
        ]
            .filter(
                (control) =>
                    control.checkVisibility({ visibilityProperty: true }) &&
                    !control.closest(
                        '.fi-dropdown-panel, .layout-builder-fullscreen-note',
                    ),
            )
            .map((control) => {
                const { left, right, top, bottom } =
                    control.getBoundingClientRect()

                return {
                    name:
                        control.getAttribute('aria-label') ??
                        control.textContent.trim(),
                    hint: control.title || control.hasAttribute('x-tooltip'),
                    left,
                    right,
                    top,
                    bottom,
                }
            }),
    )
}

const rowsOf = (controls) =>
    new Set(
        controls.map(({ top, bottom }) => Math.round((top + bottom) / 2 / 4)),
    ).size

for (const [title, options] of Object.entries({
    'a page nobody sees': { standing: 'new' },
    'a live page': {},
    'a live page with a draft, dark, German': {
        dark: true,
        locale: 'de',
        standing: 'draft',
    },
    'a live page with a draft and the assistant, German': {
        assistant: true,
        locale: 'de',
        standing: 'draft',
    },
    'a live page with a draft that has a date, right to left': {
        rtl: true,
        standing: 'scheduled',
    },
    'somebody who may not publish': { standing: 'editor' },
})) {
    test(`the full-screen bar holds at most four controls, on one line where there is room: ${title}`, async (t) => {
        const page = await openPage(t, options)

        for (const [width, rows] of [
            [360, 2],
            [768, 2],
            [1115, 1],
            [1440, 1],
        ]) {
            const controls = await controlsAt(page, width)
            const names = controls.map(({ name }) => name).join(', ')

            assert.ok(
                controls.length <= MOST_CONTROLS + (options.assistant ? 1 : 0),
                `${width}px: ${controls.length} controls: ${names}`,
            )
            assert.ok(
                rowsOf(controls) <= rows,
                `${width}px: ${rowsOf(controls)} lines: ${names}`,
            )

            controls.forEach((control, index) => {
                const at = `${control.name} at ${width}px`

                assert.ok(control.name && control.hint, `${at} has no name`)
                assert.ok(
                    control.left >= 0 && control.right <= width,
                    `${at} leaves the bar`,
                )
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
        }
    })
}

for (const [title, options] of Object.entries({
    'a live page': {},
    'a live page with a draft, German': { locale: 'de', standing: 'draft' },
})) {
    // Saving a shared layout changes pages the person is not looking at, and this line is the one place that says so.
    test(`the bar says whole, at every width, that a shared layout changes other pages: ${title}`, async (t) => {
        const page = await openPage(t, options)

        for (const width of [360, 640, 700, 768, 900, 1024, 1115, 1440]) {
            await page.setViewportSize({ width, height: 900 })
            await page.waitForTimeout(60)

            const said = await page.evaluate(() => {
                const box = (element) => element.getBoundingClientRect()
                const bar = box(
                    document.querySelector('.layout-builder-fullscreen-bar'),
                )
                const line = document.querySelector(
                    '.layout-builder-fullscreen-bar .layout-builder-bar-now-line',
                )
                const words = line.querySelector(
                    '[data-layout-builder-surface="layout-usage"]',
                )

                return {
                    text: words.textContent.trim(),
                    // A line cut with three dots keeps its words' full width, past the edge of the line.
                    cut:
                        box(words).left < box(line).left - 0.5 ||
                        box(words).right > box(line).right + 0.5,
                    outside:
                        box(words).top < bar.top - 0.5 ||
                        box(words).bottom > bar.bottom + 0.5,
                    seen: words.checkVisibility({ visibilityProperty: true }),
                }
            })

            assert.match(said.text, /24/, `${width}px: ${said.text}`)
            assert.ok(said.seen, `${width}px: the line is hidden`)
            assert.ok(!said.cut, `${width}px: "${said.text}" is cut short`)
            assert.ok(
                !said.outside,
                `${width}px: "${said.text}" leaves the bar`,
            )
        }
    })
}

test('what the draft has from the page form stands whole under the bar, at every width', async (t) => {
    const page = await openPage(t, { pageFormChanges: true })

    for (const width of [360, 768, 1440]) {
        await page.setViewportSize({ width, height: 900 })
        await page.waitForTimeout(60)

        const { note, bar, words } = await page.evaluate(() => {
            const box = (name) => {
                const element = document.querySelector(name)
                const { top, bottom, left, right } =
                    element.getBoundingClientRect()

                return {
                    top,
                    bottom,
                    left,
                    right,
                    cut:
                        element.scrollWidth > element.clientWidth ||
                        element.scrollHeight > element.clientHeight + 1,
                }
            }

            return {
                note: box('.layout-builder-fullscreen-note'),
                bar: box('.layout-builder-fullscreen-bar'),
                words: document.querySelector('.layout-builder-fullscreen-note')
                    .textContent,
            }
        })

        assert.match(words, /Fresh bread every morning/)
        assert.ok(note.top >= bar.bottom - 1, `${width}px: under the bar`)
        assert.ok(note.left >= 0 && note.right <= width && !note.cut)
    }
})

test('what waits stands on one line of its own under the bar, whole, with what can be done about it', async (t) => {
    for (const [options, controls] of [
        [{ standing: 'draft' }, ['See the live page', 'Discard']],
        [
            { standing: 'draft', locale: 'de' },
            ['Seite ansehen, wie sie online ist', 'Verwerfen'],
        ],
        [{ standing: 'scheduled', dark: true }, ['Change', 'Cancel']],
        [{}, []],
        [{ standing: 'editor' }, []],
    ]) {
        const page = await openPage(t, options)

        for (const width of [360, 1440]) {
            await page.setViewportSize({ width, height: 900 })
            await page.waitForTimeout(60)

            const line = await page.evaluate(() => {
                const slot = document.querySelector(
                    '[data-layout-builder-surface="bar-waiting"]',
                )
                const { top, left, right, height } =
                    slot.getBoundingClientRect()

                return {
                    height,
                    left,
                    right,
                    under:
                        top >=
                        document
                            .querySelector('.layout-builder-fullscreen-bar')
                            .getBoundingClientRect().bottom -
                            1,
                    cut: slot.scrollWidth > slot.clientWidth,
                    controls: [...slot.querySelectorAll('a, button')].map(
                        (control) => control.textContent.trim(),
                    ),
                }
            })

            assert.deepEqual(line.controls, controls)
            assert.equal(line.height === 0, controls.length === 0)
            assert.ok(
                line.under &&
                    !line.cut &&
                    line.left >= 0 &&
                    line.right <= width,
            )
        }
    }
})

test('a phone has Undo behind the arrow instead of in the bar, and a wider screen never has it twice', async (t) => {
    const page = await openPage(t)
    const undo = () =>
        page.evaluate(() => {
            const shown = (element) =>
                getComputedStyle(element).display !== 'none' &&
                getComputedStyle(element.parentElement).display !== 'none'

            return {
                bar: shown(
                    document.querySelector(
                        '.layout-builder-fullscreen-bar button[aria-label="Undo"]',
                    ),
                ),
                menu: shown(
                    document.querySelector(
                        '[data-layout-builder-action=menu-undo]',
                    ),
                ),
            }
        })

    for (const [width, place] of [
        [390, { bar: false, menu: true }],
        [768, { bar: true, menu: false }],
        [1440, { bar: true, menu: false }],
    ]) {
        await page.setViewportSize({ width, height: 844 })
        await page.waitForTimeout(60)
        assert.deepEqual(await undo(), place, `${width}px`)
        assert.ok(
            await page.evaluate(
                () => document.documentElement.scrollWidth <= innerWidth,
            ),
            `${width}px: the page moves sideways`,
        )
    }
})

const arrowOf = (page) => page.locator('[data-publish-menu]')
const menuOf = (page) => page.locator('.layout-builder-bar-primary [role=menu]')

test('one button stands at the right, with one menu behind its arrow: what saves comes first', async (t) => {
    // Bug caught: a second button for Save draft, and More beside both, which people took for three ways to save.
    for (const [standing, main, saving] of [
        ['live', 'Save', ['Save as draft', 'Schedule', 'Unpublish']],
        ['draft', 'Publish', ['Save draft', 'Schedule', 'Unpublish']],
        ['new', 'Publish', ['Save draft', 'Schedule']],
        ['editor', 'Save draft', null],
        // Somebody who may not save still gets at the rest.
        ['reader', null, null],
    ]) {
        const page = await openPage(t, { standing })
        const { right, buttons, groups } = await page.evaluate(() => {
            const words = (elements) =>
                [...elements].map((element) => element.textContent.trim())
            const group = document.querySelector('.layout-builder-bar-primary')

            return {
                right: [
                    ...document.querySelectorAll(
                        '.layout-builder-fullscreen-bar :is(a, button)',
                    ),
                ]
                    .filter((control) => control.checkVisibility())
                    .filter(
                        (control) =>
                            control.getBoundingClientRect().left >=
                            group.getBoundingClientRect().left - 1,
                    )
                    .every((control) => group.contains(control)),
                buttons: words(group.querySelectorAll('.fi-btn')),
                groups: [
                    ...group.querySelectorAll('[role=menu] .fi-dropdown-list'),
                ].map((list) => words(list.querySelectorAll('button'))),
            }
        })

        assert.ok(right, `${standing}: something stands beside the button`)
        assert.deepEqual(buttons, main === null ? [''] : [main, ''])
        assert.deepEqual(groups, [
            ...(saving === null ? [] : [saving]),
            [
                'Undo',
                'Redo',
                'See it as on a computer',
                'See it as on a tablet',
                'See it as on a phone',
            ],
            ['Structure', 'Show as rows', 'Theme', 'Pages'],
        ])
    }
})

test('the button and its arrow are one group: one colour and height, no gap, a line that can be seen, and the menu under it', async (t) => {
    for (const dark of [false, true]) {
        const page = await openPage(t, { standing: 'draft', dark })

        // The green of a new site.
        await page.addStyleTag({
            content: `* { transition: none !important } :root { ${Object.entries(
                {
                    300: '94, 234, 212',
                    400: '45, 212, 191',
                    500: '20, 184, 166',
                    600: '13, 148, 136',
                    700: '15, 118, 110',
                },
            )
                .map(([shade, colour]) => `--primary-${shade}: rgb(${colour});`)
                .join(' ')} }`,
        })

        for (const width of [360, 390, 1280]) {
            await page.setViewportSize({ width, height: 860 })
            // Away from the buttons, which have another colour under the mouse.
            await page.mouse.move(2, 850)

            const [save, arrow] = await page
                .locator('.layout-builder-bar-primary .fi-btn')
                .evaluateAll((buttons) => {
                    // Every colour as the screen shows it, so that a mixed one can be compared.
                    const painted = (...layers) => {
                        const context = Object.assign(
                            document.createElement('canvas'),
                            { width: 1, height: 1 },
                        ).getContext('2d')

                        layers.forEach((colour) => {
                            context.fillStyle = colour
                            context.fillRect(0, 0, 1, 1)
                        })

                        const [red, green, blue] = [
                            ...context.getImageData(0, 0, 1, 1).data,
                        ].map((part) =>
                            part / 255 <= 0.04045
                                ? part / 255 / 12.92
                                : ((part / 255 + 0.055) / 1.055) ** 2.4,
                        )

                        return 0.2126 * red + 0.7152 * green + 0.0722 * blue
                    }
                    const contrast = (one, other) =>
                        (Math.max(one, other) + 0.05) /
                        (Math.min(one, other) + 0.05)

                    return buttons.map((button) => {
                        const { left, right, top, height } =
                            button.getBoundingClientRect()
                        const look = getComputedStyle(button)
                        const icon = button.querySelector('.fi-icon')
                        const ground = painted(look.backgroundColor)

                        return {
                            left,
                            right,
                            top,
                            height,
                            colour: look.backgroundColor,
                            words: contrast(painted(look.color), ground),
                            icon:
                                icon &&
                                contrast(
                                    painted(getComputedStyle(icon).color),
                                    ground,
                                ),
                            line: contrast(
                                painted(
                                    look.backgroundColor,
                                    look.borderInlineStartColor,
                                ),
                                ground,
                            ),
                            corners: [
                                look.borderStartStartRadius,
                                look.borderStartEndRadius,
                            ].map((corner) => corner !== '0px'),
                        }
                    })
                })

            assert.equal(arrow.colour, save.colour)
            assert.notEqual(arrow.colour, 'rgba(0, 0, 0, 0)')
            assert.ok(Math.abs(arrow.left - save.right) < 0.5)
            assert.ok(Math.abs(arrow.height - save.height) < 0.5)
            assert.ok(Math.abs(arrow.top - save.top) < 0.5)
            assert.ok(arrow.right - arrow.left >= 40)
            assert.deepEqual(
                [save.corners, arrow.corners],
                [
                    [true, false],
                    [false, true],
                ],
            )
            // The arrow is as dark as the words. A line needs 3:1 to be seen, or as much as the words allow.
            assert.equal(arrow.icon, save.words)
            assert.ok(
                arrow.line >= Math.min(3, save.words * 0.75),
                `${dark ? 'dark' : 'light'}: the line has ${arrow.line.toFixed(2)}:1, the words ${save.words.toFixed(2)}:1`,
            )

            await arrowOf(page).click()
            await menuOf(page).waitFor({ state: 'visible' })
            // It is put in its place a moment after it is shown.
            await page.waitForFunction(
                (right) =>
                    Math.abs(
                        document
                            .querySelector(
                                '.layout-builder-bar-primary [role=menu]',
                            )
                            .getBoundingClientRect().right - right,
                    ) < 1.5,
                arrow.right,
                { timeout: 5000 },
            )

            const menu = await menuOf(page).boundingBox()

            assert.ok(menu.y >= arrow.top + arrow.height)
            assert.ok(menu.x >= 0 && menu.y + menu.height <= 860)
            await page.keyboard.press('Escape')
            await menuOf(page).waitFor({ state: 'hidden' })
        }
    }
})

test('the menu opens by keyboard, closes on Escape, and gets the focus back from the structure panel', async (t) => {
    const page = await openPage(t, { standing: 'reader' })
    // The focus moves a moment after the menu opens or closes.
    const focusIsOn = (name) =>
        page.waitForFunction(
            (action) =>
                document.activeElement.dataset.layoutBuilderAction === action,
            name,
            { timeout: 5000 },
        )

    await arrowOf(page).focus()
    await page.keyboard.press('Enter')
    await menuOf(page).waitFor({ state: 'visible' })
    // Undo comes first in the page, but a computer has it in the bar, so the keyboard passes it by.
    await focusIsOn('menu-redo')

    // Filament is still putting the menu in its place in the instant it gives it the focus; no hand is that quick.
    await page.waitForTimeout(150)
    await page.keyboard.press('Escape')
    await menuOf(page).waitFor({ state: 'hidden' })
    await focusIsOn('menu')

    // Closing Structure leads back to the arrow: its own item is hidden by then.
    await page.keyboard.press('Enter')
    await menuOf(page).waitFor({ state: 'visible' })
    await focusIsOn('menu-redo')

    for (const size of ['desktop', 'tablet', 'mobile']) {
        await page.keyboard.press('ArrowDown')
        await focusIsOn(`preview-${size}`)
    }
    await page.keyboard.press('ArrowDown')
    await focusIsOn('toggle-structure')
    await page.keyboard.press('Enter')
    await menuOf(page).waitFor({ state: 'hidden' })
    await page.waitForFunction(
        () => {
            const { treeOpen, treeReturnFocus } = window.openedEditor

            return (
                treeOpen &&
                treeReturnFocus.dataset.layoutBuilderAction === 'menu'
            )
        },
        null,
        { timeout: 5000 },
    )
})

test('a press shows at once that something happens, moves no button, and counts once until the answer', async (t) => {
    // Bug caught: Save draft was pressed, nothing happened and nothing was said.
    const page = await openPage(t, { standing: 'draft' })

    await page.evaluate(() => {
        window.presses = []
        document
            .querySelectorAll('.layout-builder-bar-primary [wire\\:click]')
            .forEach((button) =>
                button.addEventListener('click', () =>
                    window.presses.push(button.textContent.trim()),
                ),
            )
    })

    for (const width of [360, 1115]) {
        const boxes = async () =>
            (await controlsAt(page, width)).map(({ name, left, top }) => [
                name,
                left,
                top,
            ])
        const button = page.getByRole('button', {
            name: 'Publish',
            exact: true,
        })
        const still = await boxes()

        // The menu closes on the press, so the main button shows it.
        await arrowOf(page).click()
        await page
            .getByRole('menuitem', { name: 'Save draft', exact: true })
            .click()
        await menuOf(page).waitFor({ state: 'hidden' })
        assert.equal(await button.getAttribute('aria-busy'), 'true')
        assert.notEqual(
            await button.evaluate(
                (pressed) =>
                    getComputedStyle(pressed, '::before').animationName,
            ),
            'none',
        )
        assert.deepEqual(await boxes(), still)

        await button.click({ force: true })
        await button.click({ force: true })
        assert.deepEqual(await page.evaluate(() => window.presses), [
            'Save draft',
        ])

        await page.evaluate(() => {
            window.openedEditor.endSavePress()
            window.presses = []
        })
        assert.equal(await button.getAttribute('aria-busy'), null)
    }
})

test('a press during a save is done after it, unless the answer was a question', async (t) => {
    // Bug caught: somebody saved, typed on and pressed again before the answer. The words after the first press were not saved.
    const page = await openPage(t, { standing: 'draft' })

    await page.evaluate(() => {
        window.presses = []
        document
            .querySelectorAll('.layout-builder-bar-primary [wire\\:click]')
            .forEach((button) =>
                button.addEventListener('click', () =>
                    window.presses.push(button.textContent.trim()),
                ),
            )
        window.openedEditor.uploadsInInspector = () => false
        window.openedEditor.editorWire = () => ({
            savePageByShortcut: () => window.presses.push('keyboard'),
        })
    })

    const publish = page.getByRole('button', { name: 'Publish', exact: true })
    const answer = () =>
        page.evaluate(() => window.openedEditor.endSavePress(true))
    const keyboard = () =>
        page.evaluate(() => window.openedEditor.saveFromKeyboard())
    const presses = () => page.evaluate(() => window.presses)

    await keyboard()
    await keyboard()
    assert.deepEqual(await presses(), ['keyboard'])
    await answer()
    assert.deepEqual(await presses(), ['keyboard', 'keyboard'])
    await publish.click()
    await answer()
    assert.deepEqual(await presses(), ['keyboard', 'keyboard', 'Publish'])
    await answer()
    assert.equal((await presses()).length, 3)

    // The question is on the screen now, and has to be answered first.
    await keyboard()
    await keyboard()
    await page.evaluate(() => {
        document.body.insertAdjacentHTML(
            'beforeend',
            '<div class="fi-modal-open"></div>',
        )
    })
    await answer()
    assert.equal((await presses()).length, 4)
})

test('while somebody else holds the page, what changes it is off and what only looks stays', async (t) => {
    const page = await openPage(t)
    const inert = () =>
        page
            .locator('.layout-builder-fullscreen-bar :is(a, button)')
            .evaluateAll((controls) =>
                controls
                    .filter((control) => control.closest('[inert]'))
                    .map(
                        (control) =>
                            control.getAttribute('aria-label') ??
                            control.textContent.trim(),
                    ),
            )
    const hold = (held) =>
        page.evaluate(
            (on) =>
                document
                    .querySelector('[data-layout-builder-lock-scope]')
                    .toggleAttribute('data-capell-content-lock-read-only', on),
            held,
        )

    assert.deepEqual(await inert(), [])
    await hold(true)
    await page.waitForTimeout(20)

    // Undo stands in the bar and, for a phone, in the menu.
    const off = ['Undo', 'Undo', 'Redo', 'Theme']

    assert.deepEqual(await inert(), off)

    // Livewire takes off what its own HTML does not have.
    await page.evaluate(() =>
        document
            .querySelectorAll('.layout-builder-fullscreen-bar [inert]')
            .forEach((element) => element.removeAttribute('inert')),
    )
    await page.waitForTimeout(20)
    assert.deepEqual(await inert(), off)

    await hold(false)
    await page.waitForTimeout(20)
    assert.deepEqual(await inert(), [])
})
