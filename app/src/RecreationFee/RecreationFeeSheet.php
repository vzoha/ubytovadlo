<?php

/*
 * This file is part of Ubytovadlo.
 *
 * SPDX-License-Identifier: LicenseRef-FSL-1.1-ALv2
 * SPDX-FileCopyrightText: 2026 Vojtěch Žoha
 */

declare(strict_types=1);

namespace App\RecreationFee;

/**
 * Seznam hostů k rekreačnímu poplatku — pobyty a jejich součty, jak je obec
 * dostane v podkladu k odvodu.
 */
final readonly class RecreationFeeSheet
{
    /**
     * @param list<RecreationFeeLine> $lines podle příjezdu
     */
    public function __construct(
        public array $lines,
        public int $feePerAdultNight,
    ) {
    }

    public function isEmpty(): bool
    {
        return $this->lines === [];
    }

    public function nights(): int
    {
        return $this->sum(static fn (RecreationFeeLine $l): int => $l->nights);
    }

    public function adults(): int
    {
        return $this->sum(static fn (RecreationFeeLine $l): int => $l->adults());
    }

    public function children(): int
    {
        return $this->sum(static fn (RecreationFeeLine $l): int => $l->children());
    }

    public function guests(): int
    {
        return $this->sum(static fn (RecreationFeeLine $l): int => $l->guests());
    }

    public function feeCzk(): int
    {
        return $this->sum(static fn (RecreationFeeLine $l): int => $l->feeCzk);
    }

    public function firstCheckIn(): ?\DateTimeImmutable
    {
        return $this->lines === [] ? null : $this->lines[0]->reservation->getCheckIn();
    }

    public function lastCheckOut(): ?\DateTimeImmutable
    {
        $last = null;
        foreach ($this->lines as $line) {
            $out = $line->reservation->getCheckOut() ?? $line->reservation->getCheckIn();
            $last = $last === null || $out > $last ? $out : $last;
        }

        return $last;
    }

    /** @param callable(RecreationFeeLine): int $value */
    private function sum(callable $value): int
    {
        return array_sum(array_map($value, $this->lines));
    }
}
