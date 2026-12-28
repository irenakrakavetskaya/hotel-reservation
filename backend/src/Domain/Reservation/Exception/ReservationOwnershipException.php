<?php

declare(strict_types=1);

namespace App\Domain\Reservation\Exception;

final class ReservationOwnershipException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Access denied.');
    }
}
