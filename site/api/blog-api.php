<?php
/**
 * WebIdentity.ro — emailurile blogului (fost blog-aprobare.php; nume nou ca să nu rămână o copie veche în cache-ul serverului). Chemat doar de agenți (de pe laptop) și de GitHub, cu parola comună.
 *   POST {"actiune":"propuneri","cheie":"...","target":"AAAA-LL-ZZ","propuneri":[5 x {titlu,keyword,slug,categorie,motiv,brief}]}
 *                                                                      → email cu cele 5 subiecte; răspunsul = numărul ales
 *   POST {"actiune":"alegere","cheie":"..."}                           → {"status":"asteapta|ales|altele","alegere":N}
 *   POST {"actiune":"notifica","mesaj":"..."}                          → email scurt către Felix (ex. o eroare la agenți)
 *   POST {"actiune":"comenzi"} / {"actiune":"comanda-preluata","id":N} → comenzile „Articol nou” primite pe email
 *   POST {"actiune":"anunta","slug":"...","cheie":"...","titlu":"..."} → email cu linkul de previzualizare (o singură dată pe cheie)
 *   POST {"actiune":"publicat","slug":"..."}                           → email de confirmare că articolul e public
 * Autorizare: câmpul "secret" din JSON (sau antetele X-Blog-Secret / Authorization: Bearer) = blog_secret. Detalii în _lib/blog.php.
 */
declare(strict_types=1);
require __DIR__ . '/_lib/blog.php';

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
$in = json_decode((string) file_get_contents('php://input', false, null, 0, 60000), true);
$in = is_array($in) ? $in : [];
$secret = blog_cfg('blog_secret');
// Parola comună poate veni în corpul mesajului („secret”), în X-Blog-Secret sau în Authorization: Bearer
// (unele servere cPanel nu transmit antetele Authorization / personalizate către PHP; corpul ajunge mereu).
$auth = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
$given = (string) ($in['secret'] ?? $_SERVER['HTTP_X_BLOG_SECRET'] ?? (str_starts_with($auth, 'Bearer ') ? substr($auth, 7) : ''));
if (strlen($secret) < 32 || !hash_equals($secret, $given)) {
    usleep(300000);
    // motivul ajută la depanare și nu dezvăluie nimic din parolă
    out(403, ['ok' => false, 'motiv' => strlen($secret) < 32 ? 'serverul nu are blog_secret' : ($given === '' ? 'parola nu a ajuns la server' : 'parola diferă')]);
}

$actiune = (string) ($in['actiune'] ?? '');

// --- Comenzile de articol trimise de Felix pe email (citite de laptop) ---------------------------
if ($actiune === 'notifica') {
    $mesaj = trim(strip_tags((string) ($in['mesaj'] ?? '')));
    if ($mesaj === '' || mb_strlen($mesaj) > 2000) {
        out(400, ['ok' => false, 'eroare' => 'mesaj invalid']);
    }
    $sent = blog_mail('Blog: ' . mb_substr(strtok($mesaj, "\n"), 0, 80), $mesaj . "\n\n— WebIdentity Blog (mesaj automat de pe laptop)");
    out(200, ['ok' => true, 'email' => $sent]);
}
if ($actiune === 'comenzi' || $actiune === 'comanda-preluata') {
    try {
        $db = blog_db();
        if ($actiune === 'comenzi') {
            $rows = $db->query("SELECT id, subiect, created_at FROM blog_comenzi WHERE status = 'noua' AND tip = 'articol' ORDER BY id LIMIT 5")->fetchAll();
            out(200, ['ok' => true, 'comenzi' => array_map(fn ($r) => ['id' => (int) $r['id'], 'subiect' => $r['subiect'], 'primita' => $r['created_at']], $rows)]);
        }
        $id = (int) ($in['id'] ?? 0);
        $q = $db->prepare("UPDATE blog_comenzi SET status = 'preluata', updated_at = ? WHERE id = ? AND status = 'noua' AND tip = 'articol'");
        $q->execute([wi_now(), $id]);
        if ($q->rowCount() === 1) {
            blog_mail('Agenții au început articolul', "Laptopul a preluat comanda ta și agenții lucrează.\nÎn câteva minute primești cele 5 propuneri de titlu.\n\n— WebIdentity Blog (mesaj automat)");
        }
        out(200, ['ok' => true, 'preluata' => $q->rowCount() === 1]);
    } catch (Throwable $e) {
        out(500, ['ok' => false, 'eroare' => 'eroare server']);
    }
}

