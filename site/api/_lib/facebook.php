<?php
/**
 * WebIdentity.ro — postările de Facebook aprobate pe email (funcții comune).
 *
 * Drumul unei postări:
 *  1. Pe laptop, agentul „Social Media” pregătește textul și imaginea și le trimite la /api/facebook-api.php (actiune=propunere).
 *  2. Serverul păstrează imaginea în afara site-ului (webidentity-data/facebook/) și îi trimite lui Felix un email cu imaginea și textul.
 *  3. Felix răspunde la email (ajunge la _lib/aprobare-email.php):
 *       „Da posteaza”          → postarea se programează pe pagina de Facebook la data și ora din email
 *                                (sau se publică imediat, dacă ora a trecut);
 *       „Nu”                    → postarea se anulează;
 *       orice alt text         → e luat ca indicație de modificare; laptopul pune agentul să refacă postarea.
 *  4. Laptopul citește starea (actiune=stare) și mută postarea în 3-continut/facebook/2-postate/.
 *
 * Setări în /home/UTILIZATOR/webidentity-config.php (în afara site-ului, nu intră în Git):
 *   'facebook_page_id'      => ID-ul paginii de Facebook (cifre)
 *   'facebook_page_token'   => cheia de acces a paginii (Page access token, fără expirare), cu dreptul pages_manage_posts
 *   'facebook_api_versiune' => opțional, ex. 'v24.0'; gol = versiunea implicită a aplicației Meta
 *   'instagram_user_id'     => opțional; gol = se află singur contul de Instagram legat de pagină
 * Instagram: vezi secțiunea „Instagram” mai jos (aceeași aprobare, publicare la ora postării).
 */
declare(strict_types=1);
require_once __DIR__ . '/blog.php';

const FB_DIR = WI_DATA_DIR . '/facebook';
const FB_TZ = 'Europe/Bucharest';
const FB_MAX_IMG = 8_000_000;

function fb_db(): PDO
{
    $pdo = blog_db();
    $pdo->exec(<<<SQL
        CREATE TABLE IF NOT EXISTS fb_postari (
            cheie TEXT PRIMARY KEY,
            data TEXT NOT NULL,
            ora TEXT NOT NULL,
            titlu TEXT NOT NULL,
            text TEXT NOT NULL,
            imagine TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT 'asteapta',
            nota TEXT NOT NULL DEFAULT '',
            fb_id TEXT NOT NULL DEFAULT '',
            link TEXT NOT NULL DEFAULT '',
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        );
    SQL);
    static $migrat = false;
    if (!$migrat) {
        // Instagram (adăugat 28.12.2026): starea publicării pe Instagram, separat de Facebook
        $cols = array_column($pdo->query('PRAGMA table_info(fb_postari)')->fetchAll(), 'name');
        foreach (['ig_status', 'ig_id', 'ig_link', 'ig_nota'] as $c) {
            if (!in_array($c, $cols, true)) {
                $pdo->exec("ALTER TABLE fb_postari ADD COLUMN $c TEXT NOT NULL DEFAULT ''");
            }
        }
        $migrat = true;
    }
    return $pdo;
}

function fb_configurat(): bool
{
    return preg_match('/^\d{5,25}$/', blog_cfg('facebook_page_id')) === 1 && strlen(blog_cfg('facebook_page_token')) > 50;
}

function fb_set(string $cheie, array $campuri): void
{
    $campuri['updated_at'] = wi_now();
    $set = implode(', ', array_map(fn ($k) => $k . ' = ?', array_keys($campuri)));
    fb_db()->prepare("UPDATE fb_postari SET $set WHERE cheie = ?")->execute([...array_values($campuri), $cheie]);
}

function fb_get(string $cheie): ?array
{
    $q = fb_db()->prepare('SELECT * FROM fb_postari WHERE cheie = ?');
    $q->execute([$cheie]);
    $r = $q->fetch();
    return $r ?: null;
}

