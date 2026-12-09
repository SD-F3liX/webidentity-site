<?php
/**
 * WEB IDENTITY — recenzii Google preluate automat (Google Places API, varianta nouă).
 *
 * - Cheia API NU stă în site: se citește din webidentity-config.php, aflat cu un nivel
 *   DEASUPRA folderului public_html (pe cPanel: /home/UTILIZATOR/webidentity-config.php).
 * - Google este întrebat cel mult o dată la 24 de ore; între timp se servește copia salvată
 *   în /home/UTILIZATOR/webidentity-cache/recenzii.json (tot în afara site-ului public).
 * - Dacă Google nu răspunde, se servește ultima copie bună. Fără cheie și fără copie: 200 cu ok=false,
 *   iar secțiunea de recenzii rămâne ascunsă pe site.
 * PHP 8.2+, extensia curl (sau allow_url_fopen).
 */
declare(strict_types=1);

const TTL         = 86400;           // reîmprospătare: o dată pe zi
const RETRY_AFTER = 900;             // după o eroare, nu mai întrebăm Google 15 minute
const MAX_REVIEWS = 5;
const SEARCH_TEXT = 'WebiDentity Craiova';
const LAT         = 44.2819421;
const LNG         = 23.7994625;

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

$home      = dirname(__DIR__, 2);
$cfgFile   = $home . '/webidentity-config.php';
$cacheDir  = $home . '/webidentity-cache';
$cacheFile = $cacheDir . '/recenzii.json';
$failFile  = $cacheDir . '/recenzii.fail';

function respond(int $code, array $data, int $maxAge): never
{
    http_response_code($code);
    header('Cache-Control: public, max-age=' . $maxAge);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function publicData(array $c): array
{
    return [
        'ok'      => true,
        'rating'  => $c['rating'] ?? null,
        'count'   => $c['count'] ?? 0,
        'url'     => $c['url'] ?? '',
        'reviews' => $c['reviews'] ?? [],
        'updated' => gmdate('c', (int) ($c['fetchedAt'] ?? time())),
    ];
}

function google(string $method, string $url, string $key, string $mask, ?array $body = null): ?array
{
    $headers = ['X-Goog-Api-Key: ' . $key, 'X-Goog-FieldMask: ' . $mask, 'Accept: application/json'];
    $payload = $body === null ? null : json_encode($body);
    if ($payload !== null) {
        $headers[] = 'Content-Type: application/json';
    }
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_TIMEOUT        => 8,
            CURLOPT_CONNECTTIMEOUT => 4,
        ]);
        if ($payload !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        }
        $raw  = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
    } else {
        $ctx  = stream_context_create(['http' => [
            'method' => $method, 'header' => implode("\r\n", $headers), 'content' => $payload ?? '',
            'timeout' => 8, 'ignore_errors' => true,
        ]]);
        $raw  = @file_get_contents($url, false, $ctx);
        $code = 0;
        foreach ($http_response_header ?? [] as $h) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
                $code = (int) $m[1];
            }
        }
    }
    if (!is_string($raw) || $code !== 200) {
        return null;
    }
    $json = json_decode($raw, true);
    return is_array($json) ? $json : null;
}

function fetchFromGoogle(string $key, string $placeId): ?array
{
    if ($placeId === '') {
        $found = google('POST', 'https://places.googleapis.com/v1/places:searchText', $key, 'places.id,places.displayName', [
            'textQuery'    => SEARCH_TEXT,
            'languageCode' => 'ro',
            'locationBias' => ['circle' => ['center' => ['latitude' => LAT, 'longitude' => LNG], 'radius' => 300.0]],
        ]);
        $placeId = (string) ($found['places'][0]['id'] ?? '');
        if ($placeId === '') {
            return null;
        }
    }
    $d = google('GET', 'https://places.googleapis.com/v1/places/' . rawurlencode($placeId) . '?languageCode=ro', $key,
        'id,rating,userRatingCount,googleMapsUri,reviews');
    if ($d === null) {
        return null;
    }
    $reviews = [];
    foreach ($d['reviews'] ?? [] as $r) {
        $text = trim((string) ($r['text']['text'] ?? $r['originalText']['text'] ?? ''));
        if ($text === '') {
            continue;
        }
        $reviews[] = [
            'author'    => (string) ($r['authorAttribution']['displayName'] ?? 'Client Google'),
            'authorUrl' => (string) ($r['authorAttribution']['uri'] ?? ''),
            'rating'    => (int) ($r['rating'] ?? 0),
            'text'      => $text,
            'time'      => (string) ($r['relativePublishTimeDescription'] ?? ''),
            'url'       => (string) ($r['googleMapsUri'] ?? ''),
        ];
        if (count($reviews) >= MAX_REVIEWS) {
            break;
        }
    }
    return [
        'placeId'   => (string) ($d['id'] ?? $placeId),
        'rating'    => isset($d['rating']) ? round((float) $d['rating'], 1) : null,
        'count'     => (int) ($d['userRatingCount'] ?? 0),
        'url'       => (string) ($d['googleMapsUri'] ?? ''),
        'reviews'   => $reviews,
        'fetchedAt' => time(),
    ];
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    respond(405, ['ok' => false], 0);
}

$cache = is_file($cacheFile) ? json_decode((string) file_get_contents($cacheFile), true) : null;
$cache = is_array($cache) ? $cache : null;

if ($cache && time() - (int) ($cache['fetchedAt'] ?? 0) < TTL) {
    respond(200, publicData($cache), 3600);
}

$cfg = is_file($cfgFile) ? (require $cfgFile) : [];
$key = is_array($cfg) ? trim((string) ($cfg['google_places_key'] ?? '')) : '';
$recentFail = is_file($failFile) && time() - (int) filemtime($failFile) < RETRY_AFTER;

if ($key !== '' && !$recentFail) {
    if (!is_dir($cacheDir)) {
        @mkdir($cacheDir, 0750, true);
    }
    $lock = @fopen($cacheDir . '/recenzii.lock', 'c');
    if ($lock && flock($lock, LOCK_EX | LOCK_NB)) {
        $placeId = trim((string) ($cfg['google_place_id'] ?? $cache['placeId'] ?? ''));
        $fresh   = fetchFromGoogle($key, $placeId);
        if ($fresh !== null) {
            file_put_contents($cacheFile, json_encode($fresh, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
            @unlink($failFile);
            flock($lock, LOCK_UN);
            respond(200, publicData($fresh), 3600);
        }
        @touch($failFile);
        flock($lock, LOCK_UN);
    }
}

if ($cache) {
    respond(200, publicData($cache), 600);
}
// 200 (nu 503): lipsa recenziilor nu e o eroare a paginii și nu trebuie să apară ca eroare în consola browserului
respond(200, ['ok' => false, 'error' => $key === '' ? 'not-configured' : 'unavailable'], 300);
