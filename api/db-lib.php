<?php

function db_config(): array
{
    return [
        'host' => getenv('DB_HOST') ?: (getenv('MYSQL_HOST') ?: ''),
        'port' => getenv('DB_PORT') ?: (getenv('MYSQL_PORT') ?: '3306'),
        'name' => getenv('DB_NAME') ?: (getenv('MYSQL_DATABASE') ?: ''),
        'user' => getenv('DB_USER') ?: (getenv('MYSQL_USER') ?: ''),
        'password' => getenv('DB_PASSWORD') ?: (getenv('MYSQL_PASSWORD') ?: ''),
        'charset' => getenv('DB_CHARSET') ?: 'utf8mb4'
    ];
}

function db_is_configured(): bool
{
    $config = db_config();
    return $config['host'] !== '' && $config['name'] !== '' && $config['user'] !== '';
}

function db_connection(): ?PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    if (!db_is_configured()) {
        return null;
    }

    $config = db_config();
    $dsn = sprintf(
        'mysql:host=%s;port=%s;dbname=%s;charset=%s',
        $config['host'],
        $config['port'],
        $config['name'],
        $config['charset']
    );

    $pdo = new PDO($dsn, $config['user'], $config['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false
    ]);

    return $pdo;
}

function db_table_columns(string $table): array
{
    static $cache = [];
    if (isset($cache[$table])) {
        return $cache[$table];
    }

    $pdo = db_connection();
    if (!$pdo) {
        return [];
    }

    $stmt = $pdo->query('SHOW COLUMNS FROM `' . str_replace('`', '``', $table) . '`');
    $columns = [];

    foreach ($stmt->fetchAll() as $row) {
        if (!empty($row['Field'])) {
            $columns[] = (string) $row['Field'];
        }
    }

    $cache[$table] = $columns;
    return $columns;
}

function db_has_column(string $table, string $column): bool
{
    return in_array($column, db_table_columns($table), true);
}

function db_optional_select(string $tableAlias, string $table, array $columns): string
{
    $parts = [];
    foreach ($columns as $column) {
        if (db_has_column($table, $column)) {
            $parts[] = $tableAlias . '.`' . $column . '` AS `' . $column . '`';
        }
    }

    return $parts ? ', ' . implode(', ', $parts) : '';
}

function db_ticket_row_to_entry(array $row): array
{
    $rawData = [];
    if (!empty($row['raw_data']) && is_string($row['raw_data'])) {
        $decoded = json_decode($row['raw_data'], true);
        if (is_array($decoded)) {
            $rawData = $decoded;
        }
    }

    return array_merge($rawData, [
        'show' => $row['show_slug'] ?? '',
        'ticket_status' => $row['ticket_status'] ?? 'paid',
        'event_id' => $row['qtickets_event_id'] ?? ($rawData['event_id'] ?? null),
        'qtickets_order_id' => isset($row['invoice']) && is_numeric($row['invoice']) ? (int) $row['invoice'] : ($rawData['qtickets_order_id'] ?? null),
        'qtickets_order_uniqid' => $row['qtickets_order_uniqid'] ?? ($rawData['qtickets_order_uniqid'] ?? null),
        'basket_id' => $row['code'] ?? ($rawData['basket_id'] ?? null),
        'series' => $row['series'] ?? ($rawData['series'] ?? null),
        'barcode' => $row['barcode'] ?? ($rawData['barcode'] ?? null),
        'client_email' => $row['client_email'] ?? ($rawData['client_email'] ?? null),
        'client_phone' => $row['client_phone'] ?? ($rawData['client_phone'] ?? null),
        'client_name' => $row['client_name'] ?? ($rawData['client_name'] ?? null),
        'pdf_url' => $row['pdf_url'] ?? ($rawData['pdf_url'] ?? null),
        'device_id' => $row['device_id'] ?? '',
        'device_fingerprint' => $row['device_fingerprint'] ?? '',
        'activated_at' => isset($row['activated_at']) ? (int) $row['activated_at'] : null,
        'created_at' => isset($row['created_at']) ? (int) $row['created_at'] : null,
        'updated_at' => isset($row['updated_at']) ? (int) $row['updated_at'] : null,
        'imported_at' => isset($row['issued_created_at']) ? (int) $row['issued_created_at'] : ($rawData['imported_at'] ?? null),
        'source' => $row['source'] ?? ($rawData['source'] ?? '')
    ]);
}

function db_read_ticket(string $ticketId): ?array
{
    $pdo = db_connection();
    if (!$pdo) {
        return null;
    }

    $optionalIssued = db_optional_select('i', 'issued_codes', [
        'qtickets_event_id',
        'qtickets_order_uniqid',
        'client_email',
        'client_phone',
        'client_name',
        'pdf_url',
        'barcode',
        'series',
        'ticket_status',
        'raw_data'
    ]);

    $sql = '
        SELECT
            i.`code`,
            i.`show_slug`,
            i.`created_at` AS `issued_created_at`,
            i.`source`,
            i.`invoice`,
            i.`amount`,
            i.`is_test`,
            a.`device_id`,
            a.`device_fingerprint`,
            a.`activated_at`,
            a.`created_at`,
            a.`updated_at`
            ' . $optionalIssued . '
        FROM `issued_codes` i
        LEFT JOIN `code_activations` a ON a.`code` = i.`code`
        WHERE i.`code` = :ticket_id
        LIMIT 1
    ';

    $stmt = $pdo->prepare($sql);
    $stmt->execute(['ticket_id' => $ticketId]);
    $row = $stmt->fetch();

    return $row ? db_ticket_row_to_entry($row) : null;
}