/** Momentul programat (data + ora, ora României) ca timestamp. */
function fb_moment(array $p): int
{
    $d = DateTime::createFromFormat('Y-m-d H:i', $p['data'] . ' ' . $p['ora'], new DateTimeZone(FB_TZ));
    return $d ? $d->getTimestamp() : time();
}

function fb_cand(array $p): string
{
    $zile = ['duminică', 'luni', 'marți', 'miercuri', 'joi', 'vineri', 'sâmbătă'];
    $luni = ['', 'ianuarie', 'februarie', 'martie', 'aprilie', 'mai', 'iunie', 'iulie', 'august', 'septembrie', 'octombrie', 'noiembrie', 'decembrie'];
    $d = (new DateTime('@' . fb_moment($p)))->setTimezone(new DateTimeZone(FB_TZ));
    return $zile[(int) $d->format('w')] . ', ' . (int) $d->format('j') . ' ' . $luni[(int) $d->format('n')] . ', ora ' . $d->format('H:i');
}

/** Cerere către Graph API (Facebook). Întoarce [cod HTTP, răspuns decodat]. */
function fb_graph(string $metoda, string $cale, array $campuri = []): array
{
    $ver = blog_cfg('facebook_api_versiune');
    $baza = blog_cfg('facebook_api_baza') ?: 'https://graph.facebook.com/'; // altă adresă doar pentru teste locale
    $url = rtrim($baza, '/') . '/' . (preg_match('/^v\d+\.\d+$/', $ver) ? $ver . '/' : '') . ltrim($cale, '/');
    $campuri['access_token'] = blog_cfg('facebook_page_token');
    $ch = curl_init();
    if ($metoda === 'GET') {
        curl_setopt($ch, CURLOPT_URL, $url . '?' . http_build_query($campuri));
    } else {
        curl_setopt_array($ch, [CURLOPT_URL => $url, CURLOPT_POST => true, CURLOPT_POSTFIELDS => $campuri]);
    }
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 90, CURLOPT_USERAGENT => 'webidentity-facebook']);
    $resp = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    $data = json_decode($resp, true);
    if (!is_array($data)) {
        $data = ['error' => ['message' => $err !== '' ? $err : 'răspuns neașteptat de la Facebook']];
    }
    return [$code, $data];
}

/** Începutul textului, fără spații și semne, ca să recunoaștem pe pagină postările trimise de agent. */
function fb_amprenta(string $text): string
{
    return mb_substr((string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($text)), 0, 80);
}

function fb_eroare(array $data): string
{
    $e = $data['error'] ?? [];
    $msg = (string) ($e['message'] ?? 'eroare necunoscută');
    if (($e['code'] ?? 0) == 190) {
        $msg .= ' (cheia de acces a paginii nu mai e validă: trebuie una nouă în webidentity-config.php)';
    }
    return mb_substr($msg, 0, 400);
}

/**
 * Pune postarea pe Facebook. Dacă momentul ales e la peste 15 minute, o programează (Facebook o publică singur);
 * altfel o publică imediat. Întoarce [ok, 'programata'|'postata', mesaj de eroare].
 */
function fb_publica(array $p, bool $acum = false): array
{
    if (!fb_configurat()) {
        return [false, '', 'Facebook nu e conectat încă (lipsește facebook_page_id sau facebook_page_token în webidentity-config.php).'];
    }
    $file = FB_DIR . '/' . $p['imagine'];
    if (!is_file($file)) {
        return [false, '', 'Imaginea postării nu mai există pe server.'];
    }
    $campuri = ['message' => $p['text'], 'source' => new CURLFile($file, 'image/png', 'imagine.png')];
    $cand = fb_moment($p);
    $programeaza = !$acum && $cand > time() + 15 * 60;
    if ($programeaza) {
        $campuri['published'] = 'false';
        $campuri['scheduled_publish_time'] = (string) $cand;
    }
    [$code, $data] = fb_graph('POST', blog_cfg('facebook_page_id') . '/photos', $campuri);
    if ($programeaza && ($code !== 200 || empty($data['id'])) && (int) ($data['error']['code'] ?? 0) !== 190) {
        // Facebook nu a acceptat programarea: o publicăm acum, ca aprobarea lui Felix să nu se piardă
        @error_log('facebook: programarea a eșuat (' . fb_eroare($data) . '), public imediat');
        return fb_publica($p, true);
    }
    if ($code !== 200 || empty($data['id'])) {
        return [false, '', fb_eroare($data)];
    }
    fb_set($p['cheie'], [
        'status' => $programeaza ? 'programata' : 'postata',
        'fb_id' => (string) $data['id'],
        'link' => 'https://www.facebook.com/photo/?fbid=' . rawurlencode((string) $data['id']),
        'nota' => '',
    ]);
    return [true, $programeaza ? 'programata' : 'postata', ''];
}

