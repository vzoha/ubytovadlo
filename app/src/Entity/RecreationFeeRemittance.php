<?php

/*
 * This file is part of Ubytovadlo.
 *
 * SPDX-License-Identifier: LicenseRef-FSL-1.1-ALv2
 * SPDX-FileCopyrightText: 2026 Vojtěch Žoha
 */

declare(strict_types=1);

namespace App\Entity;

use App\Repository\RecreationFeeRemittanceRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Odvod rekreačního poplatku obci — kdy se platil a kolik. Drží pobyty,
 * za které se v něm platilo; každý pobyt patří nejvýš do jednoho odvodu,
 * takže se podle toho pozná, co ještě obci nahlášené není.
 */
#[ORM\Entity(repositoryClass: RecreationFeeRemittanceRepository::class)]
#[ORM\Table(name: 'recreation_fee_remittance')]
class RecreationFeeRemittance
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $paidOn;

    /** Odvedená částka v době zápisu — pozdější změna sazby ji nepřepíše. */
    #[ORM\Column(type: Types::DECIMAL, precision: 10, scale: 2)]
    private string $amountCzk;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    /** @var Collection<int, Reservation> */
    #[ORM\ManyToMany(targetEntity: Reservation::class)]
    #[ORM\JoinTable(name: 'recreation_fee_remittance_reservation')]
    #[ORM\JoinColumn(name: 'remittance_id', onDelete: 'CASCADE')]
    #[ORM\InverseJoinColumn(name: 'reservation_id', unique: true, onDelete: 'CASCADE')]
    #[ORM\OrderBy(['checkIn' => 'ASC'])]
    private Collection $reservations;

    /**
     * @param Reservation[] $reservations
     */
    public function __construct(\DateTimeImmutable $paidOn, string $amountCzk, array $reservations)
    {
        $this->paidOn = $paidOn;
        $this->amountCzk = $amountCzk;
        $this->createdAt = new \DateTimeImmutable();
        $this->reservations = new ArrayCollection(array_values($reservations));
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getPaidOn(): \DateTimeImmutable
    {
        return $this->paidOn;
    }

    public function getAmountCzk(): string
    {
        return $this->amountCzk;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    /** @return Reservation[] podle příjezdu */
    public function getReservations(): array
    {
        return $this->reservations->toArray();
    }
}
