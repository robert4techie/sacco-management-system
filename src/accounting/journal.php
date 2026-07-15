<?php

declare(strict_types=1);

/**
 * src/accounting/journal.php (GET /accounting/journal)
 *
 * The journal: every entry, newest first, with its balanced lines. This is the
 * raw audit view — what was posted, when, by whom, and which business event
 * caused it (or "manual" if a human wrote it by hand).
 *
 * SECURITY NOTE. This page used to join chart_of_accounts on account_id ALONE,
 * with no tenant condition. Combined with the fact that JournalService did not
 * verify that a posted account_id belonged to the tenant, that meant a crafted
 * manual entry could put another SACCO's account on this page — and it printed
 * that account's name quite happily. Both halves are now fixed: JournalService
 * refuses a foreign account, and this join is tenant-scoped as defence in depth.
 * A reporting query should never be the only thing standing between two tenants.
 */

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/flash.php';
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../includes/role_check.php';
require_once __DIR__ . '/../../includes/current_user.php';

use App\Core\Database;
use App\Core\FinancialPeriod;
use App\Core\Money;
use App\Core\Paginator;
use App\Core\RoleChecker;
use App\Core\SessionManager;
use App\Core\TenantContext;

require_login();
require_permission('accounting.view');

$tenant = TenantContext::current();
$currentUser = load_current_user();
$decimals = (int) $tenant->setting('currency_minor_units', 2);
$currency = (string) $tenant->setting('currency_code', 'UGX');
$money = static fn (int $m): string => Money::fromMinorUnits($m, $currency, $decimals)->format();

[$from, $to] = FinancialPeriod::range($tenant, $_GET['from'] ?? null, $_GET['to'] ?? null);

$source = (string) ($_GET['source'] ?? '');
$search = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 100);

$conditions = ['je.entry_date >= :from_date', 'je.entry_date <= :to_date', 'je.{tenant_scope}'];
$params = ['from_date' => $from, 'to_date' => $to];

if ($source === 'manual') {
    $conditions[] = 'je.source_type IS NULL';
} elseif ($source === 'automatic') {
    $conditions[] = 'je.source_type IS NOT NULL';
}
if ($search !== '') {
    $conditions[] = 'je.memo LIKE :q_memo';
    $params['q_memo'] = '%' . $search . '%';
}
$where = implode(' AND ', $conditions);

$totalCount = (int) Database::scoped(
    "SELECT COUNT(*) AS c FROM journal_entries je WHERE {$where}",
    $params
)->fetch()['c'];

$paginator = Paginator::fromRequest($totalCount, 20);

$entries = Database::scoped(
    "SELECT je.id, je.uuid, je.entry_date, je.memo, je.source_type, je.created_at,
            u.full_name AS created_by_name
     FROM journal_entries je
     LEFT JOIN users u ON u.id = je.created_by
     WHERE {$where}
     ORDER BY je.entry_date DESC, je.id DESC
     LIMIT " . $paginator->limit() . ' OFFSET ' . $paginator->offset(),
    $params
)->fetchAll();

// All lines for the visible entries in one query.
$linesByEntry = [];
if ($entries !== []) {
    $ids = array_column($entries, 'id');
    $placeholders = implode(',', array_fill(0, count($ids), '?'));

    // coa.tenant_id = jel.tenant_id — the tenant condition that was missing.
    $lineRows = Database::raw(
        "SELECT jel.journal_entry_id, coa.code, coa.name, jel.debit_minor, jel.credit_minor
         FROM journal_entry_lines jel
         JOIN chart_of_accounts coa
           ON coa.id = jel.account_id
          AND coa.tenant_id = jel.tenant_id
         WHERE jel.tenant_id = ? AND jel.journal_entry_id IN ({$placeholders})
         ORDER BY jel.id",
        array_merge([$tenant->id()], $ids)
    )->fetchAll();

    foreach ($lineRows as $lr) {
        $linesByEntry[(int) $lr['journal_entry_id']][] = $lr;
    }
}

$canPostManual = RoleChecker::hasPermission((int) SessionManager::roleId(), 'accounting.manage');

$linkWith = static function (array $o) use ($from, $to, $source, $search): string {
    $q = array_filter([
        'from' => $o['from'] ?? $from,
        'to' => $o['to'] ?? $to,
        'source' => array_key_exists('source', $o) ? $o['source'] : ($source !== '' ? $source : null),
        'q' => array_key_exists('q', $o) ? $o['q'] : ($search !== '' ? $search : null),
        'page' => $o['page'] ?? null,
    ], static fn ($v) => $v !== null && $v !== '');
    return $q === [] ? '' : '?' . http_build_query($q);
};

$pageTitle = 'Journal';
$activeNavItem = 'accounting';
$successMessage = flash_get('accounting_success');
$errorMessage = flash_get('accounting_error');

require __DIR__ . '/../../includes/layouts/header.php';
require __DIR__ . '/../../includes/layouts/sidebar.php';
?>
<link rel="stylesheet" href="/css/accounting.css">

