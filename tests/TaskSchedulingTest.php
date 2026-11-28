<?php

declare(strict_types=1);

require __DIR__ . '/../src/autoload.php';

use App\Database;
use App\Config;
use App\Task\DependencyRepository;
use App\Task\Status;
use App\Task\Task;
use App\Task\TaskRepository;
use App\Task\ValidationException;

$pdo = Database::connection();
$schema = 'task_scheduling_test_' . bin2hex(random_bytes(6));
$pdo->exec('CREATE SCHEMA "' . $schema . '"');
$pdo->exec('SET search_path TO "' . $schema . '"');
$failures = 0;
function check(string $name, bool $ok): void
{
    global $failures;
    echo ($ok ? 'OK   ' : 'FAIL ') . $name . PHP_EOL;
    $failures += $ok ? 0 : 1;
}
function rejected(callable $fn): bool
{
    try {
        $fn();
        return false;
    } catch (ValidationException) {
        return true;
    }
}
function errorMessage(callable $fn): string
{
    try {
        $fn();
        return '';
    } catch (ValidationException $e) {
        return implode(' ', $e->errors);
    }
}

try {
    foreach (glob(__DIR__ . '/../migrations/00[1-6]*.sql') as $file) {
        $pdo->exec(file_get_contents($file));
    }
    $pdo->exec(file_get_contents(__DIR__ . '/../migrations/007_task_scheduling.sql'));
    $pdo->exec(file_get_contents(__DIR__ . '/../bin/rollback_007_task_scheduling.sql'));
    check('migration et retour arrière sur base vide', $pdo->query('SELECT count(*) FROM task')->fetchColumn() === 0);
    $pdo->exec("INSERT INTO task (title, category, due_date, recurrence, status, completed_at)
        VALUES ('Ancienne', 'Pro', '2026-01-01', 'mensuelle', 'terminee', '2026-01-02T10:00:00Z'),
               ('Sans projet', 'Perso', NULL, NULL, 'en_cours', NULL),
               ('Prérequis', 'Pro', NULL, NULL, 'a_faire', NULL)");
    $pdo->exec('INSERT INTO task_dependency VALUES (2, 3)');
    $pdo->exec(file_get_contents(__DIR__ . '/../migrations/007_task_scheduling.sql'));
    $tasks = new TaskRepository($pdo);
    $deps = new DependencyRepository($pdo);
    check('migration conserve état et données', $tasks->find(1)->status === Status::Done
        && $tasks->find(1)->recurrence !== null && $tasks->find(1)->completedAt !== null
        && $tasks->find(2)->status === Status::InProgress && $tasks->find(2)->project === null
        && $deps->requirementsOf(2) === [3]);

    $a = $tasks->insert(Task::create(['title' => 'A', 'category' => 'Pro']));
    $b = $tasks->insert(Task::create(['title' => 'B', 'category' => 'Perso']));
    $c = $tasks->insert(Task::create(['title' => 'C', 'category' => 'Pro']));
    $a = $a->schedule('2027-01-01T10:00:00Z', '2027-01-01T10:00:01Z');
    check('plage une seconde sans projet', $tasks->update($a));
    $a = $tasks->find($a->id);
    check('prérequis non planifié refusé', rejected(fn() => $tasks->updateWithRequirements(
        $b->schedule('2027-01-01T10:00:01Z', '2027-01-01T11:00:00Z'), [$c->id])));
    $message = errorMessage(fn() => $tasks->updateWithRequirements(
        $b->schedule('2027-01-01T10:00:01Z', '2027-01-01T11:00:00Z'), [$c->id]));
    check('motif prérequis inclut titres et plages', str_contains($message, '« B »')
        && str_contains($message, '2027-01-01T10:00:01Z') && str_contains($message, '« C »')
        && str_contains($message, 'sans plage'));
    check('prérequis planifié adjacent accepté', $tasks->updateWithRequirements(
        $b->schedule('2027-01-01T10:00:01Z', '2027-01-01T11:00:00Z'), [$a->id]));
    $b = $tasks->find($b->id);
    check('chevauchement inter-catégorie refusé', rejected(fn() => $tasks->update(
        $c->schedule('2027-01-01T10:30:00Z', '2027-01-01T10:30:01Z'))));
    $message = errorMessage(fn() => $tasks->update(
        $c->schedule('2027-01-01T10:30:00Z', '2027-01-01T10:30:01Z')));
    check('motif chevauchement identifie plage et titre', str_contains($message, '« B »')
        && str_contains($message, '2027-01-01T10:00:01Z') && str_contains($message, '2027-01-01T11:00:00Z'));
    check('déplanification prérequis refusée', rejected(fn() => $tasks->update($a->reopen())));
    check('démarrage du prérequis planifié permis', $tasks->update($a->start()));
    $startedPrerequisite = $tasks->find($a->id);
    check('abandon du prérequis en cours refusé', rejected(fn() => $tasks->update($startedPrerequisite->reopen()))
        && $tasks->find($a->id)->status === Status::InProgress);
    check('clôture du prérequis en cours permise', $tasks->update($startedPrerequisite->complete()));
    $donePrerequisite = $tasks->find($a->id);
    check('réouverture du prérequis terminé refusée', rejected(fn() => $tasks->update($donePrerequisite->reopen()))
        && $tasks->find($a->id)->status === Status::Done);
    $deps->remove($b->id, $a->id);
    check('réouverture permise sans dépendante planifiée', $tasks->update($donePrerequisite->reopen()));
    $a = $tasks->find($a->id)->schedule('2027-01-01T10:00:00Z', '2027-01-01T10:00:01Z');
    $tasks->update($a);
    $a = $tasks->find($a->id);
    $deps->add($b->id, $a->id);
    check('déplacement prérequis après dépendante refusé', rejected(fn() => $tasks->update(
        $a->with(['scheduled_start' => '2027-01-01T11:00:00Z', 'scheduled_end' => '2027-01-01T11:01:00Z']))));
    $message = errorMessage(fn() => $tasks->update(
        $a->with(['scheduled_start' => '2027-01-01T11:00:00Z', 'scheduled_end' => '2027-01-01T11:01:00Z'])));
    check('motif inclut les plages des deux tâches', str_contains($message, '« A »')
        && str_contains($message, '« B »') && str_contains($message, '2027-01-01T11:01:00Z')
        && str_contains($message, '2027-01-01T10:00:01Z'));
    check('ajout prérequis incohérent refusé', rejected(fn() => $deps->add($b->id, $c->id)));
    check('remplacement incohérent annulé', rejected(fn() => $deps->replaceRequirements($b->id, [$c->id]))
        && $deps->requirementsOf($b->id) === [$a->id]);
    $cScheduled = $c->schedule('2027-01-01T09:00:00Z', '2027-01-01T09:01:00Z');
    $tasks->update($cScheduled);
    check('modification plage et prérequis atomique', $tasks->updateWithRequirements(
        $b->with(['scheduled_start' => '2027-01-01T09:01:00Z', 'scheduled_end' => '2027-01-01T09:30:00Z']), [$c->id]));
    check('prérequis remplacé', $deps->requirementsOf($b->id) === [$c->id]);
    $pdo->exec("INSERT INTO reserved_slot (title, starts_at, ends_at, category, external_id)
        VALUES ('Réunion', '2027-01-01T13:00:00Z', '2027-01-01T14:00:00Z', 'Perso', 'meeting')");
    $meetingConflict = $tasks->insert(Task::create(['title' => 'D', 'category' => 'Pro']));
    check('réunion inter-catégorie bloque', rejected(fn() => $tasks->update(
        $meetingConflict->schedule('2027-01-01T13:30:00Z', '2027-01-01T13:31:00Z'))));
    check('réunion adjacente acceptée', $tasks->update(
        $meetingConflict->schedule('2027-01-01T14:00:00Z', '2027-01-01T14:00:01Z')));
    $meetingConflict = $tasks->find($meetingConflict->id);
    $pdo->exec("INSERT INTO reserved_slot (title, starts_at, ends_at, category, external_id)
        VALUES ('Import conflictuel', '2027-01-01T14:00:00Z', '2027-01-01T14:01:00Z', 'Perso', 'import')");
    check('modification sans déplacer la plage conflictuelle', $tasks->update($meetingConflict->with(['title' => 'D édité'])));
    $meetingConflict = $tasks->find($meetingConflict->id);
    check('démarrage reste permis après import conflictuel', $tasks->update($meetingConflict->start()));
    $meetingConflict = $tasks->insert(Task::create(['title' => 'E', 'category' => 'Pro'])
        ->schedule('2027-01-01T15:00:00Z', '2027-01-01T15:00:01Z'));
    check('retard calculé à la fin', $meetingConflict->isOverdue(new DateTimeImmutable('2027-01-01T15:00:01Z')));
    check('statut inchangé au retard', $meetingConflict->status === Status::Scheduled);
    $other = new PDO(
        'pgsql:host=' . Config::get('DB_HOST', 'localhost') . ';port=' . Config::get('DB_PORT', '5432') . ';dbname=' . Config::get('DB_NAME', 'actions'),
        Config::get('DB_USER', ''),
        Config::get('DB_PASSWORD', ''),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC],
    );
    $other->exec('SET search_path TO "' . $schema . '"');
    $other->exec("SET lock_timeout = '100ms'");
    $waiting = (new TaskRepository($other))->find($a->id);
    $pdo->beginTransaction();
    $pdo->query('SELECT pg_advisory_xact_lock(151515)');
    try {
        (new TaskRepository($other))->update($waiting->with(['title' => 'Concurrent']));
        $blocked = false;
    } catch (PDOException $e) {
        $blocked = $e->getCode() === '55P03';
    } finally {
        $pdo->rollBack();
    }
    check('mutation concurrente attend le verrou commun', $blocked);
    check('retour arrière refuse tâches planifiées', (function () use ($pdo): bool {
        try {
            $pdo->exec(file_get_contents(__DIR__ . '/../bin/rollback_007_task_scheduling.sql'));
            return false;
        } catch (PDOException) {
            $pdo->exec('ROLLBACK');
            return true;
        }
    })());
    $pdo->exec("UPDATE task SET status = 'todo', scheduled_start = NULL, scheduled_end = NULL WHERE status = 'scheduled'");
    $pdo->exec(file_get_contents(__DIR__ . '/../bin/rollback_007_task_scheduling.sql'));
    check('retour arrière conserve anciennes données', $pdo->query("SELECT status FROM task WHERE id = 1")->fetchColumn() === 'terminee'
        && $pdo->query('SELECT count(*) FROM task_dependency WHERE task_id = 2 AND required_task_id = 3')->fetchColumn() === 1);
    $pdo->exec(file_get_contents(__DIR__ . '/../migrations/007_task_scheduling.sql'));
    check('migration réapplicable après retour', $tasks->find(1)->status === Status::Done);
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $pdo->exec('SET search_path TO public');
    $pdo->exec('DROP SCHEMA "' . $schema . '" CASCADE');
}
exit($failures === 0 ? 0 : 1);
