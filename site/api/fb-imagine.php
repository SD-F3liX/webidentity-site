<?php
/**
 * WebIdentity.ro — imaginea unei postări aprobate, ca JPEG, pentru Instagram (Instagram o descarcă singur de aici).
 * GET /api/fb-imagine.php?c=<cheie>&s=<semnătură>. Fără semnătura corectă (făcută cu blog_secret) nu se vede nimic.
 * Se arată doar imaginile postărilor aprobate (programate sau publicate), nu și ale celor care încă așteaptă.
 */
declare(strict_types=1);
require __DIR__ . '/_lib/facebook.php';

$cheie = (string) ($_GET['c'] ?? '');
$semn = (string) ($_GET['s'] ?? '');
$p = preg_match(BLOG_RE_KEY, $cheie) && strlen(blog_cfg('blog_secret')) >= 32 && hash_equals(ig_semn($cheie), $semn) ? fb_get($cheie) : null;
$jpg = $p && in_array($p['status'], ['programata', 'postata'], true) ? ig_jpeg($p) : '';
if ($jpg === '') {
    http_response_code(404);
    exit;
}
header('Content-Type: image/jpeg');
header('Content-Length: ' . filesize($jpg));
header('Cache-Control: public, max-age=86400');
header('X-Robots-Tag: noindex');
readfile($jpg);
