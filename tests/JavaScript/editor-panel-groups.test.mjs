import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { after, before, test } from 'node:test'
import { fileURLToPath } from 'node:url'
import { chromium } from 'playwright'

const repository = fileURLToPath(new URL('../../../../', import.meta.url))
const read = (path) => readFileSync(repository + path, 'utf8')
const views = 'packages/layout-builder/resources/views/'
const withoutNotes = (view) => view.replace(/\{\{--[\s\S]*?--\}\}/g, '')

// The group as the panel prints it, for one person, with the server's words filled in.
const frame = withoutNotes(
    read(views + 'filament/components/inspector-group-frame.blade.php'),
)
const group = (name, fields, person = 7) =>
    frame
        .slice(frame.indexOf('<section'))
        .replaceAll(
            '{{ Js::from($rememberAs) }}',
            `'capell-layout-builder:group:${person}:${name}'`,
        )
        .replace(/\{\{ \(\$attributes[\s\S]*?\}\}/, '')
        .replace(/@if \(\$value[\s\S]*?@endif/, '')
        .replace(/@svg\(.*\)/, '')
        .replace('{{ $name }}', name)
        .replace(/@foreach[\s\S]*?@endforeach/, fields)

const picture = withoutNotes(
    read(views + 'filament/components/widget-picture.blade.php'),
)
const replaceButton = picture
    .slice(picture.indexOf('<button'), picture.indexOf('</button>') + 9)
    .replace(/\{\{.*?\}\}/, 'Replace')

const scripts = `return {${withoutNotes(read(views + 'livewire/filament/layout-builder/visual-editor/scripts/inspector.blade.php'))}}`
const page = (person) => `<!doctype html><body>
    <div id="editor"><div data-layout-builder-surface="inspector"><form data-layout-builder-surface="inspector-fields">
        <input type="text" id="heading" value="Bread from Leeds">
        <div x-data="{ replacing: false }"><img src="http://editor.test/bread.jpg" alt="">${replaceButton}<div x-show="replacing">Upload</div></div>
        ${group('Reviews', '<input type="tel" id="phone" value="0113 496 0000"><input type="text" id="same" value="Bread">', person)}
        ${group('Look', '<div class="row"><input type="text" id="kicker" value="Since 1901"></div>', person)}
    </form></div></div></body>`

let browser
before(async () => {
    browser = await chromium.launch({ channel: process.env.PLAYWRIGHT_CHANNEL })
})
after(async () => {
    await browser?.close()
})

async function open(context, person = 7) {
    const tab = await context.newPage()
    await tab.route('http://editor.test/**', (route) =>
        route.request().url().endsWith('/')
            ? route.fulfill({ contentType: 'text/html', body: page(person) })
            : route.fulfill({ status: 404 }),
    )
    await tab.goto('http://editor.test/')
    await tab.addScriptTag({
        content: read('vendor/livewire/livewire/dist/livewire.js'),
    })
    await tab.evaluate((body) => {
        window.Alpine.start()
        const root = document.querySelector('#editor')
        window.clickOnPage = (wanted) => {
            root.clbInspectorWanted = wanted
            new Function(body)().focusInspectorField(root)
        }
    }, scripts)

    return tab
}

const openGroups = (tab) =>
    tab
        .locator(
            'button[aria-expanded="true"].layout-builder-inspector-group-button',
        )
        .allInnerTexts()
const focused = (tab, id) =>
    tab.waitForFunction((wanted) => document.activeElement?.id === wanted, id)

test('a group is closed at first, and stays as this person left it, not as another did', async () => {
    const context = await browser.newContext()
    const first = await open(context)

    assert.deepEqual(await openGroups(first), [])
    await first.getByRole('button', { name: 'Look' }).click()
    assert.deepEqual(await openGroups(first), ['Look'])

    assert.deepEqual(await openGroups(await open(context)), ['Look'])
    assert.deepEqual(
        await openGroups(await open(context, 8)),
        [],
        'What one person opened is open for another on the same computer',
    )

    await first.getByRole('button', { name: 'Look' }).click()
    assert.deepEqual(await openGroups(await open(context)), [])
    await context.close()
})

test('a field with an error opens its group, for this once', async () => {
    const context = await browser.newContext()
    const tab = await open(context)

    // Filament calls "expand" on everything around a field that was refused.
    await tab.evaluate(() => {
        for (
            let part = document.querySelector('#kicker');
            part;
            part = part.parentElement
        )
            part.dispatchEvent(new CustomEvent('expand'))
    })
    await tab.locator('#kicker').waitFor({ state: 'visible' })

    assert.deepEqual(await openGroups(tab), ['Look'])
    assert.deepEqual(await openGroups(await open(context)), [])
    await context.close()
})

test('a click on words in a closed group opens it and puts the cursor there', async () => {
    const context = await browser.newContext()
    const tab = await open(context)

    await tab.evaluate(() => window.clickOnPage('Since 1901'))
    await focused(tab, 'kicker')
    assert.deepEqual(await openGroups(tab), ['Look'])

    // A telephone number has a field of its own kind.
    await tab.evaluate(() => window.clickOnPage('0113 496 0000'))
    await focused(tab, 'phone')
    await context.close()
})

test('words that are in sight go before the same words in a closed group', async () => {
    const context = await browser.newContext()
    const tab = await open(context)

    await tab.evaluate(() => window.clickOnPage('Bread from Leeds'))
    await focused(tab, 'heading')
    assert.deepEqual(await openGroups(tab), [])

    await tab.evaluate(() => window.clickOnPage('*'))
    await focused(tab, 'heading')
    await context.close()
})

test('a click on the picture goes to the button that replaces it', async () => {
    const context = await browser.newContext()
    const tab = await open(context)

    await tab.evaluate(() =>
        window.clickOnPage('*picture http://editor.test/bread.jpg'),
    )
    await tab.waitForFunction(
        () =>
            document.activeElement?.dataset.layoutBuilderAction ===
            'replace-picture',
    )
    await tab.keyboard.press('Enter')
    await tab.getByText('Upload').waitFor({ state: 'visible' })
    await context.close()
})
