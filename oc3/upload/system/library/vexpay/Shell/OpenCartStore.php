<?php

declare(strict_types=1);

namespace VexPay\OpenCart\Shell;

use VexPay\OpenCart\DbStore;

/**
 * OpenCart 3.0.4+ (3.0.5.x): routes use `extension/payment/vexpay/<method>`, orders keep the
 * payment method in `payment_code` (`vexpay`), checkout's history change is
 * `model_checkout_order->addOrderHistory()`.
 */
final class OpenCartStore extends DbStore
{
    public const BRANCH = '3';

    public const MIN_VERSION = '3.0.4.0';

    public const OTHER_BUILD = 'vexpay.ocmod.zip';

    public const EVENT_TRIGGER = 'catalog/model/checkout/order/addOrderHistory/after';

    /** @param object|null $orderModel the catalog's model_checkout_order (null in the admin) */
    public function __construct(object $db, string $dbPrefix, private readonly ?object $orderModel = null, ?object $log = null)
    {
        parent::__construct($db, $dbPrefix, $log);
    }

    public static function route(string $method): string
    {
        return 'extension/payment/vexpay' . ($method === '' ? '' : '/' . $method);
    }

    public static function languageRoute(): string
    {
        return 'extension/payment/vexpay';
    }

    /** This build installs on this OpenCart version; null when it does, else the message naming the right build. */
    public static function versionProblem(string $version): ?string
    {
        if (version_compare($version, self::MIN_VERSION, '>=') && version_compare($version, '4.0.0.0', '<')) {
            return null;
        }

        return sprintf('Esta es la versión de VEX Pay para OpenCart 3.0.4 o posterior y tu tienda usa OpenCart %s. Desinstálala e instala %s.', $version, self::OTHER_BUILD);
    }

    public function addHistory(int $orderId, int $statusId, string $comment): void
    {
        if ($this->orderModel === null) {
            throw new \LogicException('Order history changes run in the store front.');
        }
        $this->orderModel->addOrderHistory($orderId, $statusId, $comment, false);
    }

    protected function isVexPayOrder(array $row): bool
    {
        return ($row['payment_code'] ?? null) === 'vexpay';
    }
}
