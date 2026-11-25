<?php
function renderWorkoutSetCard(
    PDO $pdo,
    array $ws,
    bool $supportsArchiving,
    bool $supportsGlobalSets,
    string $tab,
    string $scope
): void {
$isArchived = $supportsArchiving && (int)($ws['is_active'] ?? 1) !== 1;
$isGlobal = $supportsGlobalSets && (int)($ws['is_global'] ?? 0) === 1;
$displaySetName = $ws['name'] === 'Flexibilní sada' ? 'Flexibilní tréninková sada' : $ws['name'];
$detailsId = 'global-set-details-' . (int)$ws['id'];
$stmtItems = $pdo->prepare(
    'SELECT wse.exercise_order, COALESCE(wse.exercise_name_snapshot, e.name) AS name
     FROM workout_set_exercises wse
     LEFT JOIN exercises e ON wse.exercise_id = e.id
     WHERE wse.workout_set_id = ?
     ORDER BY wse.exercise_order'
);
$stmtItems->execute([$ws['id']]);
$items = $stmtItems->fetchAll();
?>
<div class="card border-0 shadow-sm h-100 <?= $ws['name'] === 'Flexibilní sada' ? 'border-warning' : '' ?>">
    <div class="card-header d-flex justify-content-between align-items-center <?= $ws['name'] === 'Flexibilní sada' ? 'bg-warning text-dark' : ($isGlobal ? 'bg-primary text-white' : 'bg-dark text-white') ?>">
        <span class="fw-bold">
            <i class="fas <?= $isGlobal ? 'fa-globe' : 'fa-layer-group' ?> me-2 <?= $ws['name'] === 'Flexibilní sada' ? 'text-dark' : ($isGlobal ? 'text-white' : 'text-warning') ?>"></i><?= h($displaySetName) ?>
            <?php if ($isGlobal): ?>
                <span class="badge bg-light text-primary ms-1">Globální</span>
            <?php endif; ?>
            <?php if ($isArchived): ?>
                <span class="badge bg-secondary ms-1">Archiv</span>
            <?php endif; ?>
        </span>
        <span class="badge <?= $ws['name'] === 'Flexibilní sada' ? 'bg-dark text-warning' : 'bg-secondary' ?>"><?= $ws['exercise_count'] ?> cvik<?= $ws['exercise_count'] != 1 ? ($ws['exercise_count'] < 5 ? 'y' : 'ů') : '' ?></span>
    </div>
    <div class="card-body">
        <?php if ($ws['name'] === 'Flexibilní sada'): ?>
            <div class="alert alert-light border py-2 small">
                Prázdná tréninková sada pro skládání tréninku za běhu. Cviky do ní přidáte až v aktivním tréninku.
            </div>
        <?php endif; ?>
        <?php if ($isGlobal && trim((string)($ws['description'] ?? '')) !== ''): ?>
            <div class="alert alert-info py-2 small">
                <?php $description = trim((string)$ws['description']); ?>
                <strong>Vhodné pro:</strong> <?= h(mb_strimwidth(preg_replace('/\s+/', ' ', $description), 0, 170, '...')) ?>
            </div>
            <button type="button" class="btn btn-outline-primary btn-sm mb-3" data-bs-toggle="modal" data-bs-target="#<?= $detailsId ?>">
                <i class="fas fa-circle-info me-1"></i>Zobrazit podrobnosti
            </button>
        <?php endif; ?>
        <?php if ($items && !$isGlobal): ?>
            <ol class="mb-2 ps-3">
                <?php foreach ($items as $item): ?>
                    <li><?= h($item['name']) ?></li>
                <?php endforeach; ?>
            </ol>
        <?php elseif (!$isGlobal): ?>
            <p class="text-muted small">Žádné cviky.</p>
        <?php endif; ?>
        <small class="text-muted">
            <i class="fas fa-chart-bar me-1"></i><?= $ws['session_count'] ?> tréninků
        </small>
    </div>
    <div class="card-footer bg-transparent d-flex gap-2">
        <?php if ($isGlobal): ?>
            <small class="text-muted"><i class="fas fa-lock me-1"></i>Globální tréninkovou sadu spravuje administrátor.</small>
        <?php else: ?>
            <a href="<?= BASE_URL ?>/sada_edit.php?id=<?= $ws['id'] ?>"
                class="btn btn-outline-secondary btn-sm flex-fill">
                <i class="fas fa-edit me-1"></i>Upravit
            </a>
            <?php if ($supportsArchiving): ?>
                <?php if ($isArchived): ?>
                    <form method="post" class="d-inline flex-fill">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="restore">
                        <input type="hidden" name="set_id" value="<?= $ws['id'] ?>">
                        <input type="hidden" name="tab" value="<?= h($tab) ?>">
                        <input type="hidden" name="scope" value="<?= h($scope) ?>">
                        <button type="submit" class="btn btn-outline-success btn-sm w-100">
                            <i class="fas fa-box-open me-1"></i>Obnovit
                        </button>
                    </form>
                <?php else: ?>
                    <?php if ($ws['name'] === 'Flexibilní sada'): ?>
                        <button class="btn btn-outline-secondary btn-sm flex-fill" disabled
                            title="Flexibilní tréninkovou sadu nelze archivovat">
                            <i class="fas fa-box-archive me-1"></i>Archivovat
                        </button>
                    <?php else: ?>
                        <form method="post" class="d-inline flex-fill"
                              onsubmit="return confirm('Přesunout tréninkovou sadu \'<?= h(addslashes($displaySetName)) ?>\' do archivu?')">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="archive">
                            <input type="hidden" name="set_id" value="<?= $ws['id'] ?>">
                            <input type="hidden" name="tab" value="<?= h($tab) ?>">
                            <input type="hidden" name="scope" value="<?= h($scope) ?>">
                            <button type="submit" class="btn btn-outline-dark btn-sm w-100">
                                <i class="fas fa-box-archive me-1"></i>Archivovat
                            </button>
                        </form>
                    <?php endif; ?>
                <?php endif; ?>
            <?php endif; ?>
            <?php if ($ws['session_count'] == 0): ?>
                <form method="post" class="d-inline flex-fill"
                    onsubmit="return confirm('Smazat tréninkovou sadu \'<?= h(addslashes($displaySetName)) ?>\'?')">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="set_id" value="<?= $ws['id'] ?>">
                    <input type="hidden" name="tab" value="<?= h($tab) ?>">
                    <input type="hidden" name="scope" value="<?= h($scope) ?>">
                    <button type="submit" class="btn btn-outline-danger btn-sm w-100">
                        <i class="fas fa-trash me-1"></i>Smazat
                    </button>
                </form>
            <?php else: ?>
                <button class="btn btn-outline-secondary btn-sm flex-fill" disabled
                    title="Nelze smazat – tréninková sada byla použita v tréninku. Použijte archivaci.">
                    <i class="fas fa-lock me-1"></i>Smazat
                </button>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</div>
<?php if ($isGlobal): ?>
    <div class="modal fade" id="<?= $detailsId ?>" tabindex="-1" aria-labelledby="<?= $detailsId ?>-title" aria-hidden="true">
        <div class="modal-dialog modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header bg-primary text-white">
                    <h5 class="modal-title" id="<?= $detailsId ?>-title"><i class="fas fa-globe me-2"></i><?= h($displaySetName) ?></h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Zavřít"></button>
                </div>
                <div class="modal-body">
                    <?php if (trim((string)($ws['description'] ?? '')) !== ''): ?>
                        <h6>Vhodné pro</h6>
                        <p><?= nl2br(h(trim((string)$ws['description']))) ?></p>
                    <?php endif; ?>
                    <h6 class="mt-3">Cviky v tréninkové sadě</h6>
                    <?php if ($items): ?>
                        <ol class="mb-0 ps-3">
                            <?php foreach ($items as $item): ?>
                                <li><?= h($item['name']) ?></li>
                            <?php endforeach; ?>
                        </ol>
                    <?php else: ?>
                        <p class="text-muted mb-0">Tréninková sada zatím neobsahuje žádné cviky.</p>
                    <?php endif; ?>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Zavřít</button>
                </div>
            </div>
        </div>
    </div>
<?php endif; ?>
<?php
}
