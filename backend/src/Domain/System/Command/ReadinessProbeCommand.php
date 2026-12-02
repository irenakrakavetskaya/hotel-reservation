<?php

declare(strict_types=1);

namespace App\Domain\System\Command;

use App\Domain\System\Service\ReadinessProbe;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:readiness:probe')]
final class ReadinessProbeCommand extends Command
{
    public function __construct(private readonly ReadinessProbe $probe)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return $this->probe->isReady() ? Command::SUCCESS : Command::FAILURE;
    }
}
