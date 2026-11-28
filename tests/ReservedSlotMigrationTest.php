<?php

declare(strict_types=1);

// Tests the forward and inverse SQL scripts in an isolated PostgreSQL schema.

require __DIR__ . '/../src/autoload.php';

use App\Database;
use App\Agenda\ReservedSlot;
use App\Agenda\ReservedSlotRepository;
use App\Task\Category;

$pdo = Database::connection();
$schema = 'reserved_slot_test_' . bin2hex(random_bytes(6));
$pdo->exec('CREATE SCHEMA "' . $schema . '"');
$pdo->exec('SET search_path TO "' . $schema . '"');
$failures = 0;
function check(string $name, bool $ok): void
{
    global $failures;
    echo ($ok ? 'OK   ' : 'FAIL ') . $name . PHP_EOL;
    $failures += $ok ? 0 : 1;
}
/** @param callable():mixed $fn */
function throws(callable $fn): bool
{
    try {
        $fn();
    } catch (\PDOException) {
        return true;
    }
    return false;
}

try {
    $pdo->exec(file_get_contents(__DIR__ . '/../migrations/006_reserved_slot.sql'));
    check('migration crée la table', $pdo->query("SELECT to_regclass('reserved_slot')")->fetchColumn() !== null);
    $pdo->exec(
        "INSERT INTO reserved_slot (title, starts_at, ends_at, category, external_id)
         VALUES ('A', '2026-11-28T10:00:00Z', '2026-11-28T11:00:00Z', 'Pro', 'event-1')"
    );
    check('unicité catégorie-identifiant appliquée', throws(static fn() => $pdo->exec(
        "INSERT INTO reserved_slot (title, starts_at, ends_at, category, external_id)
         VALUES ('B', '2026-11-28T12:00:00Z', '2026-11-28T13:00:00Z', 'Pro', 'event-1')"
    )));
    check('identifiant réutilisable dans une autre catégorie', $pdo->exec(
        "INSERT INTO reserved_slot (title, starts_at, ends_at, category, external_id)
         VALUES ('B', '2026-11-28T12:00:00Z', '2026-11-28T13:00:00Z', 'Perso', 'event-1')"
    ) === 1);
    check('intervalle inférieur à une minute refusé', throws(static fn() => $pdo->exec(
        "INSERT INTO reserved_slot (title, starts_at, ends_at, category, external_id)
         VALUES ('C', '2026-11-28T14:00:00Z', '2026-11-28T14:00:59Z', 'Pro', 'event-2')"
    )));
    check('précision sous la seconde refusée', throws(static fn() => $pdo->exec(
        "INSERT INTO reserved_slot (title, starts_at, ends_at, category, external_id)
         VALUES ('C', '2026-11-28T14:00:00.001Z', '2026-11-28T14:01:00Z', 'Pro', 'event-2')"
    )));
    $repository = new ReservedSlotRepository($pdo);
    $slot = ReservedSlot::create([
        'title' => 'Créneau importé',
        'starts_at' => '2026-11-28T10:00:00Z',
        'ends_at' => '2026-11-28T11:00:00Z',
        'category' => 'Pro',
        'external_id' => 'event-repository',
    ]);
    $inserted = $repository->upsert($slot);
    $updated = $repository->upsert(ReservedSlot::create([
        'title' => 'Créneau mis à jour',
        'starts_at' => '2026-11-28T10:00:00Z',
        'ends_at' => '2026-11-28T11:30:00Z',
        'category' => 'Pro',
        'external_id' => 'event-repository',
    ]));
    check('upsert PostgreSQL idempotent', $inserted->id === $updated->id && $updated->title === 'Créneau mis à jour');
    $pdo->exec(
        "CREATE TABLE task (
            id BIGINT PRIMARY KEY, title TEXT NOT NULL, status TEXT NOT NULL
        )"
    );
    check('conflits absents tant que le schéma de planification est absent', $repository->findConflictingScheduledTasks($updated) === []);
    $pdo->exec('ALTER TABLE task ADD COLUMN scheduled_start TIMESTAMPTZ, ADD COLUMN scheduled_end TIMESTAMPTZ');
    $pdo->exec(
        "INSERT INTO task VALUES (1, 'Tâche planifiée', 'scheduled', '2026-11-28T10:30:00Z', '2026-11-28T11:30:00Z')"
    );
    $conflicts = $repository->findConflictingScheduledTasks($updated);
    check('lecture des conflits scheduled PostgreSQL', count($conflicts) === 1 && $conflicts[0]['id'] === 1);
    $boundarySlot = $repository->upsert(ReservedSlot::create([
        'title' => 'Créneau à la borne',
        'starts_at' => '2026-11-28T11:00:00Z',
        'ends_at' => '2026-11-28T11:30:00Z',
        'category' => 'Pro',
        'external_id' => 'event-boundary',
    ]));
    $fractionalPeriod = $repository->findAll(
        new DateTimeImmutable('2026-11-28T11:00:00Z'),
        new DateTimeImmutable('2026-11-28T11:00:00.500000Z'),
        Category::Pro,
    );
    check('borne de période avec fractions de seconde conservée', count(array_filter(
        $fractionalPeriod,
        static fn(ReservedSlot $item): bool => $item->id === $boundarySlot->id,
    )) === 1);
    check('lecture période PostgreSQL', count($repository->findAll(
        new DateTimeImmutable('2026-11-28T11:00:00Z'),
        new DateTimeImmutable('2026-11-28T12:00:00Z'),
        Category::Pro,
    )) === 2);
    $pdo->exec(file_get_contents(__DIR__ . '/../bin/rollback_006_reserved_slot.sql'));
    check('migration inverse supprime la table', $pdo->query("SELECT to_regclass('reserved_slot')")->fetchColumn() === null);
} finally {
    $pdo->exec('SET search_path TO public');
    $pdo->exec('DROP SCHEMA "' . $schema . '" CASCADE');
}

exit($failures === 0 ? 0 : 1);
