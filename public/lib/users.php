<?php
declare(strict_types=1);
/** Benutzerverwaltung – wird nur von index.php fuer Administratoren eingebunden. */

/** @var array $user */
$post = $_SERVER['REQUEST_METHOD'] === 'POST';

function temp_password(): string
{
    $a = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $s = '';
    for ($i = 0; $i < 12; $i++) {
        $s .= $a[random_int(0, strlen($a) - 1)];
    }
    return $s . random_int(10, 99);
}

if ($post) {
    $do = (string)($_POST['do'] ?? '');
    $id = (int)($_POST['id'] ?? 0);
    $self = $id === (int)$user['id'];

    if ($do === 'create') {
        $name = trim((string)($_POST['name'] ?? ''));
        $email = trim((string)($_POST['email'] ?? ''));
        $role = ($_POST['role'] ?? '') === 'admin' ? 'admin' : 'mitarbeiter';
        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            flash('Bitte Name und eine gültige E-Mail-Adresse angeben.');
        } else {
            $st = db()->prepare('SELECT COUNT(*) FROM users WHERE email = ?');
            $st->execute([$email]);
            if ((int)$st->fetchColumn() > 0) {
                flash('Diese E-Mail-Adresse ist bereits vergeben.');
            } else {
                $tmp = temp_password();
                db()->prepare('INSERT INTO users (name, email, pass_hash, role, must_change) VALUES (?, ?, ?, ?, 1)')
                    ->execute([$name, $email, password_hash($tmp, PASSWORD_DEFAULT), $role]);
                audit((int)$user['id'], 'user_created', $email);
                $_SESSION['show_pw'] = [$email, $tmp];
            }
        }
    } elseif ($do === 'reset' && $id) {
        $tmp = temp_password();
        db()->prepare('UPDATE users SET pass_hash = ?, must_change = 1, pw_version = pw_version + 1 WHERE id = ?')
            ->execute([password_hash($tmp, PASSWORD_DEFAULT), $id]);
        $st = db()->prepare('SELECT email FROM users WHERE id = ?');
        $st->execute([$id]);
        $email = (string)$st->fetchColumn();
        audit((int)$user['id'], 'password_reset', $email);
        if ($self) {
            flash('Eigenes Passwort bitte über „Passwort ändern“ setzen.');
        } else {
            $_SESSION['show_pw'] = [$email, $tmp];
        }
    } elseif ($do === 'toggle' && $id && !$self) {
        db()->prepare('UPDATE users SET active = 1 - active, pw_version = pw_version + 1 WHERE id = ?')->execute([$id]);
        audit((int)$user['id'], 'user_toggled', (string)$id);
        flash('Status geändert.', 'ok');
    } elseif ($do === 'role' && $id && !$self) {
        $role = ($_POST['role'] ?? '') === 'admin' ? 'admin' : 'mitarbeiter';
        db()->prepare('UPDATE users SET role = ? WHERE id = ?')->execute([$role, $id]);
        audit((int)$user['id'], 'role_changed', $id . ':' . $role);
        flash('Rolle geändert.', 'ok');
    } elseif ($self && in_array($do, ['toggle', 'role'], true)) {
        flash('Deinen eigenen Zugang kannst du hier nicht sperren oder herabstufen.');
    }
    redirect('./?a=users');
}

