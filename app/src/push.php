<?php
declare(strict_types=1);

/*
 * Instant updates: send a plugin's data to its larapaper webhook.
 *
 * Larapaper drops its cached screen image when the data changes, so the TRMNL
 * shows the new data on its next wake. Each plugin keeps its own settings,
 * prefixed: '' for the Meal Plan (webhook_url, push_hash, …), 'shopping_' and
 * 'dinners_' for the other two.
 *
 * A push is skipped when nothing visible changed since the last successful one,
 * unless $force is true.
 */

const PUSH_PLUGINS = ['' => 'Meal Plan', 'shopping_' => 'Shopping list', 'dinners_' => 'Family dinners'];

function push_payload(string $prefix, array $payload, bool $force = false): array
{
    $url = trim((string) setting($prefix . 'webhook_url', ''));
    if ($url === '') {
        return ['status' => 'off'];
    }

    $compare = $payload;
    unset($compare['updated_at']); // changes every minute; not worth a push on its own
    $hash = hash('sha256', json_encode($compare));

    if (!$force && hash_equals((string) setting($prefix . 'push_hash', ''), $hash)) {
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
        set_setting($prefix . 'push_hash', $hash);
        set_setting($prefix . 'push_last_ok', $now);
        set_setting($prefix . 'push_last_error', '');
        return ['status' => 'sent'];
    }
    $err = $code ? "HTTP $code: " . mb_substr(trim(strip_tags((string) $resp)), 0, 200) : 'Could not reach larapaper';
    set_setting($prefix . 'push_last_error', "$now · $err");
    return ['status' => 'error', 'error' => $err];
}

/** Today's meal plan. The payload never contains calories (see display_payload). */
function push_display(bool $force = false): array
{
    return push_payload('', display_payload(), $force);
}

function push_shopping(bool $force = false): array
{
    return push_payload('shopping_', shopping_payload(), $force);
}

function push_dinners(bool $force = false): array
{
    return push_payload('dinners_', dinners_payload(), $force);
}

/** Push every plugin whose data changed. Returns [prefix => result]. */
function push_all(bool $force = false): array
{
    return ['' => push_display($force), 'shopping_' => push_shopping($force), 'dinners_' => push_dinners($force)];
}
