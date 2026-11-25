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

<style>
    #exercise-results .exercise-database-card {
        overflow: hidden;
        border: 1px solid #c1cddb;
        border-radius: 14px;
        box-shadow: 0 2px 6px rgba(15, 23, 42, 0.096);
    }

    #exercise-results .exercise-database-image-frame {
        padding-top: 8px;
        background-color: #fff !important;
    }

    #exercise-results .exercise-database-image-button {
        color: inherit;
        font: inherit;
        cursor: zoom-in;
    }

    #exercise-results .exercise-database-image-button:disabled {
        cursor: default;
    }

    #exercise-results .exercise-database-image-button:focus-visible {
        outline: 3px solid #7c3aed;
        outline-offset: -3px;
    }

    #exercise-image-modal .modal-dialog {
        max-width: min(96vw, 1280px);
    }

    #exercise-image-modal-image {
        max-width: 100%;
        max-height: calc(100vh - 8rem);
        width: auto;
        height: auto;
        object-fit: contain;
    }
</style>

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
    <div id="exercise-results" class="row g-3 align-items-start" aria-live="polite"></div>
    <div class="text-center mt-4">
        <button type="button" class="btn btn-outline-primary d-none" id="exercise-show-more">
            Zobrazit další cviky
        </button>
    </div>
</section>

<div class="modal fade" id="exercise-image-modal" tabindex="-1"
     aria-labelledby="exercise-image-modal-title" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header border-0 pb-0">
                <h2 class="modal-title fs-6" id="exercise-image-modal-title"></h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Zavřít"></button>
            </div>
            <div class="modal-body pt-2 text-center">
                <img id="exercise-image-modal-image" class="img-fluid" alt="">
            </div>
        </div>
    </div>
</div>

<div class="small text-muted border-top mt-5 pt-3">
    Zdroj lokálně uložených cviků a obrázků:
    <a href="https://github.com/yuhonas/free-exercise-db" target="_blank" rel="noopener noreferrer">Free Exercise DB</a>
    (<a href="https://unlicense.org/" target="_blank" rel="noopener noreferrer">Unlicense</a>).
    Katalog, překlady i obrázky se načítají z této instalace; vyhledávací dotaz neopouští vaše zařízení.
</div>

<script src="<?= BASE_URL ?>/assets/js/exercise-database.js?v=5" defer></script>
<?php renderFooter(); ?>
