<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/**
 * ShareService
 *
 * The single place a member's share holding ever changes. Purchases and
 * transfers both funnel their confirmed movements through here (from the
 * approval actions), rather than each writing their own holding update —
 * same principle as SavingsService: value-moving logic must not be
 * subtly different in multiple places.
 *
 * member_shares is an upsert target: a member may not yet have a row for a
 * given product (first purchase), so applyDelta() uses INSERT ... ON
 * DUPLICATE KEY UPDATE against the (tenant_id, member_id, product_id)
 * unique key, guarded by a row lock so two concurrent movements on the
 * same holding serialize.
 *
 * Every confirmed movement writes both the member_shares balance and a
 * share_transactions ledger row in the same transaction, so the holding
 * and its history can't drift.
 *
 * Share counts are plain integers (you can't own a fraction of a share
 * here); monetary amounts remain integer minor units via Money elsewhere.
 */
final class ShareService
{
    /**
     * Confirms a purchase: credits the member's holding and writes a
     * 'purchase' ledger row. Called only from the approval action, never
     * directly from the request — a purchase isn't real until approved.
     *
     * @return int the share_transactions id
     */
    public static function confirmPurchase(
        int $tenantId,
        int $memberId,
        int $productId,
        int $sharesCount,
        int $amountMinor,
        int $performedByUserId
    ): int {
        if ($sharesCount <= 0) {
            throw new RuntimeException('Share count must be positive.');
        }

        Database::beginTransaction();
        try {
            // Re-check the member is still active AT APPROVAL TIME.
            //
            // A purchase is requested by one person and approved by another,
            // possibly days later. The requesting action checks the member is
            // active, but that check goes stale: a member can be suspended or
            // closed in the meantime, and without this we would happily issue
            // shares to them anyway. Enforced here, in the service, so the
            // approval action can't be the only thing standing between a
            // deactivated member and new equity.
            self::assertMemberActive($tenantId, $memberId, 'Shares cannot be issued to a member who is no longer active.');

            self::applyDelta($tenantId, $memberId, $productId, $sharesCount);
            $txnId = self::writeLedger($tenantId, $memberId, $productId, 'purchase', $sharesCount, $amountMinor, null, $performedByUserId);
            Database::commit();
            return $txnId;
        } catch (\Throwable $e) {
            Database::rollBack();
            throw $e;
        }
    }

    /**
     * Confirms a transfer of shares from one member to another: debits the
     * sender, credits the recipient, and writes a matched pair of ledger
     * rows (transfer_out / transfer_in) — all in one transaction, so a
     * transfer can never leave shares debited from one member without being
     * credited to the other. Verifies the sender actually holds enough
     * shares against a freshly-locked holding row.
     *
     * @return array{out_txn_id:int, in_txn_id:int}
     */
    public static function confirmTransfer(
        int $tenantId,
        int $fromMemberId,
        int $toMemberId,
        int $productId,
        int $sharesCount,
        int $performedByUserId
    ): array {
        if ($sharesCount <= 0) {
            throw new RuntimeException('Share count must be positive.');
        }
        if ($fromMemberId === $toMemberId) {
            throw new RuntimeException('Cannot transfer shares to the same member.');
        }

        Database::beginTransaction();
        try {
            // The RECIPIENT must still be active at approval time — receiving
            // shares makes someone an equity holder, and we shouldn't hand
            // equity to a member who has since been suspended or closed.
            //
            // The SENDER is deliberately NOT required to be active: a member who
            // is leaving or suspended disposing of their shares is precisely the
            // situation a transfer exists for. Requiring them to be active would
            // trap the shares.
            self::assertMemberActive($tenantId, $toMemberId, 'Shares cannot be transferred to a member who is no longer active.');

            // Lock the sender's holding and verify sufficiency against the
            // locked value, never a value read earlier.
            $senderHolding = Database::raw(
                'SELECT shares_held FROM member_shares
                 WHERE tenant_id = :tenant_id AND member_id = :member_id AND product_id = :product_id
                 FOR UPDATE',
                ['tenant_id' => $tenantId, 'member_id' => $fromMemberId, 'product_id' => $productId]
            )->fetch();

            $senderShares = $senderHolding === false ? 0 : (int) $senderHolding['shares_held'];
            if ($senderShares < $sharesCount) {
                throw new RuntimeException('The member does not hold enough shares to transfer.');
            }

            self::applyDelta($tenantId, $fromMemberId, $productId, -$sharesCount);
            self::applyDelta($tenantId, $toMemberId, $productId, $sharesCount);

            $outTxnId = self::writeLedger($tenantId, $fromMemberId, $productId, 'transfer_out', $sharesCount, 0, $toMemberId, $performedByUserId);
            $inTxnId = self::writeLedger($tenantId, $toMemberId, $productId, 'transfer_in', $sharesCount, 0, $fromMemberId, $performedByUserId);

            Database::commit();
            return ['out_txn_id' => $outTxnId, 'in_txn_id' => $inTxnId];
        } catch (\Throwable $e) {
            Database::rollBack();
            throw $e;
        }
    }

