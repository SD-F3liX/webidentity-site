#!/usr/local/bin/php -q
<?php
/**
 * WebIdentity.ro — citește răspunsul „Da publica” la emailul de aprobare a unui articol.
 *
 * Nu se deschide din browser (folderul _lib e blocat). Îl pornește serverul de email:
 * cPanel → Forwarders → Add Forwarder → adresa de răspuns (ex. aprobare@webidentity.ro)
 *        → Advanced Options → Pipe to a Program → public_html/api/_lib/aprobare-email.php
 *
 * Primește două feluri de răspunsuri, doar de la „blog_aprobator” și doar cu cheia [#...] în subiect:
 *  - la emailul cu 5 propuneri de subiect: primul rând = numărul ales (1-5) sau „altele”;
 *  - la emailul de aprobare a articolului: primul rând = „Da publica”;
 *  - la emailul unei postări de Facebook: „Da posteaza”, „Nu” sau indicații de modificare (vezi facebook.php).
 * Fără cheie în subiect, poate fi o comandă: „Articol nou: ...” sau „Postare Facebook: ...”.
 * Scriptul nu scrie nimic pe ecran și iese mereu cu 0, ca serverul să nu trimită mesaje de eroare înapoi.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/facebook.php';

ob_start();
try {
    $raw = (string) stream_get_contents(STDIN, 2_000_000);
    blog_handle_reply($raw);
} catch (Throwable $e) {
    @error_log('aprobare-email: ' . $e->getMessage());
}
ob_end_clean();
exit(0);

// ---------------------------------------------------------------------------

function blog_handle_reply(string $raw): void
{
    [$headers, $body] = mail_split($raw);
    $from = mail_address(mail_header($headers, 'from'));
    $subject = mail_decode_header(mail_header($headers, 'subject'));
    $aprobator = strtolower(blog_cfg('blog_aprobator'));
    if ($aprobator === '' || $from !== $aprobator) {
        return; // altcineva: ignorăm în liniște
    }
    // Dacă serverul a verificat semnătura emailului și ea a picat, nu avem încredere în expeditor.
    $authRes = strtolower(implode(' ', mail_header_all($headers, 'authentication-results')));
    if (preg_match('/\b(dkim|dmarc|spf)=(fail|permerror)\b/', $authRes)) {
        @error_log('aprobare-email: mesaj respins, verificarea expeditorului a eșuat');
        return;
    }
    if (!preg_match('/\[#([a-z0-9]{24,64})\]/', $subject, $m)) {
        blog_handle_command($subject, mail_text($headers, $body)); // poate fi o comandă „Articol nou”
        return;
    }
    $cheie = $m[1];

    // Răspuns la emailul unei postări de Facebook?
    $fb = fb_get($cheie);
    if ($fb) {
        $text = mail_text($headers, $body);
        fb_handle_reply($fb, first_reply_line($text), reply_text($text));
        return;
    }

    // Răspuns la emailul cu cele 5 propuneri de subiect?
    $q = blog_db()->prepare('SELECT cheie, propuneri, status FROM blog_propuneri WHERE cheie = ?');
    $q->execute([$cheie]);
    $prop = $q->fetch();
    if ($prop) {
        blog_handle_choice($prop, first_reply_line(mail_text($headers, $body)));
        return;
    }

    // Răspuns la emailul de aprobare a unui articol gata scris?
    $q = blog_db()->prepare('SELECT slug, titlu, status FROM blog_aprobari WHERE cheie = ?');
    $q->execute([$cheie]);
    $row = $q->fetch();
    if (!$row) {
        return;
    }
    if ($row['status'] !== 'asteapta') {
        if ($row['status'] === 'aprobat' || $row['status'] === 'publicat') {
            blog_mail('Deja aprobat: ' . $row['titlu'], "Articolul a fost deja aprobat. Nu e nevoie de alt răspuns.\n\n— WebIdentity Blog (mesaj automat)");
        }
        return;
    }

    $first = first_reply_line(mail_text($headers, $body));
    if (!preg_match('/^da\s+publica\b/', $first)) {
        blog_mail('Nepublicat: ' . $row['titlu'] . ' [#' . $cheie . ']', implode("\n", [
            'Am primit răspunsul tău, dar nu am publicat articolul, pentru că primul rând nu este „Da publica”.',
            '',
            'Articolul rămâne privat: ' . blog_preview_url($cheie, $row['slug']),
            '',
            'Ca să-l publici, răspunde la acest email cu: Da publica',
            '',
            '— WebIdentity Blog (mesaj automat)',
        ]));
        return;
    }

    [$ok, $err] = blog_dispatch($row['slug']);
    if ($ok) {
        blog_set_status($cheie, 'aprobat', 'Aprobat pe email la ' . wi_now());
        blog_mail('Aprobat: ' . $row['titlu'], implode("\n", [
            'Am primit „Da publica”. Articolul se publică acum, în toate cele 5 limbi.',
            'Durează câteva minute. Primești un email când e public.',
            '',
            '— WebIdentity Blog (mesaj automat)',
        ]));
    } else {
        blog_set_status($cheie, 'asteapta', 'Aprobat, dar GitHub nu a pornit publicarea: ' . $err);
        blog_mail('EROARE la publicare: ' . $row['titlu'] . ' [#' . $cheie . ']', implode("\n", [
            'Am primit „Da publica”, dar nu am reușit să pornesc publicarea.',
            'Motiv: ' . $err,
            '',
            'Poți încerca din nou răspunzând tot cu „Da publica”, sau spune-i lui Claude să verifice.',
            '',
            '— WebIdentity Blog (mesaj automat)',
        ]));
    }
}

/**
 * Comandă nouă de la Felix: subiectul emailului începe cu „Articol” (ex. „Articol nou: CRM pentru clinici dentare”).
 * Subiectul articolului = textul de după „Articol nou:” sau, dacă lipsește, primul rând din email (poate fi gol:
 * atunci Cercetătorul alege liber). Laptopul preia comanda și pornește agenții.
 */
