<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261211120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create alarm_event table: every Jira alarm the radio handled, with its outcome and LED status';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE alarm_event (
            id INT AUTO_INCREMENT NOT NULL,
            ticket_key VARCHAR(32) NOT NULL,
            summary VARCHAR(255) NOT NULL,
            handled_at DATETIME NOT NULL,
            outcome VARCHAR(16) NOT NULL,
            dj_broadcast TINYINT(1) NOT NULL,
            leds VARCHAR(255) DEFAULT NULL,
            note VARCHAR(255) DEFAULT NULL,
            INDEX idx_alarm_event_handled_at (handled_at),
            PRIMARY KEY(id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE alarm_event');
    }
}
