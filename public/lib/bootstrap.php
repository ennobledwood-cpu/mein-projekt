<?php
declare(strict_types=1);

/*
 * BRM-ERP – Grundfunktionen: Konfiguration, Datenbank, Sitzung, Sicherheit.
 * Dieser Ordner ist per .htaccess fuer den Browser gesperrt.
 */

const APP_NAME = 'BRM-ERP';
// SHA-256 des einmaligen Einrichtungscodes (der Code selbst steht nirgends im Code).
const SETUP_CODE_HASH = 'a90b23fef9943fa028cc5b84c09cc35476d0720f14066a082902c23b4dff85ca';
const MIN_PASSWORD_LENGTH = 10;
const SESSION_IDLE_SECONDS = 8 * 3600;      // nach 8 h Inaktivitaet abmelden
const LOCK_WINDOW_SECONDS = 15 * 60;        // Zeitfenster fuer Fehlversuche
const MAX_FAILS_PER_EMAIL = 5;
const MAX_FAILS_PER_IP = 20;

error_reporting(E_ALL);
ini_set('display_errors', '0');

/* ---------- Sicherheits-Header ---------- */
function send_security_headers(): void
{
    header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; font-src https://fonts.gstatic.com; img-src 'self' data: https://tile.openstreetmap.org; connect-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'self'; object-src 'none'");
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    header('Cache-Control: no-store, private');
    header('X-Robots-Tag: noindex, nofollow, noarchive, nosnippet');
    if (is_https()) {
        header('Strict-Transport-Security: max-age=31536000');
    }
}

function is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
        || (($_SERVER['SERVER_PORT'] ?? '') === '443');
}

function force_https(): void
{
    $host = $_SERVER['HTTP_HOST'] ?? '';
    $isLocal = preg_match('/^(localhost|127\.0\.0\.1)(:\d+)?$/', $host) === 1;
    if (!is_https() && !$isLocal) {
        header('Location: https://' . $host . ($_SERVER['REQUEST_URI'] ?? '/'), true, 301);
        exit;
    }
}

/* ---------- Datenspeicher (ausserhalb des Web-Ordners, wenn moeglich) ---------- */
function data_dir(): string
{
    $candidates = [
        // Mittwald: /home/www/pXXXX/files/<ordner>-data (nicht oeffentlich). Test (/erp-test) und Echtbetrieb (/erp) bleiben getrennt.
        dirname(__DIR__, 3) . '/files/' . basename(dirname(__DIR__)) . '-data',
        dirname(__DIR__) . '/data',              // Ausweichweg, per .htaccess gesperrt
    ];
    foreach ($candidates as $dir) {
        if (is_file($dir . '/erp.sqlite')) {
            return $dir;
        }
    }
    foreach ($candidates as $dir) {
        if ((is_dir($dir) || @mkdir($dir, 0700, true)) && is_writable($dir)) {
            if (!is_file($dir . '/.htaccess')) {
                @file_put_contents($dir . '/.htaccess', "Require all denied\n");
            }
            return $dir;
        }
    }
    http_response_code(500);
    exit('Speicherort fuer Daten nicht beschreibbar.');
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo) {
        return $pdo;
    }
    $pdo = new PDO('sqlite:' . data_dir() . '/erp.sqlite', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA journal_mode = WAL; PRAGMA foreign_keys = ON; PRAGMA busy_timeout = 5000;');
    $pdo->exec('CREATE TABLE IF NOT EXISTS users (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL,
        email TEXT NOT NULL UNIQUE COLLATE NOCASE,
        pass_hash TEXT NOT NULL,
        role TEXT NOT NULL DEFAULT \'mitarbeiter\',
        active INTEGER NOT NULL DEFAULT 1,
        must_change INTEGER NOT NULL DEFAULT 0,
        pw_version INTEGER NOT NULL DEFAULT 1,
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
        last_login TEXT
    )');
    $pdo->exec('CREATE TABLE IF NOT EXISTS login_attempts (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        email TEXT NOT NULL,
        ip TEXT NOT NULL,
        ok INTEGER NOT NULL,
        ts INTEGER NOT NULL
    )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_attempts_ts ON login_attempts(ts)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS audit_log (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER,
        action TEXT NOT NULL,
        detail TEXT,
        ip TEXT,
        ts TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
    )');
    return $pdo;
}

function audit(?int $userId, string $action, string $detail = ''): void
{
    $st = db()->prepare('INSERT INTO audit_log (user_id, action, detail, ip) VALUES (?, ?, ?, ?)');
    $st->execute([$userId, $action, $detail, client_ip()]);
}

