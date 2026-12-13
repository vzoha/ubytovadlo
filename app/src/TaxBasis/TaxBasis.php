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
 * Daňový podklad za rok — příjmy z ubytování podle data, kdy peníze přišly,
 * a pobyty, u kterých platba v evidenci chybí.
 */
final readonly class TaxBasis
{
    /**
     * @param list<TaxBasisLine> $lines          podle data přijetí
     * @param list<Reservation>  $missingPayment uskutečněné pobyty roku bez zapsané platby
     */
    public function __construct(
        public int $year,
        public array $lines,
        public array $missingPayment,
    ) {
    }

    public function grossCzk(): string
    {
        return $this->sum(static fn (TaxBasisLine $l): string => $l->grossCzk);
    }

    public function commissionCzk(): string
    {
        return $this->sum(static fn (TaxBasisLine $l): string => $l->commissionCzk);
    }

    public function netCzk(): string
    {
        return $this->sum(static fn (TaxBasisLine $l): string => $l->netCzk());
    }

    public function hasEstimates(): bool
    {
        foreach ($this->lines as $line) {
            if ($line->estimate) {
                return true;
            }
        }

        return false;
    }

    /** @param callable(TaxBasisLine): string $amount */
    private function sum(callable $amount): string
    {
        $total = '0.00';
        foreach ($this->lines as $line) {
            $total = bcadd($total, $amount($line), 2);
        }

        return $total;
    }
}
