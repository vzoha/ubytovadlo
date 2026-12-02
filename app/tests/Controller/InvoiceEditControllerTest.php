<?php

/*
 * This file is part of Ubytovadlo.
 *
 * SPDX-License-Identifier: LicenseRef-FSL-1.1-ALv2
 * SPDX-FileCopyrightText: 2026 Vojtěch Žoha
 */

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Invoice;
use App\Entity\Reservation;
use App\Entity\ReservationNote;
use App\Entity\ReservationReceipt;
use App\Entity\User;
use App\Enum\Channel;
use App\Enum\InvoiceType;
use App\Enum\PaymentMethod;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Úprava vystavené faktury: datum platby před vystavením projde jen u platby
 * přes portál, kde host platí dřív, než doklad vznikne.
 */
final class InvoiceEditControllerTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $em = static::getContainer()->get('doctrine')->getManager();
        \assert($em instanceof EntityManagerInterface);
        $this->em = $em;

        $this->clear();
        $this->em->createQuery('DELETE FROM ' . User::class . ' u')->execute();
        $user = new User('invoice-edit-test@example.com');
        $user->setPassword('x');
        $this->em->persist($user);
        $this->em->flush();
        $this->client->loginUser($user);
    }

    /** Faktura drží rezervaci přes RESTRICT — po sobě uklízíme, ať ji smažou i ostatní testy. */
    protected function tearDown(): void
    {
        $this->clear();

        parent::tearDown();
    }

    private function clear(): void
    {
        $this->em->createQuery('DELETE FROM ' . Invoice::class . ' i')->execute();
        $this->em->createQuery('DELETE FROM ' . ReservationReceipt::class . ' r')->execute();
        $this->em->createQuery('DELETE FROM ' . ReservationNote::class . ' n')->execute();
        $this->em->createQuery('DELETE FROM ' . Reservation::class . ' r')->execute();
    }

    public function testPortalPaymentMayPrecedeIssue(): void
    {
        $invoice = $this->invoice(PaymentMethod::PREPAID_INTERMEDIARY);

        $this->submit($invoice, paidAt: '2026-09-20');

        self::assertResponseRedirects('/reservation/' . $invoice->getReservation()->getId());
        self::assertSame('2026-09-20', $this->reload($invoice)->getPaidAt()?->format('Y-m-d'));
    }

    public function testBankTransferCannotBePaidBeforeIssue(): void
    {
        $invoice = $this->invoice(PaymentMethod::BANK_TRANSFER);

        $this->submit($invoice, paidAt: '2026-09-20');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.alert-danger', 'Datum platby nemůže být před vystavením.');
        self::assertSame('2026-12-02', $this->reload($invoice)->getPaidAt()?->format('Y-m-d'));
    }

    private function submit(Invoice $invoice, string $paidAt): void
    {
        $crawler = $this->client->request('GET', '/invoice/' . $invoice->getId() . '/edit');
        self::assertResponseIsSuccessful();

        $form = $crawler->filter('form.card')->form();
        $form['paid_at'] = $paidAt;
        $this->client->submit($form);
    }

    private function reload(Invoice $invoice): Invoice
    {
        $this->em->clear();
        $fresh = $this->em->find(Invoice::class, $invoice->getId());
        \assert($fresh instanceof Invoice);

        return $fresh;
    }

    private function invoice(PaymentMethod $method): Invoice
    {
        $reservation = new Reservation(Channel::BOOKING, new \DateTimeImmutable('2026-09-17'));
        $reservation->setCheckOut(new \DateTimeImmutable('2026-09-20'));
        $reservation->setGuestName('Upravovaný Host');
        $this->em->persist($reservation);

        $issuedAt = new \DateTimeImmutable('2026-12-02');
        $invoice = new Invoice('2026098', 2026, 98, InvoiceType::FULL, $reservation, $issuedAt, $method->hasDueDate() ? $issuedAt->modify('+14 days') : null);
        $invoice->setTotalAmount('7950.24');
        $invoice->setPaymentMethod($method);
        $invoice->setDuzp(new \DateTimeImmutable('2026-09-20'));
        $invoice->setPaidAt($issuedAt);
        $this->em->persist($invoice);
        $this->em->flush();

        return $invoice;
    }
}
