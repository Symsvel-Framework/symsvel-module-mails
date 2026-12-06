<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261202113000 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $table = $schema->getTable('symsvel_mails_app_senders');
        foreach (['verified_at' => 26, 'verification_token_hash' => 64, 'verification_expires_at' => 26] as $name => $length) {
            $table->addColumn($name, 'string', ['length' => $length, 'notnull' => false]);
        }
    }

    public function down(Schema $schema): void
    {
        $table = $schema->getTable('symsvel_mails_app_senders');
        foreach (['verified_at', 'verification_token_hash', 'verification_expires_at'] as $name) {
            $table->dropColumn($name);
        }
    }
}
