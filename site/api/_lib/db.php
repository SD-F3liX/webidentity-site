<?php
/**
 * WEB IDENTITY — baza de date a site-ului (cereri din formular + statistici de vizite).
 *
 * - Folosește SQLite: un singur fișier, fără să creezi bază de date în cPanel.
 * - Fișierul stă ÎN AFARA site-ului public: /home/UTILIZATOR/webidentity-data/site.sqlite
 *   (local, în proiect: webidentity-data/site.sqlite — ignorat de Git).
 * - Folderul _lib nu poate fi accesat din browser (vezi .htaccess de lângă).
 */
declare(strict_types=1);

const WI_HOME = __DIR__ . '/../../..';                       // public_html/api/_lib → /home/UTILIZATOR
const WI_DATA_DIR = WI_HOME . '/webidentity-data';
const WI_DB_FILE = WI_DATA_DIR . '/site.sqlite';
const WI_CONFIG = WI_HOME . '/webidentity-config.php';

/** Setările private (parola de admin, cheia Google). Lipsa fișierului = setări goale. */
function wi_config(): array
{
    static $cfg = null;
    if ($cfg === null) {
        $cfg = is_file(WI_CONFIG) ? (array) (include WI_CONFIG) : [];
    }
    return $cfg;
}

function wi_db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        throw new RuntimeException('Extensia PHP pdo_sqlite nu este activă pe server.');
    }
    if (!is_dir(WI_DATA_DIR) && !@mkdir(WI_DATA_DIR, 0700, true) && !is_dir(WI_DATA_DIR)) {
        throw new RuntimeException('Nu pot crea folderul de date.');
    }
    $pdo = new PDO('sqlite:' . WI_DB_FILE, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA journal_mode = WAL; PRAGMA busy_timeout = 3000; PRAGMA foreign_keys = ON;');
    wi_migrate($pdo);
    return $pdo;
}

function wi_migrate(PDO $pdo): void
{
    $pdo->exec(<<<SQL
        CREATE TABLE IF NOT EXISTS leads (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            created_at TEXT NOT NULL,
            name TEXT NOT NULL,
            email TEXT NOT NULL,
            phone TEXT NOT NULL DEFAULT '',
            company TEXT NOT NULL DEFAULT '',
            services TEXT NOT NULL DEFAULT '',
            industry TEXT NOT NULL DEFAULT '',
            budget TEXT NOT NULL DEFAULT '',
            timeline TEXT NOT NULL DEFAULT '',
            message TEXT NOT NULL DEFAULT '',
            page TEXT NOT NULL DEFAULT '',
            emailed INTEGER NOT NULL DEFAULT 0,
            status TEXT NOT NULL DEFAULT 'nou',
            note TEXT NOT NULL DEFAULT ''
        );
        CREATE INDEX IF NOT EXISTS leads_created ON leads (created_at);

        CREATE TABLE IF NOT EXISTS hits (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            day TEXT NOT NULL,
            ts INTEGER NOT NULL,
            path TEXT NOT NULL,
            ref_host TEXT NOT NULL DEFAULT '',
            device TEXT NOT NULL DEFAULT '',
            visitor TEXT NOT NULL,
            utm_source TEXT NOT NULL DEFAULT ''
        );
        CREATE INDEX IF NOT EXISTS hits_day ON hits (day);
        CREATE INDEX IF NOT EXISTS hits_path ON hits (path);

        CREATE TABLE IF NOT EXISTS meta (k TEXT PRIMARY KEY, v TEXT NOT NULL);

        CREATE TABLE IF NOT EXISTS login_attempts (ip_hash TEXT NOT NULL, ts INTEGER NOT NULL);
    SQL);
    // coloane adăugate ulterior (bazele de date existente primesc coloana automat)
    $cols = array_column($pdo->query('PRAGMA table_info(leads)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array('county', $cols, true)) {
        $pdo->exec("ALTER TABLE leads ADD COLUMN county TEXT NOT NULL DEFAULT ''");
    }
}

/**
 * Identificator anonim al vizitatorului pentru o singură zi: hash(sare zilnică + IP + browser).
 * IP-ul nu se salvează; sarea se schimbă zilnic și cea veche se șterge, deci vizitatorii
 * nu pot fi urmăriți de la o zi la alta și nici reidentificați.
 */
function wi_visitor_id(PDO $pdo, string $day): string
{
    $row = $pdo->query("SELECT v FROM meta WHERE k = 'salt'")->fetch();
    $salt = $row ? json_decode($row['v'], true) : null;
    if (!is_array($salt) || ($salt['day'] ?? '') !== $day) {
        $salt = ['day' => $day, 'v' => bin2hex(random_bytes(16))];
        $pdo->prepare("INSERT INTO meta (k, v) VALUES ('salt', ?) ON CONFLICT(k) DO UPDATE SET v = excluded.v")
            ->execute([json_encode($salt)]);
    }
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
    return substr(hash('sha256', $salt['v'] . '|' . $ip . '|' . $ua), 0, 16);
}

function wi_now(): string
{
    return (new DateTimeImmutable('now', new DateTimeZone('Europe/Bucharest')))->format('Y-m-d H:i:s');
}

function wi_today(): string
{
    return (new DateTimeImmutable('now', new DateTimeZone('Europe/Bucharest')))->format('Y-m-d');
}
