import assert from 'node:assert/strict'
import { execFileSync } from 'node:child_process'
import { mkdirSync, readFileSync } from 'node:fs'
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
                    assistant: true,
                    ...options,
                }),
                encoding: 'utf8',
            },
        ),
    )

let browser
before(async () => {
    browser = await chromium.launch({ channel: process.env.PLAYWRIGHT_CHANNEL })
})
after(async () => {
    await browser?.close()
})

/** The full-screen editor with its bar and the panel. `window.server` stands in for Livewire. */
const openEditor = async (
    t,
    { width = 1280, dark = false, ...options } = {},
) => {
    const context = await browser.newContext({
        viewport: { width, height: 800 },
    })
    t.after(() => context.close())

    const page = await context.newPage()
    const { page: bar, assistant } = render(options)

    await page.setContent(`<!doctype html>
        <html class="${dark ? 'dark' : ''}"><head><style>${styles}
            :root { --primary-600: #b45309; --gray-100: #f3f4f6; --gray-400: #9ca3af; --gray-600: #4b5563; --gray-700: #374151; --gray-950: #030712; }
            body { margin: 0; font-family: Arial, sans-serif; } .h-4 { height: 1rem; } .w-4 { width: 1rem; }
            .sr-only { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); }
            [x-cloak] { display: none !important; }
            /* The bar's menu is closed until it is pressed. Here nothing closes it. */
            .fi-dropdown-panel { display: none; }
        </style></head><body>${bar}</body></html>`)
    await page.addScriptTag({
        content: read('vendor/livewire/livewire/dist/livewire.js'),
    })
    await page.addScriptTag({ content: script('assistant') })
    await page.evaluate(
        ({ members, assistant }) => {
            const builder = document.querySelector(
                '.layout-builder-fullscreen-body',
            )

            builder.innerHTML = `<div data-layout-builder-lock-scope><div x-data="editor">
                <section class="layout-builder-visual-editor" data-tree-collapsed="true" data-theme-open="false"
                    x-effect="selectedNode && $dispatch('capell-assistant-hide')"
                    x-bind:data-inspector-open="selectedNode ? 'true' : 'false'">${builder.innerHTML}
                    <div class="layout-builder-visual-grid"><main class="layout-builder-visual-canvas">The page</main>${assistant}</div>
                </section></div></div>`
            window.calls = []
            window.server = { answers: [] }
            window.Alpine.magic('wire', () => ({
                async $call(name, ...given) {
                    window.calls.push([name, ...given])

                    if (name === 'askAssistant')
                        return window.server.ask ?? { id: 41 }
                    if (name === 'readAssistantAnswer')
                        return (
                            window.server.answers.shift() ?? { waiting: true }
                        )
                    if (name === 'changeWordsInDraft')
                        return (
                            window.server.change ?? {
                                done: Object.fromEntries(
                                    given[0].map(({ mark, text }) => [
                                        mark,
                                        text,
                                    ]),
                                ),
                            }
                        )
                },
            }))
            window.editor = () => ({
                ...new Function(`return {${members}}`)(),
                activeBreakpoint: 'desktop',
                canvasView: 'preview',
                compactPanels: true,
                treeOpen: false,
                treeCollapsed: true,
                actionLoading: false,
                selectedNode: null,
                editorRoot: null,
                askBeforeHistoryStep() {},
                mayLeaveInspectorText: () => true,
                markSelectedPreviewNode() {},
                markSelectedTreeNode() {},
                init() {
                    this.editorRoot = this.$el
                    window.openedEditor = this
                },
            })

            const original = window.capellEditorAssistant

            // The same component, with less waiting.
            window.capellEditorAssistant = (words) => ({
                ...original(words),
                pollAfter: 20,
                slowAfter: 300,
            })
            window.Alpine.start()
        },
        { members: script('top-bar') + script('tree'), assistant },
    )
    await page.waitForTimeout(50)

    return page
}

