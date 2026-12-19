<?php
declare(strict_types=1);

/**
 * Send today's display data to larapaper's webhook for the Meal Plan plugin.
 *
 * Larapaper drops its cached screen image when the data changes, so the TRMNL
 * shows the new data on its next wake. The payload is the same calorie-free
 * display_payload() the polling feed returns.
 *
 * Skips the request when nothing visible changed since the last successful push,
 * unless $force is true.
 */
function push_display(bool $force = false): array
{
    $url = trim((string) setting('webhook_url', ''));
    if ($url === '') {
        return ['status' => 'off'];
    }

    $payload = display_payload();
    $compare = $payload;
    unset($compare['updated_at']); // changes every minute; not worth a push on its own
    $hash = hash('sha256', json_encode($compare));

    if (!$force && hash_equals((string) setting('push_hash', ''), $hash)) {
        return ['status' => 'unchanged'];
    }

    $body = json_encode(['merge_variables' => $payload], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $ctx = stream_context_create(['http' => [
        'method' => 'POST',
        'header' => "Content-Type: application/json\r\nAccept: application/json\r\nUser-Agent: meal-plan-board\r\n",
        'content' => $body,
        'timeout' => 4,
        'ignore_errors' => true,
    ]]);
    $resp = @file_get_contents($url, false, $ctx);
    $code = 0;
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('#^HTTP/\S+ (\d{3})#', $h, $m)) {
            $code = (int) $m[1];
        }
    }

    $now = (new DateTimeImmutable('now', tz()))->format('Y-m-d H:i:s');
    if ($code >= 200 && $code < 300) {
        set_setting('push_hash', $hash);
        set_setting('push_last_ok', $now);
        set_setting('push_last_error', '');
        return ['status' => 'sent'];
    }
    $err = $code ? "HTTP $code: " . mb_substr(trim(strip_tags((string) $resp)), 0, 200) : 'Could not reach larapaper';
    set_setting('push_last_error', "$now · $err");
    return ['status' => 'error', 'error' => $err];
}
