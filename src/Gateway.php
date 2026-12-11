<?php

declare(strict_types=1);

namespace VexPay\OpenCart;

use VexPay\OpenCart\Core\ApiError;
use VexPay\OpenCart\Core\Client;
use VexPay\OpenCart\Core\Contract;
use VexPay\OpenCart\Core\Webhook;

/**
 * Everything the OpenCart controllers of both builds do, without OpenCart. The rules (status order,
 * what to report, signatures, references, retries) come from the shared core; this class only maps
 * its decisions onto OpenCart orders.
 */
final class Gateway
{
    /** @var callable(): int */
    private $clock;

    /** @var (callable(string, string, array<string, string>, ?string): array{status: int, headers: array<string, string>, body: string})|null */
    private $transport;

    /**
     * @param array{name: string, version?: string} $platform Plugin::platform(VERSION)
     * @param (callable(): int)|null $clock unix time, for tests
     * @param callable|null $transport the core client's transport, for tests
     */
    public function __construct(
        private readonly Store $store,
        private readonly Payments $payments,
        private readonly array $platform,
        private readonly string $baseUrl = Client::DEFAULT_BASE_URL,
        ?callable $clock = null,
        ?callable $transport = null,
    ) {
        $this->clock = $clock ?? time(...);
        $this->transport = $transport;
    }

    public function client(string $apiKey): Client
    {
        return new Client($apiKey, Plugin::NAME, Plugin::VERSION, $this->platform, $this->baseUrl, $this->transport);
    }

    /** @return array<string, mixed> */
    public function settings(int $storeId): array
    {
        return Settings::withDefaults($this->store->settings($storeId));
    }

    // ---- Settings --------------------------------------------------------------------------

    /**
     * Validates the form, checks a new key with VEX Pay, registers or updates the store's webhook
     * endpoint (not for a local or http store URL), and saves. Nothing is saved when there is an error.
     *
     * @param array<string, mixed> $input POSTed fields without the `payment_vexpay_` prefix
     *
     * @return array{ok: bool, errors: array<string, string>, notices: list<string>}
     */
    public function saveSettings(int $storeId, array $input, string $webhookUrl): array
    {
        $stored = $this->settings($storeId);
        ['values' => $values, 'errors' => $errors] = Settings::fromForm($stored, $input);
        $notices = [];
        if ($errors !== []) {
            return ['ok' => false, 'errors' => $errors, 'notices' => []];
        }

        $key = (string) $values['api_key'];
        $keyHash = $key === '' ? '' : hash('sha256', $key);
        if ($key !== '' && $key !== $stored['api_key']) {
            $problem = $this->checkKey($key);
            if ($problem !== null) {
                return ['ok' => false, 'errors' => ['api_key' => $problem], 'notices' => []];
            }
        }

        if ($values['cron_token'] === '') {
            $values['cron_token'] = bin2hex(random_bytes(16));
        }

        if ($key !== '') {
            if (!self::isPublicUrl($webhookUrl)) {
                $notices[] = 'No registramos el webhook porque la tienda no tiene una dirección pública con https. Los pedidos se actualizan igual cuando el comprador vuelve, cuando abres el pedido y con la URL de cron.';
            } elseif ($values['webhook_id'] !== '' && $values['webhook_key_hash'] === $keyHash) {
                if ($values['webhook_url'] !== $webhookUrl) {
                    try {
                        $this->client($key)->updateWebhookEndpoint((string) $values['webhook_id'], ['url' => $webhookUrl, 'events' => Plugin::WEBHOOK_EVENTS]);
                        $values['webhook_url'] = $webhookUrl;
                    } catch (ApiError $e) {
                        $notices[] = 'No pudimos actualizar el webhook en VEX Pay (' . $e->getMessage() . '). Guarda de nuevo en unos minutos.';
                    }
                }
            } else {
                try {
                    $endpoint = $this->client($key)->createWebhookEndpoint([
                        'url' => $webhookUrl,
                        'events' => Plugin::WEBHOOK_EVENTS,
                        'description' => 'OpenCart (tienda ' . $storeId . ')',
                    ], 'oc_wh_' . $storeId . '_' . substr($keyHash, 0, 16));
                    $secret = is_string($endpoint['secret'] ?? null) ? $endpoint['secret'] : '';
                    if (!is_string($endpoint['id'] ?? null) || $secret === '') {
                        throw ApiError::connection('VEX Pay no devolvió el secreto del webhook.');
                    }
                    $values['webhook_id'] = $endpoint['id'];
                    $values['webhook_secret'] = $secret;
                    $values['webhook_key_hash'] = $keyHash;
                    $values['webhook_url'] = $webhookUrl;
                } catch (ApiError $e) {
                    $notices[] = 'Guardamos tu configuración, pero no pudimos registrar el webhook en VEX Pay (' . $e->getMessage() . '). Guarda de nuevo en unos minutos.';
                }
            }
        }

        $this->store->saveSettings($storeId, $values);

        return ['ok' => true, 'errors' => [], 'notices' => $notices];
    }

