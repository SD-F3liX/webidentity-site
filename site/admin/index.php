<?php
/**
 * WEB IDENTITY — panou de administrare: cereri din formular + statistici de vizite.
 * Adresa: https://webidentity.ro/admin/
 *
 * Acces: parola se verifică față de hash-ul din /home/UTILIZATOR/webidentity-config.php ('admin_password_hash').
 * Dacă hash-ul lipsește, pagina afișează un generator: scrii parola și primești linia de pus în fișierul de configurare.
 * Fără JavaScript, fără resurse externe. Toate acțiunile care modifică date cer POST + token CSRF.
 */
declare(strict_types=1);
require __DIR__ . '/../api/_lib/db.php';

header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');

const LOGIN_MAX = 5;          // încercări greșite…
const LOGIN_WINDOW = 900;     // …în 15 minute
const IDLE_LIMIT = 7200;      // deconectare după 2 ore de inactivitate

$https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
session_name('wi_admin');
session_set_cookie_params(['lifetime' => 0, 'path' => '/admin/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Strict']);
session_start();

function h(?string $v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function url(array $q = []): string
{
    return '/admin/' . ($q ? '?' . http_build_query($q) : '');
}

function go(array $q = []): never
{
    header('Location: ' . url($q), true, 303);
    exit;
}

function csrf(): string
{
    $_SESSION['csrf'] ??= bin2hex(random_bytes(16));
    return $_SESSION['csrf'];
}

function csrf_ok(): bool
{
    return hash_equals($_SESSION['csrf'] ?? '', (string) ($_POST['csrf'] ?? ''));
}

function flash(?string $msg = null): ?string
{
    if ($msg !== null) {
        $_SESSION['flash'] = $msg;
        return null;
    }
    $m = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $m;
}

const LABELS = [
    'branding' => 'Branding', 'website' => 'Website / magazin', 'crm' => 'CRM', 'google-ads' => 'Google Ads', 'meta-ads' => 'Meta Ads',
    'seo' => 'SEO + GEO', 'landing' => 'Landing page', 'social' => 'Social media', 'mentenanta' => 'Mentenanță', 'whatsapp' => 'WhatsApp (contact rapid)',
    'medicina' => 'Medicină', 'ecommerce' => 'eCommerce', 'servicii' => 'Prestări servicii', 'blog' => 'Blog / brand personal', 'imm' => 'IMM', 'altul' => 'Altul',
    'sub-1500' => 'sub 1.500 €', '1500-5000' => '1.500 – 5.000 €', '5000-15000' => '5.000 – 15.000 €', 'peste-15000' => 'peste 15.000 €',
    'urgent' => 'Urgent', '1-3-luni' => '1–3 luni', 'flexibil' => 'Flexibil',
];
const STATUSES = ['nou' => 'Nou', 'in-lucru' => 'În lucru', 'ofertat' => 'Ofertat', 'castigat' => 'Câștigat', 'pierdut' => 'Pierdut', 'spam' => 'Spam'];

function label(string $v): string
{
    return implode(', ', array_map(static fn($x) => LABELS[trim($x)] ?? trim($x), array_filter(explode(',', $v), 'strlen')));
}

function fmt_date(string $dt): string
{
    $d = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $dt);
    return $d ? $d->format('d.m.Y, H:i') : $dt;
}

function n(int|float $v): string
{
    return number_format((float) $v, 0, ',', '.');
}

