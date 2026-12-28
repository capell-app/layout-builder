import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { after, before, test } from 'node:test'
import { fileURLToPath } from 'node:url'
import { chromium } from 'playwright'

const repository = fileURLToPath(new URL('../../../../', import.meta.url))
const read = (path) => readFileSync(repository + path, 'utf8')
const styles =
    read('vendor/filament/filament/dist/theme.css') +
    read(
        'packages/layout-builder/resources/css/layout-builder/admin/capell-layout-filament.css',
    )

// Filament's own markup, as the panel prints it: LayoutBuilderInspectorGroupsTest keeps the classes in step.
const icon =
    '<svg class="fi-icon fi-size-sm" viewBox="0 0 20 20" width="20" height="20"></svg>'
const field = (label, control = '<input class="fi-input" value="Words">') =>
    `<div class="fi-grid-col"><div class="fi-sc-component"><div class="fi-fo-field"><div class="fi-fo-field-label-col"><div class="fi-fo-field-label-ctn"><label class="fi-fo-field-label"><span class="fi-fo-field-label-content">${label}</span></label></div></div>
        <div class="fi-fo-field-content-col"><div class="fi-input-wrp measured"><div class="fi-input-wrp-content-ctn">${control}</div></div></div></div></div></div>`
const grid = (content) =>
    `<div class="fi-grid fi-sc fi-sc-has-gap lg:fi-grid-cols" style="--cols-default: repeat(1, minmax(0, 1fr)); --cols-lg: repeat(2, minmax(0, 1fr))">${content}</div>`
const button = (name) =>
    `<button type="button" class="fi-icon-btn fi-size-sm" aria-label="${name}">${icon}</button>`
const menu = (name) =>
    `<div class="fi-dropdown layout-builder-inspector-row-menu"><div class="fi-dropdown-trigger">${button(`More for ${name}`)}</div></div>`
const row = (name, collapsed) => `
    <li class="fi-fo-repeater-item fi-fo-repeater-item-has-header ${collapsed ? 'fi-collapsed' : ''}">
        <div class="fi-fo-repeater-item-header">
            <ul class="fi-fo-repeater-item-header-start-actions"><li>${button('Move')}</li><li class="fi-sr-only">${button('Move up')}</li><li class="fi-sr-only">${button('Move down')}</li></ul>
            <h3 class="fi-fo-repeater-item-header-label fi-truncated">${name}</h3>
            <ul class="fi-fo-repeater-item-header-end-actions"><li>${menu(name)}</li><li>${button('Clone')}</li><li>${button('Delete')}</li>
                <li class="fi-fo-repeater-item-header-collapsible-actions"><div class="fi-fo-repeater-item-header-collapse-action">${button('Collapse')}</div><div class="fi-fo-repeater-item-header-expand-action">${button('Expand')}</div></li></ul>
        </div>
        ${collapsed ? '' : `<div class="fi-fo-repeater-item-content">${grid(field('URL') + field('Label'))}</div>`}
    </li>`
const tools = ['Bold', 'Italic', 'Link', 'Heading 2', 'Bullet list']
const editor = `<div class="fi-grid-col"><div class="fi-fo-rich-editor fi-input-wrp measured"><div class="fi-fo-rich-editor-toolbar"><div class="fi-fo-rich-editor-toolbar-group">
    ${tools.map((name) => `<button type="button" aria-label="${name}" class="fi-fo-rich-editor-tool">${icon}</button>`).join('')}
    <div class="fi-dropdown fi-fo-rich-editor-dropdown-tool"><div class="fi-dropdown-trigger"><button type="button" aria-label="More" class="fi-fo-rich-editor-dropdown-tool-trigger">${icon}</button></div></div></div></div></div></div>`
const names = [
    'Get started with a free quote today',
    'Call us',
    'A name that is far longer than any panel is wide, whatever the screen it is on',
]
const html = `<section class="layout-builder-visual-editor" data-inspector-open="true"><div class="layout-builder-visual-grid">
    <aside class="layout-builder-visual-panel layout-builder-visual-panel-tree"></aside><main class="layout-builder-visual-canvas"></main>
    <aside class="layout-builder-inspector-panel"><div class="layout-builder-inspector-scroll"><div class="layout-builder-inspector-stack"><form class="layout-builder-inspector-fields">
        ${grid(`<div class="fi-grid-col"><div class="layout-builder-inspector-translations"><div class="layout-builder-inspector-language"><label>Language</label><div class="fi-input-wrp"><select class="fi-select-input"><option>English</option></select></div><div class="fi-dropdown">${button('Languages')}</div></div>${grid(field('Title') + editor)}</div></div>
        <div class="fi-grid-col"><section class="layout-builder-inspector-group"><div class="layout-builder-inspector-group-fields">${grid(`
            <div class="fi-grid-col"><div class="fi-fo-repeater fi-collapsible layout-builder-inspector-rows"><ul class="fi-fo-repeater-items fi-grid">${row(names[0], false)}${row(names[1], true)}${row(names[2], true)}</ul></div></div>
            <div class="fi-grid-col"><fieldset class="fi-fieldset"><legend>Grid</legend>${grid(field('Columns'))}</fieldset></div>
            <div class="fi-grid-col"><section class="fi-section fi-section-has-header"><header class="fi-section-header">Results</header><div class="fi-section-content-ctn"><div class="fi-section-content">${grid(field('Order'))}</div></div></section></div>`)}</div></section></div>`)}
    </form></div></div></aside></div></section>`

let browser
before(async () => {
    browser = await chromium.launch({ channel: process.env.PLAYWRIGHT_CHANNEL })
})
after(async () => {
    await browser?.close()
})

