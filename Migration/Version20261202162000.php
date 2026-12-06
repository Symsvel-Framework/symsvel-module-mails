<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261202162000 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $table = $schema->createTable('symsvel_mails_app_transports');
        $table->addColumn('owner_id', 'integer');
        $table->addColumn('configuration', 'text');
        $table->addColumn('revision', 'string', ['length' => 32]);
        $table->setPrimaryKey(['owner_id']);
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('symsvel_mails_app_transports');
    }
}
