<?php

/*
 * This file is part of Ubytovadlo.
 *
 * SPDX-License-Identifier: LicenseRef-FSL-1.1-ALv2
 * SPDX-FileCopyrightText: 2026 Vojtěch Žoha
 */

declare(strict_types=1);

namespace App\Controller;

use App\Controller\Concern\ChecksCsrf;
use App\Entity\Invoice;
use App\Entity\Reservation;
use App\Enum\GuestMessageStatus;
use App\Enum\InvoiceType;
use App\Enum\MessageKind;
use App\Enum\PaymentMethod;
use App\Invoice\InvoiceRecalculator;
use App\Invoice\InvoiceService;
use App\Mail\GuestMessageSender;
use App\Mail\InvoiceMessageContext;
use App\Repository\InvoiceRepository;
use App\Storage\PdfStorage;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;

class InvoiceController extends AbstractController
{
    use ChecksCsrf;

    public function __construct(
        private readonly InvoiceService $invoices,
        private readonly InvoiceRepository $invoiceRepo,
        private readonly PdfStorage $pdfStorage,
        private readonly GuestMessageSender $sender,
        private readonly InvoiceMessageContext $invoiceContext,
        private readonly InvoiceRecalculator $recalculator,
    ) {
    }

    #[Route('/reservation/{id}/invoice/deposit', name: 'invoice_issue_deposit', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function issueDeposit(Reservation $reservation, Request $request): Response
    {
        $this->assertCsrf($request, 'invoice-deposit-' . $reservation->getId());

        return $this->issue(
            $reservation,
            fn (): Invoice => $this->invoices->issueDeposit($reservation),
            fn (Invoice $i): string => sprintf('Vystavena zálohová faktura %s.', $i->getNumber()),
            'Nepodařilo se vystavit zálohu',
        );
    }

    #[Route('/reservation/{id}/invoice/final', name: 'invoice_issue_final', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function issueFinal(Reservation $reservation, Request $request): Response
    {
        $this->assertCsrf($request, 'invoice-final-' . $reservation->getId());

        $deposit = $this->invoiceRepo->findFirstByReservationAndType($reservation, InvoiceType::DEPOSIT);
        if ($deposit === null) {
            $this->addFlash('warning', 'Nejprve vystavte zálohovou fakturu.');

            return $this->redirectToRoute('reservation_detail', ['id' => $reservation->getId()]);
        }

        return $this->issue(
            $reservation,
            fn (): Invoice => $this->invoices->issueFinal($reservation, $deposit),
            fn (Invoice $i): string => sprintf('Vystavena konečná faktura %s.', $i->getNumber()),
            'Nepodařilo se vystavit doplatek',
        );
    }

    #[Route('/reservation/{id}/invoice/full', name: 'invoice_issue_full', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function issueFull(Reservation $reservation, Request $request): Response
    {
        $this->assertCsrf($request, 'invoice-full-' . $reservation->getId());

        return $this->issue(
            $reservation,
            fn (): Invoice => $this->invoices->issueFull($reservation),
            fn (Invoice $i): string => sprintf('Vystavena faktura %s.', $i->getNumber()),
            'Nepodařilo se vystavit fakturu',
        );
    }

    /**
     * @param callable():Invoice       $factory
     * @param callable(Invoice):string $successMessage
     */
    private function issue(Reservation $reservation, callable $factory, callable $successMessage, string $errorPrefix): Response
    {
        try {
            $invoice = $factory();
        } catch (\LogicException|\InvalidArgumentException $e) {
            $this->addFlash('danger', $errorPrefix . ': ' . $e->getMessage());

            return $this->redirectToRoute('reservation_detail', ['id' => $reservation->getId()]);
        }

        $this->addFlash('success', $successMessage($invoice));

        return $this->redirectToRoute('reservation_detail', ['id' => $reservation->getId()]);
    }

    #[Route('/invoice/{id}/recalculate', name: 'invoice_recalculate', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function recalculate(Invoice $invoice, Request $request): Response
    {
        $this->assertCsrf($request, 'invoice-recalculate-' . $invoice->getId());
        try {
            $this->recalculator->recalculate($invoice);
            $this->addFlash('success', sprintf('Faktura %s přepočítána podle ceny rezervace. Pošlete hostovi nové PDF.', $invoice->getNumber()));
        } catch (\LogicException $e) {
            $this->addFlash('danger', $e->getMessage());
        }

        return $this->redirectToRoute('reservation_detail', ['id' => $invoice->getReservation()->getId()]);
    }

    #[Route('/invoice/{id}/mark-paid', name: 'invoice_mark_paid', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function markPaid(Invoice $invoice, Request $request): Response
    {
        $this->assertCsrf($request, 'invoice-paid-' . $invoice->getId());
        $this->invoices->markPaid($invoice);
        $this->addFlash('success', sprintf('Faktura %s označena jako zaplacená.', $invoice->getNumber()));

        return $this->redirectToRoute('reservation_detail', ['id' => $invoice->getReservation()->getId()]);
    }

