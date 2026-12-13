<?php
/**
 * WebIdentity.ro — postările de Facebook aprobate pe email. Chemat doar de laptop (scripts/facebook.mjs), cu parola comună.
 *   POST {"actiune":"configurat"}                                  → {"configurat":true|false} (Facebook e legat pe server?)
 *   POST {"actiune":"test"}                                        → verifică cheia paginii la Facebook → {"pagina":"nume"}
 *   POST {"actiune":"propunere","cheie":"...","data":"AAAA-LL-ZZ","ora":"HH:MM","titlu":"...","text":"...",
 *         "imagine":"<PNG în base64>","note":"(opțional: ce fac competitorii)","inlocuieste":"(opțional: cheia veche)"}
 *                                                                  → email către Felix cu imaginea și textul
 *   POST {"actiune":"stare","chei":["..."]}                        → starea fiecărei postări (asteapta, modificare, programata, postata ...)
 *   POST {"actiune":"expira","cheie":"..."}                        → postarea neaprobată la timp nu se mai publică
 *   POST {"actiune":"comenzi"} / {"actiune":"comanda-preluata","id":N} → comenzile „Postare Facebook” primite pe email
 * Autorizare: câmpul "secret" din JSON = blog_secret (la fel ca blog-api.php). Detalii în _lib/facebook.php.
 */
declare(strict_types=1);
require __DIR__ . '/_lib/facebook.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

function out(int $code, array $data): never
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    out(405, ['ok' => false]);
}
$in = json_decode((string) file_get_contents('php://input', false, null, 0, 12_000_000), true);
$in = is_array($in) ? $in : [];
$secret = blog_cfg('blog_secret');
$auth = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
$given = (string) ($in['secret'] ?? $_SERVER['HTTP_X_BLOG_SECRET'] ?? (str_starts_with($auth, 'Bearer ') ? substr($auth, 7) : ''));
if (strlen($secret) < 32 || !hash_equals($secret, $given)) {
    usleep(300000);
    out(403, ['ok' => false, 'motiv' => strlen($secret) < 32 ? 'serverul nu are blog_secret' : ($given === '' ? 'parola nu a ajuns la server' : 'parola diferă')]);
}

$actiune = (string) ($in['actiune'] ?? '');
$curat = fn ($v, int $max) => mb_substr(trim(str_replace("\r\n", "\n", strip_tags((string) $v))), 0, $max);

