<?php
/**
 * WebIdentity.ro — backend configurator de proiect (PHP 8.2+)
 * Validare + sanitizare, honeypot, capcană de timp, limitare de rată, răspuns JSON.
 * Salvează cererea în baza de date (panoul /admin/) și o trimite pe email la office@webidentity.ro prin mail() (cPanel).
 */
declare(strict_types=1);
require __DIR__ . '/_lib/db.php';

const MAIL_TO      = 'office@webidentity.ro';
const MAIL_FROM    = 'no-reply@webidentity.ro';   // trebuie să existe pe domeniu (SPF/DKIM)
const ALLOWED_HOSTS = ['webidentity.ro', 'www.webidentity.ro', 'localhost', '127.0.0.1'];
const RATE_LIMIT   = 5;      // cereri
const RATE_WINDOW  = 600;    // secunde
const MIN_FILL_MS  = 3000;   // completare mai rapidă de 3s = bot

const ALLOWED = [
    'servicii' => ['branding', 'website', 'crm', 'google-ads', 'meta-ads', 'seo', 'landing', 'social', 'mentenanta'],
    'industrie' => ['medicina', 'ecommerce', 'servicii', 'blog', 'imm', 'altul'],
    'buget'     => ['sub-1500', '1500-5000', '5000-15000', 'peste-15000'],
    'termen'    => ['urgent', '1-3-luni', 'flexibil'],
];

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

function respond(int $code, array $data): never
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// Funcții UTF-8 care merg și fără extensia mbstring (nu e activă pe orice hosting)
function u_len(string $v): int
{
    return function_exists('mb_strlen') ? mb_strlen($v, 'UTF-8') : (int) preg_match_all('/./us', $v);
}

function u_cut(string $v, int $max): string
{
    if (function_exists('mb_substr')) {
        return mb_substr($v, 0, $max, 'UTF-8');
    }
    preg_match('/^.{0,' . $max . '}/us', $v, $m);
    return $m[0] ?? '';
}

function clean(mixed $v, int $max = 500): string
{
    if (!is_string($v)) {
        return '';
    }
    $v = strip_tags($v);
    $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $v) ?? '';
    return trim(u_cut($v, $max));
}

function oneLine(string $v): string
{
    return trim(str_replace(["\r", "\n", '%0a', '%0d'], ' ', $v)); // anti header-injection
}

// 1. Doar POST
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    respond(405, ['ok' => false, 'message' => 'Metodă nepermisă.']);
}

// 2. Origine (dacă browserul o trimite)
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '') {
    $host = (string) parse_url($origin, PHP_URL_HOST);
    if (!in_array($host, ALLOWED_HOSTS, true) && !str_ends_with($host, '.test')) {
        respond(403, ['ok' => false, 'message' => 'Origine nepermisă.']);
    }
}

// Limba paginii de pe care a fost trimis formularul (pentru mesajele de răspuns)
$lang = clean($_POST['lang'] ?? 'ro', 2);
$T = [
    'ro' => ['ok' => 'Mulțumim! Am primit cererea și revenim în cel mult o zi lucrătoare.', 'rate' => 'Prea multe cereri. Te rugăm să încerci din nou în câteva minute.', 'check' => 'Verifică câmpurile marcate.', 'fail' => 'Cererea nu a putut fi trimisă acum. Scrie-ne direct la '],
    'en' => ['ok' => 'Thank you! We have received your request and will reply within one working day at most.', 'rate' => 'Too many requests. Please try again in a few minutes.', 'check' => 'Please check the highlighted fields.', 'fail' => 'Your request could not be sent right now. Email us directly at '],
    'es' => ['ok' => '¡Gracias! Hemos recibido tu solicitud y te responderemos en un máximo de un día laborable.', 'rate' => 'Demasiadas solicitudes. Inténtalo de nuevo en unos minutos.', 'check' => 'Revisa los campos marcados.', 'fail' => 'No se ha podido enviar la solicitud ahora. Escríbenos directamente a '],
    'fr' => ['ok' => 'Merci ! Nous avons bien reçu votre demande et vous répondrons sous un jour ouvré au plus.', 'rate' => 'Trop de demandes. Merci de réessayer dans quelques minutes.', 'check' => 'Vérifiez les champs signalés.', 'fail' => "La demande n'a pas pu être envoyée pour le moment. Écrivez-nous directement à "],
    'de' => ['ok' => 'Vielen Dank! Wir haben Ihre Anfrage erhalten und antworten innerhalb von höchstens einem Werktag.', 'rate' => 'Zu viele Anfragen. Bitte versuchen Sie es in einigen Minuten erneut.', 'check' => 'Bitte prüfen Sie die markierten Felder.', 'fail' => 'Die Anfrage konnte gerade nicht gesendet werden. Schreiben Sie uns direkt an '],
];
if (!isset($T[$lang])) {
    $lang = 'ro';
}
$T = $T[$lang];

