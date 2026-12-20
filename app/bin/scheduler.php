<?php
declare(strict_types=1);

// Runs alongside Apache. Once a minute it checks whether what any plugin should
// show has changed (a meal start time passed, the date rolled over, or an edit
// whose instant push failed) and, if so, pushes it to larapaper. Once an hour it
// pushes regardless, in case larapaper lost its data.

require __DIR__ . '/../src/db.php';
require __DIR__ . '/../src/display.php';
require __DIR__ . '/../src/push.php';

$lastForced = 0;
fwrite(STDOUT, "meal-plan scheduler started\n");

while (true) {
    try {
        $force = time() - $lastForced >= 3600;
        foreach (push_all($force) as $prefix => $r) {
            if ($r['status'] === 'sent' || $r['status'] === 'error') {
                fwrite(STDOUT, date('c') . ' ' . PUSH_PLUGINS[$prefix] . ' push ' . $r['status'] . (isset($r['error']) ? ': ' . $r['error'] : '') . "\n");
            }
        }
        if ($force) {
            $lastForced = time();
        }
    } catch (Throwable $e) {
        fwrite(STDERR, date('c') . ' scheduler error: ' . $e->getMessage() . "\n");
    }
    // Wake a couple of seconds after the start of the next minute.
    sleep(62 - (int) date('s'));
}
