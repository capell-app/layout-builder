import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { after, before, test } from 'node:test'
import { chromium } from 'playwright'

const read = (path) =>
    readFileSync(new URL(`../../../../${path}`, import.meta.url), 'utf8')
const view = (name) =>
    read(
        `packages/layout-builder/resources/views/livewire/filament/layout-builder/${name}.blade.php`,
    ).replace(/\{\{--[\s\S]*?--\}\}/g, '')
const script = (name) => view(`visual-editor/scripts/${name}`)

let browser
before(async () => {
    browser = await chromium.launch({ channel: process.env.PLAYWRIGHT_CHANNEL })
})
after(async () => {
    await browser?.close()
})

// The panel's own save button, as inspector-save.blade.php binds it, and one box that holds a stored picture. The box
// answers as Filament's does: the stored file leaves the form when another is chosen, and only the form hears of an upload.
const openPanel = async (t, { hasOwnClock = false } = {}) => {
    const page = await browser.newPage()
    t.after(() => page.close())

    if (hasOwnClock) await page.clock.install()

    const button = view('visual-editor/inspector-save').match(
        /<x-filament::button([\s\S]*?)>\n/,
    )[1]

    await page.setContent(`<!doctype html><div x-data="editor">
        <aside data-layout-builder-surface="inspector">
            <form id="layout-builder-inspector-fields" x-on:submit.prevent="saveInspectorPanel()">
                <div x-data="box"><div class="filepond--root"><input type="file"></div></div>
            </form>
            <p x-show="inspectorUploadFailed" id="failed">Failed</p>
            <button id="save" type="button" ${button.match(/x-bind:disabled="[^"]*"/)?.[0] ?? ''} x-on:click="saveInspectorPanel()">Save</button>
        </aside>
    </div>`)
    await page.addScriptTag({
        content: read('vendor/livewire/livewire/dist/livewire.js'),
    })
    await page.evaluate(
        (body) => {
            const stored = { one: 'stored.jpg' }

            window.saves = []
            window.wire = {
                $id: 'builder',
                inspectorWidgetId: 7,
                inspectorAssetIndex: null,
                inspectorWidgetRevision: 1,
                inspectorWordsRevision: 1,
                inspectorWordsData: null,
                inspectorWidgetData: { picture: stored },
                saveInspector: () =>
                    window.saves.push(
                        Object.values(window.wire.inspectorWidgetData.picture),
                    ),
            }
            window.box = () => ({
                pond: {
                    heard: {},
                    status: 2,
                    getFiles() {
                        return [this]
                    },
                    on(name, answer) {
                        ;(this.heard[name] ??= []).push(answer)
                    },
                    tell(name) {
                        this.heard[name]?.forEach((answer) => answer())
                    },
                },
                get state() {
                    return window.wire.inspectorWidgetData.picture
                },
                set state(value) {
                    window.wire.inspectorWidgetData.picture = value
                },
                init() {
                    const form = this.$el.closest('form')
                    const tellForm = (name) =>
                        form.dispatchEvent(new CustomEvent(name))

                    window.upload = {
                        choose: () => {
                            this.$el
                                .querySelector('input')
                                .dispatchEvent(new Event('change'))
                            this.state = {}
                        },
                        start: () => {
                            this.pond.status = 3
                            this.pond.tell('processfilestart')
                            tellForm('form-processing-started')
                        },
                        finish: () => {
                            this.pond.status = 5
                            this.state = { ...this.state, two: 'new.jpg' }
                            tellForm('form-processing-finished')
                        },
                        fail: () => {
                            this.pond.status = 6
                            this.pond.tell('error')
                            tellForm('form-processing-finished')
                        },
                        refuse: () => this.pond.tell('error'),
                        stop: () => {
                            this.pond.status = 2
                            this.pond.tell('processfileabort')
                            tellForm('form-processing-finished')
                        },
                        // The admin stops an upload that has made no progress for a minute, and tells its form.
                        giveUp: () => {
                            this.pond.status = 2
                            this.pond.tell('processfileabort')
                            form.dispatchEvent(
                                new CustomEvent('capell-upload-given-up', {
                                    bubbles: true,
                                }),
                            )
                        },
                        // A paste reaches the box without a change or a drop.
                        paste: () => {
                            const paste = new Event('paste', { bubbles: true })

                            paste.clipboardData = {
                                files: [new File(['x'], 'new.jpg')],
                            }
                            document.body.dispatchEvent(paste)
                            this.state = {}
                        },
                        // The stored file is still in the form: the request that takes it out has no answer yet.
                        chooseSlowly: () => {
                            const answers = []

                            this.$el
                                .querySelector('input')
                                .dispatchEvent(new Event('change'))
                            window.Livewire.trigger('commit', {
                                component: { id: window.wire.$id },
                                commit: {},
                                respond: () => {},
                                succeed: (answer) => answers.push(answer),
                                fail: () => {},
                            })
                            // The admin's own script knows that request, and ends it when it is told that the file stays.
                            document.addEventListener(
                                'capell-keep-stored-files',
                                ({ detail }) => {
                                    if ('one' in detail.files)
                                        window.upload.answer = () => {}
                                },
                            )
                            window.upload.answer = () => {
                                this.state = {}
                                answers.forEach((answer) =>
                                    answer({ snapshot: {}, effects: {} }),
                                )
                            }
                        },
                    }
                },
            })
            window.editor = () => ({
                ...new Function(`return {${body}}`)(),
                editorRoot: null,
                editorWire: () => window.wire,
                init() {
                    this.editorRoot = this.$el
                    window.panel = this
                    this.rememberInspectorText()
                    this.followInspectorUploads?.()
                },
            })
            window.Alpine.start()
        },
        script('inspector') + script('uploads'),
    )

    return page
}
const upload = (page, step) =>
    page.evaluate(async (name) => {
        window.upload[name]()
        await new Promise((resolve) => setTimeout(resolve, 80))
    }, step)
