<?php

/*
 * This file is part of Ubytovadlo.
 *
 * SPDX-License-Identifier: LicenseRef-FSL-1.1-ALv2
 * SPDX-FileCopyrightText: 2026 Vojtěch Žoha
 */

declare(strict_types=1);

namespace App\Ical\Import;

use App\Cashflow\IncomeUpserter;
use App\Connector\ConnectorManager;
use App\Entity\Reservation;
use App\Enum\BillingMode;
use App\Enum\Channel;
use App\Enum\ConnectorType;
use App\Enum\OwnerNotificationType;
use App\Enum\ReservationStatus;
use App\Notification\OwnerNotifier;
use App\Repository\ReservationRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Import obsazenosti z OTA iCal feedu do rezervací. Feed je čistý blokátor
 * termínu — bere se z něj jen příjezd/odjezd a stabilní UID. Jméno ani cena se
 * z iCalu nikdy nečtou (stejná filozofie jako import bloků z MotoPressu).
 *
 * Upsert: rezervace se dohledá podle UID; když ještě UID nemá, adoptuje se
 * existující OTA blok téhož kanálu a příjezdu (typicky z MotoPressu) — tím se
 * zdroje slijí a nevznikne duplikát. Co v feedu bylo a zmizelo (a pobyt ještě
 * neskončil), se automaticky stornuje. Prázdný feed se bere vážně až napodruhé
 * v řadě — první může být výpadek OTA, druhý už znamená, že se stornoval i
 * poslední budoucí pobyt.
 */
final class IcalImporter
{
    /** Kolik prázdných běhů feedu v řadě je potřeba, aby z něj šla storna. */
    private const EMPTY_RUNS_TO_CANCEL = 2;

