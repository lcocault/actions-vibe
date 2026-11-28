<?php

declare(strict_types=1);

namespace App\Agenda;

use InvalidArgumentException;

final class ReservedSlotValidationException extends InvalidArgumentException
{
    /** @param array<string,string> $errors */
    public function __construct(public readonly array $errors)
    {
        parent::__construct('Créneau réservé invalide : ' . implode(' ', $errors));
    }
}
