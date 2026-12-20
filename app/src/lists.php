<?php
declare(strict_types=1);

/*
 * Shopping list and family dinners: two more TRMNL plugins run from this admin.
 * Neither has anything to do with calories or the meal plan.
 */

const AISLES = [
    'veg' => 'Fruit & veg',
    'meat' => 'Meat & fish',
    'dairy' => 'Dairy & eggs',
    'bakery' => 'Bakery',
    'cupboard' => 'Cupboard',
    'frozen' => 'Frozen',
    'drinks' => 'Drinks',
    'household' => 'Household',
    'other' => 'Other',
];

function migrate_lists(PDO $pdo): void
{
    $pdo->exec(<<<SQL
        CREATE TABLE IF NOT EXISTS shopping_items (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            qty TEXT NOT NULL DEFAULT '',
            aisle TEXT NOT NULL DEFAULT 'other',
            bought INTEGER NOT NULL DEFAULT 0,
            cleared INTEGER NOT NULL DEFAULT 0,
            added_at TEXT NOT NULL DEFAULT (datetime('now')),
            done_at TEXT
        );
        CREATE INDEX IF NOT EXISTS shopping_open ON shopping_items (cleared, aisle);
        CREATE TABLE IF NOT EXISTS family_dinners (
            date TEXT PRIMARY KEY,
            dish TEXT NOT NULL,
            note TEXT NOT NULL DEFAULT ''
        );
    SQL);
    foreach (['shopping_title' => 'Shopping list', 'dinners_title' => 'Family dinners'] as $k => $v) {
        if (setting($k, null, $pdo) === null) {
            set_setting($k, $v, $pdo);
        }
    }
}

// ---------- Shopping ----------

/** Items still on the list (not cleared), grouped by aisle in AISLES order. */
function shopping_open(): array
{
    $by = array_fill_keys(array_keys(AISLES), []);
    foreach (q('SELECT * FROM shopping_items WHERE cleared = 0 ORDER BY bought, name COLLATE NOCASE')->fetchAll() as $r) {
        $by[isset(AISLES[$r['aisle']]) ? $r['aisle'] : 'other'][] = $r;
    }
    return array_filter($by);
}

/** The aisle this item went in last time, for "same as last time". */
function shopping_guess_aisle(string $name): string
{
    $a = q('SELECT aisle FROM shopping_items WHERE name = ? COLLATE NOCASE ORDER BY id DESC LIMIT 1', [$name])->fetchColumn();
    return $a !== false && isset(AISLES[$a]) ? (string) $a : 'other';
}

/** Recently bought things not on the list now, for one-tap re-adding. */
function shopping_recent(int $limit = 16): array
{
    return q("SELECT name, aisle, MAX(id) AS last FROM shopping_items s
              WHERE cleared = 1 AND NOT EXISTS (SELECT 1 FROM shopping_items o WHERE o.cleared = 0 AND o.name = s.name COLLATE NOCASE)
              GROUP BY name COLLATE NOCASE ORDER BY COUNT(*) DESC, last DESC LIMIT $limit")->fetchAll();
}

/**
 * What the shopping plugin shows: items still to buy, as a flat list of aisle
 * headings and items so each layout can show as many rows as fit.
 */
function shopping_payload(): array
{
    $rows = [];
    $count = 0;
    foreach (shopping_open() as $aisle => $items) {
        $items = array_values(array_filter($items, fn($i) => !$i['bought']));
        if (!$items) {
            continue;
        }
        $rows[] = ['kind' => 'aisle', 'text' => AISLES[$aisle]];
        foreach ($items as $i) {
            $rows[] = ['kind' => 'item', 'text' => (string) $i['name'], 'qty' => (string) $i['qty']];
            $count++;
        }
    }
    return [
        'title' => setting('shopping_title', 'Shopping list'),
        'count' => $count,
        'rows' => $rows,
        'updated_at' => (new DateTimeImmutable('now', tz()))->format('D j M, H:i'),
    ];
}

// ---------- Family dinners ----------

function week_start(string $date): string
{
    $d = new DateTimeImmutable($date, tz());
    return $d->modify('-' . ((int) $d->format('N') - 1) . ' days')->format('Y-m-d');
}

/** Seven days from Monday $monday: [date => ['dish' => …, 'note' => …] or null]. */
function dinners_week(string $monday): array
{
    $out = [];
    $d = new DateTimeImmutable($monday, tz());
    for ($i = 0; $i < 7; $i++) {
        $out[$d->modify("+$i days")->format('Y-m-d')] = null;
    }
    $st = q('SELECT * FROM family_dinners WHERE date BETWEEN ? AND ?', [array_key_first($out), array_key_last($out)]);
    foreach ($st->fetchAll() as $r) {
        $out[$r['date']] = ['dish' => $r['dish'], 'note' => $r['note']];
    }
    return $out;
}

function dinners_payload(?DateTimeImmutable $now = null): array
{
    $now ??= new DateTimeImmutable('now', tz());
    $today = $now->format('Y-m-d');
    $monday = week_start($today);
    $days = [];
    $tonight = null;
    $tomorrow = null;
    $tomorrowDate = $now->modify('+1 day')->format('Y-m-d');
    foreach (dinners_week($monday) as $date => $d) {
        $dt = new DateTimeImmutable($date, tz());
        $row = [
            'dow' => $dt->format('D'),
            'day' => $dt->format('l'),
            'date' => $dt->format('j M'),
            'dish' => $d['dish'] ?? '',
            'note' => $d['note'] ?? '',
            'state' => $date < $today ? 'past' : ($date === $today ? 'today' : 'future'),
            'is_today' => $date === $today,
        ];
        $days[] = $row;
        if ($date === $today) {
            $tonight = $row;
        }
    }
    if (($t = q('SELECT dish, note FROM family_dinners WHERE date = ?', [$tomorrowDate])->fetch())) {
        $tomorrow = ['dish' => $t['dish'], 'note' => $t['note']];
    }
    return [
        'title' => setting('dinners_title', 'Family dinners'),
        'week_label' => 'Week of ' . (new DateTimeImmutable($monday, tz()))->format('j F'),
        'days' => $days,
        'tonight' => $tonight,
        'tomorrow' => $tomorrow,
        'has_any' => (bool) array_filter($days, fn($d) => $d['dish'] !== ''),
    ];
}
