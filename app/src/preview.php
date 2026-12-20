<?php
declare(strict_types=1);

/** An approximate 800x480 render of the e-ink screen, built only from the display payload. */
function eink_html(array $d): string
{
    $cards = '';
    foreach ($d['meals'] as $m) {
        $cls = 'meal ' . $m['state'];
        $tagText = trim(($m['is_now'] ? 'Now' : ($m['is_next'] ? 'Next' : '')) . (!empty($m['done']) ? (($m['is_now'] || $m['is_next']) ? ' · ' : '') . '✓ Done' : ''));
        $tag = $tagText !== '' ? '<span class="tag">' . $tagText . '</span>' : '';
        $li = '';
        foreach ($m['items'] as $it) {
            $bx = !empty($it['eaten']) ? ' eaten' : (!empty($it['half']) ? ' half' : '');
            $li .= '<li><span class="bx' . $bx . '"></span><span>' . h($it['name']) . ($it['portion'] !== '' ? ' <span class="q">' . h($it['portion']) . '</span>' : '') . '</span></li>';
        }
        if ($li === '') {
            $li = '<li class="q">Nothing planned</li>';
        }
        $cards .= "<div class=\"$cls\"><div class=\"hd\"><span class=\"nm\">" . h($m['label']) . '</span><span class="tm">' . h($m['time']) . "</span></div>$tag<ul>$li</ul></div>";
    }
    if (!$d['has_plan']) {
        $cards = '<div class="empty">No plan scheduled for today</div>';
    }
    $note = $d['note'] !== '' ? ' · <span class="note">' . h($d['note']) . '</span>' : '';
    $wx = !empty($d['weather']) ? '<b class="wx">' . h($d['weather']['place'] . ' · ' . $d['weather']['text']) . '</b>' : '';
    return '<div class="fit"><div class="device"><div class="eink"><div class="grid">' . $cards . '</div>'
        . '<div class="titlebar"><b>' . h($d['title']) . '</b><span class="bar">' . h($d['date_long']) . $note . '</span><span class="sp"></span>' . $wx . '</div></div></div></div>';
}
