<?php

declare(strict_types=1);

namespace App\Task;

use PDO;
use Throwable;

/** Shared transaction protocol for task, dependency and meeting mutations. */
final class SchedulingPersistence
{
    private static int $savepoint = 0;

    public static function atomic(PDO $pdo, callable $operation): mixed
    {
        $owns = !$pdo->inTransaction();
        $savepoint = 'scheduling_' . ++self::$savepoint;
        if ($owns) {
            $pdo->beginTransaction();
        } else {
            $pdo->exec('SAVEPOINT ' . $savepoint);
        }
        try {
            if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') {
                $pdo->query('SELECT pg_advisory_xact_lock(151515)');
                if ($pdo->query('SHOW transaction_isolation')->fetchColumn() !== 'read committed') {
                    throw new \LogicException('La planification exige une transaction READ COMMITTED.');
                }
            }
            $result = $operation();
            if ($owns) {
                $pdo->commit();
            } else {
                $pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
            }
            return $result;
        } catch (Throwable $e) {
            if ($owns) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
            } else {
                $pdo->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
                $pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
            }
            throw $e;
        }
    }

    public static function validateDependencies(PDO $pdo): void
    {
        $row = $pdo->query(
            "SELECT t.id AS task_id, t.title AS task_title, t.scheduled_start AS task_start,
                    t.scheduled_end AS task_end, r.id AS required_id, r.title AS required_title,
                    r.scheduled_start AS required_start, r.scheduled_end AS required_end
             FROM task_dependency d JOIN task t ON t.id = d.task_id
             JOIN task r ON r.id = d.required_task_id
             WHERE t.status = 'scheduled'
               AND (r.status NOT IN ('scheduled', 'in_progress', 'done')
                    OR (r.status = 'scheduled' AND r.scheduled_end > t.scheduled_start))
             ORDER BY t.id, r.id LIMIT 1"
        )->fetch();
        if ($row !== false) {
            $taskRange = self::range($row['task_start'], $row['task_end']);
            $requiredRange = self::range($row['required_start'], $row['required_end']);
            throw new ValidationException(['requirements' => "La tâche #{$row['task_id']} « {$row['task_title']} » $taskRange a un prérequis incompatible #{$row['required_id']} « {$row['required_title']} » $requiredRange."]);
        }
    }

    public static function validateTask(PDO $pdo, Task $task): void
    {
        if ($task->status !== Status::Scheduled) {
            return;
        }
        $a = $task->toArray();
        $stmt = $pdo->prepare(
            "SELECT 'task' AS kind, id, title, scheduled_start AS starts_at, scheduled_end AS ends_at
             FROM task WHERE status = 'scheduled' AND id <> ? AND scheduled_start < ? AND scheduled_end > ?
             UNION ALL
             SELECT 'reserved_slot', id, title, starts_at, ends_at FROM reserved_slot WHERE starts_at < ? AND ends_at > ?
             ORDER BY starts_at, id LIMIT 1"
        );
        $stmt->execute([$task->id ?? 0, $a['scheduled_end'], $a['scheduled_start'], $a['scheduled_end'], $a['scheduled_start']]);
        $conflict = $stmt->fetch();
        if ($conflict !== false) {
            $start = (new \DateTimeImmutable((string) $conflict['starts_at']))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
            $end = (new \DateTimeImmutable((string) $conflict['ends_at']))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
            throw new ValidationException(['schedule' => "Conflit {$conflict['kind']} #{$conflict['id']} « {$conflict['title']} » [$start, $end)."]);
        }

    }

    private static function range(?string $start, ?string $end): string
    {
        if ($start === null || $end === null) {
            return '(sans plage)';
        }
        $format = static fn(string $value): string => (new \DateTimeImmutable($value))
            ->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
        return '[' . $format($start) . ', ' . $format($end) . ')';
    }
}
