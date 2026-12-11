<?php

// Copied from packages/vexpay/plugin-php-core 1.1.0 by packages/vexpay/commerce-core/scripts/copy-core.mjs. Do not edit here: change the core and copy again.

declare(strict_types=1);

namespace VexPay\OpenCart\Core;

/**
 * The default HTTP transport for Client, over cURL. Platforms with their own HTTP client pass that
 * instead; WordPress plugins copy the core without this file (copy-core.mjs --without CurlTransport.php).
 */
final class CurlTransport
{
    /**
     * @param array<string, string> $headers
     *
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    public function __invoke(string $method, string $url, array $headers, ?string $body): array
    {
        $out = [];
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$out): int {
                $pair = explode(':', $line, 2);
                if (count($pair) === 2) {
                    $out[strtolower(trim($pair[0]))] = trim($pair[1]);
                }

                return strlen($line);
            },
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $result = curl_exec($ch);
        if ($result === false) {
            $error = curl_error($ch);

            throw ApiError::connection('Could not reach VEX Pay: ' . $error);
        }
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);

        return ['status' => $status, 'headers' => $out, 'body' => (string) $result];
    }
}
