<?php

/*
 * This file is part of Ubytovadlo.
 *
 * SPDX-License-Identifier: LicenseRef-FSL-1.1-ALv2
 * SPDX-FileCopyrightText: 2026 Vojtěch Žoha
 */

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Account;
use App\Entity\Cleaning;
use App\Entity\Invoice;
use App\Entity\InvoiceLine;
use App\Entity\LedgerEntry;
use App\Entity\Reservation;
use App\Entity\ReservationReceipt;
use App\Entity\User;
use App\Enum\AccountType;
use App\Enum\Channel;
use App\Enum\IncomeSource;
use App\Enum\ReceiptOrigin;
use App\Enum\ReservationStatus;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class TaxBasisControllerTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $em = static::getContainer()->get('doctrine')->getManager();
        \assert($em instanceof EntityManagerInterface);

        foreach ([ReservationReceipt::class, LedgerEntry::class, Account::class, Cleaning::class, InvoiceLine::class, Invoice::class, Reservation::class, User::class] as $class) {
            $em->createQuery('DELETE FROM ' . $class . ' e')->execute();
        }

        $user = new User('tax-basis-test@example.com');
        $user->setPassword('unused');
        $em->persist($user);

        $bank = new Account('Banka', AccountType::BANK, 0, new \DateTimeImmutable('2025-01-01'));
        $em->persist($bank);

        $paid = new Reservation(Channel::WEB, new \DateTimeImmutable('2025-03-10'));
        $paid->setCheckOut(new \DateTimeImmutable('2025-03-12'));
        $paid->setStatus(ReservationStatus::CONFIRMED);
        $paid->setGuestName('Hana Zaplacená');
        $em->persist($paid);
        $receipt = new ReservationReceipt($paid, '4321.00', IncomeSource::PAID_INVOICE, ReceiptOrigin::INVOICE, 999);
        $receipt->setAccount($bank);
        $receipt->setReceivedOn(new \DateTimeImmutable('2025-03-13'));
        $em->persist($receipt);

        $unpaid = new Reservation(Channel::WEB, new \DateTimeImmutable('2025-04-10'));
        $unpaid->setCheckOut(new \DateTimeImmutable('2025-04-12'));
        $unpaid->setStatus(ReservationStatus::CONFIRMED);
        $unpaid->setGuestName('Petr Nezaplacený');
        $em->persist($unpaid);

        $em->flush();
        $this->client->loginUser($user);
    }

    public function testPageShowsPaymentsTotalsAndMissing(): void
    {
        $this->client->request('GET', '/ekonomika/danovy-podklad/2025');

        self::assertResponseIsSuccessful();
        $body = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Daňový podklad 2025', $body);
        self::assertStringContainsString('Hana Zaplacená', $body);
        self::assertStringContainsString('4 321', $body);
        self::assertStringContainsString('Pobyty bez zapsané platby', $body);
        self::assertStringContainsString('Petr Nezaplacený', $body);
    }

    public function testEmptyYearShowsEmptyState(): void
    {
        $this->client->request('GET', '/ekonomika/danovy-podklad/2020');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.table-empty', 'žádná platba');
    }

    public function testCsvExport(): void
    {
        $this->client->request('GET', '/ekonomika/danovy-podklad/2025/podklad.csv');

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'text/csv; charset=UTF-8');
        $csv = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('13.03.2025;"Hana Zaplacená";', $csv);
        self::assertStringContainsString('Celkem;;;;4321,00;0,00;4321,00;', $csv);
    }

    public function testPdfExport(): void
    {
        $this->client->request('GET', '/ekonomika/danovy-podklad/2025/podklad.pdf');

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/pdf');
        self::assertStringStartsWith('%PDF', (string) $this->client->getResponse()->getContent());
    }

    public function testOverviewLinksToTaxBasis(): void
    {
        $this->client->request('GET', '/ekonomika/2025');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('/ekonomika/danovy-podklad/2025', (string) $this->client->getResponse()->getContent());
    }
}