// 3. Honeypot + capcană de timp: boții primesc „succes” fără ca mesajul să fie trimis
$success = ['ok' => true, 'message' => $T['ok']];
if (clean($_POST['website_url'] ?? '') !== '') {
    respond(200, $success);
}
$ts = (int) ($_POST['form_ts'] ?? 0);
$elapsed = (int) (microtime(true) * 1000) - $ts;
if ($ts > 0 && $elapsed < MIN_FILL_MS) {
    respond(200, $success);
}

// 4. Limitare de rată per IP (fișier temporar, fără bază de date)
$ip = $_SERVER['REMOTE_ADDR'] ?? 'necunoscut';
$rateFile = sys_get_temp_dir() . '/wi_rate_' . hash('sha256', $ip . __FILE__);
$now = time();
$hits = [];
if (is_file($rateFile)) {
    $hits = array_filter(
        (array) json_decode((string) file_get_contents($rateFile), true),
        static fn($t) => is_int($t) && $t > $now - RATE_WINDOW
    );
}
// …și per sesiune (cookie), ca a doua barieră
session_name('wi_form');
session_start(['cookie_httponly' => true, 'cookie_secure' => !empty($_SERVER['HTTPS']), 'cookie_samesite' => 'Strict']);
$sessionHits = array_filter((array) ($_SESSION['hits'] ?? []), static fn($t) => is_int($t) && $t > $now - RATE_WINDOW);

if (count($hits) >= RATE_LIMIT || count($sessionHits) >= RATE_LIMIT) {
    respond(429, ['ok' => false, 'message' => $T['rate']]);
}

// 5. Validare
$errors = [];

$services = array_values(array_unique(array_filter(
    array_map(static fn($v) => clean($v, 30), (array) ($_POST['servicii'] ?? [])),
    static fn($v) => in_array($v, ALLOWED['servicii'], true)
)));
if ($services === []) {
    $errors['servicii'] = 'Alege cel puțin un serviciu.';
}

$pick = static function (string $key) use (&$errors): string {
    $v = clean($_POST[$key] ?? '', 30);
    if (!in_array($v, ALLOWED[$key], true)) {
        $errors[$key] = 'Valoare invalidă.';
        return '';
    }
    return $v;
};
$industry = $pick('industrie');
$budget   = $pick('buget');
$timeline = $pick('termen');

$name = oneLine(clean($_POST['nume'] ?? '', 100));
if (u_len($name) < 2) {
    $errors['nume'] = 'Completează numele.';
}

$email = oneLine(clean($_POST['email'] ?? '', 150));
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    $errors['email'] = 'Adresa de email nu este validă.';
}

$phone = oneLine(clean($_POST['telefon'] ?? '', 30));
if ($phone !== '' && !preg_match('/^[0-9 +().-]{6,30}$/', $phone)) {
    $errors['telefon'] = 'Numărul de telefon nu este valid.';
}

$company = oneLine(clean($_POST['companie'] ?? '', 150));
$message = clean($_POST['mesaj'] ?? '', 3000);

if (($_POST['acord'] ?? '') !== 'da') {
    $errors['acord'] = 'Este necesar acordul pentru prelucrarea datelor.';
}

if ($errors !== []) {
    respond(422, ['ok' => false, 'message' => $T['check'], 'errors' => $errors]);
}