function db_read_tickets(): array
{
    $pdo = db_connection();
    if (!$pdo) {
        return [];
    }

    $stmt = $pdo->query('SELECT `code` FROM `issued_codes`');
    $tickets = [];

    foreach ($stmt->fetchAll() as $row) {
        $ticketId = (string) ($row['code'] ?? '');
        if ($ticketId !== '') {
            $ticket = db_read_ticket($ticketId);
            if ($ticket !== null) {
                $tickets[$ticketId] = $ticket;
            }
        }
    }

    return $tickets;
}

function db_save_ticket(string $ticketId, array $entry): bool
{
    $pdo = db_connection();
    if (!$pdo) {
        return false;
    }

    $now = time();
    $issuedColumns = db_table_columns('issued_codes');
    $columns = ['code', 'show_slug', 'created_at', 'source', 'invoice', 'amount', 'is_test'];
    $values = [
        'code' => $ticketId,
        'show_slug' => $entry['show'] ?? '',
        'created_at' => (int) ($entry['created_at'] ?? $entry['imported_at'] ?? $now),
        'source' => $entry['source'] ?? 'qtickets',
        'invoice' => (string) ($entry['qtickets_order_id'] ?? $entry['qtickets_order_uniqid'] ?? ''),
        'amount' => (string) ($entry['amount'] ?? ''),
        'is_test' => !empty($entry['is_test']) ? 1 : 0
    ];

    $optionalMap = [
        'qtickets_event_id' => $entry['event_id'] ?? null,
        'qtickets_order_uniqid' => $entry['qtickets_order_uniqid'] ?? null,
        'client_email' => $entry['client_email'] ?? null,
        'client_phone' => $entry['client_phone'] ?? null,
        'client_name' => $entry['client_name'] ?? null,
        'pdf_url' => $entry['pdf_url'] ?? null,
        'barcode' => $entry['barcode'] ?? null,
        'series' => $entry['series'] ?? null,
        'ticket_status' => $entry['ticket_status'] ?? 'paid',
        'raw_data' => json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
    ];

    foreach ($optionalMap as $column => $value) {
        if (in_array($column, $issuedColumns, true)) {
            $columns[] = $column;
            $values[$column] = $value;
        }
    }

    $columnSql = implode(', ', array_map(static function ($column) {
        return '`' . $column . '`';
    }, $columns));
    $placeholderSql = implode(', ', array_map(static function ($column) {
        return ':' . $column;
    }, $columns));
    $updateSql = implode(', ', array_map(static function ($column) {
        return '`' . $column . '` = VALUES(`' . $column . '`)';
    }, array_filter($columns, static function ($column) {
        return $column !== 'code';
    })));

    $stmt = $pdo->prepare('
        INSERT INTO `issued_codes` (' . $columnSql . ')
        VALUES (' . $placeholderSql . ')
        ON DUPLICATE KEY UPDATE ' . $updateSql
    );

    if (!$stmt->execute($values)) {
        return false;
    }

    if (empty($entry['activated_at']) && empty($entry['device_id'])) {
        return true;
    }

    $activation = [
        'code' => $ticketId,
        'show_slug' => $entry['show'] ?? '',
        'device_id' => $entry['device_id'] ?? '',
        'device_fingerprint' => $entry['device_fingerprint'] ?? '',
        'activated_at' => (int) ($entry['activated_at'] ?? 0),
        'created_at' => (int) ($entry['created_at'] ?? $now),
        'updated_at' => (int) ($entry['updated_at'] ?? $now)
    ];

    $activationStmt = $pdo->prepare('
        INSERT INTO `code_activations` (
            `code`, `show_slug`, `device_id`, `device_fingerprint`,
            `activated_at`, `created_at`, `updated_at`
        ) VALUES (
            :code, :show_slug, :device_id, :device_fingerprint,
            :activated_at, :created_at, :updated_at
        )
        ON DUPLICATE KEY UPDATE
            `show_slug` = VALUES(`show_slug`),
            `device_id` = VALUES(`device_id`),
            `device_fingerprint` = VALUES(`device_fingerprint`),
            `activated_at` = VALUES(`activated_at`),
            `updated_at` = VALUES(`updated_at`)
    ');

    return $activationStmt->execute($activation);
}

function db_save_tickets(array $tickets): bool
{
    $pdo = db_connection();
    if (!$pdo) {
        return false;
    }

    $pdo->beginTransaction();
    try {
        foreach ($tickets as $ticketId => $entry) {
            if (!db_save_ticket((string) $ticketId, is_array($entry) ? $entry : [])) {
                $pdo->rollBack();
                return false;
            }
        }
        $pdo->commit();
        return true;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return false;
    }
}

function db_append_email_log(array $entry): bool
{
    $pdo = db_connection();
    if (!$pdo) {
        return false;
    }

    $stmt = $pdo->prepare('
        INSERT INTO `podmostki_email_log` (
            `status`, `email`, `show_title`, `ticket_ids`, `subject`, `message_text`,
            `http_status`, `response_body`, `created_at`
        ) VALUES (
            :status, :email, :show_title, :ticket_ids, :subject, :message_text,
            :http_status, :response_body, :created_at
        )
    ');

    return $stmt->execute([
        'status' => $entry['status'] ?? '',
        'email' => $entry['email'] ?? null,
        'show_title' => $entry['show_title'] ?? null,
        'ticket_ids' => json_encode($entry['ticket_ids'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        'subject' => $entry['subject'] ?? null,
        'message_text' => $entry['text'] ?? null,
        'http_status' => $entry['http_status'] ?? null,
        'response_body' => $entry['response'] ?? null,
        'created_at' => $entry['created_at'] ?? time()
    ]);
}
