(function () {
    'use strict';

    var config = window.TP_EDITOR_CONFIG;
    if (!config || !window.bootstrap) return;

    var state = {
        tree: Array.isArray(config.tree) ? config.tree : [],
        supplements: Array.isArray(config.supplements) ? config.supplements : []
    };

    var weeksRoot = document.getElementById('tpWeeks');
    var weeksEmpty = document.getElementById('tpWeeksEmpty');
    var indicator = document.getElementById('tpSaveIndicator');
    var indicatorTimer = null;
    var sortables = [];

    // ------------------------------------------------------------
    // Pomocné funkce
    // ------------------------------------------------------------

    function el(tag, className, text) {
        var node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined && text !== null) node.textContent = text;
        return node;
    }

    function showIndicator(type) {
        if (!indicator) return;
        clearTimeout(indicatorTimer);
        indicator.classList.remove('alert-info', 'alert-success', 'alert-danger');
        if (type === 'saving') {
            indicator.classList.add('alert-info');
            indicator.innerHTML = '<i class="fas fa-circle-notch fa-spin me-1"></i>Ukládám…';
        } else if (type === 'saved') {
            indicator.classList.add('alert-success');
            indicator.innerHTML = '<i class="fas fa-check me-1"></i>Uloženo';
            indicatorTimer = setTimeout(function () { indicator.style.display = 'none'; }, 1800);
        } else {
            indicator.classList.add('alert-danger');
            indicator.innerHTML = '<i class="fas fa-triangle-exclamation me-1"></i>Chyba při ukládání';
            indicatorTimer = setTimeout(function () { indicator.style.display = 'none'; }, 5000);
        }
        indicator.style.display = 'block';
    }

    function api(action, payload) {
        showIndicator('saving');
        var body = Object.assign({}, payload || {}, {
            action: action,
            csrf_token: config.csrfToken
        });
        return fetch(config.apiUrl, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
            credentials: 'same-origin',
            body: JSON.stringify(body)
        }).then(function (response) {
            return response.json().catch(function () { return {}; }).then(function (data) {
                if (!response.ok || !data || data.success !== true) {
                    var message = (data && data.error) ? data.error : 'Operaci se nepodařilo dokončit.';
                    throw new Error(message);
                }
                showIndicator('saved');
                if (Array.isArray(data.tree)) {
                    state.tree = data.tree;
                    renderWeeks();
                }
                if (Object.prototype.hasOwnProperty.call(data, 'valid_to')) {
                    document.getElementById('tpValidTo').value = data.valid_to || '';
                }
                if (Array.isArray(data.supplements)) {
                    state.supplements = data.supplements;
                    renderSupplements();
                }
                if (typeof data.completion_percent === 'number') {
                    var completionProgress = document.getElementById('tpCompletionProgress');
                    if (completionProgress) {
                        completionProgress.textContent = String(data.completion_percent) + '% hotovo';
                    }
                    var planReadiness = document.getElementById('tpPlanReadiness');
                    if (planReadiness && planReadiness.dataset.sent !== '1' && planReadiness.dataset.template !== '1') {
                        planReadiness.textContent = data.completion_percent >= 100
                            ? 'Připraveno k odeslání'
                            : 'Rozpracovaný';
                    }
                }
                return data;
            });
        }).catch(function (error) {
            showIndicator('error');
            if (error && error.message) {
                console.error('Training plan editor:', error.message);
            }
            throw error;
        });
    }

    function debounce(fn, delay) {
        var timer = null;
        var debounced = function () {
            var args = arguments;
            var ctx = this;
            clearTimeout(timer);
            timer = setTimeout(function () { fn.apply(ctx, args); }, delay);
        };
        debounced.cancel = function () {
            clearTimeout(timer);
            timer = null;
        };
        return debounced;
    }

    function photoUrl(photoPath) {
        if (!photoPath) return '';
        var storedPath = String(photoPath);
        var uploadedPhotoPrefix = 'uploads-exercises:';
        if (storedPath.indexOf(uploadedPhotoPrefix) === 0) {
            var uploadedFilename = storedPath.slice(uploadedPhotoPrefix.length);
            return /^[A-Za-z0-9_-]+\.(?:jpe?g|png|gif|webp)$/i.test(uploadedFilename)
                ? config.uploadExerciseImageBaseUrl + encodeURIComponent(uploadedFilename)
                : '';
        }
        var parts = storedPath.split('/');
        if (parts.length !== 2) return '';
        return config.imageBaseUrl + encodeURIComponent(parts[0]) + '/' + encodeURIComponent(parts[1]);
    }

    function findDay(dayId) {
        for (var w = 0; w < state.tree.length; w++) {
            var days = state.tree[w].days || [];
            for (var d = 0; d < days.length; d++) {
                if (days[d].id === dayId) return { week: state.tree[w], day: days[d] };
            }
        }
        return null;
    }

    function findActivity(activityId) {
        for (var w = 0; w < state.tree.length; w++) {
            var days = state.tree[w].days || [];
            for (var d = 0; d < days.length; d++) {
                var activities = days[d].activities || [];
                for (var a = 0; a < activities.length; a++) {
                    if (activities[a].id === activityId) {
                        return { week: state.tree[w], day: days[d], activity: activities[a] };
                    }
                }
            }
        }
        return null;
    }

    function findExercise(exerciseId) {
        for (var w = 0; w < state.tree.length; w++) {
            var days = state.tree[w].days || [];
            for (var d = 0; d < days.length; d++) {
                var activities = days[d].activities || [];
                for (var a = 0; a < activities.length; a++) {
                    var exercises = activities[a].exercises || [];
                    for (var e = 0; e < exercises.length; e++) {
                        if (exercises[e].id === exerciseId) {
                            return { activity: activities[a], exercise: exercises[e] };
                        }
                    }
                }
            }
        }
        return null;
    }

    // ------------------------------------------------------------
    // Vykreslení týdnů
    // ------------------------------------------------------------

    function exerciseParamBadges(exercise) {
        var wrap = el('div', 'd-flex flex-wrap gap-1 mt-1');
        var params = [
            ['sets', 'série'],
            ['reps', 'opak.'],
            ['weight', 'kg'],
            ['duration', 's'],
            ['distance', ''],
            ['rest_pause', 'pauza'],
            ['tempo', 'tempo'],
            ['rpe', 'RPE']
        ];
        params.forEach(function (param) {
            var value = exercise[param[0]];
            if (value === null || value === undefined || String(value).trim() === '') return;
            var label;
            if (param[0] === 'sets') label = value + ' sérií';
            else if (param[0] === 'reps') label = value + ' opak.';
            else if (param[0] === 'weight') label = value + (/[a-zA-Z%]/.test(value) ? '' : ' kg');
            else if (param[0] === 'duration') label = value + (/[a-zA-Z]/.test(value) ? '' : ' s');
            else if (param[0] === 'distance') label = String(value);
            else if (param[0] === 'rest_pause') label = 'pauza ' + value;
            else if (param[0] === 'tempo') label = 'tempo ' + value;
            else label = /rpe/i.test(String(value)) ? String(value) : 'RPE ' + value;
            wrap.appendChild(el('span', 'badge bg-light text-dark border tp-param-badge', label));
        });
        return wrap;
    }

    function renderExerciseRow(exercise) {
        var li = el('li', 'list-group-item px-2 py-2 tp-exercise-row d-flex gap-2 align-items-start');
        li.dataset.exerciseId = exercise.id;

        var handle = el('span', 'text-muted mt-1 tp-drag-handle');
        handle.innerHTML = '<i class="fas fa-grip-vertical"></i>';
        handle.title = 'Přetažením změníte pořadí nebo přesunete cvik do jiné aktivity';
        li.appendChild(handle);

        var url = photoUrl(exercise.photo_path);
        if (url) {
            var img = document.createElement('img');
            img.src = url;
            img.alt = '';
            img.loading = 'lazy';
            img.className = 'rounded border tp-exercise-photo flex-shrink-0';
            img.onerror = function () { img.remove(); };
            li.appendChild(img);
        }

        var body = el('div', 'flex-grow-1');
        body.appendChild(el('div', 'fw-semibold small', exercise.name));
        body.appendChild(exerciseParamBadges(exercise));
        if (exercise.note) {
            body.appendChild(el('div', 'small text-muted fst-italic mt-1', exercise.note));
        }
        li.appendChild(body);

        var buttons = el('div', 'd-flex flex-column gap-1 flex-shrink-0');
        var editButton = el('button', 'btn btn-sm btn-outline-secondary py-0 px-1');
        editButton.type = 'button';
        editButton.innerHTML = '<i class="fas fa-pen fa-xs"></i>';
        editButton.title = 'Upravit cvik';
        editButton.addEventListener('click', function () { openExerciseModal(exercise.activity_id, exercise); });
        buttons.appendChild(editButton);

        var deleteButton = el('button', 'btn btn-sm btn-outline-danger py-0 px-1');
        deleteButton.type = 'button';
        deleteButton.innerHTML = '<i class="fas fa-trash fa-xs"></i>';
        deleteButton.title = 'Smazat cvik';
        deleteButton.addEventListener('click', function () {
            if (confirm('Opravdu smazat cvik „' + exercise.name + '“?')) {
                api('delete_exercise', { exercise_id: exercise.id });
            }
        });
        buttons.appendChild(deleteButton);
        li.appendChild(buttons);

        return li;
    }

    function renderActivityCard(activity, dayActivities) {
        var card = el('div', 'card tp-activity-card mb-2 shadow-sm');
        var header = el('div', 'card-header bg-white d-flex justify-content-between align-items-start gap-1 px-2 py-2');

        var titleWrap = el('div', 'flex-grow-1');
        var title = el('div', 'fw-bold small', activity.name);
        titleWrap.appendChild(title);
        var meta = [];
        if (activity.activity_type_name) meta.push(activity.activity_type_name);
        if (activity.duration) meta.push(activity.duration);
        if (activity.intensity) meta.push(activity.intensity);
        if (meta.length) titleWrap.appendChild(el('div', 'small text-muted', meta.join(' · ')));
        header.appendChild(titleWrap);

        var buttons = el('div', 'd-flex gap-1 flex-shrink-0');
        var index = dayActivities.indexOf(activity);

        if (dayActivities.length > 1) {
            var upButton = el('button', 'btn btn-sm btn-outline-secondary py-0 px-1');
            upButton.type = 'button';
            upButton.disabled = index === 0;
            upButton.innerHTML = '<i class="fas fa-arrow-up fa-xs"></i>';
            upButton.title = 'Posunout výše';
            upButton.addEventListener('click', function () { api('move_activity', { activity_id: activity.id, direction: 'up' }); });
            buttons.appendChild(upButton);

            var downButton = el('button', 'btn btn-sm btn-outline-secondary py-0 px-1');
            downButton.type = 'button';
            downButton.disabled = index === dayActivities.length - 1;
            downButton.innerHTML = '<i class="fas fa-arrow-down fa-xs"></i>';
            downButton.title = 'Posunout níže';
            downButton.addEventListener('click', function () { api('move_activity', { activity_id: activity.id, direction: 'down' }); });
            buttons.appendChild(downButton);
        }

        var editButton = el('button', 'btn btn-sm btn-outline-secondary py-0 px-1');
        editButton.type = 'button';
        editButton.innerHTML = '<i class="fas fa-pen fa-xs"></i>';
        editButton.title = 'Upravit aktivitu';
        editButton.addEventListener('click', function () { openActivityModal(activity.day_id, activity); });
        buttons.appendChild(editButton);

        var deleteButton = el('button', 'btn btn-sm btn-outline-danger py-0 px-1');
        deleteButton.type = 'button';
        deleteButton.innerHTML = '<i class="fas fa-trash fa-xs"></i>';
        deleteButton.title = 'Smazat aktivitu';
        deleteButton.addEventListener('click', function () {
            if (confirm('Opravdu smazat aktivitu „' + activity.name + '“ včetně všech cviků?')) {
                api('delete_activity', { activity_id: activity.id });
            }
        });
        buttons.appendChild(deleteButton);
        header.appendChild(buttons);
        card.appendChild(header);

        var body = el('div', 'card-body p-2');
        if (activity.description) {
            body.appendChild(el('div', 'small text-muted mb-2', activity.description));
        }

        var list = el('ul', 'list-group list-group-flush tp-exercise-list mb-2');
        list.dataset.activityId = activity.id;
        (activity.exercises || []).forEach(function (exercise) {
            list.appendChild(renderExerciseRow(exercise));
        });
        body.appendChild(list);

        var addExerciseButton = el('button', 'btn btn-sm btn-outline-warning text-dark w-100 fw-bold');
        addExerciseButton.type = 'button';
        addExerciseButton.innerHTML = '<i class="fas fa-plus me-1"></i>Přidat cvik';
        addExerciseButton.addEventListener('click', function () { openExerciseModal(activity.id, null); });
        body.appendChild(addExerciseButton);

        if (activity.note) {
            body.appendChild(el('div', 'small fst-italic text-muted mt-2', 'Poznámka: ' + activity.note));
        }
        card.appendChild(body);

        return card;
    }

    function renderDayCard(day, week) {
        var card = el('div', 'card tp-day-card shadow-sm' + (day.is_rest ? ' tp-rest' : ''));

        var header = el('div', 'card-header d-flex justify-content-between align-items-center px-2 py-2 bg-light');
        var dayText = config.dayNames[day.weekday] || ('Den ' + day.weekday);
        if (day.date_label) dayText += ' · ' + day.date_label;
        if (day.in_period === false) dayText += ' (mimo platnost)';
        var dayLabel = el('span', 'fw-bold small', dayText);
        header.appendChild(dayLabel);

        var buttons = el('div', 'd-flex gap-1');
        var restButton = el('button', 'btn btn-sm py-0 px-1 ' + (day.is_rest ? 'btn-warning' : 'btn-outline-secondary'));
        restButton.type = 'button';
        restButton.innerHTML = '<i class="fas fa-mug-hot fa-xs"></i>';
        restButton.title = day.is_rest ? 'Upravit odpočinkový den' : 'Označit jako odpočinkový den';
        restButton.addEventListener('click', function () { openRestModal(day); });
        buttons.appendChild(restButton);

        var copyButton = el('button', 'btn btn-sm btn-outline-secondary py-0 px-1');
        copyButton.type = 'button';
        copyButton.innerHTML = '<i class="fas fa-copy fa-xs"></i>';
        copyButton.title = 'Kopírovat obsah dne do jiného dne';
        copyButton.addEventListener('click', function () { openCopyDayModal(day, week); });
        buttons.appendChild(copyButton);

        var repeatTargetCount = state.tree.reduce(function (count, candidateWeek) {
            if (candidateWeek.position <= week.position) return count;
            return count + ((candidateWeek.days || []).some(function (candidateDay) {
                return candidateDay.weekday === day.weekday;
            }) ? 1 : 0);
        }, 0);
        if (repeatTargetCount > 0) {
            var repeatButton = el('button', 'btn btn-sm btn-outline-primary py-0 px-1');
            repeatButton.type = 'button';
            repeatButton.innerHTML = '<i class="fas fa-repeat fa-xs"></i>';
            repeatButton.title = 'Opakovat tento den v následujících týdnech (' + repeatTargetCount + ')';
            repeatButton.setAttribute('aria-label', repeatButton.title);
            repeatButton.addEventListener('click', function () {
                if (!confirm('Obsah tohoto dne včetně tréninků a cviků přepíše stejný den ve všech následujících týdnech (počet: '
                    + repeatTargetCount + '). Pokračovat?')) {
                    return;
                }
                api('repeat_day', { day_id: day.id }).then(function (result) {
                    if (indicator && result.copied_days) {
                        indicator.textContent = 'Opakování dne bylo vytvořeno v ' + result.copied_days + ' týdnech.';
                    }
                }).catch(function () {});
            });
            buttons.appendChild(repeatButton);
        }
        header.appendChild(buttons);
        card.appendChild(header);

        var body = el('div', 'card-body p-2');

        if (day.is_rest) {
            var rest = el('div', 'text-center py-2');
            rest.innerHTML = '<div class="fs-4">😴</div><div class="fw-bold small text-uppercase">Odpočinek</div>';
            if (day.rest_note) {
                rest.appendChild(el('div', 'small text-muted mt-1', day.rest_note));
            }
            body.appendChild(rest);
        }

        (day.activities || []).forEach(function (activity) {
            body.appendChild(renderActivityCard(activity, day.activities));
        });

        if (!day.is_rest) {
            if (!(day.activities || []).length) {
                body.appendChild(el('div', 'small text-muted text-center py-2', 'Bez naplánované aktivity'));
            }
            var addButton = el('button', 'btn btn-sm btn-outline-dark w-100');
            addButton.type = 'button';
            addButton.innerHTML = '<i class="fas fa-plus me-1"></i>Přidat trénink';
            addButton.addEventListener('click', function () { openActivityModal(day.id, null); });
            body.appendChild(addButton);
        }

        card.appendChild(body);
        return card;
    }

    function renderWeekCard(week, index, total) {
        var card = el('div', 'card border-0 shadow-sm mb-4');

        var header = el('div', 'card-header bg-dark text-white d-flex flex-wrap justify-content-between align-items-center gap-2 tp-week-header');
        var weekLabel = week.position + '. týden';
        var periodLabel = week.period_label || '';
        if (periodLabel) weekLabel += ' · ' + periodLabel;
        header.appendChild(el('span', 'fw-bold', weekLabel));

        var completionLabel = el('label', 'form-check form-check-inline text-white small mb-0');
        var completionCheckbox = document.createElement('input');
        completionCheckbox.type = 'checkbox';
        completionCheckbox.className = 'form-check-input tp-week-completion-toggle';
        completionCheckbox.checked = Number(week.is_complete) === 1;
        completionCheckbox.setAttribute('aria-label', 'Označit ' + weekLabel + ' jako hotový');
        completionCheckbox.addEventListener('change', function () {
            var previousValue = Number(week.is_complete) === 1;
            completionCheckbox.disabled = true;
            api('set_week_completion', {
                week_id: week.id,
                completed: completionCheckbox.checked
            }).catch(function () {
                completionCheckbox.checked = previousValue;
            }).finally(function () {
                completionCheckbox.disabled = false;
            });
        });
        completionLabel.appendChild(completionCheckbox);
        completionLabel.appendChild(el('span', 'form-check-label', 'Hotovo'));
        header.appendChild(completionLabel);

        var buttons = el('div', 'd-flex gap-1 flex-wrap tp-week-actions');

        var upButton = el('button', 'btn btn-sm btn-outline-light tp-week-icon-action');
        upButton.type = 'button';
        upButton.disabled = index === 0;
        upButton.innerHTML = '<i class="fas fa-arrow-up"></i>';
        upButton.title = 'Posunout týden výše';
        upButton.addEventListener('click', function () { api('move_week', { week_id: week.id, direction: 'up' }); });
        buttons.appendChild(upButton);

        var downButton = el('button', 'btn btn-sm btn-outline-light tp-week-icon-action');
        downButton.type = 'button';
        downButton.disabled = index === total - 1;
        downButton.innerHTML = '<i class="fas fa-arrow-down"></i>';
        downButton.title = 'Posunout týden níže';
        downButton.addEventListener('click', function () { api('move_week', { week_id: week.id, direction: 'down' }); });
        buttons.appendChild(downButton);

        var copyButton = el('button', 'btn btn-sm btn-outline-light tp-week-copy-action');
        copyButton.type = 'button';
        copyButton.innerHTML = '<i class="fas fa-copy me-1"></i>Kopírovat týden';
        copyButton.title = 'Přidat kopii týdne na konec nebo jí nahradit jiný týden';
        copyButton.addEventListener('click', function () { openCopyWeekModal(week); });
        buttons.appendChild(copyButton);

        var deleteButton = el('button', 'btn btn-sm btn-outline-danger tp-week-icon-action');
        deleteButton.type = 'button';
        deleteButton.innerHTML = '<i class="fas fa-trash"></i>';
        deleteButton.title = 'Smazat týden';
        deleteButton.addEventListener('click', function () {
            if (confirm('Opravdu smazat ' + week.position + '. týden včetně všech aktivit a cviků?')) {
                api('delete_week', { week_id: week.id });
            }
        });
        buttons.appendChild(deleteButton);
        header.appendChild(buttons);
        card.appendChild(header);

        var body = el('div', 'card-body');

        var noteWrap = el('div', 'mb-3');
        var noteInput = document.createElement('input');
        noteInput.type = 'text';
        noteInput.className = 'form-control form-control-sm';
        noteInput.placeholder = 'Poznámka k týdnu (např. deload, zvýšení zátěže…)';
        noteInput.maxLength = 500;
        noteInput.value = week.note || '';
        noteInput.addEventListener('input', debounce(function () {
            week.note = noteInput.value;
            api('save_week_note', { week_id: week.id, note: noteInput.value });
        }, 900));
        noteWrap.appendChild(noteInput);
        body.appendChild(noteWrap);

        var daysGrid = el('div', 'tp-week-days');
        (week.days || []).forEach(function (day) {
            daysGrid.appendChild(renderDayCard(day, week));
        });
        body.appendChild(daysGrid);
        card.appendChild(body);

        return card;
    }

    function renderWeeks() {
        sortables.forEach(function (sortable) { sortable.destroy(); });
        sortables = [];
        weeksRoot.replaceChildren();

        weeksEmpty.classList.toggle('d-none', state.tree.length > 0);

        state.tree.forEach(function (week, index) {
            weeksRoot.appendChild(renderWeekCard(week, index, state.tree.length));
        });

        if (window.Sortable) {
            weeksRoot.querySelectorAll('.tp-exercise-list').forEach(function (list) {
                sortables.push(new Sortable(list, {
                    group: 'tp-exercises',
                    handle: '.tp-drag-handle',
                    animation: 150,
                    onEnd: function (event) {
                        var exerciseId = parseInt(event.item.dataset.exerciseId, 10);
                        var fromActivityId = parseInt(event.from.dataset.activityId, 10);
                        var toActivityId = parseInt(event.to.dataset.activityId, 10);
                        var orderedIds = Array.prototype.map.call(
                            event.to.querySelectorAll('.tp-exercise-row'),
                            function (row) { return parseInt(row.dataset.exerciseId, 10); }
                        );
                        if (fromActivityId === toActivityId) {
                            api('reorder_exercises', { activity_id: toActivityId, exercise_ids: orderedIds });
                        } else {
                            api('move_exercise', { exercise_id: exerciseId, target_activity_id: toActivityId })
                                .then(function () {
                                    return api('reorder_exercises', { activity_id: toActivityId, exercise_ids: orderedIds });
                                })
                                .catch(function () { renderWeeks(); });
                        }
                    }
                }));
            });
        }
    }

    // ------------------------------------------------------------
    // Modaly – aktivita, cvik, odpočinek, kopie dne
    // ------------------------------------------------------------

    var activityModal = bootstrap.Modal.getOrCreateInstance(document.getElementById('tpActivityModal'));
    var exerciseModal = bootstrap.Modal.getOrCreateInstance(document.getElementById('tpExerciseModal'));
    var restModal = bootstrap.Modal.getOrCreateInstance(document.getElementById('tpRestModal'));
    var copyDayModal = bootstrap.Modal.getOrCreateInstance(document.getElementById('tpCopyDayModal'));
    var copyWeekModal = bootstrap.Modal.getOrCreateInstance(document.getElementById('tpCopyWeekModal'));
    var supplementModal = bootstrap.Modal.getOrCreateInstance(document.getElementById('tpSupplementModal'));

    function openActivityModal(dayId, activity) {
        document.getElementById('tpActivityModalTitle').innerHTML =
            '<i class="fas fa-person-running me-2 text-warning"></i>' + (activity ? 'Upravit trénink' : 'Nový trénink');
        document.getElementById('tpActivityId').value = activity ? activity.id : '';
        document.getElementById('tpActivityDayId').value = dayId;
        document.getElementById('tpActivityName').value = activity ? activity.name : '';
        document.getElementById('tpActivityType').value = activity && activity.activity_type_id ? activity.activity_type_id : '0';
        document.getElementById('tpActivityDescription').value = activity && activity.description ? activity.description : '';
        document.getElementById('tpActivityDuration').value = activity && activity.duration ? activity.duration : '';
        document.getElementById('tpActivityIntensity').value = activity && activity.intensity ? activity.intensity : '';
        document.getElementById('tpActivityNote').value = activity && activity.note ? activity.note : '';
        activityModal.show();
    }

    document.getElementById('tpActivityForm').addEventListener('submit', function (event) {
        event.preventDefault();
        var activityId = parseInt(document.getElementById('tpActivityId').value, 10) || 0;
        var payload = {
            name: document.getElementById('tpActivityName').value,
            activity_type_id: parseInt(document.getElementById('tpActivityType').value, 10) || 0,
            description: document.getElementById('tpActivityDescription').value,
            duration: document.getElementById('tpActivityDuration').value,
            intensity: document.getElementById('tpActivityIntensity').value,
            note: document.getElementById('tpActivityNote').value
        };
        var request;
        if (activityId > 0) {
            payload.activity_id = activityId;
            request = api('update_activity', payload);
        } else {
            payload.day_id = parseInt(document.getElementById('tpActivityDayId').value, 10);
            request = api('add_activity', payload);
        }
        request.then(function () { activityModal.hide(); }).catch(function () {});
    });

    function setExercisePhoto(photoPath) {
        document.getElementById('tpExercisePhotoPath').value = photoPath || '';
        var preview = document.getElementById('tpExercisePhotoPreview');
        var url = photoUrl(photoPath);
        if (url) {
            preview.src = url;
            preview.classList.remove('d-none');
        } else {
            preview.src = '';
            preview.classList.add('d-none');
        }
    }

    function openExerciseModal(activityId, exercise) {
        document.getElementById('tpExerciseModalTitle').innerHTML =
            '<i class="fas fa-dumbbell me-2 text-warning"></i>' + (exercise ? 'Upravit cvik' : 'Nový cvik');
        document.getElementById('tpExerciseId').value = exercise ? exercise.id : '';
        document.getElementById('tpExerciseActivityId').value = activityId;
        document.getElementById('tpExerciseName').value = exercise ? exercise.name : '';
        document.getElementById('tpExerciseCatalogId').value = exercise && exercise.catalog_exercise_id ? exercise.catalog_exercise_id : '';
        document.getElementById('tpExerciseDescription').value = exercise && exercise.description ? exercise.description : '';
        document.getElementById('tpExerciseSets').value = exercise && exercise.sets ? exercise.sets : '';
        document.getElementById('tpExerciseReps').value = exercise && exercise.reps ? exercise.reps : '';
        document.getElementById('tpExerciseWeight').value = exercise && exercise.weight ? exercise.weight : '';
        document.getElementById('tpExerciseDuration').value = exercise && exercise.duration ? exercise.duration : '';
        document.getElementById('tpExerciseDistance').value = exercise && exercise.distance ? exercise.distance : '';
        document.getElementById('tpExerciseRest').value = exercise && exercise.rest_pause ? exercise.rest_pause : '';
        document.getElementById('tpExerciseTempo').value = exercise && exercise.tempo ? exercise.tempo : '';
        document.getElementById('tpExerciseRpe').value = exercise && exercise.rpe ? exercise.rpe : '';
        document.getElementById('tpExerciseNote').value = exercise && exercise.note ? exercise.note : '';
        setExercisePhoto(exercise ? exercise.photo_path : '');
        updateCatalogInfo();
        exerciseModal.show();
    }

    function updateCatalogInfo() {
        var info = document.getElementById('tpExerciseCatalogInfo');
        var catalogId = document.getElementById('tpExerciseCatalogId').value;
        info.textContent = catalogId
            ? 'Cvik převzat z databáze cviků.'
            : '';
    }

    document.getElementById('tpExerciseForm').addEventListener('submit', function (event) {
        event.preventDefault();
        var exerciseId = parseInt(document.getElementById('tpExerciseId').value, 10) || 0;
        var payload = {
            name: document.getElementById('tpExerciseName').value,
            catalog_exercise_id: document.getElementById('tpExerciseCatalogId').value,
            photo_path: document.getElementById('tpExercisePhotoPath').value,
            description: document.getElementById('tpExerciseDescription').value,
            sets: document.getElementById('tpExerciseSets').value,
            reps: document.getElementById('tpExerciseReps').value,
            weight: document.getElementById('tpExerciseWeight').value,
            duration: document.getElementById('tpExerciseDuration').value,
            distance: document.getElementById('tpExerciseDistance').value,
            rest_pause: document.getElementById('tpExerciseRest').value,
            tempo: document.getElementById('tpExerciseTempo').value,
            rpe: document.getElementById('tpExerciseRpe').value,
            note: document.getElementById('tpExerciseNote').value
        };
        var request;
        if (exerciseId > 0) {
            payload.exercise_id = exerciseId;
            request = api('update_exercise', payload);
        } else {
            payload.activity_id = parseInt(document.getElementById('tpExerciseActivityId').value, 10);
            request = api('add_exercise', payload);
        }
        request.then(function () { exerciseModal.hide(); }).catch(function () {});
    });

    // Výběr z Databáze cviků
    document.addEventListener('exercise-database:selected', function (event) {
        var detail = event.detail || {};
        var exercise = detail.exercise;
        if (!exercise) return;

        var nameCs = typeof exercise.nameCs === 'string' ? exercise.nameCs.trim() : '';
        document.getElementById('tpExerciseName').value = nameCs || exercise.name || '';
        document.getElementById('tpExerciseCatalogId').value = exercise.id || '';

        var instructions = Array.isArray(exercise.instructionsCs) && exercise.instructionsCs.length
            ? exercise.instructionsCs
            : (Array.isArray(exercise.instructions) ? exercise.instructions : []);
        document.getElementById('tpExerciseDescription').value = instructions.join('\n');

        var image = exercise.sourceType === 'app' && exercise.photo
            ? 'uploads-exercises:' + exercise.photo
            : (Array.isArray(exercise.images) && exercise.images.length ? exercise.images[0] : '');
        setExercisePhoto(image);
        updateCatalogInfo();

        // Picker zavřel své okno – znovu zobrazit modal cviku.
        setTimeout(function () { exerciseModal.show(); }, 250);
    });

    function openRestModal(day) {
        document.getElementById('tpRestDayId').value = day.id;
        document.getElementById('tpRestIsRest').checked = !!day.is_rest;
        document.getElementById('tpRestNote').value = day.rest_note || '';
        restModal.show();
    }

    document.getElementById('tpRestForm').addEventListener('submit', function (event) {
        event.preventDefault();
        api('update_day', {
            day_id: parseInt(document.getElementById('tpRestDayId').value, 10),
            is_rest: document.getElementById('tpRestIsRest').checked ? 1 : 0,
            rest_note: document.getElementById('tpRestNote').value
        }).then(function () { restModal.hide(); }).catch(function () {});
    });

    function openCopyDayModal(day, week) {
        document.getElementById('tpCopyDaySourceId').value = day.id;
        document.getElementById('tpCopyDaySourceLabel').textContent =
            'Zdroj: ' + week.position + '. týden – ' + (config.dayNames[day.weekday] || '')
            + (day.date_label ? ' · ' + day.date_label : '');

        var targets = document.getElementById('tpCopyDayTargets');
        var error = document.getElementById('tpCopyDayError');
        targets.replaceChildren();
        error.classList.add('d-none');
        var targetCount = 0;
        state.tree.forEach(function (treeWeek) {
            var weekGroup = el('fieldset', 'border rounded p-2 mb-2');
            var weekLabel = treeWeek.position + '. týden';
            if (treeWeek.period_label) weekLabel += ' · ' + treeWeek.period_label;
            weekGroup.appendChild(el('legend', 'float-none w-auto px-1 small fw-bold mb-0', weekLabel));

            (treeWeek.days || []).forEach(function (treeDay) {
                if (treeDay.id === day.id) return;
                var checkboxId = 'tpCopyDayTarget-' + treeDay.id;
                var checkboxWrap = el('div', 'form-check');
                var checkbox = document.createElement('input');
                checkbox.type = 'checkbox';
                checkbox.className = 'form-check-input';
                checkbox.id = checkboxId;
                checkbox.value = treeDay.id;
                checkbox.addEventListener('change', function () {
                    if (checkbox.checked) error.classList.add('d-none');
                });
                var label = el('label', 'form-check-label', (config.dayNames[treeDay.weekday] || 'Den ' + treeDay.weekday)
                    + (treeDay.date_label ? ' · ' + treeDay.date_label : '')
                    + (treeDay.in_period === false ? ' (mimo platnost)' : ''));
                label.htmlFor = checkboxId;
                checkboxWrap.appendChild(checkbox);
                checkboxWrap.appendChild(label);
                weekGroup.appendChild(checkboxWrap);
                targetCount++;
            });
            if (weekGroup.querySelector('input')) targets.appendChild(weekGroup);
        });
        if (targetCount === 0) {
            targets.appendChild(el('div', 'small text-muted', 'V plánu není žádný další den, do kterého by šlo kopírovat.'));
        }
        document.getElementById('tpCopyDaySubmit').disabled = targetCount === 0;
        copyDayModal.show();
    }

    function updateCopyWeekMode() {
        var replaceMode = document.getElementById('tpCopyWeekModeReplace').checked;
        var targetWrap = document.getElementById('tpCopyWeekTargetWrap');
        var targetSelect = document.getElementById('tpCopyWeekTarget');
        targetWrap.classList.toggle('d-none', !replaceMode);
        targetSelect.required = replaceMode;
        document.getElementById('tpCopyWeekModeHelp').textContent = replaceMode
            ? 'Rozpis a poznámka cílového týdne budou přepsány. Jeho termín zůstane zachován a týden se označí jako nepřipravený.'
            : 'Kopie se přidá na konec a konec platnosti plánu se prodlouží o 7 dní.';
    }

    function openCopyWeekModal(week) {
        document.getElementById('tpCopyWeekSourceId').value = week.id;
        var sourceLabel = week.position + '. týden';
        if (week.period_label) sourceLabel += ' · ' + week.period_label;
        document.getElementById('tpCopyWeekSourceLabel').textContent = 'Zdroj: ' + sourceLabel;

        var select = document.getElementById('tpCopyWeekTarget');
        select.replaceChildren();
        var targetCount = 0;
        state.tree.forEach(function (treeWeek) {
            if (Number(treeWeek.id) === Number(week.id)) return;
            var label = treeWeek.position + '. týden';
            if (treeWeek.period_label) label += ' · ' + treeWeek.period_label;
            select.appendChild(new Option(label, treeWeek.id));
            targetCount++;
        });

        var appendMode = document.getElementById('tpCopyWeekModeAppend');
        var replaceMode = document.getElementById('tpCopyWeekModeReplace');
        appendMode.checked = true;
        replaceMode.checked = false;
        replaceMode.disabled = targetCount === 0;
        updateCopyWeekMode();
        copyWeekModal.show();
    }

    [document.getElementById('tpCopyWeekModeAppend'), document.getElementById('tpCopyWeekModeReplace')]
        .forEach(function (radio) {
            radio.addEventListener('change', updateCopyWeekMode);
        });

    document.getElementById('tpCopyWeekForm').addEventListener('submit', function (event) {
        event.preventDefault();
        var mode = document.getElementById('tpCopyWeekModeReplace').checked ? 'replace' : 'append';
        var payload = {
            week_id: parseInt(document.getElementById('tpCopyWeekSourceId').value, 10),
            mode: mode
        };
        if (mode === 'replace') {
            payload.target_week_id = parseInt(document.getElementById('tpCopyWeekTarget').value, 10);
        }
        api('copy_week', payload).then(function () { copyWeekModal.hide(); }).catch(function () {});
    });

    document.getElementById('tpCopyDayForm').addEventListener('submit', function (event) {
        event.preventDefault();
        var selectedTargets = Array.prototype.map.call(
            document.querySelectorAll('#tpCopyDayTargets input[type="checkbox"]:checked'),
            function (checkbox) { return parseInt(checkbox.value, 10); }
        );
        if (!selectedTargets.length) {
            document.getElementById('tpCopyDayError').classList.remove('d-none');
            return;
        }
        api('copy_day', {
            day_id: parseInt(document.getElementById('tpCopyDaySourceId').value, 10),
            target_day_ids: selectedTargets
        }).then(function (result) {
            copyDayModal.hide();
            if (indicator && result.copied_days) {
                indicator.textContent = 'Obsah dne byl zkopírován do ' + result.copied_days + ' dnů.';
            }
        }).catch(function () {});
    });

    // ------------------------------------------------------------
    // Týdny – přidání
    // ------------------------------------------------------------

    document.getElementById('tpAddWeek').addEventListener('click', function () {
        api('add_week', { plan_id: config.planId });
    });

    // ------------------------------------------------------------
    // Suplementace
    // ------------------------------------------------------------

    function renderSupplements() {
        var table = document.getElementById('tpSupplementsTable');
        var body = document.getElementById('tpSupplementsBody');
        var empty = document.getElementById('tpSupplementsEmpty');
        body.replaceChildren();

        table.classList.toggle('d-none', !state.supplements.length);
        empty.classList.toggle('d-none', !!state.supplements.length);

        state.supplements.forEach(function (supplement) {
            var tr = document.createElement('tr');

            var nameTd = el('td');
            nameTd.appendChild(el('div', 'fw-semibold', supplement.name));
            if (supplement.note) nameTd.appendChild(el('div', 'small text-muted', supplement.note));
            tr.appendChild(nameTd);

            tr.appendChild(el('td', 'small', [supplement.amount, supplement.unit].filter(Boolean).join(' ') || '–'));
            tr.appendChild(el('td', 'small', supplement.time_of_day || '–'));
            tr.appendChild(el('td', 'small', supplement.training_relation || '–'));
            tr.appendChild(el('td', 'small', supplement.duration || '–'));

            var actionsTd = el('td', 'text-end text-nowrap');
            var editButton = el('button', 'btn btn-sm btn-outline-secondary me-1');
            editButton.type = 'button';
            editButton.innerHTML = '<i class="fas fa-pen fa-xs"></i>';
            editButton.title = 'Upravit';
            editButton.addEventListener('click', function () { openSupplementModal(supplement); });
            actionsTd.appendChild(editButton);

            var deleteButton = el('button', 'btn btn-sm btn-outline-danger');
            deleteButton.type = 'button';
            deleteButton.innerHTML = '<i class="fas fa-trash fa-xs"></i>';
            deleteButton.title = 'Smazat';
            deleteButton.addEventListener('click', function () {
                if (confirm('Opravdu smazat suplement „' + supplement.name + '“?')) {
                    api('delete_supplement', { supplement_id: supplement.id });
                }
            });
            actionsTd.appendChild(deleteButton);
            tr.appendChild(actionsTd);

            body.appendChild(tr);
        });
    }

    function openSupplementModal(supplement) {
        document.getElementById('tpSupplementId').value = supplement ? supplement.id : '';
        document.getElementById('tpSupplementName').value = supplement ? supplement.name : '';
        document.getElementById('tpSupplementAmount').value = supplement && supplement.amount ? supplement.amount : '';
        document.getElementById('tpSupplementUnit').value = supplement && supplement.unit ? supplement.unit : '';
        document.getElementById('tpSupplementTime').value = supplement && supplement.time_of_day ? supplement.time_of_day : '';
        document.getElementById('tpSupplementRelation').value = supplement && supplement.training_relation ? supplement.training_relation : '';
        document.getElementById('tpSupplementDuration').value = supplement && supplement.duration ? supplement.duration : '';
        document.getElementById('tpSupplementNote').value = supplement && supplement.note ? supplement.note : '';
        supplementModal.show();
    }

    document.getElementById('tpAddSupplement').addEventListener('click', function () {
        openSupplementModal(null);
    });

    document.getElementById('tpSupplementForm').addEventListener('submit', function (event) {
        event.preventDefault();
        var supplementId = parseInt(document.getElementById('tpSupplementId').value, 10) || 0;
        var payload = {
            name: document.getElementById('tpSupplementName').value,
            amount: document.getElementById('tpSupplementAmount').value,
            unit: document.getElementById('tpSupplementUnit').value,
            time_of_day: document.getElementById('tpSupplementTime').value,
            training_relation: document.getElementById('tpSupplementRelation').value,
            duration: document.getElementById('tpSupplementDuration').value,
            note: document.getElementById('tpSupplementNote').value
        };
        var request;
        if (supplementId > 0) {
            payload.supplement_id = supplementId;
            request = api('update_supplement', payload);
        } else {
            payload.plan_id = config.planId;
            request = api('add_supplement', payload);
        }
        request.then(function () { supplementModal.hide(); }).catch(function () {});
    });

    // ------------------------------------------------------------
    // Základní údaje – automatické ukládání
    // ------------------------------------------------------------

    var basicsForm = document.getElementById('tpBasicsForm');

    function saveBasics() {
        var goalIds = Array.prototype.map.call(
            basicsForm.querySelectorAll('.tp-goal:checked'),
            function (checkbox) { return parseInt(checkbox.value, 10); }
        );
        var name = document.getElementById('tpName').value.trim();
        if (name === '') return Promise.resolve();

        document.getElementById('tpPlanTitle').textContent = name;

        return api('save_basics', {
            plan_id: config.planId,
            name: name,
            valid_from: document.getElementById('tpValidFrom').value,
            valid_to: document.getElementById('tpValidTo').value,
            goal_ids: goalIds,
            athlete_first_name: document.getElementById('tpAthleteFirstName').value,
            athlete_last_name: document.getElementById('tpAthleteLastName').value,
            athlete_email: document.getElementById('tpAthleteEmail').value,
            athlete_phone: document.getElementById('tpAthletePhone').value,
            athlete_weight_kg: document.getElementById('tpAthleteWeight').value
        }).catch(function () {});
    }

    var saveBasicsDebounced = debounce(saveBasics, 900);
    basicsForm.addEventListener('input', function (event) {
        if (event.target.id !== 'tpAthleteSelect') saveBasicsDebounced();
    });
    basicsForm.addEventListener('change', function (event) {
        if (event.target.id !== 'tpAthleteSelect') saveBasicsDebounced();
    });
    basicsForm.addEventListener('submit', function (event) { event.preventDefault(); saveBasics(); });

    document.getElementById('tpAthleteSelect').addEventListener('change', function () {
        var athleteId = parseInt(this.value, 10) || 0;
        saveBasicsDebounced.cancel();
        saveBasics().then(function () {
            return api('assign_athlete', { plan_id: config.planId, athlete_id: athleteId });
        })
            .then(function (data) {
                var athlete = data.athlete || {};
                document.getElementById('tpAthleteFirstName').value = athlete.athlete_first_name || '';
                document.getElementById('tpAthleteLastName').value = athlete.athlete_last_name || '';
                document.getElementById('tpAthleteEmail').value = athlete.athlete_email || '';
                document.getElementById('tpAthletePhone').value = athlete.athlete_phone || '';
                document.getElementById('tpAthleteWeight').value = athlete.athlete_weight_kg !== null && athlete.athlete_weight_kg !== undefined
                    ? String(athlete.athlete_weight_kg)
                    : '';
            })
            .catch(function (error) {
                if (error && error.message) console.error('Training plan athlete assignment:', error.message);
            });
    });

    // ------------------------------------------------------------
    // Textové sekce – TinyMCE + prosté textarey
    // ------------------------------------------------------------

    function saveTextField(field, value) {
        api('save_texts', { plan_id: config.planId, field: field, value: value }).catch(function () {});
    }

    if (typeof tinymce !== 'undefined') {
        tinymce.init({
            selector: 'textarea.tp-rich-editor',
            menubar: false,
            branding: false,
            height: 220,
            plugins: ['lists', 'link', 'autolink'],
            toolbar: 'undo redo | bold italic underline | bullist numlist | link | removeformat',
            license_key: 'gpl',
            setup: function (editor) {
                var save = debounce(function () {
                    var field = editor.getElement().dataset.field;
                    if (field) saveTextField(field, editor.getContent());
                }, 1200);
                editor.on('input change undo redo', save);
                editor.on('blur', function () {
                    var field = editor.getElement().dataset.field;
                    if (field && editor.isDirty()) {
                        editor.save();
                        saveTextField(field, editor.getContent());
                        editor.setDirty(false);
                    }
                });
            }
        });
    } else {
        document.querySelectorAll('textarea.tp-rich-editor').forEach(function (textarea) {
            textarea.addEventListener('input', debounce(function () {
                saveTextField(textarea.dataset.field, textarea.value);
            }, 1200));
        });
    }

    document.querySelectorAll('.tp-plain-autosave').forEach(function (textarea) {
        textarea.addEventListener('input', debounce(function () {
            saveTextField(textarea.dataset.field, textarea.value);
        }, 1200));
    });

    document.querySelectorAll('.tp-completion-toggle').forEach(function (checkbox) {
        checkbox.addEventListener('change', function () {
            var sectionId = checkbox.dataset.sectionId;
            var previousValue = !!(config.completionState && config.completionState[sectionId]);
            var completed = checkbox.checked;
            checkbox.disabled = true;

            api('set_completion_section', {
                plan_id: config.planId,
                section_id: sectionId,
                completed: completed
            }).then(function (data) {
                config.completionState = data.completion_state || config.completionState;
                var progress = document.getElementById('tpCompletionProgress');
                if (progress) progress.textContent = String(data.completion_percent || 0) + '% hotovo';
            }).catch(function () {
                checkbox.checked = previousValue;
            }).finally(function () {
                checkbox.disabled = false;
            });
        });
    });

    // ------------------------------------------------------------
    // Inicializace
    // ------------------------------------------------------------

    renderWeeks();
    renderSupplements();
}());