// 5b. Filtru anti-spam. Cererile suspecte NU se aruncă: se salvează în panou cu statusul „Spam”
// (fără email), ca să le poți recupera dacă filtrul a greșit. Se șterg singure după 30 de zile.
$spam = [];
$jsOk = $ts > 0 && ($_POST['form_chk'] ?? '') === base_convert((string) (($ts * 7) % 1000003), 10, 36);
if (!$jsOk) {
    $spam[] = 'trimis fără browser (robot)';
} elseif ($elapsed > 86400000) {
    $spam[] = 'formular deschis de peste 24 de ore';
}
$all = $name . ' ' . $company . ' ' . $message;
$urls = preg_match_all('~(https?://|www\.)~i', $all);
if ($urls > 2) {
    $spam[] = $urls . ' linkuri în mesaj';
}
if (preg_match('~(https?://|www\.|\.(com|net|ru|xyz|top|info)\b)~i', $name)) {
    $spam[] = 'link în nume';
}
if (preg_match('/[\p{Cyrillic}\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}\p{Arabic}\p{Thai}]/u', $all)) {
    $spam[] = 'alfabet străin';
}
if (preg_match('/\b(backlinks?|guest post|seo (services|agency|expert)|rank(ing)? (your|on) google|first page of google|crypto|bitcoin|forex|casino|viagra|cialis|porn|escort|betting|web ?design(er)? (from|in) india|virtual assistant)\b/iu', $all)) {
    $spam[] = 'cuvinte tipice de spam';
}
if (preg_match('/[A-Z]{3,}[a-z]+[A-Z]{3,}/', $name) && !str_contains($name, ' ')) {
    $spam[] = 'nume generat aleatoriu';
}
$domain = strtolower((string) substr(strrchr($email, '@') ?: '', 1));
if ($domain !== '' && function_exists('checkdnsrr') && !checkdnsrr($domain, 'MX') && !checkdnsrr($domain, 'A')) {
    $spam[] = 'domeniul emailului nu există';
}
$isSpam = $spam !== [];

// 6. Compunere și trimitere email
$body = implode("\n", [
    'Cerere nouă din configuratorul webidentity.ro',
    str_repeat('-', 48),
    'Nume:       ' . $name,
    'Email:      ' . $email,
    'Telefon:    ' . ($phone ?: '—'),
    'Companie:   ' . ($company ?: '—'),
    'Servicii:   ' . implode(', ', $services),
    'Industrie:  ' . $industry,
    'Buget:      ' . $budget,
    'Termen:     ' . $timeline,
    'Limba:      ' . strtoupper($lang),
    str_repeat('-', 48),
    'Mesaj:',
    $message ?: '—',
    str_repeat('-', 48),
    'Trimis: ' . wi_now(),
    'Toate cererile: https://webidentity.ro/admin/',
]);

$subject = '=?UTF-8?B?' . base64_encode('Cerere proiect: ' . $name . ' (' . implode(', ', $services) . ')') . '?=';
$headers = implode("\r\n", [
    'From: WebIdentity.ro <' . MAIL_FROM . '>',
    'Reply-To: ' . $email,
    'MIME-Version: 1.0',
    'Content-Type: text/plain; charset=UTF-8',
    'Content-Transfer-Encoding: 8bit',
    'X-Mailer: WebIdentity-Configurator',
]);

$sent = $isSpam ? false : @mail(MAIL_TO, $subject, $body, $headers, '-f' . MAIL_FROM);

// 7. Salvare în baza de date: cererea nu se pierde nici dacă emailul nu pleacă
$saved = false;
try {
    $page = (string) parse_url((string) ($_SERVER['HTTP_REFERER'] ?? ''), PHP_URL_PATH);
    $db = wi_db();
    $db->prepare('INSERT INTO leads (created_at, name, email, phone, company, services, industry, budget, timeline, message, page, emailed, status, note)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([wi_now(), $name, $email, $phone, $company, implode(', ', $services), $industry, $budget, $timeline, $message, substr($page, 0, 150), $sent ? 1 : 0,
            $isSpam ? 'spam' : 'nou', $isSpam ? 'Filtrat automat: ' . implode('; ', $spam) . '.' : '']);
    $db->prepare("DELETE FROM leads WHERE status = 'spam' AND created_at < ?")->execute([date('Y-m-d H:i:s', time() - 30 * 86400)]);
    $saved = true;
} catch (Throwable) {
    // dacă baza de date nu e disponibilă, rămâne emailul
}

$hits[] = $now;
@file_put_contents($rateFile, json_encode(array_values($hits)), LOCK_EX);
$sessionHits[] = $now;
$_SESSION['hits'] = array_values($sessionHits);

if ($isSpam) {
    respond(200, $success); // robotul primește „succes” și nu află că a fost filtrat
}
if (!$sent && !$saved) {
    respond(500, ['ok' => false, 'message' => $T['fail'] . MAIL_TO . '.']);
}

respond(200, $success);
