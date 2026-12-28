<?php

declare(strict_types=1);

namespace App\Domain\Reservation\Exception;

final class ReservationExpiredException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('The reservation payment deadline has expired.');
    }
}
