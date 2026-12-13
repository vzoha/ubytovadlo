<?php

/*
 * This file is part of Ubytovadlo.
 *
 * SPDX-License-Identifier: LicenseRef-FSL-1.1-ALv2
 * SPDX-FileCopyrightText: 2026 Vojtěch Žoha
 */

declare(strict_types=1);

namespace App\TaxBasis;

use App\Currency\CurrencyConverter;
use App\Entity\Invoice;
use App\Entity\Reservation;
use App\Entity\ReservationReceipt;
use App\Enum\IncomeSource;
use App\Enum\InvoiceType;
use App\Enum\ReceiptOrigin;
use App\Profit\ReservationProfit;
use App\Profit\ReservationProfitCalculator;
use App\Profit\YearEconomicsBuilder;
use App\Repository\InvoiceRepository;
use App\Repository\ReservationReceiptRepository;
use App\Repository\ReservationRepository;

/**
 * Sestaví daňový podklad za rok z přijatých plateb za pobyty (datum přijetí v roce,
 * nejpozději dnes). Úroky a ostatní příjmy z účtů do něj nepatří — nejsou příjmem
 * z ubytování.
 *
 * Příjmem pobytu z portálu je celá cena pobytu, ne výplata ponížená o provizi:
 * částka se bere z faktury hostovi, bez ní jako výplata + provize. Pobyt se
 * započte jednou, k první výplatě v roce, i když jich portál poslal víc.
 */
final class TaxBasisBuilder
{
    public function __construct(
        private readonly ReservationReceiptRepository $receipts,
        private readonly ReservationRepository $reservations,
        private readonly InvoiceRepository $invoices,
        private readonly ReservationProfitCalculator $profits,
        private readonly CurrencyConverter $converter,
    ) {
    }

    public function build(int $year, \DateTimeImmutable $today): TaxBasis
    {
        $from = new \DateTimeImmutable(sprintf('%04d-01-01', $year));
        $to = min(new \DateTimeImmutable(sprintf('%04d-12-31', $year)), $today);

        $receipts = $this->receipts->findReceivedBetween($from, $to);

        return new TaxBasis($year, $this->receiptLines($receipts), $this->missingPayment($year, $today));
    }

    /**
     * @param ReservationReceipt[] $receipts
     *
     * @return list<TaxBasisLine>
     */
    private function receiptLines(array $receipts): array
    {
        $payoutStays = $this->payoutStays($receipts);
        $invoiceNumbers = $this->invoiceNumbers($receipts);

        $lines = [];
        $payoutReceipts = [];
        foreach ($receipts as $receipt) {
            $id = (int) $receipt->getReservation()->getId();
            if (isset($payoutStays[$id])) {
                $payoutReceipts[$id][] = $receipt;
                continue;
            }
            $invoiceNumber = $receipt->getOriginType() === ReceiptOrigin::INVOICE ? ($invoiceNumbers[$receipt->getOriginId()] ?? null) : null;
            $lines[] = new TaxBasisLine($this->receivedOn($receipt), $receipt->getReservation(), $invoiceNumber, $receipt->getAmountCzk(), '0.00', false);
        }

        $commissions = $this->commissions($payoutStays);
        $guestInvoices = $this->guestInvoices($payoutStays);
        foreach ($payoutReceipts as $id => $stayReceipts) {
            $lines[] = $this->payoutLine($stayReceipts, $commissions[$id] ?? '0.00', $guestInvoices[$id] ?? null);
        }

        usort($lines, static fn (TaxBasisLine $a, TaxBasisLine $b): int => $a->receivedOn <=> $b->receivedOn);

        return $lines;
    }

    /**
     * Jeden řádek za pobyt z portálu: datum první výplaty, částka z faktury hostovi,
     * bez ní součet výplat + provize.
     *
     * @param non-empty-list<ReservationReceipt> $stayReceipts
     */
    private function payoutLine(array $stayReceipts, string $commission, ?Invoice $guestInvoice): TaxBasisLine
    {
        $first = $stayReceipts[0];
        $reservation = $first->getReservation();
        $invoiceCzk = $guestInvoice !== null ? $this->invoiceCzk($guestInvoice, $reservation) : null;

        $payouts = '0.00';
        foreach ($stayReceipts as $receipt) {
            $payouts = bcadd($payouts, $receipt->getAmountCzk(), 2);
        }

        return new TaxBasisLine(
            $this->receivedOn($first),
            $reservation,
            $invoiceCzk !== null ? $guestInvoice?->getNumber() : null,
            $invoiceCzk ?? bcadd($payouts, $commission, 2),
            $commission,
            $first->getSource() === IncomeSource::ESTIMATE,
        );
    }

    private function receivedOn(ReservationReceipt $receipt): \DateTimeImmutable
    {
        $receivedOn = $receipt->getReceivedOn();
        \assert($receivedOn !== null, 'findReceivedBetween vrací jen platby s datem přijetí');

        return $receivedOn;
    }

    /**
     * Pobyty z portálů, za které přišla výplata (nebo je jen její odhad).
     *
     * @param ReservationReceipt[] $receipts
     *
     * @return array<int, Reservation> reservationId => rezervace
     */
    private function payoutStays(array $receipts): array
    {
        $stays = [];
        foreach ($receipts as $receipt) {
            $reservation = $receipt->getReservation();
            $isPayout = \in_array($receipt->getSource(), [IncomeSource::OTA_PAYOUT, IncomeSource::ESTIMATE], true);
            if ($isPayout && $reservation->getChannel()->isOta()) {
                $stays[(int) $reservation->getId()] = $reservation;
            }
        }

        return $stays;
    }

    /**
     * @param array<int, Reservation> $stays
     *
     * @return array<int, string> reservationId => provize v CZK
     */
    private function commissions(array $stays): array
    {
        return array_map(
            static fn (ReservationProfit $profit): string => $profit->commissionCzk,
            $this->profits->calculateBatch(array_values($stays)),
        );
    }

    /**
     * Faktura hostovi na celý pobyt (FULL) — doklad, který k pobytu z portálu vystavuje ubytovatel.
     *
     * @param array<int, Reservation> $stays
     *
     * @return array<int, Invoice> reservationId => faktura
     */
    private function guestInvoices(array $stays): array
    {
        $found = [];
        foreach ($this->invoices->findGroupedByReservations(array_values($stays)) as $id => $invoices) {
            foreach ($invoices as $invoice) {
                if ($invoice->getType() === InvoiceType::FULL) {
                    $found[$id] = $invoice;
                }
            }
        }

        return $found;
    }

    private function invoiceCzk(Invoice $invoice, Reservation $reservation): ?string
    {
        return $this->converter->toCzk(
            $invoice->getTotalAmount(),
            $invoice->getCurrency(),
            $invoice->getExchangeRate() ?? $reservation->getVatReverseCharge()->getCnbRate(),
        );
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
