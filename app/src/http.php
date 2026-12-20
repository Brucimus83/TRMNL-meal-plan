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

function page(string $title, string $body, string $active = ''): never
{
    $nav = '';
    $logout = '';
    if (is_logged_in()) {
        $icons = [
            'Today' => '<circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/>',
            'History' => '<path d="M4 20V10M10 20V4M16 20v-7M22 20H2"/>',
            'Templates' => '<path d="M8 6h12M8 12h12M8 18h12"/><circle cx="4" cy="6" r="1"/><circle cx="4" cy="12" r="1"/><circle cx="4" cy="18" r="1"/>',
            'Foods' => '<circle cx="12" cy="13" r="8"/><circle cx="12" cy="13" r="4"/>',
            'Schedule' => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/>',
            'Settings' => '<circle cx="12" cy="12" r="3"/><path d="M12 2v3M12 19v3M2 12h3M19 12h3M4.9 4.9l2.1 2.1M17 17l2.1 2.1M4.9 19.1L7 17M17 7l2.1-2.1"/>',
        ];
        foreach (['/' => 'Today', '/history' => 'History', '/plans' => 'Templates', '/foods' => 'Foods', '/schedule' => 'Schedule', '/settings' => 'Settings'] as $href => $label) {
            $on = $active === $label ? ' class="on" aria-current="page"' : '';
            $nav .= "<a href=\"$href\"$on><svg viewBox=\"0 0 24 24\" aria-hidden=\"true\">{$icons[$label]}</svg><span>" . h($label) . '</span></a>';
        }
        $logout = '<form method="post" action="/logout" class="logout">' . csrf_field() . '<button type="submit" class="link">Log out</button></form>';
    }
    $flash = '';
    if ($f = flash()) {
        $flash = '<div class="flash flash-' . h($f[0]) . '" role="status">' . h($f[1]) . '</div>';
    }
    $t = h($title);
    echo <<<HTML
    <!doctype html>
    <html lang="en">
    <head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#2f6f62">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-title" content="Meals">
    <meta name="apple-mobile-web-app-status-bar-style" content="default">
    <link rel="manifest" href="/manifest.webmanifest">
    <link rel="icon" type="image/png" sizes="192x192" href="/icon-192.png">
    <link rel="apple-touch-icon" href="/icon-180.png">
    <title>$t · Meal Plan Board</title>
    <link rel="stylesheet" href="/style.css?v=5">
    </head>
    <body>
    <header class="mtop"><a class="brand" href="/">Meal Plan Board</a>$logout</header>
    <div class="app">
      <nav class="side" aria-label="Main"><a class="brand" href="/">Meal Plan Board</a>$nav<div class="side-foot">$logout</div></nav>
      <main class="main">$flash$body</main>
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
