<?php

declare(strict_types=1);

namespace VexPay\OpenCart;

/**
 * The admin asks the store front to re-check one order. Only the store front can change an order
 * the way checkout does (OpenCart's history model lives there), so the admin order page calls the
 * front's signed re-check URL, as OpenCart's own admin does with its API. Failures are silent: the
 * cron URL and the buyer's return catch the order later.
 */
final class Loopback
{
    /** @return array<string, mixed>|null the front's answer */
    public static function get(string $url, int $timeoutSeconds = 8): ?array
    {
        if (!function_exists('curl_init')) {
            return null;
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => $timeoutSeconds,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
        ]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if (!is_string($body) || $status !== 200) {
            return null;
        }
        $decoded = json_decode($body, true);

        return is_array($decoded) ? $decoded : null;
    }
}
