<?php

declare(strict_types=1);

namespace App\Domain\Reservation\Command;

use App\Domain\Reservation\Service\ReservationExpirySettings;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:reservations:activate-expiry', description: 'Backfill pending deadlines and activate the expiry schema. Run only with writers stopped.')]
final class ActivateReservationExpiryCommand extends Command
{
    public function __construct(private readonly Connection $connection, private readonly ReservationExpirySettings $settings)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($this->settings->enabled) {
            throw new \LogicException('Stop writers and run activation with RESERVATION_EXPIRY_ENABLED disabled.');
        }

        $this->connection->beginTransaction();
        try {
            $this->connection->executeStatement('SELECT pg_advisory_xact_lock(67190201)');
            $this->connection->executeStatement('LOCK TABLE reservation IN ACCESS EXCLUSIVE MODE');
            $activated = false !== $this->connection->fetchOne('SELECT 1 FROM reservation_expiry_activation WHERE singleton = TRUE');
            if (!$activated) {
                $this->connection->executeStatement(
                    "UPDATE reservation SET expires_at = date_trunc('second', statement_timestamp()) + interval '1 second' + CAST(:ttl AS integer) * interval '1 second' WHERE status = 'pending'",
                    ['ttl' => $this->settings->ttlSeconds],
                );
                $this->connection->executeStatement("ALTER TABLE reservation ADD CONSTRAINT check_pending_reservation_expiry CHECK (status <> 'pending' OR expires_at IS NOT NULL)");
                $this->connection->executeStatement('INSERT INTO reservation_expiry_activation (singleton, activated_at) VALUES (TRUE, clock_timestamp())');
            }
            $this->connection->commit();
        } catch (\Throwable $e) {
            $this->connection->rollBack();
            throw $e;
        }

        (new SymfonyStyle($input, $output))->success($activated ? 'Expiry was already activated; deadlines were not changed.' : 'Expiry activated. Enable compatible writers before resuming traffic.');

        return Command::SUCCESS;
    }
}
