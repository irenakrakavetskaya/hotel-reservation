<?php

declare(strict_types=1);

namespace App\Domain\Reservation\Exception;

final class ReservationExpiryFailureException extends \RuntimeException
{
    public function __construct(public readonly string $reservationId, \Throwable $previous)
    {
        parent::__construct('Unable to expire reservation ' . $reservationId, previous: $previous);
    }
}