function blog_handle_command(string $subject, string $text): void
{
    $s = trim(preg_replace('/^\s*((re|fw|fwd|tr)\s*:\s*)+/iu', '', $subject));
    $tip = 'articol';
    if (preg_match('/^(postare|postari|postări)(\s+(pe\s+)?(facebook|fb))?\b\s*[:\-–—]?\s*(.*)$/iu', $s, $mf)) {
        $tip = 'facebook';
        $m = [4 => $mf[5]];
    } elseif (!preg_match('/^articol(e)?(\s+(nou|noua|nouă))?\b\s*[:\-–—]?\s*(.*)$/iu', $s, $m)) {
        return;
    }
    $topic = trim($m[4]);
    if ($topic === '') {
        foreach (preg_split('/\R/u', $text) as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '--')) {
                continue;
            }
            $topic = $line;
            break;
        }
    }
    $topic = mb_substr(trim(preg_replace('/\s+/u', ' ', strip_tags($topic))), 0, 300);
    $db = blog_db();
    $q = $db->prepare("SELECT COUNT(*) FROM blog_comenzi WHERE status = 'noua' AND tip = ?");
    $q->execute([$tip]);
    if ((int) $q->fetchColumn() >= 5) {
        return; // protecție: prea multe comenzi neluate încă
    }
    $db->prepare('INSERT INTO blog_comenzi (subiect, status, tip, created_at, updated_at) VALUES (?, ?, ?, ?, ?)')
        ->execute([$topic, 'noua', $tip, wi_now(), wi_now()]);
    if ($tip === 'facebook') {
        fb_mail('Comandă primită: postare Facebook', implode("\n", [
            'Am primit comanda ta pentru o postare de Facebook.',
            '',
            'Despre: ' . ($topic !== '' ? $topic : '(liber — agentul alege)'),
            '',
            'Laptopul o preia în cel mult 15 minute (dacă e pornit). Primești emailul cu textul și imaginea;',
            'după „Da posteaza” apare imediat pe pagină.',
            '',
            '— WebIdentity Facebook (mesaj automat)',
        ]));
        return;
    }
    blog_mail('Comandă primită: articol nou', implode("\n", [
        'Am primit comanda ta pentru un articol nou.',
        '',
        'Subiect: ' . ($topic !== '' ? $topic : '(liber — Cercetătorul alege)'),
        '',
        'Laptopul o preia în cel mult 15 minute (dacă e pornit și ești conectat în Windows).',
        'Primești un email când agenții încep, apoi cele 5 propuneri de titlu din care alegi.',
        '',
        '— WebIdentity Blog (mesaj automat)',
    ]));
}