const saves = (page) => page.evaluate(() => window.saves)
const unsaved = (page) =>
    page.evaluate(() => window.panel.hasUnsavedInspectorText())

test('Save waits for a picture that is still uploading, and then saves it', async (t) => {
    // Bug caught: Save said that the widget was updated while the photo was under way, and the photo was gone.
    const page = await openPanel(t)

    await upload(page, 'choose')
    await upload(page, 'start')
    assert.equal(await page.locator('#save').isDisabled(), true)
    assert.equal(await unsaved(page), true)

    // Enter in a field sends the form without the button.
    await page.evaluate(() =>
        document.querySelector('form').dispatchEvent(new Event('submit')),
    )
    assert.deepEqual(await saves(page), [])

    await upload(page, 'finish')
    await page.locator('#save').click()
    assert.deepEqual(await saves(page), [['new.jpg']])
    assert.equal(await page.locator('#failed').isVisible(), false)
})

for (const [title, steps] of Object.entries({
    'does not arrive': ['choose', 'start', 'fail'],
    'is refused for its kind or size': ['choose', 'refuse'],
    // Bug caught: a pasted file was not followed, so the stored photo was not put back.
    'is pasted and does not arrive': ['paste', 'start', 'fail'],
})) {
    test(`a new picture that ${title} is said, and the stored one stays`, async (t) => {
        // Bug caught: the stored photo had left the form already, so the next save removed it from the page.
        const page = await openPanel(t)

        for (const step of steps) await upload(page, step)

        assert.equal(await page.locator('#failed').isVisible(), true)
        await page.locator('#save').click()
        assert.deepEqual(await saves(page), [['stored.jpg']])
        // Bug caught: the notice stayed after the save, which draws the form again without that file.
        await page
            .locator('#failed')
            .waitFor({ state: 'hidden', timeout: 2000 })
    })
}

for (const [title, step, isMentioned] of [
    ['is stopped half-way', 'stop', false],
    ['is given up by the admin', 'giveUp', true],
]) {
    test(`a new picture that ${title} leaves the stored one, and Save works again`, async (t) => {
        // Bug caught: the stored photo had left the form, so the next save removed it without a word.
        const page = await openPanel(t)

        for (const name of ['choose', 'start', step]) await upload(page, name)

        assert.equal(await page.locator('#failed').isVisible(), isMentioned)
        assert.equal(await page.locator('#save').isDisabled(), false)
        await page.locator('#save').click()
        assert.deepEqual(await saves(page), [['stored.jpg']])
    })
}

