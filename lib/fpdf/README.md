# FPDF

This directory vendors [FPDF](http://www.fpdf.org) version 1.9, a free PHP
class for generating PDF files, by Olivier Plathey.

FPDF is released under a permissive licence: "You may use it for any kind of
usage and modify it to suit your needs." There is no dependency and no
Composer/packagist requirement, which is why it is bundled directly here — the
target deployment (Namecheap shared hosting) has no Composer access.

Used by `App\Core\PdfDocument` (includes/core/PdfDocument.php) to produce member
statements, loan schedules, and repayment receipts.
