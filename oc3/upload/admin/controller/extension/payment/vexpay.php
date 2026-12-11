<?php
// VEX Pay for OpenCart 3.0.4+ — admin: settings per store, install/uninstall, the order page re-check.
// The logic is in system/library/vexpay (shared with the OpenCart 4 build and the shared PHP core).
require_once DIR_SYSTEM . 'library/vexpay/src/autoload.php';

use VexPay\OpenCart\DbPayments;
use VexPay\OpenCart\Gateway;
use VexPay\OpenCart\Loopback;
use VexPay\OpenCart\Plugin;
use VexPay\OpenCart\Settings;
use VexPay\OpenCart\Shell\OpenCartStore;

class ControllerExtensionPaymentVexpay extends Controller
{
    private function gateway(): Gateway
    {
        return new Gateway(new OpenCartStore($this->db, DB_PREFIX, null, $this->log), new DbPayments($this->db, DB_PREFIX), Plugin::platform(VERSION), Plugin::apiBaseUrl());
    }

    private function storeId(): int
    {
        return isset($this->request->get['store_id']) ? (int) $this->request->get['store_id'] : (int) ($this->request->post['store_id'] ?? 0);
    }

    /** The store front's base URL (https when the store has it). */
    private function storeUrl(int $storeId): string
    {
        if ($storeId === 0) {
            return defined('HTTPS_CATALOG') && HTTPS_CATALOG ? HTTPS_CATALOG : HTTP_CATALOG;
        }
        $query = $this->db->query('SELECT `url`, `ssl` FROM `' . DB_PREFIX . 'store` WHERE `store_id` = ' . $storeId);
        if (!$query->num_rows) {
            return HTTP_CATALOG;
        }

        return (string) ($query->row['ssl'] ?: $query->row['url']);
    }

    private function frontUrl(int $storeId, string $method, array $args = []): string
    {
        return rtrim($this->storeUrl($storeId), '/') . '/index.php?' . http_build_query(['route' => OpenCartStore::route($method)] + $args);
    }

    public function index()
    {
        $this->load->language(OpenCartStore::languageRoute());
        $this->document->setTitle($this->language->get('heading_title'));
        $token = 'user_token=' . $this->session->data['user_token'];
        $storeId = $this->storeId();
        $gateway = $this->gateway();
        $data = [];

        if ($this->request->server['REQUEST_METHOD'] === 'POST') {
            if (!$this->user->hasPermission('modify', OpenCartStore::route(''))) {
                $data['error_warning'] = $this->language->get('error_permission');
            } else {
                $input = [];
                foreach ((array) $this->request->post as $key => $value) {
                    if (strpos((string) $key, Plugin::SETTING_CODE . '_') === 0) {
                        $input[substr((string) $key, strlen(Plugin::SETTING_CODE) + 1)] = is_array($value) ? $value : html_entity_decode((string) $value, ENT_QUOTES, 'UTF-8');
                    }
                }
                $result = $gateway->saveSettings($storeId, $input, $this->frontUrl($storeId, 'webhook'));
                if ($result['ok']) {
                    $this->session->data['success'] = trim($this->language->get('text_success') . ' ' . implode(' ', $result['notices']));
                    $this->response->redirect($this->url->link(OpenCartStore::route(''), $token . '&store_id=' . $storeId, true));

                    return;
                }
                $data['error_warning'] = $this->language->get('error_warning');
                $data['errors'] = $result['errors'];
            }
        }
        if (isset($this->session->data['success'])) {
            $data['success'] = $this->session->data['success'];
            unset($this->session->data['success']);
        }

        $settings = $gateway->settings($storeId);
        $data['breadcrumbs'] = [
            ['text' => $this->language->get('text_home'), 'href' => $this->url->link('common/dashboard', $token, true)],
            ['text' => $this->language->get('text_extension'), 'href' => $this->url->link('marketplace/extension', $token . '&type=payment', true)],
            ['text' => $this->language->get('heading_title'), 'href' => $this->url->link(OpenCartStore::route(''), $token, true)],
        ];
        $data['action'] = $this->url->link(OpenCartStore::route(''), $token . '&store_id=' . $storeId, true);
        $data['cancel'] = $this->url->link('marketplace/extension', $token . '&type=payment', true);
        $data['version_problem'] = OpenCartStore::versionProblem(VERSION);

        $this->load->model('setting/store');
        $data['stores'] = [['store_id' => 0, 'name' => $this->config->get('config_name'), 'href' => $this->url->link(OpenCartStore::route(''), $token . '&store_id=0', true)]];
        foreach ($this->model_setting_store->getStores() as $store) {
            $data['stores'][] = ['store_id' => (int) $store['store_id'], 'name' => $store['name'], 'href' => $this->url->link(OpenCartStore::route(''), $token . '&store_id=' . (int) $store['store_id'], true)];
        }
        $data['store_id'] = $storeId;

        $this->load->model('localisation/order_status');
        $data['order_statuses'] = $this->model_localisation_order_status->getOrderStatuses();
        $data['settings'] = Settings::forView($settings);
        $data['currencies'] = Plugin::CURRENCIES;
        $data['status_fields'] = Settings::STATUS_FIELDS;
        $data['cron_url'] = $settings['cron_token'] !== '' ? $this->frontUrl($storeId, 'cron', ['store_id' => $storeId, 'token' => $settings['cron_token']]) : '';
        $data['webhook_public'] = Gateway::isPublicUrl($this->frontUrl($storeId, 'webhook'));
        $data['errors'] = $data['errors'] ?? [];

        $data['header'] = $this->load->controller('common/header');
        $data['column_left'] = $this->load->controller('common/column_left');
        $data['footer'] = $this->load->controller('common/footer');
        $this->response->setOutput($this->load->view(OpenCartStore::route(''), $data));
    }

    /** Extensions > Payments > Install. */
    public function install()
    {
        $this->db->query(DbPayments::createTableSql(DB_PREFIX));
        $this->load->model('setting/event');
        $this->model_setting_event->deleteEventByCode('vexpay_refund_note');
        $this->model_setting_event->addEvent('vexpay_refund_note', OpenCartStore::EVENT_TRIGGER, OpenCartStore::route('eventOrderHistory'));
    }

    /** The table stays: past orders keep their VEX Pay payment ids. */
    public function uninstall()
    {
        $this->load->model('setting/event');
        $this->model_setting_event->deleteEventByCode('vexpay_refund_note');
    }

    /** The VEX Pay tab of an order page (sale/order/info): re-checks through the store front, then shows the state. */
    public function order()
    {
        $this->load->language(OpenCartStore::languageRoute());
        $orderId = (int) ($this->request->get['order_id'] ?? 0);
        $payments = new DbPayments($this->db, DB_PREFIX);
        $row = $payments->find($orderId);
        if ($row === null) {
            return '';
        }
        $gateway = $this->gateway();
        $data['rechecked'] = Loopback::get($this->frontUrl($row['store_id'], 'recheck', ['order_id' => $orderId, 'key' => $gateway->returnKey($row['store_id'], $orderId)])) !== null;
        $row = $payments->find($orderId) ?? $row;
        $data['payment'] = [
            'reference' => $row['reference'],
            'payment_id' => $row['payment_id'],
            'status' => $row['status'] ?? 'PENDING',
            'follow_up' => $row['follow_up'],
            'last_checked_at' => $row['last_checked_at'],
        ];

        return $this->load->view(OpenCartStore::route('') . '_order', $data);
    }
}
