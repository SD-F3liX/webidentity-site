<?php
/**
 * WEB IDENTITY — statistici proprii de vizite, fără cookie-uri.
 * Primește de la pagină: adresa paginii, site-ul de pe care a venit vizitatorul și lățimea ecranului.
 * Nu salvează IP-ul și nimic care să identifice o persoană (vezi wi_visitor_id).
 */
declare(strict_types=1);
require __DIR__ . '/_lib/db.php';

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function done(int $code = 204): never
{
    http_response_code($code);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    done(405);
}

// boți, crawlere, previzualizări de linkuri — nu sunt vizitatori
$ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
if ($ua === '' || preg_match('/bot|crawl|spider|slurp|preview|lighthouse|pagespeed|headless|curl|wget|python|httpclient|facebookexternalhit|whatsapp/i', $ua)) {
    done();
}

$in = json_decode((string) file_get_contents('php://input', false, null, 0, 2048), true);
if (!is_array($in)) {
    done(400);
}

// doar pagini ale site-ului: cale relativă, fără parametri, lungime rezonabilă
$path = (string) ($in['p'] ?? '');
if (!preg_match('~^/[a-z0-9/._-]{0,150}$~i', $path) || str_starts_with($path, '/admin') || str_starts_with($path, '/api')) {
    done(400);
}

// sursa vizitei: doar numele site-ului (fără adresa completă), iar vizitele interne nu contează ca sursă
$refHost = strtolower((string) parse_url((string) ($in['r'] ?? ''), PHP_URL_HOST));
$refHost = preg_replace('/^www\./', '', $refHost) ?? '';
if ($refHost === 'webidentity.ro' || !preg_match('/^[a-z0-9.-]{0,100}$/', $refHost)) {
    $refHost = '';
}

$utm = strtolower((string) ($in['u'] ?? ''));
if (!preg_match('/^[a-z0-9._-]{0,50}$/', $utm)) {
    $utm = '';
}

$w = (int) ($in['w'] ?? 0);
$device = $w <= 0 ? '' : ($w < 768 ? 'telefon' : ($w < 1100 ? 'tabletă' : 'calculator'));

try {
    $pdo = wi_db();
    $day = wi_today();
    $pdo->prepare('INSERT INTO hits (day, ts, path, ref_host, device, visitor, utm_source) VALUES (?, ?, ?, ?, ?, ?, ?)')
        ->execute([$day, time(), $path, $refHost, $device, wi_visitor_id($pdo, $day), $utm]);

    // păstrăm 25 de luni de statistici (curățenie ocazională, ~1% din cereri)
    if (random_int(1, 100) === 1) {
        $pdo->prepare('DELETE FROM hits WHERE ts < ?')->execute([time() - 25 * 31 * 86400]);
    }
} catch (Throwable) {
    // statisticile nu au voie să strice nimic pe site
}
done();
