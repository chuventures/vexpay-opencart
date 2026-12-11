<?php
// VEX Pay for OpenCart 4.0.2+ — admin: settings per store, install/uninstall, the order page re-check.
// The logic is in system/library/vexpay (shared with the OpenCart 3 build and the shared PHP core).
namespace Opencart\Admin\Controller\Extension\Vexpay\Payment;

require_once DIR_EXTENSION . 'vexpay/system/library/vexpay/src/autoload.php';

use VexPay\OpenCart\DbPayments;
use VexPay\OpenCart\Gateway;
use VexPay\OpenCart\Loopback;
use VexPay\OpenCart\Plugin;
use VexPay\OpenCart\Settings;
use VexPay\OpenCart\Shell\OpenCartStore;

class Vexpay extends \Opencart\System\Engine\Controller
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
            return HTTP_CATALOG;
        }
        $query = $this->db->query('SELECT `url` FROM `' . DB_PREFIX . 'store` WHERE `store_id` = ' . $storeId);

        return $query->num_rows ? (string) $query->row['url'] : HTTP_CATALOG;
    }

    private function frontUrl(int $storeId, string $method, array $args = []): string
    {
        return rtrim($this->storeUrl($storeId), '/') . '/index.php?' . http_build_query(['route' => OpenCartStore::route($method)] + $args);
    }

    public function index(): void
    {
        $this->load->language(OpenCartStore::languageRoute());
        $this->document->setTitle($this->language->get('heading_title'));
        $token = 'user_token=' . $this->session->data['user_token'];
        $storeId = $this->storeId();
        $gateway = $this->gateway();
        $settings = $gateway->settings($storeId);

        $data['breadcrumbs'] = [
            ['text' => $this->language->get('text_home'), 'href' => $this->url->link('common/dashboard', $token)],
            ['text' => $this->language->get('text_extension'), 'href' => $this->url->link('marketplace/extension', $token . '&type=payment')],
            ['text' => $this->language->get('heading_title'), 'href' => $this->url->link(OpenCartStore::route(''), $token)],
        ];
        $data['save'] = $this->url->link(OpenCartStore::route('save'), $token . '&store_id=' . $storeId);
        $data['back'] = $this->url->link('marketplace/extension', $token . '&type=payment');
        $data['version_problem'] = OpenCartStore::versionProblem(VERSION);

        $this->load->model('setting/store');
        $data['stores'] = [['store_id' => 0, 'name' => $this->config->get('config_name'), 'href' => $this->url->link(OpenCartStore::route(''), $token . '&store_id=0')]];
        foreach ($this->model_setting_store->getStores() as $store) {
            $data['stores'][] = ['store_id' => (int) $store['store_id'], 'name' => $store['name'], 'href' => $this->url->link(OpenCartStore::route(''), $token . '&store_id=' . (int) $store['store_id'])];
        }
        $data['store_id'] = $storeId;

        $this->load->model('localisation/order_status');
        $data['order_statuses'] = $this->model_localisation_order_status->getOrderStatuses();

        $data['settings'] = Settings::forView($settings);
        $data['currencies'] = Plugin::CURRENCIES;
        $data['status_fields'] = Settings::STATUS_FIELDS;
        $data['cron_url'] = $settings['cron_token'] !== '' ? $this->frontUrl($storeId, 'cron', ['store_id' => $storeId, 'token' => $settings['cron_token']]) : '';
        $data['webhook_url'] = $this->frontUrl($storeId, 'webhook');
        $data['webhook_public'] = Gateway::isPublicUrl($data['webhook_url']);

        $data['header'] = $this->load->controller('common/header');
        $data['column_left'] = $this->load->controller('common/column_left');
        $data['footer'] = $this->load->controller('common/footer');
        $this->response->setOutput($this->load->view(OpenCartStore::route(''), $data));
    }

    public function save(): void
    {
        $this->load->language(OpenCartStore::languageRoute());
        $json = [];
        if (!$this->user->hasPermission('modify', OpenCartStore::route(''))) {
            $json['error']['warning'] = $this->language->get('error_permission');
        } else {
            $storeId = $this->storeId();
            $input = [];
            foreach ((array) $this->request->post as $key => $value) {
                if (str_starts_with((string) $key, Plugin::SETTING_CODE . '_')) {
                    $input[substr((string) $key, strlen(Plugin::SETTING_CODE) + 1)] = $value;
                }
            }
            // OpenCart escapes request values for HTML; the key and amounts must reach the check as typed.
            $input = array_map(static fn ($v) => is_array($v) ? $v : html_entity_decode((string) $v, ENT_QUOTES, 'UTF-8'), $input);
            $result = $this->gateway()->saveSettings($storeId, $input, $this->frontUrl($storeId, 'webhook'));
            if (!$result['ok']) {
                foreach ($result['errors'] as $field => $message) {
                    $json['error'][Plugin::SETTING_CODE . '_' . $field] = $message;
                }
                $json['error']['warning'] = $this->language->get('error_warning');
            } else {
                $json['success'] = trim($this->language->get('text_success') . ' ' . implode(' ', $result['notices']));
            }
        }
        $this->response->addHeader('Content-Type: application/json');
        $this->response->setOutput(json_encode($json));
    }

    /** Extensions > Payments > Install. */
    public function install(): void
    {
        $this->db->query(DbPayments::createTableSql(DB_PREFIX));
        $this->load->model('setting/event');
        $this->model_setting_event->deleteEventByCode('vexpay_refund_note');
        $this->model_setting_event->addEvent([
            'code' => 'vexpay_refund_note',
            'description' => 'VEX Pay: refund note on refunded or reversed orders',
            'trigger' => OpenCartStore::EVENT_TRIGGER,
            'action' => OpenCartStore::route('eventOrderHistory'),
            'status' => true,
            'sort_order' => 0,
        ]);
    }

    /** The table stays: past orders keep their VEX Pay payment ids. */
    public function uninstall(): void
    {
        $this->load->model('setting/event');
        $this->model_setting_event->deleteEventByCode('vexpay_refund_note');
    }

    /** The VEX Pay tab of an order page: re-checks the order through the store front, then shows its state. */
    public function order(): string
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
