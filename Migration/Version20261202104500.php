<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261202104500 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $templates = $schema->createTable('symsvel_mails_app_customizations');
        $templates->addColumn('owner_id', 'integer');
        $templates->addColumn('template_id', 'string', ['length' => 190]);
        $templates->addColumn('locale', 'string', ['length' => 5]);
        foreach (['subject', 'html', 'text'] as $column) {
            $templates->addColumn($column, 'text', ['notnull' => false]);
        }
        $templates->addColumn('revision', 'string', ['length' => 32, 'default' => '00000000000000000000000000000000']);
        $templates->setPrimaryKey(['owner_id', 'template_id', 'locale']);

        $appearance = $schema->createTable('symsvel_mails_app_appearance');
        $appearance->addColumn('owner_id', 'integer');
        $appearance->addColumn('locale', 'string', ['length' => 5]);
        foreach (['header_html', 'header_text', 'footer_html', 'footer_text', 'logo_url'] as $column) {
            $appearance->addColumn($column, 'text', ['notnull' => false]);
        }
        $appearance->addColumn('logo_alt', 'string', ['length' => 190, 'notnull' => false]);
        $appearance->addColumn('accent_color', 'string', ['length' => 7, 'notnull' => false]);
        $appearance->addColumn('background_color', 'string', ['length' => 7, 'notnull' => false]);
        $appearance->addColumn('revision', 'string', ['length' => 32, 'default' => '00000000000000000000000000000000']);
        $appearance->setPrimaryKey(['owner_id', 'locale']);

        $sender = $schema->createTable('symsvel_mails_app_senders');
        $sender->addColumn('owner_id', 'integer');
        $sender->addColumn('email', 'string', ['length' => 254, 'notnull' => false]);
        $sender->addColumn('name', 'string', ['length' => 190, 'notnull' => false]);
        $sender->addColumn('revision', 'string', ['length' => 32]);
        $sender->setPrimaryKey(['owner_id']);
    }

    public function down(Schema $schema): void
    {
        foreach (['symsvel_mails_app_senders', 'symsvel_mails_app_appearance', 'symsvel_mails_app_customizations'] as $table) {
            $schema->dropTable($table);
        }
    }
}