$show = $_SESSION['show_pw'] ?? null;
unset($_SESSION['show_pw']);
$box = '';
if ($show) {
    $proto = is_https() ? 'https://' : 'http://';
    $url = $proto . ($_SERVER['HTTP_HOST'] ?? '') . strtok((string)($_SERVER['REQUEST_URI'] ?? '/'), '?');
    $text = "Dein Zugang zum BRM-ERP\n\nAdresse: $url\nE-Mail: {$show[0]}\nVorläufiges Passwort: {$show[1]}\n\nBeim ersten Anmelden legst du dein eigenes Passwort fest.";
    $box = '<div class="msg ok" style="margin-bottom:16px"><b>Zugang erstellt. Diese Daten gibst du der Person weiter:</b>
<pre id="cred" style="font-family:ui-monospace,monospace;font-size:15px;white-space:pre-wrap;margin:10px 0;padding:10px;background:var(--card);border-radius:8px">' . e($text) . '</pre>
<button type="button" class="s" id="copy">Kopieren</button> <span class="mut">Am besten persönlich, per Telefon oder SMS – nicht per E-Mail. Das vorläufige Passwort wird nur jetzt angezeigt.</span></div>
<script>document.getElementById("copy").onclick=async function(){try{await navigator.clipboard.writeText(document.getElementById("cred").textContent);this.textContent="Kopiert ✓"}catch(e){this.textContent="Bitte markieren und kopieren"}}</script>';
}

$rows = '';
foreach (db()->query('SELECT * FROM users ORDER BY active DESC, name') as $u) {
    $self = (int)$u['id'] === (int)$user['id'];
    $id = (int)$u['id'];
    $f = fn(string $do, string $label, string $extra = '') => '<form method="post" action="./?a=users" style="display:inline">' . csrf_field()
        . '<input type="hidden" name="do" value="' . $do . '"><input type="hidden" name="id" value="' . $id . '">' . $extra
        . '<button class="s">' . $label . '</button></form>';
    $rows .= '<tr><td><b>' . e($u['name']) . '</b>' . ($self ? ' <span class="mut">(du)</span>' : '') . '<div class="mut">' . e($u['email']) . '</div></td>'
        . '<td><span class="tag">' . ($u['role'] === 'admin' ? 'Administrator' : 'Mitarbeiter') . '</span></td>'
        . '<td>' . ((int)$u['active'] ? ((int)$u['must_change'] ? '<span class="tag">wartet auf 1. Anmeldung</span>' : '<span class="tag">aktiv</span>') : '<span class="tag off">gesperrt</span>') . '</td>'
        . '<td class="mut">' . e($u['last_login'] ? date('d.m.Y H:i', strtotime($u['last_login'] . ' UTC')) : '–') . '</td>'
        . '<td><div class="row">' . ($self ? '' : $f('reset', 'Neues Passwort') . $f('toggle', (int)$u['active'] ? 'Sperren' : 'Entsperren')
            . $f('role', $u['role'] === 'admin' ? 'Zu Mitarbeiter' : 'Zu Admin', '<input type="hidden" name="role" value="' . ($u['role'] === 'admin' ? 'mitarbeiter' : 'admin') . '">')) . '</div></td></tr>';
}

page('Benutzer', '<div class="top"><h1>Benutzer</h1><div class="row"><a class="btn s" href="./?a=account">Mein Passwort</a><a class="btn s" href="./">← Zum ERP</a></div></div>' . $box . '
<div class="scroll"><table><thead><tr><th>Name</th><th>Rolle</th><th>Status</th><th>Letzte Anmeldung</th><th></th></tr></thead><tbody>' . $rows . '</tbody></table></div>
<h2 style="font-size:19px;margin:24px 0 10px">Neuen Zugang anlegen</h2>
<form method="post" action="./?a=users">' . csrf_field() . '<input type="hidden" name="do" value="create">
<div class="grid"><label>Name<input name="name" required></label><label>E-Mail-Adresse<input name="email" type="email" required></label>
<label>Rolle<select name="role"><option value="mitarbeiter">Mitarbeiter</option><option value="admin">Administrator</option></select></label></div>
<button class="s" style="background:var(--pink);border-color:var(--pink);color:#fff">Zugang anlegen</button></form>
<p class="mut" style="margin-top:12px">Das System erzeugt ein vorläufiges Passwort, das nur einmal angezeigt wird. Gesperrte Personen werden sofort abgemeldet.</p>', true);