const panel = (page) => page.locator('.layout-builder-assistant')
const toggle = (page) =>
    page.locator('[data-layout-builder-action="assistant"]')
const act = (page, name) =>
    page.locator(`[data-layout-builder-action="${name}"]`)
const calls = (page, name) =>
    page.evaluate(
        (name) => window.calls.filter(([called]) => called === name),
        name,
    )
const answerWith = (page, ...answers) =>
    page.evaluate((answers) => {
        window.server.answers = answers
    }, answers)

const answer = {
    answer: 'The page does not say when you open.\nAdd your opening hours.',
    suggestions: [
        {
            label: 'Opening hours',
            text: 'Saturday, 9 until 12 <img src=x onerror="window.broken = true">',
        },
        { label: 'Headline', text: 'Handmade kitchens, made in Alderbrook' },
    ],
}

test('a question gets its answer as plain words, and the next one takes the conversation along', async (t) => {
    const page = await openEditor(t)

    await answerWith(page, { waiting: true }, answer)
    await toggle(page).click()
    await panel(page).locator('textarea').fill('What is missing?')
    await page.keyboard.press('Enter')
    await panel(page).getByText('Add your opening hours.').waitFor()

    assert.match(await panel(page).textContent(), /<img src=x onerror=/)
    assert.equal(await page.evaluate(() => window.broken), undefined)

    await answerWith(page, { answer: 'Kitchens, made here' })
    await panel(page).locator('textarea').fill('Shorter?')
    await act(page, 'assistant-send').click()
    await panel(page).getByText('Kitchens, made here').waitFor()

    const [, second] = await calls(page, 'askAssistant')

    assert.equal(second[1], 'Shorter?')
    assert.equal(second[2].length, 1)
    assert.equal(second[2][0].question, 'What is missing?')
    assert.match(second[2][0].answer, /Headline: Handmade kitchens/)
})

test('an answer that comes after Stop is not shown', async (t) => {
    const page = await openEditor(t)

    await toggle(page).click()
    await panel(page).locator('textarea').fill('Why?')
    await page.keyboard.press('Enter')
    await page.waitForFunction(() =>
        window.calls.some(([name]) => name === 'readAssistantAnswer'),
    )
    await act(page, 'assistant-stop').click()
    await answerWith(page, answer)
    await page.waitForTimeout(100)

    assert.deepEqual(await calls(page, 'stopAssistant'), [
        ['stopAssistant', 41],
    ])
    assert.doesNotMatch(await panel(page).textContent(), /opening hours\./)
    assert.match(await panel(page).textContent(), /may still cost money/)
    assert.ok(await act(page, 'assistant-send').isVisible())
})

test('an answer for a closed panel puts a dot on the button, and choosing a widget closes the panel', async (t) => {
    const page = await openEditor(t)
    const dot = page.locator('.layout-builder-assistant-dot')

    await toggle(page).click()
    await panel(page).locator('textarea').fill('Why?')
    await page.keyboard.press('Enter')
    await page.evaluate(() => {
        window.openedEditor.selectedNode = 'widget-1'
    })
    await panel(page).waitFor({ state: 'hidden' })
    assert.equal(await toggle(page).getAttribute('aria-expanded'), 'false')
    assert.equal(await dot.isVisible(), false)

    await answerWith(page, answer)
    await dot.waitFor({ state: 'visible' })

    await toggle(page).click()
    await panel(page).getByText('Add your opening hours.').waitFor()
    assert.equal(await dot.isVisible(), false)
    assert.equal(
        await page.evaluate(() => window.openedEditor.selectedNode),
        null,
    )
})

test('a slow answer says that the work can go on, and a failure keeps the message', async (t) => {
    const page = await openEditor(t)

    await toggle(page).click()
    await panel(page).locator('textarea').fill('Why?')
    await page.keyboard.press('Enter')
    await panel(page)
        .getByText('Still working. You can keep editing.')
        .waitFor()
    await answerWith(page, { problem: 'No answer came. Nothing was changed.' })
    await panel(page).getByText('No answer came.').waitFor()
    await answerWith(page, answer)
    await act(page, 'assistant-try-again').click()
    await panel(page).getByText('Add your opening hours.').waitFor()

    assert.equal((await calls(page, 'askAssistant'))[1][1], 'Why?')
})