test('the stored picture is put back when the request that took it out is answered late', async (t) => {
    // Bug caught: Save was free again after two seconds, the answer came later and emptied the form, and the save
    // removed the photo while the notice said that nothing else was lost.
    const page = await openPanel(t)

    await upload(page, 'chooseSlowly')
    await upload(page, 'refuse')
    await page.waitForTimeout(2300)
    assert.equal(await page.locator('#save').isDisabled(), true)

    await upload(page, 'answer')
    await page.waitForTimeout(400)
    assert.equal(await page.locator('#save').isDisabled(), false)
    await page.locator('#save').click()
    assert.deepEqual(await saves(page), [['stored.jpg']])
})

test('the stored picture stays when the request that takes it out has no answer after half a minute', async (t) => {
    // Bug caught: Save was free again after half a minute, and the late answer took the photo out just before the save.
    const page = await openPanel(t, { hasOwnClock: true })
    const step = (name) => page.evaluate((one) => window.upload[one](), name)

    await step('chooseSlowly')
    await step('refuse')
    await page.clock.runFor(29000)
    assert.equal(await page.locator('#save').isDisabled(), true)

    await page.clock.runFor(2000)
    assert.equal(await page.locator('#save').isDisabled(), false)
    await step('answer')
    await page.evaluate(() => window.panel.saveInspectorPanel())
    assert.deepEqual(await saves(page), [['stored.jpg']])
})

test('another picture chosen while the stored one is on its way out takes its place', async (t) => {
    // Bug caught: the stored photo was put back beside the new one, and the save kept the old one.
    const page = await openPanel(t)

    for (const step of ['chooseSlowly', 'refuse', 'start', 'answer', 'finish'])
        await upload(page, step)

    assert.equal(await page.locator('#save').isDisabled(), false)
    await page.locator('#save').click()
    assert.deepEqual(await saves(page), [['new.jpg']])
})

test('a second picture chosen while the first is still uploading does not forget the stored one', async (t) => {
    // Bug caught: the first upload had taken the stored photo out of the form, so the second choice remembered an empty
    // form. When the second file was refused, nothing was put back and the save removed the photo from the page.
    const page = await openPanel(t)

    for (const step of ['choose', 'start', 'choose', 'stop', 'refuse'])
        await upload(page, step)

    assert.equal(await page.locator('#failed').isVisible(), true)
    // Save is free again once the editor has been quiet for a moment.
    await page.locator('#save').click()
    assert.deepEqual(await saves(page), [['stored.jpg']])
})

test('the notice of a file that failed goes with its widget', async (t) => {
    // Bug caught: the notice came back each time that widget was opened again, until the page was loaded anew.
    const page = await openPanel(t)

    for (const step of ['choose', 'refuse']) await upload(page, step)
    assert.equal(await page.locator('#failed').isVisible(), true)

    await page.evaluate(() => {
        window.wire.inspectorWidgetId = 8
        window.panel.readInspectorUploads()
        window.wire.inspectorWidgetId = 7
        window.panel.readInspectorUploads()
    })
    assert.equal(await page.locator('#failed').isVisible(), false)
})

test('a picture that is tried again takes the place of the one that was put back', async (t) => {
    const page = await openPanel(t)

    for (const step of ['choose', 'start', 'fail', 'start', 'finish'])
        await upload(page, step)

    assert.equal(await page.locator('#failed').isVisible(), false)
    await page.locator('#save').click()
    assert.deepEqual(await saves(page), [['new.jpg']])
})

test('two uploads at once both have to end, and a person can let them go', async (t) => {
    const page = await openPanel(t)

    await upload(page, 'start')
    await upload(page, 'start')
    await upload(page, 'finish')
    assert.equal(await page.locator('#save').isDisabled(), true)

    await page.evaluate(() => {
        window.confirm = () => true
        window.panel.actionLabels = { unsavedInspectorWarning: 'Discard?' }
        window.panel.mayLeaveInspectorText()
    })
    assert.equal(await unsaved(page), false)
    assert.equal(await page.locator('#save').isDisabled(), false)
})
