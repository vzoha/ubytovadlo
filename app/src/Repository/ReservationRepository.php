<?php

/*
 * This file is part of Ubytovadlo.
 *
 * SPDX-License-Identifier: LicenseRef-FSL-1.1-ALv2
 * SPDX-FileCopyrightText: 2026 Vojtěch Žoha
 */

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Customer;
use App\Entity\RecreationFeeRemittance;
use App\Entity\Reservation;
use App\Enum\Channel;
use App\Enum\ReservationStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Reservation>
 */
class ReservationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Reservation::class);
    }

    public function findByExternalId(Channel $channel, string $externalId): ?Reservation
    {
        return $this->findOneBy(['channel' => $channel, 'externalId' => $externalId]);
    }

    public function findByMotopressExternalId(string $motopressExternalId): ?Reservation
    {
        return $this->findOneBy(['motopressExternalId' => $motopressExternalId]);
    }

    /**
     * Rezervace, jejichž kód host zná z potvrzení — kód portálu nebo číslo
     * rezervace z webu. Kód se porovnává bez ohledu na velikost písmen;
     * shod může být víc, o výběru rozhoduje {@see \App\Checkin\CheckinLookup}.
     *
     * @return list<Reservation>
     */
    public function findByGuestCode(string $code): array
    {
        /** @var list<Reservation> $found */
        $found = $this->createQueryBuilder('r')
            ->andWhere('UPPER(r.externalId) = :code OR UPPER(r.motopressExternalId) = :code')
            ->setParameter('code', $code)
            ->orderBy('r.checkIn', 'DESC')
            ->getQuery()
            ->getResult();

        return $found;
    }

    /** Rezervace podle UID iCal bloku obsazenosti (stabilní identita OTA feedu). */
    public function findByIcalUid(string $icalUid): ?Reservation
    {
        return $this->findOneBy(['icalUid' => $icalUid]);
    }

    /**
     * Existující OTA blok téhož kanálu a příjezdu, který ještě není navázaný na
     * žádný iCal UID a není zrušený — kandidát na adopci iCal importem (typicky
     * blok už importovaný z MotoPressu). U jednoho objektu je (kanál, příjezd)
     * jedinečné, takže nehrozí záměna.
     */
    public function findAdoptableOtaBlock(Channel $channel, \DateTimeImmutable $checkIn): ?Reservation
    {
        return $this->createQueryBuilder('r')
            ->andWhere('r.channel = :channel')
            ->andWhere('r.checkIn = :checkIn')
            ->andWhere('r.icalUid IS NULL')
            ->andWhere('r.status != :cancelled')
            ->setParameter('channel', $channel)
            ->setParameter('checkIn', $checkIn)
            ->setParameter('cancelled', ReservationStatus::CANCELLED)
            ->orderBy('r.id', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Aktivní (nezrušené) rezervace kanálu založené z iCal feedu, jejichž pobyt
     * ještě neskončil — vstup pro detekci storn: co je tady, ale zmizelo z feedu,
     * se stornuje.
     *
     * @return Reservation[]
     */
    public function findActiveIcalReservations(Channel $channel, \DateTimeImmutable $from): array
    {
        return $this->createQueryBuilder('r')
            ->andWhere('r.channel = :channel')
            ->andWhere('r.icalUid IS NOT NULL')
            ->andWhere('r.status != :cancelled')
            ->andWhere('COALESCE(r.checkOut, r.checkIn) >= :from')
            ->setParameter('channel', $channel)
            ->setParameter('cancelled', ReservationStatus::CANCELLED)
            ->setParameter('from', $from)
            ->orderBy('r.checkIn', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Aktivní (nezrušené) rezervace všech kanálů, jejichž pobyt ještě neskončil —
     * vstup pro kontrolu obsazenosti (detekci překrývajících se termínů). Řazeno
     * podle příjezdu, ať jde konflikty najít jedním průchodem.
     *
     * @return Reservation[]
     */
    public function findActiveForOccupancy(\DateTimeImmutable $from): array
    {
        return $this->createQueryBuilder('r')
            ->andWhere('r.status != :cancelled')
            ->andWhere('COALESCE(r.checkOut, r.checkIn) >= :from')
            ->setParameter('cancelled', ReservationStatus::CANCELLED)
            ->setParameter('from', $from)
            ->orderBy('r.checkIn', 'ASC')
            ->addOrderBy('r.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Rezervace podle variabilního symbolu příchozí platby. Host u webové rezervace
     * platí s VS = MotoPress booking ID, které držíme v motopressExternalId (a u web
     * rezervací i v externalId). Vrací nejstarší shodu, kdyby byly obě stejné.
     */
    public function findByPaymentVariableSymbol(string $variableSymbol): ?Reservation
    {
        return $this->createQueryBuilder('r')
            ->andWhere('r.motopressExternalId = :vs OR r.externalId = :vs')
            ->setParameter('vs', $variableSymbol)
            ->orderBy('r.id', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function findByChannelAndCheckIn(Channel $channel, \DateTimeImmutable $checkIn): ?Reservation
    {
        return $this->createQueryBuilder('r')
            ->andWhere('r.channel = :channel')
            ->andWhere('r.checkIn = :checkIn')
            ->andWhere('r.motopressExternalId IS NULL')
            ->setParameter('channel', $channel)
            ->setParameter('checkIn', $checkIn)
            ->orderBy('r.id', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Rezervace s odjezdem v daném měsíci a vyplněnou provizí — vstup pro DPH za měsíc.
     * Zrušené vynechává: storno zdarma OTA nefakturuje, poplatek za storno
     * se ukáže jako rozdíl proti faktuře OTA.
     * U Booking je DUZP poslední den měsíce odjezdu (faktura vychází z termínu odjezdu).
     * U Airbnb je DUZP datum check-outu jednotlivé rezervace.
     *
     * @return Reservation[]
     */
    public function findCommissionableByCheckoutMonth(int $year, int $month, ?Channel $channel = null): array
    {
        $from = new \DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month));
        $to = $from->modify('last day of this month');

        $qb = $this->createQueryBuilder('r')
            ->andWhere('r.checkOut BETWEEN :from AND :to')
            ->andWhere('r.commissionAmount IS NOT NULL')
            ->andWhere('r.status != :cancelled')
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->setParameter('cancelled', ReservationStatus::CANCELLED)
            ->orderBy('r.checkOut', 'ASC');

        if ($channel !== null) {
            $qb->andWhere('r.channel = :channel')->setParameter('channel', $channel);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Nezrušené rezervace s provizí OTA (zrušené viz findCommissionableByCheckoutMonth).
     *
     * @return Reservation[]
     */
    public function findAllWithCommission(): array
    {
        return $this->createQueryBuilder('r')
            ->andWhere('r.commissionAmount IS NOT NULL')
            ->andWhere('r.checkOut IS NOT NULL')
            ->andWhere('r.status != :cancelled')
            ->setParameter('cancelled', ReservationStatus::CANCELLED)
            ->orderBy('r.checkOut', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Nadcházející pobyty pro plánování úklidu: ten, který právě probíhá (check_in <= today < check_out),
     * + ty s příjezdem v okně. Třídí podle check_in vzestupně.
     *
     * @return Reservation[]
     */
    public function findUpcoming(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        return $this->createQueryBuilder('r')
            ->andWhere('r.status != :cancelled')
            ->andWhere('(r.checkIn BETWEEN :from AND :to) OR (r.checkOut BETWEEN :from AND :to) OR (r.checkIn <= :from AND r.checkOut >= :from)')
            ->setParameter('cancelled', ReservationStatus::CANCELLED)
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->orderBy('r.checkIn', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Rezervace s aspoň jedním potvrzeným cizincem (host vyplnil check-in) —
     * vstup pro Ubyport frontu. Stav nahlášení (k nahlášení / čeká na doručenku /
     * nahlášeno) určuje volající z polí rezervace + úplnosti údajů hostů.
     *
     * @return Reservation[]
     */
    public function findWithConfirmedForeigners(): array
    {
        return $this->createQueryBuilder('r')
            ->innerJoin(\App\Entity\GuestDocument::class, 'g', 'WITH', 'g.reservation = r')
            ->andWhere('g.isCzechCitizen = false')
            ->andWhere('g.confirmedAt IS NOT NULL')
            ->andWhere('r.status != :cancelled')
            ->setParameter('cancelled', ReservationStatus::CANCELLED)
            ->groupBy('r.id')
            ->orderBy('r.checkIn', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Rezervace, které potřebují doplnit údaje (typicky OTA trigger bez hosta).
     *
     * @return Reservation[]
     */
    public function findNeedsDetails(): array
    {
        return $this->createQueryBuilder('r')
            ->andWhere('r.status = :needs')
            ->setParameter('needs', ReservationStatus::NEEDS_DETAILS)
            ->orderBy('r.checkIn', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Rezervace pro přehledový seznam. Bez zvoleného stavu vrací všechny kromě
     * zrušených — ty se zobrazí jen při explicitním filtru na stav „Zrušeno".
     *
     * @return Reservation[]
     */
    public function findForList(?ReservationStatus $status): array
    {
        $qb = $this->createQueryBuilder('r')
            ->orderBy('r.checkIn', 'DESC');

        if ($status !== null) {
            return $qb->andWhere('r.status = :status')
                ->setParameter('status', $status)
                ->getQuery()
                ->getResult();
        }

        $qb->andWhere('r.status != :cancelled')
            ->setParameter('cancelled', ReservationStatus::CANCELLED);

        return $qb->getQuery()->getResult();
    }

    /**
     * Rezervace, jejichž celý pobyt spadá do intervalu mezi dvěma odečty elektřiny.
     * Konvence: check_in >= readingFrom a check_out <= readingTo (tj. odečet udělaný
     * mimo pobyt). Cancelled vyloučeny.
     *
     * @return Reservation[]
     */
    public function findInInterval(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        return $this->createQueryBuilder('r')
            ->andWhere('r.checkIn >= :from')
            ->andWhere('r.checkOut <= :to')
            ->andWhere('r.status != :cancelled')
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->setParameter('cancelled', ReservationStatus::CANCELLED)
            ->orderBy('r.checkIn', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Rezervace s vyplněnými údaji hosta (status != needs_details, není cancelled),
     * jejichž check_in spadá do dneška plus zadaného horizontu. Bez horního omezení
     * do minulosti — jednou nedotaženou fakturu má dashboard držet pingnutou napořád.
     *
     * Použito pro detekci chybějících faktur (porovnání s tabulkou invoice už dělá kontroler).
     *
     * @return Reservation[]
     */
    public function findInvoiceCandidatesUpToCheckIn(\DateTimeImmutable $checkInBefore): array
    {
        return $this->createQueryBuilder('r')
            ->andWhere('r.checkIn <= :horizon')
            ->andWhere('r.status NOT IN (:skip)')
            ->setParameter('horizon', $checkInBefore)
            ->setParameter('skip', [ReservationStatus::CANCELLED, ReservationStatus::NEEDS_DETAILS])
            ->orderBy('r.checkIn', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Rezervace vhodné k naplánování akcí na časovou osu: doplněné (ne needs_details),
     * nezrušené/nedokončené, jejichž pobyt ještě neskončil. Vstup pro app:actions:plan.
     *
     * @return Reservation[]
     */
    public function findForActionPlanning(\DateTimeImmutable $notEndedBefore): array
    {
        return $this->createQueryBuilder('r')
            ->andWhere('COALESCE(r.checkOut, r.checkIn) >= :today')
            ->andWhere('r.status NOT IN (:skip)')
            ->setParameter('today', $notEndedBefore)
            ->setParameter('skip', [
                ReservationStatus::CANCELLED,
                ReservationStatus::COMPLETED,
                ReservationStatus::NEEDS_DETAILS,
            ])
            ->orderBy('r.checkIn', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Rezervace, jejichž stav může kalendář posunout dál: potvrzené a probíhající,
     * kterým už nastal den příjezdu. Vstup pro app:reservations:advance.
     *
     * Posun jde jen dopředu (potvrzeno → probíhá → dokončeno), takže dotaz nemusí
     * sahat na dokončené ani na budoucí pobyty.
     *
     * @return Reservation[]
     */
    public function findForStatusAdvance(\DateTimeImmutable $today): array
    {
        return $this->createQueryBuilder('r')
            ->andWhere('r.checkIn <= :today')
            ->andWhere('r.status IN (:advancing)')
            ->setParameter('today', $today)
            ->setParameter('advancing', [ReservationStatus::CONFIRMED, ReservationStatus::IN_PROGRESS])
            ->orderBy('r.checkIn', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Rezervace pro roční ekonomický přehled — podle roku příjezdu, bez zrušených
     * a bez nedoplněných (needs_details nemá cenu ani hosta, řádek by byl prázdný).
     *
     * @return Reservation[]
     */
    public function findForEconomicsYear(int $year): array
    {
        return $this->createQueryBuilder('r')
            ->andWhere('r.checkIn >= :from')
            ->andWhere('r.checkIn < :to')
            ->andWhere('r.status NOT IN (:skip)')
            ->setParameter('from', new \DateTimeImmutable(sprintf('%04d-01-01', $year)))
            ->setParameter('to', new \DateTimeImmutable(sprintf('%04d-01-01', $year + 1)))
            ->setParameter('skip', [ReservationStatus::CANCELLED, ReservationStatus::NEEDS_DETAILS])
            ->orderBy('r.checkIn', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Pobyty, za které se obci ještě rekreační poplatek neodvedl, bez zrušených
     * a neúplných. S `$until` jen s příjezdem nejpozději toho dne.
     *
     * @return Reservation[]
     */
    public function findWithoutRecreationFeeRemittance(?\DateTimeImmutable $until = null): array
    {
        $remitted = $this->getEntityManager()->createQueryBuilder()
            ->select('1')
            ->from(RecreationFeeRemittance::class, 'f')
            ->join('f.reservations', 'fr')
            ->where('fr = r');

        $expr = $this->getEntityManager()->getExpressionBuilder();
        $qb = $this->createQueryBuilder('r')
            ->andWhere('r.status NOT IN (:skip)')
            ->andWhere($expr->not($expr->exists($remitted->getDQL())))
            ->setParameter('skip', [ReservationStatus::CANCELLED, ReservationStatus::NEEDS_DETAILS])
            ->orderBy('r.checkIn', 'ASC');
        if ($until !== null) {
            $qb->andWhere('r.checkIn <= :until')->setParameter('until', $until);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Roky, ve kterých existuje aspoň jedna rezervace (pro výběr roku v přehledu).
     *
     * @return list<int>
     */
    public function findDistinctCheckInYears(): array
    {
        $row = $this->createQueryBuilder('r')
            ->select('MIN(r.checkIn) AS minCheckIn', 'MAX(r.checkIn) AS maxCheckIn')
            ->getQuery()
            ->getSingleResult();

        if ($row['minCheckIn'] === null) {
            return [];
        }

        $min = (int) (new \DateTimeImmutable($row['minCheckIn']))->format('Y');
        $max = (int) (new \DateTimeImmutable($row['maxCheckIn']))->format('Y');

        return array_reverse(range($min, $max));
    }

    /**
     * Rezervace, jejichž pobyt zasahuje do rozsahu [$from; $to) — podklad pro
     * kalendář obsazenosti. Pobyt je půlotevřený interval, bez odjezdu se bere
     * jedna noc. `needs_details` patří dovnitř: termín je obsazený i bez údajů
     * hosta. Zrušené ven.
     *
     * @return Reservation[]
     */
    public function findOverlappingRange(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        return $this->createQueryBuilder('r')
            ->andWhere('r.status != :cancelled')
            ->andWhere('r.checkIn < :to')
            ->andWhere("COALESCE(r.checkOut, DATE_ADD(r.checkIn, 1, 'day')) >= :from")
            ->setParameter('cancelled', ReservationStatus::CANCELLED)
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->orderBy('r.checkIn', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Rezervace blokující kapacitu pro iCal export obsazenosti — vše nezrušené,
     * jehož pobyt končí od `$from` dál (probíhající i budoucí). Skryté detaily
     * (needs_details) blokují taky — dokud rezervaci nezrušíme, termín je obsazený.
     *
     * @return Reservation[]
     */
    public function findForAvailabilityExport(\DateTimeImmutable $from): array
    {
        return $this->createQueryBuilder('r')
            ->andWhere('r.status != :cancelled')
            ->andWhere('COALESCE(r.checkOut, r.checkIn) >= :from')
            ->setParameter('cancelled', ReservationStatus::CANCELLED)
            ->setParameter('from', $from)
            ->orderBy('r.checkIn', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Rezervace bez zákazníka, u kterých je koho poznat — mají jméno, e-mail nebo
     * telefon. Bloky z kalendáře bez údajů sem nepatří. Telefon mimo E.164 se
     * nepáruje (`CustomerKey`), takže se sem sám bez dalšího údaje nedostane.
     *
     * @return Reservation[]
     */
    public function findWithoutCustomer(): array
    {
        return $this->createQueryBuilder('r')
            ->andWhere('r.customer IS NULL')
            ->andWhere("r.guestContact.email IS NOT NULL OR r.guestContact.phone LIKE '+%' OR TRIM(COALESCE(r.guestName, '')) != ''")
            ->orderBy('r.checkIn', 'ASC')
            ->addOrderBy('r.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Všechny rezervace zákazníka včetně zrušených, od nejnovější.
     *
     * @return Reservation[]
     */
    public function findAllOfCustomer(Customer $customer): array
    {
        return $this->createQueryBuilder('r')
            ->andWhere('r.customer = :customer')
            ->setParameter('customer', $customer)
            ->orderBy('r.checkIn', 'DESC')
            ->addOrderBy('r.id', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Rezervace více zákazníků najednou (dávkové součty pro seznam hostů).
     *
     * @param Customer[] $customers
     *
     * @return Reservation[]
     */
    public function findAllOfCustomers(array $customers): array
    {
        if ($customers === []) {
            return [];
        }

        return $this->createQueryBuilder('r')
            ->andWhere('r.customer IN (:customers)')
            ->setParameter('customers', $customers)
            ->orderBy('r.checkIn', 'DESC')
            ->addOrderBy('r.id', 'DESC')
            ->getQuery()
            ->getResult();
    }
}
