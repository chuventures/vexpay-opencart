<?php

declare(strict_types=1);

namespace VexPay\OpenCart;

/**
 * The parts of Store that OpenCart 3 and 4 share: settings and history lines straight in the
 * database (same tables in both). Each build's Shell\OpenCartStore adds how it reads the payment
 * method of an order and how it calls checkout's history change.
 */
abstract class DbStore implements Store
{
    /** @param object|null $log OpenCart's Log ($this->log) */
    public function __construct(protected readonly object $db, protected readonly string $dbPrefix, private readonly ?object $log = null)
    {
    }

    /** @param array<string, mixed> $row a row of the `order` table */
    abstract protected function isVexPayOrder(array $row): bool;

    public function settings(int $storeId): array
    {
        $result = $this->db->query('SELECT `key`, `value`, `serialized` FROM `' . $this->dbPrefix . 'setting` WHERE `store_id` = ' . $storeId
            . " AND `code` = '" . Plugin::SETTING_CODE . "'");
        $out = [];
        $prefix = Plugin::SETTING_CODE . '_';
        foreach ($result->rows as $row) {
            $key = (string) $row['key'];
            if (str_starts_with($key, $prefix)) {
                $out[substr($key, strlen($prefix))] = (int) $row['serialized'] === 1 ? json_decode((string) $row['value'], true) : (string) $row['value'];
            }
        }

        return $out;
    }

    public function saveSettings(int $storeId, array $values): void
    {
        $this->db->query('DELETE FROM `' . $this->dbPrefix . 'setting` WHERE `store_id` = ' . $storeId . " AND `code` = '" . Plugin::SETTING_CODE . "'");
        foreach ($values as $key => $value) {
            $serialized = is_array($value);
            $stored = $serialized ? json_encode($value, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) : (string) (is_bool($value) ? (int) $value : $value);
            $this->db->query('INSERT INTO `' . $this->dbPrefix . 'setting` (`store_id`, `code`, `key`, `value`, `serialized`) VALUES ('
                . $storeId . ", '" . Plugin::SETTING_CODE . "', '" . $this->db->escape(Plugin::SETTING_CODE . '_' . $key) . "', '"
                . $this->db->escape($stored) . "', " . ($serialized ? 1 : 0) . ')');
        }
    }

    public function order(int $orderId): ?array
    {
        $result = $this->db->query('SELECT * FROM `' . $this->dbPrefix . 'order` WHERE `order_id` = ' . $orderId . ' LIMIT 1');
        if (!$result->num_rows) {
            return null;
        }
        $row = $result->row;

        return [
            'order_id' => (int) $row['order_id'],
            'store_id' => (int) $row['store_id'],
            'order_status_id' => (int) $row['order_status_id'],
            'is_vexpay' => $this->isVexPayOrder($row),
        ];
    }

    public function addNote(int $orderId, int $statusId, string $comment): void
    {
        $this->db->query('INSERT INTO `' . $this->dbPrefix . 'order_history` (`order_id`, `order_status_id`, `notify`, `comment`, `date_added`) VALUES ('
            . $orderId . ', ' . $statusId . ", 0, '" . $this->db->escape($comment) . "', '" . date('Y-m-d H:i:s') . "')");
    }

    public function log(string $message): void
    {
        if ($this->log !== null) {
            $this->log->write('VEX Pay: ' . $message);
        }
    }
}
