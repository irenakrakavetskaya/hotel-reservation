<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260101000012 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Use second-precision reservation deadlines for Doctrine timestamp hydration';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE reservation ALTER COLUMN expires_at TYPE TIMESTAMPTZ(0)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE reservation ALTER COLUMN expires_at TYPE TIMESTAMPTZ');
    }
}