    /**
     * Throws unless the member is currently active.
     *
     * Deliberately reads the member row fresh rather than trusting anything the
     * caller passed in — the whole point is that the caller's information may be
     * stale by the time a manager approves.
     */
    private static function assertMemberActive(int $tenantId, int $memberId, string $message): void
    {
        $member = Database::raw(
            'SELECT status FROM members WHERE id = :id AND tenant_id = :tenant_id',
            ['id' => $memberId, 'tenant_id' => $tenantId]
        )->fetch();

        if ($member === false || $member['status'] !== 'active') {
            throw new RuntimeException($message);
        }
    }

    public static function sharesHeld(int $tenantId, int $memberId, int $productId): int
    {
        $row = Database::raw(
            'SELECT shares_held FROM member_shares
             WHERE tenant_id = :tenant_id AND member_id = :member_id AND product_id = :product_id',
            ['tenant_id' => $tenantId, 'member_id' => $memberId, 'product_id' => $productId]
        )->fetch();

        return $row === false ? 0 : (int) $row['shares_held'];
    }

    /**
     * Applies a signed delta to a member's holding, creating the holding
     * row if it doesn't exist yet. Assumes it's already inside a
     * transaction (callers open one). A negative resulting balance is
     * treated as a programming error — callers must verify sufficiency
     * before debiting (confirmTransfer does).
     */
    /**
     * Adjusts a member's holding of a share product by a delta (positive to
     * add, negative to remove), upserting the holding row. Public so dividend
     * capitalization can award shares through the same single code path that
     * every other share movement uses.
     */
    public static function applyDelta(int $tenantId, int $memberId, int $productId, int $delta): void
    {
        Database::raw(
            'INSERT INTO member_shares (tenant_id, member_id, product_id, shares_held)
             VALUES (:tenant_id, :member_id, :product_id, :delta)
             ON DUPLICATE KEY UPDATE shares_held = shares_held + :delta2',
            [
                'tenant_id' => $tenantId,
                'member_id' => $memberId,
                'product_id' => $productId,
                'delta' => max(0, $delta), // first-insert case: a debit on a non-existent holding is a bug, guarded above
                'delta2' => $delta,
            ]
        );
    }

    private static function writeLedger(
        int $tenantId,
        int $memberId,
        int $productId,
        string $type,
        int $sharesCount,
        int $amountMinor,
        ?int $counterpartyMemberId,
        int $performedByUserId
    ): int {
        Database::raw(
            'INSERT INTO share_transactions
                (tenant_id, member_id, product_id, uuid, type, shares_count, amount_minor, counterparty_member_id, performed_by)
             VALUES
                (:tenant_id, :member_id, :product_id, :uuid, :type, :shares_count, :amount_minor, :counterparty, :performed_by)',
            [
                'tenant_id' => $tenantId,
                'member_id' => $memberId,
                'product_id' => $productId,
                'uuid' => Uuid::v4(),
                'type' => $type,
                'shares_count' => $sharesCount,
                'amount_minor' => $amountMinor,
                'counterparty' => $counterpartyMemberId,
                'performed_by' => $performedByUserId,
            ]
        );

        return (int) Database::connection()->lastInsertId();
    }
}
