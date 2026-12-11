<?php

declare(strict_types=1);

namespace VexPay\OpenCart\Shell;

use VexPay\OpenCart\DbStore;

/**
 * OpenCart 4.0.2+ (4.1.x): routes use `extension/vexpay/payment/vexpay.<method>`, orders keep the
 * payment method as JSON in `payment_method` (code `vexpay.vexpay`), checkout's history change is
 * `model_checkout_order->addHistory()`.
 */
final class OpenCartStore extends DbStore
{
    public const BRANCH = '4';

    public const MIN_VERSION = '4.0.2.0';

    public const OTHER_BUILD = 'vexpay-oc3.ocmod.zip';

    public const EVENT_TRIGGER = 'catalog/model/checkout/order.addHistory/after';

    /** @param object|null $orderModel the catalog's model_checkout_order (null in the admin) */
    public function __construct(object $db, string $dbPrefix, private readonly ?object $orderModel = null, ?object $log = null)
    {
        parent::__construct($db, $dbPrefix, $log);
    }

    public static function route(string $method): string
    {
        return 'extension/vexpay/payment/vexpay' . ($method === '' ? '' : '.' . $method);
    }

    /** The settings page route in the admin, for links and the language file. */
    public static function languageRoute(): string
    {
        return 'extension/vexpay/payment/vexpay';
    }

    /** This build installs on this OpenCart version; null when it does, else the message naming the right build. */
    public static function versionProblem(string $version): ?string
    {
        if (version_compare($version, self::MIN_VERSION, '>=') && version_compare($version, '5.0.0.0', '<')) {
            return null;
        }

        return sprintf('Esta es la versión de VEX Pay para OpenCart 4.0.2 o posterior y tu tienda usa OpenCart %s. Desinstálala e instala %s.', $version, self::OTHER_BUILD);
    }

    public function addHistory(int $orderId, int $statusId, string $comment): void
    {
        if ($this->orderModel === null) {
            throw new \LogicException('Order history changes run in the store front.');
        }
        $this->orderModel->addHistory($orderId, $statusId, $comment, false);
    }

    protected function isVexPayOrder(array $row): bool
    {
        if (isset($row['payment_code']) && $row['payment_code'] === 'vexpay') {
            return true;
        }
        $method = isset($row['payment_method']) ? json_decode((string) $row['payment_method'], true) : null;

        return is_array($method) && is_string($method['code'] ?? null) && ($method['code'] === 'vexpay' || str_starts_with($method['code'], 'vexpay.'));
    }
}
