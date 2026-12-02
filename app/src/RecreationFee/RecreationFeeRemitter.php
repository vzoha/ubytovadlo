<?php

/*
 * This file is part of Ubytovadlo.
 *
 * SPDX-License-Identifier: LicenseRef-FSL-1.1-ALv2
 * SPDX-FileCopyrightText: 2026 Vojtěch Žoha
 */

declare(strict_types=1);

namespace App\RecreationFee;

use App\Entity\RecreationFeeRemittance;
use App\Entity\Reservation;
use App\Repository\ReservationRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Zapíše odvod rekreačního poplatku za vybrané pobyty. Pobyt, který už v jiném
 * odvodu je, se přeskočí — za jeden pobyt se obci platí jednou.
 */
final class RecreationFeeRemitter
{
    public function __construct(
        private readonly ReservationRepository $reservations,
        private readonly RecreationFeeSheetBuilder $sheets,
        private readonly EntityManagerInterface $em,
    ) {
    }

    /**
     * @param int[] $reservationIds
     *
     * @return RecreationFeeRemittance|null null, když z výběru nezbyl žádný nenahlášený pobyt
     */
    public function remit(array $reservationIds, \DateTimeImmutable $paidOn): ?RecreationFeeRemittance
    {
        $selected = $this->unremitted($reservationIds);
        if ($selected === []) {
            return null;
        }

        $sheet = $this->sheets->build($selected);
        $remittance = new RecreationFeeRemittance($paidOn, sprintf('%d.00', $sheet->feeCzk()), $selected);
        $this->em->persist($remittance);
        $this->em->flush();

        return $remittance;
    }

    /**
     * Vybrané pobyty, které ještě v žádném odvodu nejsou.
     *
     * @param int[] $reservationIds
     *
     * @return Reservation[]
     */
    public function unremitted(array $reservationIds): array
    {
        if ($reservationIds === []) {
            return [];
        }
        $wanted = array_flip($reservationIds);

        return array_values(array_filter(
            $this->reservations->findWithoutRecreationFeeRemittance(),
            static fn (Reservation $r): bool => isset($wanted[(int) $r->getId()]),
        ));
    }
}
