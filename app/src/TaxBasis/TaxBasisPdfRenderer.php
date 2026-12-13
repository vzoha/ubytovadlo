<?php

/*
 * This file is part of Ubytovadlo.
 *
 * SPDX-License-Identifier: LicenseRef-FSL-1.1-ALv2
 * SPDX-FileCopyrightText: 2026 Vojtěch Žoha
 */

declare(strict_types=1);

namespace App\TaxBasis;

use App\Invoice\IssuerProfileProvider;
use Mpdf\HTMLParserMode;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;
use Twig\Environment;

/** Daňový podklad jako PDF pro daňovou evidenci nebo účetní. */
final class TaxBasisPdfRenderer
{
    public function __construct(
        private readonly Environment $twig,
        private readonly IssuerProfileProvider $issuerProvider,
        private readonly string $projectDir,
    ) {
    }

    public function render(TaxBasis $basis, \DateTimeImmutable $generatedOn): string
    {
        $issuer = $this->issuerProvider->current();
        $html = $this->twig->render('tax_basis/pdf.html.twig', [
            'basis' => $basis,
            'issuer' => $issuer,
            'generatedOn' => $generatedOn,
        ]);

        $mpdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => 'A4',
            'default_font' => 'dejavusans',
            'margin_left' => 14,
            'margin_right' => 14,
            'margin_top' => 14,
            'margin_bottom' => 14,
            'tempDir' => $this->projectDir . '/var/mpdf',
        ]);
        $mpdf->SetTitle(sprintf('Daňový podklad %d', $basis->year));
        $mpdf->SetAuthor($issuer->name);
        $mpdf->WriteHTML($html, HTMLParserMode::DEFAULT_MODE);

        return $mpdf->Output('', Destination::STRING_RETURN);
    }
}
