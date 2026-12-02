<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261202184000 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $schema->getTable('symsvel_mails_app_transports')->addColumn('active_sender_revision', 'string', ['length' => 32, 'notnull' => false]);
    }

    public function down(Schema $schema): void
    {
        $schema->getTable('symsvel_mails_app_transports')->dropColumn('active_sender_revision');
    }
}
