<?php

declare(strict_types=1);

// Tests sans dépendance : php tests/TaskTest.php (code de sortie 1 en cas d'échec).

require __DIR__ . '/../src/autoload.php';

use App\Task\Category;
use App\Task\Importance;
use App\Task\InvalidTransitionException;
use App\Task\Project;
use App\Task\Recurrence;
use App\Task\Status;
use App\Task\Task;
use App\Task\ValidationException;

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

$valid = ['title' => '  Écrire le rapport ', 'category' => 'Pro'];

$t = Task::create($valid);
check('création minimale', $t->title === 'Écrire le rapport' && $t->status === Status::AFaire && $t->completedAt === null);
check('titre vide refusé', throws(fn() => Task::create(['title' => ' ', 'category' => 'Pro']), ValidationException::class));
check('catégorie invalide refusée', throws(fn() => Task::create(['title' => 'x', 'category' => 'Autre']), ValidationException::class));
check('date invalide refusée', throws(fn() => Task::create($valid + ['due_date' => '2026-02-30']), ValidationException::class));
check('durée nulle refusée', throws(fn() => Task::create($valid + ['duration_minutes' => 0]), ValidationException::class));
check('durée texte acceptée', Task::create($valid + ['duration_minutes' => '45'])->durationMinutes === 45);
check('périodicité sans date refusée', throws(fn() => Task::create($valid + ['recurrence' => 'mensuelle']), ValidationException::class));
check('périodicité inconnue refusée', throws(fn() => Task::create($valid + ['due_date' => '2026-01-01', 'recurrence' => 'x']), ValidationException::class));

try {
    Task::create(['title' => '', 'category' => 'X', 'duration_minutes' => -1]);
} catch (ValidationException $e) {
    check('toutes les erreurs remontées', array_keys($e->errors) === ['title', 'category', 'duration_minutes']);
}

// Cycle de vie
$scheduled = $t->schedule('2026-10-11T09:00:00Z', '2026-10-11T09:00:01Z');
check('à faire -> planifiée', $scheduled->status === Status::Scheduled);
check('planifiée -> planifiée modifie la plage', Status::Scheduled->canTransitionTo(Status::Scheduled)
    && $scheduled->schedule('2026-10-11T10:00:00Z', '2026-10-11T11:00:00Z')->scheduledEnd?->format(DATE_ATOM) === '2026-10-11T11:00:00+00:00');
check('bornes égales refusées', throws(fn() => $t->schedule('2026-10-11T09:00:00Z', '2026-10-11T09:00:00Z'), ValidationException::class));
check('bornes inversées refusées', throws(fn() => $t->schedule('2026-10-11T09:00:01Z', '2026-10-11T09:00:00Z'), ValidationException::class));
check('heure sans fuseau refusée', throws(fn() => $t->schedule('2026-10-11T09:00:00', '2026-10-11T09:00:01Z'), ValidationException::class));
$started = $scheduled->start();
check('planifiée -> en cours', $started->status === Status::EnCours && $started->scheduledStart === null);
$done = $started->complete(new DateTimeImmutable('2026-10-11 10:00:00'));
check('en cours -> terminée avec date de clôture', $done->status === Status::Terminee && $done->completedAt !== null);
check('terminée -> en cours interdit', throws(fn() => $done->start(), InvalidTransitionException::class));
check('terminée -> terminée interdit', throws(fn() => $done->complete(), InvalidTransitionException::class));
$reopened = $done->reopen();
check('terminée -> à faire efface la clôture', $reopened->status === Status::Todo && $reopened->completedAt === null);
check('à faire -> en cours direct', $t->start()->status === Status::InProgress);
check('en cours -> à faire', $t->start()->reopen()->status === Status::Todo);
check('à faire -> terminée direct', $t->complete()->status === Status::Done && $t->complete()->completedAt !== null);
$scheduledDone = $scheduled->complete();
check('planifiée -> terminée efface la plage et clôture', $scheduledDone->status === Status::Done
    && $scheduledDone->completedAt !== null && $scheduledDone->scheduledStart === null && $scheduledDone->scheduledEnd === null);
check('planifiée -> à faire efface la plage', $scheduled->reopen()->scheduledStart === null && $scheduled->reopen()->scheduledEnd === null);
check('en cours ou terminée -> planifiée interdit',
    throws(fn() => $started->schedule('2026-10-11T10:00:00Z', '2026-10-11T11:00:00Z'), InvalidTransitionException::class)
    && throws(fn() => $done->schedule('2026-10-11T10:00:00Z', '2026-10-11T11:00:00Z'), InvalidTransitionException::class));