    #[Route('/invoice/{id}/edit', name: 'invoice_edit', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    public function edit(Invoice $invoice, Request $request): Response
    {
        if ($request->isMethod('POST')) {
            $this->assertCsrf($request, 'invoice-edit-' . $invoice->getId());

            $issuedAt = $this->parseDate((string) $request->request->get('issued_at'));
            $dueAt = $this->parseDate((string) $request->request->get('due_at'));
            $paidAtRaw = trim((string) $request->request->get('paid_at'));
            $paidAt = $paidAtRaw === '' ? null : $this->parseDate($paidAtRaw);
            $duzpRaw = trim((string) $request->request->get('duzp'));
            $duzp = $duzpRaw === '' ? null : $this->parseDate($duzpRaw);
            $paymentMethod = PaymentMethod::tryFrom(trim((string) $request->request->get('payment_method', '')))
                ?? $invoice->getPaymentMethod();

            $errors = [];
            if ($issuedAt === null) {
                $errors[] = 'Datum vystavení je povinné.';
            } elseif ((int) $issuedAt->format('Y') !== $invoice->getSeriesYear()) {
                $errors[] = sprintf('Datum vystavení musí být v roce %d (číselná řada faktury).', $invoice->getSeriesYear());
            }
            if ($dueAt === null && $paymentMethod->hasDueDate()) {
                $errors[] = 'Datum splatnosti je povinné.';
            }
            if ($issuedAt !== null && $dueAt !== null && $dueAt < $issuedAt) {
                $errors[] = 'Splatnost nemůže být před vystavením.';
            }
            // Platba přes portál předchází dokladu, u ní je dřívější datum platby správně.
            if ($paidAt !== null && $issuedAt !== null && $paidAt < $issuedAt && !$paymentMethod->settledOnIssue()) {
                $errors[] = 'Datum platby nemůže být před vystavením.';
            }

            if ($errors === []) {
                $this->invoices->updateIssued($invoice, $issuedAt, $dueAt, $paidAt, $paymentMethod, $duzp);

                $this->addFlash('success', sprintf('Faktura %s upravena.', $invoice->getNumber()));

                return $this->redirectToRoute('reservation_detail', ['id' => $invoice->getReservation()->getId()]);
            }

            foreach ($errors as $error) {
                $this->addFlash('danger', $error);
            }
        }

        return $this->render('invoice/edit.html.twig', [
            'invoice' => $invoice,
            'reservation' => $invoice->getReservation(),
        ]);
    }

    private function parseDate(string $input): ?\DateTimeImmutable
    {
        $input = trim($input);
        if ($input === '') {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $input);

        return $date === false ? null : $date;
    }

    #[Route('/invoice/{id}/send-email', name: 'invoice_send_email', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function sendEmail(Invoice $invoice, Request $request): Response
    {
        $this->assertCsrf($request, 'invoice-email-' . $invoice->getId());
        $reservation = $invoice->getReservation();

        if (!$this->sender->canSend($reservation)) {
            $this->addFlash('danger', 'Rezervace nemá e-mail hosta — fakturu nelze odeslat.');

            return $this->redirectToRoute('reservation_detail', ['id' => $reservation->getId()]);
        }

        $path = $this->pdfStorage->existing($invoice->getPdfPath());
        if ($path === null) {
            // Šablona slibuje fakturu v příloze — bez PDF zprávu neposílej.
            $this->addFlash('danger', sprintf('Faktura %s nemá vygenerované PDF — nejprve ho vytvoř.', $invoice->getNumber()));

            return $this->redirectToRoute('reservation_detail', ['id' => $reservation->getId()]);
        }

        $message = $this->sender->send(
            $reservation,
            MessageKind::INVOICE,
            $this->invoiceContext->forInvoice($invoice),
            [$path],
        );

        if ($message->getStatus() === GuestMessageStatus::SENT) {
            $this->addFlash('success', sprintf('Faktura %s odeslána hostovi na %s.', $invoice->getNumber(), $message->getToEmail()));
        } else {
            $this->addFlash('danger', 'Odeslání faktury selhalo: ' . (string) $message->getError());
        }

        return $this->redirectToRoute('reservation_detail', ['id' => $reservation->getId()]);
    }

    #[Route('/invoice/{id}/pdf', name: 'invoice_pdf', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function pdf(Invoice $invoice): Response
    {
        $path = $this->pdfStorage->existing($invoice->getPdfPath());
        if ($path === null) {
            throw $this->createNotFoundException('PDF nebylo vygenerováno.');
        }

        $response = new BinaryFileResponse($path);
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_INLINE, $invoice->getNumber() . '.pdf');
        $response->headers->set('Content-Type', 'application/pdf');

        return $response;
    }
}
