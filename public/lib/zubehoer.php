<?php
declare(strict_types=1);
/**
 * Zubehör (z. B. Schrauben) mit festem Verkaufspreis je Einheit – ohne Holz-Aufschlag – und Produktbeschreibungen (DE/EN/IT).
 * EK nur für die Geschäftsführung (wie bei den Holzpreisen). Bilder liegen außerhalb des Web-Ordners.
 *
 * Beschreibungen je Produktlinie (Holzart|Ausführung). „*|karbonisiert“ = Vorlage für alle karbonisierten Linien;
 * bei den veredelten gilt ein Text für alle Farben – Farbe und Profil stehen im Produktnamen.
 */

const SPRACHEN = ['DE', 'EN', 'IT'];

function ensure_zubehoer_schema(): void
{
    $pdo = db();
    $pdo->exec("CREATE TABLE IF NOT EXISTS zubehoer (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, einheit TEXT NOT NULL DEFAULT 'Stk',
        vk REAL NOT NULL DEFAULT 0, ek REAL, farben TEXT NOT NULL DEFAULT '', groessen TEXT NOT NULL DEFAULT '', bild TEXT, aktiv INTEGER NOT NULL DEFAULT 1,
        sort INTEGER NOT NULL DEFAULT 0, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, created_by INTEGER, updated_at TEXT, updated_by INTEGER, deleted_at TEXT)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS produkt_texte (schluessel TEXT NOT NULL, sprache TEXT NOT NULL, text TEXT NOT NULL DEFAULT '',
        updated_at TEXT, updated_by INTEGER, PRIMARY KEY (schluessel, sprache))");
    // Startwerte (einmalig): Schraube KKT COLOR ohne EK – den trägt die GF selbst ein; Vorlage-Text für karbonisierte Linien (von Hans)
    if ((int)$pdo->query('SELECT COUNT(*) FROM zubehoer')->fetchColumn() === 0) {
        $pdo->prepare("INSERT INTO zubehoer (name, einheit, vk, farben, groessen, sort) VALUES (?, ?, ?, ?, ?, 1)")
            ->execute(['KKT COLOR – verdeckte Schraube mit Kegelkopf', 'Pkg. à 20 Stk', 65.0, 'Schwarz, Grau, Grün, Bronze, Gold', '50 mm, 60 mm']);
        $pdo->prepare("INSERT OR IGNORE INTO produkt_texte (schluessel, sprache, text) VALUES ('*|karbonisiert', 'DE', ?)")
            ->execute(['Traditionelle vertikale DEEP CHARRED® Yaki-Sugi-Brennmethode, Holzkonservierung mittels reiner Flamme ohne fossile Brennstoffe, Holzfeuchte ca. 15 %, klimatische Anpassung bauseits. Inklusive „performance protective Sealer“ (gehärtete Oberfläche).']);
    }
}

function zubehoer_liste(bool $gf): array
{
    return array_map(function ($r) use ($gf) {
        $z = ['id' => (int)$r['id'], 'name' => $r['name'], 'einheit' => $r['einheit'], 'vk' => (float)$r['vk'],
            'farben' => array_values(array_filter(array_map('trim', explode(',', (string)$r['farben'])))),
            'groessen' => array_values(array_filter(array_map('trim', explode(',', (string)$r['groessen'])))),
            'bild' => (bool)$r['bild'], 'aktiv' => (bool)$r['aktiv']];
        if ($gf) {
            $z['ek'] = $r['ek'] !== null ? (float)$r['ek'] : null;
        }
        return $z;
    }, db()->query('SELECT * FROM zubehoer WHERE deleted_at IS NULL ORDER BY sort, name')->fetchAll());
}

