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
        http_response_code(419);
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
    if (is_logged_in()) {
        foreach (['/' => 'Today', '/plans' => 'Plans', '/foods' => 'Foods', '/schedule' => 'Schedule', '/settings' => 'Settings'] as $href => $label) {
            $on = $active === $label ? ' class="on" aria-current="page"' : '';
            $nav .= "<a href=\"$href\"$on>" . h($label) . '</a>';
        }
        $nav .= '<form method="post" action="/logout" class="logout">' . csrf_field() . '<button type="submit" class="link">Log out</button></form>';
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
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>$t · Meal Plan Board</title>
    <link rel="stylesheet" href="/style.css">
    </head>
    <body>
    <div class="app">
      <nav class="side"><a class="brand" href="/">Meal Plan Board</a>$nav</nav>
      <main class="main">$flash$body</main>
    </div>
    </body>
    </html>
    HTML;
    exit;
}
