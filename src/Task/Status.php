<?php

declare(strict_types=1);

namespace App\Task;

enum Status: string
{
    case Todo = 'todo';
    case Scheduled = 'scheduled';
    case InProgress = 'in_progress';
    case Done = 'done';

    public const AFaire = self::Todo;
    public const EnCours = self::InProgress;
    public const Terminee = self::Done;

    public static function parse(string $value): ?self
    {
        return match ($value) {
            'a_faire' => self::Todo,
            'en_cours' => self::InProgress,
            'terminee' => self::Done,
            default => self::tryFrom($value),
        };
    }

    public static function fromInput(string $value): self
    {
        return self::parse($value) ?? throw new \ValueError("Invalid task status: $value");
    }

    /** @return list<self> */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Todo => [self::Scheduled, self::InProgress, self::Done],
            self::Scheduled => [self::Scheduled, self::Todo, self::InProgress, self::Done],
            self::InProgress => [self::Todo, self::Done],
            self::Done => [self::Todo],
        };
    }

    public function canTransitionTo(self $target): bool
    {
        return in_array($target, $this->allowedTransitions(), true);
    }
}
