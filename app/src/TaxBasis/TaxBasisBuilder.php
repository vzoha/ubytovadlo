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
use App\Entity\ReservationReceipt;
use App\Enum\IncomeSource;
use App\Enum\ReceiptOrigin;
use App\Profit\ReservationProfitCalculator;
use App\Profit\YearEconomicsBuilder;
use App\Repository\InvoiceRepository;
use App\Repository\LedgerEntryRepository;
use App\Repository\ReservationReceiptRepository;
use App\Repository\ReservationRepository;

/**
 * Sestaví daňový podklad za rok z přijatých plateb (datum přijetí v roce, nejpozději
 * dnes) a ostatních příjmů z účtů. Výplata z portálu se navýší o provizi rezervace,
 * a to jen jednou, i kdyby rezervace měla výplat víc.
 */
final class TaxBasisBuilder
{
    public function __construct(
        private readonly ReservationReceiptRepository $receipts,
        private readonly LedgerEntryRepository $ledger,
        private readonly ReservationRepository $reservations,
        private readonly InvoiceRepository $invoices,
        private readonly ReservationProfitCalculator $profits,
    ) {
    }

    public function build(int $year, \DateTimeImmutable $today): TaxBasis
    {
        $from = new \DateTimeImmutable(sprintf('%04d-01-01', $year));
        $to = min(new \DateTimeImmutable(sprintf('%04d-12-31', $year)), $today);

        $receipts = $this->receipts->findReceivedBetween($from, $to);

        $lines = [...$this->receiptLines($receipts), ...$this->otherIncomeLines($year, $to)];
        usort($lines, static fn (TaxBasisLine $a, TaxBasisLine $b): int => $a->receivedOn <=> $b->receivedOn);

        return new TaxBasis($year, $lines, $this->missingPayment($year, $today));
    }

    /**
     * @param ReservationReceipt[] $receipts
     *
     * @return list<TaxBasisLine>
     */
    private function receiptLines(array $receipts): array
    {
        $commissions = $this->otaCommissions($receipts);
        $invoiceNumbers = $this->invoiceNumbers($receipts);

        $lines = [];
        foreach ($receipts as $receipt) {
            $reservation = $receipt->getReservation();
            $commission = $commissions[(int) $reservation->getId()] ?? '0.00';
            // Provize patří k rezervaci jen jednou — další výplata už je bez ní.
            unset($commissions[(int) $reservation->getId()]);

            $receivedOn = $receipt->getReceivedOn();
            \assert($receivedOn !== null);

            $lines[] = new TaxBasisLine(
                $receivedOn,
                $reservation,
                $reservation->getGuestName() ?? '—',
                $reservation->getChannel()->label(),
                $receipt->getOriginType() === ReceiptOrigin::INVOICE
                    ? ($invoiceNumbers[$receipt->getOriginId()] ?? $receipt->getSource()->label())
                    : $receipt->getSource()->label(),
                bcadd($receipt->getAmountCzk(), $commission, 2),
                $commission,
                $receipt->getSource() === IncomeSource::ESTIMATE,
            );
        }

        return $lines;
    }

    /**
     * Provize v CZK pro rezervace z portálů, jejichž platba je výplatou (nebo jejím odhadem).
     *
     * @param ReservationReceipt[] $receipts
     *
     * @return array<int, string> reservationId => provize
     */
    private function otaCommissions(array $receipts): array
    {
        $payoutReservations = [];
        foreach ($receipts as $receipt) {
            $reservation = $receipt->getReservation();
            $isPayout = \in_array($receipt->getSource(), [IncomeSource::OTA_PAYOUT, IncomeSource::ESTIMATE], true);
            if ($isPayout && $reservation->getChannel()->isOta()) {
                $payoutReservations[(int) $reservation->getId()] = $reservation;
            }
        }

        $commissions = [];
        foreach ($this->profits->calculateBatch(array_values($payoutReservations)) as $id => $profit) {
            $commissions[$id] = $profit->commissionCzk;
        }

        return $commissions;
    }

    /**
     * @param ReservationReceipt[] $receipts
     *
     * @return array<int, string> invoiceId => číslo faktury
     */
    private function invoiceNumbers(array $receipts): array
    {
        $ids = [];
        foreach ($receipts as $receipt) {
            if ($receipt->getOriginType() === ReceiptOrigin::INVOICE) {
                $ids[] = $receipt->getOriginId();
            }
        }
        if ($ids === []) {
            return [];
        }

        $numbers = [];
        foreach ($this->invoices->findBy(['id' => array_unique($ids)]) as $invoice) {
            $numbers[(int) $invoice->getId()] = $invoice->getNumber();
        }

        return $numbers;
    }

    /**
     * Ostatní příjmy zapsané v účtech (storno poplatky, náhrady, úroky).
     *
     * @return list<TaxBasisLine>
     */
    private function otherIncomeLines(int $year, \DateTimeImmutable $to): array
    {
        $lines = [];
        foreach ($this->ledger->findIncomeInYear($year) as $entry) {
            if ($entry->getOccurredOn() > $to) {
                continue;
            }
            $amount = bcadd((string) $entry->getAmountCzk(), '0', 2);
            $lines[] = new TaxBasisLine(
                $entry->getOccurredOn(),
                $entry->getReservation(),
                $entry->getNote() ?? 'Ostatní příjem',
                '—',
                'Ostatní příjem',
                $amount,
                '0.00',
                false,
            );
        }

        return $lines;
    }

    /**
     * Uskutečněné pobyty s příjezdem v roce, ke kterým v evidenci není žádná platba.
     *
     * @return list<Reservation>
     */
    private function missingPayment(int $year, \DateTimeImmutable $today): array
    {
        $stays = array_values(array_filter(
            $this->reservations->findForEconomicsYear($year),
            static fn (Reservation $r): bool => YearEconomicsBuilder::isRealized($r, $today),
        ));
        $withReceipt = $this->receipts->findReservationIdsWithReceipt(array_map(
            static fn (Reservation $r): int => (int) $r->getId(),
            $stays,
        ));

        return array_values(array_filter(
            $stays,
            static fn (Reservation $r): bool => !isset($withReceipt[(int) $r->getId()]),
        ));
    }
}
