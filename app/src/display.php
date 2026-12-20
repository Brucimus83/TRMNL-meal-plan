<?php
declare(strict_types=1);

require_once __DIR__ . '/weather.php';

function fmt_qty(float $q): string
{
    return rtrim(rtrim(number_format($q, 2, '.', ''), '0'), '.');
}

/**
 * Build the payload for the e-ink display.
 *
 * IMPORTANT: this is the only data that leaves the app for larapaper/TRMNL.
 * It must never contain calories. Items are rebuilt field by field from an
 * explicit allow-list so a new column can't leak through by accident.
 */
function display_payload(?DateTimeImmutable $now = null, ?array $planOverride = null): array
{
    $now ??= new DateTimeImmutable('now', tz());
    if ($planOverride) {
        // Template preview: show the template itself.
        $plan = $planOverride;
        $items = plan_items((int) $plan['id']);
        $note = trim((string) (($plan['override_note'] ?? '') ?: $plan['note']));
    } else {
        // Normal use: today's own record (created from the schedule if needed).
        $day = day_ensure($now->format('Y-m-d'));
        $items = [];
        foreach (day_items($day['date']) as $slot => $rows) {
            foreach ($rows as $r) {
                $items[$slot][] = ['name' => $r['name'], 'quantity' => $r['quantity'], 'portion_display' => $r['portion'], 'status' => $r['status']];
            }
        }
        $plan = $items ? ['name' => $day['plan_name']] : null;
        $note = trim((string) $day['note']);
    }
    $showPortions = setting('show_portions', '1') === '1';
    $hm = $now->format('H:i');

    $slots = slots();
    $nowIdx = null;
    foreach ($slots as $i => $s) {
        if ($s['time'] <= $hm) {
            $nowIdx = $i;
        }
    }
    $nextIdx = $nowIdx === null ? 0 : ($nowIdx + 1 < count($slots) ? $nowIdx + 1 : null);

    $meals = [];
    foreach ($slots as $i => $s) {
        $list = [];
        $ticked = 0;
        foreach ($items[$s['key']] ?? [] as $it) {
            $q = (float) $it['quantity'];
            // Only eaten and half are shown; skipped looks the same as not yet logged,
            // so the shared screen never calls out a missed food.
            $mark = in_array($it['status'] ?? '', ['eaten', 'half'], true) ? $it['status'] : '';
            $ticked += $mark !== '' ? 1 : 0;
            $list[] = [
                'name' => ($q != 1.0 ? fmt_qty($q) . ' × ' : '') . $it['name'],
                'portion' => $showPortions ? (string) $it['portion_display'] : '',
                'eaten' => $mark === 'eaten',
                'half' => $mark === 'half',
            ];
        }
        $state = $nowIdx === null ? 'upcoming' : ($i < $nowIdx ? 'past' : ($i === $nowIdx ? 'now' : 'upcoming'));
        $meals[] = [
            'key' => $s['key'],
            'label' => $s['label'],
            'time' => $s['time'],
            'state' => $state,
            'is_now' => $state === 'now',
            'is_next' => $i === $nextIdx,
            'items' => $list,
            'item_count' => count($list),
            'eaten_count' => $ticked,
            'done' => $list && $ticked === count($list),
        ];
    }

    return [
        'title' => setting('display_title', 'Meal Plan'),
        'has_plan' => (bool) $plan,
        'plan_name' => $plan['name'] ?? '',
        'note' => $note,
        'date' => $now->format('Y-m-d'),
        'date_long' => $now->format('l j F'),
        'date_short' => $now->format('D j M'),
        'updated_at' => $hm,
        'weather' => weather(),
        'current' => $nowIdx !== null ? $meals[$nowIdx] : null,
        'next' => $nextIdx !== null ? $meals[$nextIdx] : null,
        'meals' => $meals,
    ];
}