/** Alegerea subiectului: primul rând conține numărul propunerii (1-5) sau „altele” pentru 5 propuneri noi. */
function blog_handle_choice(array $prop, string $first): void
{
    $cheie = $prop['cheie'];
    $list = json_decode($prop['propuneri'], true) ?: [];
    if ($prop['status'] !== 'asteapta') {
        blog_mail('Deja ales [#' . $cheie . ']', "Pentru aceste propuneri ai răspuns deja. Nu e nevoie de alt răspuns.\n\n— WebIdentity Blog (mesaj automat)");
        return;
    }
    if (preg_match('/^(altele|alte|niciuna|nici una|nimic)\b/', $first)) {
        blog_db()->prepare("UPDATE blog_propuneri SET status = 'altele', updated_at = ? WHERE cheie = ?")->execute([wi_now(), $cheie]);
        blog_mail('Propuneri respinse [#' . $cheie . ']', "Am înțeles: niciuna dintre cele 5. Cercetătorul pregătește alte 5 propuneri.\n\n— WebIdentity Blog (mesaj automat)");
        return;
    }
    $n = preg_match('/\b([1-9])\b/', $first, $mm) ? (int) $mm[1] : 0;
    if ($n < 1 || $n > count($list)) {
        blog_mail('Nu am înțeles alegerea [#' . $cheie . ']', implode("\n", [
            'Primul rând din răspunsul tău nu conține un număr între 1 și ' . count($list) . '.',
            '',
            'Răspunde la acest email doar cu numărul subiectului ales (ex.: 2),',
            'sau cu „altele” dacă vrei 5 propuneri noi.',
            '',
            '— WebIdentity Blog (mesaj automat)',
        ]));
        return;
    }
    blog_db()->prepare("UPDATE blog_propuneri SET status = 'ales', alegere = ?, updated_at = ? WHERE cheie = ?")->execute([$n, wi_now(), $cheie]);
    blog_mail('Ales: ' . ($list[$n - 1]['titlu'] ?? ('subiectul ' . $n)), implode("\n", [
        'Ai ales subiectul ' . $n . ':',
        '',
        '  ' . ($list[$n - 1]['titlu'] ?? ''),
        '',
        'Content Writer începe articolul. Când e gata și tradus, primești emailul „Aprobare articol”.',
        '',
        '— WebIdentity Blog (mesaj automat)',
    ]));
}

/** Împarte mesajul în antete (listă de [nume, valoare]) și corp. */
function mail_split(string $raw): array
{
    $raw = str_replace("\r\n", "\n", $raw);
    $pos = strpos($raw, "\n\n");
    $head = $pos === false ? $raw : substr($raw, 0, $pos);
    $body = $pos === false ? '' : substr($raw, $pos + 2);
    $head = preg_replace("/\n[ \t]+/", ' ', $head); // antete pe mai multe rânduri
    $headers = [];
    foreach (explode("\n", $head) as $line) {
        if (preg_match('/^([A-Za-z0-9-]+):\s*(.*)$/', $line, $m)) {
            $headers[] = [strtolower($m[1]), $m[2]];
        }
    }
    return [$headers, $body];
}

function mail_header(array $headers, string $name): string
{
    foreach ($headers as [$n, $v]) {
        if ($n === $name) {
            return $v;
        }
    }
    return '';
}

