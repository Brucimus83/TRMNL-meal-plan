<?php
declare(strict_types=1);

require __DIR__ . '/../src/db.php';
require __DIR__ . '/../src/http.php';
require __DIR__ . '/../src/display.php';
require __DIR__ . '/../src/preview.php';
require __DIR__ . '/../src/push.php';
require __DIR__ . '/../src/suntzu.php';

$method = $_SERVER['REQUEST_METHOD'];
$path = rtrim(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/', '/') ?: '/';

// ---------- Public endpoints (no session) ----------

if ($path === '/health') {
    json_out(['ok' => true]);
}

// Polling feeds for the three larapaper plugins. All use the same display token.
$feeds = ['/api/today' => 'display_payload', '/api/display' => 'display_payload', '/api/shopping' => 'shopping_payload', '/api/dinners' => 'dinners_payload'];
if (isset($feeds[$path])) {
    $token = (string) ($_GET['token'] ?? '');
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if ($token === '' && str_starts_with($auth, 'Bearer ')) {
        $token = substr($auth, 7);
    }
    if (!hash_equals((string) setting('api_token'), $token)) {
        json_out(['error' => 'Invalid or missing token'], 401);
    }
    json_out($feeds[$path]());
}

// Read by the suntzu-api container. Only says which joke sources are switched on.
if ($path === '/api/suntzu-sources') {
    json_out(['sources' => suntzu_enabled()]);
}

// ---------- Session ----------

session_name('mealplan');
session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'lifetime' => 60 * 60 * 24 * 30]);
ini_set('session.gc_maxlifetime', (string) (60 * 60 * 24 * 30));
session_save_path((getenv('DATA_DIR') ?: dirname(__DIR__) . '/data'));
session_start();

if ($method === 'POST') {
    check_csrf();
    // After any admin change (food, plan, schedule, settings), send the display data to
    // larapaper if what today's screen shows has changed. Runs after the page is handled.
    if (is_logged_in()) {
        register_shutdown_function(function (): void {
            try {
                // Days nobody has changed yet pick up template, food and schedule edits.
                days_resync();
                push_all();
            } catch (Throwable) {
            }
        });
    }
}

$needsSetup = setting('admin_password_hash') === null;

if ($needsSetup && $path !== '/setup') {
    redirect('/setup');
}

if ($path === '/setup') {
    if (!$needsSetup) {
        redirect('/login');
    }
    $err = '';
    if ($method === 'POST') {
        $p = (string) ($_POST['password'] ?? '');
        if (strlen($p) < 8) {
            $err = 'Use at least 8 characters.';
        } elseif ($p !== ($_POST['confirm'] ?? '')) {
            $err = 'The two passwords don\'t match.';
        } else {
            set_setting('admin_password_hash', password_hash($p, PASSWORD_DEFAULT));
            session_regenerate_id(true);
            $_SESSION['admin'] = true;
            flash('Admin password set. Start by adding some foods.');
            redirect('/foods');
        }
    }
    page('Set up', '<div class="narrow"><h1>Set an admin password</h1><p class="muted">This password protects the plans and calorie information. Anyone with it can edit meal plans.</p>'
        . ($err ? '<div class="flash flash-err">' . h($err) . '</div>' : '')
        . '<form method="post" class="stack">' . csrf_field()
        . '<label>Password<input type="password" name="password" id="password" required minlength="8" autocomplete="new-password"></label>'
        . '<label>Confirm password<input type="password" name="confirm" id="confirm" required autocomplete="new-password"></label>'
        . '<button class="btn solid" type="submit">Save password</button></form></div>');
}

if ($path === '/login') {
    $err = '';
    if ($method === 'POST') {
        if (password_verify((string) ($_POST['password'] ?? ''), (string) setting('admin_password_hash'))) {
            session_regenerate_id(true);
            $_SESSION['admin'] = true;
            redirect('/');
        }
        usleep(500000);
        $err = 'That password isn\'t right.';
    }
    page('Log in', '<div class="narrow"><h1>Log in</h1>'
        . ($err ? '<div class="flash flash-err">' . h($err) . '</div>' : '')
        . '<form method="post" class="stack">' . csrf_field()
        . '<label>Admin password<input type="password" name="password" id="password" required autofocus autocomplete="current-password"></label>'
        . '<button class="btn solid" type="submit">Log in</button></form></div>');
}

if (!is_logged_in()) {
    redirect('/login');
}

if ($path === '/logout' && $method === 'POST') {
    session_destroy();
    redirect('/login');
}

// ---------- Helpers for pages ----------

function plan_options(?int $selected, bool $allowNone = true): string
{
    $o = $allowNone ? '<option value="">No plan</option>' : '';
    foreach (q('SELECT id, name FROM plans ORDER BY name')->fetchAll() as $p) {
        $sel = (int) $p['id'] === $selected ? ' selected' : '';
        $o .= '<option value="' . (int) $p['id'] . "\"$sel>" . h($p['name']) . '</option>';
    }
    return $o;
}

function kcal(int $n): string
{
    return number_format($n) . ' kcal';
}

function find_plan(int $id): array
{
    $p = q('SELECT * FROM plans WHERE id = ?', [$id])->fetch();
    if (!$p) {
        http_response_code(404);
        page('Not found', '<h1>That plan doesn\'t exist</h1><p><a href="/plans">Back to plans</a></p>');
    }
    return $p;
}

function food_options(): string
{
    $o = '<option value="">Choose a food…</option>';
    foreach (q('SELECT id, name, portion, calories FROM foods ORDER BY name COLLATE NOCASE')->fetchAll() as $f) {
        $o .= '<option value="' . (int) $f['id'] . '">' . h($f['name']) . ($f['portion'] !== '' ? ' · ' . h($f['portion']) : '') . ' (' . (int) $f['calories'] . ' kcal)</option>';
    }
    return $o;
}

/** A food picked from the list, or a new one created from the new_* fields. Returns its id or 0. */
function food_from_form(): int
{
    $foodId = (int) post('food_id');
    if (!$foodId && post('new_name') !== '') {
        q('INSERT INTO foods (name, calories, portion) VALUES (?, ?, ?)', [post('new_name'), max(0, (int) post('new_calories', '0')), post('new_portion')]);
        $foodId = (int) db()->lastInsertId();
        flash('Added “' . post('new_name') . '” to the food library.');
    }
    return $foodId;
}

const ADD_FIELDS = ['food_id', 'quantity', 'portion', 'as', 'new_name', 'new_portion', 'new_calories'];

/** Remember an add-food error for one meal's form, with what was typed, so the card can show it. */
function add_error(string $form, string $slot): void
{
    $msg = (post('new_portion') !== '' || post('new_calories') !== '')
        ? 'Give the new food a name, or choose a food from the list.'
        : 'Choose a food from the list, or fill in a new food.';
    $old = [];
    foreach (ADD_FIELDS as $k) {
        $old[$k] = post($k);
    }
    $_SESSION['add_err'] = ['form' => $form, 'slot' => $slot, 'msg' => $msg, 'old' => $old];
}

/** The add-food form for one meal card. $form identifies the page (e.g. "plan:3" or "day:2026-12-20"). */
function add_food_form(string $action, string $form, string $sk, string $foodOpts, bool $withAs, string $detailsAttr = ''): string
{
    $e = $_SESSION['add_err'] ?? null;
    if ($e && ($e['form'] !== $form || $e['slot'] !== $sk)) {
        $e = null;
    }
    $old = $e['old'] ?? [];
    $v = fn(string $k, string $d = '') => h($old[$k] ?? $d);
    $opts = $foodOpts;
    if (!empty($old['food_id'])) {
        $opts = str_replace('<option value="' . (int) $old['food_id'] . '">', '<option value="' . (int) $old['food_id'] . '" selected>', $opts);
    }
    $newOpen = ($old['new_name'] ?? '') . ($old['new_portion'] ?? '') . ($old['new_calories'] ?? '') !== '';
    $inv = $e ? ' aria-invalid="true" aria-describedby="add-err-' . $sk . '"' : '';
    $as = '';
    if ($withAs) {
        $extra = ($old['as'] ?? '') === 'extra' ? ' selected' : '';
        $as = '<select name="as" id="add-as-' . $sk . '" aria-label="Add as"><option value="planned">Add to the plan</option><option value="extra"' . $extra . '>Extra, already eaten</option></select>';
    }
    return '<details class="adder"' . ($e ? ' open' : $detailsAttr) . '><summary class="btn">+ Add food</summary>'
        . '<form method="post" action="' . $action . '" class="add">' . csrf_field()
        . ($e ? '<p class="field-err" role="alert" id="add-err-' . $sk . '">' . h($e['msg']) . '</p>' : '')
        . '<input type="hidden" name="slot_key" value="' . $sk . '">'
        . '<select name="food_id" id="add-food-' . $sk . '" aria-label="Food"' . $inv . '>' . $opts . '</select>'
        . '<div class="add-row"><input type="number" name="quantity" id="add-qty-' . $sk . '" value="' . $v('quantity', '1') . '" step="0.25" min="0.25" aria-label="Quantity" title="Quantity (multiplies calories)">'
        . '<input name="portion" id="add-portion-' . $sk . '" value="' . $v('portion') . '" placeholder="Portion (optional)" aria-label="Portion override"></div>'
        . $as
        . '<details class="newfood"' . ($newOpen ? ' open' : '') . '><summary>Not in the list? Create a new food</summary><div class="newfood-fields">'
        . '<label>Name<input name="new_name" id="new-name-' . $sk . '" value="' . $v('new_name') . '"' . ($e && $newOpen ? ' aria-invalid="true" aria-describedby="add-err-' . $sk . '"' : '') . '></label>'
        . '<label>Default portion<input name="new_portion" id="new-portion-' . $sk . '" value="' . $v('new_portion') . '" placeholder="e.g. 1 bowl"></label>'
        . '<label>Calories<input type="number" name="new_calories" id="new-kcal-' . $sk . '" value="' . $v('new_calories') . '" min="0" inputmode="numeric"></label>'
        . '<p class="muted small">Leave the list above on “Choose a food…” and press Add below.</p></div></details>'
        . '<button class="btn solid add-submit" type="submit">Add</button>'
        . '</form></details>';
}

