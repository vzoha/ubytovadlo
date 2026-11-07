<?php

/*
 * This file is part of Ubytovadlo.
 *
 * SPDX-License-Identifier: LicenseRef-FSL-1.1-ALv2
 * SPDX-FileCopyrightText: 2026 Vojtěch Žoha
 */

declare(strict_types=1);

namespace App\Tests\Invoice;

use App\Cashflow\IncomeUpserter;
use App\Entity\Invoice;
use App\Entity\InvoiceLine;
use App\Entity\Reservation;
use App\Enum\BillingMode;
use App\Enum\Channel;
use App\Enum\PaymentMethod;
use App\Enum\ReservationStatus;
use App\Enum\TaxProfile;
use App\Invoice\CashRounding;
use App\Invoice\DepositConfig;
use App\Invoice\InvoiceNumber;
use App\Invoice\InvoiceNumberAllocator;
use App\Invoice\InvoiceNumberFormat;
use App\Invoice\InvoicePdfRenderer;
use App\Invoice\InvoiceRecalculator;
use App\Invoice\InvoiceService;
use App\Invoice\IssuerProfileProvider;
use App\Invoice\SpaydGenerator;
use App\Invoice\TaxProfileConfig;
use App\Repository\InvoiceRepository;
use App\Repository\SettingRepository;
use App\Vat\CnbExchangeRateClient;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Clock\Clock;

#[AllowMockObjectsWithoutExpectations]
final class InvoiceServicePaymentMethodTest extends TestCase
{
    private InvoiceService $service;
    private InvoiceRecalculator $recalculator;
    private IncomeUpserter&MockObject $incomeUpserter;

    protected function setUp(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $invoiceRepo = $this->createMock(InvoiceRepository::class);
        $invoiceRepo->method('findFirstByReservationAndType')->willReturn(null);

        $allocator = $this->createMock(InvoiceNumberAllocator::class);
        $allocator->method('allocate')->willReturn(new InvoiceNumber(2026, 12));

        $numberFormat = new InvoiceNumberFormat($this->createMock(SettingRepository::class));

        $pdfRenderer = $this->createMock(InvoicePdfRenderer::class);
        $pdfRenderer->method('renderToFile')->willReturn('/tmp/test-invoice.pdf');

        $spayd = $this->createMock(SpaydGenerator::class);
        $spayd->method('generate')->willReturn('SPD*1.0*ACC:CZ00*AM:100.00*CC:CZK');

        // Dodavatel (bankovní spojení) z DB — jen to, co test potřebuje.
        $settings = $this->createMock(SettingRepository::class);
        $settings->method('getString')->willReturnCallback(
            static fn (string $key): ?string => match ($key) {
                'invoice.bank.account' => '123/0300',
                'invoice.bank.iban' => 'CZ00',
                default => null,
            },
        );
        $issuerProvider = new IssuerProfileProvider($settings, new TaxProfileConfig($settings));

        $this->incomeUpserter = $this->createMock(IncomeUpserter::class);

        $depositConfig = new DepositConfig($settings);
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $this->service = new InvoiceService(
            $em,
            $invoiceRepo,
            $allocator,
            $numberFormat,
            $pdfRenderer,
            $spayd,
            $this->createMock(CnbExchangeRateClient::class),
            $issuerProvider,
            $this->incomeUpserter,
            $depositConfig,
            $dispatcher,
            new Clock(),
        );
        $this->recalculator = new InvoiceRecalculator($em, $this->service, $issuerProvider, $depositConfig, $this->incomeUpserter, $dispatcher);
    }

    public function testSwitchToCashClearsBankAccountAndQr(): void
    {
        $invoice = $this->service->issueFull($this->webReservation(), new \DateTimeImmutable('2026-05-29'));
        self::assertSame(PaymentMethod::BANK_TRANSFER, $invoice->getPaymentMethod());
        self::assertNotNull($invoice->getBankAccount());
        self::assertNotNull($invoice->getQrPayload());

        $this->service->changePaymentMethod($invoice, PaymentMethod::CASH);

        self::assertSame(PaymentMethod::CASH, $invoice->getPaymentMethod());
        self::assertNull($invoice->getBankAccount());
        self::assertNull($invoice->getQrPayload());
    }

