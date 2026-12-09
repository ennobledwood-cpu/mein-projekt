<?php
declare(strict_types=1);
/**
 * Unterlagen-Bibliothek: Montagehinweise, Datenblätter, Pflegeanleitungen, Prospekte – einmal zentral hochladen,
 * beim Kunden nur noch anhaken. Je Holzart oder allgemein. Dateien liegen außerhalb des Web-Ordners.
 * Gehört zu den Stammdaten (bleibt beim „Testdaten löschen“ erhalten).
 */

const UNTERLAGEN_ARTEN = ['Montagehinweise', 'Datenblatt', 'Pflegeanleitung', 'Prospekt', 'Zertifikat', 'Sonstiges'];

function ensure_unterlagen_schema(): void
{
    db()->exec("CREATE TABLE IF NOT EXISTS unterlagen (id INTEGER PRIMARY KEY AUTOINCREMENT, titel TEXT NOT NULL, art TEXT NOT NULL DEFAULT 'Sonstiges',
        holz TEXT NOT NULL DEFAULT '', datei TEXT NOT NULL, name TEXT NOT NULL DEFAULT '', mime TEXT NOT NULL DEFAULT '', size INTEGER NOT NULL DEFAULT 0,
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, created_by INTEGER, deleted_at TEXT)");
}

function unterlagen_liste(): array
{
    return array_map(fn($r) => ['id' => (int)$r['id'], 'titel' => $r['titel'], 'art' => $r['art'], 'holz' => $r['holz'], 'name' => $r['name'],
        'size' => (int)$r['size'], 'am' => $r['created_at']],
        db()->query('SELECT * FROM unterlagen WHERE deleted_at IS NULL ORDER BY art, holz, titel')->fetchAll());
}

function unterlage_upload(array $in, array $file, int $uid): array
{
    $titel = trim(mb_substr((string)($in['titel'] ?? ''), 0, 150));
    $art = in_array($in['art'] ?? '', UNTERLAGEN_ARTEN, true) ? $in['art'] : 'Sonstiges';
    $holz = trim(mb_substr((string)($in['holz'] ?? ''), 0, 60));
    if (($file['error'] ?? 1) !== UPLOAD_ERR_OK || ($file['size'] ?? 0) > 25_000_000) {
        throw new InputError('Bitte eine Datei wählen (PDF, Bild oder Word, höchstens 25 MB).');
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']) ?: '';
    $ext = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx', 'application/msword' => 'doc'][$mime] ?? null;
    if (!$ext) {
        throw new InputError('Erlaubt sind PDF, Bilder (JPG, PNG, WebP) und Word-Dateien.');
    }
    $orig = preg_replace('/[^\p{L}\p{N} ._-]/u', '', basename((string)($file['name'] ?? ''))) ?: 'Unterlage.' . $ext;
    if ($titel === '') {
        $titel = pathinfo($orig, PATHINFO_FILENAME);
    }
    $name = 'unterlage-' . bin2hex(random_bytes(8)) . '.' . $ext;
    if (!move_uploaded_file($file['tmp_name'], upload_dir() . '/' . $name)) {
        throw new InputError('Datei konnte nicht gespeichert werden.');
    }
    db()->prepare('INSERT INTO unterlagen (titel, art, holz, datei, name, mime, size, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$titel, $art, $holz, $name, $orig, $mime, (int)$file['size'], $uid]);
    audit($uid, 'unterlage_upload', $titel);
    return ['id' => (int)db()->lastInsertId()];
}

/** Aus der Bibliothek nehmen (bleibt als gelöscht markiert in der Datenbank) */
function unterlage_entfernen(int $id, int $uid): array
{
    db()->prepare('UPDATE unterlagen SET deleted_at = CURRENT_TIMESTAMP WHERE id = ?')->execute([$id]);
    audit($uid, 'unterlage_entfernt', (string)$id);
    return ['ok' => true];
}

function unterlage_senden(int $id): never
{
    $st = db()->prepare('SELECT * FROM unterlagen WHERE id = ? AND deleted_at IS NULL');
    $st->execute([$id]);
    $u = $st->fetch();
    $f = $u ? upload_dir() . '/' . basename((string)$u['datei']) : '';
    if (!$f || !is_file($f)) {
        http_response_code(404);
        exit;
    }
    header('Content-Type: ' . ($u['mime'] ?: 'application/octet-stream'));
    header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode((string)$u['name']));
    header('Content-Length: ' . filesize($f));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    readfile($f);
    exit;
}
