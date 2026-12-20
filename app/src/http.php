<?php
declare(strict_types=1);

function h(mixed $v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function redirect(string $to): never
{
    header('Location: ' . $to, true, 303);
    exit;
}

function flash(?string $msg = null, string $kind = 'ok'): ?array
{
    if ($msg !== null) {
        $_SESSION['flash'] = [$kind, $msg];
        return null;
    }
    $f = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $f;
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . h(csrf_token()) . '">';
}

function check_csrf(): void
{
    if (!hash_equals(csrf_token(), (string) ($_POST['_csrf'] ?? ''))) {
        http_response_code(403);
        exit('Your session expired. Go back, refresh the page and try again.');
    }
}

function is_logged_in(): bool
{
    return !empty($_SESSION['admin']);
}

function post(string $key, string $default = ''): string
{
    return trim((string) ($_POST[$key] ?? $default));
}

function json_out(mixed $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

const BRAND = 'Russell TRMNL Management';

/*
 * Menus, one per plugin. Each group: [name, short name for the phone tab bar, icon, pages].
 * Pages: page id (passed to page() as $active) => [href, label].
 */
const NAV = [
    ['Meal Plan', 'Meal Plan', '<path d="M7 3v8M4 3v5a3 3 0 0 0 6 0V3M7 11v10M17 21V3c-2.5 1.5-4 4-4 8h4"/>', [
        'Today' => ['/', 'Today'],
        'History' => ['/history', 'History'],
        'Templates' => ['/plans', 'Templates'],
        'Foods' => ['/foods', 'Foods'],
        'Schedule' => ['/schedule', 'Schedule'],
        'MealSettings' => ['/meal-plan/settings', 'Settings'],
    ]],
    ['Shopping list', 'Shopping', '<path d="M3 4h2l2.4 11h11L21 7H6.2"/><circle cx="9" cy="19.5" r="1.5"/><circle cx="17" cy="19.5" r="1.5"/>', [
        'Shopping' => ['/shopping', 'Shopping list'],
    ]],
    ['Family dinners', 'Dinners', '<path d="M4 11h16v2a7 7 0 0 1-7 7h-2a7 7 0 0 1-7-7v-2zM2 11h20M9 4c0 1.5 1 1.5 1 3M14 4c0 1.5 1 1.5 1 3"/>', [
        'Dinners' => ['/dinners', 'Family dinners'],
    ]],
    ['Sun Tzu', 'Sun Tzu', '<path d="M6 4h11a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2H6zM6 4a2 2 0 0 0-2 2v1h2M10 9h5M10 13h5"/>', [
        'SunTzu' => ['/sun-tzu', 'Sun Tzu'],
    ]],
    ['Settings', 'Settings', '<circle cx="12" cy="12" r="3"/><path d="M12 2v3M12 19v3M2 12h3M19 12h3M4.9 4.9l2.1 2.1M17 17l2.1 2.1M4.9 19.1L7 17M17 7l2.1-2.1"/>', [
        'Settings' => ['/settings', 'Settings'],
    ]],
];

/** Sidebar (wide screens), bottom tab bar (phones) and, on phones, the current plugin's page tabs. */
function nav_html(string $active): array
{
    $icon = fn(string $p) => '<svg viewBox="0 0 24 24" aria-hidden="true">' . $p . '</svg>';
    $cur = fn(bool $on) => $on ? ' class="on" aria-current="page"' : '';
    $side = $tabs = $sub = '';
    foreach (NAV as [$name, $short, $svg, $pages]) {
        $inGroup = isset($pages[$active]);
        $first = reset($pages)[0];
        $tabs .= '<a href="' . $first . '"' . ($inGroup ? ' class="on"' : '') . '>' . $icon($svg) . '<span>' . h($short) . '</span></a>';
        if (count($pages) === 1) {
            $side .= '<a href="' . $first . '"' . $cur($inGroup) . '>' . $icon($svg) . '<span>' . h($name) . '</span></a>';
            continue;
        }
        $side .= '<div class="side-h">' . $icon($svg) . '<span>' . h($name) . '</span></div>';
        foreach ($pages as $id => [$href, $label]) {
            $side .= '<a class="sub' . ($id === $active ? ' on" aria-current="page"' : '"') . ' href="' . $href . '"><span>' . h($label) . '</span></a>';
            if ($inGroup) {
                $sub .= '<a href="' . $href . '"' . $cur($id === $active) . '>' . h($label) . '</a>';
            }
        }
    }
    return [$side, $tabs, $sub ? '<nav class="subnav" aria-label="' . h('Pages') . '">' . $sub . '</nav>' : ''];
}

function page(string $title, string $body, string $active = ''): never
{
    $nav = '';
    $tabs = '';
    $subnav = '';
    $logout = '';
    if (is_logged_in()) {
        [$nav, $tabs, $subnav] = nav_html($active);
        $logout = '<form method="post" action="/logout" class="logout">' . csrf_field() . '<button type="submit" class="link">Log out</button></form>';
    }
    $flash = '';
    if ($f = flash()) {
        $flash = '<div class="flash flash-' . h($f[0]) . '" role="status">' . h($f[1]) . '</div>';
    }
    $t = h($title);
    $brand = h(BRAND);
    echo <<<HTML
    <!doctype html>
    <html lang="en">
    <head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#2f6f62">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-title" content="TRMNL">
    <meta name="apple-mobile-web-app-status-bar-style" content="default">
    <link rel="manifest" href="/manifest.webmanifest">
    <link rel="icon" type="image/png" sizes="192x192" href="/icon-192.png">
    <link rel="apple-touch-icon" href="/icon-180.png">
    <title>$t · $brand</title>
    <link rel="stylesheet" href="/style.css?v=8">
    </head>
    <body>
    <header class="mtop"><a class="brand" href="/">$brand</a>$logout</header>
    <div class="app">
      <nav class="side" aria-label="Main"><a class="brand" href="/">$brand</a>$nav<div class="side-foot">$logout</div></nav>
      <nav class="tabs" aria-label="Plugins">$tabs</nav>
      <main class="main">$subnav$flash$body</main>
    </div>
    <script>
    // Scale the 800x480 e-ink preview down to fit narrow screens.
    function fitPreviews() {
      document.querySelectorAll('.fit').forEach(function (box) {
        var dev = box.firstElementChild; if (!dev) return;
        dev.style.transform = 'none';
        var s = Math.min(1, box.clientWidth / dev.offsetWidth);
        dev.style.transform = 'scale(' + s + ')';
        box.style.height = (dev.offsetHeight * s) + 'px';
      });
    }
    window.addEventListener('resize', fitPreviews); fitPreviews();
    // Sections marked data-desktop-open start expanded on wide screens, collapsed on phones.
    if (window.matchMedia('(min-width: 761px)').matches) {
      document.querySelectorAll('details[data-desktop-open]').forEach(function (d) { d.open = true; });
    }
    // After adding an item, reopen that meal's add form so several foods can be added in a row.
    if (location.hash.indexOf('#slot-') === 0) {
      var a = document.querySelector(location.hash + ' details.adder'); if (a) a.open = true;
    }
    </script>
    </body>
    </html>
    HTML;
    exit;
}
