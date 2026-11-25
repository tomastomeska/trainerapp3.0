(function () {
    'use strict';

    var root = document.getElementById('exerciseDatabase');
    if (!root) return;

    var sourceUrl = root.getAttribute('data-source-url');
    var imageBaseUrl = root.getAttribute('data-image-base-url');
    var searchInput = document.getElementById('exercise-search');
    var muscleSelect = document.getElementById('exercise-muscle');
    var equipmentSelect = document.getElementById('exercise-equipment');
    var levelSelect = document.getElementById('exercise-level');
    var resultCount = document.getElementById('exercise-result-count');
    var results = document.getElementById('exercise-results');
    var retryButton = document.getElementById('exercise-retry');
    var showMoreButton = document.getElementById('exercise-show-more');
    var imageModal = document.getElementById('exercise-image-modal');
    var imageModalTitle = document.getElementById('exercise-image-modal-title');
    var imageModalImage = document.getElementById('exercise-image-modal-image');
    var pageSize = 24;
    var exercises = [];
    var shownCount = pageSize;
    var searchTimer;

    var muscleLabels = {
        abdominals: 'Břicho',
        abductors: 'Abduktory',
        adductors: 'Adduktory',
        biceps: 'Biceps',
        calves: 'Lýtka',
        forearms: 'Předloktí',
        glutes: 'Hýždě',
        hamstrings: 'Hamstringy',
        chest: 'Hrudník',
        lats: 'Široký sval zádový',
        'lower back': 'Dolní část zad',
        'middle back': 'Střed zad',
        neck: 'Krk',
        quadriceps: 'Kvadricepsy',
        shoulders: 'Ramena',
        traps: 'Trapézy',
        triceps: 'Triceps'
    };

    var equipmentLabels = {
        bands: 'Odporová guma',
        barbell: 'Velká činka',
        'body only': 'Vlastní váha',
        cable: 'Kladka',
        dumbbell: 'Jednoruční činky',
        'exercise ball': 'Gymnastický míč',
        'e-z curl bar': 'EZ osa',
        'foam roll': 'Masážní válec',
        kettlebells: 'Kettlebell',
        machine: 'Posilovací stroj',
        'medicine ball': 'Medicinbal',
        other: 'Jiné'
    };

    var levelLabels = {
        beginner: 'Začátečník',
        intermediate: 'Pokročilý',
        expert: 'Expert'
    };

    function normalize(value) {
        return String(value || '')
            .normalize('NFD')
            .replace(/[\u0300-\u036f]/g, '')
            .toLocaleLowerCase('cs')
            .trim();
    }

    function localize(value, labels) {
        var key = String(value || '').toLocaleLowerCase('en');
        return labels[key] || (key ? key.charAt(0).toLocaleUpperCase('cs') + key.slice(1) : '');
    }

    function stringList(value) {
        if (!Array.isArray(value)) return [];
        return value.filter(function (item) {
            return typeof item === 'string' && item.trim() !== '';
        });
    }

    function makeElement(tagName, className, text) {
        var element = document.createElement(tagName);
        if (className) element.className = className;
        if (text !== undefined) element.textContent = text;
        return element;
    }

    function imageUrls(paths) {
        return stringList(paths).reduce(function (urls, path) {
            var parts = path.split('/');
            if (
                parts.length === 2
                && /^[A-Za-z0-9_-]+$/.test(parts[0])
                && /^[0-9]+\.jpg$/i.test(parts[1])
            ) {
                urls.push(imageBaseUrl + encodeURIComponent(parts[0]) + '/' + encodeURIComponent(parts[1]));
            }
            return urls;
        }, []);
    }

    function fillSelect(select, values, labels, defaultLabel) {
        select.replaceChildren();
        select.appendChild(new Option(defaultLabel, ''));
        values.forEach(function (value) {
            select.appendChild(new Option(localize(value, labels), value));
        });
        select.disabled = false;
    }

    function getFilteredExercises() {
        var query = normalize(searchInput.value);
        var muscle = muscleSelect.value;
        var equipment = equipmentSelect.value;
        var level = levelSelect.value;

        return exercises.filter(function (exercise) {
            if (muscle && !exercise.primaryMuscles.concat(exercise.secondaryMuscles).includes(muscle)) return false;
            if (equipment && exercise.equipment !== equipment) return false;
            if (level && exercise.level !== level) return false;
            if (!query) return true;

            var searchable = [
                exercise.name,
                exercise.nameCs,
                exercise.equipment,
                localize(exercise.equipment, equipmentLabels),
                exercise.level,
                localize(exercise.level, levelLabels),
                exercise.force,
                exercise.mechanic,
                exercise.category
            ].concat(
                exercise.primaryMuscles,
                exercise.secondaryMuscles,
                exercise.instructions,
                exercise.instructionsCs
            );

            exercise.primaryMuscles.concat(exercise.secondaryMuscles).forEach(function (item) {
                searchable.push(localize(item, muscleLabels));
            });

            return normalize(searchable.join(' ')).includes(query);
        });
    }

    function appendTag(container, text, className) {
        if (!text) return;
        container.appendChild(makeElement('span', 'badge rounded-pill ' + className, text));
    }

    function renderExercise(exercise) {
        var column = makeElement('div', 'col-12 col-md-6 col-xl-4');
        var card = makeElement('article', 'card exercise-database-card');
        var body = makeElement('div', 'card-body d-flex flex-column');
        var headingText = exercise.name;
        if (exercise.nameCs) headingText += ' (' + exercise.nameCs + ')';
        var heading = makeElement('h2', 'h5 fw-bold mb-2', headingText);
        var tags = makeElement('div', 'd-flex flex-wrap gap-2 mb-3');
        var imageFrame = makeElement('div', 'exercise-database-image-frame d-flex align-items-center justify-content-center bg-light border-bottom');
        imageFrame.style.height = '190px';
        var urls = imageUrls(exercise.images);

        function showImagePlaceholder() {
            imageFrame.replaceChildren(makeElement('i', 'fas fa-dumbbell fa-3x text-secondary'));
        }

        if (urls.length > 0) {
            var imageButton = makeElement('button', 'exercise-database-image-button w-100 h-100 border-0 bg-transparent p-0');
            imageButton.type = 'button';
            imageButton.disabled = true;
            imageButton.dataset.imageAlt = exercise.name;
            imageButton.setAttribute('aria-label', 'Zobrazit obrázek cviku: ' + exercise.name);
            imageButton.title = 'Zobrazit obrázek v plné velikosti';
            var image = makeElement('img', 'w-100 h-100');
            var imageIndex = 0;
            image.alt = exercise.name;
            image.loading = 'lazy';
            image.decoding = 'async';
            image.style.objectFit = 'contain';
            image.onload = function () {
                imageButton.dataset.imageSrc = image.currentSrc || image.src;
                imageButton.disabled = false;
            };
            image.onerror = function () {
                imageIndex += 1;
                if (imageIndex < urls.length) {
                    image.src = urls[imageIndex];
                } else {
                    showImagePlaceholder();
                }
            };
            image.src = urls[imageIndex];
            imageButton.appendChild(image);
            imageFrame.appendChild(imageButton);
        } else {
            showImagePlaceholder();
        }

        exercise.primaryMuscles.forEach(function (muscle) {
            appendTag(tags, localize(muscle, muscleLabels), 'bg-primary');
        });
        exercise.secondaryMuscles.forEach(function (muscle) {
            appendTag(tags, localize(muscle, muscleLabels), 'bg-light text-dark border');
        });

        var equipment = makeElement(
            'div',
            'small text-muted mb-1',
            'Vybavení: ' + (localize(exercise.equipment, equipmentLabels) || 'Neuvedeno')
        );
        var level = makeElement(
            'div',
            'small text-muted mb-3',
            'Obtížnost: ' + (localize(exercise.level, levelLabels) || 'Neuvedena')
        );

        body.appendChild(heading);
        body.appendChild(tags);
        body.appendChild(equipment);
        body.appendChild(level);

        var details = makeElement('details', 'border-top pt-3');
        details.appendChild(makeElement('summary', 'fw-semibold', 'Postup cviku'));
        var translatedInstructions = exercise.instructionsCs.length > 0
            ? exercise.instructionsCs
            : exercise.instructions;
        if (translatedInstructions.length > 0) {
            var list = makeElement('ol', 'small text-muted mt-2 mb-0 ps-3');
            translatedInstructions.forEach(function (instruction) {
                list.appendChild(makeElement('li', 'mb-2', instruction));
            });
            details.appendChild(list);
        } else {
            details.appendChild(makeElement('p', 'small text-muted mt-2 mb-0', 'Zdroj neobsahuje podrobný postup.'));
        }
        if (exercise.instructionsCs.length > 0 && exercise.instructions.length > 0) {
            var originalDetails = makeElement('details', 'small mt-3');
            originalDetails.appendChild(makeElement('summary', 'text-muted', 'Anglicky'));
            var originalList = makeElement('ol', 'text-muted mt-2 mb-0 ps-3');
            exercise.instructions.forEach(function (instruction) {
                originalList.appendChild(makeElement('li', 'mb-2', instruction));
            });
            originalDetails.appendChild(originalList);
            details.appendChild(originalDetails);
        }

        body.appendChild(details);
        card.appendChild(body);
        card.insertBefore(imageFrame, body);
        column.appendChild(card);
        results.appendChild(column);
    }

    function renderResults() {
        var filtered = getFilteredExercises();
        var visible = filtered.slice(0, shownCount);
        results.replaceChildren();

        if (filtered.length === 0) {
            var emptyColumn = makeElement('div', 'col-12');
            emptyColumn.appendChild(makeElement(
                'div',
                'alert alert-light border text-center mb-0',
                'Žádné cviky neodpovídají zadanému hledání a filtrům.'
            ));
            results.appendChild(emptyColumn);
        } else {
            visible.forEach(renderExercise);
        }

        resultCount.textContent = 'Nalezeno cviků: ' + filtered.length
            + (visible.length < filtered.length ? ' · zobrazeno ' + visible.length : '');
        showMoreButton.classList.toggle('d-none', visible.length >= filtered.length);
        showMoreButton.textContent = 'Zobrazit dalších ' + Math.min(pageSize, filtered.length - visible.length) + ' cviků';
    }

    function setLoadError(message) {
        resultCount.textContent = message;
        results.replaceChildren();
        retryButton.classList.remove('d-none');
        showMoreButton.classList.add('d-none');
    }

    results.addEventListener('click', function (event) {
        var button = event.target.closest('.exercise-database-image-button');
        if (!button || button.disabled || !button.dataset.imageSrc) return;

        imageModalTitle.textContent = button.dataset.imageAlt + ' – obrázek';
        imageModalImage.src = button.dataset.imageSrc;
        imageModalImage.alt = button.dataset.imageAlt;
        bootstrap.Modal.getOrCreateInstance(imageModal).show();
    });

    imageModal.addEventListener('hidden.bs.modal', function () {
        imageModalImage.removeAttribute('src');
        imageModalImage.alt = '';
    });

    function loadExercises() {
        resultCount.textContent = 'Načítám místní databázi…';
        retryButton.classList.add('d-none');

        fetch(sourceUrl, { headers: { Accept: 'application/json' } })
            .then(function (response) {
                if (!response.ok) {
                    throw new Error('Local exercise catalog returned HTTP ' + response.status);
                }
                return response.json();
            })
            .then(function (data) {
                if (!Array.isArray(data)) {
                    throw new Error('Local exercise catalog returned an invalid dataset.');
                }

                exercises = data.filter(function (exercise) {
                    return exercise && typeof exercise.name === 'string';
                }).map(function (exercise) {
                    return {
                        name: exercise.name,
                        nameCs: typeof exercise.nameCs === 'string' ? exercise.nameCs : '',
                        primaryMuscles: stringList(exercise.primaryMuscles),
                        secondaryMuscles: stringList(exercise.secondaryMuscles),
                        equipment: typeof exercise.equipment === 'string' ? exercise.equipment : '',
                        level: typeof exercise.level === 'string' ? exercise.level : '',
                        force: typeof exercise.force === 'string' ? exercise.force : '',
                        mechanic: typeof exercise.mechanic === 'string' ? exercise.mechanic : '',
                        category: typeof exercise.category === 'string' ? exercise.category : '',
                        instructions: stringList(exercise.instructions),
                        instructionsCs: stringList(exercise.instructionsCs),
                        images: stringList(exercise.images)
                    };
                });
                exercises.sort(function (a, b) {
                    return a.name.localeCompare(b.name, 'en');
                });

                if (exercises.length === 0) {
                    throw new Error('Local exercise catalog contains no usable exercises.');
                }

                var muscles = [];
                var equipment = [];
                var levels = [];
                exercises.forEach(function (exercise) {
                    muscles = muscles.concat(exercise.primaryMuscles, exercise.secondaryMuscles);
                    if (exercise.equipment) equipment.push(exercise.equipment);
                    if (exercise.level) levels.push(exercise.level);
                });

                fillSelect(muscleSelect, Array.from(new Set(muscles)).sort(), muscleLabels, 'Všechny partie');
                fillSelect(equipmentSelect, Array.from(new Set(equipment)).sort(), equipmentLabels, 'Veškeré vybavení');
                fillSelect(levelSelect, Array.from(new Set(levels)).sort(), levelLabels, 'Všechny úrovně');
                renderResults();
            })
            .catch(function (error) {
                console.error('Exercise database loading failed:', error);
                setLoadError('Místní databázi se nepodařilo načíst. Zkuste to znovu nebo kontaktujte administrátora.');
            });
    }

    searchInput.addEventListener('input', function () {
        window.clearTimeout(searchTimer);
        searchTimer = window.setTimeout(function () {
            shownCount = pageSize;
            renderResults();
        }, 120);
    });

    [muscleSelect, equipmentSelect, levelSelect].forEach(function (select) {
        select.addEventListener('change', function () {
            shownCount = pageSize;
            renderResults();
        });
    });

    showMoreButton.addEventListener('click', function () {
        shownCount += pageSize;
        renderResults();
    });

    retryButton.addEventListener('click', loadExercises);
    loadExercises();
}());
