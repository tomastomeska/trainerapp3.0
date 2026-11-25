<?php
require_once __DIR__ . '/exercise_database_access.php';
require_once __DIR__ . '/exercise_database_catalog.php';

function exerciseDatabaseCatalogSelectionName(string $catalogId): string
{
    if (!preg_match('/^[A-Za-z0-9_-]+$/', $catalogId)) {
        throw new InvalidArgumentException('Vybraný cvik z databáze není platný.');
    }

    foreach (exerciseDatabaseCatalogRead() as $exercise) {
        if ((string)($exercise['id'] ?? '') !== $catalogId) {
            continue;
        }

        $name = trim((string)($exercise['name'] ?? ''));
        $nameCs = trim((string)($exercise['nameCs'] ?? ''));
        if ($name === '') {
            break;
        }
        if ($nameCs !== '' && mb_strtolower($nameCs) !== mb_strtolower($name)) {
            $name .= ' (' . $nameCs . ')';
        }
        return mb_substr($name, 0, 255);
    }

    throw new InvalidArgumentException('Vybraný cvik již není v katalogu.');
}

function exerciseDatabaseSelectionName(PDO $pdo, int $coachId, string $catalogId): string
{
    if (!exerciseDatabaseAccessIsEnabled($pdo, $coachId)) {
        throw new InvalidArgumentException('K výběru cviků z databáze nemáte platný přístup.');
    }

    return exerciseDatabaseCatalogSelectionName($catalogId);
}

function workoutSetExerciseRowsFromInput(
    PDO $pdo,
    int $coachId,
    array $exerciseIds,
    array $catalogExerciseIds,
    array $existingNamedItemIds = [],
    int $setId = 0
): array {
    $rowCount = max(count($exerciseIds), count($catalogExerciseIds), count($existingNamedItemIds));
    if ($rowCount < 1 || $rowCount > 100) {
        throw new InvalidArgumentException('Přidejte alespoň jeden cvik. Tréninková sada může obsahovat nejvýše 100 položek.');
    }

    $legacyIds = [];
    foreach ($exerciseIds as $value) {
        $value = trim((string)$value);
        if ($value !== '') {
            if (!ctype_digit($value) || (int)$value <= 0) {
                throw new InvalidArgumentException('Vybraný cvik není platný.');
            }
            $legacyIds[] = (int)$value;
        }
    }
    if (count($legacyIds) !== count(array_unique($legacyIds))) {
        throw new InvalidArgumentException('Stejný cvik může být v tréninkové sadě pouze jednou.');
    }
    if ($legacyIds) {
        $placeholders = implode(',', array_fill(0, count($legacyIds), '?'));
        $check = $pdo->prepare(
            "SELECT id, sport_type FROM exercises
             WHERE id IN ({$placeholders}) AND (coach_id = ? OR is_global = 1)"
        );
        $check->execute([...$legacyIds, $coachId]);
        $rows = $check->fetchAll();
        if (count($rows) !== count($legacyIds)) {
            throw new InvalidArgumentException('Jeden nebo více vybraných cviků není dostupných.');
        }
        $runIds = array_map(
            static fn(array $row): int => (int)$row['id'],
            array_filter($rows, static fn(array $row): bool => in_array($row['sport_type'], ['run_outdoor', 'run_treadmill'], true))
        );
        if ($runIds && $rowCount > 1) {
            throw new InvalidArgumentException('Běh (venku i na páse) může být v tréninkové sadě pouze jako samostatný cvik.');
        }
    }

    $existingNames = [];
    $namedIds = [];
    foreach ($existingNamedItemIds as $value) {
        $value = trim((string)$value);
        if ($value !== '') {
            if (!ctype_digit($value) || (int)$value <= 0 || $setId <= 0) {
                throw new InvalidArgumentException('Uložená položka tréninkové sady není platná.');
            }
            $namedIds[] = (int)$value;
        }
    }
    if (count($namedIds) !== count(array_unique($namedIds))) {
        throw new InvalidArgumentException('Stejná položka tréninkové sady byla vybrána vícekrát.');
    }
    if ($namedIds) {
        $placeholders = implode(',', array_fill(0, count($namedIds), '?'));
        $stmt = $pdo->prepare(
            "SELECT id, exercise_name_snapshot FROM workout_set_exercises
             WHERE workout_set_id = ? AND exercise_id IS NULL AND id IN ({$placeholders})"
        );
        $stmt->execute([$setId, ...$namedIds]);
        foreach ($stmt->fetchAll() as $item) {
            $existingNames[(int)$item['id']] = trim((string)$item['exercise_name_snapshot']);
        }
        if (count($existingNames) !== count($namedIds)) {
            throw new InvalidArgumentException('Jedna nebo více názvových položek již v tréninkové sadě není.');
        }
    }

    $output = [];
    $seen = [];
    for ($index = 0; $index < $rowCount; $index++) {
        $exerciseId = trim((string)($exerciseIds[$index] ?? ''));
        $catalogId = trim((string)($catalogExerciseIds[$index] ?? ''));
        $namedId = trim((string)($existingNamedItemIds[$index] ?? ''));
        $selectedCount = (int)($exerciseId !== '') + (int)($catalogId !== '') + (int)($namedId !== '');
        if ($selectedCount !== 1) {
            throw new InvalidArgumentException('V každém řádku vyberte právě jeden cvik.');
        }

        if ($exerciseId !== '') {
            $key = 'exercise:' . (int)$exerciseId;
            $output[] = ['exercise_id' => (int)$exerciseId, 'exercise_name_snapshot' => null];
        } elseif ($catalogId !== '') {
            $key = 'catalog:' . $catalogId;
            $output[] = [
                'exercise_id' => null,
                'exercise_name_snapshot' => exerciseDatabaseSelectionName($pdo, $coachId, $catalogId),
            ];
        } else {
            $namedItemId = (int)$namedId;
            $key = 'named:' . $namedItemId;
            $output[] = ['exercise_id' => null, 'exercise_name_snapshot' => $existingNames[$namedItemId]];
        }
        if (isset($seen[$key])) {
            throw new InvalidArgumentException('Stejnou položku nelze do tréninkové sady přidat vícekrát.');
        }
        $seen[$key] = true;
    }

    return $output;
}
