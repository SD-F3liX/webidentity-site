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
        if ($ok && $cum === 'programata') {
            fb_mail('Programat pe Facebook: ' . $p['titlu'], 'Am primit „Da posteaza”. Postarea e programată pe pagina de Facebook pentru ' . fb_cand($p) . '.'
                . "\nO vezi (și o poți muta) în Meta Business Suite → Planificator." . $semn);
        } elseif ($ok) {
            $p = fb_get($cheie) ?? $p;
            fb_mail('Postat pe Facebook: ' . $p['titlu'], "Am primit „Da posteaza”. Postarea e acum pe pagina de Facebook:\n  " . $p['link'] . $semn);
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
