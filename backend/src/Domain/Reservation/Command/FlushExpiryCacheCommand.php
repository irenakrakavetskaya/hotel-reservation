<?php

declare(strict_types=1);

namespace App\Domain\Reservation\Command;

use App\Domain\Reservation\Service\ExpiryCacheOutbox;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:reservations:flush-expiry-cache', description: 'Retry availability cache invalidations after expiry.')]
final class FlushExpiryCacheCommand extends Command
{
    public function __construct(private readonly ExpiryCacheOutbox $outbox)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $failures = $this->outbox->flush();
        if ($failures > 0) {
            (new SymfonyStyle($input, $output))->error(sprintf('%d cache invalidation attempts failed.', $failures));

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }
}
