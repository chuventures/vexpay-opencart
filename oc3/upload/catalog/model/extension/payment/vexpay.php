<?php
// VEX Pay for OpenCart 3.0.4+ — offers the payment method when it is on, has a key, the buyer's
// currency is USD or VES (as set) and the total is within the limits.
require_once DIR_SYSTEM . 'library/vexpay/src/autoload.php';

use VexPay\OpenCart\DbPayments;
use VexPay\OpenCart\Gateway;
use VexPay\OpenCart\Plugin;
use VexPay\OpenCart\Shell\OpenCartStore;

class ModelExtensionPaymentVexpay extends Model
{
    public function getMethod($address, $total)
    {
        $this->load->language(OpenCartStore::languageRoute());
        if ($this->cart->hasRecurringProducts()) {
            return [];
        }
        $gateway = new Gateway(new OpenCartStore($this->db, DB_PREFIX), new DbPayments($this->db, DB_PREFIX), Plugin::platform(VERSION), Plugin::apiBaseUrl());
        $storeId = (int) $this->config->get('config_store_id');
        $currency = (string) ($this->session->data['currency'] ?? $this->config->get('config_currency'));
        if (!$gateway->isAvailable($storeId, $currency, (float) $total)) {
            return [];
        }

        return [
            'code' => 'vexpay',
            'title' => (string) $gateway->settings($storeId)['title'],
            'terms' => '',
            'sort_order' => (int) $this->config->get('payment_vexpay_sort_order'),
        ];
    }
}
