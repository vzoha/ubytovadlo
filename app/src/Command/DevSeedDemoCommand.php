<?php

/*
 * This file is part of Ubytovadlo.
 *
 * SPDX-License-Identifier: LicenseRef-FSL-1.1-ALv2
 * SPDX-FileCopyrightText: 2026 Vojtěch Žoha
 */

declare(strict_types=1);

namespace App\Command;

use App\Booking\BookingHotelId;
use App\Cashflow\IncomeUpserter;
use App\Email\GuestInbox\MailAddress;
use App\Entity\Account;
use App\Entity\BalanceStatement;
use App\Entity\CheckinEvent;
use App\Entity\Customer;
use App\Entity\ElectricityTariff;
use App\Entity\Embeddable\Address;
use App\Entity\Embeddable\BillingIdentity;
use App\Entity\Embeddable\ElectricityUsage;
use App\Entity\Embeddable\GuestContact;
use App\Entity\Embeddable\VatReverseCharge;
use App\Entity\GuestDocument;
use App\Entity\GuestEmail;
use App\Entity\Invoice;
use App\Entity\LedgerEntry;
use App\Entity\Payment;
use App\Entity\QuickMessage;
use App\Entity\RecreationFeeRemittance;
use App\Entity\Reservation;
use App\Entity\Setting;
use App\Entity\TaskCompletion;
use App\Entity\User;
use App\Entity\VatPeriod;
use App\Enum\AccountType;
use App\Enum\Channel;
use App\Enum\CheckinStep;
use App\Enum\CleaningType;
use App\Enum\DocumentType;
use App\Enum\EmailDirection;
use App\Enum\ExpenseCategory;
use App\Enum\LedgerEntryType;
use App\Enum\MessageKind;
use App\Enum\PaymentSource;
use App\Enum\ReservationStatus;
use App\Enum\UserRole;
use App\Formatting\Money;
use App\GuestMail\GuestEmailMatcher;
use App\Invoice\InvoiceService;
use App\Mail\MessageLocales;
use App\Mcp\Tool\PropertyInfoTool;
use App\Profit\ReservationProfitCalculator;
use App\RecreationFee\RecreationFeeSheetBuilder;
use App\Repository\CleaningRepository;
use App\Task\TaskCatalog;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Naseeduje pestrá, prezentovatelná demo data (dev only).
 *
 * Cíl: každá stránka interního UI (dashboard, /rezervace, detail, /ekonomika,
 * /dph, fakturace) vypadá plně a reprezentativně pro screenshoty. Na rozdíl od
 * app:dev:import-fixtures (replay .eml přes dispatcher → jen needs_details)
 * staví kompletní rezervace napříč kanály a stavy a vystavuje reálné faktury
 * přes InvoiceService (skutečné PDF + QR + číselná řada).
 *
 * Časová kotva: pobyty jsou rozložené kolem "dneška" tak, aby vznikl mix
 * COMPLETED / IN_PROGRESS / CONFIRMED / NEEDS_DETAILS / CANCELLED.
 */
#[AsCommand(name: 'app:dev:seed-demo', description: 'Naseeduje pestrá demo data pro prezentaci/screenshoty (dev only).')]
class DevSeedDemoCommand extends Command
{
    /** Statický EUR kurz pro DPH/Booking základ — ať seed nezávisí na síti pro uložené hodnoty. */
    private const EUR_RATE = '24.80';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Connection $connection,
        private readonly InvoiceService $invoices,
        private readonly CleaningRepository $cleanings,
        private readonly TaskCatalog $catalog,
        private readonly IncomeUpserter $incomeUpserter,
        private readonly UserPasswordHasherInterface $hasher,
        private readonly GuestEmailMatcher $emailMatcher,
        private readonly string $appEnv,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('force', null, InputOption::VALUE_NONE, 'Spustit i mimo dev prostředí.')
            ->addOption('email', null, InputOption::VALUE_REQUIRED, 'E-mail demo uživatele.', 'admin@example.com')
            ->addOption('password', null, InputOption::VALUE_REQUIRED, 'Heslo demo uživatele.', 'heslo123');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if ($this->appEnv === 'prod' && !$input->getOption('force')) {
            $io->error('Odmítám běžet v prod prostředí bez --force. Tohle smaže data!');

            return Command::FAILURE;
        }

        $io->warning('Tohle SMAŽE všechna provozní data v této DB a nahradí je demo daty.');
        $this->wipe($io);

        $this->seedSupport($input, $io);
        $this->seedAccounts($io);
        $this->seedQuickMessages($io);
        $this->seedTasks($io);
        $reservations = $this->seedReservations($io);
        $this->seedCustomerNotes($io);
        $this->seedGuestEmails($io);
        $this->seedReservationIncomes($reservations, $io);
        $this->seedRecreationFeeRemittance($reservations, $io);
        $this->seedVatPeriods($io);

        $io->success(sprintf('Hotovo. Naseedováno %d rezervací + faktury, úklidy, elektřina, DPH, termíny.', count($reservations)));
        $io->writeln('Přihlášení: <info>' . $input->getOption('email') . '</info> / <info>' . $input->getOption('password') . '</info>');

