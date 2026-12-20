<?php
declare(strict_types=1);

require_once __DIR__ . "/days.php";
require_once __DIR__ . "/lists.php";

const DEFAULT_SLOTS = [
    ['breakfast', 'Breakfast', '08:00'],
    ['snack1',    'Snack 1',   '10:30'],
    ['lunch',     'Lunch',     '12:30'],
    ['snack2',    'Snack 2',   '15:30'],
    ['dinner',    'Dinner',    '18:00'],
    ['snack3',    'Snack 3',   '20:30'],
];

function db(): PDO
{
    static $pdo = null;
    if ($pdo) {
        return $pdo;
    }
    $dir = getenv('DATA_DIR') ?: dirname(__DIR__) . '/data';
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    $pdo = new PDO('sqlite:' . $dir . '/mealplan.sqlite');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA journal_mode = WAL');
    migrate($pdo);
    return $pdo;
}

function migrate(PDO $pdo): void
{
    $pdo->exec(<<<SQL
        CREATE TABLE IF NOT EXISTS settings (key TEXT PRIMARY KEY, value TEXT);
        CREATE TABLE IF NOT EXISTS slots (
            key TEXT PRIMARY KEY, label TEXT NOT NULL, time TEXT NOT NULL, sort INTEGER NOT NULL
        );
        CREATE TABLE IF NOT EXISTS foods (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            calories INTEGER NOT NULL DEFAULT 0,
            portion TEXT NOT NULL DEFAULT '',
            notes TEXT NOT NULL DEFAULT '',
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE IF NOT EXISTS plans (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            note TEXT NOT NULL DEFAULT '',
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE IF NOT EXISTS plan_items (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            plan_id INTEGER NOT NULL REFERENCES plans(id) ON DELETE CASCADE,
            slot_key TEXT NOT NULL,
            food_id INTEGER NOT NULL REFERENCES foods(id) ON DELETE RESTRICT,
            portion TEXT,
            quantity REAL NOT NULL DEFAULT 1,
            sort INTEGER NOT NULL DEFAULT 0
        );
        CREATE TABLE IF NOT EXISTS weekday_plans (
            weekday INTEGER PRIMARY KEY,
            plan_id INTEGER REFERENCES plans(id) ON DELETE SET NULL
        );
        CREATE TABLE IF NOT EXISTS date_overrides (
            date TEXT PRIMARY KEY,
            plan_id INTEGER NOT NULL REFERENCES plans(id) ON DELETE CASCADE,
            note TEXT NOT NULL DEFAULT ''
        );
    SQL);
    migrate_days($pdo);
    migrate_lists($pdo);

    if ((int) $pdo->query('SELECT COUNT(*) FROM slots')->fetchColumn() === 0) {
        $ins = $pdo->prepare('INSERT INTO slots (key, label, time, sort) VALUES (?, ?, ?, ?)');
        foreach (DEFAULT_SLOTS as $i => [$k, $l, $t]) {
            $ins->execute([$k, $l, $t, $i]);
        }
    }
    if (setting('api_token') === null) {
        set_setting('api_token', bin2hex(random_bytes(16)), $pdo);
    }
    foreach (['timezone' => getenv('TZ') ?: 'Europe/London', 'display_title' => 'Meal Plan', 'show_portions' => '1', 'weather_place' => 'Gamlingay', 'weather_lat' => '52.156', 'weather_lon' => '-0.191'] as $k => $v) {
        if (setting($k, null, $pdo) === null) {
            set_setting($k, $v, $pdo);
        }
    }
}

function setting(string $key, ?string $default = null, ?PDO $pdo = null): ?string
{
    $st = ($pdo ?? db())->prepare('SELECT value FROM settings WHERE key = ?');
    $st->execute([$key]);
    $v = $st->fetchColumn();
    return $v === false ? $default : (string) $v;
}

function set_setting(string $key, string $value, ?PDO $pdo = null): void
{
    ($pdo ?? db())->prepare('INSERT INTO settings (key, value) VALUES (?, ?)
        ON CONFLICT(key) DO UPDATE SET value = excluded.value')->execute([$key, $value]);
}

function q(string $sql, array $params = []): PDOStatement
{
    $st = db()->prepare($sql);
    $st->execute($params);
    return $st;
}

function slots(): array
{
    return q('SELECT * FROM slots ORDER BY sort')->fetchAll();
}

function tz(): DateTimeZone
{
    try {
        return new DateTimeZone(setting('timezone', 'Europe/London'));
    } catch (Exception) {
        return new DateTimeZone('UTC');
    }
}

/** Plan in effect for a date: a date override wins, otherwise the weekday plan. */
function plan_for_date(DateTimeImmutable $date): ?array
{
    $o = q('SELECT p.*, o.note AS override_note FROM date_overrides o JOIN plans p ON p.id = o.plan_id WHERE o.date = ?',
        [$date->format('Y-m-d')])->fetch();
    if ($o) {
        $o['source'] = 'override';
        return $o;
    }
    $w = q('SELECT p.* FROM weekday_plans w JOIN plans p ON p.id = w.plan_id WHERE w.weekday = ?',
        [(int) $date->format('N')])->fetch();
    if ($w) {
        $w['source'] = 'weekday';
        $w['override_note'] = '';
        return $w;
    }
    return null;
}

/** Items of a plan grouped by slot key, including calories (admin use only). */
function plan_items(int $planId): array
{
    $rows = q('SELECT i.*, f.name, f.calories, f.portion AS default_portion
        FROM plan_items i JOIN foods f ON f.id = i.food_id
        WHERE i.plan_id = ? ORDER BY i.sort, i.id', [$planId])->fetchAll();
    $out = [];
    foreach ($rows as $r) {
        $r['portion_display'] = ($r['portion'] !== null && $r['portion'] !== '') ? $r['portion'] : $r['default_portion'];
        $r['kcal'] = (int) round($r['calories'] * (float) $r['quantity']);
        $out[$r['slot_key']][] = $r;
    }
    return $out;
}
