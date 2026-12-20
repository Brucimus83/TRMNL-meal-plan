<?php
declare(strict_types=1);

/*
 * Which joke sources the Sun Tzu plugin may use. The suntzu-api container reads
 * the enabled list from /api/suntzu-sources over the Docker network.
 */

const SUNTZU_SOURCES = [
    'advice'    => ['Advice Slip', 'https://api.adviceslip.com', 'One-line advice'],
    'buzzwords' => ['Corporate BS Generator', 'https://corporatebs-generator.sameerkumar.website', 'Business buzzword nonsense'],
    'dadjoke'   => ['icanhazdadjoke', 'https://icanhazdadjoke.com', 'Dad jokes'],
    'pun'       => ['JokeAPI', 'https://v2.jokeapi.dev', 'Puns, safe mode only'],
    'toms'      => ["Tom's Shit Jokes", 'https://www.tomsshitjokes.com', 'Groan-worthy one-liners; rude, food, drink and health categories skipped'],
];

/** Enabled source keys, in the order above. */
function suntzu_enabled(): array
{
    $raw = setting('suntzu_sources');
    $on = $raw === null ? array_keys(SUNTZU_SOURCES) : explode(',', $raw);
    return array_values(array_intersect(array_keys(SUNTZU_SOURCES), $on));
}
