<?php

declare(strict_types=1);

/**
 * src/join_submitted.php  (public route: GET /join_submitted)
 *
 * Confirmation shown once after a successful application. The reference code
 * is passed via a one-shot flash, so a reload or a direct visit just sends the
 * visitor back to the form rather than implying a phantom submission.
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/flash.php';

use App\Core\TenantContext;

$tenant = TenantContext::current();
$saccoName = $tenant->name();

$reference = flash_get('application_reference');
if (!is_string($reference) || $reference === '') {
    redirect_to('/join');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Application received · <?= e($saccoName) ?></title>
    <style>
        :root { --brand: #1f7a4d; --border: #d9ddd7; --muted: #6b7280; --bg: #f6f8f5; --text: #1a1f1c; }
        * { box-sizing: border-box; }
        body { margin: 0; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; background: var(--bg); color: var(--text); line-height: 1.55; }
        .wrap { max-width: 520px; margin: 0 auto; padding: 64px 20px; }
        .card { background: #fff; border: 1px solid var(--border); border-radius: 14px; padding: 40px 32px; text-align: center; }
        .check { width: 60px; height: 60px; border-radius: 50%; background: #e6f4ea; color: var(--brand); display: flex; align-items: center; justify-content: center; font-size: 30px; margin: 0 auto 20px; }
        h1 { font-size: 23px; margin: 0 0 10px; }
        p { color: var(--muted); font-size: 15px; margin: 0 0 16px; }
        .ref { display: inline-block; background: var(--bg); border: 1px dashed var(--border); border-radius: 8px; padding: 10px 18px; font-family: ui-monospace, monospace; font-weight: 700; font-size: 16px; letter-spacing: 0.5px; color: var(--text); margin: 4px 0 8px; user-select: all; }
    </style>
</head>
<body>
    <div class="wrap">
        <div class="card">
            <div class="check">&#10003;</div>
            <h1>Application received</h1>
            <p>Thank you for applying to join <?= e($saccoName) ?>. Our team will review your application and contact you using the details you provided.</p>
            <p style="margin-bottom:6px;">Your reference number</p>
            <div class="ref"><?= e($reference) ?></div>
            <p style="margin-top:16px;">Please keep this reference in case you need to follow up.</p>
        </div>
    </div>
</body>
</html>
