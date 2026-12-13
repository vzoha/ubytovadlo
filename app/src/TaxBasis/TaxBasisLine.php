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
 * Jedna přijatá platba v daňovém podkladu. Příjem je hrubý: u výplaty z portálu
 * se k ní přičítá provize, kterou si portál strhl, protože příjmem ubytovatele
 * je celá cena pobytu a provize je jeho výdaj.
 */
final readonly class TaxBasisLine
{
    public function __construct(
        public \DateTimeImmutable $receivedOn,
        public ?Reservation $reservation,
        public string $description,
        public string $channel,
        public string $document,
        public string $grossCzk,
        public string $commissionCzk,
        /** Částka je odhad z ceny a provize — výplata z portálu není zapsaná. */
        public bool $estimate,
    ) {
    }

    public function netCzk(): string
    {
        return bcsub($this->grossCzk, $this->commissionCzk, 2);
    }
}
