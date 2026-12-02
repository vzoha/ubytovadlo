<?php

/*
 * This file is part of Ubytovadlo.
 *
 * SPDX-License-Identifier: LicenseRef-FSL-1.1-ALv2
 * SPDX-FileCopyrightText: 2026 Vojtěch Žoha
 */

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\RecreationFeeRemittance;
use App\Entity\Reservation;
use App\Entity\Setting;
use App\Entity\User;
use App\Enum\Channel;
use App\Enum\ReservationStatus;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class RecreationFeeControllerTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $em = static::getContainer()->get('doctrine')->getManager();
        \assert($em instanceof EntityManagerInterface);
        $this->em = $em;

        $this->em->createQuery('DELETE FROM ' . RecreationFeeRemittance::class . ' f')->execute();
        $this->em->createQuery('DELETE FROM ' . Reservation::class . ' r')->execute();
        $this->em->createQuery('DELETE FROM ' . Setting::class . ' s')->execute();
        $this->em->createQuery('DELETE FROM ' . User::class . ' u')->execute();

        $user = new User('fee-test@example.com');
        $user->setPassword('x');
        $this->em->persist($user);
        $this->em->flush();
        $this->client->loginUser($user);
    }

    public function testListsUnremittedStaysWithFee(): void
    {
        $this->stay('Pavla Krátká', '2026-03-20', '2026-03-22', adults: 2, children: 1);
        $this->stay('Zrušený Host', '2026-04-01', '2026-04-03', status: ReservationStatus::CANCELLED);

        $this->client->request('GET', '/ekonomika/poplatky?do=2026-12-31');

        self::assertResponseIsSuccessful();
        $body = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Pavla Krátká', $body);
        // 15 Kč × 2 dospělí × 2 noci, dítě je osvobozené
        self::assertStringContainsString('60 Kč', $body);
        self::assertStringNotContainsString('Zrušený Host', $body);
    }

    public function testUntilDateLimitsStays(): void
    {
        $this->stay('Pobyt Listopad', '2026-11-10', '2026-11-12');
        $this->stay('Pobyt Prosinec', '2026-12-28', '2027-01-02');

        $this->client->request('GET', '/ekonomika/poplatky?do=2026-11-30');

        $body = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Pobyt Listopad', $body);
        self::assertStringNotContainsString('Pobyt Prosinec', $body);
    }

    public function testRemitStoresAmountAndHidesStays(): void
    {
        $paid = $this->stay('Odvedený Host', '2026-05-01', '2026-05-04');
        $left = $this->stay('Nevybraný Host', '2026-06-01', '2026-06-02');

        $this->remit([$paid], '2026-11-28');

        self::assertResponseRedirects('/ekonomika/poplatky');
        $remittance = $this->em->getRepository(RecreationFeeRemittance::class)->findOneBy([]);
        self::assertNotNull($remittance);
        self::assertSame('90.00', $remittance->getAmountCzk());
        self::assertSame('2026-11-28', $remittance->getPaidOn()->format('Y-m-d'));
        self::assertSame([$paid->getId()], array_map(static fn (Reservation $r) => $r->getId(), $remittance->getReservations()));

        $this->client->request('GET', '/ekonomika/poplatky?do=2026-12-31');
        $body = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('Odvedený Host', $body);
        self::assertStringContainsString('Nevybraný Host', $body);
        self::assertNotNull($left->getId());
    }

    public function testStayIsRemittedOnlyOnce(): void
    {
        $stay = $this->stay('Host Jednou', '2026-05-01', '2026-05-03');

        $this->remit([$stay], '2026-11-28');
        $this->remit([$stay], '2026-11-29');

        self::assertCount(1, $this->em->getRepository(RecreationFeeRemittance::class)->findAll());
    }

    public function testRemitWithoutSelectionCreatesNothing(): void
    {
        $this->remit([], '2026-11-28');

        self::assertResponseRedirects('/ekonomika/poplatky');
        self::assertCount(0, $this->em->getRepository(RecreationFeeRemittance::class)->findAll());
    }

    public function testRemitRejectsInvalidToken(): void
    {
        $stay = $this->stay('Host Token', '2026-05-01', '2026-05-03');

        $this->client->request('POST', '/ekonomika/poplatky/odvod', ['ids' => [$stay->getId()], '_token' => 'spatne']);

        self::assertResponseStatusCodeSame(403);
    }

    public function testDeletingRemittanceReturnsStays(): void
    {
        $stay = $this->stay('Host Zpět', '2026-05-01', '2026-05-03');
        $this->remit([$stay], '2026-11-28');
        $remittance = $this->em->getRepository(RecreationFeeRemittance::class)->findOneBy([]);
        self::assertNotNull($remittance);

        $crawler = $this->client->request('GET', '/ekonomika/poplatky');
        $form = $crawler->filter(sprintf('form[action="/ekonomika/poplatky/odvod/%d/smazat"]', $remittance->getId()))->form();
        $this->client->submit($form);

        self::assertResponseRedirects('/ekonomika/poplatky');
        $this->client->request('GET', '/ekonomika/poplatky?do=2026-12-31');
        self::assertStringContainsString('Host Zpět', (string) $this->client->getResponse()->getContent());
    }

    public function testSelectionPdfAndCsvDownload(): void
    {
        $stay = $this->stay('Host Podklad', '2026-05-01', '2026-05-03');

        $this->client->request('POST', '/ekonomika/poplatky/podklad.pdf', ['ids' => [$stay->getId()]]);
        self::assertResponseIsSuccessful();
        self::assertSame('application/pdf', $this->client->getResponse()->headers->get('Content-Type'));
        self::assertStringStartsWith('%PDF', (string) $this->client->getResponse()->getContent());

        $this->client->request('POST', '/ekonomika/poplatky/podklad.csv', ['ids' => [$stay->getId()]]);
        self::assertResponseIsSuccessful();
        $csv = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Host Podklad', $csv);
        self::assertStringContainsString('Celkem;', $csv);
    }

    public function testRemittancePdfDownloads(): void
    {
        $stay = $this->stay('Host Archiv', '2026-05-01', '2026-05-03');
        $this->remit([$stay], '2026-11-28');
        $remittance = $this->em->getRepository(RecreationFeeRemittance::class)->findOneBy([]);
        self::assertNotNull($remittance);

        $this->client->request('GET', sprintf('/ekonomika/poplatky/odvod/%d/podklad.pdf', $remittance->getId()));

        self::assertResponseIsSuccessful();
        self::assertStringStartsWith('%PDF', (string) $this->client->getResponse()->getContent());
    }

    /** @param Reservation[] $stays */
    private function remit(array $stays, string $paidOn): void
    {
        $crawler = $this->client->request('GET', '/ekonomika/poplatky?do=2027-12-31');
        $token = $crawler->filter('input[name="_token"]')->attr('value');
        $this->client->request('POST', '/ekonomika/poplatky/odvod', [
            'ids' => array_map(static fn (Reservation $r) => $r->getId(), $stays),
            'paidOn' => $paidOn,
            '_token' => $token,
        ]);
    }

    private function stay(
        string $name,
        string $checkIn,
        string $checkOut,
        int $adults = 2,
        int $children = 0,
        ReservationStatus $status = ReservationStatus::CONFIRMED,
    ): Reservation {
        $r = new Reservation(Channel::WEB, new \DateTimeImmutable($checkIn));
        $r->setCheckOut(new \DateTimeImmutable($checkOut));
        $r->setStatus($status);
        $r->setGuestName($name);
        $r->setGuestsAdult($adults);
        $r->setGuestsChild($children);
        $this->em->persist($r);
        $this->em->flush();

        return $r;
    }
}
