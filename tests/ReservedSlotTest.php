<?php

declare(strict_types=1);

// Tests sans dépendance : php tests/ReservedSlotTest.php (code de sortie 1 en cas d'échec).

require __DIR__ . '/../src/autoload.php';

use App\Agenda\ReservedSlot;
use App\Agenda\ReservedSlotNotFoundException;
use App\Agenda\ReservedSlotRepository;
use App\Agenda\ReservedSlotValidationException;
use App\Task\Category;

$failures = 0;
function check(string $name, bool $ok): void
{
    global $failures;
    echo ($ok ? 'OK   ' : 'FAIL ') . $name . PHP_EOL;
    $failures += $ok ? 0 : 1;
}
/** @param callable():mixed $fn */
function throws(callable $fn, string $class): bool
{
    try {
        $fn();
    } catch (Throwable $e) {
        return $e instanceof $class;
    }
    return false;
}

$valid = [
    'title' => '  Réunion projet  ',
    'starts_at' => '2026-11-28T10:00:00+01:00',
    'ends_at' => '2026-11-28T11:00:00+01:00',
    'category' => 'Pro',
    'external_id' => '  calendar:event-1  ',
];
$slot = ReservedSlot::create($valid);
check('titre et identifiant conservés tels quels', $slot->title === $valid['title'] && $slot->externalId === $valid['external_id']);
check('instants normalisés en UTC', $slot->toArray()['starts_at'] === '2026-11-28T09:00:00Z');
check('titre blanc refusé', throws(fn() => ReservedSlot::create(array_replace($valid, ['title' => ' '])), ReservedSlotValidationException::class));
check('catégorie invalide refusée', throws(fn() => ReservedSlot::create(array_replace($valid, ['category' => 'Autre'])), ReservedSlotValidationException::class));
check('identifiant externe vide refusé', throws(fn() => ReservedSlot::create(array_replace($valid, ['external_id' => ' ' ])), ReservedSlotValidationException::class));
check('titre trop long refusé', throws(fn() => ReservedSlot::create(array_replace($valid, ['title' => str_repeat('x', 256)])), ReservedSlotValidationException::class));
check('identifiant externe trop long refusé', throws(fn() => ReservedSlot::create(array_replace($valid, ['external_id' => str_repeat('x', 256)])), ReservedSlotValidationException::class));
check('fuseau explicite obligatoire', throws(fn() => ReservedSlot::create(array_replace($valid, ['starts_at' => '2026-11-28T10:00:00'])), ReservedSlotValidationException::class));
check('fraction de seconde refusée', throws(fn() => ReservedSlot::create(array_replace($valid, ['starts_at' => '2026-11-28T10:00:00.001Z'])), ReservedSlotValidationException::class));
check('date invalide refusée', throws(fn() => ReservedSlot::create(array_replace($valid, ['starts_at' => '2026-02-30T10:00:00Z'])), ReservedSlotValidationException::class));
check('plage non positive refusée', throws(fn() => ReservedSlot::create(array_replace($valid, ['ends_at' => '2026-11-28T10:00:00+01:00'])), ReservedSlotValidationException::class));
check('durée inférieure à une minute refusée', throws(fn() => ReservedSlot::create(array_replace($valid, ['ends_at' => '2026-11-28T10:00:59+01:00'])), ReservedSlotValidationException::class));

$pdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->sqliteCreateFunction('clock_timestamp', static fn(): string => (new DateTimeImmutable())->format('Y-m-d H:i:s.uP'));
$pdo->exec(
    "CREATE TABLE reserved_slot (
        id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL, starts_at TEXT NOT NULL, ends_at TEXT NOT NULL,
        category TEXT NOT NULL, external_id TEXT NOT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE (category, external_id)
    )"
);
$pdo->exec(
    "CREATE TABLE task (
        id INTEGER PRIMARY KEY, title TEXT NOT NULL, status TEXT NOT NULL,
        scheduled_start TEXT, scheduled_end TEXT
    )"
);
$repository = new ReservedSlotRepository($pdo);
$first = $repository->upsert($slot);
check('upsert crée un créneau', $first->id !== null && $first->title === $slot->title);
$updated = ReservedSlot::create(array_replace($valid, ['title' => 'Nouvelle réunion', 'ends_at' => '2026-11-28T11:30:00+01:00']));
$second = $repository->upsert($updated);
check('upsert met à jour sans dupliquer', $second->id === $first->id && $second->title === 'Nouvelle réunion');
$sameExternalIdOtherCategory = $repository->upsert(ReservedSlot::create(array_replace($valid, ['category' => 'Perso'])));
check('unicité limitée à la catégorie', $sameExternalIdOtherCategory->id !== $second->id);
check('date de création conservée sur upsert', $second->createdAt == $first->createdAt);
$repository->delete(Category::Pro, $slot->externalId);
$repository->delete(Category::Perso, $slot->externalId);
check('suppression explicite', $repository->findAll(new DateTimeImmutable('2026-11-28T08:00:00Z'), new DateTimeImmutable('2026-11-28T13:00:00Z'), Category::Pro) === []);
check('suppression inexistante lève une erreur', throws(fn() => $repository->delete(Category::Pro, 'missing'), ReservedSlotNotFoundException::class));

$createSlot = static function (string $id, string $start, string $end, string $category = 'Pro') use ($repository, $valid): ReservedSlot {
    return $repository->upsert(ReservedSlot::create(array_replace($valid, [
        'title' => $id,
        'external_id' => $id,
        'starts_at' => $start,
        'ends_at' => $end,
        'category' => $category,
    ])));
};
$createSlot('left-overlap', '2026-11-28T07:30:00Z', '2026-11-28T08:30:00Z');
$createSlot('inside', '2026-11-28T08:15:00Z', '2026-11-28T09:15:00Z');
$createSlot('right-overlap', '2026-11-28T09:30:00Z', '2026-11-28T10:30:00Z');
$createSlot('touches-start', '2026-11-28T07:00:00Z', '2026-11-28T08:00:00Z');
$createSlot('touches-end', '2026-11-28T10:00:00Z', '2026-11-28T11:00:00Z');
$createSlot('other-category', '2026-11-28T08:30:00Z', '2026-11-28T09:00:00Z', 'Perso');
$period = $repository->findAll(new DateTimeImmutable('2026-11-28T08:00:00Z'), new DateTimeImmutable('2026-11-28T10:00:00Z'));
check('période inclut les créneaux chevauchant les deux bornes', array_column(array_map(static fn(ReservedSlot $s): array => $s->toArray(), $period), 'external_id') === ['left-overlap', 'inside', 'other-category', 'right-overlap']);
check('filtre de catégorie', count($repository->findAll(new DateTimeImmutable('2026-11-28T08:00:00Z'), new DateTimeImmutable('2026-11-28T10:00:00Z'), Category::Perso)) === 1);
check('période invalide refusée', throws(fn() => $repository->findAll(new DateTimeImmutable('2026-11-28T10:00:00Z'), new DateTimeImmutable('2026-11-28T08:00:00Z')), InvalidArgumentException::class));

$pdo->exec("INSERT INTO task VALUES (1, 'Chevauchement', 'scheduled', '2026-11-28T09:00:00Z', '2026-11-28T10:00:00Z')");
$pdo->exec("INSERT INTO task VALUES (2, 'Adjacent', 'scheduled', '2026-11-28T10:30:00Z', '2026-11-28T11:30:00Z')");
$conflict = ReservedSlot::create(array_replace($valid, [
    'starts_at' => '2026-11-28T09:30:00Z',
    'ends_at' => '2026-11-28T10:30:00Z',
]));
$conflicts = $repository->findConflictingScheduledTasks($conflict);
check('conflit scheduled détecté sans rejeter le créneau', count($conflicts) === 1 && $conflicts[0]['id'] === 1 && $repository->upsert($conflict)->id !== null);

exit($failures === 0 ? 0 : 1);
