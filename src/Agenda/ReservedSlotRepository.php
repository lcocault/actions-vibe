<?php

declare(strict_types=1);

namespace App\Agenda;

use App\Task\Category;
use DateTimeImmutable;
use PDO;

final class ReservedSlotRepository
{
    private const COLUMNS = 'id, title, starts_at, ends_at, category, external_id, created_at, updated_at';

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function upsert(ReservedSlot $slot): ReservedSlot
    {
        $data = $slot->toArray();
        $stmt = $this->pdo->prepare(
            'INSERT INTO reserved_slot (title, starts_at, ends_at, category, external_id)
             VALUES (?, ?, ?, ?, ?)
             ON CONFLICT (category, external_id) DO UPDATE
             SET title = EXCLUDED.title, starts_at = EXCLUDED.starts_at, ends_at = EXCLUDED.ends_at, updated_at = clock_timestamp()
             RETURNING ' . self::COLUMNS
        );
        $stmt->execute([$data['title'], $data['starts_at'], $data['ends_at'], $data['category'], $data['external_id']]);
        return ReservedSlot::fromRow($stmt->fetch());
    }

    public function exists(Category $category, string $externalId): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM reserved_slot WHERE category = ? AND external_id = ?');
        $stmt->execute([$category->value, $externalId]);
        return $stmt->fetchColumn() !== false;
    }

    public function delete(Category $category, string $externalId): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM reserved_slot WHERE category = ? AND external_id = ?');
        $stmt->execute([$category->value, $externalId]);
        if ($stmt->rowCount() === 0) {
            throw new ReservedSlotNotFoundException();
        }
    }

    /**
     * @return list<ReservedSlot>
     */
    public function findAll(DateTimeImmutable $periodStart, DateTimeImmutable $periodEnd, ?Category $category = null): array
    {
        if ($periodEnd <= $periodStart) {
            throw new \InvalidArgumentException('La fin de période doit être postérieure au début.');
        }
        $sql = 'SELECT ' . self::COLUMNS . ' FROM reserved_slot WHERE starts_at < ? AND ends_at > ?';
        $formatBound = static fn(DateTimeImmutable $bound): string => $bound->setTimezone(new \DateTimeZone('UTC'))
            ->format($bound->format('u') === '000000' ? 'Y-m-d\TH:i:s\Z' : 'Y-m-d\TH:i:s.u\Z');
        $params = [
            $formatBound($periodEnd),
            $formatBound($periodStart),
        ];
        if ($category !== null) {
            $sql .= ' AND category = ?';
            $params[] = $category->value;
        }
        $stmt = $this->pdo->prepare($sql . ' ORDER BY starts_at ASC, id ASC');
        $stmt->execute($params);
        return array_map(static fn(array $row): ReservedSlot => ReservedSlot::fromRow($row), $stmt->fetchAll());
    }

    /**
     * Returns scheduled tasks overlapping this meeting. Scheduled-task columns are added by the
     * separate task-scheduling migration; meetings themselves are accepted even when conflicts exist.
     *
     * @return list<array{id:int,title:string,scheduled_start:string,scheduled_end:string}>
     */
    public function findConflictingScheduledTasks(ReservedSlot $slot): array
    {
        try {
            $stmt = $this->pdo->prepare(
                "SELECT id, title, scheduled_start, scheduled_end FROM task
                 WHERE status = 'scheduled' AND scheduled_start < ? AND scheduled_end > ?
                 ORDER BY scheduled_start ASC, id ASC"
            );
            $stmt->execute([$slot->endsAt->format('Y-m-d\TH:i:s\Z'), $slot->startsAt->format('Y-m-d\TH:i:s\Z')]);
        } catch (\PDOException $e) {
            if ($e->getCode() === '42703') {
                return [];
            }
            throw $e;
        }
        return array_map(static fn(array $row): array => [
            'id' => (int) $row['id'],
            'title' => (string) $row['title'],
            'scheduled_start' => (string) $row['scheduled_start'],
            'scheduled_end' => (string) $row['scheduled_end'],
        ], $stmt->fetchAll());
    }
}