        return Command::SUCCESS;
    }

    private function wipe(SymfonyStyle $io): void
    {
        $tables = [
            'reservation_receipt', 'balance_statement', 'ledger_entry', 'account',
            'invoice_line', 'invoice', 'cleaning', 'guest_document', 'airbnb_statement',
            'booking_monthly_invoice', 'vat_period', 'electricity_reading', 'electricity_tariff',
            'payment', 'email_log', 'guest_email', 'reservation', 'customer_distinct_pair', 'customer', 'app_user', 'setting', 'accommodation_profile',
            'quick_message', 'task_completion', 'recurring_task',
            'recreation_fee_remittance_reservation', 'recreation_fee_remittance',
        ];
        $this->connection->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($tables as $table) {
            try {
                $this->connection->executeStatement('TRUNCATE TABLE ' . $table);
            } catch (\Throwable) {
                // tabulka nemusí existovat ve všech verzích schématu — přeskoč
            }
        }
        $this->connection->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
        $io->writeln('  DB vyčištěna.');
    }

    private function seedSupport(InputInterface $input, SymfonyStyle $io): void
    {
        $user = new User($input->getOption('email'));
        $user->setPassword($this->hasher->hashPassword($user, $input->getOption('password')));
        $user->setRole(UserRole::ADMIN);
        $this->em->persist($user);

        $tariff = new ElectricityTariff(new \DateTimeImmutable('2025-01-01'), '6.80', '3.40');
        $tariff->setNote('Demo tarif (D57d).');
        $this->em->persist($tariff);

        $this->em->persist((new Setting('recreation_fee.per_adult_night', '15'))
            ->setNote('Rekreační poplatek obce — Kč / dospělý / noc.'));
        $this->em->persist((new Setting(BookingHotelId::SETTING_KEY, '1000001'))
            ->setNote('Booking.com: ID ubytování pro odkaz do extranetu.'));
        $this->em->persist((new Setting(PropertyInfoTool::SETTING_KEY, implode("\n", [
            'Ceník: mimo sezónu 2 000 Kč/noc (2 osoby), každá další osoba 300 Kč/noc. Léto (červenec–srpen) jen po týdnech sobota–sobota, 14 000 Kč/týden.',
            'Příjezd od 15:00, odjezd do 10:00. Klíče jsou ve schránce u vchodu, kód pošleme den před příjezdem.',
            'Parkování: zdarma na dvoře, 2 auta.',
            'Pes: vítaný, 200 Kč/noc, max. 1 pes.',
            'Okolí: koupání v rybníce 10 min pěšky, cyklostezka kolem domu.',
        ])))->setNote('Informace o ubytování pro AI asistenta.'));

        $this->em->flush();
        $io->writeln('  Uživatel, tarif a nastavení vytvořeny.');
    }

    /**
     * Demo termíny — jeden po lhůtě, jeden na spadnutí a jeden v pořádku, ať je
     * na přehledu vidět všechny tři stavy i historie provedení.
     */
    private function seedTasks(SymfonyStyle $io): void
    {
        $today = new \DateTimeImmutable('today');
        $specs = [
            ['chimney_sweep', '-20 days', '-1 year -20 days', 1400],
            ['fire_extinguisher_check', '+18 days', '-1 year +18 days', 700],
            ['electrical_installation', '+2 years', '-3 years', 3500],
            ['well_water_analysis', '+120 days', null, null],
        ];

        foreach ($specs as [$key, $due, $done, $cost]) {
            $entry = $this->catalog->find($key);
            if ($entry === null) {
                continue;
            }
            $task = $this->catalog->toTask($entry, $today->modify($due));
            $task->setVendor('Demo servis s.r.o.')->setVendorContact('servis@example.com');
            $this->em->persist($task);

            if ($done === null) {
                continue;
            }
            $completion = new TaskCompletion($task, $today->modify($done));
            $completion->setVendor('Demo servis s.r.o.')->setCostCzk($cost)->setNote('Bez závad.');
            $task->setLastDoneOn($completion->getDoneOn());
            $this->em->persist($completion);
        }

        $this->em->flush();
        $io->writeln('  Hlídané termíny vytvořeny.');
    }

    /**
     * Odvod rekreačního poplatku za pobyty s příjezdem do konce letošního
     * března — na stránce poplatku je vidět zapsaný odvod i pobyty k odvodu.
     *
     * @param Reservation[] $reservations
     */
    private function seedRecreationFeeRemittance(array $reservations, SymfonyStyle $io): void
    {
        $cutoff = new \DateTimeImmutable('last day of march this year');
        $remitted = array_values(array_filter(
            $reservations,
            static fn (Reservation $r): bool => $r->getCheckIn() <= $cutoff
                && !\in_array($r->getStatus(), [ReservationStatus::CANCELLED, ReservationStatus::NEEDS_DETAILS], true),
        ));
        if ($remitted === []) {
            return;
        }

        $fee = 0;
        foreach ($remitted as $r) {
            $fee += RecreationFeeSheetBuilder::stayFee(ReservationProfitCalculator::RECREATION_FEE_DEFAULT, $r, RecreationFeeSheetBuilder::nights($r));
        }
        $this->em->persist(new RecreationFeeRemittance($cutoff->modify('+10 days'), sprintf('%d.00', $fee), $remitted));
        $this->em->flush();
        $io->writeln(sprintf('  Odvod rekreačního poplatku za %d pobytů.', \count($remitted)));
    }

    /** Demo účty + pár neutrálních výdajů, převod a uzávěrka (žádné reálné PII). */
    private function seedAccounts(SymfonyStyle $io): void
    {
        $bank = new Account('Bankovní účet', AccountType::BANK, 42000, new \DateTimeImmutable('2026-01-01'));
        $cash = new Account('Hotovost', AccountType::CASH, 3000, new \DateTimeImmutable('2026-01-01'));
        $cash->setSortOrder(1);
        $this->em->persist($bank);
        $this->em->persist($cash);

        $expenses = [
            ['2026-02-10', 3000, ExpenseCategory::MAINTENANCE, 'Revize kotle'],
            ['2026-03-05', 1300, ExpenseCategory::EQUIPMENT, 'Vysavač'],
            ['2026-03-20', 965, ExpenseCategory::LAUNDRY, 'Nová prostěradla'],
            ['2026-04-14', 600, ExpenseCategory::MUNICIPAL, 'Poplatek obci'],
            ['2026-04-22', 60000, ExpenseCategory::LOAN_PAYMENT, 'Splátka hypotéky'],
        ];
        foreach ($expenses as [$date, $amount, $category, $note]) {
            $entry = new LedgerEntry(LedgerEntryType::EXPENSE, new \DateTimeImmutable($date), $amount, $bank);
            $entry->setCategory($category);
            $entry->setNote($note);
            $this->em->persist($entry);
        }

        $transfer = new LedgerEntry(LedgerEntryType::TRANSFER, new \DateTimeImmutable('2026-04-30'), 2000, $cash);
        $transfer->setCounterAccount($bank);
        $transfer->setNote('Vklad hotovosti na účet');
        $this->em->persist($transfer);

        $statement = new BalanceStatement($bank, new \DateTimeImmutable('2026-05-01'), 55000);
        $statement->setNote('Kontrola stavu účtu');
        $this->em->persist($statement);

        $this->em->flush();
        $io->writeln('  Účty, výdaje, převod a uzávěrka vytvořeny.');
    }

    /** Zákazníky zakládá párování samo; demo jen doplní poznámku vracejícímu se hostovi. */
    private function seedCustomerNotes(SymfonyStyle $io): void
    {
        $customer = $this->em->getRepository(Customer::class)->findOneBy(['email' => 'jan.novak@email.cz']);
        $customer?->setNote('Jezdí s dětmi, ocení postýlku a místo na kočárek.');
        $this->em->flush();
        $io->writeln('  Poznámka k vracejícímu se hostovi vytvořena.');
    }

    /** Korespondence ze schránky hostů: vlákno vracejícího se hosta a nezodpovězený dotaz nového. */
    private function seedGuestEmails(SymfonyStyle $io): void
    {
        $jan = new MailAddress('Jan Novák', 'jan.novak@email.cz');
        $question = new GuestEmail(
            EmailDirection::INBOUND,
            'demo-1@email.cz',
            $jan,
            'Parkování a postýlka',
            new \DateTimeImmutable('-3 days 09:12'),
            "Dobrý den,\n\nmůžeme zaparkovat dvě auta u domu? A je k dispozici dětská postýlka?\n\nDěkuji, Jan Novák"
        );
        $reply = new GuestEmail(
            EmailDirection::OUTBOUND,
            'demo-2@example.com',
            $jan,
            'Re: Parkování a postýlka',
            new \DateTimeImmutable('-3 days 14:40'),
            "Dobrý den,\n\ndvě auta se u domu vejdou a postýlku vám připravíme.\n\nS pozdravem",
            ['demo-1@email.cz']
        );
        $question->markAnswered();
        // Poděkování, na které se neodpovídá — v detailu hosta jde označit tlačítkem Vyřízeno.
        $thanks = new GuestEmail(
            EmailDirection::INBOUND,
            'demo-4@email.cz',
            $jan,
            'Re: Parkování a postýlka',
            new \DateTimeImmutable('-2 days 08:30'),
            "Děkujeme, to je skvělé.\n\nJan Novák",
            ['demo-1@email.cz', 'demo-2@example.com']
        );
        $inquiry = new GuestEmail(
            EmailDirection::INBOUND,
            'demo-3@example.com',
            new MailAddress('Eva Malá', 'eva.mala@example.com'),
            'Volno o prodlouženém víkendu?',
            new \DateTimeImmutable('-1 day 20:05'),
            "Dobrý den,\n\nmáte volno od pátku do pondělí na začátku příštího měsíce? Byli bychom dva dospělí a pes.\n\nEva Malá"
        );

        foreach ([$question, $reply, $thanks, $inquiry] as $email) {
            $this->em->persist($email);
            $this->emailMatcher->match($email);
            $this->em->flush();
        }
        $io->writeln('  Korespondence s hosty vytvořena.');
    }

    /** Demo rychlé zprávy pro SMS/WhatsApp (neutrální texty s proměnnými); dvě zastupují automatickou zprávu. */
    private function seedQuickMessages(SymfonyStyle $io): void
    {
        $messages = [
            ['Uvítání', 'Dobrý den {{ guest_first_name_vocative }}, těšíme se na vás {{ check_in }}. Kdybyste cokoli potřebovali, stačí napsat.', null],
            ['Online check-in', 'Dobrý den {{ guest_first_name_vocative }}, před příjezdem prosím vyplňte online check-in: {{ checkin_url }}', null],
            ['Před odjezdem', 'Dobrý den {{ guest_first_name_vocative }}, odjezd máte {{ check_out }} do {{ check_out_time }}. Klíče prosím nechte na stole.', MessageKind::PRE_DEPARTURE],
            ['Poděkování', 'Dobrý den {{ guest_first_name_vocative }}, děkujeme za návštěvu a budeme se těšit příště. Budeme rádi za vaši recenzi.', MessageKind::POST_STAY],
        ];
        foreach ($messages as $i => [$label, $body, $kind]) {
            $message = new QuickMessage($label, $body);
            $message->setSortOrder($i);
            $message->setKind($kind);
            $this->em->persist($message);
        }
        $this->em->flush();
        $io->writeln('  Rychlé zprávy vytvořeny.');
    }

    /**
     * Naplní reálně přijaté platby per rezervace (ReservationReceipt) — po vystavení
     * faktur a zaznamenání plateb/výplat, ať dashboard účtů ukazuje příjmy.
     *
     * @param Reservation[] $reservations
     */
    private function seedReservationIncomes(array $reservations, SymfonyStyle $io): void
    {
        foreach ($reservations as $reservation) {
            $this->incomeUpserter->recompute($reservation);
        }
        $io->writeln('  Přijaté platby rezervací dopočítány.');
    }

    /**
     * @return Reservation[]
     */
    private function seedReservations(SymfonyStyle $io): array
    {
        $specs = $this->specs();
        $created = [];
        foreach ($specs as $spec) {
            $created[] = $this->buildReservation($spec);
        }
        $this->em->flush(); // přiřadí ID (IDENTITY) — potřebné pro OneToOne úklid i faktury

        foreach ($created as $i => $reservation) {
            $this->maybeAddCleaning($reservation, $specs[$i]);
            $this->maybeAddGuestDocuments($reservation, $specs[$i]);
            if ($specs[$i]['checkinProgress'] ?? false) {
                $this->addCheckinProgress($reservation);
            }
        }
        $this->em->flush();

        // Faktury přes InvoiceService (persistuje a renderuje PDF sám).
        foreach ($created as $i => $reservation) {
            $this->issueInvoices($reservation, $specs[$i]);
        }

        // Ruční platby hosta (hotovost/převod bez faktury).
        foreach ($created as $i => $reservation) {
            if (isset($specs[$i]['manualPayment'])) {
                $this->incomeUpserter->recordManualPayment($reservation, (string) $specs[$i]['manualPayment'], $reservation->getCheckIn()->modify('-7 days'));
            }
        }

        $io->writeln(sprintf('  %d rezervací + faktury vystaveny.', count($created)));

        return $created;
    }

    /** @param array<string, mixed> $s */
    private function buildReservation(array $s): Reservation
    {
        $checkIn = new \DateTimeImmutable($s['in']);
        $r = new Reservation($s['channel'], $checkIn);
        if (isset($s['out'])) {
            $r->setCheckOut(new \DateTimeImmutable($s['out']));
        }
        $r->setStatus($this->resolveStatus($s));
        if (isset($s['billing'])) {
            $r->setBillingMode($s['billing']);
        }
        $r->setCheckInTime(new \DateTimeImmutable('15:00'));
        $r->setCheckOutTime(new \DateTimeImmutable('10:00'));
        $r->setBookedAt($checkIn->modify('-' . ($s['leadDays'] ?? 40) . ' days'));
        $r->setAcquisitionSource($s['acq'] ?? null);

        if (isset($s['gateway'])) {
            $r->setMotopressPaymentGateway($s['gateway']);
            $r->setMotopressExternalId('mphb-' . $s['ext']);
        } elseif (isset($s['ext'])) {
            $r->setExternalId($s['ext']);
        }
        if (isset($s['icalUid'])) {
            $r->setIcalUid($s['icalUid']);
        }

        // Údaje hosta (NEEDS_DETAILS je úmyslně nemá).
        if (!($s['needsDetails'] ?? false)) {
            $r->setGuestName($s['name']);
            $r->setGuestContact(new GuestContact($s['email'] ?? null, $s['phone'] ?? null));
            $r->setGuestAddress(new Address($s['street'] ?? null, $s['city'] ?? null, $s['zip'] ?? null, $s['country'] ?? 'CZ'));
            $r->setGuestBilling(new BillingIdentity($s['company'] ?? null, $s['ico'] ?? null, $s['dic'] ?? null));
            $r->setGuestRegion($s['region'] ?? null);
            $r->setGuestsAdult($s['adults'] ?? 2);
            $r->setGuestsChild($s['children'] ?? 0);
            $r->setGuestsInfant($s['infants'] ?? 0);
            $r->setPriceTotal($s['price']);
            $r->setPriceCurrency($s['currency'] ?? 'CZK');
        }

        $this->applyStayDetails($r, $s, $checkIn);
        $this->applyOtaCommissionAndVat($r, $s);
        $this->em->persist($r);

        return $r;
    }

    /**
     * Doprovodné údaje pobytu: jazyk zvolený hostem v check-inu, pes, postýlka
     * a odečty elektřiny.
     *
     * @param array<string, mixed> $s
     */
    private function applyStayDetails(Reservation $r, array $s, \DateTimeImmutable $checkIn): void
    {
        if (isset($s['checkinLocale'])) {
            $r->chooseGuestLocale(
                MessageLocales::fromInterfaceLocale($s['checkinLocale']),
                $checkIn->modify('-7 days'),
            );
        }

        $r->setHasPet($s['pet'] ?? false);
        if ($s['pet'] ?? false) {
            $r->setPetsNote('Malý pes, hlídaný.');
        }
        $r->setNeedsBabyCot($s['cot'] ?? false);

        if (isset($s['vtKwh'])) {
            $r->setElectricity(ElectricityUsage::measured($s['vtKwh'], $s['ntKwh']));
        }
    }

    /** @param array<string, mixed> $s */
    private function resolveStatus(array $s): ReservationStatus
    {
        if (isset($s['status'])) {
            return $s['status'];
        }
        if ($s['needsDetails'] ?? false) {
            return ReservationStatus::NEEDS_DETAILS;
        }
        $today = new \DateTimeImmutable('today');
        $in = new \DateTimeImmutable($s['in']);
        $out = isset($s['out']) ? new \DateTimeImmutable($s['out']) : $in;
        if ($out < $today) {
            return ReservationStatus::COMPLETED;
        }
        if ($in <= $today && $out >= $today) {
            return ReservationStatus::IN_PROGRESS;
        }

        return ReservationStatus::CONFIRMED;
    }

    /** @param array<string, mixed> $s */
    private function applyOtaCommissionAndVat(Reservation $r, array $s): void
    {
        if (($s['needsDetails'] ?? false) || !$r->getChannel()->isOta()) {
            return;
        }
        $duzp = new \DateTimeImmutable($s['in']);

        if ($r->getChannel() === Channel::BOOKING) {
            // Provize ~15 % z ceny v EUR; základ DPH = provize × kurz ČNB.
            $commissionEur = $this->money((float) $s['price'] * 0.15);
            $r->setCommissionAmount($commissionEur);
            $r->setCommissionCurrency('EUR');
            $baseCzk = $this->money((float) $commissionEur * (float) self::EUR_RATE);
            $r->setVatReverseCharge(new VatReverseCharge(
                duzp: $duzp,
                cnbRate: self::EUR_RATE,
                cnbRateDate: $duzp,
                baseCzk: $baseCzk,
                amountCzk: $this->money((float) $baseCzk * 0.21),
            ));

            return;
        }

        // Airbnb: provize ~3 % v CZK; základ DPH = provize.
        $commissionCzk = $this->money((float) $s['price'] * 0.03);
        $r->setCommissionAmount($commissionCzk);
        $r->setCommissionCurrency('CZK');
        $r->setNetPayout($this->money((float) $s['price'] - (float) $commissionCzk));
        $r->setVatReverseCharge(new VatReverseCharge(
            duzp: $duzp,
            baseCzk: $commissionCzk,
            amountCzk: $this->money((float) $commissionCzk * 0.21),
        ));

        // Reálná výplata u uskutečněných pobytů (→ faktura se vystaví rovnou jako uhrazená).
        if ($r->getStatus() === ReservationStatus::COMPLETED && isset($s['out'])) {
            $r->setPayoutAmount($r->getNetPayout());
            $r->setPayoutSentAt((new \DateTimeImmutable($s['out']))->modify('+2 days'));
            $r->setPayoutReference('AIRMD' . $s['ext']);
        }
    }

    /** @param array<string, mixed> $s */
    private function maybeAddCleaning(Reservation $r, array $s): void
    {
        // Úklid (OWNER) zakládá ke každé rezervaci automaticky ReservationCleaningListener.
        // My jen upravíme ten existující na konkrétní typ/cenu z demo specu.
        if (!isset($s['clean'])) {
            return;
        }
        $cleaning = $this->cleanings->findForReservation($r);
        if ($cleaning === null) {
            return;
        }
        [$type, $cost, $payout] = $s['clean'];
        $cleaning->setType($type)->setCostCzk($cost)->setPayoutCzk($payout);
        // Uskutečněné úklidy jsou vyplacené; budoucí (plán) zatím ne.
        if ($r->getStatus() === ReservationStatus::COMPLETED && $payout > 0) {
            $cleaning->setPaidAt((new \DateTimeImmutable($s['out']))->modify('+1 day'));
        }
    }

    /** @param array<string, mixed> $s */
    private function maybeAddGuestDocuments(Reservation $r, array $s): void
    {
        if (empty($s['docs'])) {
            return;
        }
        // Token musí být 64 hex znaků a unikátní — poskládáme ho z celého ext
        // (samé číslice), ne z jednoho znaku, jinak by se dvě rezervace srazily.
        $r->setCheckinToken(substr(str_repeat((string) ($s['ext'] ?? 'a'), 64), 0, 64));
        foreach ($s['docs'] as $doc) {
            $isCzech = $doc[3] === 'CZ';
            $gd = new GuestDocument($r, $doc[0], $doc[1], new \DateTimeImmutable($doc[2]));
            $gd->setIsCzechCitizen($isCzech);
            $gd->setDocumentType($isCzech ? DocumentType::ID_CARD : DocumentType::PASSPORT);
            $gd->setDocumentNumber($doc[4] ?? null);
            $gd->setResidenceAddress($doc[5] ?? null);
            if (!$isCzech) {
                $gd->setNationalityCode($doc[3]);
            }
            // Doklady z check-inu jsou potvrzené hostem → jdou do evidenční knihy i Ubyportu.
            $gd->confirm();
            $this->em->persist($gd);
        }
    }

    /**
     * Průběh online check-inu den před příjezdem: první host předvyplněný živou
     * kamerou, druhý ručně po jedné chybě ve formuláři.
     */
    private function addCheckinProgress(Reservation $r): void
    {
        $day = $r->getCheckIn()->modify('-1 day')->format('Y-m-d');
        $steps = [
            ['19:12', CheckinStep::VISIT, ['device' => 'mobile']],
            ['19:13', CheckinStep::HOST_FORM, ['new' => true]],
            ['19:14', CheckinStep::DOCUMENT_READ, ['source' => 'live', 'ok' => false, 'confidence' => null]],
            ['19:14', CheckinStep::DOCUMENT_READ, ['source' => 'live', 'ok' => true, 'confidence' => 0.62]],
            ['19:15', CheckinStep::DOCUMENT_READ, ['source' => 'live', 'ok' => true, 'confidence' => 1.0]],
            ['19:17', CheckinStep::HOST_SAVED, ['new' => true, 'prefill' => 'live']],
            ['19:18', CheckinStep::HOST_FORM, ['new' => true]],
            ['19:22', CheckinStep::HOST_INVALID, ['fields' => ['documentNumber']]],
            ['19:23', CheckinStep::HOST_SAVED, ['new' => true, 'prefill' => null]],
        ];
        foreach ($steps as [$time, $step, $details]) {
            $this->em->persist(new CheckinEvent($r, $step, $details, new \DateTimeImmutable($day . ' ' . $time)));
        }
        $r->markCheckinCompleted(new \DateTimeImmutable($day . ' 19:24'));
    }

    /** @param array<string, mixed> $s */
    private function issueInvoices(Reservation $r, array $s): void
    {
        $mode = $s['inv'] ?? 'none';
        if ($mode === 'none') {
            return;
        }
        $issuedAt = $this->invoiceIssueDate($s);

        try {
            switch ($mode) {
                case 'deposit_final':
                    $deposit = $this->invoices->issueDeposit($r, $r->getBookedAt());
                    $paidAt = $r->getBookedAt()->modify('+3 days');
                    $this->invoices->markPaid($deposit, $paidAt);
                    $this->recordDepositPayment($r, $deposit, $s, $paidAt);
                    $final = $this->invoices->issueFinal($r, $deposit, $issuedAt);
                    if ($s['paid'] ?? true) {
                        $this->invoices->markPaid($final, $issuedAt->modify('+1 day'));
                    }
                    break;

                case 'deposit_only':
                    $deposit = $this->invoices->issueDeposit($r, $r->getBookedAt());
                    $paidAt = $r->getBookedAt()->modify('+3 days');
                    $this->invoices->markPaid($deposit, $paidAt);
                    $this->recordDepositPayment($r, $deposit, $s, $paidAt);
                    break;

                case 'full':
                    $invoice = $this->invoices->issueFull($r, $issuedAt);
                    // Faktura z portálu vzniká rovnou uhrazená — host zaplatil předem.
                    if (($s['paid'] ?? true) && $invoice->getPaidAt() === null) {
                        $this->invoices->markPaid($invoice, $issuedAt->modify('+2 days'));
                    }
                    break;
            }
        } catch (\Throwable $e) {
            // Faktura nesmí shodit celý seed (např. ČNB dočasně nedostupné u EUR).
            // Rezervace zůstane bez faktury — UI to korektně zobrazí jako "k vystavení".
        }
    }

    /**
     * Zaeviduje příchozí platbu zálohy (jako by dorazila notifikace ČS) a naváže ji
     * na zálohovou fakturu — demo nové funkce párování plateb na neutrálních datech.
     *
     * @param array<string, mixed> $s
     */
    private function recordDepositPayment(Reservation $r, Invoice $deposit, array $s, \DateTimeImmutable $receivedAt): void
    {
        $ext = (string) ($s['ext'] ?? '');
        $payment = new Payment(
            PaymentSource::CS_EMAIL,
            $deposit->getTotalAmount(),
            $deposit->getCurrency(),
            $receivedAt,
            sprintf('<demo-payment-%s@csas.cz>', $ext),
        );
        $payment->setVariableSymbol($ext);
        $payment->setConstantSymbol('0');
        $payment->setCounterpartyAccount('987654321/0100');
        $payment->setReservation($r);
        $payment->setInvoice($deposit);
        $this->em->persist($payment);
    }

    /** @param array<string, mixed> $s */
    private function invoiceIssueDate(array $s): \DateTimeImmutable
    {
        $today = new \DateTimeImmutable('today');
        $in = new \DateTimeImmutable($s['in']);

        return $in < $today ? $in : $today;
    }

    private function seedVatPeriods(SymfonyStyle $io): void
    {
        /** @var array<string, array{base: string, vat: string}> $byMonth */
        $byMonth = [];
        $reservations = $this->em->getRepository(Reservation::class)->findAll();
        foreach ($reservations as $r) {
            if ($r->getVatReverseCharge()->getDuzp() === null || $r->getVatReverseCharge()->getAmountCzk() === null) {
                continue;
            }
            $key = $r->getVatReverseCharge()->getDuzp()->format('Y-m');
            // Budoucí DUZP (potvrzené nadcházející OTA) do DPH ještě nepatří — služba nebyla přijata.
            if ($key > (new \DateTimeImmutable('today'))->format('Y-m')) {
                continue;
            }
            $byMonth[$key] ??= ['base' => '0.00', 'vat' => '0.00'];
            $byMonth[$key]['base'] = bcadd($byMonth[$key]['base'], $r->getVatReverseCharge()->getBaseCzk() ?? '0.00', 2);
            $byMonth[$key]['vat'] = bcadd($byMonth[$key]['vat'], $r->getVatReverseCharge()->getAmountCzk(), 2);
        }

        $currentMonth = (new \DateTimeImmutable('today'))->format('Y-m');
        foreach ($byMonth as $ym => $sums) {
            [$year, $month] = array_map('intval', explode('-', $ym));
            $period = new VatPeriod($year, $month);
            $period->setSumBaseCzk($sums['base']);
            $period->setSumVatCzk($sums['vat']);
            // Starší měsíce už podané; aktuální a předchozí necháme pending (čekají na doklady).
            if ($ym < $currentMonth && $ym < (new \DateTimeImmutable('today'))->modify('-1 month')->format('Y-m')) {
                $period->setFiledAt((new \DateTimeImmutable($ym . '-20'))->modify('+1 month'));
                $period->setPaidAt((new \DateTimeImmutable($ym . '-25'))->modify('+1 month'));
                $period->setPaidAmountCzk($sums['vat']);
            }
            $this->em->persist($period);
        }
        $this->em->flush();
        $io->writeln(sprintf('  %d DPH období agregováno.', count($byMonth)));
    }

    private function money(float $value): string
    {
        return Money::normalize($value);
    }

    /**
     * Definice demo rezervací. Stav se odvodí z dat vůči dnešku (pokud není 'status').
     * Historie má pevná data kvůli DPH a ekonomice po měsících; nadcházející pobyty
     * jsou relativní k dnešku (`today +N days`), ať kalendář i přehled ukazují provoz
     * bez ohledu na to, kdy se demo seeduje.
     *
     * @return array<int, array<string, mixed>>
     */
    private function specs(): array
    {
        return [
            // ── Uskutečněné pobyty (COMPLETED) ───────────────────────────────
            [
                'channel' => Channel::WEB, 'billing' => \App\Enum\BillingMode::STANDARD_WITH_DEPOSIT, 'gateway' => 'bank',
                'ext' => '101', 'in' => '2026-01-09', 'out' => '2026-01-12', 'name' => 'Jan Novák',
                'email' => 'jan.novak@email.cz', 'phone' => '+420 603 111 222', 'street' => 'Lipová 14',
                'city' => 'Tábor', 'zip' => '39001', 'adults' => 2, 'children' => 1, 'price' => '4500.00',
                'acq' => 'Google', 'vtKwh' => 32, 'ntKwh' => 20, 'clean' => [CleaningType::CLEANER, 700, 700],
                'inv' => 'deposit_final',
                'docs' => [
                    ['Jan', 'Novák', '1984-05-04', 'CZ', '123456789', 'Lipová 14, Tábor'],
                    ['Petra', 'Nováková', '1986-09-21', 'CZ', '987654321', 'Lipová 14, Tábor'],
                ],
            ],
            [
                'channel' => Channel::AIRBNB, 'billing' => \App\Enum\BillingMode::AIRBNB,
                'ext' => 'HMAB102CDE', 'in' => '2026-01-23', 'out' => '2026-01-26', 'name' => 'Markéta Dvořáková',
                'region' => 'Praha', 'adults' => 2, 'price' => '4200.00', 'acq' => 'Airbnb',
                'vtKwh' => 30, 'ntKwh' => 19, 'clean' => [CleaningType::OWNER, 700, 0], 'inv' => 'full',
            ],
            [
                'channel' => Channel::BOOKING, 'billing' => \App\Enum\BillingMode::BOOKING_COM,
                'ext' => '7000000201', 'in' => '2026-02-06', 'out' => '2026-02-09', 'name' => 'Klaus Müller',
                'email' => 'kmuller.700201@guest.booking.com',
                'street' => 'Hauptstraße 5', 'city' => 'Passau', 'zip' => '94032', 'country' => 'DE',
                'adults' => 2, 'price' => '210.00', 'currency' => 'EUR', 'acq' => 'Booking.com',
                'checkinLocale' => 'de',
                'vtKwh' => 28, 'ntKwh' => 18, 'clean' => [CleaningType::CLEANER_LAUNDRY, 800, 800], 'inv' => 'full',
            ],
            [
                // FKSP: rezervuje zaměstnanec pod svým jménem a e-mailem, firma je jen ve fakturačních údajích.
                'channel' => Channel::WEB, 'billing' => \App\Enum\BillingMode::FKSP, 'gateway' => 'cash',
                'ext' => '103', 'in' => '2026-02-13', 'out' => '2026-02-15', 'name' => 'Lukáš Procházka',
                'company' => 'Československá obchodní banka, a.s.', 'ico' => '00001350', 'dic' => 'CZ00001350',
                'email' => 'lukas.prochazka@email.cz', 'street' => 'Radlická 333/150', 'city' => 'Praha', 'zip' => '15057',
                'adults' => 4, 'price' => '3600.00', 'acq' => 'doporučení', 'vtKwh' => 22, 'ntKwh' => 14,
                'clean' => [CleaningType::CLEANER, 700, 700], 'inv' => 'full',
            ],
            [
                'channel' => Channel::WEB, 'billing' => \App\Enum\BillingMode::ADMIN_BOOKING, 'gateway' => 'manual',
                'ext' => '104', 'in' => '2026-02-27', 'out' => '2026-03-01', 'name' => 'Petr Zahradník',
                'email' => 'petr.z@email.cz', 'street' => 'Nádražní 8', 'city' => 'České Budějovice', 'zip' => '37001',
                'adults' => 2, 'children' => 2, 'price' => '0.00', 'acq' => 'rodina', 'vtKwh' => 26, 'ntKwh' => 16,
                'clean' => [CleaningType::OWNER, 700, 0], 'inv' => 'none',
            ],
            [
                'channel' => Channel::DIRECT, 'billing' => \App\Enum\BillingMode::ADMIN_BOOKING,
                'in' => '2026-03-02', 'out' => '2026-03-05', 'name' => 'Marie Dvořáková',
                'email' => 'marie.dvorakova@email.cz', 'phone' => '+420 604 111 222',
                'street' => 'Lipová 5', 'city' => 'Tábor', 'zip' => '39001',
                'adults' => 2, 'children' => 1, 'price' => '5400.00', 'acq' => 'doporučení',
                'vtKwh' => 24, 'ntKwh' => 15, 'clean' => [CleaningType::CLEANER, 700, 700],
                // Přímý host poslal zálohu bez faktury → zaznamenaná ruční platba (částečně uhrazeno).
                'inv' => 'none', 'manualPayment' => '3000.00',
            ],
            [
                'channel' => Channel::AIRBNB, 'billing' => \App\Enum\BillingMode::AIRBNB,
                'ext' => 'HMAB105CDE', 'in' => '2026-03-06', 'out' => '2026-03-09', 'name' => 'Lucie Horáková',
                'region' => 'Brno', 'adults' => 2, 'children' => 1, 'price' => '4500.00', 'acq' => 'Airbnb',
                'vtKwh' => 31, 'ntKwh' => 20, 'clean' => [CleaningType::CLEANER, 700, 700], 'inv' => 'full',
            ],
            [
                // Blok z iCal feedu eChalupy — obsazenost s UID, hosta doplnila majitelka.
                'channel' => Channel::ECHALUPY, 'icalUid' => 'echalupy-demo-3001@echalupy.cz',
                'in' => '2026-03-27', 'out' => '2026-03-30', 'name' => 'Petra Svobodová',
                'email' => 'petra.svobodova@email.cz', 'phone' => '+420 606 222 333',
                'street' => 'Zahradní 9', 'city' => 'Jindřichův Hradec', 'zip' => '37701',
                'adults' => 2, 'children' => 2, 'price' => '5200.00', 'acq' => 'eChalupy',
                'vtKwh' => 27, 'ntKwh' => 17, 'clean' => [CleaningType::CLEANER, 700, 700], 'inv' => 'none',
            ],
            [
                'channel' => Channel::BOOKING, 'billing' => \App\Enum\BillingMode::BOOKING_COM,
                'ext' => '7000000202', 'in' => '2026-03-20', 'out' => '2026-03-23', 'name' => 'Anke de Vries',
                'email' => 'advries.700202@guest.booking.com',
                'street' => 'Keizersgracht 12', 'city' => 'Amsterdam', 'zip' => '1015', 'country' => 'NL',
                'adults' => 2, 'price' => '225.00', 'currency' => 'EUR', 'acq' => 'Booking.com',
                'vtKwh' => 29, 'ntKwh' => 19, 'clean' => [CleaningType::CLEANER_LAUNDRY, 800, 800], 'inv' => 'full',
            ],
            [
                'channel' => Channel::BOOKING, 'billing' => \App\Enum\BillingMode::BOOKING_COM, 'status' => ReservationStatus::CANCELLED,
                'ext' => '7000000203', 'in' => '2026-03-13', 'out' => '2026-03-15', 'name' => 'Tomáš Marek',
                'country' => 'CZ', 'adults' => 2, 'price' => '150.00', 'currency' => 'EUR', 'acq' => 'Booking.com',
                'inv' => 'none',
            ],
            [
                'channel' => Channel::WEB, 'billing' => \App\Enum\BillingMode::STANDARD_WITH_DEPOSIT, 'gateway' => 'bank',
                'ext' => '106', 'in' => '2026-04-02', 'out' => '2026-04-06', 'name' => 'Eva Pospíšilová',
                'email' => 'eva.p@email.cz', 'phone' => '+420 777 333 444', 'street' => 'Sadová 22',
                'city' => 'Písek', 'zip' => '39701', 'adults' => 2, 'children' => 2, 'price' => '6400.00',
                'acq' => 'návrat', 'vtKwh' => 40, 'ntKwh' => 25, 'clean' => [CleaningType::CLEANER, 700, 700],
                'inv' => 'deposit_final',
            ],
            [
                'channel' => Channel::AIRBNB, 'billing' => \App\Enum\BillingMode::AIRBNB,
                'ext' => 'HMAB107CDE', 'in' => '2026-04-10', 'out' => '2026-04-12', 'name' => 'Jakub Černý',
                'region' => 'Plzeň', 'adults' => 2, 'price' => '3000.00', 'acq' => 'Airbnb', 'pet' => true,
                'vtKwh' => 20, 'ntKwh' => 13, 'clean' => [CleaningType::EXTERNAL, 800, 800], 'inv' => 'full',
            ],
            [
                'channel' => Channel::BOOKING, 'billing' => \App\Enum\BillingMode::BOOKING_COM,
                'ext' => '7000000204', 'in' => '2026-04-24', 'out' => '2026-04-27', 'name' => 'Mária Kováčová',
                'street' => 'Hlavná 3', 'city' => 'Košice', 'zip' => '04001', 'country' => 'SK',
                'adults' => 3, 'price' => '240.00', 'currency' => 'EUR', 'acq' => 'Booking.com',
                'vtKwh' => 33, 'ntKwh' => 21, 'clean' => [CleaningType::CLEANER, 700, 700], 'inv' => 'full',
            ],
            [
                'channel' => Channel::WEB, 'billing' => \App\Enum\BillingMode::STANDARD_WITH_DEPOSIT, 'gateway' => 'bank',
                'ext' => '108', 'in' => '2026-05-01', 'out' => '2026-05-04', 'name' => 'Martin Kučera',
                'email' => 'martin.kucera@email.cz', 'phone' => '+420 605 222 333', 'street' => 'Polní 7',
                'city' => 'Jindřichův Hradec', 'zip' => '37701', 'adults' => 2, 'price' => '4800.00',
                'acq' => 'Google', 'vtKwh' => 30, 'ntKwh' => 19, 'clean' => [CleaningType::CLEANER, 700, 700],
                'inv' => 'deposit_final',
            ],
            [
                'channel' => Channel::AIRBNB, 'billing' => \App\Enum\BillingMode::AIRBNB,
                'ext' => 'HMAB109CDE', 'in' => '2026-05-08', 'out' => '2026-05-11', 'name' => 'Veronika Marková',
                'region' => 'Olomouc', 'adults' => 2, 'children' => 1, 'price' => '4650.00', 'acq' => 'Airbnb',
                'vtKwh' => 32, 'ntKwh' => 20, 'clean' => [CleaningType::OWNER, 700, 0], 'inv' => 'full',
            ],
            [
                'channel' => Channel::BOOKING, 'billing' => \App\Enum\BillingMode::BOOKING_COM,
                'ext' => '7000000205', 'in' => '2026-05-15', 'out' => '2026-05-18', 'name' => 'Stefan Wagner',
                'street' => 'Lindenweg 9', 'city' => 'Dresden', 'zip' => '01067', 'country' => 'DE',
                'adults' => 2, 'infants' => 1, 'price' => '255.00', 'currency' => 'EUR', 'acq' => 'Booking.com',
                'cot' => true, 'vtKwh' => 30, 'ntKwh' => 19, 'clean' => [CleaningType::CLEANER_LAUNDRY, 800, 800],
                'inv' => 'full',
            ],
            [
                'channel' => Channel::WEB, 'billing' => \App\Enum\BillingMode::FKSP, 'gateway' => 'cash',
                'ext' => '110', 'in' => '2026-05-22', 'out' => '2026-05-24', 'name' => 'Alena Kolářová',
                'company' => 'ŠKODA AUTO a.s.', 'ico' => '00177041', 'dic' => 'CZ00177041',
                'email' => 'alena.kolarova@email.cz', 'street' => 'tř. Václava Klementa 869', 'city' => 'Mladá Boleslav',
                'zip' => '29301', 'adults' => 4, 'price' => '3600.00', 'acq' => 'doporučení', 'vtKwh' => 24, 'ntKwh' => 15,
                'clean' => [CleaningType::CLEANER, 700, 700], 'inv' => 'full', 'paid' => false,
            ],
            [
                'channel' => Channel::AIRBNB, 'billing' => \App\Enum\BillingMode::AIRBNB,
                'ext' => 'HMAB111CDE', 'in' => '2026-05-29', 'out' => '2026-06-01', 'name' => 'Ondřej Beneš',
                'region' => 'Hradec Králové', 'adults' => 2, 'price' => '4500.00', 'acq' => 'Airbnb',
                'vtKwh' => 31, 'ntKwh' => 20, 'clean' => [CleaningType::CLEANER, 700, 700], 'inv' => 'full',
            ],
            [
                'channel' => Channel::WEB, 'billing' => \App\Enum\BillingMode::ADMIN_BOOKING, 'gateway' => 'manual',
                'ext' => '112', 'in' => '2026-06-03', 'out' => '2026-06-06', 'name' => 'Hana Zahradníková',
                'email' => 'hana.z@email.cz', 'street' => 'Krátká 2', 'city' => 'Trhové Sviny', 'zip' => '37401',
                'adults' => 2, 'children' => 1, 'price' => '3900.00', 'acq' => 'rodina', 'vtKwh' => 28, 'ntKwh' => 18,
                'clean' => [CleaningType::OWNER, 700, 0], 'inv' => 'full',
            ],

            // ── Právě probíhá (IN_PROGRESS) ──────────────────────────────────
            [
                'channel' => Channel::WEB, 'billing' => \App\Enum\BillingMode::STANDARD_WITH_DEPOSIT, 'gateway' => 'bank',
                'ext' => '113', 'in' => '2026-06-10', 'out' => '2026-06-14', 'name' => 'George Smith',
                'email' => 'g.smith@example.co.uk', 'phone' => '+44 7700 900123', 'street' => '21 Baker Street',
                'city' => 'London', 'zip' => 'NW16XE', 'country' => 'GB', 'adults' => 2, 'price' => '6800.00',
                'acq' => 'Google', 'vtKwh' => 38, 'ntKwh' => 24, 'clean' => [CleaningType::CLEANER, 700, 700],
                'inv' => 'deposit_only',
                'docs' => [
                    ['George', 'Smith', '1985-03-12', 'GBR', '512345678', '21 Baker Street, London, United Kingdom'],
                    ['Emily', 'Smith', '1988-07-30', 'GBR', '512345679', '21 Baker Street, London, United Kingdom'],
                ],
                'checkinProgress' => true,
            ],

            // ── Potvrzené budoucí (CONFIRMED) ────────────────────────────────
            [
                'channel' => Channel::AIRBNB, 'billing' => \App\Enum\BillingMode::AIRBNB,
                'ext' => 'HMAB114CDE', 'in' => '2026-06-15', 'out' => '2026-06-18', 'name' => 'Filip Růžička',
                'region' => 'Liberec', 'adults' => 2, 'children' => 2, 'price' => '6000.00', 'acq' => 'Airbnb',
                'pet' => true, 'leadDays' => 28, 'clean' => [CleaningType::CLEANER, 700, 700], 'inv' => 'none',
            ],
            [
                'channel' => Channel::WEB, 'billing' => \App\Enum\BillingMode::STANDARD_WITH_DEPOSIT, 'gateway' => 'bank',
                'ext' => '115', 'in' => '2026-06-20', 'out' => '2026-06-24', 'name' => 'Kateřina Veselá',
                'email' => 'k.vesela@email.cz', 'phone' => '+420 608 444 555', 'street' => 'Zahradní 11',
                'city' => 'Strakonice', 'zip' => '38601', 'adults' => 2, 'children' => 1, 'price' => '6400.00',
                'acq' => 'Google', 'leadDays' => 30, 'clean' => [CleaningType::CLEANER, 700, 700], 'inv' => 'deposit_only',
            ],
            [
                'channel' => Channel::BOOKING, 'billing' => \App\Enum\BillingMode::BOOKING_COM,
                'ext' => '7000000206', 'in' => '2026-06-26', 'out' => '2026-06-29', 'name' => 'Lena Fischer',
                'street' => 'Bergstraße 4', 'city' => 'München', 'zip' => '80331', 'country' => 'DE',
                'adults' => 2, 'price' => '240.00', 'currency' => 'EUR', 'acq' => 'Booking.com', 'leadDays' => 25,
                'inv' => 'none',
            ],
            [
                'channel' => Channel::AIRBNB, 'billing' => \App\Enum\BillingMode::AIRBNB,
                // Stejná hostka jako lednový Airbnb pobyt — bez kontaktu, nabídne se ke sloučení.
                'ext' => 'HMAB116CDE', 'in' => '2026-07-03', 'out' => '2026-07-06', 'name' => 'Markéta Dvořáková',
                'region' => 'Praha', 'adults' => 2, 'infants' => 1, 'price' => '4800.00', 'acq' => 'Airbnb',
                'cot' => true, 'leadDays' => 35, 'clean' => [CleaningType::CLEANER, 700, 700], 'inv' => 'none',
            ],
            [
                'channel' => Channel::WEB, 'billing' => \App\Enum\BillingMode::FKSP, 'gateway' => 'cash',
                'ext' => '117', 'in' => '2026-07-10', 'out' => '2026-07-13', 'name' => 'Tomáš Havel',
                'company' => 'Statutární město Plzeň', 'ico' => '00075370', 'dic' => 'CZ00075370',
                'email' => 'tomas.havel@email.cz', 'street' => 'náměstí Republiky 1', 'city' => 'Plzeň', 'zip' => '30100',
                'adults' => 4, 'price' => '5400.00', 'acq' => 'doporučení', 'leadDays' => 40, 'inv' => 'none',
            ],
            [
                'channel' => Channel::WEB, 'billing' => \App\Enum\BillingMode::ADMIN_BOOKING, 'gateway' => 'manual',
                'ext' => '118', 'in' => '2026-07-18', 'out' => '2026-07-21', 'name' => 'Josef Zahradník',
                'email' => 'josef.z@email.cz', 'street' => 'Lesní 5', 'city' => 'Český Krumlov', 'zip' => '38101',
                'adults' => 2, 'children' => 2, 'price' => '3900.00', 'acq' => 'rodina', 'leadDays' => 30, 'inv' => 'none',
            ],

            // ── Nadcházející pobyty (IN_PROGRESS / CONFIRMED) ────────────────
            [
                'channel' => Channel::WEB, 'billing' => \App\Enum\BillingMode::STANDARD_WITH_DEPOSIT, 'gateway' => 'bank',
                'ext' => '119', 'in' => 'today -1 day', 'out' => 'today +2 days', 'name' => 'Tereza Bláhová',
                'email' => 'tereza.blahova@email.cz', 'phone' => '+420 605 909 101', 'street' => 'Nádražní 8',
                'city' => 'Jindřichův Hradec', 'zip' => '37701', 'adults' => 2, 'children' => 2, 'price' => '4700.00',
                'acq' => 'Google', 'clean' => [CleaningType::CLEANER, 700, 700], 'leadDays' => 45,
                'inv' => 'deposit_only',
            ],
            [
                'channel' => Channel::AIRBNB, 'billing' => \App\Enum\BillingMode::AIRBNB,
                'ext' => 'HMAB120CDE', 'in' => 'today +3 days', 'out' => 'today +7 days', 'name' => 'Nora Lindqvist',
                'region' => 'Stockholm', 'adults' => 2, 'price' => '6100.00', 'acq' => 'Airbnb',
                'clean' => [CleaningType::CLEANER_LAUNDRY, 800, 800], 'leadDays' => 25, 'inv' => 'none',
            ],
            [
                // Vracející se host — stejný e-mail jako lednový pobyt, spáruje se se zákazníkem.
                'channel' => Channel::WEB, 'billing' => \App\Enum\BillingMode::STANDARD_WITH_DEPOSIT, 'gateway' => 'bank',
                'ext' => '121', 'in' => 'today +18 days', 'out' => 'today +21 days', 'name' => 'Jan Novák',
                'email' => 'jan.novak@email.cz', 'phone' => '+420 603 111 222', 'street' => 'Lipová 14',
                'city' => 'Tábor', 'zip' => '39001', 'adults' => 2, 'children' => 2, 'price' => '5200.00',
                'acq' => 'návrat', 'clean' => [CleaningType::OWNER, 700, 0], 'leadDays' => 30,
                'inv' => 'deposit_only',
            ],

            // ── Čeká na doplnění údajů (NEEDS_DETAILS) ───────────────────────
            [
                'channel' => Channel::BOOKING, 'billing' => \App\Enum\BillingMode::BOOKING_COM, 'needsDetails' => true,
                'ext' => '7000000207', 'in' => '2026-07-24', 'name' => null, 'price' => null, 'leadDays' => 20, 'inv' => 'none',
            ],
            [
                'channel' => Channel::BOOKING, 'billing' => \App\Enum\BillingMode::BOOKING_COM, 'needsDetails' => true,
                'ext' => '7000000208', 'in' => '2026-08-02', 'name' => null, 'price' => null, 'leadDays' => 15, 'inv' => 'none',
            ],
            [
                'channel' => Channel::BOOKING, 'billing' => \App\Enum\BillingMode::BOOKING_COM, 'needsDetails' => true,
                'ext' => '7000000209', 'in' => 'today +9 days', 'out' => 'today +12 days',
                'name' => null, 'price' => null, 'leadDays' => 10, 'inv' => 'none',
            ],
        ];
    }
}
