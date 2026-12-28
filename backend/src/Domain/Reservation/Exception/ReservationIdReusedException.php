<?php

declare(strict_types=1);

namespace App\Domain\Reservation\Exception;

final class ReservationIdReusedException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('The reservation ID was already used for a different stay.');
    }
}