function long_date(string $date): string
{
    return (new DateTimeImmutable($date))->format('l j F Y');
}

/** Stat tiles and progress bar for a day's totals. */
function day_summary(array $t): string
{
    $target = kcal_target();
    $goal = $target ?? $t['planned'];
    $pct = $goal > 0 ? (int) round($t['eaten'] / $goal * 100) : 0;
    $tiles = '<div class="tile"><span>Eaten</span><b>' . kcal($t['eaten']) . '</b></div>'
        . '<div class="tile"><span>Planned</span><b>' . kcal($t['planned']) . '</b></div>'
        . ($target ? '<div class="tile"><span>Target</span><b>' . kcal($target) . '</b></div>' : '')
        . '<div class="tile"><span>Logged</span><b>' . $t['logged'] . ' of ' . $t['items'] . '</b></div>';
    $bar = $goal > 0
        ? '<div class="meter" role="img" aria-label="' . $pct . '% of ' . ($target ? 'target' : 'planned') . '"><i style="width:' . min(100, $pct) . '%"></i></div>'
          . '<p class="muted small">' . $pct . '% of ' . ($target ? 'the daily target' : 'the planned amount') . ($t['extras'] ? ' · includes ' . $t['extras'] . ' extra' . ($t['extras'] > 1 ? 's' : '') : '') . '</p>'
        : '';
    return '<section class="card daysum"><div class="sum"><span class="pill priv" title="Calories are never sent to the display">Admin only</span></div><div class="tiles">' . $tiles . '</div>' . $bar . '</section>';
}

/** The day page: one date's own meals, with logging. Used for Today and for /day/YYYY-MM-DD. */
function day_page(string $date): never
{
    $today = today_str();
    $isToday = $date === $today;
    $dt = new DateTimeImmutable($date);
    $prev = $dt->modify('-1 day')->format('Y-m-d');
    $next = $dt->modify('+1 day')->format('Y-m-d');
    $base = '/day/' . $date;

    $nav = '<div class="daynav"><a class="btn" href="/day/' . $prev . '" aria-label="Previous day">‹</a>'
        . '<form method="get" action="/day"><input type="date" name="d" id="day-picker" value="' . h($date) . '" aria-label="Go to date" onchange="this.form.submit()"></form>'
        . '<a class="btn" href="/day/' . $next . '" aria-label="Next day">›</a>'
        . ($isToday ? '' : '<a class="btn" href="/">Today</a>') . '</div>';
    $head = '<div class="top"><div><h1>' . ($isToday ? 'Today' : h($dt->format('D j M'))) . '</h1><p class="muted">' . h(long_date($date)) . '</p></div>' . $nav . '</div>';

    // Past dates are never filled in automatically, so history isn't invented.
    $day = ($date >= $today) ? day_ensure($date) : day_get($date);
    if (!$day) {
        $body = $head . '<section class="card"><h2>No record for this day</h2><p class="muted">Nothing was tracked on this date. You can create it now from a template, for example to log it after the fact.</p>'
            . '<form method="post" action="' . $base . '/template" class="add-row">' . csrf_field()
            . '<select name="plan_id" id="day-template" aria-label="Template">' . plan_options(null) . '</select>'
            . '<button class="btn solid" type="submit">Create day</button></form></section>';
        page(long_date($date), $body, $isToday ? 'Today' : 'History');
    }

    $items = day_items($date);
    $foodOpts = food_options();
    $cards = '';
    $jump = '';
    foreach (slots() as $s) {
        $list = $items[$s['key']] ?? [];
        $planned = array_sum(array_map(fn($r) => $r['extra'] ? 0 : $r['kcal'], $list));
        $eaten = array_sum(array_column($list, 'eaten_kcal'));
        $rows = '';
        foreach ($list as $it) {
            $ib = $base . '/items/' . (int) $it['id'];
            $seg = '';
            foreach (['eaten' => '✓ Eaten', 'half' => '½ Half', 'skipped' => '✕ Skipped'] as $v => $lbl) {
                $on = $it['status'] === $v;
                $seg .= '<button class="seg-b' . ($on ? ' on' : '') . '" name="status" value="' . $v . '" aria-pressed="' . ($on ? 'true' : 'false') . '">' . $lbl . '</button>';
            }
            $rows .= '<li class="item' . ($it['status'] !== '' ? ' st-' . h($it['status']) : '') . '"><div class="item-main"><span>' . ((float) $it['quantity'] != 1.0 ? fmt_qty((float) $it['quantity']) . ' × ' : '') . h($it['name'])
                . ($it['portion'] !== '' ? ' <span class="muted">' . h($it['portion']) . '</span>' : '')
                . ($it['extra'] ? ' <span class="pill">Extra</span>' : '') . '</span>'
                . '<span class="kc">' . number_format($it['kcal']) . '</span></div>'
                . '<div class="item-actions"><form method="post" action="' . $ib . '/status" class="seg">' . csrf_field() . $seg . '</form>'
                . '<details class="edit"><summary class="icon" title="Edit amount">Edit</summary><form method="post" action="' . $ib . '/update" class="inline">' . csrf_field()
                . '<label>Qty<input type="number" name="quantity" step="0.25" min="0.25" value="' . h(fmt_qty((float) $it['quantity'])) . '"></label>'
                . '<label>Portion<input name="portion" value="' . h($it['portion']) . '"></label>'
                . '<button class="btn" type="submit">Save</button></form></details>'
                . '<form method="post" action="' . $ib . '/delete">' . csrf_field() . '<button class="icon danger" title="Remove from this day" aria-label="Remove">Remove</button></form>'
                . '</div></li>';
        }
        if ($rows === '') {
            $rows = '<li class="muted small">Nothing planned.</li>';
        }
        $sk = h($s['key']);
        $jump .= '<a href="#slot-' . $sk . '">' . h($s['label']) . ' <span>' . count($list) . '</span></a>';
        $cards .= '<section class="slot" id="slot-' . $sk . '"><div class="sh"><b>' . h($s['label']) . ' · ' . h($s['time']) . '</b><span class="pill" title="Eaten / planned kcal">' . number_format($eaten) . ' / ' . number_format($planned) . '</span></div>'
            . '<ul class="items">' . $rows . '</ul>'
            . add_food_form($base . '/items', 'day:' . $date, $sk, $foodOpts, true)
            . '</section>';
    }
    unset($_SESSION['add_err']);

    $src = $day['plan_name'] !== '' ? '<b>' . h($day['plan_name']) . '</b>' : '<b>no template</b>';
    $state = $day['follows_schedule']
        ? 'Uses ' . $src . ' from the schedule. Template changes still apply until you change or log anything here.'
        : 'Started from ' . $src . ', then changed here. Template changes no longer apply to this day.';
    $tpl = '<details class="card fold"><summary><h2>Template &amp; note</h2></summary>'
        . '<p class="muted small">' . $state . '</p>'
        . '<form method="post" action="' . $base . '/template" class="grid-form">' . csrf_field()
        . '<label class="span2">Replace this day\'s meals with<select name="plan_id" id="day-template">' . plan_options($day['plan_id'] !== null ? (int) $day['plan_id'] : null) . '</select></label>'
        . '<label class="check span2" style="align-self:end"><input type="checkbox" name="confirm" required id="day-template-confirm"> Replace meals and clear what\'s logged</label>'
        . '<div class="span"><button class="btn" type="submit">Use template</button></div></form>'
        . (!$day['follows_schedule'] ? '<form method="post" action="' . $base . '/reset" class="danger-zone">' . csrf_field()
            . '<label class="check"><input type="checkbox" required id="day-reset-confirm"> Clear changes and logging</label><button class="btn" type="submit">Go back to the schedule</button></form>' : '')
        . '<form method="post" action="' . $base . '/note" class="grid-form">' . csrf_field()
        . '<label class="span">Note on the display for this day<input name="note" id="day-note" maxlength="80" value="' . h($day['note']) . '" placeholder="Optional encouraging note"></label>'
        . '<div class="span"><button class="btn" type="submit">Save note</button></div></form></details>';

    $body = $head . day_summary(day_totals($date))
        . (!$items ? '<div class="flash flash-warn">No meals for this day yet. Add foods below, or pick a template under Template &amp; note.</div>' : '')
        . '<nav class="jump" aria-label="Meals">' . $jump . '</nav>'
        . '<div class="slots">' . $cards . '</div>' . $tpl;
    if ($isToday) {
        $body .= '<details class="card fold" data-desktop-open><summary><h2>What the display shows</h2></summary><p class="muted small">Approximate preview. Calories and logging are never part of the display data.</p><div class="scroller">' . eink_html(display_payload()) . '</div></details>';
    }
    page($isToday ? 'Today' : long_date($date), $body, $isToday ? 'Today' : 'History');
}

// ---------- Today and individual days ----------

if ($path === '/') {
    day_page(today_str());
}

if ($path === '/day') {
    $d = (string) ($_GET['d'] ?? '');
    redirect(valid_date($d) ? '/day/' . $d : '/');
}

