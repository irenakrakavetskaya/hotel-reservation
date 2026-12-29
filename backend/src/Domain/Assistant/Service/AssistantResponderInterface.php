<?php

declare(strict_types=1);

namespace App\Domain\Assistant\Service;

interface AssistantResponderInterface
{
    /**
     * @param list<array{string, string}> $history
     */
    public function reply(string $message, array $history): string;
}
