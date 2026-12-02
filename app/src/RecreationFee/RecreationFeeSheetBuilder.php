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
use App\Profit\ReservationProfitCalculator;
use App\Repository\SettingRepository;

/**
 * Sestaví seznam hostů k rekreačnímu poplatku: za každý pobyt sazba × dospělí
 * × noci. Děti jsou osvobozené, sazba je v nastavení poplatků.
 */
final class RecreationFeeSheetBuilder
{
    public function __construct(
        private readonly SettingRepository $settings,
    ) {
    }

    /** @param Reservation[] $reservations */
    public function build(array $reservations): RecreationFeeSheet
    {
        $rate = $this->settings->getInt(
            ReservationProfitCalculator::RECREATION_FEE_KEY,
            ReservationProfitCalculator::RECREATION_FEE_DEFAULT,
        );

        usort($reservations, static fn (Reservation $a, Reservation $b): int => $a->getCheckIn() <=> $b->getCheckIn());

        $lines = [];
        foreach ($reservations as $reservation) {
            $nights = self::nights($reservation);
            $lines[] = new RecreationFeeLine($reservation, $nights, self::stayFee($rate, $reservation, $nights));
        }

        return new RecreationFeeSheet($lines, $rate);
    }

    public static function nights(Reservation $reservation): int
    {
        $checkOut = $reservation->getCheckOut();

        return $checkOut !== null ? (int) $reservation->getCheckIn()->diff($checkOut)->days : 0;
    }

    /** Poplatek za jeden pobyt — platí jen dospělí, za každou noc. */
    public static function stayFee(int $feePerAdultNight, Reservation $reservation, int $nights): int
    {
        return $feePerAdultNight * $reservation->getGuestsAdult() * $nights;
    }
}
