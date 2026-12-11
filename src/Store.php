<?php

declare(strict_types=1);

namespace VexPay\OpenCart;

/** What the shell logic needs from OpenCart. One implementation per build (Shell\OpenCartStore over DbStore). */
interface Store
{
    /** @return array<string, mixed> the store's VEX Pay settings, keys without the `payment_vexpay_` prefix */
    public function settings(int $storeId): array;

    /** @param array<string, mixed> $values every setting, keys without the prefix */
    public function saveSettings(int $storeId, array $values): void;

    /** @return array{order_id: int, store_id: int, order_status_id: int, is_vexpay: bool}|null */
    public function order(int $orderId): ?array;

    /** A full OpenCart history change (stock, emails, the order status), as checkout does it. */
    public function addHistory(int $orderId, int $statusId, string $comment): void;

    /** Only a history line, with no other effect (used inside OpenCart's own history events). */
    public function addNote(int $orderId, int $statusId, string $comment): void;

    /** A line in OpenCart's error log. Never pass a key or a secret. */
    public function log(string $message): void;
}
