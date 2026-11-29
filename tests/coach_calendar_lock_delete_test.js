'use strict';

const assert = require('assert');
const fs = require('fs');
const vm = require('vm');
const source = fs.readFileSync('calendar.php', 'utf8').replace(/\r\n/g, '\n');
const match = source.match(/    function askLockDeleteScope\(\) \{[\s\S]*?(?=\n    if \(deleteAllLocksBtn\))/);
assert(match, 'Expected lock deletion handler is missing.');

function setup(series, confirmResult = true) {
    const dialog = {
        returnValue: 'old',
        addEventListener(_name, listener) { this.listener = listener; },
        showModal() { this.open = true; },
        close(value) { this.returnValue = value; this.open = false; this.listener(); },
    };
    const button = {
        addEventListener(_name, handler) { this.handler = handler; },
    };
    const requests = [];
    const context = {
        lockDeleteChoice: dialog,
        deleteEventBtn: button,
        eventIsLockInput: { checked: true },
        lockIdInput: { value: '7' },
        activeLockSeriesId: series ? 'abc' : '',
        csrfToken: 'token',
        eventError: {},
        eventModal: { hide() { context.hidden = true; } },
        beginBusyButton() { return () => { context.finished = true; }; },
        confirm: () => confirmResult,
        fetchJson: async (_url, options) => { requests.push(JSON.parse(options.body)); return { success: true }; },
        loadWeekData: async () => { context.refreshed = true; },
        showError: () => { throw new Error('Unexpected error'); },
    };
    vm.runInNewContext(match[0].replace(/<\?= BASE_URL \?>/g, ''), context);
    return { context, dialog, button, requests };
}

(async () => {
    for (const scope of ['series', 'single']) {
        const test = setup(true);
        const pending = test.button.handler();
        assert.strictEqual(test.dialog.open, true);
        assert.strictEqual(test.dialog.returnValue, '', 'A previous choice must not carry over.');
        assert.strictEqual(test.requests.length, 0);
        test.dialog.close(scope);
        await pending;
        assert.strictEqual(test.requests[0].lock_id, 7);
        assert.strictEqual(test.requests[0].delete_scope, scope);
        assert(test.context.hidden && test.context.refreshed && test.context.finished);
    }
    for (const cancellation of ['cancel', '']) {
        const test = setup(true);
        const pending = test.button.handler();
        test.dialog.close(cancellation);
        await pending;
        assert.strictEqual(test.requests.length, 0, 'Cancelling must never delete anything.');
        assert(!test.context.hidden && test.context.finished);
    }
    const single = setup(false, true);
    await single.button.handler();
    assert.strictEqual(single.requests[0].delete_scope, 'single');
    const cancelled = setup(false, false);
    await cancelled.button.handler();
    assert.strictEqual(cancelled.requests.length, 0);
    console.log('Recurring lock deletion choices and cancellation passed.');
})().catch((error) => { console.error(error); process.exitCode = 1; });