// ───────────────────────── Instagram ─────────────────────────
// Aceeași postare, după același „Da posteaza”, pe contul de Instagram legat de pagina de Facebook.
// Instagram nu permite programarea prin API: postarea se publică atunci când îi vine ora
// (la aprobare, dacă ora a trecut, sau la verificarea de pe laptop, din 15 în 15 minute).
// Cheia paginii are nevoie în plus de drepturile instagram_basic și instagram_content_publish.

const IG_CACHE = FB_DIR . '/instagram.json';

/** ID-ul contului de Instagram legat de pagină, sau '' (nelegat / fără drepturi). Ținut minte o oră. */
function ig_cont(bool $proaspat = false): string
{
    if (!fb_configurat()) {
        return '';
    }
    $manual = blog_cfg('instagram_user_id');
    if (preg_match('/^\d{5,25}$/', $manual)) {
        return $manual;
    }
    if (!$proaspat && is_file(IG_CACHE)) {
        $c = json_decode((string) file_get_contents(IG_CACHE), true);
        if (is_array($c) && ($c['t'] ?? 0) > time() - 3600) {
            return (string) ($c['id'] ?? '');
        }
    }
    [$code, $data] = fb_graph('GET', blog_cfg('facebook_page_id'), ['fields' => 'instagram_business_account']);
    $id = $code === 200 ? (string) ($data['instagram_business_account']['id'] ?? '') : '';
    if (is_dir(FB_DIR) || @mkdir(FB_DIR, 0700, true)) {
        @file_put_contents(IG_CACHE, json_encode(['t' => time(), 'id' => $id, 'eroare' => $code === 200 ? '' : fb_eroare($data)]));
    }
    return $id;
}

/** Textul pentru Instagram: linkurile nu se pot apăsa acolo, așa că rămâne doar numele site-ului. */
function ig_text(string $text): string
{
    $r = (string) preg_replace_callback('~https?://(?:www\.)?([a-z0-9.-]+\.[a-z]{2,})(?:/[^\s]*)?~i', function ($m) {
        $host = strtolower($m[1]);
        return $host === 'webidentity.ro' ? 'webidentity.ro (link în bio)' : $host;
    }, $text);
    return mb_substr(trim($r), 0, 2200);
}

function ig_semn(string $cheie): string
{
    return substr(hash_hmac('sha256', 'ig|' . $cheie, blog_cfg('blog_secret')), 0, 32);
}

/** Adresa publică a imaginii (Instagram o descarcă singur de acolo). */
function ig_url_imagine(string $cheie): string
{
    return BLOG_SITE . '/api/fb-imagine.php?c=' . $cheie . '&s=' . ig_semn($cheie);
}

/** Imaginea ca JPEG (Instagram nu primește PNG). Întoarce calea sau ''. */
function ig_jpeg(array $p): string
{
    $jpg = FB_DIR . '/' . $p['cheie'] . '.jpg';
    if (is_file($jpg)) {
        return $jpg;
    }
    $png = FB_DIR . '/' . $p['imagine'];
    if (!is_file($png) || !function_exists('imagecreatefrompng')) {
        return '';
    }
    $im = @imagecreatefrompng($png);
    if (!$im) {
        return '';
    }
    $w = imagesx($im);
    $h = imagesy($im);
    $bg = imagecreatetruecolor($w, $h);
    imagefill($bg, 0, 0, imagecolorallocate($bg, 255, 255, 255));
    imagecopy($bg, $im, 0, 0, 0, 0, $w, $h);
    $ok = imagejpeg($bg, $jpg, 92);
    unset($im, $bg);
    return $ok ? $jpg : '';
}

