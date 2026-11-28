<?php

declare(strict_types=1);

namespace App\Agenda;

use RuntimeException;

final class ReservedSlotNotFoundException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Le créneau réservé demandé est introuvable.');
    }
}