// ---------- pagina ----------
function page(string $title, string $body, bool $nav = true): never
{
    $v = $_GET['v'] ?? 'panou';
    $f = flash();
    $links = ['panou' => 'Statistici', 'cereri' => 'Cereri'];
    echo '<!DOCTYPE html><html lang="ro"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex, nofollow"><title>' . h($title) . ' · Admin WEB IDENTITY</title>'
        . '<link rel="icon" href="/favicon.svg" type="image/svg+xml"><link rel="stylesheet" href="/admin/admin.css"></head><body>';
    if ($nav) {
        echo '<header class="top"><a class="brand" href="/admin/"><img src="/favicon.svg" alt="" width="28" height="28"> WEB IDENTITY <span>admin</span></a><nav>';
        foreach ($links as $k => $l) {
            $cur = ($v === $k || ($k === 'cereri' && $v === 'cerere')) ? ' aria-current="page"' : '';
            echo '<a href="' . url(['v' => $k]) . '"' . $cur . '>' . h($l) . '</a>';
        }
        echo '<a href="/" target="_blank" rel="noopener">Vezi site-ul ↗</a></nav>'
            . '<form method="post" action="' . url(['v' => 'iesire']) . '"><input type="hidden" name="csrf" value="' . h(csrf()) . '"><button class="link">Ieșire</button></form></header>';
    }
    echo '<main>' . ($f ? '<p class="flash">' . h($f) . '</p>' : '') . $body . '</main></body></html>';
    exit;
}

// ---------- verificări de pornire ----------
$cfg = wi_config();
$hash = (string) ($cfg['admin_password_hash'] ?? '');

try {
    $pdo = wi_db();
} catch (Throwable $e) {
    page('Eroare', '<section class="card narrow"><h1>Baza de date nu poate fi deschisă</h1><p>' . h($e->getMessage()) . '</p>'
        . '<p>Dacă mesajul spune că <code>pdo_sqlite</code> nu e activ: cPanel → <strong>Select PHP Version</strong> → <strong>Extensions</strong> → bifează <code>pdo_sqlite</code>.</p></section>', false);
}

// generator de parolă (când nu există încă parolă setată)
if ($hash === '') {
    $out = '';
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        $p1 = (string) ($_POST['p1'] ?? '');
        $p2 = (string) ($_POST['p2'] ?? '');
        if (strlen($p1) < 12) {
            $out = '<p class="err">Parola trebuie să aibă cel puțin 12 caractere.</p>';
        } elseif (!hash_equals($p1, $p2)) {
            $out = '<p class="err">Cele două parole nu coincid.</p>';
        } else {
            $line = "'admin_password_hash' => '" . password_hash($p1, PASSWORD_DEFAULT) . "',";
            $out = '<div class="ok"><p><strong>Gata.</strong> Copiază linia de mai jos în fișierul <code>webidentity-config.php</code> (în folderul de deasupra lui <code>public_html</code>), între <code>return [</code> și <code>];</code>, apoi reîncarcă pagina.</p><pre>' . h($line) . '</pre><p class="muted">Linia conține doar o amprentă criptată a parolei, nu parola. Pagina nu salvează nimic.</p></div>';
        }
    }
    page('Configurare', '<section class="card narrow"><h1>Setează parola panoului</h1>'
        . '<p>Nu există încă o parolă. Alege una (minimum 12 caractere) și primești linia de adăugat în fișierul de configurare.</p>' . $out
        . '<form method="post" class="stack"><label>Parola nouă<input type="password" name="p1" autocomplete="new-password" required minlength="12"></label>'
        . '<label>Repetă parola<input type="password" name="p2" autocomplete="new-password" required minlength="12"></label><button class="btn">Generează linia</button></form></section>', false);
}

// ---------- autentificare ----------
$ipHash = hash('sha256', 'login|' . ($_SERVER['REMOTE_ADDR'] ?? ''));
$authed = !empty($_SESSION['admin']) && (time() - (int) ($_SESSION['seen'] ?? 0)) < IDLE_LIMIT;

