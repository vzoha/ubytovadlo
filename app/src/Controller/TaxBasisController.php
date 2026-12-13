<?php

/*
 * This file is part of Ubytovadlo.
 *
 * SPDX-License-Identifier: LicenseRef-FSL-1.1-ALv2
 * SPDX-FileCopyrightText: 2026 Vojtěch Žoha
 */

declare(strict_types=1);

namespace App\Controller;

use App\Repository\ReservationRepository;
use App\TaxBasis\TaxBasisBuilder;
use App\TaxBasis\TaxBasisPdfRenderer;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Daňový podklad — příjmy z ubytování za rok podle data, kdy peníze přišly
 * (hrubě, s provizí portálů zvlášť), jako stránka, CSV a PDF.
 */
final class TaxBasisController extends AbstractController
{
    public function __construct(
        private readonly TaxBasisBuilder $builder,
        private readonly TaxBasisPdfRenderer $pdf,
        private readonly ReservationRepository $reservations,
    ) {
    }

    #[Route('/ekonomika/danovy-podklad/{year}', name: 'tax_basis', methods: ['GET'], requirements: ['year' => '\d{4}'])]
    public function index(?int $year = null): Response
    {
        $today = new \DateTimeImmutable('today');
        $year ??= (int) $today->format('Y');

        return $this->render('tax_basis/index.html.twig', [
            'basis' => $this->builder->build($year, $today),
            'years' => $this->reservations->findDistinctCheckInYears(),
        ]);
    }

    #[Route('/ekonomika/danovy-podklad/{year}/podklad.csv', name: 'tax_basis_csv', methods: ['GET'], requirements: ['year' => '\d{4}'])]
    public function csv(int $year): Response
    {
        $basis = $this->builder->build($year, new \DateTimeImmutable('today'));

        $out = fopen('php://temp', 'r+');
        \assert($out !== false);
        // UTF-8 BOM — Excel jinak háže diakritiku.
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['Datum přijetí', 'Host', 'Kanál', 'Faktura', 'Příjem Kč', 'Provize Kč', 'Po provizi Kč', 'Výplata nezapsaná'], ';', '"', '');
        foreach ($basis->lines as $line) {
            fputcsv($out, [
                $line->receivedOn->format('d.m.Y'),
                $line->reservation->getGuestName() ?? '',
                $line->reservation->getChannel()->label(),
                $line->invoiceNumber ?? 'bez faktury',
                self::csvAmount($line->grossCzk),
                self::csvAmount($line->commissionCzk),
                self::csvAmount($line->afterCommissionCzk()),
                $line->payoutEstimated ? 'ano' : '',
            ], ';', '"', '');
        }
        fputcsv($out, ['Celkem', '', '', '', self::csvAmount($basis->grossCzk()), self::csvAmount($basis->commissionCzk()), self::csvAmount($basis->afterCommissionCzk()), ''], ';', '"', '');
        rewind($out);
        $content = (string) stream_get_contents($out);
        fclose($out);

        return new Response($content, Response::HTTP_OK, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => sprintf('attachment; filename="danovy-podklad-%d.csv"', $year),
        ]);
    }

    #[Route('/ekonomika/danovy-podklad/{year}/podklad.pdf', name: 'tax_basis_pdf', methods: ['GET'], requirements: ['year' => '\d{4}'])]
    public function pdf(int $year): Response
    {
        $today = new \DateTimeImmutable('today');
        $basis = $this->builder->build($year, $today);

        return new Response($this->pdf->render($basis, $today), Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => sprintf('attachment; filename="danovy-podklad-%d.pdf"', $basis->year),
        ]);
    }

    /** Desetinná čárka — český Excel jinak částku nebere jako číslo. */
    private static function csvAmount(string $amount): string
    {
        return str_replace('.', ',', $amount);
    }
}