function mail_header_all(array $headers, string $name): array
{
    return array_values(array_map(fn ($h) => $h[1], array_filter($headers, fn ($h) => $h[0] === $name)));
}

function mail_decode_header(string $v): string
{
    $d = function_exists('iconv_mime_decode') ? @iconv_mime_decode($v, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8') : false;
    return $d !== false ? $d : mb_decode_mimeheader($v);
}

function mail_address(string $from): string
{
    if (preg_match('/<([^<>\s]+@[^<>\s]+)>/', $from, $m)) {
        return strtolower($m[1]);
    }
    return preg_match('/([^\s<>"]+@[^\s<>"]+)/', $from, $m) ? strtolower($m[1]) : '';
}

/** Textul simplu al mesajului (alege partea text/plain dintr-un mesaj MIME). */
function mail_text(array $headers, string $body, int $depth = 0): string
{
    $ctype = mail_header($headers, 'content-type');
    if ($depth < 5 && preg_match('#^multipart/#i', $ctype) && preg_match('/boundary="?([^";]+)"?/i', $ctype, $m)) {
        $parts = explode('--' . $m[1], $body);
        $html = '';
        foreach (array_slice($parts, 1) as $part) {
            if (str_starts_with($part, '--')) {
                break;
            }
            [$ph, $pb] = mail_split(ltrim($part, "\n"));
            $pt = mail_header($ph, 'content-type');
            if ($pt === '' || preg_match('#^text/plain#i', $pt) || preg_match('#^multipart/#i', $pt)) {
                $t = mail_text($ph, $pb, $depth + 1);
                if (trim($t) !== '') {
                    return $t;
                }
            } elseif (preg_match('#^text/html#i', $pt) && $html === '') {
                $html = mail_text($ph, $pb, $depth + 1);
            }
        }
        return trim(html_entity_decode(strip_tags(preg_replace('#<(br|/p|/div)[^>]*>#i', "\n", $html)), ENT_QUOTES, 'UTF-8'));
    }
    $enc = strtolower(mail_header($headers, 'content-transfer-encoding'));
    if ($enc === 'base64') {
        $body = (string) base64_decode(preg_replace('/\s+/', '', $body));
    } elseif ($enc === 'quoted-printable') {
        $body = quoted_printable_decode($body);
    }
    if (preg_match('/charset="?([A-Za-z0-9_-]+)"?/i', $ctype, $m) && strtolower($m[1]) !== 'utf-8') {
        $conv = @mb_convert_encoding($body, 'UTF-8', $m[1]);
        $body = is_string($conv) ? $conv : $body;
    }
    return $body;
}

/** Primul rând scris de om (înainte de textul citat), fără diacritice și semne, cu litere mici. */
function first_reply_line(string $text): string
{
    foreach (preg_split('/\R/u', $text) as $line) {
        $line = trim($line);
        if ($line === '') {
            continue;
        }
        if (str_starts_with($line, '>') || preg_match('/\b(wrote|a scris|scrie|schrieb|escribió|a écrit)\b.*:$/iu', $line)) {
            return '';
        }
        $l = mb_strtolower($line, 'UTF-8');
        $l = strtr($l, ['ă' => 'a', 'â' => 'a', 'î' => 'i', 'ș' => 's', 'ş' => 's', 'ț' => 't', 'ţ' => 't']);
        return trim(preg_replace('/[^a-z0-9]+/', ' ', $l));
    }
    return '';
}

/** Tot ce a scris omul deasupra textului citat (pentru indicațiile de modificare). */
function reply_text(string $text): string
{
    $out = [];
    foreach (preg_split('/\R/u', $text) as $line) {
        $t = trim($line);
        if (str_starts_with($t, '>') || preg_match('/\b(wrote|a scris|scrie|schrieb|escribió|a écrit)\b.*:$/iu', $t)
            || preg_match('/^-{2,}\s*(original|mesaj|forwarded)/iu', $t) || $t === '--') {
            break;
        }
        $out[] = rtrim($line);
    }
    return trim(implode("\n", $out));
}
