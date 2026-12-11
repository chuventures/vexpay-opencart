<?php
// VEX Pay for OpenCart 4.0.2+ — store front: the confirm button, the buyer's return, webhooks,
// the cron URL, the admin's re-check and the refund-note event.
// The logic is in system/library/vexpay (shared with the OpenCart 3 build and the shared PHP core).
namespace Opencart\Catalog\Controller\Extension\Vexpay\Payment;

require_once DIR_EXTENSION . 'vexpay/system/library/vexpay/src/autoload.php';

use VexPay\OpenCart\CheckoutError;
use VexPay\OpenCart\DbPayments;
use VexPay\OpenCart\Gateway;
use VexPay\OpenCart\Plugin;
use VexPay\OpenCart\Shell\OpenCartStore;

class Vexpay extends \Opencart\System\Engine\Controller
{
    private function gateway(): Gateway
    {
        $this->load->model('checkout/order');

        return new Gateway(new OpenCartStore($this->db, DB_PREFIX, $this->model_checkout_order, $this->log), new DbPayments($this->db, DB_PREFIX), Plugin::platform(VERSION), Plugin::apiBaseUrl());
    }

    private function link(string $route, array $args = []): string
    {
        $args = ['language' => $this->config->get('config_language')] + $args;

        return str_replace('&amp;', '&', $this->url->link($route, http_build_query($args)));
    }

    private function json(int $status, array $body): void
    {
        http_response_code($status);
        $this->response->addHeader('Content-Type: application/json');
        $this->response->addHeader('Cache-Control: no-store');
        $this->response->setOutput(json_encode($body));
    }

    /** The button under the payment method at checkout. */
    public function index(): string
    {
        $this->load->language(OpenCartStore::languageRoute());
        $data['language'] = $this->config->get('config_language');
        $data['confirm'] = $this->link(OpenCartStore::route('confirm'));

        return $this->load->view(OpenCartStore::route(''), $data);
    }

    /** Confirm: the order gets the pending status, then the buyer goes to VEX Pay's checkout. */
    public function confirm(): void
    {
        $this->load->language(OpenCartStore::languageRoute());
        $json = [];
        $orderId = (int) ($this->session->data['order_id'] ?? 0);
        $method = $this->session->data['payment_method']['code'] ?? '';
        if ($orderId === 0 || ($method !== 'vexpay.vexpay' && $method !== 'vexpay')) {
            $json['error'] = $this->language->get('error_order');
        } else {
            $this->load->model('checkout/order');
            $order = $this->model_checkout_order->getOrder($orderId);
            if (!$order) {
                $json['error'] = $this->language->get('error_order');
            } else {
                $gateway = $this->gateway();
                $storeId = (int) $order['store_id'];
                try {
                    $json['redirect'] = $gateway->startPayment([
                        'order_id' => $orderId,
                        'store_id' => $storeId,
                        'order_status_id' => (int) $order['order_status_id'],
                        'total' => (float) $this->currency->format((float) $order['total'], $order['currency_code'], (float) $order['currency_value'], false),
                        'currency' => (string) $order['currency_code'],
                        'description' => sprintf($this->language->get('text_description'), $orderId, $order['store_name']),
                    ], [
                        'success' => $this->link(OpenCartStore::route('back'), ['order_id' => $orderId, 'key' => $gateway->returnKey($storeId, $orderId)]),
                        'cancel' => $this->link('checkout/checkout'),
                    ]);
                } catch (CheckoutError $e) {
                    $json['error'] = $e->getMessage();
                }
            }
        }
        $this->response->addHeader('Content-Type: application/json');
        $this->response->setOutput(json_encode($json));
    }

    /** The buyer comes back from VEX Pay: re-read the order, then show where it stands. */
    public function back(): void
    {
        $this->load->language(OpenCartStore::languageRoute());
        $orderId = (int) ($this->request->get['order_id'] ?? 0);
        $gateway = $this->gateway();
        $this->load->model('checkout/order');
        $order = $orderId ? $this->model_checkout_order->getOrder($orderId) : null;
        if (!$order || !$gateway->isReturnKey((int) $order['store_id'], $orderId, (string) ($this->request->get['key'] ?? ''))) {
            $this->response->redirect($this->link('common/home'));

            return;
        }
        $row = $gateway->recheck($orderId);
        if ($row !== null && in_array($row['status'], ['FAILED', 'CANCELED'], true) && $row['closed']) {
            $this->session->data['error'] = $this->language->get('error_not_paid');
            $this->response->redirect($this->link('checkout/cart'));

            return;
        }
        // Paid, or still being confirmed: checkout's success page (the order history says which).
        $this->response->redirect($this->link('checkout/success'));
    }

    /** VEX Pay's signed payment.* webhooks. */
    public function webhook(): void
    {
        $raw = (string) file_get_contents('php://input');
        $signature = $_SERVER['HTTP_VEXPAY_SIGNATURE'] ?? null;
        $result = $this->gateway()->handleWebhook($raw, is_string($signature) ? $signature : null);
        $this->json($result['http'], $result['body']);
    }

    /** The cron URL (every 10 minutes): ?store_id=…&token=… */
    public function cron(): void
    {
        $result = $this->gateway()->runCron((int) ($this->request->get['store_id'] ?? 0), (string) ($this->request->get['token'] ?? ''));
        $this->json($result['http'], $result['body']);
    }

    /** The admin order page asks for one order to be re-read (signed like the buyer's return). */
    public function recheck(): void
    {
        $orderId = (int) ($this->request->get['order_id'] ?? 0);
        $gateway = $this->gateway();
        $this->load->model('checkout/order');
        $order = $orderId ? $this->model_checkout_order->getOrder($orderId) : null;
        if (!$order || !$gateway->isReturnKey((int) $order['store_id'], $orderId, (string) ($this->request->get['key'] ?? ''))) {
            $this->json(403, ['error' => 'Forbidden']);

            return;
        }
        $row = $gateway->recheck($orderId);
        $this->json(200, ['status' => $row['status'] ?? null]);
    }

    /** Event after catalog/model/checkout/order.addHistory: the refund note. Never calls VEX Pay. */
    public function eventOrderHistory(string &$route, array &$args, mixed &$output): void
    {
        $orderId = (int) ($args[0] ?? 0);
        $statusId = (int) ($args[1] ?? 0);
        if ($orderId > 0 && $statusId > 0) {
            $this->gateway()->refundNote($orderId, $statusId);
        }
    }
}