    public function testSwitchBackToBankRestoresBankAccountAndQr(): void
    {
        $invoice = $this->service->issueFull($this->webReservation(), new \DateTimeImmutable('2026-05-29'));
        $this->service->changePaymentMethod($invoice, PaymentMethod::CASH);

        $this->service->changePaymentMethod($invoice, PaymentMethod::BANK_TRANSFER);

        self::assertSame(PaymentMethod::BANK_TRANSFER, $invoice->getPaymentMethod());
        self::assertSame('123/0300', $invoice->getBankAccount());
        self::assertNotNull($invoice->getQrPayload());
    }

    /**
     * Přepnutí vystavené faktury na hotovost přesouvá reálný příjem z bankovního
     * účtu na hotovostní — úprava proto musí přepočítat příjmy rezervace.
     */
    public function testEditRecomputesReservationIncome(): void
    {
        $reservation = $this->webReservation();
        $invoice = $this->service->issueFull($reservation, new \DateTimeImmutable('2026-05-29'));

        $this->incomeUpserter->expects(self::once())->method('recompute')->with($reservation);

        $this->service->updateIssued(
            $invoice,
            new \DateTimeImmutable('2026-05-29'),
            new \DateTimeImmutable('2026-05-31'),
            new \DateTimeImmutable('2026-05-30'),
            PaymentMethod::CASH,
            new \DateTimeImmutable('2026-05-30'),
        );

        self::assertSame(PaymentMethod::CASH, $invoice->getPaymentMethod());
        self::assertNull($invoice->getBankAccount());
        self::assertSame('2026-05-30', $invoice->getPaidAt()?->format('Y-m-d'));
    }

    /**
     * Hotovost se platí celými korunami — haléře z ceny (typicky přepočet z EUR)
     * musí faktura srovnat samostatným řádkem, ne je nechat na částce k úhradě.
     */
    public function testCashRoundsTotalToWholeCrowns(): void
    {
        $reservation = $this->webReservation();
        $reservation->setPriceTotal('3500.40');
        $invoice = $this->service->issueFull($reservation, new \DateTimeImmutable('2026-05-29'));
        self::assertSame('3500.40', $invoice->getTotalAmount());

        $this->service->changePaymentMethod($invoice, PaymentMethod::CASH);

        self::assertSame('3500.00', $invoice->getTotalAmount());
        $rounding = $this->roundingLine($invoice);
        self::assertNotNull($rounding);
        self::assertSame('-0.40', $rounding->getTotalPrice());
        self::assertNull($rounding->getVatRate(), 'Rozdíl ze zaokrouhlení nenese DPH.');
    }

    public function testSwitchBackToBankRestoresExactTotal(): void
    {
        $reservation = $this->webReservation();
        $reservation->setPriceTotal('3500.60');
        $invoice = $this->service->issueFull($reservation, new \DateTimeImmutable('2026-05-29'));
        $this->service->changePaymentMethod($invoice, PaymentMethod::CASH);
        self::assertSame('3501.00', $invoice->getTotalAmount());

        $this->service->changePaymentMethod($invoice, PaymentMethod::BANK_TRANSFER);

        self::assertSame('3500.60', $invoice->getTotalAmount());
        self::assertNull($this->roundingLine($invoice));
    }

    public function testCashOnWholeCrownsAddsNoRoundingLine(): void
    {
        $invoice = $this->service->issueFull($this->webReservation(), new \DateTimeImmutable('2026-05-29'));

        $this->service->changePaymentMethod($invoice, PaymentMethod::CASH);

        self::assertSame('3500.00', $invoice->getTotalAmount());
        self::assertNull($this->roundingLine($invoice));
    }

    /**
     * Opakovaná úprava faktury nesmí zaokrouhlení nabalovat — druhý průchod
     * počítá znovu z ceny bez zaokrouhlení.
     */
    public function testRepeatedCashSwitchKeepsSingleRoundingLine(): void
    {
        $reservation = $this->webReservation();
        $reservation->setPriceTotal('3500.40');
        $invoice = $this->service->issueFull($reservation, new \DateTimeImmutable('2026-05-29'));

        $this->service->changePaymentMethod($invoice, PaymentMethod::CASH);
        $this->service->changePaymentMethod($invoice, PaymentMethod::CASH);

        self::assertSame('3500.00', $invoice->getTotalAmount());
        self::assertCount(2, $invoice->getLines());
    }

