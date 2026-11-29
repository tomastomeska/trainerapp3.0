'use strict';

const assert = require('assert');
const fs = require('fs');
const vm = require('vm');

function extract(source, pattern, nextFunction) {
    const match = source.match(pattern);
    assert(match, 'Expected calendar function is missing.');
    return match[0].replace(new RegExp('\\n\\n    ' + nextFunction + '$'), '')
        .replace(/<\?= BASE_URL \?>/g, '');
}

function setup(page) {
    const source = fs.readFileSync(page, 'utf8').replace(/\r\n/g, '\n');
    const next = page === 'athlete_calendar.php' ? 'function ensureDayPilotLoaded' : 'function fromSqlDateTime';
    const render = extract(source,
        new RegExp('    function renderDayPilotCalendar\\(\\) \\{[\\s\\S]*?\\n    \\}\\n\\n    ' + next),
        next);
    const now = new Date();
    const monday = new Date(now.getFullYear(), now.getMonth(), now.getDate() - ((now.getDay() + 6) % 7));
    const statuses = new Set(['d-none']);
    const library = {
        Calendar: function (_element, options) {
            context.calendarOptions = options;
            this.init = () => {};
            this.update = (value) => { context.updated = value; };
            this.clearSelection = () => { context.selectionCleared = true; };
        },
    };
    const context = {
        window: { DayPilot: library, TrainerCalendarMobileWeek: { fitTitles() {}, renderList: (_container, items) => { context.mobileItems = items; } } },
        DayPilot: library,
        calendarCompactMedia: { matches: true },
        Date, URLSearchParams,
        daypilotCalendarEl: { style: { setProperty() {} } },
        dayPilotCalendar: null,
        currentWeekStart: monday,
        currentTimeSlotKey: '',
        calendarCellHeight: 56,
        hourStart: 5,
        hourEnd: 22,
        toDateKey: (date) => `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`,
        addDays: (date, days) => new Date(date.getFullYear(), date.getMonth(), date.getDate() + days),
        events: [], locks: [],
        toDayPilotEvent: (event) => event,
        toDayPilotLockEvent: (lock) => lock,
        fromSqlDateTime: (value) => new Date(value.replace(' ', 'T')),
        formatDateCs: (date) => date.toDateString(),
        formatTimeCs: (date) => date.toTimeString(),
        getEventTitle: (event) => event.title,
        openEventModal: (event, _start, lock) => { context.selected = event || lock; },
        openCalendarEvent: (event) => { context.selected = event; },
        openCalendarLock: (lock) => { context.selected = lock; },
        openCalendarRange: (start, end, locked) => { context.selectedRange = { start, end, locked }; },
        dayPilotDateToJs: (value) => value,
        isRangeLocked: () => context.rangeLocked,
        calendarGrid: { closest: () => ({ classList: { add() {} } }) },
        daypilotCard: { classList: { remove() {} } },
        document: { getElementById: () => ({ classList: { add: (value) => statuses.add(value) } }) },
        fetch: async () => ({ ok: true, json: async () => ({ success: true, events: [{ id: 7, starts_at: '2030-01-01 10:00:00', ends_at: '2030-01-01 11:00:00', title: 'Trénink' }], locks: [] }) }),
        weekDataRequestSeq: 0,
        weekRangeLabel: { textContent: '' },
        getWeekRangeLabel: () => 'current week',
        athleteWeekMonthJumpInput: null,
        syncAthleteWeekRangeSelectWithCurrentWeek() {},
        pendingFocusEventId: 7,
        openEventDetailModal: (event) => { context.opened = event.id; },
        loadAthleteMonthList: async () => {},
        loadAthleteTrainingTiles: async () => {},
    };
    let code = render;
    if (page === 'athlete_calendar.php') {
        code += '\n' + extract(source, /    async function loadWeekData\(\) \{[\s\S]*?\n    \}\n\n    function shiftMonthValue/, 'function shiftMonthValue');
    }
    vm.runInNewContext(code + '\nthis.renderDayPilotCalendar = renderDayPilotCalendar;'
        + (page === 'athlete_calendar.php' ? ' this.loadWeekData = loadWeekData;' : ''), context);
    return context;
}

(async () => {
    const athlete = setup('athlete_calendar.php');
    await athlete.loadWeekData();
    assert.strictEqual(athlete.updated.events[0].id, 7);
    assert.strictEqual(athlete.opened, 7, 'A notification target must open after rendering.');
    assert.strictEqual(athlete.updated.hourWidth, 38);
    assert.strictEqual(athlete.mobileItems[0].label, 'Trénink');
    athlete.mobileItems[0].open();
    assert.strictEqual(athlete.opened, 7);
    athlete.events.push({ id: 8, starts_at: '2030-01-01 10:00:00', ends_at: '2030-01-01 11:00:00', title: 'Obsazeno', is_foreign: true });
    athlete.renderDayPilotCalendar();
    assert.strictEqual(athlete.mobileItems[1].open, null, 'Foreign events must remain inaccessible.');
    athlete.calendarCompactMedia.matches = false;
    athlete.renderDayPilotCalendar();
    assert.strictEqual(athlete.updated.hourWidth, 45, 'The desktop time column must be restored.');
    assert.strictEqual(athlete.weekRangeLabel.textContent, 'current week');
    const coach = setup('calendar.php');
    assert.strictEqual(coach.renderDayPilotCalendar(), true);
    assert(coach.updated, 'The coach calendar must render without scrollToHour.');
    coach.events = [
        { id: 1, starts_at: '2030-01-01 10:00:00', ends_at: '2030-01-01 11:00:00', title: 'První' },
        { id: 2, starts_at: '2030-01-01 10:00:00', ends_at: '2030-01-01 11:00:00', title: 'Druhý' },
    ];
    coach.locks = [{ id: 3, starts_at: '2030-01-01 10:00:00', ends_at: '2030-01-01 11:00:00' }];
    coach.renderDayPilotCalendar();
    assert.strictEqual(coach.mobileItems.length, 3, 'Overlapping events and locks must remain available.');
    coach.mobileItems[1].open();
    assert.strictEqual(coach.selected.id, 2);
    coach.mobileItems[2].open();
    assert.strictEqual(coach.selected.id, 3);
    coach.calendarOptions.onEventClick({ e: { id: () => 'lock-3' } });
    assert.strictEqual(coach.selected, coach.locks[0], 'A locked event must open its lock preview.');
    const rangeStart = new Date(2030, 0, 1, 10);
    const rangeEnd = new Date(2030, 0, 1, 12);
    coach.rangeLocked = true;
    coach.calendarOptions.onTimeRangeSelected({ start: rangeStart, end: rangeEnd });
    assert.strictEqual(coach.selectionCleared, true);
    assert.strictEqual(coach.selectedRange.start, rangeStart);
    assert.strictEqual(coach.selectedRange.end, rangeEnd);
    assert.strictEqual(coach.selectedRange.locked, true);
    console.log('Both calendars render without unsupported scrolling and the athlete notification target opens.');
})().catch((error) => { console.error(error); process.exitCode = 1; });
