'use strict';

const assert = require('assert');
const fs = require('fs');
const vm = require('vm');
const source = fs.readFileSync('calendar.php', 'utf8').replace(/\r\n/g, '\n');

const navigation = source.match(/<nav class="calendar-mobile-week-navigation[\s\S]*?<\/nav>\s*<div class="card border-0 shadow-sm mb-3" id="daypilotCard">/);
assert(navigation, 'Mobile week navigation must be immediately above the calendar.');
assert(navigation[0].indexOf('mobilePrevWeekBtn') < navigation[0].indexOf('mobileTodayWeekBtn'));
assert(navigation[0].indexOf('mobileTodayWeekBtn') < navigation[0].indexOf('mobileNextWeekBtn'));

function button() {
    return {
        disabled: false,
        addEventListener(_type, callback) { this.handler = callback; },
        click() { if (!this.disabled) return this.handler(); },
    };
}
const context = {
    Date,
    prevWeekBtn: button(), todayWeekBtn: button(), nextWeekBtn: button(),
    mobilePrevWeekBtn: button(), mobileTodayWeekBtn: button(), mobileNextWeekBtn: button(),
    weekMonthJumpInput: {}, weekRangeJumpSelect: {}, monthListMonthInput: {},
    currentWeekStart: new Date(2030, 0, 7),
    navigationMonthValue: '',
    addDays: (date, days) => new Date(date.getFullYear(), date.getMonth(), date.getDate() + days),
    getMonday: () => new Date(2030, 1, 4),
};
context.loadWeekData = () => {
    context.setCalendarNavBusy(true);
    return new Promise((resolve) => {
        context.finish = () => { context.setCalendarNavBusy(false); resolve(); };
    });
};
const busy = source.match(/    function setCalendarNavBusy\(isBusy\) \{[\s\S]*?\n    \}/);
const handlers = source.match(/    prevWeekBtn\.addEventListener\('click'[\s\S]*?(?=\n    bindImmediateMonthPicker)/);
assert(busy && handlers, 'Expected navigation code is missing.');
vm.runInNewContext(`${busy[0]}\n${handlers[0]}\nthis.setCalendarNavBusy = setCalendarNavBusy;`, context);

(async () => {
    let request = context.mobilePrevWeekBtn.click();
    assert.strictEqual(context.currentWeekStart.getDate(), 31);
    assert.strictEqual(context.navigationMonthValue, '2029-12');
    assert(context.mobilePrevWeekBtn.disabled && context.mobileTodayWeekBtn.disabled && context.mobileNextWeekBtn.disabled);
    context.mobileNextWeekBtn.click();
    assert.strictEqual(context.currentWeekStart.getDate(), 31, 'Navigation must remain disabled while loading.');
    context.finish();
    await request;
    request = context.mobileNextWeekBtn.click();
    assert.strictEqual(context.navigationMonthValue, '2030-01');
    context.finish();
    await request;
    request = context.mobileTodayWeekBtn.click();
    assert.strictEqual(context.navigationMonthValue, '2030-02');
    context.finish();
    await request;
    request = context.nextWeekBtn.click();
    assert.strictEqual(context.currentWeekStart.getDate(), 11, 'Desktop navigation must still work.');
    context.finish();
    await request;
    console.log('Coach mobile week navigation and desktop controls passed.');
})().catch((error) => { console.error(error); process.exitCode = 1; });