    public function testRecalculateFollowsChangedReservationPrice(): void
    {
        $reservation = $this->webReservation();
        $invoice = $this->service->issueFull($reservation, new \DateTimeImmutable('2026-05-29'));
        $reservation->setPriceTotal('4100');

        self::assertSame('4100.00', $this->recalculator->recalculatedTotal($invoice));
        $this->incomeUpserter->expects(self::once())->method('recompute')->with($reservation);

        $this->recalculator->recalculate($invoice);

        self::assertSame('4100.00', $invoice->getTotalAmount());
        self::assertCount(1, $invoice->getLines());
        self::assertSame('4100.00', $invoice->getLines()->first()->getTotalPrice());
        self::assertSame('2026-05-29', $invoice->getIssuedAt()->format('Y-m-d'), 'Datum vystavení zůstává.');
    }

    public function testRecalculateKeepsCashRounding(): void
    {
        $reservation = $this->webReservation();
        $invoice = $this->service->issueFull($reservation, new \DateTimeImmutable('2026-05-29'));
        $this->service->changePaymentMethod($invoice, PaymentMethod::CASH);
        $reservation->setPriceTotal('4100.40');

        $this->recalculator->recalculate($invoice);

        self::assertSame('4100.00', $invoice->getTotalAmount());
        self::assertNotNull($this->roundingLine($invoice));
    }

    public function testPaidInvoiceIsNotRecalculated(): void
    {
        $invoice = $this->service->issueFull($this->webReservation(), new \DateTimeImmutable('2026-05-29'));
        $invoice->setPaidAt(new \DateTimeImmutable('2026-05-30'));

        self::assertNull($this->recalculator->recalculatedTotal($invoice));
        $this->expectException(\LogicException::class);
        $this->recalculator->recalculate($invoice);
    }

    /** Plátce opravuje daňový doklad opravným dokladem, ne přepisem pod stejným číslem. */
    public function testVatPayerInvoiceIsNotRecalculated(): void
    {
        $invoice = $this->service->issueFull($this->webReservation(), new \DateTimeImmutable('2026-05-29'));
        $invoice->setTaxProfileSnapshot(TaxProfile::VAT_PAYER);

        self::assertNull($this->recalculator->recalculatedTotal($invoice));
    }

    private function roundingLine(Invoice $invoice): ?InvoiceLine
    {
        foreach ($invoice->getLines() as $line) {
            if ($line->getDescription() === CashRounding::LINE_DESCRIPTION) {
                return $line;
            }
        }

        return null;
    }

    private function webReservation(): Reservation
    {
        $r = new Reservation(Channel::WEB, new \DateTimeImmutable('2026-05-28'));
        $r->setCheckOut(new \DateTimeImmutable('2026-05-30'));
        $r->setGuestName('Jan Novák');
        $r->setStatus(ReservationStatus::CONFIRMED);
        $r->setBillingMode(BillingMode::ADMIN_BOOKING);
        $r->setPriceTotal('3500.00');
        $r->setPriceCurrency('CZK');

        return $r;
    }

    /** Platbu kartou vyřídila brána — doklad zůstane se splatností, ale bez účtu a QR. */
    public function testSwitchToCardOnlineClearsBankDetailsAndKeepsDueDate(): void
    {
        $invoice = $this->service->issueFull($this->webReservation(), new \DateTimeImmutable('2026-05-29'));

        $this->service->changePaymentMethod($invoice, PaymentMethod::CARD_ONLINE);

        self::assertSame(PaymentMethod::CARD_ONLINE, $invoice->getPaymentMethod());
        self::assertNull($invoice->getBankAccount());
        self::assertNull($invoice->getQrPayload());
        self::assertSame('2026-05-31', $invoice->getDueAt()?->format('Y-m-d'));
    }

    /**
     * Přepnutí na platbu přes zprostředkovatele je doklad bez dluhu — zmizí
     * účet, QR i splatnost.
     */
    public function testSwitchToPrepaidClearsBankDetailsAndDueDate(): void
    {
        $invoice = $this->service->issueFull($this->webReservation(), new \DateTimeImmutable('2026-05-29'));

        $this->service->changePaymentMethod($invoice, PaymentMethod::PREPAID_INTERMEDIARY);

        self::assertSame(PaymentMethod::PREPAID_INTERMEDIARY, $invoice->getPaymentMethod());
        self::assertNull($invoice->getBankAccount());
        self::assertNull($invoice->getQrPayload());
        self::assertNull($invoice->getDueAt());
    }
}