if (!$authed) {
    unset($_SESSION['admin']);
    $err = '';
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_GET['v'] ?? '') === 'login') {
        $pdo->prepare('DELETE FROM login_attempts WHERE ts < ?')->execute([time() - LOGIN_WINDOW]);
        $st = $pdo->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip_hash = ?');
        $st->execute([$ipHash]);
        if ((int) $st->fetchColumn() >= LOGIN_MAX) {
            $err = 'Prea multe încercări greșite. Încearcă din nou peste 15 minute.';
        } elseif (csrf_ok() && password_verify((string) ($_POST['parola'] ?? ''), $hash)) {
            session_regenerate_id(true);
            $_SESSION['admin'] = true;
            $_SESSION['seen'] = time();
            $pdo->prepare('DELETE FROM login_attempts WHERE ip_hash = ?')->execute([$ipHash]);
            go();
        } else {
            $pdo->prepare('INSERT INTO login_attempts (ip_hash, ts) VALUES (?, ?)')->execute([$ipHash, time()]);
            usleep(400000);
            $err = 'Parolă greșită.';
        }
    }
    page('Autentificare', '<section class="card narrow login"><img src="/favicon.svg" alt="" width="48" height="48"><h1>Panou WEB IDENTITY</h1>'
        . ($err ? '<p class="err">' . h($err) . '</p>' : '')
        . '<form method="post" action="' . url(['v' => 'login']) . '" class="stack"><input type="hidden" name="csrf" value="' . h(csrf()) . '">'
        . '<label>Parola<input type="password" name="parola" autocomplete="current-password" required autofocus></label><button class="btn">Intră</button></form></section>', false);
}
$_SESSION['seen'] = time();

$v = (string) ($_GET['v'] ?? 'panou');
$isPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
if ($isPost && !csrf_ok()) {
    http_response_code(400);
    page('Eroare', '<section class="card narrow"><h1>Sesiunea a expirat</h1><p><a href="' . url() . '">Reîncarcă panoul</a> și încearcă din nou.</p></section>');
}

// ---------- acțiuni ----------
if ($isPost && $v === 'iesire') {
    $_SESSION = [];
    session_destroy();
    header('Location: /admin/', true, 303);
    exit;
}

if ($isPost && $v === 'cerere') {
    $id = (int) ($_POST['id'] ?? 0);
    if (isset($_POST['sterge'])) {
        if (($_POST['confirm'] ?? '') === 'da') {
            $pdo->prepare('DELETE FROM leads WHERE id = ?')->execute([$id]);
            flash('Cererea a fost ștearsă definitiv.');
            go(['v' => 'cereri']);
        }
        flash('Bifează confirmarea ca să ștergi cererea.');
        go(['v' => 'cerere', 'id' => $id]);
    }
    $status = (string) ($_POST['status'] ?? 'nou');
    $note = mb_substr(trim((string) ($_POST['note'] ?? '')), 0, 2000);
    if (isset(STATUSES[$status])) {
        $pdo->prepare('UPDATE leads SET status = ?, note = ? WHERE id = ?')->execute([$status, $note, $id]);
        flash('Modificările au fost salvate.');
    }
    go(['v' => 'cerere', 'id' => $id]);
}

if ($v === 'export') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="cereri-webidentity-' . wi_today() . '.csv"');
    $o = fopen('php://output', 'w');
    fwrite($o, "\xEF\xBB\xBF"); // ca Excel să afișeze corect diacriticele
    fputcsv($o, ['ID', 'Data', 'Nume', 'Email', 'Telefon', 'Firmă', 'Județ', 'Servicii', 'Domeniu', 'Buget', 'Termen', 'Mesaj', 'Status', 'Notă'], ';');
    foreach ($pdo->query('SELECT * FROM leads ORDER BY id DESC') as $r) {
        $row = [$r['id'], $r['created_at'], $r['name'], $r['email'], $r['phone'], $r['company'], $r['county'] ?? '', label($r['services']), label($r['industry']), label($r['budget']), label($r['timeline']), $r['message'], STATUSES[$r['status']] ?? $r['status'], $r['note']];
        // protecție la deschiderea în Excel: textele care încep cu = + - @ nu devin formule
        fputcsv($o, array_map(static fn($x) => preg_match('/^[=+\-@]/', (string) $x) ? "'" . $x : $x, $row), ';');
    }
    exit;
}

