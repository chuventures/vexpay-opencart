<?php

declare(strict_types=1);

namespace VexPay\OpenCart;

/**
 * Payments over OpenCart's database object ($this->db in both OpenCart 3 and 4: query(), escape(),
 * countAffected()). Plain SQL that MySQL and SQLite both run, so the tests use SQLite.
 */
final class DbPayments implements Payments
{
    private const COLUMNS = [
        'order_id' => 'int', 'store_id' => 'int', 'reference' => 'str', 'attempt' => 'int', 'session_id' => 'str',
        'checkout_url' => 'str', 'payment_id' => 'str', 'method' => 'str', 'status' => 'str', 'reported' => 'str',
        'closed' => 'bool', 'canceled' => 'bool', 'follow_up' => 'str', 'sync_failures' => 'int', 'next_sync_at' => 'str',
        'alerted' => 'bool', 'last_checked_at' => 'str', 'created_at' => 'str', 'updated_at' => 'str',
    ];

    private readonly string $table;

    public function __construct(private readonly object $db, string $dbPrefix)
    {
        $this->table = $dbPrefix . 'vexpay_payment';
    }

    /** MySQL DDL run by the admin install() of both builds. */
    public static function createTableSql(string $dbPrefix): string
    {
        return 'CREATE TABLE IF NOT EXISTS `' . $dbPrefix . 'vexpay_payment` (
  `order_id` INT(11) NOT NULL,
  `store_id` INT(11) NOT NULL DEFAULT 0,
  `reference` VARCHAR(64) NOT NULL,
  `attempt` INT(11) NOT NULL DEFAULT 1,
  `session_id` VARCHAR(80) NULL,
  `checkout_url` VARCHAR(255) NULL,
  `payment_id` VARCHAR(80) NULL,
  `method` VARCHAR(32) NULL,
  `status` VARCHAR(16) NULL,
  `reported` VARCHAR(16) NOT NULL DEFAULT \'none\',
  `closed` TINYINT(1) NOT NULL DEFAULT 0,
  `canceled` TINYINT(1) NOT NULL DEFAULT 0,
  `follow_up` VARCHAR(32) NULL,
  `sync_failures` INT(11) NOT NULL DEFAULT 0,
  `next_sync_at` DATETIME NULL,
  `alerted` TINYINT(1) NOT NULL DEFAULT 0,
  `last_checked_at` DATETIME NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`order_id`),
  UNIQUE KEY `reference` (`reference`),
  KEY `store_open` (`store_id`, `closed`, `last_checked_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci';
    }

    public function find(int $orderId): ?array
    {
        return $this->one('`order_id` = ' . $orderId);
    }

    public function findByReference(string $reference): ?array
    {
        return $this->one('`reference` = ' . $this->value($reference, 'str'));
    }

    public function save(array $row): void
    {
        $orderId = (int) $row['order_id'];
        if ($this->find($orderId) !== null) {
            $this->update($orderId, $row);

            return;
        }
        $row += ['attempt' => 1, 'reported' => 'none', 'closed' => false, 'canceled' => false, 'sync_failures' => 0, 'alerted' => false];
        $cols = [];
        $vals = [];
        foreach (self::COLUMNS as $col => $type) {
            if (array_key_exists($col, $row)) {
                $cols[] = '`' . $col . '`';
                $vals[] = $this->value($row[$col], $type);
            }
        }
        $this->db->query('INSERT INTO `' . $this->table . '` (' . implode(', ', $cols) . ') VALUES (' . implode(', ', $vals) . ')');
    }

    public function claim(array $before, array $after): bool
    {
        $set = $this->assignments($after, ['order_id']);
        if ($set === '') {
            return false;
        }
        $this->db->query('UPDATE `' . $this->table . '` SET ' . $set
            . ' WHERE `order_id` = ' . (int) $before['order_id']
            . ' AND `reference` = ' . $this->value($before['reference'], 'str')
            . ' AND `reported` = ' . $this->value($before['reported'] ?? 'none', 'str')
            . ' AND COALESCE(`status`, \'\') = ' . $this->value((string) ($before['status'] ?? ''), 'str'));

        return $this->db->countAffected() > 0;
    }

    public function update(int $orderId, array $fields): void
    {
        $set = $this->assignments($fields, ['order_id']);
        if ($set !== '') {
            $this->db->query('UPDATE `' . $this->table . '` SET ' . $set . ' WHERE `order_id` = ' . $orderId);
        }
    }

    public function due(int $storeId, string $quietBefore, string $now, int $limit): array
    {
        $q = $this->value($quietBefore, 'str');
        $result = $this->db->query('SELECT * FROM `' . $this->table . '` WHERE `store_id` = ' . $storeId
            . ' AND ((`closed` = 0 AND COALESCE(`last_checked_at`, `created_at`) <= ' . $q . ')'
            . ' OR (`next_sync_at` IS NOT NULL AND `next_sync_at` <= ' . $this->value($now, 'str') . '))'
            . ' ORDER BY COALESCE(`last_checked_at`, `created_at`) ASC LIMIT ' . max(1, $limit));

        return array_map($this->cast(...), $result->rows);
    }

    /** @return array<string, mixed>|null */
    private function one(string $where): ?array
    {
        $result = $this->db->query('SELECT * FROM `' . $this->table . '` WHERE ' . $where . ' LIMIT 1');

        return $result->num_rows ? $this->cast($result->row) : null;
    }

    /** @param array<string, mixed> $fields @param list<string> $skip */
    private function assignments(array $fields, array $skip): string
    {
        $set = [];
        foreach ($fields as $col => $v) {
            if (isset(self::COLUMNS[$col]) && !in_array($col, $skip, true)) {
                $set[] = '`' . $col . '` = ' . $this->value($v, self::COLUMNS[$col]);
            }
        }

        return implode(', ', $set);
    }

    private function value(mixed $v, string $type): string
    {
        if ($v === null) {
            return 'NULL';
        }

        return match ($type) {
            'int' => (string) (int) $v,
            'bool' => $v ? '1' : '0',
            default => "'" . $this->db->escape((string) $v) . "'",
        };
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function cast(array $row): array
    {
        $out = [];
        foreach (self::COLUMNS as $col => $type) {
            $v = $row[$col] ?? null;
            $out[$col] = $v === null ? null : match ($type) {
                'int' => (int) $v,
                'bool' => (bool) (int) $v,
                default => (string) $v,
            };
        }

        return $out;
    }
}