test('Escape closes the panel and gives the focus back to its button', async (t) => {
    const page = await openEditor(t)

    await toggle(page).click()
    await page.waitForFunction(() =>
        document.activeElement.closest('.layout-builder-assistant'),
    )
    await page.keyboard.press('Escape')
    await panel(page).waitFor({ state: 'hidden' })

    assert.equal(
        await page.evaluate(
            () => document.activeElement.dataset.layoutBuilderAction,
        ),
        'assistant',
    )
})

const proposal = {
    answer: 'Two shorter ones.',
    suggestions: [],
    changes: [
        {
            mark: 't1.title',
            label: 'Top of the page: Heading',
            old: 'Handmade kitchens for every home',
            text: 'Handmade kitchens <img src=x onerror="window.broken = true">',
        },
        {
            mark: 't2.title',
            label: 'Reviews: Heading',
            old: 'What the people who bought a kitchen say',
            text: 'What people say',
        },
    ],
}

const openWithChanges = async (t, options) => {
    const page = await openEditor(t, options)

    await answerWith(page, proposal)
    await toggle(page).click()
    await panel(page).locator('textarea').fill('Shorter headings, please')
    await page.keyboard.press('Enter')
    await panel(page).getByText('Suggested changes').waitFor()

    return page
}

test('Keep sends the new words, Undo the old ones, and an answer alone sends nothing', async (t) => {
    const page = await openWithChanges(t)

    assert.equal((await calls(page, 'changeWordsInDraft')).length, 0)
    assert.equal(await page.evaluate(() => window.broken), undefined)

    await act(page, 'assistant-keep').first().click()
    await panel(page).getByText('Kept', { exact: true }).first().waitFor()
    await act(page, 'assistant-undo').first().click()
    await act(page, 'assistant-keep').first().waitFor()

    const { old, text } = proposal.changes[0]

    assert.deepEqual(await calls(page, 'changeWordsInDraft'), [
        ['changeWordsInDraft', [{ mark: 't1.title', old, text }]],
        ['changeWordsInDraft', [{ mark: 't1.title', old: text, text: old }]],
    ])
})

test('Keep all and Undo all take every change, and Discard leaves one out', async (t) => {
    const page = await openWithChanges(t)

    await act(page, 'assistant-keep-all').click()
    await act(page, 'assistant-undo-all').click()
    await act(page, 'assistant-keep-all').waitFor()
    await act(page, 'assistant-discard').first().click()
    await panel(page).getByText('Not used').first().waitFor()
    assert.equal(await act(page, 'assistant-keep-all').isVisible(), false)

    const sent = await calls(page, 'changeWordsInDraft')

    assert.deepEqual(
        sent.map(([, changes]) => changes.length),
        [2, 2],
    )
})

test('the keyboard stays with a change after Keep, Undo and Discard', async (t) => {
    // Bug caught: the pressed button went away, and the focus went to the top of the page.
    const page = await openWithChanges(t)
    const hasFocus = (name) =>
        page.waitForFunction(
            (name) =>
                document.activeElement?.dataset.layoutBuilderAction === name,
            name,
            { timeout: 2000 },
        )

    await act(page, 'assistant-keep').first().focus()
    await page.keyboard.press('Enter')
    await hasFocus('assistant-undo')
    await page.keyboard.press('Enter')
    await hasFocus('assistant-keep')
    await page.keyboard.press('Tab')
    await page.keyboard.press('Enter')
    await page.waitForFunction(
        () =>
            document.activeElement?.className ===
            'layout-builder-assistant-talk',
        null,
        { timeout: 2000 },
    )
    assert.equal(
        await page.getByRole('group', { name: 'Reviews: Heading' }).count(),
        1,
    )
})

