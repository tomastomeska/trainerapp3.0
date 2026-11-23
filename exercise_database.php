<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/exercise_database_access.php';
require_once __DIR__ . '/includes/header.php';

requireLogin();

$pdo = getDB();
$coachId = (int)getCurrentCoachId();
if (!exerciseDatabaseAccessIsEnabled($pdo, $coachId)) {
    flash('danger', 'K databázi cviků nemáte přístup.');
    redirect(BASE_URL . '/dashboard.php');
}

renderHeader('Databáze cviků');
?>

<div class="d-flex flex-column flex-xl-row justify-content-between align-items-xl-center gap-3 mb-4">
    <div>
        <h1 class="h2 fw-bold mb-1"><i class="fas fa-dumbbell me-2" style="color:#7c3aed"></i>Databáze cviků</h1>
        <p class="text-muted mb-0">Prohledávejte cviky podle názvu, svalové partie, vybavení nebo obtížnosti.</p>
    </div>
</div>

<div class="alert alert-info border-0 shadow-sm">
    <div class="small">Počítá se s tím, že cviky z databáze cviků bude možné přidávat do tréninkových sad.</div>
</div>

<section id="exerciseDatabase"
         data-source-url="<?= BASE_URL ?>/exercise_database_catalog_data.php"
         data-image-base-url="<?= BASE_URL ?>/data/exercise-database/images/"
         aria-label="Veřejná databáze cviků">
    <div class="card border-0 shadow-sm mb-4">
        <div class="card-body">
            <div class="row g-3">
                <div class="col-12 col-lg-5">
                    <label class="form-label fw-semibold" for="exercise-search">Název nebo klíčové slovo</label>
                    <input type="search" class="form-control" id="exercise-search"
                           placeholder="Např. squat, bench press, biceps…" autocomplete="off">
                </div>
                <div class="col-12 col-sm-6 col-lg-3">
                    <label class="form-label fw-semibold" for="exercise-muscle">Svalová partie</label>
                    <select class="form-select" id="exercise-muscle" disabled>
                        <option value="">Všechny partie</option>
                    </select>
                </div>
                <div class="col-12 col-sm-6 col-lg-2">
                    <label class="form-label fw-semibold" for="exercise-equipment">Vybavení</label>
                    <select class="form-select" id="exercise-equipment" disabled>
                        <option value="">Veškeré vybavení</option>
                    </select>
                </div>
                <div class="col-12 col-sm-6 col-lg-2">
                    <label class="form-label fw-semibold" for="exercise-level">Obtížnost</label>
                    <select class="form-select" id="exercise-level" disabled>
                        <option value="">Všechny úrovně</option>
                    </select>
                </div>
            </div>
        </div>
    </div>

    <div class="d-flex justify-content-between align-items-center gap-3 mb-3">
        <div id="exercise-result-count" class="small text-muted" role="status" aria-live="polite">
            Načítám místní databázi…
        </div>
        <button type="button" class="btn btn-outline-secondary btn-sm d-none" id="exercise-retry">
            <i class="fas fa-rotate-right me-1"></i>Zkusit znovu
        </button>
    </div>
    <div id="exercise-results" class="row g-3" aria-live="polite"></div>
    <div class="text-center mt-4">
        <button type="button" class="btn btn-outline-primary d-none" id="exercise-show-more">
            Zobrazit další cviky
        </button>
    </div>
</section>

<div class="small text-muted border-top mt-5 pt-3">
    Zdroj lokálně uložených cviků a obrázků:
    <a href="https://github.com/yuhonas/free-exercise-db" target="_blank" rel="noopener noreferrer">Free Exercise DB</a>
    (<a href="https://unlicense.org/" target="_blank" rel="noopener noreferrer">Unlicense</a>).
    Katalog, překlady i obrázky se načítají z této instalace; vyhledávací dotaz neopouští vaše zařízení.
</div>

<script src="<?= BASE_URL ?>/assets/js/exercise-database.js?v=3" defer></script>
<?php renderFooter(); ?>
