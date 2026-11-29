<?php
function renderExerciseDatabasePicker(?string $sourceUrl = null): void
{
    $sourceUrl = $sourceUrl ?? (BASE_URL . '/exercise_database_catalog_data.php');
    ?>
    <div class="modal fade" id="exerciseDatabasePickerModal" tabindex="-1" aria-labelledby="exerciseDatabasePickerTitle" aria-hidden="true">
        <div class="modal-dialog modal-xl modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header bg-dark text-white">
                    <h2 class="modal-title fs-5" id="exerciseDatabasePickerTitle"><i class="fas fa-dumbbell me-2 text-warning"></i>Vybrat z Databáze cviků</h2>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Zavřít"></button>
                </div>
                <div class="modal-body" id="exerciseDatabasePicker"
                     data-source-url="<?= h($sourceUrl) ?>"
                     data-image-base-url="<?= h(BASE_URL . '/data/exercise-database/images/') ?>"
                     data-upload-image-base-url="<?= h(BASE_URL . '/uploads/exercises/') ?>">
                    <div class="row g-2 mb-3">
                        <div class="col-12 col-lg-4">
                            <label class="form-label" for="exercise-picker-search">Hledat název nebo sval</label>
                            <input id="exercise-picker-search" class="form-control" type="search" autocomplete="off">
                        </div>
                        <div class="col-12 col-sm-6 col-lg-2">
                            <label class="form-label" for="exercise-picker-source">Zdroj cviků</label>
                            <select id="exercise-picker-source" class="form-select">
                                <option value="">Všechny zdroje</option>
                                <option value="coach">Moje cviky</option>
                                <option value="global">Globální cviky</option>
                                <option value="catalog">Katalog cviků</option>
                            </select>
                        </div>
                        <div class="col-12 col-sm-6 col-lg-2">
                            <label class="form-label" for="exercise-picker-muscle">Svalová partie</label>
                            <select id="exercise-picker-muscle" class="form-select"><option value="">Všechny partie</option></select>
                        </div>
                        <div class="col-12 col-sm-6 col-lg-2">
                            <label class="form-label" for="exercise-picker-equipment">Vybavení</label>
                            <select id="exercise-picker-equipment" class="form-select"><option value="">Veškeré</option></select>
                        </div>
                        <div class="col-12 col-sm-6 col-lg-2">
                            <label class="form-label" for="exercise-picker-level">Obtížnost</label>
                            <select id="exercise-picker-level" class="form-select"><option value="">Všechny</option></select>
                        </div>
                    </div>
                    <div id="exercise-picker-status" class="small text-muted mb-2" role="status" aria-live="polite">Načítám místní databázi…</div>
                    <div id="exercise-picker-results" class="row g-2"></div>
                    <div class="text-center mt-3">
                        <button type="button" class="btn btn-outline-primary d-none" id="exercise-picker-more">Zobrazit další cviky</button>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <script src="<?= h(BASE_URL . '/assets/js/exercise-database-picker.js?v=4') ?>" defer></script>
    <?php
}
