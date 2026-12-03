<?php
declare(strict_types=1);
/** JSON-Schnittstelle fuer das Interface. Nur fuer angemeldete Benutzer. */

require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/data.php';
require __DIR__ . '/lib/kalkulation.php';

boot();

function out(mixed $data, int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

$user = current_user();
if (!$user) {
    out(['error' => 'Nicht angemeldet.', 'login' => true], 401);
}
if ((int)$user['must_change'] === 1) {
    out(['error' => 'Bitte zuerst ein eigenes Passwort festlegen.', 'login' => true], 403);
}

ensure_kalk_schema();
ensure_schema();
daily_backup();

$a = (string)($_GET['a'] ?? '');
$uid = (int)$user['id'];
$gf = $user['role'] === 'admin'; // Geschaeftsfuehrung: sieht EK, Faktoren, DB (SEC-02)

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if ($a === 'all') {
        out(load_all($gf));
    }
    if ($a === 'katalog') {
        out(katalog($gf));
    }
    if ($a === 'settings') {
        out(load_settings() ?? new stdClass());
    }
    if ($a === 'file') {
        send_file((int)($_GET['id'] ?? 0));
    }
    out(['error' => 'Unbekannte Aktion.'], 404);
}

// Schreibzugriffe: nur mit gueltigem CSRF-Token und von derselben Seite
$token = (string)($_SERVER['HTTP_X_CSRF'] ?? '');
if ($token === '' || !hash_equals(csrf_token(), $token)) {
    out(['error' => 'Sitzung abgelaufen. Bitte Seite neu laden.', 'login' => true], 403);
}

try {
    switch ($a) {
        case 'save':
            $in = json_decode((string)file_get_contents('php://input'), true);
            if (!is_array($in)) {
                out(['error' => 'Ungültige Daten.'], 400);
            }
            $id = save_record((string)($_GET['t'] ?? ''), $in, $uid);
            out(['id' => $id]);
        case 'delete':
            delete_record((string)($_GET['t'] ?? ''), (int)($_GET['id'] ?? 0), $uid);
            out(['ok' => true]);
        case 'settings':
            if ($user['role'] !== 'admin') {
                out(['error' => 'Nur Administratoren können Einstellungen ändern.'], 403);
            }
            save_settings((string)file_get_contents('php://input'), $uid);
            out(['ok' => true]);
        case 'calc':
            $in = json_decode((string)file_get_contents('php://input'), true);
            out(kalkulieren(is_array($in) ? $in : [], $gf));
        case 'familie_save':
            if (!$gf) {
                out(['error' => 'Nur die Geschäftsführung darf den Produktstamm ändern.'], 403);
            }
            familie_save(json_decode((string)file_get_contents('php://input'), true) ?: [], $uid);
            out(['ok' => true]);
        case 'preise_import':
        case 'preis_save':
        case 'preis_delete':
            if (!$gf) {
                out(['error' => 'Nur die Geschäftsführung darf Einkaufspreise bearbeiten.'], 403);
            }
            if ($a === 'preise_import') {
                out(preise_import((string)file_get_contents('php://input'), $uid));
            }
            if ($a === 'preis_delete') {
                db()->prepare('UPDATE preise SET deleted_at = CURRENT_TIMESTAMP, updated_by = ? WHERE id = ?')->execute([$uid, (int)($_GET['id'] ?? 0)]);
                audit($uid, 'preis_delete', (string)(int)($_GET['id'] ?? 0));
                out(['ok' => true]);
            }
            $in = json_decode((string)file_get_contents('php://input'), true) ?: [];
            $line = implode(';', [$in['holz'] ?? '', $in['profil'] ?? '', $in['seite'] ?? '', $in['ausfuehrung'] ?? '', (string)(int)($in['breite'] ?? 0),
                (string)(int)($in['staerke'] ?? 0), (string)($in['ek_lfm'] ?? ''), (string)($in['gueltig_ab'] ?? ''), 'manuell']);
            $r = preise_import($line, $uid);
            if (!$r['importiert']) {
                out(['error' => 'Nicht gespeichert: ' . ($r['uebersprungen'][0] ?? 'ungültig')], 422);
            }
            out($r);
        case 'upload':
            out(store_upload((string)($_POST['entity'] ?? ''), (int)($_POST['entity_id'] ?? 0), $_FILES['file'] ?? [], $uid));
        default:
            out(['error' => 'Unbekannte Aktion.'], 404);
    }
} catch (InputError $e) {
    out(['error' => $e->getMessage()], 422);
} catch (Throwable $e) {
    error_log('ERP-Fehler: ' . $e->getMessage());
    out(['error' => 'Interner Fehler. Bitte erneut versuchen.'], 500);
}
