<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261202095000 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        foreach (['symsvel_mails_customizations', 'symsvel_mails_appearance'] as $name) {
            $schema->getTable($name)->addColumn('revision', 'string', [
                'length' => 32, 'default' => '00000000000000000000000000000000',
            ]);
        }
    }

    public function down(Schema $schema): void
    {
        foreach (['symsvel_mails_customizations', 'symsvel_mails_appearance'] as $name) {
            $schema->getTable($name)->dropColumn('revision');
        }
    }
}
