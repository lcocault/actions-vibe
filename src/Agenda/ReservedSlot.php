<?php

declare(strict_types=1);

namespace App\Agenda;

use App\Task\Category;
use DateTimeImmutable;
use DateTimeZone;

final class ReservedSlot
{
    public const TITLE_MAX_LENGTH = 255;
    public const EXTERNAL_ID_MAX_LENGTH = 255;

    private function __construct(
        public readonly ?int $id,
        public readonly string $title,
        public readonly DateTimeImmutable $startsAt,
        public readonly DateTimeImmutable $endsAt,
        public readonly Category $category,
        public readonly string $externalId,
        public readonly ?DateTimeImmutable $createdAt,
        public readonly ?DateTimeImmutable $updatedAt,
    ) {
    }

    /** @param array<string,mixed> $data */
    public static function create(array $data): self
    {
        $errors = [];
        $title = $data['title'] ?? null;
        if (!is_string($title) || trim($title) === '') {
            $errors['title'] = 'Le titre est obligatoire.';
        } elseif (mb_strlen($title) > self::TITLE_MAX_LENGTH) {
            $errors['title'] = 'Le titre ne doit pas dépasser ' . self::TITLE_MAX_LENGTH . ' caractères.';
        }

        $category = is_string($data['category'] ?? null) ? Category::tryFrom($data['category']) : null;
        if ($category === null) {
            $errors['category'] = 'La catégorie doit être « Pro » ou « Perso ».';
        }

        $externalId = $data['external_id'] ?? null;
        if (!is_string($externalId) || trim($externalId) === '') {
            $errors['external_id'] = 'L’identifiant externe est obligatoire.';
        } elseif (mb_strlen($externalId) > self::EXTERNAL_ID_MAX_LENGTH) {
            $errors['external_id'] = 'L’identifiant externe ne doit pas dépasser ' . self::EXTERNAL_ID_MAX_LENGTH . ' caractères.';
        }

        $startsAt = self::parseInstant($data['starts_at'] ?? null);
        if ($startsAt === null) {
            $errors['starts_at'] = 'Le début doit être un instant RFC 3339 valide avec fuseau et précision à la seconde.';
        }
        $endsAt = self::parseInstant($data['ends_at'] ?? null);
        if ($endsAt === null) {
            $errors['ends_at'] = 'La fin doit être un instant RFC 3339 valide avec fuseau et précision à la seconde.';
        } elseif ($startsAt !== null && $endsAt->getTimestamp() - $startsAt->getTimestamp() < 60) {
            $errors['ends_at'] = 'La fin doit être au moins une minute après le début.';
        }

        if ($errors !== []) {
            throw new ReservedSlotValidationException($errors);
        }

        return new self(null, $title, $startsAt, $endsAt, $category, $externalId, null, null);
    }

    /** @param array<string,mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            (int) $row['id'],
            (string) $row['title'],
            new DateTimeImmutable((string) $row['starts_at'], new DateTimeZone('UTC')),
            new DateTimeImmutable((string) $row['ends_at'], new DateTimeZone('UTC')),
            Category::from((string) $row['category']),
            (string) $row['external_id'],
            isset($row['created_at']) ? new DateTimeImmutable((string) $row['created_at'], new DateTimeZone('UTC')) : null,
            isset($row['updated_at']) ? new DateTimeImmutable((string) $row['updated_at'], new DateTimeZone('UTC')) : null,
        );
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'starts_at' => $this->startsAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            'ends_at' => $this->endsAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            'category' => $this->category->value,
            'external_id' => $this->externalId,
            'created_at' => $this->createdAt?->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            'updated_at' => $this->updatedAt?->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
        ];
    }

    private static function parseInstant(mixed $value): ?DateTimeImmutable
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})$/D', $value)) {
            return null;
        }
        $normalized = str_ends_with($value, 'Z') ? substr($value, 0, -1) . '+00:00' : $value;
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $normalized);
        $errors = DateTimeImmutable::getLastErrors();
        if ($date === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            return null;
        }
        return $date->setTimezone(new DateTimeZone('UTC'));
    }
}
