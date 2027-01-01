import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { test } from 'node:test'

const source = readFileSync(
    new URL(
        '../../resources/views/livewire/filament/layout-builder/widget-picker-script.blade.php',
        import.meta.url,
    ),
    'utf8',
)
const script = source.match(/<script[^>]*>([\s\S]*)<\/script>/)[1]

// Two columns, 100 wide and 50 high each, in the order given; hidden ones take no room.
function open(t, names, { refuse = false } = {}) {
    const attributes = (values) => ({
        values,
        getAttribute: (name) => values[name] ?? null,
        setAttribute: (name, value) => (values[name] = value),
        removeAttribute: (name) => delete values[name],
    })
    const options = names.map(([name, words, isSample], index) => ({
        ...attributes({ 'aria-selected': 'false' }),
        id: `option-${index}`,
        hidden: isSample === true,
        dataset: {
            widget: String(index + 1),
            search: `${name} ${words}`.toLowerCase(),
            ...(isSample ? { sample: '' } : {}),
        },
        querySelector: () => ({
            textContent: name,
            innerHTML: '<svg></svg>',
            dataset: { widgetNext: 'Its words' },
        }),
        scrollIntoView: () => {},
        getBoundingClientRect() {
            const place = options
                .filter((option) => !option.hidden)
                .indexOf(this)

            return { left: (place % 2) * 100, top: Math.floor(place / 2) * 50 }
        },
    }))
    const calls = []
    const before = {
        window: globalThis.window,
        CustomEvent: globalThis.CustomEvent,
    }
    globalThis.CustomEvent = class {}
    globalThis.window = {
        clearTimeout: () => {},
        setTimeout: () => {},
        dispatchEvent: () => !refuse,
    }
    t.after(() => Object.assign(globalThis, before))
    new Function('window', script)(globalThis.window)

    const picker = globalThis.window.capellWidgetPicker({
        foundOne: ':count widget found',
        foundMany: ':count widgets found',
    })
    const search = { ...attributes({}), focus: () => calls.push('focus') }

    Object.assign(picker, {
        $nextTick: (callback) => callback(),
        $refs: {
            search,
            list: {
                querySelectorAll: (selector) =>
                    selector === '[role="option"]' ? options : [],
            },
        },
        $wire: {
            $parent: {
                callMountedAction: async (args) => calls.push(args.widget),
            },
        },
    })
    picker.init()

    const press = (key) =>
        picker.onKey({ key, target: search, preventDefault: () => {} })
    const type = (words) => {
        picker.query = words
        picker.filter()
    }

    return { calls, picker, press, search, type }
}

const widgets = [
    ['Hero', 'headline photo'],
    ['Feature list', 'services price'],
    ['Slides', 'carousel photo'],
    ['Map', 'address'],
    ['Café menu', 'food price list'],
]

test('it opens with the cursor in the search and the first widget chosen', (t) => {
    const { calls, picker, search } = open(t, widgets)

    assert.deepEqual(calls, ['focus'])
    assert.equal(picker.chosen.name, 'Hero')
    assert.equal(search.values['aria-activedescendant'], 'option-0')
})

test('an everyday word finds a widget, whatever the order, accents or capitals', (t) => {
    const { picker, type } = open(t, widgets)

    type('PRICE')
    assert.equal(picker.found, 2)
    assert.equal(picker.announcement, '2 widgets found')
    assert.equal(picker.chosen.name, 'Feature list')

    type('price cafe')
    assert.equal(picker.chosen.name, 'Café menu')
    assert.equal(picker.announcement, '1 widget found')
})

test('a widget that is called what was typed comes before one that only mentions it', (t) => {
    const { picker, type } = open(t, [
        ['Contact details', 'address map'],
        ['Map', 'directions'],
    ])

    type('map')

    assert.equal(picker.chosen.name, 'Map')
})

test('when nothing is found Enter adds nothing, and one button shows everything again', (t) => {
    const { calls, picker, press, search, type } = open(t, widgets)

    type('gluten')
    assert.equal(picker.found, 0)
    assert.equal(picker.chosen, null)
    assert.equal('aria-activedescendant' in search.values, false)
    press('Enter')
    press('ArrowDown')

    picker.showAll()
    assert.equal(picker.found, 5)
    assert.deepEqual(calls, ['focus', 'focus'])
})

test('the arrows follow the two columns, stop at the edges, and Enter adds the choice', (t) => {
    const { calls, picker, press } = open(t, widgets)
    const walk = [
        'ArrowRight',
        'ArrowDown',
        'ArrowDown',
        'ArrowDown',
        'ArrowUp',
        'ArrowUp',
    ].map((key) => {
        press(key)

        return picker.chosen.name
    })

    assert.deepEqual(walk, [
        'Feature list',
        'Map',
        'Café menu',
        'Café menu',
        'Slides',
        'Hero',
    ])
    press('Enter')
    press('Enter')
    assert.deepEqual(calls, ['focus', 1])
})

test('a widget is not added when the person keeps the words typed in the panel', (t) => {
    const { calls, press } = open(t, widgets, { refuse: true })

    press('Enter')

    assert.deepEqual(calls, ['focus'])
})

test('left and right move the cursor while there are words in the search', (t) => {
    // Bug caught: mending a typing mistake moved the chosen widget and not the cursor.
    const { picker, press, type } = open(t, widgets)

    type('photo')
    press('ArrowRight')
    assert.equal(picker.chosen.name, 'Hero')

    press('ArrowDown')
    type('')
    press('ArrowRight')
    assert.equal(picker.chosen.name, 'Feature list')
})

test('the beginning of any word finds a widget, one of a sample page too', (t) => {
    // Bug caught: "Customer rev" found nothing until the whole name was typed.
    const { picker, type } = open(t, [
        ['Customer reviews, café page', 'What people say', true],
        ['Feature list', 'services price'],
    ])

    assert.equal(picker.found, 1)
    assert.equal(picker.chosen.name, 'Feature list')

    for (const words of [
        'Customer rev',
        'rev cust',
        'cafe',
        'reviews, café',
        'peop',
        'ustomer',
    ]) {
        type(words)
        assert.equal(picker.found, 1, words)
        assert.equal(picker.chosen.name, 'Customer reviews, café page', words)
    }

    for (const words of ['customer price', '?']) {
        type(words)
        assert.equal(picker.found, 0, words)
    }

    picker.showAll()
    assert.equal(picker.found, 1)
    assert.equal(picker.chosen.name, 'Feature list')
})

test('letters inside a word find a widget too, as a German compound needs', (t) => {
    // Bug caught: "karte" no longer found "Landkarte" and "zeiten" no longer found "Öffnungszeiten".
    const { picker, type } = open(t, [
        ['Landkarte', 'Anfahrt und Adresse'],
        ['Öffnungszeiten', 'Wann geöffnet ist'],
        ['Kartenzahlung', 'Womit man bezahlt'],
    ])

    type('karte')
    assert.equal(picker.found, 2)
    assert.equal(picker.chosen.name, 'Kartenzahlung')

    type('zeiten')
    assert.equal(picker.found, 1)
    assert.equal(picker.chosen.name, 'Öffnungszeiten')

    type('und anfahrt')
    assert.equal(picker.found, 1)
    assert.equal(picker.chosen.name, 'Landkarte')
})
