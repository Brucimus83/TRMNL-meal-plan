<?php
declare(strict_types=1);

/*
 * Per-day meal records.
 *
 * Each date gets its own copy of a template's meals (days + day_items), so a day
 * can be changed and logged without touching the template. Food names, portions and
 * calories are copied in, so history keeps what was planned at the time.
 *
 * A day that nobody has changed yet ("follows the schedule") is re-copied from its
 * scheduled template whenever templates, foods or the schedule change. The first edit
 * or logged item detaches it, and from then on it only changes when edited directly.
 */

const ITEM_STATUSES = ['' => 'Not logged', 'eaten' => 'Eaten', 'half' => 'Half', 'skipped' => 'Skipped'];

function migrate_days(PDO $pdo): void
{
    $pdo->exec(<<<SQL
        CREATE TABLE IF NOT EXISTS days (
            date TEXT PRIMARY KEY,
            plan_id INTEGER REFERENCES plans(id) ON DELETE SET NULL,
            plan_name TEXT NOT NULL DEFAULT '',
            note TEXT NOT NULL DEFAULT '',
            follows_schedule INTEGER NOT NULL DEFAULT 1,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE IF NOT EXISTS day_items (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            date TEXT NOT NULL REFERENCES days(date) ON DELETE CASCADE,
            slot_key TEXT NOT NULL,
            food_id INTEGER REFERENCES foods(id) ON DELETE SET NULL,
            name TEXT NOT NULL,
            calories INTEGER NOT NULL DEFAULT 0,
            portion TEXT NOT NULL DEFAULT '',
            quantity REAL NOT NULL DEFAULT 1,
            status TEXT NOT NULL DEFAULT '',
            extra INTEGER NOT NULL DEFAULT 0,
            sort INTEGER NOT NULL DEFAULT 0
        );
        CREATE INDEX IF NOT EXISTS day_items_date ON day_items(date, slot_key, sort);
    SQL);
}

function today_str(): string
{
    return (new DateTimeImmutable('now', tz()))->format('Y-m-d');
}

function valid_date(string $d): bool
{
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $d);
    return $dt !== false && $dt->format('Y-m-d') === $d;
}

function day_get(string $date): ?array
{
    return q('SELECT * FROM days WHERE date = ?', [$date])->fetch() ?: null;
}

/** Copy a template's meals into a day, replacing what the day had. */
function day_fill(string $date, ?int $planId, bool $followsSchedule, string $note = ''): void
{
    $plan = $planId ? q('SELECT * FROM plans WHERE id = ?', [$planId])->fetch() : null;
    $pdo = db();
    $own = !$pdo->inTransaction();
    if ($own) {
        $pdo->beginTransaction();
    }
    q('INSERT INTO days (date, plan_id, plan_name, note, follows_schedule) VALUES (?, ?, ?, ?, ?)
        ON CONFLICT(date) DO UPDATE SET plan_id = excluded.plan_id, plan_name = excluded.plan_name,
        note = excluded.note, follows_schedule = excluded.follows_schedule',
        [$date, $plan['id'] ?? null, $plan['name'] ?? '', $note !== '' ? $note : (string) ($plan['note'] ?? ''), $followsSchedule ? 1 : 0]);
    q('DELETE FROM day_items WHERE date = ?', [$date]);
    if ($plan) {
        q("INSERT INTO day_items (date, slot_key, food_id, name, calories, portion, quantity, sort)
            SELECT ?, i.slot_key, i.food_id, f.name, f.calories,
                   CASE WHEN i.portion IS NOT NULL AND i.portion <> '' THEN i.portion ELSE f.portion END,
                   i.quantity, i.sort
            FROM plan_items i JOIN foods f ON f.id = i.food_id WHERE i.plan_id = ? ORDER BY i.sort, i.id",
            [$date, $plan['id']]);
    }
    if ($own) {
        $pdo->commit();
    }
}

/** Fill a day from whatever the schedule says for that date. */
function day_fill_from_schedule(string $date): void
{
    $p = plan_for_date(new DateTimeImmutable($date, tz()));
    day_fill($date, $p ? (int) $p['id'] : null, true, $p ? (string) $p['override_note'] : '');
}