<main class="app-content ac" id="main-content">

    <div class="ac-head">
        <div>
            <h1>
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/></svg>
                Journal
            </h1>
            <p>Every entry posted to the ledger, and what caused it.</p>
        </div>
        <div class="ac-pills">
            <div class="ac-pill"><span class="n"><?= e(number_format($totalCount)) ?></span><span class="l">Entries</span></div>
            <?php if ($canPostManual): ?>
                <a class="ac-cta" href="/accounting/new_journal">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                    Manual entry
                </a>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($successMessage !== null): ?><div class="ac-alert ok"><?= e($successMessage) ?></div><?php endif; ?>
    <?php if ($errorMessage !== null): ?><div class="ac-alert err"><?= e($errorMessage) ?></div><?php endif; ?>

    <div class="ac-card">
        <form class="ac-tools" method="GET" action="/accounting/journal" id="ac-filter-form">
            <div class="ac-tl">
                <div class="ac-search">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                    <input type="search" name="q" id="ac-q" value="<?= e($search) ?>" placeholder="Search memo…" autocomplete="off">
                </div>
                <div class="ac-dates">
                    <div class="f">
                        <label for="from">From</label>
                        <input type="date" id="from" name="from" value="<?= e($from) ?>" max="<?= e(date('Y-m-d')) ?>">
                    </div>
                    <div class="f">
                        <label for="to">To</label>
                        <input type="date" id="to" name="to" value="<?= e($to) ?>" max="<?= e(date('Y-m-d')) ?>">
                    </div>
                </div>
                <select class="ac-select" name="source" id="ac-source" aria-label="Entry source">
                    <option value="">All sources</option>
                    <option value="automatic" <?= $source === 'automatic' ? 'selected' : '' ?>>Automatic only</option>
                    <option value="manual" <?= $source === 'manual' ? 'selected' : '' ?>>Manual only</option>
                </select>
                <button type="submit" class="hbtn hbtn-outline">Filter</button>
            </div>
            <div class="ac-tr">
                <span class="ac-count"><?= e((string) $totalCount) ?> entr<?= $totalCount === 1 ? 'y' : 'ies' ?></span>
            </div>
        </form>

        <?php if ($entries === []): ?>
            <div class="ac-empty">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/></svg>
                <p>No journal entries</p>
                <span>Nothing was posted between <?= e(date('j M Y', strtotime($from))) ?> and <?= e(date('j M Y', strtotime($to))) ?>.</span>
            </div>
        <?php else: ?>
            <?php foreach ($entries as $entry): ?>
                <?php
                $lines = $linesByEntry[(int) $entry['id']] ?? [];
                $entryDebits = 0;
                foreach ($lines as $l) {
                    $entryDebits += (int) $l['debit_minor'];
                }
                ?>
                <div class="ac-entry">
                    <div class="ac-entry-top">
                        <div>
                            <span class="memo"><?= e((string) ($entry['memo'] ?? 'Journal entry')) ?></span>
                            <div class="meta">
                                <?= e(date('d M Y', strtotime((string) $entry['entry_date']))) ?>
                                <?php if ($entry['created_by_name'] !== null): ?>
                                    · posted by <?= e((string) $entry['created_by_name']) ?>
                                <?php endif; ?>
                                · <?= e($money($entryDebits)) ?>
                            </div>
                        </div>
                        <span class="ac-src <?= $entry['source_type'] === null ? 'manual' : '' ?>">
                            <?= e($entry['source_type'] !== null ? str_replace('_', ' ', (string) $entry['source_type']) : 'manual') ?>
                        </span>
                    </div>
                    <table class="ac-jl">
                        <?php foreach ($lines as $line): ?>
                            <?php $isDebit = (int) $line['debit_minor'] > 0; ?>
                            <tr>
                                <td class="code"><?= e((string) $line['code']) ?></td>
                                <td class="<?= $isDebit ? '' : 'cr' ?>"><?= e((string) $line['name']) ?></td>
                                <td class="amt"><?= $isDebit ? e($money((int) $line['debit_minor'])) : '' ?></td>
                                <td class="amt ac-muted"><?= !$isDebit ? e($money((int) $line['credit_minor'])) : '' ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </table>
                </div>
            <?php endforeach; ?>

            <div class="ac-pager">
                <span class="ac-pager-info">
                    Page <?= e((string) $paginator->currentPage()) ?> of <?= e((string) $paginator->totalPages()) ?>
                </span>
                <div class="ac-pages">
                    <?php $cur = $paginator->currentPage(); $last = $paginator->totalPages(); ?>
                    <a class="ac-page <?= $paginator->hasPrevious() ? '' : 'disabled' ?>" href="<?= e($linkWith(['page' => (string) max(1, $cur - 1)])) ?>">&lsaquo;</a>
                    <?php
                    $start = max(1, $cur - 2);
                    $end = min($last, $start + 4);
                    $start = max(1, $end - 4);
                    for ($p = $start; $p <= $end; $p++):
                    ?>
                        <a class="ac-page <?= $p === $cur ? 'active' : '' ?>" href="<?= e($linkWith(['page' => (string) $p])) ?>"><?= e((string) $p) ?></a>
                    <?php endfor; ?>
                    <a class="ac-page <?= $paginator->hasNext() ? '' : 'disabled' ?>" href="<?= e($linkWith(['page' => (string) min($last, $cur + 1)])) ?>">&rsaquo;</a>
                </div>
            </div>
        <?php endif; ?>
    </div>
</main>

<script src="/js/accounting-filters.js"></script>
<?php require __DIR__ . '/../../includes/layouts/footer.php'; ?>