/** Publică acum pe Instagram. Întoarce [ok, mesaj de eroare]. */
function ig_publica_acum(array $p): array
{
    $ig = ig_cont();
    if ($ig === '') {
        return [false, 'contul de Instagram nu e legat de pagina de Facebook sau cheia paginii nu are drepturile de Instagram'];
    }
    if (ig_jpeg($p) === '') {
        return [false, 'nu am putut pregăti imaginea JPEG pe server (lipsește extensia PHP GD)'];
    }
    [$c1, $d1] = fb_graph('POST', $ig . '/media', ['image_url' => ig_url_imagine($p['cheie']), 'caption' => ig_text($p['text'])]);
    if ($c1 !== 200 || empty($d1['id'])) {
        return [false, fb_eroare($d1)];
    }
    for ($i = 0; $i < 10; $i++) {
        [, $d] = fb_graph('GET', (string) $d1['id'], ['fields' => 'status_code']);
        $st = (string) ($d['status_code'] ?? '');
        if ($st === 'FINISHED') {
            break;
        }
        if ($st === 'ERROR' || $st === 'EXPIRED') {
            return [false, 'Instagram nu a acceptat imaginea (' . $st . ')'];
        }
        sleep(3);
    }
    [$c2, $d2] = fb_graph('POST', $ig . '/media_publish', ['creation_id' => (string) $d1['id']]);
    if ($c2 !== 200 || empty($d2['id'])) {
        return [false, fb_eroare($d2)];
    }
    [, $d3] = fb_graph('GET', (string) $d2['id'], ['fields' => 'permalink']);
    fb_set($p['cheie'], ['ig_status' => 'postata', 'ig_id' => (string) $d2['id'], 'ig_link' => (string) ($d3['permalink'] ?? ''), 'ig_nota' => '']);
    return [true, ''];
}

/**
 * Postările aprobate al căror moment a venit: le publică pe Instagram.
 * Chemată la aprobare și de laptop (actiune=instagram). Întoarce ce s-a întâmplat, pentru jurnal.
 */
function ig_scadente(): array
{
    $rez = [];
    if (!fb_configurat()) {
        return $rez;
    }
    foreach (fb_db()->query("SELECT * FROM fb_postari WHERE ig_status = 'asteapta'")->fetchAll() as $p) {
        if (fb_moment($p) <= time() + 60 && ($r = ig_ruleaza($p, true))) {
            $rez[] = $r;
        }
    }
    return $rez;
}

/**
 * Publică pe Instagram o postare cu ig_status „asteapta”. $verificaVechime: la publicarea întârziată (laptop oprit),
 * nu mai publică dacă ora postării a trecut de peste 2 zile. Întoarce rezultatul sau null (preluată deja de altcineva).
 */
