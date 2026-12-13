<?php

/*
 * This file is part of Ubytovadlo.
 *
 * SPDX-License-Identifier: LicenseRef-FSL-1.1-ALv2
 * SPDX-FileCopyrightText: 2026 Vojtěch Žoha
 */

declare(strict_types=1);

namespace App\TaxBasis;

use App\Entity\Reservation;

/**
 * Jedna přijatá platba v daňovém podkladu. Příjem je celá cena pobytu; u pobytu
 * z portálu je provize vedená zvlášť jako výdaj.
 */
final readonly class TaxBasisLine
{
    public function __construct(
        public \DateTimeImmutable $receivedOn,
        public Reservation $reservation,
        /** Faktura hostovi, ze které je částka; null = platba bez faktury. */
        public ?string $invoiceNumber,
        public string $grossCzk,
        public string $commissionCzk,
        /** Výplata z portálu není zapsaná — datum je den odjezdu. */
        public bool $payoutEstimated,
    ) {
    }

    public function afterCommissionCzk(): string
    {
        return bcsub($this->grossCzk, $this->commissionCzk, 2);
    }
}
