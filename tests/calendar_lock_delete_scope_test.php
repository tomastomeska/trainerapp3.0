<?php
declare(strict_types=1);

$source = file_get_contents(__DIR__ . '/../api/calendar_delete_lock.php');
$start = strpos($source, '$owner = $pdo->prepare(');
$end = strpos($source, 'if ($del->rowCount() === 0)', $start);
if ($start === false || $end === false) {
    throw new RuntimeException('Lock deletion logic not found.');
}
$deleteLogic = substr($source, $start, $end - $start);

function remainingLockIds(string $deleteScope, string $deleteLogic): array
{
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE coach_calendar_locks (id INTEGER PRIMARY KEY, coach_id INTEGER, series_id TEXT, note TEXT, starts_at TEXT, ends_at TEXT)');
    $insert = $pdo->prepare('INSERT INTO coach_calendar_locks VALUES (?, ?, ?, ?, ?, ?)');
    foreach ([
        [1, 1, 'weekly', null, '2027-01-05 12:00:00', '2027-01-05 16:00:00'],
        [2, 1, 'weekly', null, '2027-01-12 12:00:00', '2027-01-12 16:00:00'],
        [3, 1, 'weekly', null, '2027-01-19 12:00:00', '2027-01-19 16:00:00'],
        [4, 1, 'other', null, '2027-01-12 17:00:00', '2027-01-12 18:00:00'],
        [5, 2, 'weekly', null, '2027-01-12 12:00:00', '2027-01-12 16:00:00'],
    ] as $row) {
        $insert->execute($row);
    }

    $lockId = 2;
    $coachId = 1;
    $lockSeriesAvailable = true;
    eval($deleteLogic);
    return array_map('intval', $pdo->query('SELECT id FROM coach_calendar_locks ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
}

if (remainingLockIds('single', $deleteLogic) !== [1, 3, 4, 5]) {
    throw new RuntimeException('Deleting one occurrence must leave other weeks and other locks intact.');
}
if (remainingLockIds('series', $deleteLogic) !== [4, 5]) {
    throw new RuntimeException('Deleting the series must remove every occurrence, but not other locks.');
}
echo "Recurring lock deletion scopes passed.\n";
