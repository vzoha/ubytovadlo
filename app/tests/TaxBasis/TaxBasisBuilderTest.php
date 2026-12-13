<?php

/*
 * This file is part of Ubytovadlo.
 *
 * SPDX-License-Identifier: LicenseRef-FSL-1.1-ALv2
 * SPDX-FileCopyrightText: 2026 Vojtěch Žoha
 */

declare(strict_types=1);

namespace App\Tests\TaxBasis;

use App\Entity\Account;
use App\Entity\Cleaning;
use App\Entity\Invoice;
use App\Entity\InvoiceLine;
use App\Entity\LedgerEntry;
use App\Entity\Reservation;
use App\Entity\ReservationReceipt;
use App\Enum\AccountType;
use App\Enum\Channel;
use App\Enum\IncomeSource;
use App\Enum\InvoiceType;
use App\Enum\LedgerEntryType;
use App\Enum\ReceiptOrigin;
use App\Enum\ReservationStatus;
use App\TaxBasis\TaxBasis;
use App\TaxBasis\TaxBasisBuilder;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class TaxBasisBuilderTest extends KernelTestCase
{
    private const string TODAY = '2026-06-30';

    private EntityManagerInterface $em;
    private TaxBasisBuilder $builder;
    private Account $bank;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        $em = $container->get('doctrine')->getManager();
        \assert($em instanceof EntityManagerInterface);
        $this->em = $em;
        $this->builder = $container->get(TaxBasisBuilder::class);

        foreach ([ReservationReceipt::class, LedgerEntry::class, Account::class, Cleaning::class, InvoiceLine::class, Invoice::class, Reservation::class] as $class) {
            $this->em->createQuery('DELETE FROM ' . $class . ' e')->execute();
        }
        $this->bank = new Account('Banka', AccountType::BANK, 0, new \DateTimeImmutable('2025-01-01'));
        $this->em->persist($this->bank);
    }

    public function testCountsPaymentsByReceivedDateNotByStay(): void
    {
        // Záloha přišla v roce 2025, doplatek v roce 2026 — do podkladu 2026 jen doplatek.
        $stay = $this->reservation(Channel::WEB, '2026-01-08', 'Host Zálohový');
        $this->receipt($stay, '1000.00', '2025-12-20', IncomeSource::PAID_INVOICE, 1);
        $this->receipt($stay, '4000.00', '2026-01-10', IncomeSource::PAID_INVOICE, 2);
        // Záloha na pobyt příštího roku přišla letos — patří do letoška.
        $next = $this->reservation(Channel::WEB, '2027-07-07', 'Host Příštíroční');
        $this->receipt($next, '500.00', '2026-05-01', IncomeSource::PAID_INVOICE, 3);
        $this->em->flush();

        $basis = $this->build();

        self::assertCount(2, $basis->lines);
        self::assertSame('4500.00', $basis->grossCzk());
        self::assertSame('0.00', $basis->commissionCzk());
        self::assertSame('Host Zálohový', $basis->lines[0]->reservation->getGuestName());
    }

    public function testOtaPayoutIsGrossedUpByCommissionOnce(): void
    {
        $booking = $this->reservation(Channel::BOOKING, '2026-03-01', 'Host Portálový');
        $booking->setCommissionAmount('300.00');
        $booking->setCommissionCurrency('CZK');
        // Výplata rozdělená na dvě platby — provize se přičte jen jednou.
        $this->receipt($booking, '2000.00', '2026-03-05', IncomeSource::OTA_PAYOUT, 1, ReceiptOrigin::MANUAL);
        $this->receipt($booking, '700.00', '2026-03-12', IncomeSource::OTA_PAYOUT, 2, ReceiptOrigin::MANUAL_PAYMENT);
        $this->em->flush();

        $basis = $this->build();

        self::assertSame('3000.00', $basis->grossCzk());
        self::assertSame('300.00', $basis->commissionCzk());
        self::assertSame('2700.00', $basis->afterCommissionCzk());
        self::assertFalse($basis->hasEstimatedPayouts());
        // Pobyt je jeden řádek s datem první výplaty, bez faktury hostovi.
        self::assertCount(1, $basis->lines);
        self::assertSame('2026-03-05', $basis->lines[0]->receivedOn->format('Y-m-d'));
        self::assertNull($basis->lines[0]->invoiceNumber);
        self::assertSame(1, $basis->countWithoutInvoice());
    }

    public function testOtaAmountComesFromGuestInvoice(): void
    {
        $booking = $this->reservation(Channel::BOOKING, '2026-03-01', 'Host Fakturovaný');
        $booking->setCommissionAmount('300.00');
        $booking->setCommissionCurrency('CZK');
        $invoice = new Invoice('2026007', 2026, 7, InvoiceType::FULL, $booking, new \DateTimeImmutable('2026-03-03'), null);
        $invoice->setTotalAmount('3050.00');
        $this->em->persist($invoice);
        // Odhad výplaty z ceny se od faktury liší (jiný kurz) — platí faktura.
        $this->receipt($booking, '2700.00', '2026-03-03', IncomeSource::ESTIMATE, 0, ReceiptOrigin::ESTIMATE);
        $this->em->flush();

        $line = $this->build()->lines[0];

        self::assertSame('2026007', $line->invoiceNumber);
        self::assertSame('3050.00', $line->grossCzk);
        self::assertSame('300.00', $line->commissionCzk);
        self::assertSame('2750.00', $line->afterCommissionCzk());
    }

    public function testEstimateIsFlagged(): void
    {
        $booking = $this->reservation(Channel::BOOKING, '2026-04-01', 'Host Odhadnutý');
        $booking->setCommissionAmount('150.00');
        $booking->setCommissionCurrency('CZK');
        $this->receipt($booking, '850.00', '2026-04-03', IncomeSource::ESTIMATE, 0, ReceiptOrigin::ESTIMATE);
        $this->em->flush();

        $basis = $this->build();

        self::assertTrue($basis->hasEstimatedPayouts());
        self::assertTrue($basis->lines[0]->payoutEstimated);
        self::assertSame('1000.00', $basis->grossCzk());
    }

    public function testFuturePaymentAndOtherYearsAreExcluded(): void
    {
        $stay = $this->reservation(Channel::WEB, '2026-08-01', 'Host Budoucí');
        // Platba s datem po dnešku ještě nepřišla.
        $this->receipt($stay, '3000.00', '2026-08-03', IncomeSource::PAID_INVOICE, 1);
        $this->em->flush();

        $basis = $this->build();

        self::assertSame([], $basis->lines);
        self::assertSame('0.00', $basis->grossCzk());
    }

    public function testOtherIncomeFromAccountsIsExcluded(): void
    {
        // Úroky z účtu nejsou příjem z ubytování.
        $entry = new LedgerEntry(LedgerEntryType::INCOME, new \DateTimeImmutable('2026-02-14'), 120, $this->bank);
        $entry->setNote('Úroky');
        $this->em->persist($entry);
        $this->em->flush();

        self::assertSame([], $this->build()->lines);
    }

    public function testRealizedStayWithoutPaymentIsListedAsMissing(): void
    {
        $unpaid = $this->reservation(Channel::WEB, '2026-05-10', 'Host Nezaplacený');
        $paid = $this->reservation(Channel::WEB, '2026-05-20', 'Host Zaplacený');
        $this->receipt($paid, '2000.00', '2026-05-22', IncomeSource::PAID_INVOICE, 1);
        $this->reservation(Channel::WEB, '2026-09-01', 'Host Plánovaný');
        $this->em->flush();

        $missing = $this->build()->missingPayment;

        self::assertCount(1, $missing);
        self::assertSame($unpaid->getId(), $missing[0]->getId());
    }

    public function testEmptyYear(): void
    {
        $basis = $this->build();

        self::assertSame([], $basis->lines);
        self::assertSame([], $basis->missingPayment);
        self::assertFalse($basis->hasEstimatedPayouts());
    }

    private function build(): TaxBasis
    {
        return $this->builder->build(2026, new \DateTimeImmutable(self::TODAY));
    }

    private function reservation(Channel $channel, string $checkIn, string $guest): Reservation
    {
        $reservation = new Reservation($channel, new \DateTimeImmutable($checkIn));
        $reservation->setCheckOut((new \DateTimeImmutable($checkIn))->modify('+2 days'));
        $reservation->setStatus(ReservationStatus::CONFIRMED);
        $reservation->setGuestName($guest);
        $this->em->persist($reservation);

        return $reservation;
    }

    private function receipt(Reservation $reservation, string $amount, string $receivedOn, IncomeSource $source, int $originId, ReceiptOrigin $origin = ReceiptOrigin::INVOICE): void
    {
        $receipt = new ReservationReceipt($reservation, $amount, $source, $origin, $originId);
        $receipt->setAccount($this->bank);
        $receipt->setReceivedOn(new \DateTimeImmutable($receivedOn));
        $this->em->persist($receipt);
    }
}
