import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { test } from 'node:test'

const source = readFileSync(
    new URL(
        '../../resources/views/livewire/filament/layout-builder/visual-editor/scripts/request-failures.blade.php',
        import.meta.url,
    ),
    'utf8',
).replace(/\{\{--[\s\S]*?--\}\}/g, '')

const requestFailures = {
    sessionExpired: {
        title: 'Expired',
        body: 'Reload.',
        action: 'Reload to sign in',
    },
    serverError: { title: 'Not saved', body: 'Try again.' },
    unreachable: { title: 'Offline', body: 'Check connection.' },
    forbidden: { title: 'Forbidden', body: 'Ask for access.' },
    rejected: { title: 'Rejected', body: 'Reload.' },
}

function scope() {
    const sent = []
    const freed = []
    class FakeNotification {
        constructor() {
            this.data = {}
        }
        id(v) {
            this.data.id = v
            return this
        }
        title(v) {
            this.data.title = v
            return this
        }
        body(v) {
            this.data.body = v
            return this
        }
        danger() {
            this.data.danger = true
            return this
        }
        persistent() {
            this.data.persistent = true
            return this
        }
        actions(v) {
            this.data.actions = v
            return this
        }
        send() {
            sent.push(this.data)
        }
    }
    class FakeAction {
        constructor(name) {
            this.name = name
        }
        label(v) {
            this.labelText = v
            return this
        }
        button() {
            return this
        }
        url(v) {
            this.href = v
            return this
        }
    }
    const window = {
        FilamentNotification: FakeNotification,
        FilamentNotificationAction: FakeAction,
        location: { href: 'https://example.test/editor' },
        alert() {},
    }
    const members = new Function('window', `return {${source}}`)(window)

    return {
        sent,
        freed,
        scope: {
            ...members,
            actionLabels: { requestFailures },
            endSavePress: () => freed.push(true),
        },
    }
}

for (const [status, title] of [
    [419, 'Expired'],
    [500, 'Not saved'],
    [502, 'Not saved'],
    [503, 'Offline'],
    [403, 'Forbidden'],
    [404, 'Rejected'],
]) {
    test(`a ${status} response is explained and keeps the edit on screen`, () => {
        const { sent, freed, scope: editor } = scope()
        let prevented = false

        editor.handleRequestFailure({
            status,
            preventDefault: () => (prevented = true),
        })

        assert.equal(sent.length, 1)
        assert.equal(sent[0].title, title)
        assert.equal(sent[0].persistent, true)
        assert.equal(prevented, true)
        // The buttons that save can be pressed again.
        assert.equal(freed.length, 1)
    })
}

test('an expired session offers a reload so the editor can sign in again', () => {
    const { sent, scope: editor } = scope()

    editor.handleRequestFailure({ status: 419, preventDefault() {} })

    assert.equal(sent[0].actions[0].labelText, 'Reload to sign in')
    assert.equal(sent[0].actions[0].href, 'https://example.test/editor')
})

test('a validation response is left to Livewire', () => {
    const { sent, scope: editor } = scope()

    editor.handleRequestFailure({
        status: 422,
        preventDefault() {
            assert.fail('must not prevent')
        },
    })

    assert.equal(sent.length, 0)
})