function client_ip(): string
{
    return substr((string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'), 0, 64);
}

/* ---------- Sitzung ---------- */
function start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $sessDir = data_dir() . '/sessions';
    if (!is_dir($sessDir)) {
        @mkdir($sessDir, 0700, true);
    }
    if (is_dir($sessDir) && is_writable($sessDir)) {
        session_save_path($sessDir);
    }
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.gc_maxlifetime', (string)SESSION_IDLE_SECONDS);
    session_name('ERPSESS');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => is_https(),
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    session_start();

    if (isset($_SESSION['last_seen']) && time() - (int)$_SESSION['last_seen'] > SESSION_IDLE_SECONDS) {
        $_SESSION = [];
        session_regenerate_id(true);
    }
    $_SESSION['last_seen'] = time();
}

function current_user(): ?array
{
    if (empty($_SESSION['uid'])) {
        return null;
    }
    $st = db()->prepare('SELECT id, name, email, role, active, must_change, pw_version FROM users WHERE id = ?');
    $st->execute([(int)$_SESSION['uid']]);
    $u = $st->fetch();
    // Deaktiviert oder Passwort inzwischen geaendert -> Sitzung ungueltig
    if (!$u || !(int)$u['active'] || (int)$u['pw_version'] !== (int)($_SESSION['pwv'] ?? -1)) {
        logout_session();
        return null;
    }
    return $u;
}

function login_session(array $user): void
{
    session_regenerate_id(true);
    $_SESSION['uid'] = (int)$user['id'];
    $_SESSION['pwv'] = (int)$user['pw_version'];
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
    $_SESSION['last_seen'] = time();
}

function logout_session(): void
{
    $_SESSION = [];
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);
    }
}

/* ---------- CSRF-Schutz ---------- */
function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function check_csrf(): bool
{
    $sent = (string)($_POST['csrf'] ?? '');
    return $sent !== '' && hash_equals(csrf_token(), $sent);
}

/* ---------- Anmeldung ---------- */
function too_many_attempts(string $email): bool
{
    $since = time() - LOCK_WINDOW_SECONDS;
    db()->prepare('DELETE FROM login_attempts WHERE ts < ?')->execute([time() - 86400]);
    $st = db()->prepare('SELECT COUNT(*) FROM login_attempts WHERE ok = 0 AND ts > ? AND email = ?');
    $st->execute([$since, strtolower($email)]);
    if ((int)$st->fetchColumn() >= MAX_FAILS_PER_EMAIL) {
        return true;
    }
    $st = db()->prepare('SELECT COUNT(*) FROM login_attempts WHERE ok = 0 AND ts > ? AND ip = ?');
    $st->execute([$since, client_ip()]);
    return (int)$st->fetchColumn() >= MAX_FAILS_PER_IP;
}

function record_attempt(string $email, bool $ok): void
{
    db()->prepare('INSERT INTO login_attempts (email, ip, ok, ts) VALUES (?, ?, ?, ?)')
        ->execute([strtolower($email), client_ip(), $ok ? 1 : 0, time()]);
    if ($ok) {
        db()->prepare('DELETE FROM login_attempts WHERE email = ? AND ok = 0')->execute([strtolower($email)]);
    }
}

/** Liefert den Benutzer oder einen Fehlertext. */
function attempt_login(string $email, string $password): array|string
{
    $email = trim($email);
    if (too_many_attempts($email)) {
        return 'Zu viele Fehlversuche. Bitte in 15 Minuten erneut versuchen.';
    }
    $st = db()->prepare('SELECT * FROM users WHERE email = ?');
    $st->execute([$email]);
    $u = $st->fetch();
    // Auch ohne Benutzer gleich lange rechnen (kein Hinweis, ob die E-Mail existiert)
    $hash = $u['pass_hash'] ?? '$2y$10$usesomesillystringforsalt$OsFDfUmbG0b0ghpWE9.9oV0KkDUzx1C';
    $ok = password_verify($password, $hash) && $u && (int)$u['active'] === 1;
    record_attempt($email, $ok);
    if (!$ok) {
        usleep(random_int(200000, 400000));
        return 'E-Mail oder Passwort ist falsch.';
    }
    if (password_needs_rehash($u['pass_hash'], PASSWORD_DEFAULT)) {
        db()->prepare('UPDATE users SET pass_hash = ? WHERE id = ?')
            ->execute([password_hash($password, PASSWORD_DEFAULT), $u['id']]);
    }
    db()->prepare('UPDATE users SET last_login = CURRENT_TIMESTAMP WHERE id = ?')->execute([$u['id']]);
    audit((int)$u['id'], 'login');
    return $u;
}

function password_problem(string $pw): ?string
{
    if (mb_strlen($pw) < MIN_PASSWORD_LENGTH) {
        return 'Das Passwort muss mindestens ' . MIN_PASSWORD_LENGTH . ' Zeichen lang sein.';
    }
    if (mb_strlen($pw) > 200) {
        return 'Das Passwort ist zu lang.';
    }
    if (!preg_match('/[A-Za-zÄÖÜäöüß]/u', $pw) || !preg_match('/\d/', $pw)) {
        return 'Das Passwort muss Buchstaben und Ziffern enthalten.';
    }
    return null;
}

function user_count(): int
{
    return (int)db()->query('SELECT COUNT(*) FROM users')->fetchColumn();
}

/* ---------- Ausgabe ---------- */
function e(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function redirect(string $to): never
{
    header('Location: ' . $to, true, 303);
    exit;
}

function flash(?string $msg = null, string $type = 'err'): ?array
{
    if ($msg !== null) {
        $_SESSION['flash'] = [$type, $msg];
        return null;
    }
    $f = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $f;
}

function boot(): void
{
    force_https();
    send_security_headers();
    start_session();
}
