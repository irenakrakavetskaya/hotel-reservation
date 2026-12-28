<?php

declare(strict_types=1);

namespace App\Domain\Reservation\Command;

use App\Domain\Reservation\Service\ReservationExpiryJob;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:reservations:expire', description: 'Expire overdue reservations and release their inventory.')]
final class ExpireReservationsCommand extends Command
{
    public function __construct(private readonly ReservationExpiryJob $job)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $failures = $this->job->run();
        if ($failures > 0) {
            (new SymfonyStyle($input, $output))->error(sprintf('%d expiry or cache invalidation attempts failed.', $failures));

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }
}
