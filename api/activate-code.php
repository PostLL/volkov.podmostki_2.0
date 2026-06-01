<?php
header('Content-Type: application/json; charset=utf-8');

$shows = require __DIR__ . '/shows.php';
require __DIR__ . '/code-lib.php';

$payload = [];
$json = json_decode(file_get_contents('php://input'), true);
if (is_array($json)) {
    $payload = $json;
}

$code = $_POST['code'] ?? ($payload['code'] ?? '');
$deviceId = $_POST['device_id'] ?? ($payload['device_id'] ?? '');
$deviceFingerprint = $_POST['device_fingerprint'] ?? ($payload['device_fingerprint'] ?? '');
$deviceId = normalize_device_id($deviceId);
$deviceFingerprint = normalize_device_fingerprint($deviceFingerprint);

if ($code === '') {
    http_response_code(400);
    echo json_encode(['ok' => false, 'status' => 'invalid', 'message' => 'Номер билета не передан.']);
    exit;
}

if ($deviceId === '') {
    http_response_code(400);
    echo json_encode(['ok' => false, 'status' => 'invalid', 'message' => 'Идентификатор устройства не передан.']);
    exit;
}

$status = get_code_status_payload($code, $shows, $deviceId, $deviceFingerprint);
$accessSeconds = get_access_seconds();

if (in_array($status['status'], ['invalid', 'expired', 'device_mismatch'], true)) {
    http_response_code(422);
    echo json_encode($status);
    exit;
}

$normalizedCode = $status['code'];
$show = $status['show'];
$now = time();

$existingTicket = read_activation_record($normalizedCode) ?: [];
$existingCreatedAt = isset($existingTicket['created_at'])
    ? (int) $existingTicket['created_at']
    : $now;

$existingActivatedAt = isset($existingTicket['activated_at'])
    ? (int) $existingTicket['activated_at']
    : 0;

// Если билет уже активен и мы просто перепривязываем тот же девайс по fingerprint,
// не продлеваем 10 часов, сохраняем исходное activated_at.
$effectiveActivatedAt = $existingActivatedAt > 0 ? $existingActivatedAt : $now;

$updatedTicket = array_merge($existingTicket, [
    'show' => $show,
    'ticket_status' => 'active',
    'device_id' => $deviceId,
    'device_fingerprint' => $deviceFingerprint,
    'activated_at' => $effectiveActivatedAt,
    'created_at' => $existingCreatedAt,
    'updated_at' => $now
]);

if (!write_activation_record($normalizedCode, $updatedTicket)) {
    http_response_code(500);
    echo json_encode([
        'ok' => false,
        'status' => 'storage_error',
        'message' => 'Не удалось сохранить активацию в хранилище.'
    ]);
    exit;
}

$saved = read_activation_record($normalizedCode) ?: [];
$savedDeviceId = $saved['device_id'] ?? null;
if ($savedDeviceId !== $deviceId) {
    http_response_code(500);
    echo json_encode([
        'ok' => false,
        'status' => 'storage_error',
        'message' => 'Активация не зафиксирована в хранилище.'
    ]);
    exit;
}

$expiresAt = $effectiveActivatedAt + $accessSeconds;

echo json_encode([
    'ok' => true,
    'status' => 'active',
    'message' => 'Билет успешно активирован.',
    'show' => $show,
    'code' => $normalizedCode,
    'activated_at' => $effectiveActivatedAt,
    'expires_at' => $expiresAt,
    'remaining_seconds' => max(0, $expiresAt - $now)
]);