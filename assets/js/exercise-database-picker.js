(function () {
    'use strict';

    var root = document.getElementById('exerciseDatabasePicker');
    if (!root || !window.bootstrap) return;

    var modalElement = document.getElementById('exerciseDatabasePickerModal');
    var modal = bootstrap.Modal.getOrCreateInstance(modalElement);
    var search = document.getElementById('exercise-picker-search');
    var source = document.getElementById('exercise-picker-source');
    var muscle = document.getElementById('exercise-picker-muscle');
    var equipment = document.getElementById('exercise-picker-equipment');
    var level = document.getElementById('exercise-picker-level');
    var status = document.getElementById('exercise-picker-status');
    var results = document.getElementById('exercise-picker-results');
    var moreButton = document.getElementById('exercise-picker-more');
    var exercises = [];
    var visibleCount = 24;
    var activeTrigger = null;
    var loaded = false;
    var loading = false;

    var labels = {
        muscle: {
            abdominals: 'Břicho', abductors: 'Abduktory', adductors: 'Adduktory',
            biceps: 'Biceps', calves: 'Lýtka', forearms: 'Předloktí',
            glutes: 'Hýždě', hamstrings: 'Hamstringy', chest: 'Hrudník',
            lats: 'Široký sval zádový', 'lower back': 'Dolní část zad',
            'middle back': 'Střed zad', neck: 'Krk', quadriceps: 'Kvadricepsy',
            shoulders: 'Ramena', traps: 'Trapézy', triceps: 'Triceps'
        },
        equipment: {
            bands: 'Odporová guma', barbell: 'Velká činka', 'body only': 'Vlastní váha',
            cable: 'Kladka', dumbbell: 'Jednoruční činky',
            'exercise ball': 'Gymnastický míč', 'e-z curl bar': 'EZ osa',
            'foam roll': 'Masážní válec', kettlebells: 'Kettlebell',
            machine: 'Posilovací stroj', 'medicine ball': 'Medicinbal', other: 'Jiné'
        },
        level: { beginner: 'Začátečník', intermediate: 'Pokročilý', expert: 'Expert' }
    };

    function list(value) {
        return Array.isArray(value) ? value.filter(function (item) {
            return typeof item === 'string' && item.trim() !== '';
        }) : [];
    }

    function normalize(value) {
        return String(value || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLocaleLowerCase('cs').trim();
    }

    function unique(values) {
        return Array.from(new Set(values)).sort(function (a, b) {
            return a.localeCompare(b, 'cs');
        });
    }

    function populate(select, values, category, defaultLabel) {
        select.replaceChildren(new Option(defaultLabel, ''));
        values.forEach(function (value) {
            var label = labels[category][String(value).toLocaleLowerCase('en')] || value;
            select.appendChild(new Option(label, value));
        });
    }

    function displayName(exercise) {
        var nameCs = typeof exercise.nameCs === 'string' ? exercise.nameCs.trim() : '';
        return exercise.name + (nameCs && normalize(nameCs) !== normalize(exercise.name) ? ' (' + nameCs + ')' : '');
    }

    function imageUrl(exercise) {
        if (
            exercise.sourceType === 'app'
            && typeof exercise.photo === 'string'
            && /^[A-Za-z0-9_-]+\.(?:jpe?g|png|gif|webp)$/i.test(exercise.photo)
        ) {
            return root.dataset.uploadImageBaseUrl + encodeURIComponent(exercise.photo);
        }

        var path = list(exercise.images)[0] || '';
        var parts = path.split('/');
        if (parts.length !== 2 || !/^[A-Za-z0-9_-]+$/.test(parts[0]) || !/^[0-9]+\.jpg$/i.test(parts[1])) {
            return '';
        }
        return root.dataset.imageBaseUrl + encodeURIComponent(parts[0]) + '/' + encodeURIComponent(parts[1]);
    }

    function filtered() {
        var query = normalize(search.value);
        return exercises.filter(function (exercise) {
            var sourceCategory = exercise.sourceCategory || (exercise.sourceType === 'app' ? '' : 'catalog');
            if (source.value && sourceCategory !== source.value) return false;
            if (muscle.value && !list(exercise.primaryMuscles).concat(list(exercise.secondaryMuscles)).includes(muscle.value)) return false;
            if (equipment.value && exercise.equipment !== equipment.value) return false;
            if (level.value && exercise.level !== level.value) return false;
            if (!query) return true;
            return normalize([
                exercise.name,
                exercise.nameCs,
                exercise.equipment,
                exercise.level,
                exercise.category
            ].concat(
                list(exercise.primaryMuscles),
                list(exercise.secondaryMuscles),
                list(exercise.instructions),
                list(exercise.instructionsCs)
            ).join(' ')).includes(query);
        });
    }

    function makeResult(exercise) {
        var col = document.createElement('div');
        col.className = 'col-12 col-md-6';
        var card = document.createElement('div');
        card.className = 'card h-100';
        var body = document.createElement('div');
        body.className = 'card-body d-flex align-items-center gap-3';
        var imagePath = imageUrl(exercise);
        if (imagePath) {
            var image = document.createElement('img');
            image.src = imagePath;
            image.alt = '';
            image.loading = 'lazy';
            image.className = 'rounded border flex-shrink-0';
            image.style.cssText = 'width:64px;height:64px;object-fit:cover';
            image.onerror = function () { image.remove(); };
            body.appendChild(image);
        } else {
            var icon = document.createElement('div');
            icon.className = 'rounded border bg-light d-flex align-items-center justify-content-center flex-shrink-0';
            icon.style.cssText = 'width:64px;height:64px';
            icon.innerHTML = '<i class="fas fa-dumbbell text-muted" aria-hidden="true"></i>';
            body.appendChild(icon);
        }
        var description = document.createElement('div');
        description.className = 'flex-grow-1';
        var title = document.createElement('div');
        title.className = 'd-flex flex-wrap align-items-center gap-2';
        title.appendChild(Object.assign(document.createElement('div'), {
            className: 'fw-semibold',
            textContent: displayName(exercise)
        }));
        if (exercise.sourceLabel) {
            var sourceBadge = document.createElement('span');
            sourceBadge.className = 'badge bg-light text-dark border';
            sourceBadge.textContent = exercise.sourceLabel;
            title.appendChild(sourceBadge);
        }
        description.appendChild(title);
        description.appendChild(Object.assign(document.createElement('div'), {
            className: 'small text-muted',
            textContent: list(exercise.primaryMuscles).map(function (item) {
                return labels.muscle[item.toLocaleLowerCase('en')] || item;
            }).join(', ')
        }));
        body.appendChild(description);
        var button = document.createElement('button');
        button.type = 'button';
        button.className = 'btn btn-sm btn-warning flex-shrink-0';
        button.textContent = 'Vybrat';
        button.addEventListener('click', function () {
            modal.hide();
            document.dispatchEvent(new CustomEvent('exercise-database:selected', {
                detail: { exercise: exercise, trigger: activeTrigger }
            }));
        });
        body.appendChild(button);
        card.appendChild(body);
        col.appendChild(card);
        return col;
    }

    function render() {
        if (!loaded) return;

        var matches = filtered();
        var visible = matches.slice(0, visibleCount);
        results.replaceChildren();
        visible.forEach(function (exercise) {
            results.appendChild(makeResult(exercise));
        });
        status.textContent = matches.length
            ? 'Nalezeno cviků: ' + matches.length + (visible.length < matches.length ? ' · zobrazeno ' + visible.length : '')
            : 'Žádné cviky neodpovídají hledání a filtrům.';
        moreButton.classList.toggle('d-none', visible.length >= matches.length);
        moreButton.textContent = 'Zobrazit dalších ' + Math.min(24, matches.length - visible.length) + ' cviků';
    }

    function load() {
        if (loaded || loading) return;
        loading = true;
        status.textContent = 'Načítám místní databázi…';
        fetch(root.dataset.sourceUrl, { headers: { Accept: 'application/json' } })
            .then(function (response) {
                if (!response.ok) throw new Error('HTTP ' + response.status);
                return response.json();
            })
            .then(function (data) {
                if (!Array.isArray(data)) throw new Error('Neplatný formát katalogu.');
                exercises = data.filter(function (item) {
                    return item && typeof item.id === 'string' && typeof item.name === 'string';
                });
                if (!exercises.length) throw new Error('Katalog neobsahuje žádné cviky.');
                populate(muscle, unique(exercises.reduce(function (all, item) {
                    return all.concat(list(item.primaryMuscles), list(item.secondaryMuscles));
                }, [])), 'muscle', 'Všechny partie');
                populate(equipment, unique(exercises.map(function (item) { return item.equipment; }).filter(Boolean)), 'equipment', 'Veškeré');
                populate(level, unique(exercises.map(function (item) { return item.level; }).filter(Boolean)), 'level', 'Všechny');
                loaded = true;
                render();
            })
            .catch(function (error) {
                console.error('Exercise database picker failed:', error);
                status.textContent = 'Databázi se nepodařilo načíst. Zavřete a znovu otevřete okno.';
            })
            .finally(function () {
                loading = false;
            });
    }

    document.addEventListener('click', function (event) {
        var trigger = event.target.closest('[data-open-exercise-database-picker]');
        if (!trigger) return;
        activeTrigger = trigger;
        visibleCount = 24;
        modal.show();
        load();
        if (loaded) render();
    });

    [search, source, muscle, equipment, level].forEach(function (control) {
        control.addEventListener(control === search ? 'input' : 'change', function () {
            visibleCount = 24;
            render();
        });
    });
    moreButton.addEventListener('click', function () {
        visibleCount += 24;
        render();
    });
}());