// --- Propunerile de subiect (de pe laptop, de la Cercetător) ---------------------------------
if ($actiune === 'propuneri' || $actiune === 'alegere') {
    $cheie = (string) ($in['cheie'] ?? '');
    if (!preg_match(BLOG_RE_KEY, $cheie)) {
        out(400, ['ok' => false, 'eroare' => 'cheie invalidă']);
    }
    try {
        $db = blog_db();
        if ($actiune === 'alegere') {
            $q = $db->prepare('SELECT status, alegere FROM blog_propuneri WHERE cheie = ?');
            $q->execute([$cheie]);
            $r = $q->fetch();
            out(200, $r ? ['ok' => true, 'status' => $r['status'], 'alegere' => (int) $r['alegere']] : ['ok' => false, 'eroare' => 'necunoscut']);
        }
        $list = $in['propuneri'] ?? null;
        $target = (string) ($in['target'] ?? '');
        if (!is_array($list) || count($list) !== 5 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $target)) {
            out(400, ['ok' => false, 'eroare' => 'trebuie exact 5 propuneri și target AAAA-LL-ZZ']);
        }
        $clean = [];
        foreach (array_values($list) as $i => $p) {
            $c = [];
            foreach (['titlu' => 120, 'keyword' => 100, 'motiv' => 500, 'brief' => 800] as $k => $max) {
                $c[$k] = trim(preg_replace('/\s+/u', ' ', strip_tags((string) ($p[$k] ?? ''))));
                if ($c[$k] === '' || mb_strlen($c[$k]) > $max) {
                    out(400, ['ok' => false, 'eroare' => 'propunerea ' . ($i + 1) . ': câmpul ' . $k . ' lipsește sau e prea lung']);
                }
            }
            $c['slug'] = (string) ($p['slug'] ?? '');
            $c['categorie'] = (string) ($p['categorie'] ?? '');
            if (!preg_match(BLOG_RE_SLUG, $c['slug']) || strlen($c['slug']) > 60 || !in_array($c['categorie'], BLOG_CATEGORII, true)) {
                out(400, ['ok' => false, 'eroare' => 'propunerea ' . ($i + 1) . ': slug sau categorie invalidă']);
            }
            $clean[] = $c;
        }
        $q = $db->prepare('SELECT 1 FROM blog_propuneri WHERE cheie = ?');
        $q->execute([$cheie]);
        if ($q->fetchColumn() !== false) {
            out(200, ['ok' => true, 'nou' => false]);
        }
        $db->prepare('INSERT INTO blog_propuneri (cheie, propuneri, target, status, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$cheie, json_encode($clean, JSON_UNESCAPED_UNICODE), $target, 'asteapta', wi_now(), wi_now()]);
        $lines = ['Bună,', '', 'Cercetătorul a pregătit 5 subiecte pentru articolul de luni, ' . $target . '. Alege unul:', ''];
        foreach ($clean as $i => $c) {
            array_push($lines, ($i + 1) . ') ' . $c['titlu'], '   Cuvânt-cheie: ' . $c['keyword'] . '  ·  Categorie: ' . $c['categorie'],
                '   De ce: ' . $c['motiv'], '');
        }
        array_push($lines, 'CA SĂ ALEGI: răspunde la acest email doar cu numărul subiectului (ex.: 2).',
            'Dacă nu-ți place niciunul, răspunde cu: altele', '', '— WebIdentity Blog (mesaj automat)');
        $sent = blog_mail('Alege subiectul articolului de luni ' . $target . ' [#' . $cheie . ']', implode("\n", $lines));
        out(200, ['ok' => true, 'nou' => true, 'email' => $sent]);
    } catch (Throwable $e) {
        out(500, ['ok' => false, 'eroare' => 'eroare server']);
    }
}

