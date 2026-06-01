<?php

require_once __DIR__ . '/db-lib.php';

function normalize_code(string $code): string
{
    return strtoupper(trim($code));
}

function normalize_ticket_id($ticketId): string
{
    return preg_replace('/\D+/', '', trim((string) $ticketId));
}

function normalize_device_id(string $deviceId): string
{
    return trim($deviceId);
}

function normalize_device_fingerprint(string $deviceFingerprint): string
{
    return trim($deviceFingerprint);
}

function get_access_seconds(): int
{
    $value = (int) (getenv('ACCESS_SECONDS') ?: 0);
    return $value > 0 ? $value : 10 * 60 * 60;
}

function normalize_event_id($eventId): string
{
    return preg_replace('/\D+/', '', trim((string) $eventId));
}

function get_allowed_special_chars(): array
{
    return ['-', '_', '!'];
}

function is_legacy_ticket_suffix_valid(string $suffix): bool
{
    if (strlen($suffix) !== 5) {
        return false;
    }

    $letters = 0;
    $digits = 0;
    $specials = 0;
    $specialSet = get_allowed_special_chars();

    for ($i = 0; $i < strlen($suffix); $i += 1) {
        $ch = $suffix[$i];
        if (preg_match('/[A-Z]/', $ch)) {
            $letters += 1;
            continue;
        }

        if (preg_match('/[0-9]/', $ch)) {
            $digits += 1;
            continue;
        }

        if (in_array($ch, $specialSet, true)) {
            $specials += 1;
            continue;
        }

        return false;
    }

    return $letters === 2 && $digits === 2 && $specials === 1;
}

function is_legacy_code_format_valid(string $code): bool
{
    if (strlen($code) !== 6 || !preg_match('/^[A-Z]/', $code)) {
        return false;
    }

    return is_legacy_ticket_suffix_valid(substr($code, 1));
}

function is_code_format_valid(string $code): bool
{
    return (bool) preg_match('/^\d{1,20}$/', $code) || is_legacy_code_format_valid($code);
}

function map_event_to_show($eventId, array $shows): ?string
{
    $normalizedEventId = normalize_event_id($eventId);
    if ($normalizedEventId === '') {
        return null;
    }

    foreach ($shows as $slug => $meta) {
        $eventIds = $meta['event_ids'] ?? [];
        foreach ($eventIds as $showEventId) {
            if (normalize_event_id($showEventId) === $normalizedEventId) {
                return $slug;
            }
        }
    }

    return null;
}

function map_code_to_show(string $code, array $shows): ?string
{
    $prefix = substr($code, 0, 1);

    foreach ($shows as $slug => $meta) {
        $prefixes = $meta['code_prefixes'] ?? [];
        if (in_array($prefix, $prefixes, true)) {
            return $slug;
        }
    }

    return null;
}

function get_show_primary_prefix(string $showSlug, array $shows): ?string
{
    if (!isset($shows[$showSlug])) {
        return null;
    }

    $prefixes = $shows[$showSlug]['code_prefixes'] ?? [];
    if (!is_array($prefixes) || empty($prefixes)) {
        return null;
    }

    return strtoupper((string) $prefixes[0]);
}

function generate_ticket_code(string $prefix, array $issued): string
{
    $lettersPool = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
    $digitsPool = '0123456789';
    $specials = get_allowed_special_chars();

    do {
        $parts = [];

        for ($i = 0; $i < 2; $i += 1) {
            $parts[] = $lettersPool[random_int(0, strlen($lettersPool) - 1)];
        }

        for ($i = 0; $i < 2; $i += 1) {
            $parts[] = $digitsPool[random_int(0, strlen($digitsPool) - 1)];
        }

        $parts[] = $specials[random_int(0, count($specials) - 1)];
        shuffle($parts);

        $code = strtoupper($prefix) . implode('', $parts);
    } while (isset($issued[$code]));

    return $code;
}

function get_activation_file_path(): string
{
    return __DIR__ . '/../storage/code-activations.json';
}

function get_issued_codes_file_path(): string
{
    return __DIR__ . '/../storage/issued-codes.json';
}

function read_json_array_file(string $path): array
{
    if (!file_exists($path)) {
        return [];
    }

    $raw = file_get_contents($path);
    if ($raw === false || $raw === '') {
        return [];
    }

    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

function write_json_array_file(string $path, array $data): bool
{
    $dir = dirname($path);

    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        return false;
    }

    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        return false;
    }

    return file_put_contents($path, $json, LOCK_EX) !== false;
}

function read_activation_data(): array
{
    if (db_is_configured()) {
        return db_read_tickets();
    }

    $path = get_activation_file_path();
    if (!file_exists($path)) {
        return [];
    }

    $raw = file_get_contents($path);
    if ($raw === false || $raw === '') {
        return [];
    }

    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

function write_activation_data(array $data): bool
{
    if (db_is_configured()) {
        return db_save_tickets($data);
    }

    $path = get_activation_file_path();
    $dir = dirname($path);

    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        return false;
    }

    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        return false;
    }

    return file_put_contents($path, $json, LOCK_EX) !== false;
}


