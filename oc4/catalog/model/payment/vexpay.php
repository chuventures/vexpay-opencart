<?php
// VEX Pay for OpenCart 4.0.2+ — offers the payment method when it is on, has a key, the buyer's
// currency is USD or VES (as set) and the cart total is within the limits.
namespace Opencart\Catalog\Model\Extension\Vexpay\Payment;

require_once DIR_EXTENSION . 'vexpay/system/library/vexpay/src/autoload.php';

use VexPay\OpenCart\DbPayments;
use VexPay\OpenCart\Gateway;
use VexPay\OpenCart\Plugin;
use VexPay\OpenCart\Shell\OpenCartStore;

class Vexpay extends \Opencart\System\Engine\Model
{
    public function getMethods(array $address = []): array
    {
        $this->load->language(OpenCartStore::languageRoute());
        if ($this->cart->hasSubscription()) {
            return [];
        }
        $gateway = new Gateway(new OpenCartStore($this->db, DB_PREFIX), new DbPayments($this->db, DB_PREFIX), Plugin::platform(VERSION), Plugin::apiBaseUrl());
        $storeId = (int) $this->config->get('config_store_id');
        $currency = (string) ($this->session->data['currency'] ?? $this->config->get('config_currency'));
        if (!$gateway->isAvailable($storeId, $currency, (float) $this->cart->getTotal())) {
            return [];
        }
        $title = (string) $gateway->settings($storeId)['title'];

        return [
            'code' => 'vexpay',
            'name' => $title,
            'option' => ['vexpay' => ['code' => 'vexpay.vexpay', 'name' => $title]],
            'sort_order' => (int) $this->config->get('payment_vexpay_sort_order'),
        ];
    }
}
