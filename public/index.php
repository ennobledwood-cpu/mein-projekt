<?php
declare(strict_types=1);

require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/views.php';

boot();

$a = (string)($_GET['a'] ?? '');
$post = $_SERVER['REQUEST_METHOD'] === 'POST';

if ($post && !check_csrf()) {
    flash('Die Sitzung ist abgelaufen. Bitte noch einmal versuchen.');
    redirect('./' . ($a !== '' ? '?a=' . urlencode($a) : ''));
}

/* ---------- Ersteinrichtung: erster Administrator ---------- */
if (user_count() === 0) {
    if ($post && $a === 'setup') {
        $code = strtoupper(trim((string)($_POST['code'] ?? '')));
        $name = trim((string)($_POST['name'] ?? ''));
        $email = trim((string)($_POST['email'] ?? ''));
        $pw = (string)($_POST['pw'] ?? '');
        $pw2 = (string)($_POST['pw2'] ?? '');
        if (too_many_attempts('setup')) {
            flash('Zu viele Fehlversuche. Bitte in 15 Minuten erneut versuchen.');
        } elseif (!hash_equals(SETUP_CODE_HASH, hash('sha256', $code))) {
            record_attempt('setup', false);
            flash('Der Einrichtungscode ist falsch.');
        } elseif ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            flash('Bitte Name und eine gültige E-Mail-Adresse angeben.');
        } elseif ($pw !== $pw2) {
            flash('Die beiden Passwörter stimmen nicht überein.');
        } elseif ($p = password_problem($pw)) {
            flash($p);
        } else {
            db()->prepare('INSERT INTO users (name, email, pass_hash, role) VALUES (?, ?, ?, ?)')
                ->execute([$name, $email, password_hash($pw, PASSWORD_DEFAULT), 'admin']);
            $u = db()->query('SELECT * FROM users ORDER BY id LIMIT 1')->fetch();
            audit((int)$u['id'], 'setup', 'Erster Administrator angelegt');
            login_session($u);
            flash('Willkommen! Du bist als Administrator angemeldet.', 'ok');
            redirect('./?a=users');
        }
        redirect('./?a=setup');
    }
    page('Einrichtung', '<h1>Ersteinrichtung</h1>
<p class="mut">Lege den ersten Administrator an. Diese Seite gibt es nur einmal – danach ist sie gesperrt.</p>
<form method="post" action="./?a=setup" autocomplete="off">' . csrf_field() . '
<label>Einrichtungscode<input name="code" required autocomplete="off" placeholder="XXXXX-XXXXX-XXXXX-XXXXX"></label>
<label>Dein Name<input name="name" required autocomplete="name"></label>
<label>E-Mail-Adresse<input name="email" type="email" required autocomplete="username"></label>
<label>Passwort (mind. ' . MIN_PASSWORD_LENGTH . ' Zeichen, Buchstaben und Ziffern)<input name="pw" type="password" required minlength="' . MIN_PASSWORD_LENGTH . '" autocomplete="new-password"></label>
<label>Passwort wiederholen<input name="pw2" type="password" required autocomplete="new-password"></label>
<button class="p">Administrator anlegen</button></form>');
}

/* ---------- Abmelden ---------- */
if ($a === 'logout' && $post) {
    $u = current_user();
    if ($u) {
        audit((int)$u['id'], 'logout');
    }
    logout_session();
    flash('Du wurdest abgemeldet.', 'ok');
    redirect('./');
}