    public function __construct(
        private readonly IcalFeedFetcher $fetcher,
        private readonly IcalParser $parser,
        private readonly ConnectorManager $connectors,
        private readonly ReservationRepository $reservations,
        private readonly OwnerNotifier $notifier,
        private readonly IncomeUpserter $incomeUpserter,
        private readonly EntityManagerInterface $em,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function import(ConnectorType $type, bool $dryRun = false): IcalImportResult
    {
        $channel = $type->icalChannel();
        if ($channel === null) {
            throw new \LogicException(sprintf('Konektor %s neumí iCal import.', $type->value));
        }
        $url = $this->connectors->getFeedUrl($type);
        if ($url === null) {
            throw new IcalFeedException('iCal feed URL není nastavená.');
        }

        $events = $this->parser->parse($this->fetcher->fetch($url));

        // Blokujeme od začátku aktuálního měsíce dál — minulé pobyty už neřešíme.
        $from = new \DateTimeImmutable('first day of this month 00:00');

        $created = 0;
        $updated = 0;
        $unchanged = 0;
        $seen = [];
        $touched = [];

        foreach ($events as $event) {
            if ($this->isOwnerBlock($channel, $event)) {
                continue;
            }
            $occupancyEnd = $event->end ?? $event->start->modify('+1 day');
            if ($occupancyEnd < $from) {
                continue;
            }
            $seen[$event->uid] = true;

            $reservation = $this->resolve($channel, $event);
            if ($reservation === null) {
                // Storno událost bez existující rezervace — není co zakládat.
                continue;
            }

            if ($reservation->getId() === null) {
                $this->applyEvent($reservation, $event, $channel, true);
                if (!$dryRun) {
                    $this->em->persist($reservation);
                    $this->notifier->notify(OwnerNotificationType::NEW_RESERVATION, $reservation);
                }
                $created++;
            } elseif ($this->applyEvent($reservation, $event, $channel, false)) {
                $touched[] = $reservation;
                $updated++;
            } else {
                $unchanged++;
            }
        }

        $vanished = $this->trustsVanishing($type, $events, $dryRun)
            ? $this->cancelVanished($channel, $from, $seen)
            : [];
        $cancelled = count($vanished);

        if (!$dryRun) {
            $this->em->flush();
            // Zrušený pobyt už výplatu nedostane a posunutý termín mění datum
            // příjmu — cashflow proto srovnáme podle nového stavu.
            foreach ([...$touched, ...$vanished] as $reservation) {
                $this->incomeUpserter->recompute($reservation);
            }
        }

        return new IcalImportResult($created, $updated, $unchanged, $cancelled, count($events));
    }

    private function resolve(Channel $channel, IcalEvent $event): ?Reservation
    {
        $reservation = $this->reservations->findByIcalUid($event->uid)
            ?? $this->reservations->findAdoptableOtaBlock($channel, $event->start);

        // Storno bloku, který u nás nikdy nebyl, ignorujeme — nezakládáme rovnou zrušené.
        if ($reservation === null && $event->cancelled) {
            return null;
        }

        return $reservation ?? new Reservation($channel, $event->start);
    }

    /**
     * Promítne blok do rezervace (jen datumy + UID + default OTA mód). Vrací, zda
     * se něco změnilo — nezměněné běhy tak nechají rezervaci (i updatedAt) na pokoji.
     */
    private function applyEvent(Reservation $reservation, IcalEvent $event, Channel $channel, bool $isNew): bool
    {
        $changed = false;

        $status = $event->cancelled ? ReservationStatus::CANCELLED : ($isNew ? ReservationStatus::NEEDS_DETAILS : $reservation->getStatus());
        if ($reservation->getStatus() !== $status) {
            $reservation->setStatus($status);
            $changed = true;
        }
        if ($reservation->getCheckIn() != $event->start) {
            $reservation->setCheckIn($event->start);
            $changed = true;
        }
        if ($reservation->getCheckOut() != $event->end) {
            $reservation->setCheckOut($event->end);
            $changed = true;
        }
        if ($reservation->getIcalUid() !== $event->uid) {
            $reservation->setIcalUid($event->uid);
            $changed = true;
        }

        // Default fakturační mód jen když ho kanál zná a rezervace ho ještě nemá.
        $mode = $this->defaultBillingMode($channel);
        if ($mode !== null && $reservation->getBillingMode() === null) {
            $reservation->setBillingMode($mode);
            $changed = true;
        }

        return $changed;
    }

    /**
     * Airbnb feed míchá rezervace (SUMMARY „Reserved") s ručními blokacemi
     * kalendáře (SUMMARY „Airbnb (Not available)"). Blokace nejsou rezervace —
     * přeskakujeme je, ať nezakládají falešný „needs_details". Ostatní kanály
     * (Booking, eChalupy) blokaci a rezervaci ve feedu nerozliší, tam bereme vše.
     */
    private function isOwnerBlock(Channel $channel, IcalEvent $event): bool
    {
        return $channel === Channel::AIRBNB
            && stripos($event->summary, 'not available') !== false;
    }

    private function defaultBillingMode(Channel $channel): ?BillingMode
    {
        return match ($channel) {
            Channel::BOOKING => BillingMode::BOOKING_COM,
            Channel::AIRBNB => BillingMode::AIRBNB,
            default => null,
        };
    }

    /**
     * Smí se z tohoto běhu odvodit storna? Neprázdný feed ano (a řadu prázdných
     * běhů vynuluje). Prázdný až když je prázdný i předchozí běh — jediný prázdný
     * feed může být výpadek OTA, nejen storno posledního budoucího pobytu.
     *
     * @param list<IcalEvent> $events
     */
    private function trustsVanishing(ConnectorType $type, array $events, bool $dryRun): bool
    {
        $emptyRuns = $events === [] ? $this->connectors->getEmptyFeedRuns($type) + 1 : 0;
        if (!$dryRun) {
            $this->connectors->setEmptyFeedRuns($type, $emptyRuns);
        }

        if ($emptyRuns > 0 && $emptyRuns < self::EMPTY_RUNS_TO_CANCEL) {
            $this->logger->warning('iCal feed bez událostí — storna odložena do dalšího běhu.', ['channel' => $type->value]);

            return false;
        }

        return true;
    }

    /**
     * Stornuje rezervace kanálu založené z feedu, jejichž UID v tomto běhu
     * nedorazilo (host zrušil na OTA), a vrátí je.
     *
     * Jen pobyty, které ještě nezačaly: OTA z feedu maže i proběhlé pobyty
     * (Booking po odjezdu), takže zmizení začatého pobytu storno neznamená.
     * Storno po příjezdu (no-show) hlásí OTA mailem.
     *
     * @param array<string, true> $seen
     *
     * @return list<Reservation> stornované rezervace
     */
    private function cancelVanished(Channel $channel, \DateTimeImmutable $from, array $seen): array
    {
        $cancelled = [];
        $today = new \DateTimeImmutable('today');
        foreach ($this->reservations->findActiveIcalReservations($channel, $from) as $reservation) {
            $uid = $reservation->getIcalUid();
            if ($uid !== null && !isset($seen[$uid]) && $reservation->getCheckIn() > $today) {
                $reservation->setStatus(ReservationStatus::CANCELLED);
                $cancelled[] = $reservation;
            }
        }

        return $cancelled;
    }
}