const measure = () => {
    const box = (element) => element.getBoundingClientRect()
    const panel = document.querySelector('.layout-builder-inspector-panel')
    const scroll = panel.querySelector('.layout-builder-inspector-scroll')
    const style = getComputedStyle(panel)
    const inner =
        panel.clientWidth -
        Number.parseFloat(style.paddingLeft) -
        Number.parseFloat(style.paddingRight)
    const shown = (element) =>
        element.checkVisibility() &&
        !element.closest('.fi-sr-only') &&
        getComputedStyle(element.closest('div')).opacity !== '0'

    return {
        panel: box(panel).width,
        canvas: box(document.querySelector('.layout-builder-visual-canvas'))
            .width,
        sideways: scroll.scrollWidth - scroll.clientWidth,
        fields: [...scroll.querySelectorAll('.measured')].map(
            (element) => box(element).width / inner,
        ),
        toolbar: [
            ...scroll.querySelectorAll('.fi-fo-rich-editor-toolbar button'),
        ].map((element) => {
            const { left, right, width, top, height } = box(element)

            return { left, right, width, middle: top + height / 2 }
        }),
        rows: [...scroll.querySelectorAll('.fi-fo-repeater-item-header')].map(
            (header) => {
                const label = header.querySelector('h3')

                return {
                    controls: [...header.querySelectorAll('button')]
                        .filter(shown)
                        .map((element) => element.getAttribute('aria-label')),
                    label: box(label).width / inner,
                    overflow: getComputedStyle(label).textOverflow,
                    lines: Math.round(
                        label.clientHeight /
                            Number.parseFloat(
                                getComputedStyle(label).lineHeight,
                            ),
                    ),
                }
            },
        ),
    }
}

for (const [width, height, least, most] of [
    [390, 844, 340, 390],
    [1280, 900, 320, 340],
    [1440, 900, 350, 370],
    [1920, 1080, 460, 490],
]) {
    for (const dark of [false, true]) {
        test(`the panel gives its room to the fields at ${width}px${dark ? ', dark' : ''}`, async (t) => {
            const page = await browser.newPage({ viewport: { width, height } })
            t.after(() => page.close())
            await page.setContent(
                `<!doctype html><html class="${dark ? 'dark' : ''}"><head><style>${styles} body { margin: 0; font-family: Arial, sans-serif; }</style></head><body>${html}</body></html>`,
            )

            const seen = await page.evaluate(measure)

            assert.ok(
                seen.panel >= least && seen.panel <= most,
                `the panel is ${seen.panel}px`,
            )
            if (width >= 1280) {
                assert.ok(
                    seen.canvas >= 2 * seen.panel,
                    `the page has ${seen.canvas}px beside a panel of ${seen.panel}px`,
                )
            }

            assert.equal(seen.sideways, 0, 'the panel scrolls sideways')
            assert.ok(seen.fields.length >= 6)
            seen.fields.forEach((share, index) =>
                assert.ok(
                    share >= 0.9 && share <= 1.001,
                    `field ${index} has ${Math.round(share * 100)}% of the panel`,
                ),
            )

            assert.equal(seen.toolbar.length, 6)
            seen.toolbar.forEach((tool, index) => {
                assert.equal(
                    Math.round(tool.middle),
                    Math.round(seen.toolbar[0].middle),
                    'the toolbar has a second row',
                )
                assert.ok(tool.width >= 32, `a tool is ${tool.width}px wide`)
                assert.ok(
                    index === 0 ||
                        tool.left - seen.toolbar[index - 1].right >= 4,
                    'two tools touch',
                )
            })

            assert.deepEqual(
                seen.rows.map((row) => row.controls),
                names.map((name, index) => [
                    'Move',
                    `More for ${name}`,
                    index === 0 ? 'Collapse' : 'Expand',
                ]),
            )
            seen.rows.forEach((row) => {
                assert.equal(row.lines, 1)
                assert.equal(row.overflow, 'ellipsis')
                assert.ok(
                    row.label >= 0.6,
                    `a name has ${Math.round(row.label * 100)}% of its row`,
                )
            })
        })
    }
}

test('nothing floats over the name of a block while the pointer is on the row above it', async (t) => {
    // Filament shows "Insert between blocks" on hover, on top of the next row.
    const block = (name) =>
        `<li class="fi-fo-builder-item fi-fo-builder-item-has-header fi-collapsed"><div class="fi-fo-builder-item-header"><h3 class="fi-fo-builder-item-header-label">${name}</h3></div></li>`
    const page = await browser.newPage({
        viewport: { width: 1440, height: 900 },
    })
    t.after(() => page.close())
    await page.setContent(
        `<!doctype html><html><head><style>${styles} * { transition: none !important; }</style></head><body><section class="layout-builder-visual-editor" data-inspector-open="true"><div class="layout-builder-inspector-scroll"><form class="layout-builder-inspector-fields">
        <div class="fi-fo-builder fi-collapsible layout-builder-inspector-rows"><ul class="fi-fo-builder-items">${block('Content 1')}<li class="fi-fo-builder-add-between-items-ctn"><div class="fi-fo-builder-add-between-items"><button type="button" class="fi-btn">Insert between blocks</button></div></li>${block('Content 2')}</ul></div>
        </form></div></section></body></html>`,
    )

    await page.getByText('Content 1').hover()

    assert.equal(
        await page.getByText('Insert between blocks').isVisible(),
        false,
    )

    const rows = await page
        .locator('.fi-fo-builder-item')
        .evaluateAll((items) =>
            items.map((item) => item.getBoundingClientRect().toJSON()),
        )
    assert.equal(rows[1].top, rows[0].bottom, 'the rows stand apart')
})
