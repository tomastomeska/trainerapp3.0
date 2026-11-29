'use strict';

const assert = require('assert');
const fs = require('fs');
const vm = require('vm');

function extract(source, name, next) {
    const pattern = new RegExp(`    function ${name}\\([^\\n]*\\) \\{[\\s\\S]*?\\n    \\}\\n\\n    function ${next}`);
    const match = source.match(pattern);
    assert(match, `Missing ${name}.`);
    return match[0].replace(new RegExp(`\\n\\n    function ${next}$`), '');
}

for (const page of ['athlete_calendar.php', 'calendar.php']) {
    const athlete = page === 'athlete_calendar.php';
    const source = fs.readFileSync(page, 'utf8').replace(/\r\n/g, '\n');
    const context = {
        window: { TrainerCalendarMobileWeek: { titleHtml: (text, escapeHtml) => escapeHtml(text) } },
        fromSqlDateTime: (value) => new Date(value.replace(' ', 'T')),
        toDateTimeSecondsValue: (date) => date.toISOString(),
        formatTimeCs: () => '10:00',
        formatDateCs: () => '23. 11. 2026',
        getEventTitle: (event) => event.is_foreign ? 'Obsazeno' : 'Trénink',
        getEventStatusMeta: () => ({ label: '', className: '' }),
        getEventColorScheme: () => ({}),
        getRescheduleRequestForOrigin: () => null,
        getPairPartnerLabel: () => '',
        getEventAthletesLabel: () => '',
        getRescheduleTargetLabel: () => '',
        getIcloudSyncBadgeHtml: () => '',
        escapeHtml: (value) => value,
    };
    const eventCode = extract(source, 'toDayPilotEvent', athlete ? 'openEventDetailModal' : 'getSelectedEventTitleType');
    const lockCode = extract(source, 'toDayPilotLockEvent', athlete ? 'updateReserveLocationHint' : 'snapDateToQuarterHour');
    vm.runInNewContext(`${eventCode}\n${lockCode}\nthis.convertEvent = toDayPilotEvent; this.convertLock = toDayPilotLockEvent;`, context);
    const event = { id: 1, starts_at: '2026-11-23 10:00:00', ends_at: '2026-11-23 11:00:00' };
    const foreign = context.convertEvent({ ...event, is_foreign: true });
    const own = context.convertEvent({ ...event, is_foreign: false });
    const lock = context.convertLock(event);
    assert(foreign.cssClass.includes('calendar-mobile-busy'), `${page}: foreign events should hide their mobile label.`);
    assert(!own.cssClass.includes('calendar-mobile-busy'), `${page}: own event titles must remain visible.`);
    assert.strictEqual(lock.cssClass, 'calendar-mobile-busy');
    assert.strictEqual(lock.text, 'Uzamčeno', 'The desktop label must be preserved.');
    if (athlete) assert.strictEqual(foreign.clickDisabled, true);
}

console.log('Mobile busy labels and desktop event data checks passed.');
