<?php
/**
 * WebIdentity.ro — contact rapid pe WhatsApp.
 * Înainte să deschidă WhatsApp, vizitatorul lasă numele, firma (opțional) și județul.
 * Datele se salvează în panoul /admin/ (Cereri) și se trimite un email scurt la office@.
 * Browserul nu așteaptă răspunsul (sendBeacon), deci roboții primesc mereu „ok”.
 */
declare(strict_types=1);
require __DIR__ . '/_lib/db.php';

const MAIL_TO       = 'office@webidentity.ro';
const MAIL_FROM     = 'no-reply@webidentity.ro';
const ALLOWED_HOSTS = ['webidentity.ro', 'www.webidentity.ro', 'localhost', '127.0.0.1'];
const RATE_LIMIT    = 6;     // deschideri
const RATE_WINDOW   = 600;   // secunde
const MIN_FILL_MS   = 2500;  // completare mai rapidă = robot
const JUDETE = ['Alba', 'Arad', 'Argeș', 'Bacău', 'Bihor', 'Bistrița-Năsăud', 'Botoșani', 'Brăila', 'Brașov', 'București', 'Buzău', 'Călărași',
    'Caraș-Severin', 'Cluj', 'Constanța', 'Covasna', 'Dâmbovița', 'Dolj', 'Galați', 'Giurgiu', 'Gorj', 'Harghita', 'Hunedoara', 'Ialomița', 'Iași',
    'Ilfov', 'Maramureș', 'Mehedinți', 'Mureș', 'Neamț', 'Olt', 'Prahova', 'Sălaj', 'Satu Mare', 'Sibiu', 'Suceava', 'Teleorman', 'Timiș', 'Tulcea',
    'Vâlcea', 'Vaslui', 'Vrancea', 'strainatate'];

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

function done(int $code = 200): never
{
    http_response_code($code);
    echo '{"ok":' . ($code === 200 ? 'true' : 'false') . '}';
    exit;
}

function line(mixed $v, int $max): string
{
    $v = is_string($v) ? $v : '';
    $v = trim(strip_tags(str_replace(["\r", "\n", "\0", '%0a', '%0d'], ' ', $v)));
    return function_exists('mb_substr') ? mb_substr($v, 0, $max, 'UTF-8') : substr($v, 0, $max);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    done(405);
}
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '') {
    $host = (string) parse_url($origin, PHP_URL_HOST);
    if (!in_array($host, ALLOWED_HOSTS, true) && !str_ends_with($host, '.test')) {
        done(403);
    }
}

// Capcane pentru roboți: câmp ascuns, timp prea scurt, verificare făcută de JavaScript
if (line($_POST['website_url'] ?? '', 200) !== '') {
    done();
}
$ts = (int) ($_POST['form_ts'] ?? 0);
if ($ts <= 0 || (int) (microtime(true) * 1000) - $ts < MIN_FILL_MS) {
    done();
}
if (($_POST['form_chk'] ?? '') !== base_convert((string) (($ts * 7) % 1000003), 10, 36)) {
    done();
}

// Limitare de rată per IP
$ip = $_SERVER['REMOTE_ADDR'] ?? 'necunoscut';
$rateFile = sys_get_temp_dir() . '/wi_wa_' . hash('sha256', $ip . __FILE__);
$now = time();
$hits = is_file($rateFile) ? array_filter((array) json_decode((string) file_get_contents($rateFile), true), static fn($t) => is_int($t) && $t > $now - RATE_WINDOW) : [];
if (count($hits) >= RATE_LIMIT) {
    done(429);
}
$hits[] = $now;
@file_put_contents($rateFile, json_encode(array_values($hits)), LOCK_EX);

// Validare
$name = line($_POST['nume'] ?? '', 100);
$company = line($_POST['companie'] ?? '', 150);
$county = line($_POST['judet'] ?? '', 40);
$lang = line($_POST['lang'] ?? 'ro', 2);
$page = line($_POST['pagina'] ?? '', 150);
$nameLen = function_exists('mb_strlen') ? mb_strlen($name, 'UTF-8') : strlen($name);
if ($nameLen < 2 || !in_array($county, JUDETE, true) || ($_POST['acord'] ?? '') !== 'da') {
    done(422);
}
if (preg_match('~https?://|www\.~i', $name . ' ' . $company)) {
    done(); // linkuri în nume = spam, ignorat în tăcere
}
$countyLabel = $county === 'strainatate' ? 'Din afara României' : $county;

// Salvare în panou
$saved = false;
$id = 0;
try {
    wi_db()->prepare('INSERT INTO leads (created_at, name, email, company, county, services, message, page, emailed, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([wi_now(), $name, '', $company, $countyLabel, 'whatsapp',
            'A deschis conversația pe WhatsApp de pe site (limba ' . strtoupper($lang) . '). Verifică mesajele din WhatsApp.', $page, 0, 'nou']);
    $id = (int) wi_db()->lastInsertId();
    $saved = true;
} catch (Throwable) {
    // dacă baza de date nu e disponibilă, rămâne emailul
}

// Email scurt
$body = implode("\n", [
    'Contact nou pe WhatsApp, de pe webidentity.ro',
    str_repeat('-', 48),
    'Nume:    ' . $name,
    'Firmă:   ' . ($company ?: '—'),
    'Județ:   ' . $countyLabel,
    'Pagina:  ' . ($page ?: '—'),
    'Limba:   ' . strtoupper($lang),
    str_repeat('-', 48),
    'Persoana a fost trimisă în WhatsApp cu un mesaj gata scris. Verifică WhatsApp-ul firmei.',
    'Trimis: ' . wi_now(),
    'Toate cererile: https://webidentity.ro/admin/',
]);
$subject = '=?UTF-8?B?' . base64_encode('WhatsApp: ' . $name . ' (' . $countyLabel . ')') . '?=';
$headers = implode("\r\n", ['From: WebIdentity.ro <' . MAIL_FROM . '>', 'MIME-Version: 1.0', 'Content-Type: text/plain; charset=UTF-8', 'Content-Transfer-Encoding: 8bit']);
$sent = @mail(MAIL_TO, $subject, $body, $headers, '-f' . MAIL_FROM);
if ($sent && $saved) {
    try {
        wi_db()->prepare('UPDATE leads SET emailed = 1 WHERE id = ?')->execute([$id]);
    } catch (Throwable) {
    }
}
done($saved || $sent ? 200 : 500);