function zubehoer_holen(int $id): ?array
{
    $st = db()->prepare('SELECT * FROM zubehoer WHERE id = ? AND deleted_at IS NULL');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

function zubehoer_speichern(array $in, int $uid): array
{
    $name = trim(mb_substr((string)($in['name'] ?? ''), 0, 150));
    if ($name === '') {
        throw new InputError('Bitte einen Namen angeben.');
    }
    $vk = round((float)str_replace(',', '.', (string)($in['vk'] ?? 0)), 2);
    if ($vk <= 0) {
        throw new InputError('Bitte den Verkaufspreis netto angeben.');
    }
    $ekRaw = trim(str_replace(',', '.', (string)($in['ek'] ?? '')));
    $ek = $ekRaw === '' ? null : round((float)$ekRaw, 2);
    $liste = fn($v) => implode(', ', array_slice(array_values(array_filter(array_map(fn($x) => trim(mb_substr($x, 0, 30)), explode(',', (string)$v)))), 0, 20));
    $row = [$name, trim(mb_substr((string)($in['einheit'] ?? 'Stk'), 0, 30)) ?: 'Stk', $vk, $ek, $liste($in['farben'] ?? ''), $liste($in['groessen'] ?? ''), empty($in['aktiv']) ? 0 : 1];
    $pdo = db();
    $id = (int)($in['id'] ?? 0);
    if ($id > 0) {
        $pdo->prepare('UPDATE zubehoer SET name = ?, einheit = ?, vk = ?, ek = ?, farben = ?, groessen = ?, aktiv = ?, updated_at = CURRENT_TIMESTAMP, updated_by = ? WHERE id = ?')
            ->execute([...$row, $uid, $id]);
    } else {
        $pdo->prepare('INSERT INTO zubehoer (name, einheit, vk, ek, farben, groessen, aktiv, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')->execute([...$row, $uid]);
        $id = (int)$pdo->lastInsertId();
    }
    audit($uid, 'zubehoer_save', $name);
    return ['id' => $id];
}

function zubehoer_bild_upload(int $id, array $file, int $uid): array
{
    $z = zubehoer_holen($id) ?? throw new InputError('Zubehör nicht gefunden.');
    if (($file['error'] ?? 1) !== UPLOAD_ERR_OK || ($file['size'] ?? 0) > 8_000_000) {
        throw new InputError('Bild bitte als JPG, PNG oder WebP, höchstens 8 MB.');
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']) ?: '';
    $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$mime] ?? null;
    if (!$ext) {
        throw new InputError('Bild bitte als JPG, PNG oder WebP.');
    }
    $name = 'zubehoer-' . $id . '-' . bin2hex(random_bytes(4)) . '.' . $ext;
    if (!move_uploaded_file($file['tmp_name'], upload_dir() . '/' . $name)) {
        throw new InputError('Bild konnte nicht gespeichert werden.');
    }
    if ($z['bild'] && is_file(upload_dir() . '/' . $z['bild'])) {
        @unlink(upload_dir() . '/' . $z['bild']);
    }
    db()->prepare('UPDATE zubehoer SET bild = ?, updated_at = CURRENT_TIMESTAMP, updated_by = ? WHERE id = ?')->execute([$name, $uid, $id]);
    return ['ok' => true];
}

/** Bild ausliefern (Produktbild – keine vertraulichen Daten) */
function zubehoer_bild_senden(int $id): never
{
    $z = zubehoer_holen($id);
    $f = $z && $z['bild'] ? upload_dir() . '/' . basename((string)$z['bild']) : '';
    if (!$f || !is_file($f)) {
        http_response_code(404);
        exit;
    }
    $ext = strtolower(pathinfo($f, PATHINFO_EXTENSION));
    header('Content-Type: ' . (['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'][$ext] ?? 'application/octet-stream'));
    header('Cache-Control: private, max-age=3600');
    header('X-Content-Type-Options: nosniff');
    readfile($f);
    exit;
}

/* ---------- Produktbeschreibungen ---------- */
function texte_liste(): array
{
    $out = [];
    foreach (db()->query('SELECT schluessel, sprache, text FROM produkt_texte')->fetchAll() as $r) {
        $out[$r['schluessel']][$r['sprache']] = $r['text'];
    }
    return $out;
}

function texte_speichern(array $in, int $uid): array
{
    $key = trim(mb_substr((string)($in['schluessel'] ?? ''), 0, 120));
    if ($key === '' || !preg_match('/^(\*|[^|]{1,60})\|[^|]{1,60}$|^zb:\d+$/u', $key)) {
        throw new InputError('Ungültige Produktlinie.');
    }
    $pdo = db();
    foreach (SPRACHEN as $sp) {
        if (!array_key_exists($sp, (array)($in['texte'] ?? []))) {
            continue;
        }
        $t = trim(mb_substr(str_replace("\r", '', (string)$in['texte'][$sp]), 0, 4000));
        if ($t === '') {
            $pdo->prepare('DELETE FROM produkt_texte WHERE schluessel = ? AND sprache = ?')->execute([$key, $sp]);
        } else {
            $pdo->prepare('INSERT INTO produkt_texte (schluessel, sprache, text, updated_at, updated_by) VALUES (?, ?, ?, CURRENT_TIMESTAMP, ?)
                ON CONFLICT(schluessel, sprache) DO UPDATE SET text = excluded.text, updated_at = excluded.updated_at, updated_by = excluded.updated_by')
                ->execute([$key, $sp, $t, $uid]);
        }
    }
    audit($uid, 'produkttext', $key);
    return ['ok' => true, 'texte' => texte_liste()];
}

/** Text zu einer Produktfamilie (Code) in der Sprache des Kunden – Rückfall: Vorlage der Ausführung, dann Deutsch */
function produkt_text(string $familie, string $sprache, ?array $texte = null): string
{
    static $fam = null;
    $texte ??= texte_liste();
    if ($fam === null) {
        $fam = [];
        foreach (db()->query('SELECT code, holz, ausfuehrung FROM produktfamilien WHERE deleted_at IS NULL')->fetchAll() as $f) {
            $fam[$f['code']] = $f;
        }
    }
    $f = $fam[$familie] ?? null;
    if (!$f) {
        return '';
    }
    $sp = in_array(strtoupper($sprache), SPRACHEN, true) ? strtoupper($sprache) : 'DE';
    foreach ([$f['holz'] . '|' . $f['ausfuehrung'], '*|' . $f['ausfuehrung']] as $key) {
        foreach (array_unique([$sp, 'DE']) as $s) {
            if (trim((string)($texte[$key][$s] ?? '')) !== '') {
                return (string)$texte[$key][$s];
            }
        }
    }
    return '';
}
