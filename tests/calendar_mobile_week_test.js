'use strict';

const assert = require('assert');
const fs = require('fs');
const vm = require('vm');

function element(tag) {
    return {
        tag,
        children: [],
        appendChild(child) { this.children.push(child); },
        replaceChildren() { this.children = []; },
        addEventListener(_type, handler) { this.click = handler; },
    };
}

const context = { window: {}, document: { createElement: element } };
vm.runInNewContext(fs.readFileSync('assets/js/calendar-mobile-week.js', 'utf8'), context);
const renderList = context.window.TrainerCalendarMobileWeek.renderList;
const { titleHtml, fitTitles } = context.window.TrainerCalendarMobileWeek;
assert.strictEqual(
    titleHtml('Dlouhé <jméno>', (word) => word.replace('<', '&lt;').replace('>', '&gt;')),
    '<span class="calendar-event-word">Dlouhé</span> <span class="calendar-event-word">&lt;jméno&gt;</span>'
);
context.window.requestAnimationFrame = (callback) => callback();
context.window.matchMedia = () => ({ matches: true });
context.window.getComputedStyle = () => ({ fontStyle: 'normal', fontWeight: '400', fontFamily: 'sans-serif' });
context.document.createElement = (tag) => tag === 'canvas'
    ? { getContext: () => ({ measureText: (word) => ({ width: word.length * 5 }) }) }
    : element(tag);
const title = {
    parentElement: { clientWidth: 40 },
    style: {},
    querySelectorAll: () => [{ textContent: '123456789' }, { textContent: 'Jan' }],
};
const calendar = { querySelectorAll: () => [title] };
fitTitles(calendar);
assert.strictEqual(title.style.fontSize, '8px');
title.parentElement.clientWidth = 10;
fitTitles(calendar);
assert.strictEqual(title.style.fontSize, '7px', 'Font size must not become unreadably small.');
title.parentElement.clientWidth = 60;
fitTitles(calendar);
assert.strictEqual(title.style.fontSize, '9px', 'Short words should retain the normal size.');
const container = element('div');
const date = (hour, day = 23) => new Date(2026, 10, day, hour);
const formatDate = (value) => String(value.getDate());
const formatTime = (value) => String(value.getHours());
const selected = [];

renderList(container, [
    { start: date(10), end: date(11), label: 'Druhý', open: () => selected.push(2) },
    { start: date(9), end: date(10), label: 'První <název>', open: () => selected.push(1) },
    { start: date(10), end: date(11), label: 'Obsazeno', open: null },
    { start: date(8, 24), end: date(9, 24), label: 'Další den', open: () => selected.push(3) },
], formatDate, formatTime);

assert.strictEqual(container.children.length, 4);
assert.strictEqual(container.children[0].textContent, '23');
const entries = container.children[1].children;
assert.strictEqual(entries[0].textContent, '9–10 První <název>');
assert.strictEqual(entries[1].textContent, '10–11 Druhý');
assert.strictEqual(entries[2].tag, 'div');
entries[1].click();
assert.deepStrictEqual(selected, [2]);
assert.strictEqual(container.children[2].textContent, '24');

renderList(container, [], formatDate, formatTime);
assert.strictEqual(container.children.length, 1);
assert.match(container.children[0].textContent, /nejsou žádné události/);
console.log('Mobile calendar list sorting, overlap selection and empty state passed.');
