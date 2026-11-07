<?php

/*
 * This file is part of Ubytovadlo.
 *
 * SPDX-License-Identifier: LicenseRef-FSL-1.1-ALv2
 * SPDX-FileCopyrightText: 2026 Vojtěch Žoha
 */

declare(strict_types=1);

namespace App\Invoice;

use App\Cashflow\IncomeUpserter;
use App\Entity\Invoice;
use App\Entity\InvoiceLine;
use App\Entity\ReservationNote;
use App\Enum\InvoiceType;
use App\Enum\NoteType;
use App\Enum\PaymentMethod;
use App\Enum\PdfSource;
use App\Formatting\Money;
use App\Reservation\Event\ReservationFinancialsChangedEvent;
use Doctrine\ORM\EntityManagerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Přepočet nezaplacené faktury podle aktuální ceny rezervace pod stejným číslem.
 * Smí jen u dodavatele bez výstupní DPH — doklad neplátce není daňový doklad;
 * plátce opravuje opravným daňovým dokladem.
 */
class InvoiceRecalculator
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly InvoiceService $invoices,
        private readonly IssuerProfileProvider $issuerProvider,
        private readonly DepositConfig $depositConfig,
        private readonly IncomeUpserter $incomeUpserter,
        private readonly EventDispatcherInterface $dispatcher,
    ) {
    }

    /** Částka podle aktuální ceny rezervace; null, když fakturu přepočítat nelze. */
    public function recalculatedTotal(Invoice $invoice): ?string
    {
        $lines = $this->recalculatedLines($invoice);
        if ($lines === null) {
            return null;
        }

        return array_reduce($lines, static fn (string $sum, InvoiceLine $line): string => bcadd($sum, $line->getTotalPrice(), 2), '0.00');
    }

    /** Přepíše řádky a částku, obnoví QR a PDF a změnu zapíše na časovou osu rezervace. */
    public function recalculate(Invoice $invoice): void
    {
        $lines = $this->recalculatedLines($invoice);
        if ($lines === null) {
            throw new \LogicException(sprintf('Fakturu %s nelze přepočítat — je zaplacená, importovaná, v cizí měně, rezervace nemá cenu, nebo dodavatel účtuje DPH.', $invoice->getNumber()));
        }
        $oldTotal = $invoice->getTotalAmount();

        $this->replaceLines($invoice, $lines);
        if ($invoice->getPaymentMethod() === PaymentMethod::CASH) {
            CashRounding::applyTo($invoice);
        } elseif ($invoice->getQrPayload() !== null) {
            $this->invoices->refreshBankQr($invoice);
        }

        $reservation = $invoice->getReservation();
        $this->em->persist(new ReservationNote($reservation, NoteType::POZNAMKA, sprintf(
            'Faktura %s přepočítána podle ceny rezervace: %s → %s',
            $invoice->getNumber(),
            Money::format($oldTotal, $invoice->getCurrency()),
            Money::format($invoice->getTotalAmount(), $invoice->getCurrency()),
        )));
        $this->invoices->regeneratePdf($invoice);

        $this->incomeUpserter->recompute($reservation);
        $this->dispatcher->dispatch(new ReservationFinancialsChangedEvent($reservation));
    }

    /** @return list<InvoiceLine>|null */
    private function recalculatedLines(Invoice $invoice): ?array
    {
        $price = $invoice->getReservation()->getPriceTotal();
        if ($price === null || !$this->isRecalculable($invoice)) {
            return null;
        }
        $rate = $this->invoices->accommodationVatRate();

        if ($invoice->getType() === InvoiceType::DEPOSIT) {
            $amount = $this->depositConfig->computeAmount($price);

            return $amount === null ? null : [new InvoiceLine('Záloha na ubytovací služby', $amount, vatRate: $rate)];
        }

        $lines = [new InvoiceLine('Ubytovací služby', Money::normalize($price), vatRate: $rate)];
        $deposit = $invoice->getParentInvoice();
        if ($invoice->getType() === InvoiceType::FINAL && $deposit !== null) {
            $lines[] = new InvoiceLine('Odpočet zálohy (faktura ' . $deposit->getNumber() . ')', '-' . $deposit->getTotalAmount(), vatRate: $rate);
        }

        return $lines;
    }

    private function isRecalculable(Invoice $invoice): bool
    {
        $taxProfile = $invoice->getTaxProfileSnapshot() ?? $this->issuerProvider->current()->taxProfile;

        return !$invoice->isPaid()
            && $invoice->getPdfSource() === PdfSource::GENERATED
            && !$taxProfile->chargesOutputVat()
            && $invoice->getReservation()->getPriceCurrency() === 'CZK';
    }

    /** @param list<InvoiceLine> $lines */
    private function replaceLines(Invoice $invoice, array $lines): void
    {
        foreach ($invoice->getLines()->toArray() as $line) {
            $invoice->removeLine($line);
        }
        $total = '0.00';
        foreach ($lines as $position => $line) {
            $invoice->addLine($line->setPosition($position));
            $total = bcadd($total, $line->getTotalPrice(), 2);
        }
        $invoice->setTotalAmount($total);
    }
}