// ---------- o cerere ----------
if ($v === 'cerere') {
    $st = $pdo->prepare('SELECT * FROM leads WHERE id = ?');
    $st->execute([(int) ($_GET['id'] ?? 0)]);
    $r = $st->fetch();
    if (!$r) {
        page('Cerere', '<section class="card"><h1>Cererea nu există</h1><p><a href="' . url(['v' => 'cereri']) . '">Înapoi la cereri</a></p></section>');
    }
    $opts = '';
    foreach (STATUSES as $k => $l) {
        $opts .= '<option value="' . h($k) . '"' . ($r['status'] === $k ? ' selected' : '') . '>' . h($l) . '</option>';
    }
    $tel = preg_replace('/[^0-9+]/', '', $r['phone']);
    $rows = [
        'Primită' => h(fmt_date($r['created_at'])) . ($r['emailed'] ? '' : ' <span class="tag warn">emailul nu a plecat</span>'),
        'Email' => $r['email'] !== '' ? '<a href="mailto:' . h($r['email']) . '">' . h($r['email']) . '</a>' : '—',
        'Telefon' => $r['phone'] !== '' ? '<a href="tel:' . h($tel) . '">' . h($r['phone']) . '</a> · <a href="https://wa.me/' . h(ltrim($tel, '+')) . '" target="_blank" rel="noopener">WhatsApp</a>' : '—',
        'Firmă' => h($r['company'] ?: '—'),
        'Județ' => h(($r['county'] ?? '') ?: '—'),
        'Servicii' => h(label($r['services'])),
        'Domeniu' => h(label($r['industry'])),
        'Buget' => h(label($r['budget'])),
        'Termen' => h(label($r['timeline'])),
        'Trimisă din' => h($r['page'] ?: '—'),
    ];
    $dl = '';
    foreach ($rows as $k => $val) {
        $dl .= '<div><dt>' . h($k) . '</dt><dd>' . $val . '</dd></div>';
    }
    page('Cerere: ' . $r['name'], '<p><a href="' . url(['v' => 'cereri']) . '">← Toate cererile</a></p>'
        . '<section class="card"><h1>' . h($r['name']) . ' <span class="tag s-' . h($r['status']) . '">' . h(STATUSES[$r['status']] ?? $r['status']) . '</span></h1>'
        . '<dl class="facts">' . $dl . '</dl><h2>Mesaj</h2><p class="msg">' . nl2br(h($r['message'] ?: '—')) . '</p></section>'
        . '<section class="card"><h2>Urmărire</h2><form method="post" action="' . url(['v' => 'cerere']) . '" class="stack">'
        . '<input type="hidden" name="csrf" value="' . h(csrf()) . '"><input type="hidden" name="id" value="' . (int) $r['id'] . '">'
        . '<label>Status<select name="status">' . $opts . '</select></label><label>Notițe interne<textarea name="note" rows="4">' . h($r['note']) . '</textarea></label>'
        . '<button class="btn">Salvează</button></form></section>'
        . '<section class="card danger"><h2>Ștergere (GDPR)</h2><p>Dacă persoana cere ștergerea datelor, ștergi definitiv cererea de aici. Emailul primit în office@ se șterge separat.</p>'
        . '<form method="post" action="' . url(['v' => 'cerere']) . '" class="row"><input type="hidden" name="csrf" value="' . h(csrf()) . '"><input type="hidden" name="id" value="' . (int) $r['id'] . '">'
        . '<label class="check"><input type="checkbox" name="confirm" value="da"> Confirm ștergerea definitivă</label><button class="btn btn-danger" name="sterge" value="1">Șterge cererea</button></form></section>');
}