/** The day's record, created from the schedule if it doesn't exist yet. */
function day_ensure(string $date): array
{
    if (!day_get($date)) {
        day_fill_from_schedule($date);
    }
    return day_get($date);
}

/** Mark a day as changed by hand, so schedule and template edits stop replacing it. */
function day_detach(string $date): void
{
    q('UPDATE days SET follows_schedule = 0 WHERE date = ?', [$date]);
}

/** Re-copy today's and future days that nobody has changed yet. Cheap; runs after admin edits. */
function days_resync(): void
{
    foreach (q('SELECT date FROM days WHERE follows_schedule = 1 AND date >= ?', [today_str()])->fetchAll(PDO::FETCH_COLUMN) as $d) {
        day_fill_from_schedule($d);
    }
}

/** After a food is edited, carry the new name/calories/portion into today's and future changed days. Past days keep their history. */
function days_apply_food_edit(int $foodId, array $old, array $new): void
{
    $t = today_str();
    q('UPDATE day_items SET name = ?, calories = ? WHERE food_id = ? AND date >= ?', [$new['name'], $new['calories'], $foodId, $t]);
    q('UPDATE day_items SET portion = ? WHERE food_id = ? AND date >= ? AND portion = ?', [$new['portion'], $foodId, $t, $old['portion']]);
}

function status_factor(string $status): float
{
    return ['eaten' => 1.0, 'half' => 0.5][$status] ?? 0.0;
}

/** Items for a day grouped by slot, with calories (admin use only). */
function day_items(string $date): array
{
    $out = [];
    foreach (q('SELECT * FROM day_items WHERE date = ? ORDER BY extra, sort, id', [$date])->fetchAll() as $r) {
        $r['kcal'] = (int) round($r['calories'] * (float) $r['quantity']);
        $r['eaten_kcal'] = (int) round($r['kcal'] * status_factor($r['status']));
        $out[$r['slot_key']][] = $r;
    }
    return $out;
}

const DAY_TOTALS_SQL = "SELECT d.date, d.plan_name, d.follows_schedule,
        COALESCE(SUM(CASE WHEN i.extra = 0 THEN i.calories * i.quantity END), 0) AS planned,
        COALESCE(SUM(i.calories * i.quantity * CASE i.status WHEN 'eaten' THEN 1.0 WHEN 'half' THEN 0.5 ELSE 0 END), 0) AS eaten,
        COUNT(i.id) AS items,
        COALESCE(SUM(CASE WHEN i.status <> '' THEN 1 ELSE 0 END), 0) AS logged,
        COALESCE(SUM(i.extra), 0) AS extras
    FROM days d LEFT JOIN day_items i ON i.date = d.date";

function day_totals(string $date): array
{
    $r = q(DAY_TOTALS_SQL . ' WHERE d.date = ? GROUP BY d.date', [$date])->fetch();
    return $r ? normalise_totals($r) : ['date' => $date, 'planned' => 0, 'eaten' => 0, 'items' => 0, 'logged' => 0, 'extras' => 0];
}

/** Totals for every recorded day in a date range, keyed by date. */
function days_totals(string $from, string $to): array
{
    $out = [];
    foreach (q(DAY_TOTALS_SQL . ' WHERE d.date BETWEEN ? AND ? GROUP BY d.date ORDER BY d.date', [$from, $to])->fetchAll() as $r) {
        $out[$r['date']] = normalise_totals($r);
    }
    return $out;
}

function normalise_totals(array $r): array
{
    foreach (['planned', 'eaten'] as $k) {
        $r[$k] = (int) round((float) $r[$k]);
    }
    foreach (['items', 'logged', 'extras', 'follows_schedule'] as $k) {
        $r[$k] = (int) ($r[$k] ?? 0);
    }
    return $r;
}

function kcal_target(): ?int
{
    $t = (int) setting('kcal_target', '0');
    return $t > 0 ? $t : null;
}