/* ---------- Anmelden ---------- */
$user = current_user();
if (!$user) {
    if ($post && $a === 'login') {
        $res = attempt_login((string)($_POST['email'] ?? ''), (string)($_POST['pw'] ?? ''));
        if (is_array($res)) {
            login_session($res);
            redirect('./');
        }
        flash($res);
        $_SESSION['last_email'] = substr(trim((string)($_POST['email'] ?? '')), 0, 200);
        redirect('./');
    }
    page('Anmelden', '<h1>Anmelden</h1><p class="mut">Nur für berechtigte Mitarbeiter.</p>
<form method="post" action="./?a=login">' . csrf_field() . '
<label>E-Mail-Adresse<input name="email" type="email" required autofocus autocomplete="username" value="' . e($_SESSION['last_email'] ?? '') . '"></label>
<label>Passwort <span style="font-size:13px">– beim ersten Mal das vorläufige Passwort</span><input name="pw" type="password" required autocomplete="current-password"></label>
<button class="p">Anmelden</button></form>
<p class="mut" style="margin-top:16px"><b>Zum ersten Mal hier?</b> Melde dich mit deiner E-Mail-Adresse und dem vorläufigen Passwort an, das du bekommen hast. Danach legst du dein eigenes Passwort fest.</p>
<p class="mut" style="margin-top:16px">Passwort vergessen? Bitte bei der Geschäftsführung bzw. dem Administrator melden.</p>');
}

/* ---------- Passwort aendern (Pflicht nach Erstanmeldung/Zuruecksetzen) ---------- */
if ($a === 'account' || (int)$user['must_change'] === 1) {
    if ($post && $a === 'account') {
        $old = (string)($_POST['old'] ?? '');
        $pw = (string)($_POST['pw'] ?? '');
        $pw2 = (string)($_POST['pw2'] ?? '');
        $st = db()->prepare('SELECT pass_hash FROM users WHERE id = ?');
        $st->execute([$user['id']]);
        $hash = (string)$st->fetchColumn();
        $mustNow = (int)$user['must_change'] === 1;
        if (!$mustNow && !password_verify($old, $hash)) {
            flash('Das bisherige Passwort ist falsch.');
        } elseif ($pw !== $pw2) {
            flash('Die beiden neuen Passwörter stimmen nicht überein.');
        } elseif (password_verify($pw, $hash)) {
            flash('Das neue Passwort muss sich vom bisherigen unterscheiden.');
        } elseif ($p = password_problem($pw)) {
            flash($p);
        } else {
            db()->prepare('UPDATE users SET pass_hash = ?, must_change = 0, pw_version = pw_version + 1 WHERE id = ?')
                ->execute([password_hash($pw, PASSWORD_DEFAULT), $user['id']]);
            audit((int)$user['id'], 'password_changed');
            $st = db()->prepare('SELECT * FROM users WHERE id = ?');
            $st->execute([$user['id']]);
            login_session($st->fetch());
            flash('Passwort geändert.', 'ok');
            redirect('./');
        }
        redirect('./?a=account');
    }
    $must = (int)$user['must_change'] === 1;
    page('Passwort', '<h1>' . ($must ? 'Neues Passwort festlegen' : 'Passwort ändern') . '</h1>
<p class="mut">' . ($must ? 'Willkommen, ' . e(explode(' ', $user['name'])[0]) . '! Du bist mit dem vorläufigen Passwort angemeldet. Lege jetzt dein eigenes Passwort fest – das vorläufige gilt danach nicht mehr.' : 'Angemeldet als ' . e($user['email'])) . '</p>
<form method="post" action="./?a=account">' . csrf_field() . '
' . ($must ? '' : '<label>Bisheriges Passwort<input name="old" type="password" required autocomplete="current-password"></label>') . '
<label>Neues Passwort (mind. ' . MIN_PASSWORD_LENGTH . ' Zeichen, Buchstaben und Ziffern)<input name="pw" type="password" required minlength="' . MIN_PASSWORD_LENGTH . '" autocomplete="new-password"></label>
<label>Neues Passwort wiederholen<input name="pw2" type="password" required autocomplete="new-password"></label>
<button class="p">Speichern</button></form>' . ($must ? '' : '<p style="margin-top:14px"><a class="btn s" href="./">← Zurück zum ERP</a></p>'));
}

/* ---------- Benutzerverwaltung (nur Admin) ---------- */
if ($a === 'users') {
    if ($user['role'] !== 'admin') {
        http_response_code(403);
        page('Kein Zugriff', '<h1>Kein Zugriff</h1><p>Nur Administratoren können Benutzer verwalten.</p><a class="btn" href="./">Zurück</a>');
    }
    require __DIR__ . '/lib/users.php';
    exit;
}

/* ---------- Die App selbst ---------- */
$html = file_get_contents(__DIR__ . '/app/ui.html');
$boot = '<meta name="robots" content="noindex, nofollow"><script>window.ERP_USER=' . json_encode([
    'name' => $user['name'],
    'email' => $user['email'],
    'role' => $user['role'],
    'csrf' => csrf_token(),
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) . ';</script>';
echo str_replace('</head>', $boot . '</head>', $html);
