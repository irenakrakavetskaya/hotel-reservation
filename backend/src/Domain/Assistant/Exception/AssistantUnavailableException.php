<?php

declare(strict_types=1);

namespace App\Domain\Assistant\Exception;

final class AssistantUnavailableException extends \RuntimeException
{
    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct('The assistant is temporarily unavailable.', 0, $previous);
    }
}