// --- Articolele (de la GitHub) ----------------------------------------------------------------
$slug = (string) ($in['slug'] ?? '');
if (!preg_match(BLOG_RE_SLUG, $slug) || strlen($slug) > 120) {
    out(400, ['ok' => false, 'eroare' => 'slug invalid']);
}

try {
    $db = blog_db();

    if ($actiune === 'anunta') {
        $cheie = (string) ($in['cheie'] ?? '');
        $titlu = trim(preg_replace('/\s+/u', ' ', strip_tags((string) ($in['titlu'] ?? ''))));
        if (!preg_match(BLOG_RE_KEY, $cheie) || $titlu === '' || mb_strlen($titlu) > 200) {
            out(400, ['ok' => false, 'eroare' => 'cheie sau titlu invalid']);
        }
        $q = $db->prepare('SELECT status FROM blog_aprobari WHERE cheie = ?');
        $q->execute([$cheie]);
        if ($q->fetchColumn() !== false) {
            out(200, ['ok' => true, 'nou' => false]);
        }
        $db->prepare('INSERT INTO blog_aprobari (cheie, slug, titlu, status, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$cheie, $slug, $titlu, 'asteapta', wi_now(), wi_now()]);
        $link = blog_preview_url($cheie, $slug);
        $sent = blog_mail('Aprobare articol: ' . $titlu . ' [#' . $cheie . ']', implode("\n", [
            'Bună,',
            '',
            'Un articol nou este gata și așteaptă aprobarea ta:',
            '',
            '  ' . $titlu,
            '',
            'Îl poți citi aici (link privat, nu apare pe site și nu e găsit de Google):',
            '  ' . $link,
            '',
            'Traducerile în engleză, spaniolă, franceză și germană sunt gata și se publică odată cu el.',
            '',
            'CA SĂ-L PUBLICI: răspunde la acest email cu textul',
            '',
            '  Da publica',
            '',
            'Dacă nu vrei să-l publici, nu răspunde. Articolul rămâne privat.',
            '',
            '— WebIdentity Blog (mesaj automat)',
        ]));
        if (!$sent) {
            blog_set_status($cheie, 'asteapta', 'Emailul de aprobare nu a putut fi trimis.');
        }
        out(200, ['ok' => true, 'nou' => true, 'email' => $sent]);
    }

    if ($actiune === 'publicat') {
        $q = $db->prepare("SELECT cheie, titlu FROM blog_aprobari WHERE slug = ? AND status != 'publicat' ORDER BY created_at DESC LIMIT 1");
        $q->execute([$slug]);
        $row = $q->fetch();
        if ($row) {
            blog_set_status($row['cheie'], 'publicat');
        }
        $url = BLOG_SITE . '/articole/' . $slug . '/';
        blog_mail('Publicat: ' . ($row['titlu'] ?? $slug), implode("\n", [
            'Articolul este acum public pe site, în toate cele 5 limbi:',
            '',
            '  ' . $url,
            '',
            'Apare în lista de articole, în sitemap și poate fi găsit de Google.',
            '',
            '— WebIdentity Blog (mesaj automat)',
        ]));
        out(200, ['ok' => true]);
    }

    out(400, ['ok' => false, 'eroare' => 'actiune necunoscută']);
} catch (Throwable $e) {
    out(500, ['ok' => false, 'eroare' => 'eroare server']);
}
