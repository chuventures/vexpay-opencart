<?php

declare(strict_types=1);

namespace VexPay\OpenCart;

/** A store's settings: defaults, the admin form's validation, and what the page may show. */
final class Settings
{
    /** OpenCart's default order status ids (a fresh install); the merchant can map any. */
    public const DEFAULTS = [
        'status' => 0,
        'api_key' => '',
        'title' => 'VEX Pay',
        'currencies' => Plugin::CURRENCIES,
        'min_total' => '',
        'max_total' => '',
        'sort_order' => 0,
        'status_pending' => 1,
        'status_paid' => 2,
        'status_canceled' => 7,
        'status_failed' => 10,
        'status_refunded' => 11,
        'refund_note_statuses' => [11, 12],
        'cron_token' => '',
        'webhook_id' => '',
        'webhook_secret' => '',
        'webhook_key_hash' => '',
        'webhook_url' => '',
    ];

    /** Values only the extension writes; never taken from the form. */
    public const INTERNAL = ['cron_token', 'webhook_id', 'webhook_secret', 'webhook_key_hash', 'webhook_url'];

    public const STATUS_FIELDS = ['status_pending', 'status_paid', 'status_canceled', 'status_failed', 'status_refunded'];

    /** @param array<string, mixed> $stored @return array<string, mixed> */
    public static function withDefaults(array $stored): array
    {
        return $stored + self::DEFAULTS;
    }

    public static function keyMode(string $key): ?string
    {
        return match (true) {
            str_contains($key, '_test_') || str_starts_with($key, 'test_') => 'test',
            $key !== '' => 'live',
            default => null,
        };
    }

    /** `vxp_live_••••3f9a`: enough to recognise the key, never enough to use it. */
    public static function maskKey(string $key): string
    {
        if ($key === '') {
            return '';
        }
        $head = preg_match('/^([a-z]+_(?:live|test)_)/', $key, $m) === 1 ? $m[1] : '';

        return strlen($key) >= 16 ? $head . '••••' . substr($key, -4) : $head . '••••';
    }

    /**
     * The form's values merged over the stored settings. An empty key field keeps the stored key.
     *
     * @param array<string, mixed> $stored
     * @param array<string, mixed> $input  the POSTed fields, without the `payment_vexpay_` prefix
     *
     * @return array{values: array<string, mixed>, errors: array<string, string>}
     */
    public static function fromForm(array $stored, array $input): array
    {
        $values = self::withDefaults($stored);
        $errors = [];

        $key = trim((string) ($input['api_key'] ?? ''));
        if ($key !== '') {
            if (preg_match('/^[A-Za-z0-9_\-]{10,200}$/', $key) !== 1) {
                $errors['api_key'] = 'La clave de API no tiene el formato de una clave de VEX Pay.';
            } else {
                $values['api_key'] = $key;
            }
        }

        $values['status'] = !empty($input['status']) ? 1 : 0;
        if ($values['status'] === 1 && $values['api_key'] === '' && !isset($errors['api_key'])) {
            $errors['api_key'] = 'Para activar VEX Pay necesitas una clave de API.';
        }

        $title = trim(strip_tags((string) ($input['title'] ?? $values['title'])));
        if ($title === '' || mb_strlen($title) > 64) {
            $errors['title'] = 'El nombre del método debe tener entre 1 y 64 caracteres.';
        } else {
            $values['title'] = $title;
        }

        $currencies = array_values(array_intersect(Plugin::CURRENCIES, array_map('strtoupper', (array) ($input['currencies'] ?? []))));
        if ($currencies === []) {
            $errors['currencies'] = 'Elige al menos una moneda: USD o VES.';
        } else {
            $values['currencies'] = $currencies;
        }

        foreach (['min_total', 'max_total'] as $field) {
            $raw = trim(str_replace(',', '.', (string) ($input[$field] ?? '')));
            if ($raw === '') {
                $values[$field] = '';
            } elseif (!is_numeric($raw) || (float) $raw < 0) {
                $errors[$field] = 'Escribe un monto mayor o igual a 0, o déjalo vacío.';
            } else {
                $values[$field] = $raw;
            }
        }
        if (!isset($errors['min_total']) && !isset($errors['max_total']) &&$values['min_total'] !== '' && $values['max_total'] !== '' && (float) $values['min_total'] > (float) $values['max_total']) {
            $errors['max_total'] = 'El máximo debe ser mayor o igual al mínimo.';
        }

        foreach (self::STATUS_FIELDS as $field) {
            if (isset($input[$field]) && (int) $input[$field] > 0) {
                $values[$field] = (int) $input[$field];
            }
        }
        // The forms send a hidden 0 so that unticking every box still arrives; absent means "keep".
        if (array_key_exists('refund_note_statuses', $input)) {
            $values['refund_note_statuses'] = array_values(array_unique(array_filter(array_map('intval', (array) ($input['refund_note_statuses'] ?? [])), static fn (int $id): bool => $id > 0)));
        }
        $values['sort_order'] = (int) ($input['sort_order'] ?? 0);

        return ['values' => $values, 'errors' => $errors];
    }

    /**
     * What the settings page may show: the key and the secret are masked or left out.
     *
     * @param array<string, mixed> $stored
     *
     * @return array<string, mixed>
     */
    public static function forView(array $stored): array
    {
        $s = self::withDefaults($stored);
        $view = $s;
        unset($view['api_key'], $view['webhook_secret'], $view['webhook_key_hash']);
        $view['api_key_masked'] = self::maskKey((string) $s['api_key']);
        $view['api_key_mode'] = self::keyMode((string) $s['api_key']);
        $view['webhook_registered'] = $s['webhook_id'] !== '' && $s['webhook_secret'] !== '';

        return $view;
    }
}
