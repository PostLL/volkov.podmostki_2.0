<?php

require_once __DIR__ . '/db-lib.php';

function get_email_log_file_path(): string
{
    return __DIR__ . '/../storage/email-log.json';
}

function append_email_log(array $entry): bool
{
    if (db_is_configured()) {
        return db_append_email_log($entry);
    }

    $path = get_email_log_file_path();
    $dir = dirname($path);

    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        return false;
    }

    $items = [];
    if (file_exists($path)) {
        $raw = file_get_contents($path);
        $decoded = $raw ? json_decode($raw, true) : [];
        if (is_array($decoded)) {
            $items = $decoded;
        }
    }

    $items[] = array_merge(['created_at' => time()], $entry);

    $json = json_encode($items, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        return false;
    }

    return file_put_contents($path, $json, LOCK_EX) !== false;
}

function build_ticket_email_message(string $showTitle, array $ticketIds): array
{
    $ticketLines = array_map(static function ($ticketId) {
        return '• ' . $ticketId;
    }, $ticketIds);

    $text = "Здравствуйте!\n\nВаши номера билетов для доступа к аудиоспектаклю «{$showTitle}»:\n"
        . implode("\n", $ticketLines)
        . "\n\nВведите номер билета на сайте плеера, чтобы активировать доступ. После активации билет будет привязан к текущему устройству, доступ действует 10 часов.\n";

    $htmlTickets = implode('', array_map(static function ($ticketId) {
        return '<li><strong>' . htmlspecialchars((string) $ticketId, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</strong></li>';
    }, $ticketIds));

    $html = '<p>Здравствуйте!</p>'
        . '<p>Ваши номера билетов для доступа к аудиоспектаклю «'
        . htmlspecialchars($showTitle, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
        . '»:</p><ul>' . $htmlTickets . '</ul>'
        . '<p>Введите номер билета на сайте плеера, чтобы активировать доступ. После активации билет будет привязан к текущему устройству, доступ действует 10 часов.</p>';

    return [
        'subject' => 'Ваши билеты для доступа к аудиоспектаклю',
        'text' => $text,
        'html' => $html
    ];
}

function send_ticket_email(string $email, string $showTitle, array $ticketIds): array
{
    $email = trim($email);
    $ticketIds = array_values(array_filter(array_map('strval', $ticketIds)));

    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || $ticketIds === []) {
        return ['ok' => false, 'status' => 'skipped', 'message' => 'Email или номера билетов не переданы.'];
    }

    $message = build_ticket_email_message($showTitle, $ticketIds);
    $apiUrl = getenv('NOTISEND_API_URL') ?: '';
    $apiToken = getenv('NOTISEND_API_TOKEN') ?: '';

    if ($apiUrl === '') {
        append_email_log([
            'status' => 'not_configured',
            'email' => $email,
            'show_title' => $showTitle,
            'ticket_ids' => $ticketIds,
            'subject' => $message['subject'],
            'text' => $message['text']
        ]);

        return [
            'ok' => true,
            'status' => 'not_configured',
            'message' => 'NOTISEND_API_URL не задан; письмо записано в storage/email-log.json.'
        ];
    }

    $payload = [
        'to' => $email,
        'email' => $email,
        'subject' => $message['subject'],
        'text' => $message['text'],
        'html' => $message['html']
    ];

    $headers = [
        'Content-Type: application/json; charset=utf-8',
        'Accept: application/json'
    ];

    if ($apiToken !== '') {
        $headers[] = 'Authorization: Bearer ' . $apiToken;
    }

    $context = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => implode("\r\n", $headers),
            'content' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'timeout' => 10,
            'ignore_errors' => true
        ]
    ]);

    $response = @file_get_contents($apiUrl, false, $context);
    $statusLine = $http_response_header[0] ?? '';
    $isSuccess = preg_match('/\s2\d\d\s/', $statusLine) === 1;

    append_email_log([
        'status' => $isSuccess ? 'sent' : 'failed',
        'email' => $email,
        'show_title' => $showTitle,
        'ticket_ids' => $ticketIds,
        'http_status' => $statusLine,
        'response' => is_string($response) ? substr($response, 0, 1000) : null
    ]);

    return [
        'ok' => $isSuccess,
        'status' => $isSuccess ? 'sent' : 'failed',
        'message' => $isSuccess ? 'Письмо отправлено.' : 'Не удалось отправить письмо через NotiSend.',
        'http_status' => $statusLine
    ];
}