if (preg_match('#^/day/(\d{4}-\d{2}-\d{2})(?:/(.+))?$#', $path, $m)) {
    $date = $m[1];
    $action = $m[2] ?? '';
    if (!valid_date($date)) {
        redirect('/');
    }
    $back = '/day/' . $date;
    if ($method === 'POST') {
        if ($action === 'template') {
            $pid = (int) post('plan_id');
            day_fill($date, $pid ?: null, false);
            flash($pid ? 'Meals replaced from the template.' : 'Day cleared.');
            redirect($back);
        }
        if ($action === 'reset') {
            day_fill_from_schedule($date);
            flash('This day follows the schedule again.');
            redirect($back);
        }
        $day = day_get($date);
        if (!$day) {
            redirect($back);
        }
        if ($action === 'note') {
            q('UPDATE days SET note = ? WHERE date = ?', [mb_substr(post('note'), 0, 80), $date]);
            day_detach($date);
            redirect($back);
        }
        if ($action === 'items') {
            $slot = post('slot_key');
            if (!in_array($slot, array_column(slots(), 'key'), true)) {
                redirect($back);
            }
            $foodId = food_from_form();
            $f = $foodId ? q('SELECT * FROM foods WHERE id = ?', [$foodId])->fetch() : null;
            if (!$f) {
                add_error('day:' . $date, $slot);
                redirect($back . '#slot-' . $slot);
            }
            $qty = (float) str_replace(',', '.', post('quantity', '1'));
            $extra = post('as') === 'extra';
            $sort = (int) q('SELECT COALESCE(MAX(sort), 0) + 1 FROM day_items WHERE date = ? AND slot_key = ?', [$date, $slot])->fetchColumn();
            q('INSERT INTO day_items (date, slot_key, food_id, name, calories, portion, quantity, status, extra, sort) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$date, $slot, $foodId, $f['name'], (int) $f['calories'], post('portion') !== '' ? post('portion') : $f['portion'], $qty > 0 ? $qty : 1, $extra ? 'eaten' : '', $extra ? 1 : 0, $sort]);
            day_detach($date);
            redirect($back . '#slot-' . $slot);
        }
        if (preg_match('#^items/(\d+)/(status|update|delete)$#', $action, $im)) {
            $item = q('SELECT * FROM day_items WHERE id = ? AND date = ?', [(int) $im[1], $date])->fetch();
            if ($item) {
                if ($im[2] === 'status') {
                    $st = post('status');
                    $st = array_key_exists($st, ITEM_STATUSES) && $st !== $item['status'] ? $st : '';
                    q('UPDATE day_items SET status = ? WHERE id = ?', [$st, $item['id']]);
                } elseif ($im[2] === 'update') {
                    $qty = (float) str_replace(',', '.', post('quantity', '1'));
                    q('UPDATE day_items SET quantity = ?, portion = ? WHERE id = ?', [$qty > 0 ? $qty : 1, post('portion'), $item['id']]);
                } else {
                    q('DELETE FROM day_items WHERE id = ?', [$item['id']]);
                }
                day_detach($date);
            }
            redirect($back . '#slot-' . ($item['slot_key'] ?? ''));
        }
        redirect($back);
    }
    if ($action !== '') {
        redirect($back);
    }
    day_page($date);
}

// ---------- History ----------

/** Daily eaten (bars), planned (tick) and target (dashed line) as an inline SVG. */
function history_chart(array $dates, array $totals, ?int $target, int $W = 820, int $H = 260, string $cls = ''): string
{
    $n = count($dates); $L = 48; $R = 12; $T = 14; $B = 30;
    $pw = $W - $L - $R; $ph = $H - $T - $B;
    $max = max([$target ?? 0, 100, ...array_map(fn($t) => max($t['eaten'], $t['planned']), $totals)]);
    $step = [100, 250, 500, 1000][array_key_last(array_filter([100, 250, 500, 1000], fn($s) => $max / $s >= 3)) ?? 0];
    $top = (int) (ceil($max * 1.08 / $step) * $step);
    $y = fn(float $v) => $T + $ph - $v / $top * $ph;
    $colW = $pw / $n;
    $barW = max(3, min(28, $colW - 2));
    $svg = '';
    for ($v = 0; $v <= $top; $v += $step) {
        $yy = round($y($v), 1);
        $svg .= '<line class="grid" x1="' . $L . '" x2="' . ($W - $R) . '" y1="' . $yy . '" y2="' . $yy . '"/>'
            . '<text class="ax" x="' . ($L - 6) . '" y="' . ($yy + 4) . '" text-anchor="end">' . number_format($v) . '</text>';
    }
    $labelEvery = (int) ceil($n / ($W < 500 ? 5 : 10));
    foreach ($dates as $i => $d) {
        $cx = $L + $colW * ($i + 0.5);
        $x0 = round($cx - $barW / 2, 1);
        $dt = new DateTimeImmutable($d);
        $t = $totals[$d] ?? null;
        if ($t) {
            if ($t['eaten'] > 0) {
                $yt = $y($t['eaten']);
                $h = $T + $ph - $yt;
                $r = min(4, $barW / 2, $h);
                $svg .= '<path class="bar" d="M' . $x0 . ',' . ($T + $ph) . 'V' . round($yt + $r, 1) . 'q0,-' . $r . ' ' . $r . ',-' . $r . 'h' . round($barW - 2 * $r, 1) . 'q' . $r . ',0 ' . $r . ',' . $r . 'V' . ($T + $ph) . 'Z"/>';
            }
            if ($t['planned'] > 0) {
                $yp = round($y($t['planned']), 1);
                $svg .= '<line class="plan" x1="' . round($x0 - 2, 1) . '" x2="' . round($x0 + $barW + 2, 1) . '" y1="' . $yp . '" y2="' . $yp . '"/>';
            }
        }
        if (($i % $labelEvery === 0 && $n - 1 - $i >= $labelEvery / 2) || $i === $n - 1) {
            $svg .= '<text class="ax" x="' . round($cx, 1) . '" y="' . ($H - 10) . '" text-anchor="middle">' . $dt->format($n > 14 ? 'j M' : 'D j') . '</text>';
        }
        $tip = $dt->format('D j M') . ': ' . ($t ? 'eaten ' . number_format($t['eaten']) . ' kcal, planned ' . number_format($t['planned']) . ' kcal, logged ' . $t['logged'] . ' of ' . $t['items'] : 'not tracked');
        $svg .= '<a href="/day/' . $d . '"><rect class="hit" x="' . round($L + $colW * $i, 1) . '" y="' . $T . '" width="' . round($colW, 1) . '" height="' . $ph . '"><title>' . h($tip) . '</title></rect></a>';
    }
    if ($target) {
        $yt = round($y($target), 1);
        $svg .= '<line class="target" x1="' . $L . '" x2="' . ($W - $R) . '" y1="' . $yt . '" y2="' . $yt . '"/>'
            . '<text class="ax tl" x="' . ($W - $R) . '" y="' . ($yt - 5) . '" text-anchor="end">Target ' . number_format($target) . '</text>';
    }
    $svg .= '<line class="base" x1="' . $L . '" x2="' . ($W - $R) . '" y1="' . ($T + $ph) . '" y2="' . ($T + $ph) . '"/>';
    return '<svg class="chart' . $cls . '" viewBox="0 0 ' . $W . ' ' . $H . '" role="img" aria-label="Calories eaten and planned per day">' . $svg . '</svg>';
}

if ($path === '/history') {
    $range = (int) ($_GET['range'] ?? 30);
    $range = in_array($range, [7, 14, 30, 90], true) ? $range : 30;
    $end = new DateTimeImmutable(today_str());
    $start = $end->modify('-' . ($range - 1) . ' days');
    $dates = [];
    for ($d = $start; $d <= $end; $d = $d->modify('+1 day')) {
        $dates[] = $d->format('Y-m-d');
    }
    $totals = days_totals($dates[0], end($dates));
    $target = kcal_target();
    $logged = array_filter($totals, fn($t) => $t['logged'] > 0);
    $avg = fn(array $rows, string $k) => $rows ? (int) round(array_sum(array_column($rows, $k)) / count($rows)) : 0;

    $chips = '';
    foreach ([7, 14, 30, 90] as $r) {
        $chips .= '<a href="/history?range=' . $r . '"' . ($r === $range ? ' class="on" aria-current="true"' : '') . '>' . $r . ' days</a>';
    }
    $tiles = '<div class="tile"><span>Days logged</span><b>' . count($logged) . ' of ' . $range . '</b></div>'
        . '<div class="tile"><span>Average eaten</span><b>' . ($logged ? kcal($avg($logged, 'eaten')) : '–') . '</b><small>on logged days</small></div>'
        . '<div class="tile"><span>Average planned</span><b>' . ($totals ? kcal($avg($totals, 'planned')) : '–') . '</b></div>'
        . ($target ? '<div class="tile"><span>Target</span><b>' . kcal($target) . '</b></div>' : '');

    $tr = '';
    foreach (array_reverse($dates) as $d) {
        $t = $totals[$d] ?? null;
        $dt = new DateTimeImmutable($d);
        if (!$t) {
            $tr .= '<tr class="untracked"><td class="title"><a href="/day/' . $d . '">' . h($dt->format('D j M')) . '</a></td><td colspan="5" class="muted">Not tracked</td></tr>';
            continue;
        }
        $goal = $target ?? $t['planned'];
        $tr .= '<tr><td class="title"><a href="/day/' . $d . '">' . h($dt->format('D j M')) . '</a></td>'
            . '<td data-label="Template">' . ($t['plan_name'] !== '' ? h($t['plan_name']) : '<span class="muted">–</span>') . (!$t['follows_schedule'] ? ' <span class="muted small">(changed)</span>' : '') . '</td>'
            . '<td class="n" data-label="Planned">' . number_format($t['planned']) . '</td>'
            . '<td class="n" data-label="Eaten">' . ($t['logged'] ? number_format($t['eaten']) : '<span class="muted">–</span>') . '</td>'
            . '<td class="n" data-label="' . ($target ? 'Of target' : 'Of plan') . '">' . ($t['logged'] && $goal ? (int) round($t['eaten'] / $goal * 100) . '%' : '<span class="muted">–</span>') . '</td>'
            . '<td class="n" data-label="Logged">' . $t['logged'] . ' / ' . $t['items'] . ($t['extras'] ? ' <span class="muted small">+' . $t['extras'] . ' extra</span>' : '') . '</td></tr>';
    }

    $body = '<div class="top"><div><h1>History</h1><p class="muted">Daily calories, admin only. Select a day to see or change it.</p></div></div>'
        . '<nav class="jump chips" aria-label="Range">' . $chips . '</nav>'
        . '<div class="tiles">' . $tiles . '</div>'
        . '<section class="card"><div class="legend"><span><i class="sw bar"></i>Eaten</span><span><i class="sw plan"></i>Planned</span>' . ($target ? '<span><i class="sw target"></i>Target</span>' : '<a href="/settings#kcal-target" class="small">Set a daily target</a>') . '</div>'
        . history_chart($dates, $totals, $target, 820, 260, ' wide') . history_chart($dates, $totals, $target, 360, 240, ' narrow') . '</section>'
        . '<div class="scroller"><table class="list cards"><thead><tr><th>Date</th><th>Template</th><th class="n">Planned</th><th class="n">Eaten</th><th class="n">' . ($target ? 'Of target' : 'Of plan') . '</th><th class="n">Logged</th></tr></thead><tbody>' . $tr . '</tbody></table></div>';
    page('History', $body, 'History');
}

// ---------- Foods ----------

if ($path === '/foods' && $method === 'POST') {
    $name = post('name');
    if ($name === '') {
        flash('Give the food a name.', 'err');
        redirect('/foods');
    }
    q('INSERT INTO foods (name, calories, portion, notes) VALUES (?, ?, ?, ?)',
        [$name, max(0, (int) post('calories', '0')), post('portion'), post('notes')]);
    flash("Added “{$name}”.");
    redirect('/foods');
}

if ($path === '/foods') {
    $search = trim((string) ($_GET['q'] ?? ''));
    $rows = q('SELECT f.*, (SELECT COUNT(DISTINCT plan_id) FROM plan_items WHERE food_id = f.id) AS used
        FROM foods f WHERE f.name LIKE ? ORDER BY f.name COLLATE NOCASE', ['%' . $search . '%'])->fetchAll();
    $tr = '';
    foreach ($rows as $f) {
        $tr .= '<tr><td class="title"><a href="/foods/' . (int) $f['id'] . '">' . h($f['name']) . '</a>'
            . ($f['notes'] !== '' ? '<div class="muted small">' . h($f['notes']) . '</div>' : '') . '</td>'
            . '<td data-label="Portion">' . ($f['portion'] !== '' ? h($f['portion']) : '<span class="muted">–</span>') . '</td><td class="n" data-label="kcal">' . number_format((int) $f['calories']) . '</td>'
            . '<td data-label="Used in">' . ((int) $f['used'] ? (int) $f['used'] . ' plan' . ((int) $f['used'] > 1 ? 's' : '') : '<span class="muted">Unused</span>') . '</td></tr>';
    }
    if ($tr === '') {
        $tr = '<tr><td colspan="4" class="muted">' . ($search ? 'No foods match that search.' : 'No foods yet. Use Add a food above.') . '</td></tr>';
    }
    $body = '<div class="top"><h1>Food library</h1></div>'
        . '<details class="card fold"' . ($rows || $search ? ' data-desktop-open' : ' open') . '><summary><h2>Add a food</h2></summary>'
        . '<form method="post" action="/foods" class="grid-form">' . csrf_field()
        . '<label class="span2">Name<input name="name" id="food-name" required placeholder="e.g. Granola with whole milk"></label>'
        . '<label>Default portion<input name="portion" id="food-portion" placeholder="e.g. 1 bowl"></label>'
        . '<label>Calories (per portion)<input type="number" name="calories" id="food-calories" min="0" step="1" inputmode="numeric" placeholder="410"></label>'
        . '<label class="span2">Notes <span class="muted">(admin only)</span><input name="notes" id="food-notes" placeholder="Brand, recipe, swaps…"></label>'
        . '<div class="span"><button class="btn solid" type="submit">Add food</button></div></form></details>'
        . '<form method="get" class="searchbar"><input type="search" name="q" id="food-search" value="' . h($search) . '" placeholder="Search foods"><button class="btn" type="submit">Search</button></form>'
        . '<div class="scroller"><table class="list cards"><thead><tr><th>Name</th><th>Default portion</th><th class="n">kcal</th><th>Used in</th></tr></thead><tbody>' . $tr . '</tbody></table></div>';
    page('Foods', $body, 'Foods');
}

if (preg_match('#^/foods/(\d+)(/delete)?$#', $path, $m)) {
    $id = (int) $m[1];
    $f = q('SELECT * FROM foods WHERE id = ?', [$id])->fetch();
    if (!$f) {
        redirect('/foods');
    }
    if ($method === 'POST' && !empty($m[2])) {
        $used = (int) q('SELECT COUNT(*) FROM plan_items WHERE food_id = ?', [$id])->fetchColumn();
        if ($used) {
            flash("“{$f['name']}” is used in a plan. Remove it from those plans first.", 'err');
            redirect("/foods/$id");
        }
        q('DELETE FROM foods WHERE id = ?', [$id]);
        flash("Deleted “{$f['name']}”.");
        redirect('/foods');
    }
    if ($method === 'POST') {
        $name = post('name');
        if ($name === '') {
            flash('Give the food a name.', 'err');
            redirect("/foods/$id");
        }
        $new = ['name' => $name, 'calories' => max(0, (int) post('calories', '0')), 'portion' => post('portion')];
        q('UPDATE foods SET name = ?, calories = ?, portion = ?, notes = ? WHERE id = ?',
            [$new['name'], $new['calories'], $new['portion'], post('notes'), $id]);
        days_apply_food_edit($id, $f, $new);
        flash('Food saved.');
        redirect('/foods');
    }
    $plans = q('SELECT DISTINCT p.id, p.name FROM plan_items i JOIN plans p ON p.id = i.plan_id WHERE i.food_id = ? ORDER BY p.name', [$id])->fetchAll();
    $used = $plans ? '<p class="muted">Used in: ' . implode(', ', array_map(fn($p) => '<a href="/plans/' . (int) $p['id'] . '">' . h($p['name']) . '</a>', $plans)) . '</p>' : '';
    $body = '<div class="top"><h1>Edit food</h1><a class="btn" href="/foods">Back</a></div>' . $used
        . '<form method="post" class="card grid-form">' . csrf_field()
        . '<label class="span2">Name<input name="name" id="food-name" required value="' . h($f['name']) . '"></label>'
        . '<label>Default portion<input name="portion" id="food-portion" value="' . h($f['portion']) . '"></label>'
        . '<label>Calories (per portion)<input type="number" name="calories" id="food-calories" min="0" step="1" value="' . (int) $f['calories'] . '"></label>'
        . '<label class="span2">Notes <span class="muted">(admin only)</span><input name="notes" id="food-notes" value="' . h($f['notes']) . '"></label>'
        . '<div class="span"><button class="btn solid" type="submit">Save</button></div></form>'
        . '<form method="post" action="/foods/' . $id . '/delete" class="danger-zone">' . csrf_field()
        . '<label class="check"><input type="checkbox" required id="confirm-delete"> Yes, delete this food</label> <button class="btn danger" type="submit">Delete food</button></form>';
    page('Edit food', $body, 'Foods');
}

// ---------- Plans ----------

if ($path === '/plans' && $method === 'POST') {
    $name = post('name');
    if ($name === '') {
        flash('Give the plan a name.', 'err');
        redirect('/plans');
    }
    q('INSERT INTO plans (name, note) VALUES (?, ?)', [$name, post('note')]);
    redirect('/plans/' . db()->lastInsertId());
}

if ($path === '/plans') {
    $rows = q('SELECT p.*, (SELECT COUNT(*) FROM plan_items WHERE plan_id = p.id) AS n,
        (SELECT COALESCE(SUM(f.calories * i.quantity), 0) FROM plan_items i JOIN foods f ON f.id = i.food_id WHERE i.plan_id = p.id) AS kcal
        FROM plans p ORDER BY p.name COLLATE NOCASE')->fetchAll();
    $days = [];
    foreach (q('SELECT weekday, plan_id FROM weekday_plans WHERE plan_id IS NOT NULL')->fetchAll() as $w) {
        $days[(int) $w['plan_id']][] = ['', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'][(int) $w['weekday']];
    }
    $tr = '';
    foreach ($rows as $p) {
        $tr .= '<tr><td class="title"><a href="/plans/' . (int) $p['id'] . '"><b>' . h($p['name']) . '</b></a>'
            . ($p['note'] !== '' ? '<div class="muted small">“' . h($p['note']) . '”</div>' : '') . '</td>'
            . '<td data-label="Items">' . (int) $p['n'] . '</td><td class="n" data-label="kcal / day">' . number_format((int) round((float) $p['kcal'])) . '</td>'
            . '<td data-label="Weekdays">' . h(implode(', ', $days[(int) $p['id']] ?? [])) . '</td></tr>';
    }
    if ($tr === '') {
        $tr = '<tr><td colspan="4" class="muted">No plans yet. Create one above.</td></tr>';
    }
    $body = '<div class="top"><h1>Templates</h1></div>'
        . '<p class="muted">A template is one day of meals. Assign templates to weekdays on the <a href="/schedule">Schedule</a>. Each day gets its own copy, which you can change and log on Today without touching the template.</p>'
        . '<form method="post" action="/plans" class="card grid-form">' . csrf_field()
        . '<h2 class="span">New template</h2>'
        . '<label class="span2">Name<input name="name" id="plan-name" required placeholder="e.g. School day A"></label>'
        . '<label class="span2">Note shown on the display <span class="muted">(optional)</span><input name="note" id="plan-note" maxlength="80" placeholder="e.g. You\'re doing brilliantly."></label>'
        . '<div class="span"><button class="btn solid" type="submit">Create template</button></div></form>'
        . '<div class="scroller"><table class="list cards"><thead><tr><th>Template</th><th>Items</th><th class="n">kcal / day</th><th>Weekdays</th></tr></thead><tbody>' . $tr . '</tbody></table></div>';
    page('Plans', $body, 'Templates');
}

if (preg_match('#^/plans/(\d+)/preview$#', $path, $m)) {
    $p = find_plan((int) $m[1]);
    $p['override_note'] = '';
    $d = display_payload(null, $p);
    page('Preview', '<div class="top"><h1>Display preview: ' . h($p['name']) . '</h1><a class="btn" href="/plans/' . (int) $p['id'] . '">Back to plan</a></div>'
        . '<p class="muted">Shown as it would look right now. No calorie data is included.</p><div class="scroller">' . eink_html($d) . '</div>'
        . '<details><summary>Raw display data</summary><pre class="code">' . h(json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) . '</pre></details>', 'Templates');
}

if (preg_match('#^/plans/(\d+)/duplicate$#', $path, $m) && $method === 'POST') {
    $p = find_plan((int) $m[1]);
    db()->beginTransaction();
    q('INSERT INTO plans (name, note) VALUES (?, ?)', [$p['name'] . ' (copy)', $p['note']]);
    $new = (int) db()->lastInsertId();
    q('INSERT INTO plan_items (plan_id, slot_key, food_id, portion, quantity, sort)
        SELECT ?, slot_key, food_id, portion, quantity, sort FROM plan_items WHERE plan_id = ?', [$new, $p['id']]);
    db()->commit();
    flash('Plan duplicated. Rename it below.');
    redirect("/plans/$new");
}

if (preg_match('#^/plans/(\d+)/delete$#', $path, $m) && $method === 'POST') {
    $p = find_plan((int) $m[1]);
    q('DELETE FROM plan_items WHERE plan_id = ?', [$p['id']]);
    q('DELETE FROM plans WHERE id = ?', [$p['id']]);
    flash("Deleted plan “{$p['name']}”.");
    redirect('/plans');
}

if (preg_match('#^/plans/(\d+)/items$#', $path, $m) && $method === 'POST') {
    $p = find_plan((int) $m[1]);
    $slot = post('slot_key');
    $validSlots = array_column(slots(), 'key');
    $foodId = (int) post('food_id');
    if (!$foodId && post('new_name') !== '' && in_array($slot, $validSlots, true)) {
        // Create a new food from the plan editor, then add it.
        q('INSERT INTO foods (name, calories, portion) VALUES (?, ?, ?)', [post('new_name'), max(0, (int) post('new_calories', '0')), post('new_portion')]);
        $foodId = (int) db()->lastInsertId();
        flash('Added “' . post('new_name') . '” to the food library and this plan.');
    }
    if (!in_array($slot, $validSlots, true)) {
        redirect('/plans/' . $p['id']);
    }
    if (!$foodId) {
        add_error('plan:' . (int) $p['id'], $slot);
        redirect('/plans/' . $p['id'] . '#slot-' . $slot);
    }
    $qty = (float) str_replace(',', '.', post('quantity', '1'));
    $sort = (int) q('SELECT COALESCE(MAX(sort), 0) + 1 FROM plan_items WHERE plan_id = ? AND slot_key = ?', [$p['id'], $slot])->fetchColumn();
    q('INSERT INTO plan_items (plan_id, slot_key, food_id, portion, quantity, sort) VALUES (?, ?, ?, ?, ?, ?)',
        [$p['id'], $slot, $foodId, post('portion') ?: null, $qty > 0 ? $qty : 1, $sort]);
    redirect('/plans/' . $p['id'] . '#slot-' . $slot);
}

if (preg_match('#^/plans/(\d+)/items/(\d+)/(delete|up|down|update)$#', $path, $m) && $method === 'POST') {
    $p = find_plan((int) $m[1]);
    $item = q('SELECT * FROM plan_items WHERE id = ? AND plan_id = ?', [(int) $m[2], $p['id']])->fetch();
    if ($item) {
        if ($m[3] === 'delete') {
            q('DELETE FROM plan_items WHERE id = ?', [$item['id']]);
        } elseif ($m[3] === 'update') {
            $qty = (float) str_replace(',', '.', post('quantity', '1'));
            q('UPDATE plan_items SET quantity = ?, portion = ? WHERE id = ?', [$qty > 0 ? $qty : 1, post('portion') ?: null, $item['id']]);
        } else {
            // Re-number the slot, then swap with the neighbour.
            $ids = q('SELECT id FROM plan_items WHERE plan_id = ? AND slot_key = ? ORDER BY sort, id', [$p['id'], $item['slot_key']])->fetchAll(PDO::FETCH_COLUMN);
            $i = array_search($item['id'], $ids);
            $j = $m[3] === 'up' ? $i - 1 : $i + 1;
            if ($i !== false && isset($ids[$j])) {
                [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]];
            }
            foreach ($ids as $n => $iid) {
                q('UPDATE plan_items SET sort = ? WHERE id = ?', [$n, $iid]);
            }
        }
    }
    redirect('/plans/' . $p['id'] . '#slot-' . ($item['slot_key'] ?? ''));
}

if (preg_match('#^/plans/(\d+)$#', $path, $m)) {
    $p = find_plan((int) $m[1]);
    if ($method === 'POST') {
        $name = post('name');
        q('UPDATE plans SET name = ?, note = ? WHERE id = ?', [$name !== '' ? $name : $p['name'], post('note'), $p['id']]);
        flash('Plan saved.');
        redirect('/plans/' . $p['id']);
    }
    $items = plan_items((int) $p['id']);
    $foods = q('SELECT id, name, portion, calories FROM foods ORDER BY name COLLATE NOCASE')->fetchAll();
    $foodOpts = '<option value="">Choose a food…</option>';
    foreach ($foods as $f) {
        $foodOpts .= '<option value="' . (int) $f['id'] . '">' . h($f['name']) . ($f['portion'] !== '' ? ' · ' . h($f['portion']) : '') . ' (' . (int) $f['calories'] . ' kcal)</option>';
    }
    $total = 0;
    $cards = '';
    $jump = '';
    foreach (slots() as $s) {
        $list = $items[$s['key']] ?? [];
        $sub = array_sum(array_column($list, 'kcal'));
        $total += $sub;
        $rows = '';
        foreach ($list as $it) {
            $base = '/plans/' . (int) $p['id'] . '/items/' . (int) $it['id'];
            $rows .= '<li class="item"><div class="item-main"><span>' . ((float) $it['quantity'] != 1.0 ? fmt_qty((float) $it['quantity']) . ' × ' : '') . h($it['name'])
                . ($it['portion_display'] !== '' ? ' <span class="muted">' . h($it['portion_display']) . '</span>' : '') . '</span>'
                . '<span class="kc">' . number_format($it['kcal']) . '</span></div>'
                . '<div class="item-actions">'
                . '<form method="post" action="' . $base . '/up">' . csrf_field() . '<button class="icon" title="Move up" aria-label="Move up">&uarr;</button></form>'
                . '<form method="post" action="' . $base . '/down">' . csrf_field() . '<button class="icon" title="Move down" aria-label="Move down">&darr;</button></form>'
                . '<details class="edit"><summary class="icon" title="Edit portion">Edit</summary><form method="post" action="' . $base . '/update" class="inline">' . csrf_field()
                . '<label>Qty<input type="number" name="quantity" step="0.25" min="0.25" value="' . h(fmt_qty((float) $it['quantity'])) . '"></label>'
                . '<label>Portion<input name="portion" value="' . h((string) $it['portion']) . '" placeholder="' . h($it['default_portion']) . '"></label>'
                . '<button class="btn" type="submit">Save</button></form></details>'
                . '<form method="post" action="' . $base . '/delete">' . csrf_field() . '<button class="icon danger" title="Remove" aria-label="Remove">Remove</button></form>'
                . '</div></li>';
        }
        if ($rows === '') {
            $rows = '<li class="muted small">Nothing planned yet.</li>';
        }
        $sk = h($s['key']);
        $jump .= '<a href="#slot-' . $sk . '">' . h($s['label']) . ' <span>' . count($list) . '</span></a>';
        $cards .= '<section class="slot" id="slot-' . $sk . '"><div class="sh"><b>' . h($s['label']) . ' · ' . h($s['time']) . '</b><span class="pill">' . number_format($sub) . '</span></div>'
            . '<ul class="items">' . $rows . '</ul>'
            . add_food_form('/plans/' . (int) $p['id'] . '/items', 'plan:' . (int) $p['id'], $sk, $foodOpts, false, $list ? '' : ' data-desktop-open')
            . '</section>';
    }
    unset($_SESSION['add_err']);
    $noFoods = $foods ? '' : '<div class="flash flash-warn">Your food library is empty. <a href="/foods">Add foods</a> first, then come back to build this plan.</div>';
    $body = '<div class="top"><div><h1>' . h($p['name']) . '</h1></div><div class="actions">'
        . '<a class="btn" href="/plans/' . (int) $p['id'] . '/preview">Preview display</a>'
        . '<form method="post" action="/plans/' . (int) $p['id'] . '/duplicate">' . csrf_field() . '<button class="btn" type="submit">Duplicate</button></form></div></div>'
        . '<div class="sum"><span class="pill priv" title="Calories are never sent to the display">Admin only</span> Day total <b>' . kcal($total) . '</b></div>'
        . $noFoods
        . '<details class="card fold" data-desktop-open><summary><h2>Name &amp; display note</h2></summary><form method="post" class="grid-form">' . csrf_field()
        . '<label class="span2">Plan name<input name="name" id="plan-name" required value="' . h($p['name']) . '"></label>'
        . '<label class="span2">Note shown on the display<input name="note" id="plan-note" maxlength="80" value="' . h($p['note']) . '" placeholder="Optional encouraging note"></label>'
        . '<div class="span"><button class="btn solid" type="submit">Save name &amp; note</button></div></form></details>'
        . '<nav class="jump" aria-label="Meals">' . $jump . '</nav>'
        . '<div class="slots">' . $cards . '</div>'
        . '<form method="post" action="/plans/' . (int) $p['id'] . '/delete" class="danger-zone">' . csrf_field()
        . '<label class="check"><input type="checkbox" required id="confirm-delete"> Yes, delete this plan</label> <button class="btn danger" type="submit">Delete plan</button></form>';
    page($p['name'], $body, 'Templates');
}

// ---------- Schedule ----------

const WEEKDAYS = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];

if ($path === '/schedule' && $method === 'POST') {
    foreach (WEEKDAYS as $n => $_) {
        $pid = (int) ($_POST['day'][$n] ?? 0);
        q('INSERT INTO weekday_plans (weekday, plan_id) VALUES (?, ?) ON CONFLICT(weekday) DO UPDATE SET plan_id = excluded.plan_id',
            [$n, $pid ?: null]);
    }
    flash('Weekly schedule saved.');
    redirect('/schedule');
}

if ($path === '/schedule/overrides' && $method === 'POST') {
    $date = post('date');
    $pid = (int) post('plan_id');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !$pid) {
        flash('Choose a date and a plan.', 'err');
        redirect('/schedule');
    }
    q('INSERT INTO date_overrides (date, plan_id, note) VALUES (?, ?, ?)
        ON CONFLICT(date) DO UPDATE SET plan_id = excluded.plan_id, note = excluded.note', [$date, $pid, post('note')]);
    flash('Date override saved.');
    redirect('/schedule');
}

if (preg_match('#^/schedule/overrides/(\d{4}-\d{2}-\d{2})/delete$#', $path, $m) && $method === 'POST') {
    q('DELETE FROM date_overrides WHERE date = ?', [$m[1]]);
    flash('Date override removed.');
    redirect('/schedule');
}

if ($path === '/schedule') {
    $map = [];
    foreach (q('SELECT * FROM weekday_plans')->fetchAll() as $w) {
        $map[(int) $w['weekday']] = $w['plan_id'] !== null ? (int) $w['plan_id'] : null;
    }
    $today = (int) (new DateTimeImmutable('now', tz()))->format('N');
    $days = '';
    foreach (WEEKDAYS as $n => $label) {
        $days .= '<label class="day' . ($n === $today ? ' today' : '') . '"><span class="d">' . h($label) . ($n === $today ? ' · today' : '') . '</span>'
            . '<select name="day[' . $n . ']" id="day-' . $n . '">' . plan_options($map[$n] ?? null) . '</select></label>';
    }
    $ov = '';
    $todayStr = (new DateTimeImmutable('now', tz()))->format('Y-m-d');
    foreach (q('SELECT o.*, p.name FROM date_overrides o JOIN plans p ON p.id = o.plan_id WHERE o.date >= ? ORDER BY o.date', [$todayStr])->fetchAll() as $o) {
        $ov .= '<tr><td class="title">' . h((new DateTimeImmutable($o['date']))->format('D j M Y')) . '</td><td><a href="/plans/' . (int) $o['plan_id'] . '">' . h($o['name']) . '</a></td><td data-label="Note">' . h($o['note']) . '</td>'
            . '<td><form method="post" action="/schedule/overrides/' . h($o['date']) . '/delete">' . csrf_field() . '<button class="icon danger" aria-label="Remove override">✕</button></form></td></tr>';
    }
    if ($ov === '') {
        $ov = '<tr><td colspan="4" class="muted">No upcoming overrides.</td></tr>';
    }
    $body = '<div class="top"><h1>Schedule</h1></div>'
        . '<form method="post" class="card">' . csrf_field() . '<h2>Weekly plan</h2><div class="week">' . $days . '</div>'
        . '<div><button class="btn solid" type="submit">Save weekly plan</button></div></form>'
        . '<form method="post" action="/schedule/overrides" class="card grid-form">' . csrf_field()
        . '<h2 class="span">Date override</h2><p class="muted span">Use a different plan on a specific date, such as a holiday or a change from the dietitian. It wins over the weekly plan.</p>'
        . '<label>Date<input type="date" name="date" id="ov-date" required min="' . h($todayStr) . '"></label>'
        . '<label>Plan<select name="plan_id" id="ov-plan" required>' . plan_options(null, false) . '</select></label>'
        . '<label class="span2">Note for that day <span class="muted">(optional, shown on display)</span><input name="note" id="ov-note" maxlength="80"></label>'
        . '<div class="span"><button class="btn solid" type="submit">Add override</button></div></form>'
        . '<div class="scroller"><table class="list cards"><thead><tr><th>Date</th><th>Plan</th><th>Note</th><th></th></tr></thead><tbody>' . $ov . '</tbody></table></div>';
    page('Schedule', $body, 'Schedule');
}

// ---------- Instant updates (shared by every plugin's settings) ----------

/** POST handler for a plugin's webhook form. $prefix as in push.php. */
function save_webhook(string $prefix, string $back): never
{
    $url = post('webhook_url');
    if ($url !== '' && !preg_match('#^https?://#', $url)) {
        flash('The webhook URL must start with http:// or https://.', 'err');
        redirect($back);
    }
    set_setting($prefix . 'webhook_url', $url);
    if ($url === '') {
        flash('Instant updates turned off. larapaper will poll for changes instead.');
    } else {
        $r = push_payload($prefix, ['' => 'display_payload', 'shopping_' => 'shopping_payload', 'dinners_' => 'dinners_payload'][$prefix](), true);
        flash($r['status'] === 'sent' ? 'Saved and sent to larapaper. The screen updates the next time the TRMNL wakes.' : 'Saved, but sending failed: ' . ($r['error'] ?? 'unknown error'), $r['status'] === 'sent' ? 'ok' : 'err');
    }
    redirect($back);
}

function push_status(string $prefix): string
{
    if (setting($prefix . 'webhook_url', '') === '') {
        return '<span class="muted">Off.</span>';
    }
    return 'Last sent: <b>' . h(setting($prefix . 'push_last_ok', '') ?: 'never') . '</b>'
        . (setting($prefix . 'push_last_error', '') !== '' ? '<br><span style="color:var(--err)">Last problem: ' . h(setting($prefix . 'push_last_error')) . '</span>' : '');
}

/** Webhook card for a plugin's settings. */
function webhook_card(string $prefix, string $action, string $plugin): string
{
    return '<form method="post" action="' . $action . '" class="card grid-form" id="updates">' . csrf_field() . '<input type="hidden" name="action" value="push">'
        . '<h2 class="span">Instant screen updates</h2>'
        . '<p class="muted span">When this is set, changes are sent to the ' . h($plugin) . ' plugin in larapaper straight away. The TRMNL shows them the next time it wakes.</p>'
        . '<label class="span">larapaper webhook URL<input name="webhook_url" id="' . h($prefix) . 'webhook-url" value="' . h(setting($prefix . 'webhook_url', '')) . '" placeholder="http://larapaper-app-1:8080/api/custom_plugins/…"></label>'
        . '<p class="small span">' . push_status($prefix) . '</p>'
        . '<div class="span"><button class="btn solid" type="submit">Save and send now</button></div></form>';
}

function feed_url(string $path): string
{
    // larapaper polls the app directly on the Docker network, not through HTTPS.
    return rtrim(getenv('FEED_BASE_URL') ?: 'http://trmnl-meal-plan', '/') . $path . '?token=' . setting('api_token');
}

// ---------- Meal Plan settings ----------

if ($path === '/meal-plan/settings' && $method === 'POST') {
    $action = post('action');
    if ($action === 'push') {
        save_webhook('', '/meal-plan/settings#updates');
    }
    if ($action === 'display') {
        set_setting('display_title', post('display_title') ?: 'Meal Plan');
        set_setting('show_portions', isset($_POST['show_portions']) ? '1' : '0');
        set_setting('kcal_target', (string) max(0, (int) post('kcal_target', '0')));
        // Weather location: a new place name is looked up with Open-Meteo's free geocoder.
        $place = post('weather_place');
        if ($place === '') {
            set_setting('weather_place', '');
        } elseif ($place !== setting('weather_place', '')) {
            $geo = json_decode((string) @file_get_contents('https://geocoding-api.open-meteo.com/v1/search?' . http_build_query(['name' => $place, 'count' => 1, 'language' => 'en']), false, stream_context_create(['http' => ['timeout' => 5]])), true);
            $hit = $geo['results'][0] ?? null;
            if (!$hit) {
                flash("Couldn't find “{$place}”. Try adding the county, or a nearby town.", 'err');
                redirect('/meal-plan/settings');
            }
            set_setting('weather_place', $place);
            set_setting('weather_lat', (string) $hit['latitude']);
            set_setting('weather_lon', (string) $hit['longitude']);
        }
        foreach (slots() as $s) {
            $label = trim((string) ($_POST['slot_label'][$s['key']] ?? ''));
            $time = (string) ($_POST['slot_time'][$s['key']] ?? '');
            if ($label !== '' && preg_match('/^\d{2}:\d{2}$/', $time)) {
                q('UPDATE slots SET label = ?, time = ? WHERE key = ?', [$label, $time, $s['key']]);
            }
        }
        flash('Meal Plan settings saved.');
    }
    redirect('/meal-plan/settings');
}

if ($path === '/meal-plan/settings') {
    $slotRows = '';
    foreach (slots() as $s) {
        $k = h($s['key']);
        $slotRows .= '<div class="slot-row"><input name="slot_label[' . $k . ']" id="slot-label-' . $k . '" value="' . h($s['label']) . '" aria-label="Meal name">'
            . '<input type="time" name="slot_time[' . $k . ']" id="slot-time-' . $k . '" value="' . h($s['time']) . '" aria-label="Time"></div>';
    }
    $body = '<div class="top"><h1>Meal Plan settings</h1></div>'
        . '<form method="post" class="card grid-form">' . csrf_field() . '<input type="hidden" name="action" value="display">'
        . '<h2 class="span">Display</h2>'
        . '<label class="span2">Title on display<input name="display_title" id="display-title" value="' . h(setting('display_title')) . '"></label>'
        . '<label class="span2">Weather for <span class="muted">(leave empty to hide)</span><input name="weather_place" id="weather-place" value="' . h(setting('weather_place', '')) . '" placeholder="Gamlingay"></label>'
        . '<p class="span muted small">' . (($w = weather()) ? 'Now: ' . h($w['text']) . '. ' : '') . 'Forecast from Open-Meteo. Location ' . h(setting('weather_lat')) . ', ' . h(setting('weather_lon')) . '</p>'
        . '<label class="check span"><input type="checkbox" name="show_portions" id="show-portions"' . (setting('show_portions') === '1' ? ' checked' : '') . '> Show portions on the display</label>'
        . '<label class="span2">Daily calorie target <span class="muted">(admin only, optional)</span><input type="number" name="kcal_target" id="kcal-target" min="0" step="10" inputmode="numeric" value="' . (kcal_target() ?? '') . '" placeholder="e.g. 2200"></label>'
        . '<p class="span2 muted small" style="align-self:end">Shown on Today and as a line on the History chart. Leave empty for none.</p>'
        . '<div class="span"><h3>Meals and times</h3><p class="muted small">The display highlights a meal from its start time until the next meal starts.</p><div class="slot-grid">' . $slotRows . '</div></div>'
        . '<div class="span"><button class="btn solid" type="submit">Save settings</button></div></form>'
        . '<section class="card"><h2>larapaper connection</h2><p class="muted">Use this as the polling URL of the Meal Plan plugin in larapaper. It returns meal names and portions only, never calories. The token is shared by all three plugins; you can change it in <a href="/settings#token">Settings</a>.</p>'
        . '<pre class="code">' . h(feed_url('/api/today')) . '</pre></section>'
        . webhook_card('', '/meal-plan/settings', 'Meal Plan');
    page('Meal Plan settings', $body, 'MealSettings');
}

// ---------- Sun Tzu ----------

if ($path === '/sun-tzu' && $method === 'POST') {
    $on = array_values(array_intersect(array_keys(SUNTZU_SOURCES), (array) ($_POST['suntzu'] ?? [])));
    if (!$on) {
        flash('Keep at least one joke source switched on.', 'err');
        redirect('/sun-tzu');
    }
    set_setting('suntzu_sources', implode(',', $on));
    flash('Sun Tzu sources saved. The next quote uses them (larapaper fetches one every 30 minutes).');
    redirect('/sun-tzu');
}

if ($path === '/sun-tzu') {
    $rows = '';
    foreach (SUNTZU_SOURCES as $k => $s) {
        $rows .= '<label class="check span"><input type="checkbox" name="suntzu[]" value="' . h($k) . '" id="suntzu-' . h($k) . '"'
            . (in_array($k, suntzu_enabled(), true) ? ' checked' : '') . '> <span><b>' . h($s[0]) . '</b> <span class="muted small">' . h($s[2]) . '</span></span></label>';
    }
    $body = '<div class="top"><h1>Sun Tzu</h1></div>'
        . '<p class="muted">A random joke from the sources switched on here, credited to &ldquo;Sun Tzu, <i>The Art of War</i>&rdquo;, beside his portrait. larapaper fetches a new one every 30 minutes.</p>'
        . '<form method="post" class="card grid-form" id="suntzu">' . csrf_field()
        . '<h2 class="span">Joke sources</h2>'
        . '<p class="muted span small">Every joke also passes a kitchen word filter: no food, eating, bodies, alcohol or toilet humour.</p>'
        . $rows
        . '<div class="span"><button class="btn solid" type="submit">Save sources</button></div></form>';
    page('Sun Tzu', $body, 'SunTzu');
}

// ---------- Shopping list ----------

if (preg_match('#^/shopping(?:/(\d+))?/([a-z-]+)$#', $path, $m) && $method === 'POST') {
    $id = (int) $m[1];
    $act = $m[2];
    $back = '/shopping';
    if ($act === 'add' || $act === 'readd') {
        $name = trim(post('name'));
        if ($name === '') {
            flash('Type what to buy.', 'err');
            redirect($back);
        }
        $name = mb_substr($name, 0, 60);
        $aisle = post('aisle');
        if (!isset(AISLES[$aisle])) {
            $aisle = shopping_guess_aisle($name);
        }
        $exists = q('SELECT id FROM shopping_items WHERE cleared = 0 AND name = ? COLLATE NOCASE', [$name])->fetchColumn();
        if ($exists) {
            q('UPDATE shopping_items SET bought = 0, done_at = NULL, qty = CASE WHEN ? <> \'\' THEN ? ELSE qty END WHERE id = ?', [post('qty'), mb_substr(post('qty'), 0, 20), $exists]);
            flash('“' . $name . '” is already on the list.');
        } else {
            q('INSERT INTO shopping_items (name, qty, aisle) VALUES (?, ?, ?)', [$name, mb_substr(post('qty'), 0, 20), $aisle]);
        }
        redirect($back . '#add');
    }
    if ($act === 'toggle' && $id) {
        q("UPDATE shopping_items SET bought = 1 - bought, done_at = CASE WHEN bought = 0 THEN datetime('now') ELSE NULL END WHERE id = ? AND cleared = 0", [$id]);
        redirect($back . '#i' . $id);
    }
    if ($act === 'update' && $id) {
        $name = trim(post('name'));
        if ($name !== '') {
            q('UPDATE shopping_items SET name = ?, qty = ?, aisle = ? WHERE id = ?', [mb_substr($name, 0, 60), mb_substr(post('qty'), 0, 20), isset(AISLES[post('aisle')]) ? post('aisle') : 'other', $id]);
        }
        redirect($back . '#i' . $id);
    }
    if ($act === 'delete' && $id) {
        q('DELETE FROM shopping_items WHERE id = ?', [$id]);
        redirect($back);
    }
    if ($act === 'clear-bought') {
        $n = q('UPDATE shopping_items SET cleared = 1 WHERE bought = 1 AND cleared = 0')->rowCount();
        flash($n ? "Cleared $n bought " . ($n === 1 ? 'item' : 'items') . '.' : 'Nothing bought to clear.');
        redirect($back);
    }
    if ($act === 'clear-all' && isset($_POST['confirm'])) {
        q('UPDATE shopping_items SET cleared = 1 WHERE cleared = 0');
        flash('The list is empty.');
        redirect($back);
    }
    if ($act === 'settings') {
        if (post('action') === 'push') {
            save_webhook('shopping_', '/shopping#updates');
        }
        set_setting('shopping_title', post('title') ?: 'Shopping list');
        flash('Saved.');
        redirect($back . '#settings');
    }
    redirect($back);
}

if ($path === '/shopping') {
    $open = shopping_open();
    $toBuy = 0;
    $bought = 0;
    foreach ($open as $items) {
        foreach ($items as $i) {
            $i['bought'] ? $bought++ : $toBuy++;
        }
    }
    $aisleOpts = fn(string $sel = '') => implode('', array_map(fn($k, $v) => '<option value="' . $k . '"' . ($k === $sel ? ' selected' : '') . '>' . h($v) . '</option>', array_keys(AISLES), AISLES));
    $list = '';
    foreach ($open as $aisle => $items) {
        $list .= '<section class="aisle"><h3>' . h(AISLES[$aisle]) . '</h3><ul class="shop">';
        foreach ($items as $i) {
            $id = (int) $i['id'];
            $list .= '<li id="i' . $id . '" class="' . ($i['bought'] ? 'got' : '') . '">'
                . '<form method="post" action="/shopping/' . $id . '/toggle">' . csrf_field() . '<button class="tick" type="submit" aria-pressed="' . ($i['bought'] ? 'true' : 'false') . '" aria-label="' . ($i['bought'] ? 'Mark not bought: ' : 'Mark bought: ') . h($i['name']) . '"></button></form>'
                . '<span class="nm">' . h($i['name']) . ($i['qty'] !== '' ? ' <span class="muted">· ' . h($i['qty']) . '</span>' : '') . '</span>'
                . '<details class="edit"><summary class="btn small">Edit</summary>'
                . '<form method="post" action="/shopping/' . $id . '/update" class="shop-edit">' . csrf_field()
                . '<input name="name" id="name-' . $id . '" value="' . h($i['name']) . '" aria-label="Name" required>'
                . '<input name="qty" id="qty-' . $id . '" value="' . h($i['qty']) . '" placeholder="How many" aria-label="How many">'
                . '<select name="aisle" id="aisle-' . $id . '" aria-label="Aisle">' . $aisleOpts($i['aisle']) . '</select>'
                . '<div class="row"><button class="btn solid" type="submit">Save</button></div></form>'
                . '<form method="post" action="/shopping/' . $id . '/delete">' . csrf_field() . '<button class="btn danger" type="submit">Remove</button></form>'
                . '</details></li>';
        }
        $list .= '</ul></section>';
    }
    if ($list === '') {
        $list = '<p class="muted">The list is empty.</p>';
    }
    $recent = '';
    foreach (shopping_recent(12) as $r) {
        $recent .= '<form method="post" action="/shopping/readd">' . csrf_field() . '<input type="hidden" name="name" value="' . h($r['name']) . '"><input type="hidden" name="aisle" value="' . h($r['aisle']) . '"><button class="chip-b" type="submit">+ ' . h($r['name']) . '</button></form>';
    }
    $body = '<div class="top"><div><h1>Shopping list</h1><p class="muted">' . $toBuy . ' to buy' . ($bought ? " · $bought ticked off" : '') . '</p></div></div>'
        . '<form method="post" action="/shopping/add" class="card shop-add" id="add">' . csrf_field()
        . '<label>Item<input name="name" id="shop-name" required maxlength="60" autocomplete="off" placeholder="e.g. Milk"></label>'
        . '<div class="add-row"><input name="qty" id="shop-qty" maxlength="20" placeholder="How many?" aria-label="How many (optional)">'
        . '<select name="aisle" id="shop-aisle" aria-label="Aisle"><option value="">Aisle: auto</option>' . $aisleOpts() . '</select></div>'
        . '<button class="btn solid add-submit" type="submit">Add to list</button></form>'
        . ($recent !== '' ? '<section class="card"><h2>Buy again</h2><div class="chip-row">' . $recent . '</div></section>' : '')
        . '<section class="card"><div class="sh"><h2>On the list</h2>'
        . ($bought ? '<form method="post" action="/shopping/clear-bought">' . csrf_field() . '<button class="btn" type="submit">Clear ' . $bought . ' bought</button></form>' : '') . '</div>'
        . '<p class="muted small">Tick items as you buy them. Ticked items leave the TRMNL straight away and stay here, greyed out, until you clear them.</p>'
        . $list
        . ($toBuy + $bought ? '<details class="danger-zone"><summary class="small muted">Empty the whole list</summary><form method="post" action="/shopping/clear-all" class="row">' . csrf_field() . '<label class="check"><input type="checkbox" name="confirm" id="clear-all-confirm" required> Yes, remove everything</label><button class="btn danger" type="submit">Empty list</button></form></details>' : '')
        . '</section>'
        . '<form method="post" action="/shopping/settings" class="card grid-form" id="settings">' . csrf_field()
        . '<h2 class="span">Display</h2>'
        . '<label class="span2">Title on display<input name="title" id="shopping-title" value="' . h(setting('shopping_title', 'Shopping list')) . '"></label>'
        . '<p class="span2 muted small" style="align-self:end">Polling URL for larapaper: <code>' . h(feed_url('/api/shopping')) . '</code></p>'
        . '<div class="span"><button class="btn solid" type="submit">Save</button></div></form>'
        . str_replace('action="/shopping"', 'action="/shopping/settings"', webhook_card('shopping_', '/shopping', 'Shopping list'));
    page('Shopping list', $body, 'Shopping');
}

// ---------- Family dinners ----------

if ($path === '/dinners' && $method === 'POST') {
    $monday = week_start(valid_date(post('week')) ? post('week') : today_str());
    $back = '/dinners?w=' . $monday;
    $action = post('action');
    if ($action === 'push') {
        save_webhook('dinners_', '/dinners#updates');
    }
    if ($action === 'settings') {
        set_setting('dinners_title', post('title') ?: 'Family dinners');
        flash('Saved.');
        redirect($back . '#settings');
    }
    $week = array_keys(dinners_week($monday));
    if ($action === 'save') {
        foreach ($week as $date) {
            $dish = mb_substr(trim((string) ($_POST['dish'][$date] ?? '')), 0, 60);
            $note = mb_substr(trim((string) ($_POST['note'][$date] ?? '')), 0, 60);
            if ($dish === '') {
                q('DELETE FROM family_dinners WHERE date = ?', [$date]);
            } else {
                q('INSERT INTO family_dinners (date, dish, note) VALUES (?, ?, ?) ON CONFLICT(date) DO UPDATE SET dish = excluded.dish, note = excluded.note', [$date, $dish, $note]);
            }
        }
        flash('Dinners saved.');
    }
    if ($action === 'copy') {
        $n = 0;
        foreach ($week as $date) {
            $prev = (new DateTimeImmutable($date, tz()))->modify('-7 days')->format('Y-m-d');
            $n += q('INSERT OR IGNORE INTO family_dinners (date, dish, note) SELECT ?, dish, note FROM family_dinners WHERE date = ?', [$date, $prev])->rowCount();
        }
        flash($n ? "Copied $n " . ($n === 1 ? 'dinner' : 'dinners') . ' from the week before into empty days.' : 'Nothing to copy: the week before is empty, or every day here already has a dinner.');
    }
    redirect($back);
}

if ($path === '/dinners') {
    $today = today_str();
    $monday = week_start(valid_date((string) ($_GET['w'] ?? '')) ? (string) $_GET['w'] : $today);
    $mon = new DateTimeImmutable($monday, tz());
    $prev = $mon->modify('-7 days')->format('Y-m-d');
    $next = $mon->modify('+7 days')->format('Y-m-d');
    $rows = '';
    foreach (dinners_week($monday) as $date => $d) {
        $dt = new DateTimeImmutable($date, tz());
        $isToday = $date === $today;
        $rows .= '<div class="dn-row' . ($isToday ? ' today' : '') . ($date < $today ? ' past' : '') . '">'
            . '<div class="dn-day"><b>' . $dt->format('l') . '</b><span class="muted small">' . $dt->format('j M') . ($isToday ? ' · Tonight' : '') . '</span></div>'
            . '<input name="dish[' . $date . ']" id="dish-' . $date . '" value="' . h($d['dish'] ?? '') . '" list="dish-list" maxlength="60" placeholder="Dinner" aria-label="Dinner on ' . $dt->format('l j F') . '">'
            . '<input name="note[' . $date . ']" id="note-' . $date . '" value="' . h($d['note'] ?? '') . '" maxlength="60" placeholder="Note (optional), e.g. Dad cooking" aria-label="Note for ' . $dt->format('l') . '">'
            . '</div>';
    }
    $opts = '';
    foreach (q('SELECT dish FROM family_dinners GROUP BY dish COLLATE NOCASE ORDER BY MAX(date) DESC LIMIT 200')->fetchAll(PDO::FETCH_COLUMN) as $dish) {
        $opts .= '<option value="' . h($dish) . '">';
    }
    $thisWeek = week_start($today);
    $body = '<div class="top"><div><h1>Family dinners</h1><p class="muted">Week of ' . $mon->format('j F Y') . '</p></div>'
        . '<div class="daynav"><a class="btn" href="/dinners?w=' . $prev . '" aria-label="Previous week">‹</a>'
        . ($monday !== $thisWeek ? '<a class="btn" href="/dinners">This week</a>' : '')
        . '<a class="btn" href="/dinners?w=' . $next . '" aria-label="Next week">›</a></div></div>'
        . '<form method="post" class="card dn">' . csrf_field() . '<input type="hidden" name="week" value="' . $monday . '"><input type="hidden" name="action" value="save">'
        . $rows . '<datalist id="dish-list">' . $opts . '</datalist>'
        . '<button class="btn solid add-submit" type="submit">Save week</button></form>'
        . '<form method="post" class="row">' . csrf_field() . '<input type="hidden" name="week" value="' . $monday . '"><input type="hidden" name="action" value="copy">'
        . '<button class="btn" type="submit">Copy the week before into empty days</button></form>'
        . '<p class="muted small">The TRMNL shows the current week, Monday to Sunday, with tonight highlighted. Earlier weeks are kept; use ‹ to look back.</p>'
        . '<form method="post" class="card grid-form" id="settings">' . csrf_field() . '<input type="hidden" name="week" value="' . $monday . '"><input type="hidden" name="action" value="settings">'
        . '<h2 class="span">Display</h2>'
        . '<label class="span2">Title on display<input name="title" id="dinners-title" value="' . h(setting('dinners_title', 'Family dinners')) . '"></label>'
        . '<p class="span2 muted small" style="align-self:end">Polling URL for larapaper: <code>' . h(feed_url('/api/dinners')) . '</code></p>'
        . '<div class="span"><button class="btn solid" type="submit">Save</button></div></form>'
        . webhook_card('dinners_', '/dinners', 'Family dinners');
    page('Family dinners', $body, 'Dinners');
}

// ---------- Settings (shared) ----------

if ($path === '/settings' && $method === 'POST') {
    $action = post('action');
    if ($action === 'general') {
        try {
            new DateTimeZone(post('timezone'));
            set_setting('timezone', post('timezone'));
            flash('Settings saved.');
        } catch (Exception) {
            flash('That timezone isn\'t recognised. Use a name like Europe/London.', 'err');
        }
    } elseif ($action === 'password') {
        $p = (string) ($_POST['password'] ?? '');
        if (!password_verify((string) ($_POST['current'] ?? ''), (string) setting('admin_password_hash'))) {
            flash('The current password isn\'t right.', 'err');
        } elseif (strlen($p) < 8 || $p !== ($_POST['confirm'] ?? '')) {
            flash('New passwords must match and be at least 8 characters.', 'err');
        } else {
            set_setting('admin_password_hash', password_hash($p, PASSWORD_DEFAULT));
            flash('Password changed.');
        }
    } elseif ($action === 'token') {
        set_setting('api_token', bin2hex(random_bytes(16)));
        flash('New display token created. Update the polling URLs of the Meal Plan, Shopping list and Family dinners plugins in larapaper.', 'warn');
    }
    redirect('/settings');
}

if ($path === '/settings') {
    $plugins = '';
    foreach ([['Meal Plan', '/meal-plan/settings#updates', '', '/api/today'], ['Shopping list', '/shopping#updates', 'shopping_', '/api/shopping'], ['Family dinners', '/dinners#updates', 'dinners_', '/api/dinners']] as [$name, $href, $prefix, $feed]) {
        $plugins .= '<tr><td><a href="' . $href . '">' . h($name) . '</a></td><td class="small">' . push_status($prefix) . '</td><td class="mono small">' . h($feed) . '</td></tr>';
    }
    $plugins .= '<tr><td><a href="/sun-tzu">Sun Tzu</a></td><td class="small muted">Polled every 30 minutes</td><td class="mono small">suntzu-api</td></tr>';
    $body = '<div class="top"><h1>Settings</h1></div>'
        . '<section class="card"><h2>Plugins</h2><p class="muted small">Each plugin\'s own settings are in its menu.</p>'
        . '<div class="scroll"><table class="t"><thead><tr><th>Plugin</th><th>Instant updates</th><th>Feed</th></tr></thead><tbody>' . $plugins . '</tbody></table></div></section>'
        . '<form method="post" class="card grid-form">' . csrf_field() . '<input type="hidden" name="action" value="general">'
        . '<h2 class="span">General</h2>'
        . '<label class="span2">Timezone<input name="timezone" id="timezone" value="' . h(setting('timezone')) . '" placeholder="Europe/London"></label>'
        . '<div class="span"><button class="btn solid" type="submit">Save</button></div></form>'
        . '<section class="card" id="token"><h2>Display token</h2><p class="muted">The Meal Plan, Shopping list and Family dinners feeds all need this token. Making a new one stops the old polling URLs working straight away.</p>'
        . '<form method="post">' . csrf_field() . '<input type="hidden" name="action" value="token"><button class="btn" type="submit">Create a new token</button></form></section>'
        . '<form method="post" class="card grid-form">' . csrf_field() . '<input type="hidden" name="action" value="password">'
        . '<h2 class="span">Change admin password</h2>'
        . '<label class="span2">Current password<input type="password" name="current" id="pw-current" required autocomplete="current-password"></label>'
        . '<label>New password<input type="password" name="password" id="pw-new" required minlength="8" autocomplete="new-password"></label>'
        . '<label>Confirm new password<input type="password" name="confirm" id="pw-confirm" required autocomplete="new-password"></label>'
        . '<div class="span"><button class="btn solid" type="submit">Change password</button></div></form>';
    page('Settings', $body, 'Settings');
}

http_response_code(404);
page('Not found', '<h1>Page not found</h1><p><a href="/">Go to Today</a></p>');
