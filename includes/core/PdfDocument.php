<?php

declare(strict_types=1);

namespace App\Core;

require_once __DIR__ . '/../../lib/fpdf/fpdf.php';

/**
 * PdfDocument
 *
 * A thin, branded wrapper over FPDF (vendored in lib/fpdf) that the various
 * document builders (member statement, loan schedule, repayment receipt) share.
 * It draws a consistent header (SACCO name + document title + generated-on
 * date) and a footer (page number + a "not a tax document" style note), and
 * exposes a couple of table helpers so the builders stay small.
 *
 * FPDF works in millimetres on an A4 page by default. All money is passed in
 * already-formatted strings (the caller uses Money::format), so this class
 * never does currency maths.
 */
final class PdfDocument extends \FPDF
{
    private string $docTitle;
    private string $saccoName;
    private string $generatedOn;
    private string $footerNote;

    public function __construct(string $saccoName, string $docTitle, string $footerNote = '')
    {
        parent::__construct('P', 'mm', 'A4');
        $this->saccoName = $saccoName;
        $this->docTitle = $docTitle;
        $this->generatedOn = date('j M Y, H:i');
        $this->footerNote = $footerNote;
        $this->SetAutoPageBreak(true, 18);
        $this->SetTitle($docTitle);
        $this->SetAuthor($saccoName);
        $this->AliasNbPages(); // enables {nb} total-pages placeholder in the footer
    }

    // FPDF calls Header() automatically at the top of each page.
    public function Header(): void
    {
        $this->SetFont('Helvetica', 'B', 15);
        $this->SetTextColor(31, 122, 77); // brand green
        $this->Cell(0, 8, $this->ascii($this->saccoName), 0, 1, 'L');

        $this->SetFont('Helvetica', '', 11);
        $this->SetTextColor(60, 60, 60);
        $this->Cell(0, 6, $this->ascii($this->docTitle), 0, 1, 'L');

        $this->SetFont('Helvetica', '', 8);
        $this->SetTextColor(130, 130, 130);
        $this->Cell(0, 5, 'Generated ' . $this->generatedOn, 0, 1, 'L');

        $this->SetDrawColor(220, 220, 220);
        $this->Line(10, $this->GetY() + 1, 200, $this->GetY() + 1);
        $this->Ln(5);
        $this->SetTextColor(0, 0, 0);
    }

    // FPDF calls Footer() automatically at the bottom of each page.
    public function Footer(): void
    {
        $this->SetY(-15);
        $this->SetDrawColor(220, 220, 220);
        $this->Line(10, $this->GetY(), 200, $this->GetY());
        $this->Ln(2);
        $this->SetFont('Helvetica', 'I', 8);
        $this->SetTextColor(130, 130, 130);
        $note = $this->footerNote !== '' ? $this->footerNote : $this->saccoName . ' — system-generated document';
        $this->Cell(0, 6, $this->ascii($note), 0, 0, 'L');
        $this->Cell(0, 6, 'Page ' . $this->PageNo() . '/{nb}', 0, 0, 'R');
        $this->SetTextColor(0, 0, 0);
    }

    /** A bold label : value line, used for summary blocks. */
    public function keyValue(string $label, string $value): void
    {
        $this->SetFont('Helvetica', '', 10);
        $this->SetTextColor(110, 110, 110);
        $this->Cell(45, 6, $this->ascii($label), 0, 0, 'L');
        $this->SetTextColor(0, 0, 0);
        $this->SetFont('Helvetica', 'B', 10);
        $this->Cell(0, 6, $this->ascii($value), 0, 1, 'L');
    }

    /**
     * Draws a table header row.
     *
     * @param array<int,array{0:string,1:float,2:string}> $columns  [label, width_mm, align]
     */
    public function tableHeader(array $columns): void
    {
        $this->SetFont('Helvetica', 'B', 9);
        $this->SetFillColor(240, 244, 240);
        $this->SetTextColor(60, 60, 60);
        foreach ($columns as [$label, $width, $align]) {
            $this->Cell($width, 8, $this->ascii($label), 0, 0, $align, true);
        }
        $this->Ln();
        $this->SetTextColor(0, 0, 0);
    }

    /**
     * Draws one table row with a bottom rule.
     *
     * @param array<int,array{0:string,1:float,2:string}> $cells [text, width_mm, align]
     */
    public function tableRow(array $cells, bool $bold = false): void
    {
        $this->SetFont('Helvetica', $bold ? 'B' : '', 9);
        foreach ($cells as [$text, $width, $align]) {
            $this->Cell($width, 7, $this->ascii($text), 'B', 0, $align);
        }
        $this->Ln();
    }

    public function sectionTitle(string $title): void
    {
        $this->Ln(3);
        $this->SetFont('Helvetica', 'B', 11);
        $this->SetTextColor(31, 122, 77);
        $this->Cell(0, 7, $this->ascii($title), 0, 1, 'L');
        $this->SetTextColor(0, 0, 0);
    }

    /**
     * FPDF's core fonts are Latin-1 only. Our data is UTF-8 (member names,
     * currency text). Convert to a Latin-1-safe byte string, replacing
     * anything outside it, so a stray character never corrupts the PDF.
     */
    private function ascii(string $text): string
    {
        $converted = @iconv('UTF-8', 'windows-1252//TRANSLIT', $text);
        return $converted !== false ? $converted : $text;
    }

    /** Streams the PDF to the browser as a download with the given filename. */
    public function streamDownload(string $filename): void
    {
        // FPDF sets its own Content-Type / Content-Disposition in Output().
        $this->Output('D', $filename);
    }
}
