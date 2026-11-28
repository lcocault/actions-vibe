<?php

declare(strict_types=1);

namespace App\Task;

use DateTimeImmutable;
use DateTimeZone;
use App\Agenda\ReservedSlot;

/** Tâche immuable, validée à la construction et lors des transitions. */
final class Task
{
    public const TITLE_MAX_LENGTH = 255;
    public const PROJECT_MAX_LENGTH = 255;

    private function __construct(
        public readonly ?int $id,
        public readonly string $title,
        public readonly Category $category,
        public readonly Importance $importance,
        public readonly ?DateTimeImmutable $dueDate,
        public readonly ?Recurrence $recurrence,
        public readonly ?int $durationMinutes,
        public readonly ?string $description,
        public readonly ?string $project,
        public readonly ?string $conclusions,
        public readonly Status $status,
        public readonly ?DateTimeImmutable $completedAt,
        public readonly ?DateTimeImmutable $scheduledStart = null,
        public readonly ?DateTimeImmutable $scheduledEnd = null,
        public readonly ?string $originalVersion = null,
    ) {
    }

    /**
     * Crée une nouvelle tâche (statut « à faire ») à partir de données brutes (API, formulaire).
     *
     * @param array<string,mixed> $data
     * @throws ValidationException
     */
    public static function create(array $data): self
    {
        $fields = self::validate($data);
        $task = new self(null, ...$fields, status: Status::Todo, completedAt: null);
        $schedule = array_intersect_key($data, array_flip(['status', 'scheduled_start', 'scheduled_end']));
        return $schedule === [] ? $task : $task->with($schedule);
    }

    /**
     * Reconstitue une tâche depuis une ligne de base (sans re-validation métier stricte).
     *
     * @param array<string,mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $status = Status::fromInput((string) $row['status']);
        $task = new self(
            (int) $row['id'],
            (string) $row['title'],
            Category::from((string) $row['category']),
            Importance::from((string) ($row['importance'] ?? Importance::Mineure->value)),
            isset($row['due_date']) ? new DateTimeImmutable((string) $row['due_date']) : null,
            isset($row['recurrence']) ? Recurrence::from((string) $row['recurrence']) : null,
            isset($row['duration_minutes']) ? (int) $row['duration_minutes'] : null,
            $row['description'] ?? null,
            $row['project'] ?? null,
            $row['conclusions'] ?? null,
            $status,
            isset($row['completed_at']) ? new DateTimeImmutable((string) $row['completed_at']) : null,
            isset($row['scheduled_start']) ? new DateTimeImmutable((string) $row['scheduled_start']) : null,
            isset($row['scheduled_end']) ? new DateTimeImmutable((string) $row['scheduled_end']) : null,
        );
        return $task->copyWithVersion($task->version());
    }

    /**
     * Retourne une copie modifiée, y compris transition et plage éventuelles.
     *
     * @param array<string,mixed> $changes
     * @throws ValidationException
     */
    public function with(array $changes): self
    {
        $data = array_replace($this->toArray(), $changes);
        $fields = self::validate($data);
        $target = is_string($data['status'] ?? null) ? Status::parse($data['status']) : null;
        if ($target === null) {
            throw new ValidationException(['status' => 'Statut invalide.']);
        }
        if ($target !== $this->status && !$this->status->canTransitionTo($target)) {
            throw new InvalidTransitionException($this->status, $target);
        }
        if ($target !== Status::Scheduled && $this->status === Status::Scheduled && $target !== $this->status) {
            $data['scheduled_start'] = $data['scheduled_end'] = null;
        }
        $start = $data['scheduled_start'] ?? null;
        $end = $data['scheduled_end'] ?? null;
        if ($target === Status::Scheduled) {
            $start = ReservedSlot::parseInstant($start);
            $end = ReservedSlot::parseInstant($end);
            if ($start === null || $end === null || $end <= $start) {
                throw new ValidationException(['schedule' => 'La plage doit comporter deux instants RFC 3339 à la seconde avec une fin postérieure au début.']);
            }
        } elseif (($start !== null && $start !== '') || ($end !== null && $end !== '')) {
            throw new ValidationException(['schedule' => 'Seule une tâche planifiée peut avoir une plage.']);
        } else {
            $start = $end = null;
        }
        $completed = $target === Status::Done
            ? ($this->status === Status::Done ? $this->completedAt : new DateTimeImmutable())
            : null;
        return new self($this->id, ...$fields, status: $target, completedAt: $completed,
            scheduledStart: $start, scheduledEnd: $end, originalVersion: $this->originalVersion);
    }

