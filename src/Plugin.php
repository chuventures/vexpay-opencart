<?php

declare(strict_types=1);

namespace VexPay\OpenCart;

/** Fixed facts about the extension. */
final class Plugin
{
    /** `sdk` in the VexPay-Client header. */
    public const NAME = 'vexpay-opencart';

    /** Keep in step with packages/vexpay/plugin-opencart/VERSION (a test checks). */
    public const VERSION = '1.0.3';

    /** Checkout references are `oc_<store id>_<order id>` (plus `-<n>` for a later attempt on the same order). */
    public const PREFIX = 'oc_';

    /** OpenCart's setting `code`; keys are `payment_vexpay_<name>`. */
    public const SETTING_CODE = 'payment_vexpay';

    public const CURRENCIES = ['USD', 'VES'];

    public const WEBHOOK_EVENTS = ['payment.pending', 'payment.completed', 'payment.failed', 'payment.canceled', 'payment.reversed'];

    /** The cron URL re-reads orders quiet for this long, at most BATCH per call. */
    public const QUIET_SECONDS = 600;

    public const BATCH = 50;

    /**
     * Where the extension calls VEX Pay. Always the public API for merchants; a developer can point a
     * test store at a local VEX Pay by defining VEXPAY_API_URL in OpenCart's config.php (docker/e2e.sh does).
     */
    public static function apiBaseUrl(): string
    {
        $url = defined('VEXPAY_API_URL') ? trim((string) constant('VEXPAY_API_URL')) : '';

        return $url !== '' ? rtrim($url, '/') : Core\Client::DEFAULT_BASE_URL;
    }

    /** @return array{name: string, version: string} the `app` of the VexPay-Client header */
    public static function platform(string $openCartVersion): array
    {
        return ['name' => 'opencart', 'version' => $openCartVersion];
    }
}
