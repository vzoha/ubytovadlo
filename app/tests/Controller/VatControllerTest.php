<?php

/*
 * This file is part of Ubytovadlo.
 *
 * SPDX-License-Identifier: LicenseRef-FSL-1.1-ALv2
 * SPDX-FileCopyrightText: 2026 Vojtěch Žoha
 */

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\BookingMonthlyInvoice;
use App\Entity\Embeddable\VatReverseCharge;
use App\Entity\Invoice;
use App\Entity\Reservation;
use App\Entity\Setting;
use App\Entity\User;
use App\Enum\Channel;
use App\Enum\InvoiceType;
use App\Enum\ReservationStatus;
use App\Invoice\TaxProfileConfig;
use App\Repository\SettingRepository;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class VatControllerTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $container = static::getContainer();
        $em = $container->get('doctrine')->getManager();
        \assert($em instanceof EntityManagerInterface);
        $this->em = $em;

        // Clean DB then seed one Booking reservation + matching invoice.
        $this->em->createQuery('DELETE FROM ' . BookingMonthlyInvoice::class . ' i')->execute();
        $this->em->createQuery('DELETE FROM ' . Invoice::class . ' i')->execute();
        $this->em->createQuery('DELETE FROM ' . Reservation::class . ' r')->execute();
        $this->em->createQuery('DELETE FROM ' . User::class . ' u')->execute();
        // Daňový profil (setting) ovlivňuje /dph — každý test startuje jako identifikovaná osoba.
        $this->em->createQuery('DELETE FROM ' . Setting::class . ' s')->execute();

        $hasher = $container->get(UserPasswordHasherInterface::class);
        $user = new User('vat-test@example.com');
        $user->setPassword($hasher->hashPassword($user, 'secret123'));
        $this->em->persist($user);

        $reservation = new Reservation(Channel::BOOKING, new \DateTimeImmutable('2026-04-13'));
        $reservation->setCheckOut(new \DateTimeImmutable('2026-04-18'));
        $reservation->setStatus(ReservationStatus::CONFIRMED);
        $reservation->setGuestName('Test Host');
        $reservation->setPriceTotal('544.50');
        $reservation->setPriceCurrency('EUR');
        $reservation->setCommissionAmount('82.42');
        $reservation->setCommissionCurrency('EUR');
        $reservation->setVatReverseCharge(new VatReverseCharge(
            duzp: new \DateTimeImmutable('2026-04-30'),
            cnbRate: '24.36000000',
            cnbRateDate: new \DateTimeImmutable('2026-04-30'),
            baseCzk: '2007.75',
            amountCzk: '421.63',
        ));
        $this->em->persist($reservation);

        $invoice = new BookingMonthlyInvoice(
            invoiceNumber: '9999000001',
            issuedAt: new \DateTimeImmutable('2026-05-03'),
            periodFrom: new \DateTimeImmutable('2026-04-01'),
            periodTo: new \DateTimeImmutable('2026-04-30'),
            roomSales: '544.50',
            commission: '82.42',
            totalPayable: '82.42',
            pdfPath: '/tmp/fake.pdf',
        );
        $this->em->persist($invoice);

        $this->em->flush();

        $this->client->loginUser(static::getContainer()->get(UserRepository::class)->findOneBy(['email' => 'vat-test@example.com']));
    }

    /**
     * Doklad se řadí do období podle DUZP. Faktura vystavená v dubnu za pobyt
     * končící v květnu patří do květnového přiznání, ne do dubnového.
     */
    public function testOutputVatFollowsDuzpNotIssueDate(): void
    {
        static::getContainer()->get(SettingRepository::class)->set(TaxProfileConfig::KEY, 'vat_payer', 'test');
        $this->seedGuestInvoiceWithOutputVat();

        $this->client->request('GET', '/dph/2026-05');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('1 200,00', (string) $this->client->getResponse()->getContent());

        $this->client->request('GET', '/dph/2026-04');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('1 200,00', (string) $this->client->getResponse()->getContent());
    }

    public function testListShowsAprilMonth(): void
    {
        $this->client->request('GET', '/dph');

        self::assertResponseIsSuccessful();
        $body = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('2026-04', $body);
        self::assertStringContainsString('421,63', $body);
    }

    /** Storno zdarma OTA nefakturuje — zrušená rezervace do DPH nepatří. */
    public function testCancelledReservationIsLeftOutOfVat(): void
    {
        $cancelled = new Reservation(Channel::BOOKING, new \DateTimeImmutable('2026-10-28'));
        $cancelled->setCheckOut(new \DateTimeImmutable('2026-10-31'));
        $cancelled->setStatus(ReservationStatus::CANCELLED);
        $cancelled->setCommissionAmount('49.45');
        $cancelled->setCommissionCurrency('EUR');
        $cancelled->setVatReverseCharge(new VatReverseCharge(
            duzp: new \DateTimeImmutable('2026-10-31'),
            cnbRate: '24.36000000',
            cnbRateDate: new \DateTimeImmutable('2026-10-30'),
            baseCzk: '1204.60',
            amountCzk: '252.97',
        ));
        $this->em->persist($cancelled);
        $this->em->flush();

        $this->client->request('GET', '/dph');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('2026-10', (string) $this->client->getResponse()->getContent());

        $this->client->request('GET', '/dph/2026-10');
        self::assertResponseIsSuccessful();
        $body = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('252,97', $body);
        self::assertStringNotContainsString('Booking faktura zatím nepřišla', $body);
    }

    public function testDetailRendersAllPieces(): void
    {
        $this->client->request('GET', '/dph/2026-04');

        self::assertResponseIsSuccessful();
        $body = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('DPH za 2026-04', $body);
        self::assertStringContainsString('2 007,75', $body);
        self::assertStringContainsString('421,63', $body);
        self::assertStringContainsString('#9999000001', $body);
        self::assertStringContainsString('Podání + úhrada na FÚ', $body);
        // Lhůta podání: 25. května
        self::assertStringContainsString('25. 05. 2026', $body);
    }

    public function testPayerSeesLiabilityAndCsvExport(): void
    {
        static::getContainer()->get(SettingRepository::class)->set(TaxProfileConfig::KEY, 'vat_payer', 'test');
        $this->em->flush();

        $this->client->request('GET', '/dph');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Plátce DPH', (string) $this->client->getResponse()->getContent());

        $this->client->request('GET', '/dph/2026-04');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Daňová povinnost', (string) $this->client->getResponse()->getContent());

        $this->client->request('GET', '/dph/2026-04/podklad.csv');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('text/csv', (string) $this->client->getResponse()->headers->get('Content-Type'));
    }

    /** Faktura hostovi s výstupní DPH: vystavená 28. 4., pobyt končí 2. 5. */
    private function seedGuestInvoiceWithOutputVat(): void
    {
        $reservation = new Reservation(Channel::WEB, new \DateTimeImmutable('2026-04-27'));
        $reservation->setCheckOut(new \DateTimeImmutable('2026-05-02'));
        $reservation->setStatus(ReservationStatus::CONFIRMED);
        $reservation->setGuestName('Host Doplatek');
        $reservation->setPriceTotal('11200.00');
        $reservation->setPriceCurrency('CZK');
        $this->em->persist($reservation);

        $invoice = new Invoice(
            '2026099',
            2026,
            99,
            InvoiceType::FULL,
            $reservation,
            new \DateTimeImmutable('2026-04-28'),
            new \DateTimeImmutable('2026-04-30'),
        );
        $invoice->setDuzp(new \DateTimeImmutable('2026-05-02'));
        $invoice->setTotalAmount('11200.00');
        $invoice->setVatBaseTotal('10000.00');
        $invoice->setVatAmountTotal('1200.00');
        $this->em->persist($invoice);

        $this->em->flush();
    }

    public function testNonPayerSeesModuleNotUsedNotice(): void
    {
        static::getContainer()->get(SettingRepository::class)->set(TaxProfileConfig::KEY, 'non_payer', 'test');
        $this->em->flush();

        $this->client->request('GET', '/dph');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('modul DPH se nepoužívá', (string) $this->client->getResponse()->getContent());
    }

    public function testDetailShowsMissingReceiptCtaForAirbnbReservation(): void
    {
        $r = $this->seedAirbnbMayReservation();

        $crawler = $this->client->request('GET', '/dph/2026-05');

        self::assertResponseIsSuccessful();
        $body = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('chybí doklad', $body);

        $uploadLink = $crawler->filter(sprintf('a[href*="reservation=%d"]', $r->getId()));
        self::assertGreaterThan(0, $uploadLink->count(), 'Chybí odkaz "Nahrát" na předvyplněný upload.');
    }

    public function testUploadFormPrefillsFromReservation(): void
    {
        $r = $this->seedAirbnbMayReservation();

        $crawler = $this->client->request('GET', '/dph/2026-05/airbnb-statement?reservation=' . $r->getId());

        self::assertResponseIsSuccessful();
        self::assertSame(
            (string) $r->getId(),
            $crawler->filter('input[name="airbnb_statement_upload[reservationId]"]')->attr('value'),
        );
        self::assertSame(
            '102.00',
            $crawler->filter('input[name="airbnb_statement_upload[commissionCzk]"]')->attr('value'),
        );

        // Návod ke stažení PDF odkazuje rovnou na konkrétní rezervaci na Airbnb.
        $body = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Jak stáhnout PDF', $body);
        self::assertStringContainsString('hosting/stay/HMMNOP56QR', $body);
    }

    public function testUploadStoresPdfAndLinksReservation(): void
    {
        $r = $this->seedAirbnbMayReservation();

        $crawler = $this->client->request('GET', '/dph/2026-05/airbnb-statement?reservation=' . $r->getId());

        $pdf = tempnam(sys_get_temp_dir(), 'air') . '.pdf';
        file_put_contents($pdf, "%PDF-1.4\n%%EOF\n");
        $upload = new UploadedFile($pdf, 'airbnb.pdf', 'application/pdf', null, true);

        $form = $crawler->filter('form')->form();
        $values = $form->getPhpValues();
        $values['airbnb_statement_upload']['pdf'] = $upload;
        $this->client->request('POST', $form->getUri(), $values, ['airbnb_statement_upload' => ['pdf' => $upload]]);

        self::assertResponseRedirects('/dph/2026-05');

        $statement = $this->em->getRepository(\App\Entity\AirbnbStatement::class)
            ->findOneBy([], ['id' => 'DESC']);
        self::assertNotNull($statement);
        self::assertSame($r->getId(), $statement->getReservation()?->getId());
        self::assertSame('102.00', $statement->getCommissionCzk());
        self::assertFileExists($statement->getPdfPath());

        @unlink($pdf);
        @unlink($statement->getPdfPath());
    }

    private function seedAirbnbMayReservation(): Reservation
    {
        $r = new Reservation(Channel::AIRBNB, new \DateTimeImmutable('2026-05-28'));
        $r->setCheckOut(new \DateTimeImmutable('2026-05-30'));
        $r->setStatus(ReservationStatus::CONFIRMED);
        $r->setGuestName('Eva Marková');
        $r->setExternalId('HMMNOP56QR');
        $r->setCommissionAmount('102.00');
        $r->setCommissionCurrency('CZK');
        $r->setVatReverseCharge(new VatReverseCharge(baseCzk: '3400.00', amountCzk: '714.00'));
        $this->em->persist($r);
        $this->em->flush();

        return $r;
    }
}