try {
    $db = fb_db();

    if ($actiune === 'configurat') {
        out(200, ['ok' => true, 'configurat' => fb_configurat()]);
    }

    if ($actiune === 'test') {
        if (!fb_configurat()) {
            out(200, ['ok' => false, 'eroare' => 'lipsește facebook_page_id sau facebook_page_token în webidentity-config.php']);
        }
        [$code, $data] = fb_graph('GET', 'me', ['fields' => 'id,name']);
        if ($code !== 200 || empty($data['id'])) {
            out(200, ['ok' => false, 'eroare' => fb_eroare($data)]);
        }
        if ((string) $data['id'] !== blog_cfg('facebook_page_id')) {
            out(200, ['ok' => false, 'eroare' => 'cheia nu este a paginii ' . blog_cfg('facebook_page_id') . ' (este a lui „' . ($data['name'] ?? '?') . '”, id ' . $data['id'] . '). Trebuie cheia PAGINII, nu a contului personal.']);
        }
        out(200, ['ok' => true, 'pagina' => (string) ($data['name'] ?? '')]);
    }

    if ($actiune === 'comenzi' || $actiune === 'comanda-preluata') {
        if ($actiune === 'comenzi') {
            $rows = $db->query("SELECT id, subiect, created_at FROM blog_comenzi WHERE status = 'noua' AND tip = 'facebook' ORDER BY id LIMIT 5")->fetchAll();
            out(200, ['ok' => true, 'comenzi' => array_map(fn ($r) => ['id' => (int) $r['id'], 'subiect' => $r['subiect'], 'primita' => $r['created_at']], $rows)]);
        }
        $q = $db->prepare("UPDATE blog_comenzi SET status = 'preluata', updated_at = ? WHERE id = ? AND status = 'noua' AND tip = 'facebook'");
        $q->execute([wi_now(), (int) ($in['id'] ?? 0)]);
        out(200, ['ok' => true, 'preluata' => $q->rowCount() === 1]);
    }

    if ($actiune === 'stare') {
        $chei = array_values(array_filter((array) ($in['chei'] ?? []), fn ($c) => is_string($c) && preg_match(BLOG_RE_KEY, $c)));
        $rez = [];
        foreach (array_slice($chei, 0, 50) as $c) {
            $p = fb_get($c);
            $rez[$c] = $p ? ['status' => $p['status'], 'nota' => $p['nota'], 'link' => $p['link']] : ['status' => 'necunoscut'];
        }
        out(200, ['ok' => true, 'postari' => $rez]);
    }

    $cheie = (string) ($in['cheie'] ?? '');
    if (!preg_match(BLOG_RE_KEY, $cheie)) {
        out(400, ['ok' => false, 'eroare' => 'cheie invalidă']);
    }

    if ($actiune === 'expira') {
        $q = $db->prepare("UPDATE fb_postari SET status = 'expirata', updated_at = ? WHERE cheie = ? AND status IN ('asteapta', 'modificare')");
        $q->execute([wi_now(), $cheie]);
        out(200, ['ok' => true, 'expirata' => $q->rowCount() === 1]);
    }

    if ($actiune === 'propunere') {
        if (fb_get($cheie)) {
            out(200, ['ok' => true, 'nou' => false]);
        }
        $data = (string) ($in['data'] ?? '');
        $ora = (string) ($in['ora'] ?? '');
        $titlu = trim(preg_replace('/\s+/u', ' ', $curat($in['titlu'] ?? '', 150)));
        $text = $curat($in['text'] ?? '', 5000);
        $note = $curat($in['note'] ?? '', 3000);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $data) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $ora) || $titlu === '' || mb_strlen($text) < 40) {
            out(400, ['ok' => false, 'eroare' => 'data (AAAA-LL-ZZ), ora (HH:MM), titlul sau textul (minim 40 de caractere) lipsesc']);
        }
        $png = base64_decode((string) ($in['imagine'] ?? ''), true);
        if ($png === false || strlen($png) > FB_MAX_IMG || !str_starts_with($png, "\x89PNG\r\n\x1a\n")) {
            out(400, ['ok' => false, 'eroare' => 'imaginea trebuie să fie PNG, sub 8 MB']);
        }
        if (!is_dir(FB_DIR) && !@mkdir(FB_DIR, 0700, true) && !is_dir(FB_DIR)) {
            out(500, ['ok' => false, 'eroare' => 'nu pot crea folderul pentru imagini']);
        }
        $file = $cheie . '.png';
        if (file_put_contents(FB_DIR . '/' . $file, $png) === false) {
            out(500, ['ok' => false, 'eroare' => 'nu pot salva imaginea']);
        }
        $db->prepare('INSERT INTO fb_postari (cheie, data, ora, titlu, text, imagine, status, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$cheie, $data, $ora, $titlu, $text, $file, 'asteapta', wi_now(), wi_now()]);
        $vechi = (string) ($in['inlocuieste'] ?? '');
        if (preg_match(BLOG_RE_KEY, $vechi)) {
            $db->prepare("UPDATE fb_postari SET status = 'inlocuita', updated_at = ? WHERE cheie = ? AND status IN ('asteapta', 'modificare')")
                ->execute([wi_now(), $vechi]);
        }
        $p = fb_get($cheie);
        $trecut = fb_moment($p) <= time() + 15 * 60;
        $lines = [
            'Bună,',
            '',
            ($vechi !== '' ? 'Am refăcut postarea după indicațiile tale. ' : '') . 'Postarea de Facebook pentru ' . fb_cand($p) . ' este gata:',
            '',
            '────────── TEXTUL POSTĂRII ──────────',
            $text,
            '─────────────────────────────────────',
            '',
            'Imaginea postării este mai jos.',
            '',
            'CE POȚI RĂSPUNDE la acest email:',
            '  Da posteaza   → ' . ($trecut ? 'o public imediat pe pagina de Facebook.' : 'o programez pe Facebook pentru ' . fb_cand($p) . '.'),
            '  Nu            → nu se publică.',
            '  Orice alt text (ex. „fă textul mai scurt”, „altă poză”) → agentul o reface și primești un email nou.',
            '',
            'Dacă nu răspunzi, nu se publică nimic.',
        ];
        if ($note !== '') {
            array_push($lines, '', '────────── CE FAC COMPETITORII ──────────', $note);
        }
        $lines[] = "\n— WebIdentity Facebook (mesaj automat)";
        $sent = fb_mail('Aprobă postarea Facebook: ' . $titlu . ' [#' . $cheie . ']', implode("\n", $lines), FB_DIR . '/' . $file);
        out(200, ['ok' => true, 'nou' => true, 'email' => $sent]);
    }

    out(400, ['ok' => false, 'eroare' => 'actiune necunoscută']);
} catch (Throwable $e) {
    @error_log('facebook-api: ' . $e->getMessage());
    out(500, ['ok' => false, 'eroare' => 'eroare server']);
}
