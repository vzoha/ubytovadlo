<?php

/*
 * This file is part of Ubytovadlo.
 *
 * SPDX-License-Identifier: LicenseRef-FSL-1.1-ALv2
 * SPDX-FileCopyrightText: 2026 Vojtěch Žoha
 */

declare(strict_types=1);

namespace App\Controller;

use App\Entity\RecreationFeeRemittance;
use App\RecreationFee\RecreationFeePdfRenderer;
use App\RecreationFee\RecreationFeeRemitter;
use App\RecreationFee\RecreationFeeSheet;
use App\RecreationFee\RecreationFeeSheetBuilder;
use App\Repository\RecreationFeeRemittanceRepository;
use App\Repository\ReservationRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Rekreační poplatek pro obec — pobyty, za které se ještě neodvedl, podklad
 * pro obec (PDF, CSV) a zápis odvodu. Zapsaný odvod si pamatuje své pobyty,
 * takže další podklad navazuje přesně tam, kde předchozí skončil.
 */
final class RecreationFeeController extends AbstractController
{
    public function __construct(
        private readonly ReservationRepository $reservations,
        private readonly RecreationFeeRemittanceRepository $remittances,
        private readonly RecreationFeeSheetBuilder $sheets,
        private readonly RecreationFeeRemitter $remitter,
        private readonly RecreationFeePdfRenderer $pdf,
    ) {
    }

    #[Route('/ekonomika/poplatky', name: 'recreation_fee_report', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $today = new \DateTimeImmutable('today');
        $until = $this->parseDate($request->query->getString('do')) ?? $today->modify('last day of december this year');

        $remittances = $this->remittances->findAllNewestFirst();
        $remittedSheets = [];
        foreach ($remittances as $remittance) {
            $remittedSheets[(int) $remittance->getId()] = $this->sheets->build($remittance->getReservations());
        }

        return $this->render('recreation_fee/index.html.twig', [
            'today' => $today,
            'until' => $until,
            'sheet' => $this->sheets->build($this->reservations->findWithoutRecreationFeeRemittance($until)),
            'remittances' => $remittances,
            'remittedSheets' => $remittedSheets,
        ]);
    }

    #[Route('/ekonomika/poplatky/podklad.pdf', name: 'recreation_fee_selection_pdf', methods: ['POST'])]
    public function selectionPdf(Request $request): Response
    {
        return $this->pdfResponse($this->selectedSheet($request), null, 'rekreacni-poplatek.pdf');
    }

    #[Route('/ekonomika/poplatky/podklad.csv', name: 'recreation_fee_selection_csv', methods: ['POST'])]
    public function selectionCsv(Request $request): Response
    {
        $sheet = $this->selectedSheet($request);

        $out = fopen('php://temp', 'r+');
        \assert($out !== false);
        // UTF-8 BOM — Excel jinak háže diakritiku.
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['Příjezd', 'Odjezd', 'Nocí', 'Jméno', 'Dospělých', 'Dětí', 'Hostů', 'Poplatek Kč'], ';', '"', '');
        foreach ($sheet->lines as $line) {
            $r = $line->reservation;
            fputcsv($out, [
                $r->getCheckIn()->format('d.m.Y'),
                $r->getCheckOut()?->format('d.m.Y') ?? '',
                $line->nights,
                $r->getGuestName() ?? '',
                $line->adults(),
                $line->children(),
                $line->guests(),
                $line->feeCzk,
            ], ';', '"', '');
        }
        fputcsv($out, ['Celkem', '', $sheet->nights(), '', $sheet->adults(), $sheet->children(), $sheet->guests(), $sheet->feeCzk()], ';', '"', '');
        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        return new Response($csv, Response::HTTP_OK, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="rekreacni-poplatek.csv"',
        ]);
    }

    #[Route('/ekonomika/poplatky/odvod', name: 'recreation_fee_remit', methods: ['POST'])]
    public function remit(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('recreation-fee-remit', $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $paidOn = $this->parseDate($request->request->getString('paidOn')) ?? new \DateTimeImmutable('today');
        $remittance = $this->remitter->remit($this->selectedIds($request), $paidOn);

        if ($remittance === null) {
            $this->addFlash('warning', 'Není vybraný žádný pobyt k odvodu.');

            return $this->redirectToRoute('recreation_fee_report');
        }

        $this->addFlash('success', sprintf(
            'Odvod %s Kč za %d pobytů je zapsaný.',
            number_format((float) $remittance->getAmountCzk(), 0, ',', ' '),
            \count($remittance->getReservations()),
        ));

        return $this->redirectToRoute('recreation_fee_report');
    }

    #[Route('/ekonomika/poplatky/odvod/{id}/podklad.pdf', name: 'recreation_fee_remittance_pdf', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function remittancePdf(RecreationFeeRemittance $remittance): Response
    {
        return $this->pdfResponse(
            $this->sheets->build($remittance->getReservations()),
            $remittance,
            sprintf('rekreacni-poplatek-%s.pdf', $remittance->getPaidOn()->format('Y-m-d')),
        );
    }

    #[Route('/ekonomika/poplatky/odvod/{id}/smazat', name: 'recreation_fee_remittance_delete', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function deleteRemittance(RecreationFeeRemittance $remittance, Request $request, EntityManagerInterface $em): Response
    {
        if (!$this->isCsrfTokenValid('recreation-fee-remittance-delete-' . $remittance->getId(), $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $em->remove($remittance);
        $em->flush();
        $this->addFlash('success', 'Odvod je smazaný, jeho pobyty jsou znovu k odvodu.');

        return $this->redirectToRoute('recreation_fee_report');
    }

    private function selectedSheet(Request $request): RecreationFeeSheet
    {
        return $this->sheets->build($this->remitter->unremitted($this->selectedIds($request)));
    }

    /** @return int[] */
    private function selectedIds(Request $request): array
    {
        $raw = $request->request->all('ids');

        return array_values(array_filter(array_map('intval', $raw), static fn (int $id): bool => $id > 0));
    }

    private function pdfResponse(RecreationFeeSheet $sheet, ?RecreationFeeRemittance $remittance, string $filename): Response
    {
        return new Response($this->pdf->render($sheet, $remittance), Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => sprintf('attachment; filename="%s"', $filename),
        ]);
    }

    private function parseDate(string $raw): ?\DateTimeImmutable
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', trim($raw));

        return $date === false ? null : $date;
    }
}