function ig_ruleaza(array $p, bool $verificaVechime): ?array
{
    // „preiau” postarea, ca două verificări care se suprapun să n-o publice de două ori
    $q = fb_db()->prepare("UPDATE fb_postari SET ig_status = 'in-lucru', updated_at = ? WHERE cheie = ? AND ig_status = 'asteapta'");
    $q->execute([wi_now(), $p['cheie']]);
    if ($q->rowCount() !== 1) {
        return null;
    }
    $semn = "\n\n— WebIdentity Facebook (mesaj automat)";
    if ($verificaVechime && fb_moment($p) < time() - 2 * 86400) {
        fb_set($p['cheie'], ['ig_status' => 'sarita', 'ig_nota' => 'ora postării a trecut de peste 2 zile']);
        fb_mail('Instagram: nu am mai postat „' . $p['titlu'] . '”', 'Postarea trebuia să apară pe Instagram pe ' . fb_cand($p)
            . ', dar laptopul nu a fost pornit atunci. Nu am mai publicat-o, ca să nu apară cu zile întârziere.'
            . "\nDacă o vrei totuși pe Instagram, o poți pune din Meta Business Suite." . $semn);
        return ['titlu' => $p['titlu'], 'ok' => false, 'eroare' => 'sărită (prea veche)'];
    }
    [$ok, $err] = ig_publica_acum($p);
    if ($ok) {
        $p = fb_get($p['cheie']) ?? $p;
        return ['titlu' => $p['titlu'], 'ok' => true, 'link' => $p['ig_link']];
    }
    fb_set($p['cheie'], ['ig_status' => 'eroare', 'ig_nota' => $err]);
    fb_mail('EROARE Instagram: ' . $p['titlu'], "Postarea e pe Facebook, dar pe Instagram nu a mers.\nMotiv: " . $err
        . "\n\nSpune-i lui Claude să verifice." . $semn);
    return ['titlu' => $p['titlu'], 'ok' => false, 'eroare' => $err];
}

/** Email cu imaginea în corpul mesajului (HTML + text simplu), către Felix. */
function fb_mail(string $subiect, string $text, ?string $imagine = null): bool
{
    $to = blog_cfg('blog_aprobator');
    if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return false;
    }
    if ($imagine === null || !is_file($imagine)) {
        return blog_mail($subiect, $text);
    }
    $b1 = 'wi-rel-' . bin2hex(random_bytes(8));
    $b2 = 'wi-alt-' . bin2hex(random_bytes(8));
    $html = '<div style="font-family:Arial,sans-serif;font-size:15px;line-height:1.5;color:#1F2337;max-width:640px">'
        . nl2br(htmlspecialchars($text, ENT_QUOTES, 'UTF-8'))
        . '<p><img src="cid:imagine-postare" alt="Imaginea postării" style="max-width:100%;width:480px;border-radius:8px;border:1px solid #ddd"></p></div>';
    $plain = $text . "\n\n(Imaginea postării e atașată la acest email.)";
    $body = "--$b1\r\nContent-Type: multipart/alternative; boundary=\"$b2\"\r\n\r\n"
        . "--$b2\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($plain))
        . "--$b2\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($html))
        . "--$b2--\r\n"
        . "--$b1\r\nContent-Type: image/png; name=\"imagine.png\"\r\nContent-Transfer-Encoding: base64\r\nContent-ID: <imagine-postare>\r\nContent-Disposition: inline; filename=\"imagine.png\"\r\n\r\n"
        . chunk_split(base64_encode((string) file_get_contents($imagine)))
        . "--$b1--\r\n";
    $headers = [
        'From: WebIdentity Facebook <' . BLOG_MAIL_FROM . '>',
        'MIME-Version: 1.0',
        'Content-Type: multipart/related; boundary="' . $b1 . '"; type="multipart/alternative"',
        'X-Mailer: WebIdentity-Facebook',
    ];
    $reply = blog_cfg('blog_adresa_raspuns');
    if ($reply !== '' && filter_var($reply, FILTER_VALIDATE_EMAIL)) {
        $headers[] = 'Reply-To: ' . $reply;
    }
    return @mail($to, '=?UTF-8?B?' . base64_encode($subiect) . '?=', $body, implode("\r\n", $headers), '-f' . BLOG_MAIL_FROM);
}

/**
 * Răspunsul lui Felix la emailul unei postări. $first = primul rând (fără diacritice, litere mici),
 * $scris = tot ce a scris el deasupra textului citat (pentru indicațiile de modificare).
 */
