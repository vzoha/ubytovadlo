<?php

/*
 * This file is part of Ubytovadlo.
 *
 * SPDX-License-Identifier: LicenseRef-FSL-1.1-ALv2
 * SPDX-FileCopyrightText: 2026 Vojtěch Žoha
 */

declare(strict_types=1);

namespace App\RecreationFee;

use App\Entity\RecreationFeeRemittance;
use App\Invoice\IssuerProfileProvider;
use Mpdf\HTMLParserMode;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;
use Twig\Environment;

/** Seznam hostů k rekreačnímu poplatku jako PDF pro obec. */
final class RecreationFeePdfRenderer
{
    public function __construct(
        private readonly Environment $twig,
        private readonly IssuerProfileProvider $issuerProvider,
        private readonly string $projectDir,
    ) {
    }

    public function render(RecreationFeeSheet $sheet, ?RecreationFeeRemittance $remittance = null): string
    {
        $issuer = $this->issuerProvider->current();
        $html = $this->twig->render('recreation_fee/pdf.html.twig', [
            'sheet' => $sheet,
            'issuer' => $issuer,
            'remittance' => $remittance,
        ]);

        $mpdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => 'A4-L',
            'default_font' => 'dejavusans',
            'margin_left' => 14,
            'margin_right' => 14,
            'margin_top' => 14,
            'margin_bottom' => 14,
            'tempDir' => $this->projectDir . '/var/mpdf',
        ]);
        $mpdf->SetTitle('Seznam hostů k rekreačnímu poplatku');
        $mpdf->SetAuthor($issuer->name);
        $mpdf->WriteHTML($html, HTMLParserMode::DEFAULT_MODE);

        return $mpdf->Output('', Destination::STRING_RETURN);
    }
}