// ---------- lista de cereri ----------
if ($v === 'cereri') {
    $f = (string) ($_GET['status'] ?? '');
    $q = trim((string) ($_GET['q'] ?? ''));
    $where = [];
    $args = [];
    if (isset(STATUSES[$f])) {
        $where[] = 'status = ?';
        $args[] = $f;
    } else {
        $where[] = "status != 'spam'";
    }
    if ($q !== '') {
        $where[] = '(name LIKE ? OR email LIKE ? OR phone LIKE ? OR company LIKE ? OR message LIKE ?)';
        array_push($args, ...array_fill(0, 5, '%' . $q . '%'));
    }
    $st = $pdo->prepare('SELECT id, created_at, name, email, phone, company, county, services, budget, status, emailed FROM leads' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY id DESC LIMIT 500');
    $st->execute($args);
    $list = $st->fetchAll();
    $counts = $pdo->query('SELECT status, COUNT(*) c FROM leads GROUP BY status')->fetchAll(PDO::FETCH_KEY_PAIR);
    $chips = '<a href="' . url(['v' => 'cereri']) . '"' . ($f === '' ? ' aria-current="true"' : '') . '>Toate (' . n(array_sum($counts) - (int) ($counts['spam'] ?? 0)) . ')</a>';
    foreach (STATUSES as $k => $l) {
        $chips .= '<a href="' . url(['v' => 'cereri', 'status' => $k]) . '"' . ($f === $k ? ' aria-current="true"' : '') . '>' . h($l) . ' (' . n((int) ($counts[$k] ?? 0)) . ')</a>';
    }
    $rows = '';
    foreach ($list as $r) {
        $rows .= '<tr><td data-l="Data">' . h(fmt_date($r['created_at'])) . '</td><td data-l="Nume"><a href="' . url(['v' => 'cerere', 'id' => $r['id']]) . '"><strong>' . h($r['name']) . '</strong></a>' . ($r['company'] ? '<br><small>' . h($r['company']) . '</small>' : '') . '</td>'
            . '<td data-l="Contact">' . h($r['email'] !== '' ? $r['email'] : ($r['county'] ? 'Județ: ' . $r['county'] : '—')) . ($r['phone'] ? '<br><small>' . h($r['phone']) . '</small>' : '') . '</td><td data-l="Servicii">' . h(label($r['services'])) . '</td>'
            . '<td data-l="Buget">' . h(label($r['budget'])) . '</td><td data-l="Status"><span class="tag s-' . h($r['status']) . '">' . h(STATUSES[$r['status']] ?? $r['status']) . '</span>' . ($r['emailed'] ? '' : ' <span class="tag warn" title="Emailul nu a plecat">!</span>') . '</td></tr>';
    }
    page('Cereri', '<div class="head"><h1>Cereri din formular</h1><a class="btn btn-ghost" href="' . url(['v' => 'export']) . '">Descarcă Excel (CSV)</a></div>'
        . '<nav class="chips">' . $chips . '</nav>'
        . '<form class="search" method="get"><input type="hidden" name="v" value="cereri">' . ($f ? '<input type="hidden" name="status" value="' . h($f) . '">' : '')
        . '<input type="search" name="q" value="' . h($q) . '" placeholder="Caută după nume, email, telefon, firmă, mesaj"><button class="btn">Caută</button></form>'
        . ($rows ? '<div class="card flush"><table class="table"><thead><tr><th>Data</th><th>Nume</th><th>Contact</th><th>Servicii</th><th>Buget</th><th>Status</th></tr></thead><tbody>' . $rows . '</tbody></table></div>'
            : '<section class="card empty"><p>Nicio cerere ' . ($q || $f ? 'pentru acest filtru' : 'încă') . '.</p></section>'));
}

// ---------- statistici ----------
$days = in_array((int) ($_GET['zile'] ?? 30), [1, 7, 30, 90, 365], true) ? (int) ($_GET['zile'] ?? 30) : 30;
$tz = new DateTimeZone('Europe/Bucharest');
$from = (new DateTimeImmutable('today', $tz))->modify('-' . ($days - 1) . ' days')->format('Y-m-d');

$one = static function (string $sql, array $a = []) use ($pdo) {
    $s = $pdo->prepare($sql);
    $s->execute($a);
    return $s->fetchColumn();
};
$all = static function (string $sql, array $a = []) use ($pdo) {
    $s = $pdo->prepare($sql);
    $s->execute($a);
    return $s->fetchAll();
};

$views = (int) $one('SELECT COUNT(*) FROM hits WHERE day >= ?', [$from]);
$visitors = (int) $one('SELECT COUNT(*) FROM (SELECT DISTINCT day, visitor FROM hits WHERE day >= ?)', [$from]);
$leadsN = (int) $one("SELECT COUNT(*) FROM leads WHERE status != 'spam' AND created_at >= ?", [$from . ' 00:00:00']);
$newLeads = (int) $one("SELECT COUNT(*) FROM leads WHERE status = 'nou'");
$conv = $visitors > 0 ? round($leadsN / $visitors * 100, 1) : 0;

// grafic pe zile (SVG simplu, fără JavaScript)
$perDay = [];
foreach ($all('SELECT day, COUNT(*) v, COUNT(DISTINCT visitor) u FROM hits WHERE day >= ? GROUP BY day', [$from]) as $r) {
    $perDay[$r['day']] = $r;
}
$chart = '';
if ($days > 1) {
    $series = [];
    for ($i = $days - 1; $i >= 0; $i--) {
        $d = (new DateTimeImmutable('today', $tz))->modify("-$i days")->format('Y-m-d');
        $series[$d] = [(int) ($perDay[$d]['v'] ?? 0), (int) ($perDay[$d]['u'] ?? 0)];
    }
    $max = max(1, ...array_values(array_map(static fn($x) => $x[0], $series)));
    $W = 1000; $H = 220; $bw = $W / count($series);
    $bars = '';
    $k = 0;
    foreach ($series as $d => [$vv, $uu]) {
        $x = round($k * $bw + $bw * 0.15, 1);
        $w = round(max(1, $bw * 0.7), 1);
        $hv = round($vv / $max * ($H - 30), 1);
        $hu = round($uu / $max * ($H - 30), 1);
        $lbl = DateTimeImmutable::createFromFormat('Y-m-d', $d)->format('d.m');
        $bars .= '<g><title>' . h($lbl) . ': ' . $vv . ' afișări, ' . $uu . ' vizitatori</title>'
            . '<rect x="' . $x . '" y="' . ($H - 20 - $hv) . '" width="' . $w . '" height="' . $hv . '" rx="2" fill="#7DD3FC" fill-opacity="0.45"/>'
            . '<rect x="' . $x . '" y="' . ($H - 20 - $hu) . '" width="' . $w . '" height="' . $hu . '" rx="2" fill="#0EA5E9"/></g>';
        if ($days <= 31 ? ($k % max(1, (int) ceil(count($series) / 10)) === 0) : ($k % (int) ceil(count($series) / 8) === 0)) {
            $bars .= '<text x="' . round($k * $bw + $bw / 2, 1) . '" y="' . ($H - 4) . '" text-anchor="middle" font-size="11" fill="#64748B">' . h($lbl) . '</text>';
        }
        $k++;
    }
    $chart = '<section class="card"><div class="head"><h2>Vizite pe zile</h2><p class="legend"><span class="sw sw-u"></span>vizitatori <span class="sw sw-v"></span>afișări de pagini</p></div>'
        . '<svg class="chart" viewBox="0 0 ' . $W . ' ' . $H . '" role="img" aria-label="Grafic vizite pe zile"><line x1="0" y1="' . ($H - 20) . '" x2="' . $W . '" y2="' . ($H - 20) . '" stroke="#E2E8F0"/>' . $bars . '</svg></section>';
}

$tbl = static function (string $title, array $rows, string $col, callable $fmt, string $empty = 'Încă nu sunt date.'): string {
    if (!$rows) {
        return '<section class="card"><h2>' . h($title) . '</h2><p class="muted">' . h($empty) . '</p></section>';
    }
    $max = max(1, ...array_map(static fn($r) => (int) $r['v'], $rows));
    $out = '';
    foreach ($rows as $r) {
        $pct = round((int) $r['v'] / $max * 100);
        $out .= '<tr><td><div class="bar"><meter min="0" max="100" value="' . $pct . '"></meter><span>' . $fmt($r[$col]) . '</span></div></td><td class="num">' . n((int) $r['v']) . '</td>'
            . (isset($r['u']) ? '<td class="num">' . n((int) $r['u']) . '</td>' : '') . '</tr>';
    }
    $hasU = isset($rows[0]['u']);
    return '<section class="card"><h2>' . h($title) . '</h2><table class="table compact"><thead><tr><th>' . h($col === 'path' ? 'Pagina' : ($col === 'ref_host' ? 'Sursa' : ($col === 'utm_source' ? 'Campanie (utm_source)' : 'Dispozitiv'))) . '</th><th class="num">Afișări</th>' . ($hasU ? '<th class="num">Vizitatori</th>' : '') . '</tr></thead><tbody>' . $out . '</tbody></table></section>';
};

$pages = $all('SELECT path, COUNT(*) v, COUNT(DISTINCT day || visitor) u FROM hits WHERE day >= ? GROUP BY path ORDER BY v DESC LIMIT 25', [$from]);
$refs = $all("SELECT CASE WHEN ref_host = '' THEN '(direct / necunoscut)' ELSE ref_host END ref_host, COUNT(*) v, COUNT(DISTINCT day || visitor) u FROM hits WHERE day >= ? GROUP BY 1 ORDER BY v DESC LIMIT 15", [$from]);
$devs = $all("SELECT CASE WHEN device = '' THEN '(necunoscut)' ELSE device END device, COUNT(*) v, COUNT(DISTINCT day || visitor) u FROM hits WHERE day >= ? GROUP BY 1 ORDER BY v DESC", [$from]);
$utms = $all("SELECT utm_source, COUNT(*) v FROM hits WHERE day >= ? AND utm_source != '' GROUP BY 1 ORDER BY v DESC LIMIT 10", [$from]);
$recent = $all("SELECT id, created_at, name, services, status FROM leads WHERE status != 'spam' ORDER BY id DESC LIMIT 5");

$ranges = '';
foreach ([1 => 'Azi', 7 => '7 zile', 30 => '30 de zile', 90 => '90 de zile', 365 => '12 luni'] as $k => $l) {
    $ranges .= '<a href="' . url(['v' => 'panou', 'zile' => $k]) . '"' . ($days === $k ? ' aria-current="true"' : '') . '>' . h($l) . '</a>';
}
$rl = '';
foreach ($recent as $r) {
    $rl .= '<li><a href="' . url(['v' => 'cerere', 'id' => $r['id']]) . '"><strong>' . h($r['name']) . '</strong></a> <span class="tag s-' . h($r['status']) . '">' . h(STATUSES[$r['status']] ?? '') . '</span><br><small>' . h(fmt_date($r['created_at'])) . ' · ' . h(label($r['services'])) . '</small></li>';
}

page('Statistici', '<div class="head"><h1>Statistici</h1><nav class="chips">' . $ranges . '</nav></div>'
    . '<div class="kpis">'
    . '<div class="card kpi"><span>Vizitatori</span><strong>' . n($visitors) . '</strong></div>'
    . '<div class="card kpi"><span>Afișări de pagini</span><strong>' . n($views) . '</strong></div>'
    . '<div class="card kpi"><span>Cereri primite</span><strong>' . n($leadsN) . '</strong></div>'
    . '<div class="card kpi"><span>Conversie</span><strong>' . str_replace('.', ',', (string) $conv) . '%</strong><small>cereri / vizitatori</small></div>'
    . '</div>'
    . ($newLeads ? '<p class="flash"><a href="' . url(['v' => 'cereri', 'status' => 'nou']) . '">Ai ' . n($newLeads) . ' ' . ($newLeads === 1 ? 'cerere nouă' : 'cereri noi') . ' de rezolvat →</a></p>' : '')
    . $chart
    . '<div class="grid2">' . $tbl('Cele mai vizitate pagini', $pages, 'path', static fn($p) => '<a href="' . h($p) . '" target="_blank" rel="noopener">' . h($p) . '</a>')
    . '<div>' . $tbl('De unde vin vizitatorii', $refs, 'ref_host', static fn($x) => h($x))
    . $tbl('Dispozitive', $devs, 'device', static fn($x) => h(ucfirst($x)))
    . ($utms ? $tbl('Campanii', $utms, 'utm_source', static fn($x) => h($x)) : '')
    . '<section class="card"><h2>Ultimele cereri</h2>' . ($rl ? '<ul class="recent">' . $rl . '</ul>' : '<p class="muted">Nicio cerere încă.</p>') . '</section></div></div>'
    . '<p class="muted small">Statistici proprii, fără cookie-uri: nu se salvează IP-uri și nu se urmăresc persoane. Un „vizitator” = un browser într-o zi. Boții și roboții de căutare nu sunt numărați. Pentru analize detaliate folosește Google Analytics (doar vizitatorii care acceptă cookie-urile).</p>');
