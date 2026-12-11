<?php

declare(strict_types=1);

namespace VexPay\OpenCart;

/**
 * The `vexpay_payment` rows, one per order. A row:
 * order_id, store_id, reference, attempt, session_id, checkout_url, payment_id, method,
 * status (VEX Pay's, ranked by the core), reported, closed, canceled, follow_up,
 * sync_failures, next_sync_at, alerted, last_checked_at, created_at, updated_at.
 */
interface Payments
{
    /** @return array<string, mixed>|null */
    public function find(int $orderId): ?array;

    /** @return array<string, mixed>|null */
    public function findByReference(string $reference): ?array;

    /** Insert, or replace the row of the same order (a new attempt). @param array<string, mixed> $row */
    public function save(array $row): void;

    /**
     * Write $after only if the row still holds $before's status and report, so a webhook and a
     * re-check racing on one order apply a change once.
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    public function claim(array $before, array $after): bool;

    /** @param array<string, mixed> $fields */
    public function update(int $orderId, array $fields): void;

    /**
     * Rows of a store to re-read: open and quiet since $quietBefore, or with a failed order update due by $now.
     *
     * @return list<array<string, mixed>>
     */
    public function due(int $storeId, string $quietBefore, string $now, int $limit): array;
}