    public function start(): self
    {
        return $this->transition(Status::InProgress);
    }

    public function complete(?DateTimeImmutable $now = null): self
    {
        return $this->transition(Status::Terminee, $now ?? new DateTimeImmutable());
    }

    /** Remet une tâche à faire : déplanification, abandon ou réouverture. */
    public function reopen(): self
    {
        return $this->transition(Status::AFaire);
    }

    public function schedule(string $start, string $end): self
    {
        return $this->with(['status' => 'scheduled', 'scheduled_start' => $start, 'scheduled_end' => $end]);
    }

    public function isOverdue(?DateTimeImmutable $now = null): bool
    {
        return $this->status === Status::Scheduled && $this->scheduledEnd !== null
            && $this->scheduledEnd <= ($now ?? new DateTimeImmutable());
    }

    /**
     * Occurrence suivante d'une tâche périodique : nouvelle tâche « à faire » dont la date butée
     * est décalée d'une période. Null si la tâche n'est pas périodique.
     */
    public function nextOccurrence(): ?self
    {
        if ($this->recurrence === null || $this->dueDate === null) {
            return null;
        }
        return new self(
            null,
            $this->title,
            $this->category,
            $this->importance,
            $this->recurrence->next($this->dueDate),
            $this->recurrence,
            $this->durationMinutes,
            $this->description,
            $this->project,
            null,
            Status::AFaire,
            null,
        );
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'category' => $this->category->value,
            'importance' => $this->importance->value,
            'due_date' => $this->dueDate?->format('Y-m-d'),
            'recurrence' => $this->recurrence?->value,
            'duration_minutes' => $this->durationMinutes,
            'description' => $this->description,
            'project' => $this->project,
            'conclusions' => $this->conclusions,
            'status' => $this->status->value,
            'completed_at' => $this->completedAt?->format(DATE_ATOM),
            'scheduled_start' => $this->scheduledStart?->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            'scheduled_end' => $this->scheduledEnd?->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            'overdue' => $this->isOverdue(),
        ];
    }

    public function version(): string
    {
        $data = $this->toArray();
        unset($data['overdue']);
        return hash('sha256', serialize($data));
    }

    private function copyWithVersion(string $version): self
    {
        return new self($this->id, $this->title, $this->category, $this->importance, $this->dueDate,
            $this->recurrence, $this->durationMinutes, $this->description, $this->project,
            $this->conclusions, $this->status, $this->completedAt, $this->scheduledStart, $this->scheduledEnd, $version);
    }

    private function transition(Status $target, ?DateTimeImmutable $completedAt = null): self
    {
        if (!$this->status->canTransitionTo($target)) {
            throw new InvalidTransitionException($this->status, $target);
        }
        return new self(
            $this->id,
            $this->title,
            $this->category,
            $this->importance,
            $this->dueDate,
            $this->recurrence,
            $this->durationMinutes,
            $this->description,
            $this->project,
            $this->conclusions,
            $target,
            $completedAt,
            null,
            null,
            $this->originalVersion,
        );
    }

    /**
     * @param array<string,mixed> $data
     * @return array{title:string,category:Category,importance:Importance,dueDate:?DateTimeImmutable,recurrence:?Recurrence,durationMinutes:?int,description:?string,project:?string,conclusions:?string}
     * @throws ValidationException
     */
    private static function validate(array $data): array
    {
        $errors = [];

        $title = $data['title'] ?? null;
        $title = is_string($title) ? trim($title) : '';
        if ($title === '') {
            $errors['title'] = 'Le titre est obligatoire.';
        } elseif (mb_strlen($title) > self::TITLE_MAX_LENGTH) {
            $errors['title'] = 'Le titre ne doit pas dépasser ' . self::TITLE_MAX_LENGTH . ' caractères.';
        }

        $category = is_string($data['category'] ?? null) ? Category::tryFrom($data['category']) : null;
        if ($category === null) {
            $errors['category'] = 'La catégorie doit être « Pro » ou « Perso ».';
        }

        $importance = Importance::Mineure;
        $rawImportance = $data['importance'] ?? null;
        if ($rawImportance !== null && $rawImportance !== '') {
            $importance = is_string($rawImportance) ? Importance::tryFrom($rawImportance) : null;
            if ($importance === null) {
                $importance = Importance::Mineure;
                $errors['importance'] = 'L\'importance doit être « Mineure », « Majeure » ou « Critique ».';
            }
        }

        $dueDate = null;
        $rawDue = $data['due_date'] ?? null;
        if ($rawDue !== null && $rawDue !== '') {
            $dueDate = is_string($rawDue) ? DateTimeImmutable::createFromFormat('!Y-m-d', $rawDue) : false;
            if ($dueDate === false || $dueDate->format('Y-m-d') !== $rawDue) {
                $dueDate = null;
                $errors['due_date'] = 'La date butée doit être une date valide au format AAAA-MM-JJ.';
            }
        }

        $recurrence = null;
        $rawRecurrence = $data['recurrence'] ?? null;
        if ($rawRecurrence !== null && $rawRecurrence !== '') {
            $recurrence = is_string($rawRecurrence) ? Recurrence::tryFrom($rawRecurrence) : null;
            if ($recurrence === null) {
                $errors['recurrence'] = 'La périodicité doit être : quotidienne, hebdomadaire, mensuelle ou annuelle.';
            } elseif (!isset($errors['due_date']) && $dueDate === null) {
                $errors['recurrence'] = 'Une tâche périodique doit avoir une date butée.';
            }
        }

        $duration = null;
        $rawDuration = $data['duration_minutes'] ?? null;
        if ($rawDuration !== null && $rawDuration !== '') {
            if (is_int($rawDuration) || (is_string($rawDuration) && ctype_digit($rawDuration))) {
                $duration = (int) $rawDuration;
            }
            if ($duration === null || $duration < 1) {
                $duration = null;
                $errors['duration_minutes'] = 'La durée doit être un nombre entier de minutes strictement positif.';
            }
        }

        $description = $data['description'] ?? null;
        if ($description !== null && !is_string($description)) {
            $errors['description'] = 'La description doit être un texte.';
            $description = null;
        } elseif ($description !== null && trim($description) === '') {
            $description = null;
        }

        $project = $data['project'] ?? null;
        if ($project !== null && !is_string($project)) {
            $errors['project'] = 'Le projet doit être un texte.';
            $project = null;
        } elseif ($project !== null) {
            $project = trim($project);
            if ($project === '') {
                $project = null;
            } elseif (mb_strlen($project) > self::PROJECT_MAX_LENGTH) {
                $errors['project'] = 'Le projet ne doit pas dépasser ' . self::PROJECT_MAX_LENGTH . ' caractères.';
            }
        }

        $conclusions = $data['conclusions'] ?? null;
        if ($conclusions !== null && !is_string($conclusions)) {
            $errors['conclusions'] = 'Les conclusions doivent être un texte.';
            $conclusions = null;
        } elseif ($conclusions !== null && trim($conclusions) === '') {
            $conclusions = null;
        }

        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        return [
            'title' => $title,
            'category' => $category,
            'importance' => $importance,
            'dueDate' => $dueDate,
            'recurrence' => $recurrence,
            'durationMinutes' => $duration,
            'description' => $description,
            'project' => $project,
            'conclusions' => $conclusions,
        ];
    }
}
