<?php
declare(strict_types=1);

require __DIR__ . '/../src/db.php';
require __DIR__ . '/../src/http.php';
require __DIR__ . '/../src/display.php';
require __DIR__ . '/../src/preview.php';
require __DIR__ . '/../src/push.php';

$method = $_SERVER['REQUEST_METHOD'];
$path = rtrim(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/', '/') ?: '/';

// ---------- Public endpoints (no session) ----------

if ($path === '/health') {
    json_out(['ok' => true]);
}

if ($path === '/api/today' || $path === '/api/display') {
    $token = (string) ($_GET['token'] ?? '');
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if ($token === '' && str_starts_with($auth, 'Bearer ')) {
        $token = substr($auth, 7);
    }
    if (!hash_equals((string) setting('api_token'), $token)) {
        json_out(['error' => 'Invalid or missing token'], 401);
    }
    json_out(display_payload());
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
                push_display();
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

// ---------- Today ----------

if ($path === '/') {
    $now = new DateTimeImmutable('now', tz());
    $plan = plan_for_date($now);
    $d = display_payload($now);
    $body = '<div class="top"><div><h1>Today</h1><p class="muted">' . h($now->format('l j F Y, H:i')) . '</p></div></div>';
    if ($plan) {
        $items = plan_items((int) $plan['id']);
        $total = array_sum(array_map(fn($l) => array_sum(array_column($l, 'kcal')), $items));
        $src = $plan['source'] === 'override' ? 'date override' : 'weekly schedule';
        $body .= '<div class="sum"><span>Plan: <a href="/plans/' . (int) $plan['id'] . '"><b>' . h($plan['name']) . '</b></a> <span class="muted">(from ' . $src . ')</span></span>'
            . '<span class="pill priv" title="Calories are never sent to the display">Admin only</span> Day total <b>' . kcal($total) . '</b></div>';
    } else {
        $body .= '<div class="flash flash-warn">No plan is scheduled for today. <a href="/schedule">Set the schedule</a>.</div>';
    }
    $body .= '<h2>What the display shows</h2><p class="muted">Approximate preview. Calories are not part of the display data.</p><div class="scroller">' . eink_html($d) . '</div>';
    page('Today', $body, 'Today');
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
        q('UPDATE foods SET name = ?, calories = ?, portion = ?, notes = ? WHERE id = ?',
            [$name, max(0, (int) post('calories', '0')), post('portion'), post('notes'), $id]);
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
    $body = '<div class="top"><h1>Meal plans</h1></div>'
        . '<p class="muted">A plan is one day of meals. Assign plans to weekdays on the Schedule page.</p>'
        . '<form method="post" action="/plans" class="card grid-form">' . csrf_field()
        . '<h2 class="span">New plan</h2>'
        . '<label class="span2">Name<input name="name" id="plan-name" required placeholder="e.g. School day A"></label>'
        . '<label class="span2">Note shown on the display <span class="muted">(optional)</span><input name="note" id="plan-note" maxlength="80" placeholder="e.g. You\'re doing brilliantly."></label>'
        . '<div class="span"><button class="btn solid" type="submit">Create plan</button></div></form>'
        . '<div class="scroller"><table class="list cards"><thead><tr><th>Plan</th><th>Items</th><th class="n">kcal / day</th><th>Weekdays</th></tr></thead><tbody>' . $tr . '</tbody></table></div>';
    page('Plans', $body, 'Plans');
}

if (preg_match('#^/plans/(\d+)/preview$#', $path, $m)) {
    $p = find_plan((int) $m[1]);
    $p['override_note'] = '';
    $d = display_payload(null, $p);
    page('Preview', '<div class="top"><h1>Display preview: ' . h($p['name']) . '</h1><a class="btn" href="/plans/' . (int) $p['id'] . '">Back to plan</a></div>'
        . '<p class="muted">Shown as it would look right now. No calorie data is included.</p><div class="scroller">' . eink_html($d) . '</div>'
        . '<details><summary>Raw display data</summary><pre class="code">' . h(json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) . '</pre></details>', 'Plans');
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
    if (!in_array($slot, $validSlots, true) || !$foodId) {
        flash('Choose a food from the list, or fill in a new food.', 'err');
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
            . '<details class="adder"' . ($list ? '' : ' data-desktop-open') . '><summary class="btn">+ Add food</summary>'
            . '<form method="post" action="/plans/' . (int) $p['id'] . '/items" class="add">' . csrf_field()
            . '<input type="hidden" name="slot_key" value="' . $sk . '">'
            . '<select name="food_id" id="add-food-' . $sk . '" aria-label="Food">' . $foodOpts . '</select>'
            . '<div class="add-row"><input type="number" name="quantity" id="add-qty-' . $sk . '" value="1" step="0.25" min="0.25" aria-label="Quantity" title="Quantity (multiplies calories)">'
            . '<input name="portion" id="add-portion-' . $sk . '" placeholder="Portion (optional)" aria-label="Portion override">'
            . '<button class="btn solid" type="submit">Add</button></div>'
            . '<details class="newfood"><summary>Not in the list? Create a new food</summary><div class="newfood-fields">'
            . '<label>Name<input name="new_name" id="new-name-' . $sk . '"></label>'
            . '<label>Default portion<input name="new_portion" id="new-portion-' . $sk . '" placeholder="e.g. 1 bowl"></label>'
            . '<label>Calories<input type="number" name="new_calories" id="new-kcal-' . $sk . '" min="0" inputmode="numeric"></label>'
            . '<p class="muted small">Leave the list above on “Choose a food…” and press Add.</p></div></details>'
            . '</form></details></section>';
    }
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
    page($p['name'], $body, 'Plans');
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

// ---------- Settings ----------

if ($path === '/settings' && $method === 'POST') {
    $action = post('action');
    if ($action === 'general') {
        try {
            new DateTimeZone(post('timezone'));
            set_setting('timezone', post('timezone'));
        } catch (Exception) {
            flash('That timezone isn\'t recognised. Use a name like Europe/London.', 'err');
            redirect('/settings');
        }
        set_setting('display_title', post('display_title') ?: 'Meal Plan');
        set_setting('show_portions', isset($_POST['show_portions']) ? '1' : '0');
        // Weather location: a new place name is looked up with Open-Meteo's free geocoder.
        $place = post('weather_place');
        if ($place === '') {
            set_setting('weather_place', '');
        } elseif ($place !== setting('weather_place', '')) {
            $geo = json_decode((string) @file_get_contents('https://geocoding-api.open-meteo.com/v1/search?' . http_build_query(['name' => $place, 'count' => 1, 'language' => 'en']), false, stream_context_create(['http' => ['timeout' => 5]])), true);
            $hit = $geo['results'][0] ?? null;
            if (!$hit) {
                flash("Couldn't find “{$place}”. Try adding the county, or a nearby town.", 'err');
                redirect('/settings');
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
        flash('Settings saved.');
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
    } elseif ($action === 'push') {
        $url = post('webhook_url');
        if ($url !== '' && !preg_match('#^https?://#', $url)) {
            flash('The webhook URL must start with http:// or https://.', 'err');
            redirect('/settings');
        }
        set_setting('webhook_url', $url);
        if ($url === '') {
            flash('Instant updates turned off. larapaper will poll every 15 minutes instead.');
        } else {
            $r = push_display(true);
            flash($r['status'] === 'sent' ? 'Saved and sent to larapaper. The screen updates the next time the TRMNL wakes.' : 'Saved, but sending failed: ' . ($r['error'] ?? 'unknown error'), $r['status'] === 'sent' ? 'ok' : 'err');
        }
    } elseif ($action === 'token') {
        set_setting('api_token', bin2hex(random_bytes(16)));
        flash('New display token created. Update the polling URL in larapaper.', 'warn');
    }
    redirect('/settings');
}

if ($path === '/settings') {
    // larapaper polls the app directly on the Docker network, not through HTTPS.
    $base = getenv('FEED_BASE_URL') ?: 'http://trmnl-meal-plan';
    $feed = rtrim($base, '/') . '/api/today?token=' . setting('api_token');
    $slotRows = '';
    foreach (slots() as $s) {
        $k = h($s['key']);
        $slotRows .= '<div class="slot-row"><input name="slot_label[' . $k . ']" id="slot-label-' . $k . '" value="' . h($s['label']) . '" aria-label="Meal name">'
            . '<input type="time" name="slot_time[' . $k . ']" id="slot-time-' . $k . '" value="' . h($s['time']) . '" aria-label="Time"></div>';
    }
    $body = '<div class="top"><h1>Settings</h1></div>'
        . '<form method="post" class="card grid-form">' . csrf_field() . '<input type="hidden" name="action" value="general">'
        . '<h2 class="span">Display</h2>'
        . '<label>Title on display<input name="display_title" id="display-title" value="' . h(setting('display_title')) . '"></label>'
        . '<label>Timezone<input name="timezone" id="timezone" value="' . h(setting('timezone')) . '" placeholder="Europe/London"></label>'
        . '<label class="span2">Weather for <span class="muted">(leave empty to hide)</span><input name="weather_place" id="weather-place" value="' . h(setting('weather_place', '')) . '" placeholder="Gamlingay"></label>'
        . '<p class="span2 muted small" style="align-self:end">' . (($w = weather()) ? 'Now: ' . h($w['text']) . '<br>' : '') . 'Forecast from Open-Meteo. Location ' . h(setting('weather_lat')) . ', ' . h(setting('weather_lon')) . '</p>'
        . '<label class="check span"><input type="checkbox" name="show_portions" id="show-portions"' . (setting('show_portions') === '1' ? ' checked' : '') . '> Show portions on the display</label>'
        . '<div class="span"><h3>Meals and times</h3><p class="muted small">The display highlights a meal from its start time until the next meal starts.</p><div class="slot-grid">' . $slotRows . '</div></div>'
        . '<div class="span"><button class="btn solid" type="submit">Save settings</button></div></form>'
        . '<section class="card"><h2>larapaper connection</h2><p class="muted">Use this as the polling URL of the Meal Plan plugin in larapaper. It returns meal names and portions only, never calories.</p>'
        . '<pre class="code">' . h($feed) . '</pre>'
        . '<form method="post">' . csrf_field() . '<input type="hidden" name="action" value="token"><button class="btn" type="submit">Create a new token</button> <span class="muted small">The old URL stops working straight away.</span></form></section>'
        . '<form method="post" class="card grid-form">' . csrf_field() . '<input type="hidden" name="action" value="push">'
        . '<h2 class="span">Instant screen updates</h2>'
        . '<p class="muted span">When this is set, changes to foods, plans and the schedule are sent to larapaper straight away, and again at each meal\'s start time so the Now highlight moves on time. The TRMNL shows them the next time it wakes.</p>'
        . '<label class="span">larapaper webhook URL<input name="webhook_url" id="webhook-url" value="' . h(setting('webhook_url', '')) . '" placeholder="http://larapaper-app-1:8080/api/custom_plugins/…"></label>'
        . '<p class="small span">' . (setting('webhook_url', '') === '' ? '<span class="muted">Off.</span>' : 'Last sent: <b>' . h(setting('push_last_ok', '') ?: 'never') . '</b>' . (setting('push_last_error', '') !== '' ? '<br><span style="color:var(--err)">Last problem: ' . h(setting('push_last_error')) . '</span>' : '')) . '</p>'
        . '<div class="span"><button class="btn solid" type="submit">Save and send now</button></div></form>'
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