    /** null when VEX Pay accepts the key, else the message to show. */
    private function checkKey(string $key): ?string
    {
        try {
            // An id that never exists: a valid key gets 404, a refused key 401 or 403.
            $this->client($key)->getCheckoutSession('cs_vexpay_opencart_key_check');

            return null;
        } catch (ApiError $e) {
            return match (true) {
                $e->status === 404 => null,
                $e->status === 401 || $e->status === 403 => 'VEX Pay no aceptó esta clave de API. Cópiala de nuevo desde tu portal de VEX Pay (Desarrolladores > Claves de API).',
                default => 'No pudimos comprobar la clave con VEX Pay. Intenta de nuevo en unos minutos.',
            };
        }
    }

    /** A webhook needs an https URL that VEX Pay can reach: not localhost, a private IP or a .local/.test name. */
    public static function isPublicUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || !isset($parts['host'])) {
            return false;
        }
        $host = strtolower(trim($parts['host'], '[]'));
        if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local') || str_ends_with($host, '.test') || str_ends_with($host, '.internal')) {
            return false;
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
        }

        return str_contains($host, '.');
    }

    // ---- Checkout --------------------------------------------------------------------------

    /** VEX Pay is offered when it is on, has a key, the currency is offered and the total is within the limits. */
    public function isAvailable(int $storeId, string $currency, ?float $total = null): bool
    {
        $s = $this->settings($storeId);
        if ((int) $s['status'] !== 1 || $s['api_key'] === '' || !in_array(strtoupper($currency), (array) $s['currencies'], true)) {
            return false;
        }
        if ($total !== null) {
            if ($s['min_total'] !== '' && $total < (float) $s['min_total']) {
                return false;
            }
            if ($s['max_total'] !== '' && (float) $s['max_total'] > 0 && $total > (float) $s['max_total']) {
                return false;
            }
        }

        return true;
    }

    /**
     * Gives the order the pending status (when it has none yet), creates or reuses its checkout
     * session and returns the hosted checkout URL.
     *
     * @param array{order_id: int, store_id: int, order_status_id: int, total: float, currency: string, description?: string} $order
     *        total in the order's currency
     * @param array{success: string, cancel: string} $urls
     *
     * @throws CheckoutError
     */
    public function startPayment(array $order, array $urls): string
    {
        $orderId = (int) $order['order_id'];
        $storeId = (int) $order['store_id'];
        $currency = strtoupper((string) $order['currency']);
        if (!$this->isAvailable($storeId, $currency)) {
            throw new CheckoutError(Texts::unavailable());
        }
        $s = $this->settings($storeId);

        $amount = round((float) $order['total'], 2);
        $row = $this->payments->find($orderId);
        $replace = false;
        if ($row !== null && $row['store_id'] === $storeId && !$row['closed'] && $row['session_id'] !== null && $row['checkout_url'] !== null) {
            $open = $this->sessionStillFits($row, $s, $currency, $amount);
            if ($open === true) {
                return $row['checkout_url'];
            }
            // The buyer changed the cart (OpenCart 4 keeps the order number), or the session closed.
            $row = $this->payments->find($orderId) ?? $row;
            $replace = !$row['closed'];
        }
        if ($row !== null && in_array($row['status'], ['COMPLETED', 'UNDERPAID', 'REVERSED'], true)) {
            throw new CheckoutError(Texts::alreadyPaid());
        }
        $attempt = $row === null ? 1 : $row['attempt'] + (($row['closed'] || $replace) ? 1 : 0);
        $built = Contract::buildReference(Plugin::PREFIX, $storeId . '_' . $orderId . ($attempt > 1 ? '-' . $attempt : ''));
        if (!isset($built['reference'])) {
            // Never truncated: a cut reference could match another order.
            $this->store->log(sprintf('pedido #%d: no se pudo crear la referencia (%s).', $orderId, $built['error']));

            throw new CheckoutError(Texts::referenceTooLong());
        }
        $reference = $built['reference'];

        if ((int) $order['order_status_id'] === 0) {
            $this->store->addHistory($orderId, (int) $s['status_pending'], Texts::pending());
        }

        $params = [
            $currency === 'VES' ? 'amountVes' : 'amountUsd' => $amount,
            'description' => mb_substr((string) ($order['description'] ?? ('Pedido #' . $orderId)), 0, 200),
            'reference' => $reference,
            'successUrl' => $urls['success'],
            'cancelUrl' => $urls['cancel'],
            'metadata' => ['platform' => 'opencart', 'storeId' => (string) $storeId, 'orderId' => (string) $orderId],
        ];
        try {
            $session = $this->client((string) $s['api_key'])->createCheckoutSession($params, self::idempotencyKey($reference, $currency, $amount, $s));
        } catch (ApiError $e) {
            $this->store->log(sprintf('pedido #%d: VEX Pay no abrió el checkout (%s, HTTP %d).', $orderId, $e->errorClass, $e->status));

            throw new CheckoutError(Texts::checkoutError(), 0, $e);
        }
        if (!is_string($session['id'] ?? null) || !is_string($session['url'] ?? null)) {
            throw new CheckoutError(Texts::checkoutError());
        }

        $now = $this->stamp();
        $this->payments->save([
            'order_id' => $orderId,
            'store_id' => $storeId,
            'reference' => $reference,
            'attempt' => $attempt,
            'session_id' => $session['id'],
            'checkout_url' => $session['url'],
            'payment_id' => null,
            'method' => null,
            'status' => null,
            // The order already holds the pending status: that report is done.
            'reported' => 'pending',
            'closed' => false,
            'canceled' => false,
            'follow_up' => null,
            'sync_failures' => 0,
            'next_sync_at' => null,
            'alerted' => false,
            'last_checked_at' => $now,
            'created_at' => $row['created_at'] ?? $now,
            'updated_at' => $now,
        ]);

        return $session['url'];
    }

    /**
     * The Idempotency-Key of a session: the reference plus a hash of this store's secret and the amount, so a
     * retry of the same attempt gets the same session back, while another OpenCart with the same order number
     * on the same VEX Pay key (a reinstall, a staging copy) or a changed total never gets someone else's.
     *
     * @param array<string, mixed> $s
     */
    public static function idempotencyKey(string $reference, string $currency, float $amount, array $s): string
    {
        return $reference . '-' . substr(hash_hmac('sha256', $currency . '|' . number_format($amount, 2, '.', ''), (string) $s['cron_token']), 0, 12);
    }

    /**
     * Whether the stored, still open session can be sent to the buyer again: VEX Pay still has it open
     * for this amount and currency. A session that is no longer open is re-read into the row first (so a
     * paid order is never charged twice). When VEX Pay can't be reached the stored session is reused.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $s
     */
    private function sessionStillFits(array $row, array $s, string $currency, float $amount): bool
    {
        try {
            $session = $this->client((string) $s['api_key'])->getCheckoutSession((string) $row['session_id']);
        } catch (ApiError $e) {
            return $e->status !== 404;
        }
        if (($session['status'] ?? 'open') !== 'open' || (is_string($session['paymentId'] ?? null) && $session['paymentId'] !== '')) {
            $this->reconcile($row);

            return false;
        }
        $field = $currency === 'VES' ? 'amountVes' : 'amountUsd';

        return isset($session[$field]) && is_numeric($session[$field]) && abs((float) $session[$field] - $amount) < 0.005;
    }

    /** The signed key in the buyer's return URL, so only that link re-reads that order. */
    public function returnKey(int $storeId, int $orderId): string
    {
        return substr(hash_hmac('sha256', 'return:' . $orderId, (string) $this->settings($storeId)['cron_token']), 0, 32);
    }

    public function isReturnKey(int $storeId, int $orderId, string $key): bool
    {
        return $key !== '' && (string) $this->settings($storeId)['cron_token'] !== '' && hash_equals($this->returnKey($storeId, $orderId), $key);
    }

    // ---- Following the payment --------------------------------------------------------------

    /**
     * One webhook delivery, in the contract's order: bad JSON 400, not ours or unknown 200,
     * bad signature 401, else applied once.
     *
     * @return array{http: int, body: array<string, mixed>}
     */
    public function handleWebhook(string $rawBody, ?string $signature): array
    {
        $result = Webhook::decide($rawBody, $signature, function (string $reference) use ($rawBody): ?array {
            $row = $this->payments->findByReference($reference);
            if ($row === null || !self::sameSession($rawBody, $row)) {
                return null;
            }
            $s = $this->settings($row['store_id']);
            $attempt = ['secret' => $s['webhook_secret'] !== '' ? (string) $s['webhook_secret'] : null, 'stored' => self::stored($row)];
            if ($row['closed']) {
                $attempt['sessionClosed'] = true;
            }

            return $attempt;
        }, ['prefixes' => [Plugin::PREFIX], 'now' => ($this->clock)()]);

        if ($result['outcome'] === 'applied') {
            $row = $this->payments->findByReference($result['reference']);
            $data = json_decode($rawBody, true)['data'] ?? [];
            if ($row !== null) {
                $this->apply($row, $result['decision'], [
                    'payment_id' => is_string($data['paymentId'] ?? null) ? $data['paymentId'] : null,
                    'method' => is_string($data['method'] ?? null) ? $data['method'] : null,
                ]);
            }
        }

        return ['http' => $result['http'], 'body' => $result['body']];
    }

    /**
     * An event for this reference but another checkout session (another OpenCart with the same order
     * number on the same VEX Pay account) is not ours.
     *
     * @param array<string, mixed> $row
     */
    private static function sameSession(string $rawBody, array $row): bool
    {
        $data = json_decode($rawBody, true)['data'] ?? null;
        $id = is_array($data) && is_array($data['checkoutSession'] ?? null) ? ($data['checkoutSession']['id'] ?? null) : null;

        return !is_string($id) || $row['session_id'] === null || $id === $row['session_id'];
    }

    /**
     * Re-reads one order from VEX Pay (the buyer's return, an admin opening the order) and applies
     * any change. Never marks an order paid by itself: only VEX Pay's answer does.
     *
     * @return array<string, mixed>|null the row after the check
     */
    public function recheck(int $orderId): ?array
    {
        $row = $this->payments->find($orderId);
        if ($row === null) {
            return null;
        }
        $this->reconcile($row);

        return $this->payments->find($orderId);
    }

    /**
     * The cron URL: with the store's token, re-reads up to 50 of its VEX Pay orders that have been
     * quiet for 10 minutes (and failed order updates that are due). A wrong token gets 403.
     *
     * @return array{http: int, body: array<string, mixed>}
     */
    public function runCron(int $storeId, string $token): array
    {
        $expected = (string) $this->settings($storeId)['cron_token'];
        if ($expected === '' || $token === '' || !hash_equals($expected, $token)) {
            return ['http' => 403, 'body' => ['error' => 'Forbidden']];
        }
        $now = ($this->clock)();
        $rows = $this->payments->due($storeId, gmdate('Y-m-d H:i:s', $now - Plugin::QUIET_SECONDS), gmdate('Y-m-d H:i:s', $now), Plugin::BATCH);
        foreach ($rows as $row) {
            $this->reconcile($row);
        }

        return ['http' => 200, 'body' => ['checked' => count($rows)]];
    }

    /**
     * OpenCart's history event: when a VEX Pay order moves to one of the "refund note" statuses,
     * add the note that the money goes back by hand. Never calls VEX Pay.
     */
    public function refundNote(int $orderId, int $newStatusId): bool
    {
        $row = $this->payments->find($orderId);
        if ($row === null || $row['status'] === 'REVERSED') {
            return false;
        }
        $s = $this->settings($row['store_id']);
        if (!in_array($newStatusId, array_map('intval', (array) $s['refund_note_statuses']), true)) {
            return false;
        }
        $this->store->addNote($orderId, $newStatusId, Texts::refundNote());

        return true;
    }

    /** @param array<string, mixed> $row */
    private function reconcile(array $row): void
    {
        $s = $this->settings($row['store_id']);
        if ($row['session_id'] === null || $s['api_key'] === '') {
            return;
        }
        try {
            $client = $this->client((string) $s['api_key']);
            $session = $client->getCheckoutSession((string) $row['session_id']);
            $paymentId = is_string($session['paymentId'] ?? null) && $session['paymentId'] !== '' ? $session['paymentId'] : null;
            $payment = $paymentId !== null ? $client->getPayment($paymentId) : null;
        } catch (ApiError $e) {
            $this->store->log(sprintf('pedido #%d: no se pudo leer el pago en VEX Pay (%s, HTTP %d).', $row['order_id'], $e->errorClass, $e->status));
            $this->payments->update($row['order_id'], ['last_checked_at' => $this->stamp(), 'updated_at' => $this->stamp()]);

            return;
        }
        $observation = self::observe($session, $payment);
        if ($observation === null) {
            $this->payments->update($row['order_id'], ['last_checked_at' => $this->stamp(), 'updated_at' => $this->stamp()]);

            return;
        }
        $this->apply($row, Contract::decideUpdate(self::stored($row), $observation), [
            'payment_id' => $paymentId,
            'method' => is_string($payment['method'] ?? null) ? $payment['method'] : null,
        ]);
    }

    /**
     * What a read of the session (and its latest payment) tells: the contract's observation, or
     * null while the session is open with no payment yet.
     *
     * @param array<string, mixed> $session
     * @param array<string, mixed>|null $payment
     *
     * @return array<string, mixed>|null
     */
    public static function observe(array $session, ?array $payment): ?array
    {
        $sessionStatus = (string) ($session['status'] ?? '');
        $sessionClosed = in_array($sessionStatus, ['paid', 'expired', 'canceled'], true);
        if ($payment !== null && is_string($payment['status'] ?? null) && $payment['status'] !== '') {
            $obs = ['status' => $payment['status'], 'sessionClosed' => $sessionClosed];
            if (($payment['underpaid'] ?? null) === true) {
                $obs['underpaid'] = true;
            }
            if (is_string($payment['cancelReason'] ?? null)) {
                $obs['cancelReason'] = $payment['cancelReason'];
            }

            return $obs;
        }

        return match ($sessionStatus) {
            'expired' => ['status' => 'EXPIRED'],
            'canceled' => ['status' => 'CANCELED', 'sessionClosed' => true],
            default => null,
        };
    }

    /**
     * Applies a core decision once: claims the row, then changes the OpenCart order. A failed order
     * change is retried by the cron URL on the core's backoff, and logged once when it gives up.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $decision
     * @param array{payment_id: ?string, method: ?string} $details
     */
    private function apply(array $row, array $decision, array $details): void
    {
        $now = $this->stamp();
        if (!$decision['apply']) {
            $this->payments->update($row['order_id'], ['last_checked_at' => $now]);

            return;
        }
        $next = Contract::nextState(self::stored($row), $decision, true);
        $newFollowUp = $decision['followUp'] !== null && $decision['followUp'] !== $row['follow_up'] ? $decision['followUp'] : null;
        $after = [
            'status' => $next['status'],
            'reported' => $next['reported'],
            'closed' => $next['closed'],
            'follow_up' => $next['followUp'],
            'payment_id' => $details['payment_id'] ?? $row['payment_id'],
            'method' => $details['method'] ?? $row['method'],
            'last_checked_at' => $now,
            'updated_at' => $now,
        ];
        if (!$this->payments->claim($row, $after)) {
            return;
        }
        if ($decision['report'] === null && $newFollowUp === null) {
            return;
        }

        try {
            $this->changeOrder($row['order_id'], $decision['report'], $newFollowUp, $after['payment_id'], $after['method'], $this->settings($row['store_id']));
            if ($row['sync_failures'] > 0) {
                $this->payments->update($row['order_id'], ['sync_failures' => 0, 'next_sync_at' => null, 'alerted' => false]);
            }
        } catch (\Throwable $e) {
            $failures = $row['sync_failures'] + 1;
            $retry = Contract::decideRetry($failures, (bool) $row['alerted']);
            $this->payments->update($row['order_id'], [
                // Not reported: the next check decides the same report again.
                'reported' => $row['reported'],
                'follow_up' => $row['follow_up'],
                'sync_failures' => $failures,
                'next_sync_at' => $retry['retryInMs'] !== null ? gmdate('Y-m-d H:i:s', ($this->clock)() + intdiv($retry['retryInMs'], 1000)) : null,
                'alerted' => $row['alerted'] || $retry['alert'],
            ]);
            if ($retry['alert']) {
                $this->store->log(sprintf('pedido #%d: no se pudo actualizar después de %d intentos. Revisa el pedido y el pago en tu portal de VEX Pay.', $row['order_id'], $failures));
            }
        }
    }

    /** @param array<string, mixed> $s */
    private function changeOrder(int $orderId, ?string $report, ?string $followUp, ?string $paymentId, ?string $method, array $s): void
    {
        $order = $this->store->order($orderId);
        if ($order === null) {
            return;
        }
        switch ($report) {
            case 'pending':
                if ($order['order_status_id'] === 0) {
                    $this->store->addHistory($orderId, (int) $s['status_pending'], Texts::pending());
                }
                break;
            case 'paid':
                $this->store->addHistory($orderId, (int) $s['status_paid'], Texts::paid($paymentId, $method));
                break;
            case 'failed':
                $this->store->addHistory($orderId, (int) $s['status_canceled'], Texts::failed());
                break;
            case 'refunded':
                $this->store->addHistory($orderId, (int) $s['status_refunded'], Texts::reversed());
                break;
        }
        if ($followUp === 'underpaid') {
            $this->store->addHistory($orderId, (int) $s['status_failed'], Texts::underpaid($paymentId));
        } elseif ($followUp === 'paid_after_cancel') {
            $this->store->addNote($orderId, $order['order_status_id'], Texts::paidAfterCancel($paymentId));
        }
    }

    /** @param array<string, mixed> $row @return array<string, mixed> the contract's stored attempt */
    private static function stored(array $row): array
    {
        return [
            'status' => $row['status'],
            'reported' => $row['reported'] ?? 'none',
            'closed' => (bool) $row['closed'],
            'canceled' => (bool) $row['canceled'],
            'followUp' => $row['follow_up'],
        ];
    }

    private function stamp(): string
    {
        return gmdate('Y-m-d H:i:s', ($this->clock)());
    }
}
