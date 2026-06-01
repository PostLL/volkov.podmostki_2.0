<?php
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'message' => 'Method not allowed']);
    exit;
}

$secret = getenv('QTICKETS_WEBHOOK_SECRET') ?: '';
if ($secret !== '') {
    $incomingSecret = $_SERVER['HTTP_X_WEBHOOK_SECRET'] ?? ($_GET['secret'] ?? '');
    if (!hash_equals($secret, (string) $incomingSecret)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'message' => 'Forbidden']);
        exit;
    }
}

$shows = require __DIR__ . '/shows.php';
require __DIR__ . '/code-lib.php';
require __DIR__ . '/notisend-lib.php';

$rawBody = file_get_contents('php://input');
$payload = json_decode($rawBody ?: '', true);

if (!is_array($payload)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'message' => 'Invalid JSON payload']);
    exit;
}

if (($payload['payed'] ?? false) !== true) {
    echo json_encode(['ok' => true, 'status' => 'ignored', 'reason' => 'order_not_payed']);
    exit;
}

$payloadEventId = normalize_event_id($payload['event_id'] ?? '');
if (map_event_to_show($payloadEventId, $shows) === null) {
    echo json_encode(['ok' => true, 'status' => 'ignored', 'reason' => 'unknown_event_id', 'event_id' => $payloadEventId]);
    exit;
}

$baskets = $payload['baskets'] ?? [];
if (!is_array($baskets)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'message' => 'Baskets must be an array']);
    exit;
}

$now = time();
$importedByShow = [];
$ignored = [];

foreach ($baskets as $basket) {
    if (!is_array($basket)) {
        continue;
    }

    $ticketId = normalize_ticket_id($basket['id'] ?? '');
    if ($ticketId === '') {
        $ignored[] = ['reason' => 'empty_ticket_id'];
        continue;
    }

    $basketEventId = normalize_event_id(
        $basket['show']['event_id']
        ?? $basket['show']['event']['id']
        ?? $payloadEventId
    );
    $showSlug = map_event_to_show($basketEventId, $shows);

    if ($showSlug === null) {
        $ignored[] = ['ticket_id' => $ticketId, 'reason' => 'unknown_event_id', 'event_id' => $basketEventId];
        continue;
    }

    $existing = read_activation_record($ticketId) ?: [];
    $isUnavailable = !empty($basket['deleted_at']) || !empty($basket['refunded_at']);

    $ticketRecord = array_merge($existing, [
        'show' => $showSlug,
        'ticket_status' => $isUnavailable ? 'refunded' : 'paid',
        'event_id' => $basketEventId,
        'qtickets_order_id' => $payload['id'] ?? null,
        'qtickets_order_uniqid' => $payload['uniqid'] ?? null,
        'basket_id' => $ticketId,
        'series' => $basket['series'] ?? null,
        'barcode' => $basket['barcode'] ?? null,
        'client_email' => $basket['client_email'] ?? ($payload['client']['email'] ?? null),
        'client_phone' => $basket['client_phone'] ?? ($payload['client']['details']['phone'] ?? null),
        'client_name' => trim(implode(' ', array_filter([
            $basket['client_surname'] ?? ($payload['client']['details']['surname'] ?? null),
            $basket['client_name'] ?? ($payload['client']['details']['name'] ?? null),
            $basket['client_middlename'] ?? ($payload['client']['details']['middlename'] ?? null)
        ]))) ?: null,
        'pdf_url' => $basket['pdf_url'] ?? null,
        'created_at' => (int) ($existing['created_at'] ?? $now),
        'updated_at' => $now,
        'imported_at' => (int) ($existing['imported_at'] ?? $now)
    ]);

    if (!write_activation_record($ticketId, $ticketRecord)) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'status' => 'storage_error', 'message' => 'Не удалось сохранить билеты в хранилище']);
        exit;
    }

    $importedByShow[$showSlug][] = $ticketId;
}

if ($importedByShow === []) {
    echo json_encode(['ok' => true, 'status' => 'ignored', 'reason' => 'no_matching_tickets', 'ignored' => $ignored]);
    exit;
}

$email = trim((string) ($payload['client']['email'] ?? ''));
$emailResults = [];
foreach ($importedByShow as $showSlug => $ticketIds) {
    $showTitle = $shows[$showSlug]['title'] ?? $showSlug;
    $emailResults[$showSlug] = send_ticket_email($email, $showTitle, $ticketIds);
}

echo json_encode([
    'ok' => true,
    'status' => 'imported',
    'imported' => $importedByShow,
    'ignored' => $ignored,
    'email' => $emailResults
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
