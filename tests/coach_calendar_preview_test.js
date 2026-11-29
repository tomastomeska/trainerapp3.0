'use strict';

const assert = require('assert');
const fs = require('fs');
const vm = require('vm');
const source = fs.readFileSync('calendar.php', 'utf8').replace(/\r\n/g, '\n');
const match = source.match(/    function calendarRangeLabel\(start, end\) \{[\s\S]*?\n    function openEventModal\(event = null, slotDate = null, lock = null\)/);
assert(match, 'The mobile event preview is missing.');
const code = match[0].replace(/\n    function openEventModal\(event = null, slotDate = null, lock = null\)$/, '');

const nodes = {
    eventPreviewTitle: {},
    eventPreviewLocation: {},
    eventPreviewWhen: {},
    calendarSlotHeading: {},
    calendarSlotWhen: {},
    calendarSlotNote: {},
    calendarSlotNoteRow: { classList: { toggle(_name, hidden) { this.hidden = hidden; } } },
};
const listeners = {};
const slotListeners = {};
const previewEl = {
    addEventListener(name, callback, options) { listeners[name] = { callback, once: options && options.once }; },
    removeEventListener(name) { delete listeners[name]; },
};
const slotEl = {
    addEventListener(name, callback, options) { slotListeners[name] = { callback, once: options && options.once }; },
    removeEventListener(name) { delete slotListeners[name]; },
};
const editButton = { disabled: false, addEventListener(_name, callback) { this.click = callback; } };
function slotButton() {
    return {
        disabled: false,
        classList: { toggle(_name, hidden) { this.hidden = hidden; } },
        addEventListener(_name, callback) { this.click = callback; },
    };
}
const addEvent = slotButton();
const addLock = slotButton();
const editLock = slotButton();
const unlock = slotButton();
const context = {
    calendarCompactMedia: { matches: true },
    previewEvent: null,
    eventPreviewEditBtn: editButton,
    eventPreviewModalEl: previewEl,
    eventPreviewModal: {
        show() { context.shown = true; },
        hide() { context.hideCount++; },
    },
    hideCount: 0,
    calendarSlotModalEl: slotEl,
    calendarSlotModal: {
        show() { context.slotShown = true; },
        hide() { context.slotHideCount++; },
    },
    calendarSlotAddEvent: addEvent,
    calendarSlotAddLock: addLock,
    calendarSlotEditLock: editLock,
    calendarSlotUnlock: unlock,
    calendarSlotButtons: [addEvent, addLock, editLock, unlock],
    selectedCalendarSlot: null,
    slotHideCount: 0,
    eventIsLockInput: { checked: false },
    lockUnlockModeInput: { checked: false },
    setLockRangeControls: (start, end) => { context.lockRange = [start, end]; },
    updateModeUI: () => { context.modeUpdated = true; },
    document: { getElementById: (id) => nodes[id] },
    fromSqlDateTime: (value) => new Date(value.replace(' ', 'T')),
    toDateKey: (date) => `${date.getFullYear()}-${date.getMonth() + 1}-${date.getDate()}`,
    formatDateCs: (date) => `${date.getDate()}.${date.getMonth() + 1}.${date.getFullYear()}`,
    formatTimeCs: (date) => `${date.getHours()}:${String(date.getMinutes()).padStart(2, '0')}`,
    getEventTitle: () => '<Jméno>',
    openEventModal: (event, start, lock) => { context.edited = event; context.editorArgs = [event, start, lock]; },
};
vm.runInNewContext(code + '\nthis.openCalendarEvent = openCalendarEvent; this.openCalendarRange = openCalendarRange; this.openCalendarLock = openCalendarLock;', context);
const event = { id: 1, starts_at: '2026-11-23 23:30:00', ends_at: '2026-11-24 00:30:00', location: 'Hala' };
context.openCalendarEvent(event);
assert(context.shown);
assert.strictEqual(nodes.eventPreviewTitle.textContent, '<Jméno>');
assert.strictEqual(nodes.eventPreviewLocation.textContent, 'Hala');
assert.strictEqual(nodes.eventPreviewWhen.textContent, '23.11.2026 23:30 – 24.11.2026 0:30');
assert.strictEqual(context.edited, undefined);
editButton.click();
editButton.click();
assert.strictEqual(context.hideCount, 1, 'Repeated clicks must not open the editor twice.');
listeners['shown.bs.modal'].callback();
assert.strictEqual(context.hideCount, 2, 'The preview must also close when editing starts during its opening transition.');
assert(listeners['hidden.bs.modal'].once);
listeners['hidden.bs.modal'].callback();
assert.strictEqual(context.edited, event);
assert(!listeners['shown.bs.modal']);

const start = new Date(2026, 10, 25, 5);
const end = new Date(2026, 10, 25, 8);
const lock = { id: 8, starts_at: '2026-11-25 05:00:00', ends_at: '2026-11-25 08:00:00', note: 'Dovolená' };
context.openCalendarLock(lock);
assert.strictEqual(nodes.calendarSlotHeading.textContent, 'Uzamčený čas');
assert.strictEqual(nodes.calendarSlotNote.textContent, 'Dovolená');
assert.strictEqual(nodes.calendarSlotNoteRow.classList.hidden, false);
assert.strictEqual(editLock.classList.hidden, false);
assert.strictEqual(addEvent.classList.hidden, true);
editLock.click();
editLock.click();
assert.strictEqual(context.slotHideCount, 1, 'Repeated clicks must not start another modal transition.');
slotListeners['shown.bs.modal'].callback();
assert.strictEqual(context.slotHideCount, 2, 'The slot modal must hide after its opening animation.');
slotListeners['hidden.bs.modal'].callback();
assert.strictEqual(context.editorArgs[2], lock);

context.openCalendarRange(start, end, false);
assert.strictEqual(nodes.calendarSlotHeading.textContent, 'Volný termín');
assert.strictEqual(nodes.calendarSlotNoteRow.classList.hidden, true);
assert.strictEqual(addEvent.classList.hidden, false);
assert.strictEqual(addLock.classList.hidden, false);
assert.strictEqual(editLock.classList.hidden, true);
addLock.click();
slotListeners['hidden.bs.modal'].callback();
assert.strictEqual(context.editorArgs[1], start);
assert.strictEqual(context.eventIsLockInput.checked, true);
assert.strictEqual(context.lockUnlockModeInput.checked, false);
assert.strictEqual(context.lockRange[1], end, 'The full selected interval must be preserved.');

context.openCalendarRange(start, end, true);
assert.strictEqual(unlock.classList.hidden, false);
unlock.click();
slotListeners['hidden.bs.modal'].callback();
assert.strictEqual(context.lockUnlockModeInput.checked, true);
assert.strictEqual(context.lockRange[0], start);

context.openCalendarRange(start, end, false);
context.eventIsLockInput.checked = false;
addEvent.click();
slotListeners['hidden.bs.modal'].callback();
assert.strictEqual(context.editorArgs[1], start);
assert.strictEqual(context.eventIsLockInput.checked, false);

context.calendarCompactMedia.matches = false;
const desktopEvent = { id: 2 };
context.openCalendarEvent(desktopEvent);
assert.strictEqual(context.edited, desktopEvent, 'Desktop clicks should open the editor directly.');
context.openCalendarLock(lock);
assert.strictEqual(context.editorArgs[2], lock);
context.openCalendarRange(start, end, true);
assert.strictEqual(context.lockUnlockModeInput.checked, true);
assert.strictEqual(context.lockRange[1], end);
console.log('Coach mobile event preview and editor transition checks passed.');
