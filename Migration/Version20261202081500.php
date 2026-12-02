<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261202081500 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $table = $schema->createTable('symsvel_mails_appearance');
        $table->addColumn('locale', 'string', ['length' => 5]);
        foreach (['header_html', 'header_text', 'footer_html', 'footer_text', 'logo_url'] as $column) {
            $table->addColumn($column, 'text', ['notnull' => false]);
        }
        $table->addColumn('logo_alt', 'string', ['length' => 190, 'notnull' => false]);
        $table->addColumn('accent_color', 'string', ['length' => 7, 'notnull' => false]);
        $table->addColumn('background_color', 'string', ['length' => 7, 'notnull' => false]);
        $table->setPrimaryKey(['locale']);
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('symsvel_mails_appearance');
    }
}
