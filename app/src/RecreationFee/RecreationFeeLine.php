<?php

/*
 * This file is part of Ubytovadlo.
 *
 * SPDX-License-Identifier: LicenseRef-FSL-1.1-ALv2
 * SPDX-FileCopyrightText: 2026 Vojtěch Žoha
 */

declare(strict_types=1);

namespace App\RecreationFee;

use App\Entity\Reservation;

/** Jeden pobyt v seznamu hostů k rekreačnímu poplatku. */
final readonly class RecreationFeeLine
{
    public function __construct(
        public Reservation $reservation,
        public int $nights,
        public int $feeCzk,
    ) {
    }

    public function adults(): int
    {
        return $this->reservation->getGuestsAdult();
    }

    public function children(): int
    {
        return $this->reservation->getGuestsChild();
    }

    public function guests(): int
    {
        return $this->adults() + $this->children();
    }

    /** Pobyt ještě neskončil — v odvodu je jen jako ohlášený dopředu. */
    public function isPlanned(\DateTimeImmutable $today): bool
    {
        return ($this->reservation->getCheckOut() ?? $this->reservation->getCheckIn()) > $today;
    }
}
