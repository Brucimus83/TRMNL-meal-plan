<?php
declare(strict_types=1);

/** WMO weather codes (as used by Open-Meteo) to short, plain words for the e-ink bar. */
function weather_words(int $code): string
{
    return match (true) {
        $code === 0 => 'Clear',
        $code === 1 => 'Mostly clear',
        $code === 2 => 'Partly cloudy',
        $code === 3 => 'Overcast',
        in_array($code, [45, 48], true) => 'Fog',
        in_array($code, [51, 53, 55], true) => 'Drizzle',
        in_array($code, [56, 57], true) => 'Freezing drizzle',
        in_array($code, [61, 63], true) => 'Rain',
        $code === 65 => 'Heavy rain',
        in_array($code, [66, 67], true) => 'Freezing rain',
        in_array($code, [71, 73, 77], true) => 'Snow',
        $code === 75 => 'Heavy snow',
        in_array($code, [80, 81], true) => 'Showers',
        $code === 82 => 'Heavy showers',
        in_array($code, [85, 86], true) => 'Snow showers',
        in_array($code, [95, 96, 99], true) => 'Thunderstorms',
        default => '',
    };
}

/**
 * Current weather and today's range for the configured place, from Open-Meteo
 * (free, no API key). Cached for 30 minutes; if a refresh fails, the last good
 * reading is used for up to 6 hours, then the weather is left off the screen.
 */
function weather(): ?array
{
    $place = trim((string) setting('weather_place', ''));
    $lat = (float) setting('weather_lat', '0');
    $lon = (float) setting('weather_lon', '0');
    if ($place === '' || ($lat == 0.0 && $lon == 0.0)) {
        return null;
    }

    $key = sprintf('%s|%.4f|%.4f', $place, $lat, $lon);
    $cached = json_decode((string) setting('weather_cache', ''), true);
    $age = is_array($cached) && ($cached['key'] ?? '') === $key ? time() - (int) ($cached['at'] ?? 0) : PHP_INT_MAX;
    if ($age < 1800) {
        return $cached['data'];
    }

    $url = 'https://api.open-meteo.com/v1/forecast?' . http_build_query([
        'latitude' => $lat,
        'longitude' => $lon,
        'current' => 'temperature_2m,weather_code',
        'daily' => 'temperature_2m_max,temperature_2m_min,precipitation_probability_max',
        'timezone' => tz()->getName(),
        'forecast_days' => 1,
    ]);
    $raw = @file_get_contents($url, false, stream_context_create(['http' => ['timeout' => 4, 'header' => "User-Agent: meal-plan-board\r\n"]]));
    $j = $raw ? json_decode($raw, true) : null;

    if (!isset($j['current']['temperature_2m'], $j['daily']['temperature_2m_max'][0])) {
        return $age < 6 * 3600 ? $cached['data'] : null;
    }

    $now = (int) round($j['current']['temperature_2m']);
    $hi = (int) round($j['daily']['temperature_2m_max'][0]);
    $lo = (int) round($j['daily']['temperature_2m_min'][0]);
    $rain = isset($j['daily']['precipitation_probability_max'][0]) ? (int) $j['daily']['precipitation_probability_max'][0] : null;
    $words = weather_words((int) $j['current']['weather_code']);

    $text = "{$now}°" . ($words !== '' ? " {$words}" : '') . " · H {$hi}° L {$lo}°" . ($rain !== null && $rain >= 20 ? " · Rain {$rain}%" : '');
    $data = [
        'place' => $place,
        'temp' => $now,
        'summary' => $words,
        'high' => $hi,
        'low' => $lo,
        'rain_chance' => $rain,
        'text' => $text,
    ];
    set_setting('weather_cache', json_encode(['key' => $key, 'at' => time(), 'data' => $data]));
    return $data;
}