check('immutabilité', $t->status === Status::AFaire);

// Modification
$edited = $done->with(['title' => 'Nouveau']);
check('with conserve le statut', $edited->title === 'Nouveau' && $edited->status === Status::Terminee);
check('with revalide', throws(fn() => $t->with(['title' => '']), ValidationException::class));

// Périodicité
$rec = Task::create($valid + ['due_date' => '2026-01-31', 'recurrence' => 'mensuelle', 'duration_minutes' => 30]);
$next = $rec->schedule('2026-01-30T09:00:00Z', '2026-01-30T10:00:00Z')->start()->complete()->nextOccurrence();
check('occurrence suivante : fin de mois', $next?->dueDate?->format('Y-m-d') === '2026-02-28' && $next->status === Status::AFaire);
check('occurrence après clôture directe ou planifiée',
    $rec->complete()->nextOccurrence()?->dueDate?->format('Y-m-d') === '2026-02-28'
    && $rec->schedule('2026-01-30T09:00:00Z', '2026-01-30T10:00:00Z')->complete()->nextOccurrence()?->dueDate?->format('Y-m-d') === '2026-02-28');
check('occurrence conserve les champs', $next?->durationMinutes === 30 && $next->id === null);
check('pas d\'occurrence sans périodicité', $t->nextOccurrence() === null);
check('quotidienne', Recurrence::Quotidienne->next(new DateTimeImmutable('2026-12-31'))->format('Y-m-d') === '2027-01-01');
check('hebdomadaire', Recurrence::Hebdomadaire->next(new DateTimeImmutable('2026-10-11'))->format('Y-m-d') === '2026-10-18');
check('annuelle bissextile', Recurrence::Annuelle->next(new DateTimeImmutable('2024-02-29'))->format('Y-m-d') === '2025-02-28');

// Projet et conclusions
$pc = Task::create($valid + ['project' => '  Alpha ', 'conclusions' => 'Livré']);
check('projet et conclusions', $pc->project === 'Alpha' && $pc->conclusions === 'Livré');
check('projet vide -> null', Task::create($valid + ['project' => ' '])->project === null);
check('projet trop long refusé', throws(fn() => Task::create($valid + ['project' => str_repeat('x', 256)]), ValidationException::class));
check('conclusions non texte refusées', throws(fn() => Task::create($valid + ['conclusions' => 12]), ValidationException::class));
check('conclusions conservées par complete()', $pc->schedule('2026-01-30T09:00:00Z', '2026-01-30T10:00:00Z')->start()->complete()->conclusions === 'Livré');

// Hydratation
check('importance par défaut : Mineure', Task::create($valid)->importance === Importance::Mineure);
check('importance Critique acceptée', Task::create($valid + ['importance' => 'Critique'])->importance === Importance::Critique);
check('importance invalide refusée', throws(fn() => Task::create($valid + ['importance' => 'Haute']), ValidationException::class));
check('importance conservée par with()', Task::create($valid + ['importance' => 'Majeure'])->with(['title' => 'Z'])->importance === Importance::Majeure);

$row = Task::fromRow(['id' => '7', 'title' => 'A', 'category' => 'Perso', 'due_date' => '2026-05-01', 'recurrence' => null,
    'duration_minutes' => null, 'description' => null, 'project' => 'Alpha', 'conclusions' => null, 'status' => 'en_cours', 'completed_at' => null]);
check('fromRow', $row->id === 7 && $row->project === 'Alpha' && $row->status === Status::EnCours && $row->dueDate?->format('Y-m-d') === '2026-05-01');

// Projet
$p = Project::create(['name' => '  Alpha ', 'category' => 'Pro']);
check('projet : nom nettoyé, catégorie', $p->name === 'Alpha' && $p->category === Category::Pro);
check('projet : nom vide refusé', throws(fn() => Project::create(['name' => ' ', 'category' => 'Pro']), ValidationException::class));
check('projet : catégorie invalide refusée', throws(fn() => Project::create(['name' => 'A', 'category' => 'x']), ValidationException::class));
check('projet : with() change la catégorie', $p->with(['category' => 'Perso'])->category === Category::Perso);

exit($failures === 0 ? 0 : 1);
