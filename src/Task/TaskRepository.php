<?php

declare(strict_types=1);

namespace App\Task;

use PDO;

/** Persistance des tâches (table `task`). */
final class TaskRepository
{
    private const COLUMNS = 'id, title, category, importance, due_date, recurrence, duration_minutes, description, project, conclusions, status, completed_at, scheduled_start, scheduled_end';

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function find(int $id): ?Task
    {
        $stmt = $this->pdo->prepare('SELECT ' . self::COLUMNS . ' FROM task WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row === false ? null : Task::fromRow($row);
    }

    /** @return list<Task> triées par date butée (sans date en dernier), puis par identifiant */
    public function findAll(?Category $category = null, ?Status $status = null): array
    {
        $where = [];
        $params = [];
        if ($category !== null) {
            $where[] = 'category = ?';
            $params[] = $category->value;
        }
        if ($status !== null) {
            $where[] = 'status = ?';
            $params[] = $status->value;
        }
        $sql = 'SELECT ' . self::COLUMNS . ' FROM task'
            . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
            . ' ORDER BY due_date ASC NULLS LAST, id ASC';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return array_map(static fn(array $row): Task => Task::fromRow($row), $stmt->fetchAll());
    }

    /** Insère la tâche et retourne sa version persistée (avec identifiant). */
    public function insert(Task $task, ?array $requiredIds = null): Task
    {
        return SchedulingPersistence::atomic($this->pdo, function () use ($task, $requiredIds): Task {
            SchedulingPersistence::validateTask($this->pdo, $task);
            $stmt = $this->pdo->prepare(
                'INSERT INTO task (title, category, importance, due_date, recurrence, duration_minutes, description, project, conclusions, status, completed_at, scheduled_start, scheduled_end)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?) RETURNING ' . self::COLUMNS
            );
            $stmt->execute($this->values($task));
            $inserted = Task::fromRow($stmt->fetch());
            if ($requiredIds !== null) {
                (new DependencyRepository($this->pdo))->replaceRequirements((int) $inserted->id, $requiredIds);
            }
            SchedulingPersistence::validateDependencies($this->pdo);
            return $inserted;
        });
    }

    /** Enregistre l'état de la tâche ; retourne false si elle n'existe pas. */
    public function update(Task $task): bool
    {
        return $this->updateWithRequirements($task, null);
    }

    /** @param list<int>|null $requiredIds */
    public function updateWithRequirements(Task $task, ?array $requiredIds): bool
    {
        return SchedulingPersistence::atomic($this->pdo, function () use ($task, $requiredIds): bool {
            $current = $task->id === null ? null : $this->find($task->id);
            if ($current === null) {
                return false;
            }
            if ($task->originalVersion !== null && $task->originalVersion !== $current->version()) {
                throw new ValidationException(['task' => 'La tâche a été modifiée simultanément ; rechargez-la.']);
            }
            if ($current->status !== Status::Scheduled
                || $current->scheduledStart != $task->scheduledStart
                || $current->scheduledEnd != $task->scheduledEnd) {
                SchedulingPersistence::validateTask($this->pdo, $task);
            }
            $stmt = $this->pdo->prepare(
                'UPDATE task SET title = ?, category = ?, importance = ?, due_date = ?, recurrence = ?, duration_minutes = ?,
                     description = ?, project = ?, conclusions = ?, status = ?, completed_at = ?, scheduled_start = ?, scheduled_end = ?, updated_at = now()
                 WHERE id = ?'
            );
            $stmt->execute([...$this->values($task), $task->id]);
            if ($requiredIds !== null) {
                (new DependencyRepository($this->pdo))->replaceRequirements((int) $task->id, $requiredIds);
            }
            SchedulingPersistence::validateDependencies($this->pdo);
            return true;
        });
    }

    /** Supprime la tâche ; les liens de dépendance associés sont supprimés en cascade. */
    public function delete(int $id): bool
    {
        return SchedulingPersistence::atomic($this->pdo, function () use ($id): bool {
            $stmt = $this->pdo->prepare('DELETE FROM task WHERE id = ?');
            $stmt->execute([$id]);
            return $stmt->rowCount() > 0;
        });
    }

    /**
     * @param list<int> $ids
     * @return list<int> ceux des identifiants qui existent
     */
    public function existingIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare("SELECT id FROM task WHERE id IN ($in)");
        $stmt->execute(array_values($ids));
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Prérequis directs de plusieurs tâches.
     *
     * @param list<int> $taskIds
     * @return array<int,list<array{id:int,title:string,status:string}>> tâche => prérequis
     */
    public function requirementsFor(array $taskIds): array
    {
        if ($taskIds === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($taskIds), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT d.task_id, t.id, t.title, t.status
             FROM task_dependency d JOIN task t ON t.id = d.required_task_id
             WHERE d.task_id IN ($in) ORDER BY t.id"
        );
        $stmt->execute(array_values($taskIds));
        $result = [];
        foreach ($stmt->fetchAll() as $row) {
            $result[(int) $row['task_id']][] = [
                'id' => (int) $row['id'],
                'title' => (string) $row['title'],
                'status' => (string) $row['status'],
            ];
        }
        return $result;
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    /** @return list<mixed> */
    private function values(Task $task): array
    {
        $a = $task->toArray();
        return [
            $a['title'], $a['category'], $a['importance'], $a['due_date'], $a['recurrence'], $a['duration_minutes'],
            $a['description'], $a['project'], $a['conclusions'], $a['status'], $a['completed_at'],
            $a['scheduled_start'], $a['scheduled_end'],
        ];
    }
}