function fb_handle_reply(array $p, string $first, string $scris): void
{
    $cheie = $p['cheie'];
    $semn = "\n\n— WebIdentity Facebook (mesaj automat)";
    if ($p['status'] !== 'asteapta') {
        $ce = [
            'programata' => 'Postarea e deja aprobată și programată pe Facebook.',
            'postata' => 'Postarea e deja publicată pe Facebook: ' . $p['link'],
            'modificare' => 'Ai cerut deja o modificare pentru această postare. Agentul o reface și primești un email nou.',
            'inlocuita' => 'Această variantă a fost înlocuită de una nouă. Răspunde la emailul cel mai recent.',
            'expirata' => 'Această postare a expirat (nu a fost aprobată la timp) și nu se mai publică.',
            'anulata' => 'Ai anulat această postare. Nu se publică.',
        ][$p['status']] ?? 'Postarea nu mai așteaptă aprobare.';
        fb_mail('Postare Facebook: ' . $p['titlu'], $ce . $semn);
        return;
    }
    if (preg_match('/^da\s+(posteaza|posteza|postez|posta|publica|programeaza)\b/', $first) || preg_match('/^(da|ok|okay)$/', $first)) {
        [$ok, $cum, $err] = fb_publica($p);
        $ig = '';
        if ($ok && ig_cont() !== '') {
            fb_set($cheie, ['ig_status' => 'asteapta']);
            if ($cum === 'programata') {
                $ig = "\nPe Instagram apare la aceeași oră (dacă laptopul e pornit atunci).";
            } else {
                ig_ruleaza(fb_get($cheie) ?? $p, false); // pe Facebook a apărut acum, deci și pe Instagram acum
                $pi = fb_get($cheie) ?? [];
                $ig = ($pi['ig_status'] ?? '') === 'postata'
                    ? "\nȘi pe Instagram:\n  " . $pi['ig_link']
                    : "\nPe Instagram nu a mers: " . ($pi['ig_nota'] ?? '') . ' (primești detalii separat).';
            }
        }
        if ($ok && $cum === 'programata') {
            fb_mail('Programat pe Facebook: ' . $p['titlu'], 'Am primit „Da posteaza”. Postarea e programată pe pagina de Facebook pentru ' . fb_cand($p) . '.'
                . "\nO vezi (și o poți muta) în Meta Business Suite → Planificator." . $ig . $semn);
        } elseif ($ok) {
            $p = fb_get($cheie) ?? $p;
            fb_mail('Postat pe Facebook: ' . $p['titlu'], "Am primit „Da posteaza”. Postarea e acum pe pagina de Facebook:\n  " . $p['link'] . $ig . $semn);
        } else {
            fb_set($cheie, ['nota' => 'Aprobată, dar Facebook a refuzat: ' . $err]);
            fb_mail('EROARE la postarea pe Facebook [#' . $cheie . ']', "Am primit „Da posteaza”, dar Facebook nu a primit postarea.\nMotiv: " . $err
                . "\n\nPoți încerca din nou răspunzând tot cu „Da posteaza”, sau spune-i lui Claude să verifice." . $semn);
        }
        return;
    }
    if (preg_match('/^(nu|anuleaza|anuleaz|anulez|refuz|stop|renunt)(\s+(o\s+)?(mai\s+)?(posta|posteaza|postarea|publica|o))?$/', $first)) {
        fb_set($cheie, ['status' => 'anulata']);
        fb_mail('Anulat: ' . $p['titlu'], 'Am înțeles: postarea nu se publică. Următoarea vine la data obișnuită.' . $semn);
        return;
    }
    $scris = trim(mb_substr(trim($scris), 0, 1500));
    if ($scris === '') {
        fb_mail('Nu am înțeles răspunsul [#' . $cheie . ']', "Nu am găsit niciun text în răspunsul tău.\n\nRăspunde cu „Da posteaza” ca s-o public, cu „Nu” ca s-o anulez, sau scrie ce vrei să schimb." . $semn);
        return;
    }
    fb_set($cheie, ['status' => 'modificare', 'nota' => $scris]);
    fb_mail('Modific postarea: ' . $p['titlu'], "Am primit indicațiile tale:\n\n" . $scris
        . "\n\nAgentul reface postarea în cel mult 15–30 de minute (dacă laptopul e pornit) și îți trimite un email nou, pe care îl aprobi la fel." . $semn);
}