function read_issued_codes(): array
{
    if (db_is_configured()) {
        return db_read_tickets();
    }

    return read_json_array_file(get_issued_codes_file_path());
}

function write_issued_codes(array $data): bool
{
    if (db_is_configured()) {
        return db_save_tickets($data);
    }

    return write_json_array_file(get_issued_codes_file_path(), $data);
}

function is_issued_codes_enforced(array $issued): bool
{
    return true;
}

function run_cleanup_activations(): array
{
    $before = read_activation_data();
    $now = time();
    $after = [];
    $deleted = 0;

    foreach ($before as $code => $entry) {
        $activatedAt = (int) ($entry['activated_at'] ?? 0);
        if ($activatedAt > 0 && $now >= $activatedAt + get_access_seconds()) {
            $deleted += 1;
            continue;
        }
        $after[$code] = $entry;
    }

    $ok = write_activation_data($after);

    return [
        'ok' => $ok,
        'before' => count($before),
        'after' => count($after),
        'deleted' => $deleted
    ];
}

function read_activation_record(string $ticketId): ?array
{
    if (db_is_configured()) {
        return db_read_ticket($ticketId);
    }

    $activations = read_activation_data();
    $entry = $activations[$ticketId] ?? null;

    return is_array($entry) ? $entry : null;
}

function write_activation_record(string $ticketId, array $entry): bool
{
    if (db_is_configured()) {
        return db_save_ticket($ticketId, $entry);
    }

    $activations = read_activation_data();
    $activations[$ticketId] = $entry;

    return write_activation_data($activations);
}

function get_code_status_payload(string $rawCode, array $shows, string $rawDeviceId = '', string $rawDeviceFingerprint = ''): array
{
    $code = normalize_code($rawCode);
    $deviceId = normalize_device_id($rawDeviceId);
    $deviceFingerprint = normalize_device_fingerprint($rawDeviceFingerprint);

    if (!is_code_format_valid($code)) {
        return [
            'ok' => false,
            'status' => 'invalid',
            'message' => 'Неверный формат номера билета.',
            'code' => $code
        ];
    }

    $entry = read_activation_record($code);

    if (!is_array($entry)) {
        $issued = read_issued_codes();
        if (isset($issued[$code]) && is_array($issued[$code])) {
            $entry = $issued[$code];
        } else {
            return [
                'ok' => false,
                'status' => 'invalid',
                'message' => 'Билет не найден. Проверьте номер билета из письма или PDF.',
                'code' => $code
            ];
        }
    }

    $show = (string) ($entry['show'] ?? '');
    if ($show === '' || !isset($shows[$show])) {
        return [
            'ok' => false,
            'status' => 'invalid',
            'message' => 'Для этого билета не найден спектакль.',
            'code' => $code
        ];
    }

    $ticketStatus = (string) ($entry['ticket_status'] ?? 'paid');
    if (!in_array($ticketStatus, ['paid', 'active'], true)) {
        return [
            'ok' => false,
            'status' => 'invalid',
            'message' => 'Этот билет недоступен для активации.',
            'show' => $show,
            'code' => $code
        ];
    }

    if (empty($entry['activated_at'])) {
        return [
            'ok' => true,
            'status' => 'not_activated',
            'message' => 'Билет не активирован.',
            'show' => $show,
            'code' => $code
        ];
    }

    $boundDeviceId = (string) ($entry['device_id'] ?? '');

    // Для старых записей без device_id: требуем одноразовую повторную активацию,
    // чтобы привязать билет к первому устройству и закрыть многодевайсный доступ.
    if ($boundDeviceId === '') {
        return [
            'ok' => true,
            'status' => 'not_activated',
            'message' => 'Билет требует привязки к устройству. Нажмите «Активировать».',
            'show' => $show,
            'code' => $code
        ];
    }

    if ($deviceId === '') {
        return [
            'ok' => false,
            'status' => 'invalid',
            'message' => 'Идентификатор устройства не передан.',
            'show' => $show,
            'code' => $code
        ];
    }

    $boundDeviceFingerprint = (string) ($entry['device_fingerprint'] ?? '');
    if ($boundDeviceId !== $deviceId && (
        $deviceFingerprint === ''
        || $boundDeviceFingerprint === ''
        || $boundDeviceFingerprint !== $deviceFingerprint
    )) {
        return [
            'ok' => false,
            'status' => 'device_mismatch',
            'message' => 'Этот билет уже используется на другом устройстве.',
            'show' => $show,
            'code' => $code
        ];
    }

    $activatedAt = (int) $entry['activated_at'];
    $expiresAt = $activatedAt + get_access_seconds();

    if (time() >= $expiresAt) {
        return [
            'ok' => false,
            'status' => 'expired',
            'message' => 'Срок доступа по билету истёк.',
            'show' => $show,
            'code' => $code,
            'expires_at' => $expiresAt
        ];
    }

    return [
        'ok' => true,
        'status' => 'active',
        'message' => 'Билет активен.',
        'show' => $show,
        'code' => $code,
        'activated_at' => $activatedAt,
        'expires_at' => $expiresAt,
        'remaining_seconds' => $expiresAt - time()
    ];
}