test('a change that could not be made says why and can be tried again', async (t) => {
    const page = await openWithChanges(t)

    await page.evaluate(() => {
        window.server.change = { done: [], problem: 'Ada saved a draft.' }
    })
    await act(page, 'assistant-keep').first().click()
    await panel(page).getByText('Ada saved a draft.').waitFor()

    assert.ok(await act(page, 'assistant-keep').first().isVisible())
    assert.equal(
        await panel(page).getByText('Kept', { exact: true }).count(),
        2,
    )
    assert.equal(
        await panel(page)
            .getByText('Kept', { exact: true })
            .first()
            .isVisible(),
        false,
    )
})

test('the panel stays open when the editor starts again after a change', async (t) => {
    // Bug caught: the selection the server remembers came back with the change, and its panel took this one's place.
    const page = await openWithChanges(t)
    const startAgain = () =>
        page.evaluate(() => {
            window.openedEditor.selectedNode = 'main'
            window.openedEditor.leaveRoomForOtherPanels()

            return window.openedEditor.selectedNode
        })

    assert.equal(await startAgain(), null)
    await act(page, 'close-assistant').click()
    await panel(page).waitFor({ state: 'hidden' })
    assert.equal(await startAgain(), 'main')
})

test('the changes fit on a phone', async (t) => {
    const page = await openWithChanges(t, { width: 360 })

    assert.equal(
        await panel(page).evaluate(
            (element) =>
                element.scrollWidth <= element.clientWidth &&
                [...element.querySelectorAll('button')]
                    .filter((button) => button.offsetParent)
                    .every(
                        (button) =>
                            button.getBoundingClientRect().right <=
                            window.innerWidth,
                    ),
        ),
        true,
    )
})

test('a site without an AI service has no assistant in the bar', () => {
    const { page, assistant } = render({ assistant: false })

    assert.equal(assistant, null)
    assert.doesNotMatch(page, /assistant/i)
})

for (const [width, dark, locale] of [
    [1280, false, 'en'],
    [1280, true, 'de'],
    [360, false, 'de'],
    [360, true, 'en'],
]) {
    test(`everything in the panel is in reach: ${width}, ${dark ? 'dark' : 'light'}, ${locale}`, async (t) => {
        const page = await openEditor(t, { width, dark, locale })

        await answerWith(page, answer)
        await toggle(page).click()

        const shots = process.env.ASSISTANT_SHOTS
        const shoot = async (name) => {
            if (!shots) return

            mkdirSync(shots, { recursive: true })
            await page.screenshot({
                path: `${shots}/${name}-${width}-${dark ? 'dark' : 'light'}-${locale}.png`,
            })
        }

        await shoot('empty')
        await panel(page).locator('textarea').fill('What is missing?')
        await page.keyboard.press('Enter')
        await panel(page).getByText('Add your opening hours.').waitFor()
        await page.waitForTimeout(50)
        await shoot('answer')

        const outside = await page.evaluate(() => {
            const root = document.querySelector('.layout-builder-assistant')
            const box = root.getBoundingClientRect()
            const bar = document
                .querySelector('.layout-builder-fullscreen-bar')
                .getBoundingClientRect()
            const wrong = []

            if (
                box.left < 0 ||
                box.right > window.innerWidth + 0.5 ||
                box.bottom > window.innerHeight + 0.5 ||
                box.top < bar.bottom - 1
            )
                wrong.push('the panel')

            for (const element of root.querySelectorAll(
                'button, textarea, h3, p',
            )) {
                if (!element.checkVisibility()) continue

                const { left, right } = element.getBoundingClientRect()

                if (
                    left < box.left ||
                    right > box.right + 0.5 ||
                    element.scrollWidth > element.clientWidth + 1
                )
                    wrong.push(element.textContent.trim() || element.tagName)
            }

            const form = root.querySelector('form').getBoundingClientRect()

            if (form.bottom > window.innerHeight + 0.5)
                wrong.push('the message field')

            return wrong
        })

        assert.deepEqual(outside, [])
    })
}
