<?php
/**
 * WebIdentity.ro — aprobarea articolelor de blog pe email (funcții comune).
 *
 * Drumul unui articol:
 *  -. Opțional, Felix comandă un articol pe email: subiect „Articol nou: <subiect>” trimis la adresa de răspuns.
 *     Comanda se salvează (blog_comenzi); laptopul o preia (actiune=comenzi / comanda-preluata) și pornește agenții.
 *  0. Cercetătorul trimite (prin /api/blog-api.php, actiune=propuneri) 5 subiecte propuse. Serverul le trimite pe email;
 *     răspunsul cu numărul ales (1-5) ajunge tot la _lib/aprobare-email.php și se salvează. Laptopul îl citește
 *     (actiune=alegere) și abia apoi Content Writer scrie articolul.
 *  1. Agenții pun articolul în site ca ciornă (draft: true + previewKey) și îl trimit pe GitHub.
 *  2. GitHub construiește site-ul, îl publică pe server și cheamă /api/blog-api.php (actiune=anunta).
 *     Serverul trimite un email cu linkul de previzualizare privată.
 *  3. Răspunsul „Da publica” ajunge la adresa de răspuns, care îl dă scriptului _lib/aprobare-email.php.
 *     Scriptul verifică expeditorul și cheia, apoi cere GitHub-ului să facă articolul public.
 *  4. GitHub publică articolul și cheamă din nou /api/blog-api.php (actiune=publicat) → email de confirmare.
 *
 * Setări în /home/UTILIZATOR/webidentity-config.php (în afara site-ului, nu intră în Git):
 *   'blog_secret'         => parolă lungă, aceeași ca secretul BLOG_SECRET din GitHub
 *   'blog_aprobator'      => adresa care primește emailurile și are voie să aprobe
 *   'blog_adresa_raspuns' => adresa de pe domeniu la care se răspunde (ex. aprobare@webidentity.ro)
 *   'github_token'        => token GitHub „fine-grained”, doar pe depozitul sursă, drept Actions: Read and write
 *   'github_repo'         => ex. SD-F3liX/webidentity.ro
 */
declare(strict_types=1);
require_once __DIR__ . '/db.php';

const BLOG_SITE      = 'https://webidentity.ro';
const BLOG_MAIL_FROM = 'no-reply@webidentity.ro';
const BLOG_WORKFLOW  = 'deploy.yml';
const BLOG_RE_SLUG   = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';
const BLOG_RE_KEY    = '/^[a-z0-9]{24,64}$/';
const BLOG_CATEGORII = ['website', 'ecommerce', 'medicina', 'blog', 'crm', 'ads', 'branding', 'seo'];

function blog_db(): PDO
{
    $pdo = wi_db();
    $pdo->exec(<<<SQL
        CREATE TABLE IF NOT EXISTS blog_aprobari (
            cheie TEXT PRIMARY KEY,
            slug TEXT NOT NULL,
            titlu TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT 'asteapta',
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL,
            nota TEXT NOT NULL DEFAULT ''
        );
        CREATE INDEX IF NOT EXISTS blog_aprobari_slug ON blog_aprobari (slug);

        CREATE TABLE IF NOT EXISTS blog_comenzi (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            subiect TEXT NOT NULL DEFAULT '',
            status TEXT NOT NULL DEFAULT 'noua',
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        );

        CREATE TABLE IF NOT EXISTS blog_propuneri (
            cheie TEXT PRIMARY KEY,
            propuneri TEXT NOT NULL,
            target TEXT NOT NULL DEFAULT '',
            status TEXT NOT NULL DEFAULT 'asteapta',
            alegere INTEGER NOT NULL DEFAULT 0,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        );
    SQL);
    // comenzile pe email pot fi pentru un articol („Articol nou: ...”) sau pentru o postare („Postare Facebook: ...”)
    $cols = array_column($pdo->query('PRAGMA table_info(blog_comenzi)')->fetchAll(), 'name');
    if (!in_array('tip', $cols, true)) {
        $pdo->exec("ALTER TABLE blog_comenzi ADD COLUMN tip TEXT NOT NULL DEFAULT 'articol'");
    }
    return $pdo;
}

function blog_cfg(string $k): string
{
    return trim((string) (wi_config()[$k] ?? ''));
}

function blog_preview_url(string $cheie, string $slug): string
{
    return BLOG_SITE . '/previzualizare/' . $cheie . '/' . $slug . '/';
}

function blog_mail(string $subject, string $body): bool
{
    $to = blog_cfg('blog_aprobator');
    if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return false;
    }
    $headers = [
        'From: WebIdentity Blog <' . BLOG_MAIL_FROM . '>',
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'Content-Transfer-Encoding: 8bit',
        'X-Mailer: WebIdentity-Blog',
    ];
    $reply = blog_cfg('blog_adresa_raspuns');
    if ($reply !== '' && filter_var($reply, FILTER_VALIDATE_EMAIL)) {
        $headers[] = 'Reply-To: ' . $reply;
    }
    $subj = '=?UTF-8?B?' . base64_encode($subject) . '?=';
    return @mail($to, $subj, $body, implode("\r\n", $headers), '-f' . BLOG_MAIL_FROM);
}

function blog_set_status(string $cheie, string $status, string $nota = ''): void
{
    blog_db()->prepare('UPDATE blog_aprobari SET status = ?, updated_at = ?, nota = ? WHERE cheie = ?')
        ->execute([$status, wi_now(), $nota, $cheie]);
}

/** Cere GitHub-ului să publice articolul (pornește deploy.yml cu publica=<slug>). */
function blog_dispatch(string $slug): array
{
    $token = blog_cfg('github_token');
    $repo = blog_cfg('github_repo');
    if ($token === '' || !preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $repo)) {
        return [false, 'Lipsește github_token sau github_repo în webidentity-config.php'];
    }
    $url = 'https://api.github.com/repos/' . $repo . '/actions/workflows/' . BLOG_WORKFLOW . '/dispatches';
    $payload = json_encode(['ref' => 'main', 'inputs' => ['publica' => $slug]]);
    $headers = [
        'Authorization: Bearer ' . $token,
        'Accept: application/vnd.github+json',
        'X-GitHub-Api-Version: 2022-11-28',
        'User-Agent: webidentity-blog',
        'Content-Type: application/json',
    ];
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $payload, CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20]);
        $resp = (string) curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
    } else {
        $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => implode("\r\n", $headers), 'content' => $payload,
            'timeout' => 20, 'ignore_errors' => true]]);
        $resp = (string) @file_get_contents($url, false, $ctx);
        $code = isset($http_response_header[0]) && preg_match('#\s(\d{3})\s#', $http_response_header[0], $m) ? (int) $m[1] : 0;
    }
    return $code === 204 ? [true, ''] : [false, 'GitHub a răspuns ' . $code . ': ' . substr($resp, 0, 200)];
}
