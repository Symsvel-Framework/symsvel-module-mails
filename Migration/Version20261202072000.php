<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261202072000 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $table = $schema->createTable('symsvel_mails_customizations');
        $table->addColumn('template_id', 'string', ['length' => 190]);
        $table->addColumn('locale', 'string', ['length' => 5]);
        $table->addColumn('subject', 'text', ['notnull' => false]);
        $table->addColumn('html', 'text', ['notnull' => false]);
        $table->addColumn('text', 'text', ['notnull' => false]);
        $table->setPrimaryKey(['template_id', 'locale']);
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('symsvel_mails_customizations');
    }
}
