(function () {
    'use strict';

    const scheduledFits = new WeakSet();

    function titleHtml(text, escapeHtml) {
        return String(text).trim().split(/\s+/).map((word) =>
            `<span class="calendar-event-word">${escapeHtml(word)}</span>`
        ).join(' ');
    }

    function fitTitles(container) {
        if (scheduledFits.has(container)) return;
        scheduledFits.add(container);
        window.requestAnimationFrame(() => {
            scheduledFits.delete(container);
            if (!window.matchMedia('(max-width: 991.98px)').matches) return;

            const canvas = document.createElement('canvas');
            const context = canvas.getContext('2d');
            const titles = container.querySelectorAll('.calendar-event-title');
            const measurements = Array.from(titles, (title) => {
                const width = title.parentElement.clientWidth;
                const style = window.getComputedStyle(title.parentElement);
                context.font = `${style.fontStyle} ${style.fontWeight} 9px ${style.fontFamily}`;
                const longestWord = Math.max(0, ...Array.from(title.querySelectorAll('.calendar-event-word'),
                    (word) => context.measureText(word.textContent).width));
                const size = longestWord > width ? Math.max(7, Math.floor(90 * width / longestWord) / 10) : 9;
                return { title, width, size };
            });
            measurements.forEach(({ title, width, size }) => {
                if (width > 0) title.style.fontSize = `${size}px`;
            });
        });
    }

    function observeTitles(container) {
        if ('ResizeObserver' in window) {
            new ResizeObserver(() => fitTitles(container)).observe(container);
        } else {
            window.addEventListener('resize', () => fitTitles(container));
        }
    }

    function renderList(container, items, formatDate, formatTime) {
        container.replaceChildren();
        const sortedItems = items.slice().sort((a, b) => a.start - b.start);
        if (!sortedItems.length) {
            const empty = document.createElement('p');
            empty.className = 'text-muted small mb-0';
            empty.textContent = 'V tomto týdnu nejsou žádné události.';
            container.appendChild(empty);
            return;
        }

        let currentDate = '';
        let group;
        sortedItems.forEach((item) => {
            const date = formatDate(item.start);
            if (date !== currentDate) {
                currentDate = date;
                const heading = document.createElement('h6');
                heading.className = 'mt-3 mb-2';
                heading.textContent = date;
                container.appendChild(heading);
                group = document.createElement('div');
                group.className = 'calendar-mobile-week-list-items';
                container.appendChild(group);
            }

            const entry = document.createElement(item.open ? 'button' : 'div');
            entry.className = 'calendar-mobile-week-list-item';
            entry.textContent = `${formatTime(item.start)}–${formatTime(item.end)} ${item.label}`;
            if (item.open) {
                entry.type = 'button';
                entry.addEventListener('click', item.open);
            }
            group.appendChild(entry);
        });
    }

    window.TrainerCalendarMobileWeek = { titleHtml, fitTitles, observeTitles, renderList };
}());
