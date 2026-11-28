<?php

declare(strict_types=1);

namespace App\Agenda;

use App\Task\Category;
use DateTimeImmutable;
use DateTimeZone;
use PDO;

final class AgendaRepository
{
    public const MAX_PERIOD_DAYS = 31;

    private readonly ReservedSlotRepository $reservedSlots;

    public function __construct(private readonly PDO $pdo)
    {
        $this->reservedSlots = new ReservedSlotRepository($pdo);
    }

    /**
     * @return list<array{kind:string,id:int,title:string,category:string,starts_at:string,ends_at:string,external_id:?string,conflict:bool,overdue:bool}>
     */
    public function findAll(
        DateTimeImmutable $periodStart,
        DateTimeImmutable $periodEnd,
        ?Category $category = null,
        ?DateTimeImmutable $now = null,
    ): array {
        if ($periodEnd <= $periodStart) {
            throw new \InvalidArgumentException('La fin de période doit être postérieure au début.');
        }
        if ($periodEnd->getTimestamp() - $periodStart->getTimestamp() > self::MAX_PERIOD_DAYS * 86400) {
            throw new \InvalidArgumentException('La période ne peut pas dépasser ' . self::MAX_PERIOD_DAYS . ' jours.');
        }

        $formatBound = static fn(DateTimeImmutable $bound): string => $bound->setTimezone(new DateTimeZone('UTC'))
            ->format($bound->format('u') === '000000' ? 'Y-m-d\TH:i:s\Z' : 'Y-m-d\TH:i:s.u\Z');
        $start = $formatBound($periodStart);
        $end = $formatBound($periodEnd);
        $taskSql = "SELECT id, title, category, scheduled_start AS starts_at, scheduled_end AS ends_at
                    FROM task
                    WHERE status = 'scheduled' AND scheduled_start < ? AND scheduled_end > ?";
        $taskParams = [$end, $start];
        $tasks = $this->pdo->prepare($taskSql . ' ORDER BY scheduled_start ASC, id ASC');
        $tasks->execute($taskParams);
        $taskItems = array_map(fn(array $row): array => [
            'kind' => 'task',
            'id' => (int) $row['id'],
            'title' => (string) $row['title'],
            'category' => (string) $row['category'],
            'starts_at' => $this->formatInstant(new DateTimeImmutable((string) $row['starts_at'])),
            'ends_at' => $this->formatInstant(new DateTimeImmutable((string) $row['ends_at'])),
            'external_id' => null,
            'conflict' => false,
            'overdue' => new DateTimeImmutable((string) $row['ends_at']) <= ($now ?? new DateTimeImmutable()),
        ], $tasks->fetchAll());

        $meetingItems = array_map(static function (ReservedSlot $slot): array {
            $data = $slot->toArray();
            return [
                'kind' => 'meeting',
                'id' => $slot->id,
                'title' => $slot->title,
                'category' => $slot->category->value,
                'starts_at' => $data['starts_at'],
                'ends_at' => $data['ends_at'],
                'external_id' => $slot->externalId,
                'conflict' => false,
                'overdue' => false,
            ];
        }, $this->reservedSlots->findAll($periodStart, $periodEnd));

        foreach ($taskItems as &$task) {
            foreach ($meetingItems as $meeting) {
                if ($task['starts_at'] < $meeting['ends_at'] && $task['ends_at'] > $meeting['starts_at']) {
                    $task['conflict'] = true;
                    break;
                }
            }
        }
        unset($task);
        foreach ($meetingItems as &$meeting) {
            foreach ($taskItems as $task) {
                if ($task['starts_at'] < $meeting['ends_at'] && $task['ends_at'] > $meeting['starts_at']) {
                    $meeting['conflict'] = true;
                    break;
                }
            }
        }
        unset($meeting);

        $items = [...$taskItems, ...$meetingItems];
        usort($items, static fn(array $a, array $b): int => strcmp($a['starts_at'], $b['starts_at'])
            ?: strcmp($a['kind'], $b['kind'])
            ?: ($a['id'] <=> $b['id']));
        if ($category !== null) {
            $items = array_values(array_filter($items, static fn(array $item): bool => $item['category'] === $category->value));
        }
        return $items;
    }

    private function formatInstant(DateTimeImmutable $instant): string
    {
        $utc = $instant->setTimezone(new DateTimeZone('UTC'));
        return $utc->format($utc->format('u') === '000000' ? 'Y-m-d\TH:i:s\Z' : 'Y-m-d\TH:i:s.u\Z');
    }
}
