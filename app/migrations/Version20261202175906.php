<?php

/*
 * This file is part of Ubytovadlo.
 *
 * SPDX-License-Identifier: LicenseRef-FSL-1.1-ALv2
 * SPDX-FileCopyrightText: 2026 Vojtěch Žoha
 */

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261202175906 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Odvody rekreačního poplatku obci a pobyty, za které se v nich platilo.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE recreation_fee_remittance (id INT AUTO_INCREMENT NOT NULL, paid_on DATE NOT NULL, amount_czk NUMERIC(10, 2) NOT NULL, created_at DATETIME NOT NULL, PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE recreation_fee_remittance_reservation (remittance_id INT NOT NULL, reservation_id INT NOT NULL, INDEX IDX_499C731029F5296 (remittance_id), UNIQUE INDEX UNIQ_499C7310B83297E7 (reservation_id), PRIMARY KEY (remittance_id, reservation_id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE recreation_fee_remittance_reservation ADD CONSTRAINT FK_499C731029F5296 FOREIGN KEY (remittance_id) REFERENCES recreation_fee_remittance (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE recreation_fee_remittance_reservation ADD CONSTRAINT FK_499C7310B83297E7 FOREIGN KEY (reservation_id) REFERENCES reservation (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE recreation_fee_remittance_reservation');
        $this->addSql('DROP TABLE recreation_fee_remittance');
    }
}
