<?php
declare(strict_types=1);
/**
 * Produktstamm und Verkaufskalkulation ENNOBLED (Pflichtenheft V1.1: PROD-06/07, WOOD-02/03, PRICE-06/07/08, PRICE-02).
 * Einkaufspreise liegen ausschliesslich in der Datenbank (Tabelle preise), nie im Programmcode.
 */

const PROFILE = [
    'SH' => ['Glattkant', 'Square edge'],
    'RH' => ['Rhombus, 60°', 'Rhombus profile 60°'],
    'UYS' => ['Wechselfalz, gerade', 'Straight shiplap'],
    'UYV' => ['Wechselfalz, abgeschrägt', 'Bevelled shiplap'],
    'UTS' => ['Nut und Feder, gerade', 'Straight tongue & groove'],
    'UTSH' => ['Nut und Feder, verdeckte Verschraubung', 'Straight tongue & groove, concealed fixing'],
    'UTV' => ['Nut und Feder, abgeschrägt', 'Bevelled tongue & groove'],
    'UTVH' => ['Abgeschrägt, verdeckte Verschraubung', 'Bevelled tongue & groove, concealed fixing'],
    'SP' => ['Sonderprofil', 'Custom profile'],
];
const AUSFUEHRUNGEN = ['karbonisiert', 'gebürstet + Öl'];
const KUNDENGRUPPEN = ['Privat' => 0.0, 'Handwerker / Zimmerer' => 0.075, 'Großhandel' => 0.125];   // Händler 12,5 % (Dez. 2026)
const PROFILAUFSCHLAG = 3.90;   // €/m² netto für Nicht-SH-Standardprofil, nach Rabatt (PRICE-07)
const MINDEST_DB = 20.00;       // €/m² Brettmaß, unantastbar (PRICE-02)
const LISTEN_FAKTOR = 2.00;     // Listenpreis = Verkaufspreis bei 100–199 m² (Privat)

/**
 * SH-Basis €/m² für die Verkaufsrechnung. Normal: SH-EK ÷ Breite (dann × Mengenfaktor = Marge).
 * Hat die GF für diese Ausführung einen eigenen Listenpreis (vk_lfm) festgelegt, wird die Basis so gesetzt,
 * dass bei Faktor 2,00 genau dieser Preis herauskommt – Mengenstaffel, Rabatte und Profilaufschlag wirken darauf wie gewohnt.
 */
/** Aufschlag je Holzart in % auf den Einkauf beim Listenpreis (100 % = Faktor 2,00 = Standard). */
function margen(): array
{
    static $m = null;
    if ($m === null) {
        $m = [];
        foreach (db()->query('SELECT holz, aufschlag_pct FROM marge_holz')->fetchAll() as $r) {
            $m[$r['holz']] = (float)$r['aufschlag_pct'];
        }
    }
    return $m;
}

/** Verhältnis Holzart-Faktor zu Standardfaktor 2,00 – damit skaliert die ganze Mengenstaffel mit. */
function marge_skala(string $holz): float
{
    $pct = margen()[$holz] ?? null;
    return $pct === null ? 1.0 : max(0.1, (1 + $pct / 100) / LISTEN_FAKTOR);
}

function margen_save(array $in, int $uid): array
{
    $pdo = db();
    $holzarten = array_unique(array_column($pdo->query('SELECT holz FROM produktfamilien WHERE deleted_at IS NULL')->fetchAll(), 'holz'));
    $set = $pdo->prepare('INSERT INTO marge_holz (holz, aufschlag_pct, updated_by, updated_at) VALUES (?, ?, ?, CURRENT_TIMESTAMP)
        ON CONFLICT(holz) DO UPDATE SET aufschlag_pct = excluded.aufschlag_pct, updated_by = excluded.updated_by, updated_at = CURRENT_TIMESTAMP');
    $del = $pdo->prepare('DELETE FROM marge_holz WHERE holz = ?');
    foreach ($in as $holz => $v) {
        if (!in_array($holz, $holzarten, true)) {
            continue;
        }
        $v = trim(str_replace(',', '.', (string)$v));
        if ($v === '') {
            $del->execute([$holz]);
        } elseif (is_numeric($v) && (float)$v > 0 && (float)$v <= 1000) {
            $set->execute([$holz, round((float)$v, 2), $uid]);
        } else {
            throw new InputError("Aufschlag für {$holz} bitte als Prozentzahl über 0 eingeben.");
        }
        audit($uid, 'marge_holz', $holz . ': ' . ($v === '' ? 'Standard' : $v . ' %'));
    }
    return ['ok' => true, 'margen' => (object)array_map('floatval', array_column($pdo->query('SELECT holz, aufschlag_pct FROM marge_holz')->fetchAll(), 'aufschlag_pct', 'holz'))];
}

function vk_basis(?array $ekSh, ?array $ek, int $breite, float $aufschlag): ?float
{
    $b = $breite / 1000;
    if ($b <= 0) {
        return null;
    }
    $eigen = isset($ek['vk_lfm']) ? (float)$ek['vk_lfm'] : 0.0;
    if ($eigen > 0) {
        $x = ($eigen / $b - $aufschlag) / LISTEN_FAKTOR;
        if ($x > 0) {
            return $x;
        }
    }
    return $ekSh ? (float)$ekSh['ek_lfm'] / $b * marge_skala((string)($ekSh['holz'] ?? $ek['holz'] ?? '')) : null;
}

/** Mengenstaffel über die gesamte gemeinsam bestellte Projekt-Holzfläche (Brettmaß). null = individuell (GF). */
function staffel_faktor(float $m2): ?float
{
    if ($m2 < 25) {
        return 0.0;           // kein Projektgeschäft
    }
    if ($m2 < 50) return 2.20;
    if ($m2 < 100) return 2.10;
    if ($m2 < 200) return 2.00;
    if ($m2 < 300) return 1.88;
    if ($m2 < 500) return 1.80;
    if (abs($m2 - 500) < 0.0001) return 1.75;
    return null;              // > 500 m²: individuell durch GF
}

function ensure_kalk_schema(): void
{
    $pdo = db();
    $has = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='preise'")->fetchColumn();
    if ($has) {
        kalk_upgrade($pdo);
        preislisten_upgrade($pdo);
        vk_upgrade($pdo);
        return;
    }
    $meta = 'created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT, created_by INTEGER, updated_by INTEGER, deleted_at TEXT';
    $pdo->beginTransaction();
    $pdo->exec("CREATE TABLE produktfamilien (id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT NOT NULL UNIQUE, name TEXT NOT NULL, holz TEXT NOT NULL,
        ausfuehrung TEXT NOT NULL, oberflaeche TEXT, kategorie TEXT, laengen TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'bestätigt', aktiv INTEGER NOT NULL DEFAULT 1, notiz TEXT, $meta)");
    $pdo->exec("CREATE TABLE preise (id INTEGER PRIMARY KEY AUTOINCREMENT, holz TEXT NOT NULL, profil TEXT NOT NULL, seite TEXT NOT NULL, ausfuehrung TEXT NOT NULL,
        breite INTEGER NOT NULL, staerke INTEGER NOT NULL, ek_lfm REAL NOT NULL, gueltig_ab TEXT NOT NULL, lieferant TEXT NOT NULL DEFAULT 'EN Wood', quelle TEXT, $meta)");
    $pdo->exec('CREATE INDEX idx_preise_key ON preise(holz, profil, seite, ausfuehrung, breite, staerke, gueltig_ab)');
    $ff = '3000,4000,5000';
    $kb = '3000,3600,4200,4800,5400';
    $fam = [
        ['KHFDCH', 'Karbonisierte Fichte', 'Fichte', 'karbonisiert', '', 'Standard', $ff, 'bestätigt'],
        ['KHLDC', 'Karbonisierte Lärche', 'Lärche', 'karbonisiert', '', 'Premium', $ff, 'bestätigt'],
        ['KCHDC', 'Karbonisiertes Kebony Character', 'Kebony Character', 'karbonisiert', '', 'Premium', $kb, 'bestätigt'],
        ['KKDC', 'Karbonisiertes Kebony Clear', 'Kebony Clear', 'karbonisiert', '', 'Exclusive', $kb, 'bestätigt'],
        ['KADC', 'Karbonisiertes Accoya', 'Accoya', 'karbonisiert', '', 'Exclusive', $kb, 'Kürzelvorschlag'],
        ['KACDC', 'Karbonisiertes Accoya Character', 'Accoya Character', 'karbonisiert', '', 'Exclusive', $kb, 'Kürzelvorschlag'],
    ];
    foreach (['SB' => 'Sunburned', 'SG' => 'Summer Grey', 'WG' => 'Winter Grey', 'MB' => 'Modern Brown', 'GB' => 'Great Black'] as $k => $n) {
        $fam[] = ["KVF-$k", "Veredelte Fichte $n", 'Fichte', 'gebürstet + Öl', $n, 'Standard', $ff, 'KVF bestätigt, EK-Zuordnung prüfen'];
        $fam[] = ["KVL-$k", "Veredelte Lärche $n", 'Lärche', 'gebürstet + Öl', $n, 'Premium', $ff, 'Kürzelvorschlag, EK-Zuordnung prüfen'];
    }
    $st = $pdo->prepare('INSERT INTO produktfamilien (code, name, holz, ausfuehrung, oberflaeche, kategorie, laengen, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    foreach ($fam as $f) {
        $st->execute($f);
    }
    $pdo->commit();
    kalk_upgrade($pdo);
    preislisten_upgrade($pdo);
    vk_upgrade($pdo);
}

/**
 * Produktstamm v2: Verkaufsart (Projekt-/Onlineprodukt), Einheit, Mindestmenge, Lieferzeit, Bestand (Online, bis zur Lager-Schnittstelle),
 * Reihenfolge; neue Familien Kebony veredelt und Farbe Fresh Brown (laut ennobled.at).
 */
function kalk_upgrade(PDO $pdo): void
{
    $cols = array_column($pdo->query('PRAGMA table_info(produktfamilien)')->fetchAll(), 'name');
    if (in_array('art', $cols, true)) {
        return;
    }
    $pdo->beginTransaction();
    foreach ([['art', "TEXT NOT NULL DEFAULT 'projekt'"], ['einheit', "TEXT NOT NULL DEFAULT 'm²'"], ['mindest', 'REAL NOT NULL DEFAULT 25'],
        ['lieferzeit', "TEXT NOT NULL DEFAULT '10–12 Wochen'"], ['bestand', 'REAL'], ['sort', 'INTEGER NOT NULL DEFAULT 100']] as [$c, $d]) {
        $pdo->exec("ALTER TABLE produktfamilien ADD COLUMN $c $d");
    }
    $ff = '3000,4000,5000';
    $kb = '3000,3600,4200,4800,5400';
    $add = $pdo->prepare('INSERT OR IGNORE INTO produktfamilien (code, name, holz, ausfuehrung, oberflaeche, kategorie, laengen, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    $add->execute(['KVF-FB', 'Veredelte Fichte Fresh Brown', 'Fichte', 'gebürstet + Öl', 'Fresh Brown', 'Standard', $ff, 'Kürzelvorschlag, EK-Zuordnung prüfen']);
    $add->execute(['KVL-FB', 'Veredelte Lärche Fresh Brown', 'Lärche', 'gebürstet + Öl', 'Fresh Brown', 'Premium', $ff, 'Kürzelvorschlag, EK-Zuordnung prüfen']);
    foreach (['SB' => 'Sunburned', 'SG' => 'Summer Grey', 'WG' => 'Winter Grey', 'MB' => 'Modern Brown', 'FB' => 'Fresh Brown', 'GB' => 'Great Black'] as $k => $n) {
        $add->execute(["KVK-$k", "Veredeltes Kebony $n", 'Kebony Clear', 'gebürstet + Öl', $n, 'Exclusive', $kb, 'Kürzelvorschlag – Holz (Clear/Character) und EK prüfen']);
    }
    // Reihenfolge wie auf ennobled.at: veredelt nach Holzart, dann karbonisiert nach Holzart
    $order = ['KVF-' => 10, 'KVL-' => 20, 'KVK-' => 30, 'KHFDCH' => 40, 'KHLDC' => 50, 'KCHDC' => 60, 'KKDC' => 70, 'KADC' => 80, 'KACDC' => 90];
    foreach ($order as $pre => $n) {
        $pdo->prepare('UPDATE produktfamilien SET sort = ? WHERE code LIKE ?')->execute([$n, $pre . '%']);
    }
    $pdo->commit();
}

/** Stammdaten einer Produktfamilie aendern (nur GF) */
function familie_save(array $in, int $uid): void
{
    $id = (int)($in['id'] ?? 0);
    $art = ($in['art'] ?? '') === 'online' ? 'online' : 'projekt';
    $einheit = mb_substr(trim((string)($in['einheit'] ?? 'm²')), 0, 20) ?: 'm²';
    $lz = mb_substr(trim((string)($in['lieferzeit'] ?? '')), 0, 60);
    $min = max(0, (float)($in['mindest'] ?? 0));
    $best = isset($in['bestand']) && $in['bestand'] !== '' && $in['bestand'] !== null ? (float)$in['bestand'] : null;
    $name = trim((string)($in['name'] ?? ''));
    if (!$id || $name === '' || mb_strlen($name) > 120) {
        throw new InputError('Ungültige Produktdaten.');
    }
    db()->prepare('UPDATE produktfamilien SET name = ?, art = ?, einheit = ?, lieferzeit = ?, mindest = ?, bestand = ?, aktiv = ?, updated_at = CURRENT_TIMESTAMP, updated_by = ? WHERE id = ?')
        ->execute([$name, $art, $einheit, $lz, $min, $best, !empty($in['aktiv']) ? 1 : 0, $uid, $id]);
    audit($uid, 'familie_save', (string)$id);
}

/**
 * Preislisten mit Versionen: Jede Liste ist eine vollständige Kopie aller EK-Preise. Eine Änderung erzeugt einen Entwurf
 * (Kopie der aktuellen Liste), darin werden Preise geändert; mit der Freigabe gilt die neue Liste ab ihrem Datum –
 * für Kalkulation, Verkaufspreise und Bestellungen an EN Wood. Alte Listen bleiben unverändert erhalten.
 */
/** Eigener Listenpreis je Ausführung (€/lfm netto, leer = aus Marge) */
function vk_upgrade(PDO $pdo): void
{
    $cols = array_column($pdo->query('PRAGMA table_info(preise)')->fetchAll(), 'name');
    if (!in_array('vk_lfm', $cols, true)) {
        $pdo->exec('ALTER TABLE preise ADD COLUMN vk_lfm REAL');
    }
    $pdo->exec('CREATE TABLE IF NOT EXISTS marge_holz (holz TEXT PRIMARY KEY, aufschlag_pct REAL NOT NULL, updated_by INTEGER, updated_at TEXT)');
}

function preislisten_upgrade(PDO $pdo): void
{
    if ($pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='preislisten'")->fetchColumn()) {
        return;
    }
    $pdo->beginTransaction();
    $pdo->exec("CREATE TABLE preislisten (id INTEGER PRIMARY KEY AUTOINCREMENT, nr INTEGER NOT NULL UNIQUE, gueltig_ab TEXT NOT NULL,
        status TEXT NOT NULL DEFAULT 'entwurf', notiz TEXT NOT NULL DEFAULT '', created_by INTEGER, created_at TEXT DEFAULT CURRENT_TIMESTAMP,
        freigegeben_by INTEGER, freigegeben_at TEXT)");
    $pdo->exec('ALTER TABLE preise ADD COLUMN liste_id INTEGER');
    $pdo->exec('CREATE INDEX idx_preise_liste ON preise(liste_id)');
    $n = (int)$pdo->query('SELECT COUNT(*) FROM preise WHERE deleted_at IS NULL')->fetchColumn();
    if ($n > 0) {
        $ab = (string)$pdo->query('SELECT MAX(gueltig_ab) FROM preise WHERE deleted_at IS NULL')->fetchColumn();
        $pdo->prepare("INSERT INTO preislisten (nr, gueltig_ab, status, notiz, freigegeben_at) VALUES (1, ?, 'frei', 'Übernahme der bisherigen EN-Wood-Preise', CURRENT_TIMESTAMP)")->execute([$ab]);
        // je Ausführung der jüngste Preis kommt in Liste 1; ältere Zeilen bleiben als Verlauf
        $pdo->exec("UPDATE preise SET liste_id = 1 WHERE deleted_at IS NULL AND id = (SELECT q.id FROM preise q WHERE q.holz = preise.holz AND q.profil = preise.profil
            AND q.seite = preise.seite AND q.ausfuehrung = preise.ausfuehrung AND q.breite = preise.breite AND q.staerke = preise.staerke AND q.deleted_at IS NULL
            ORDER BY q.gueltig_ab DESC, q.id DESC LIMIT 1)");
    }
    $pdo->commit();
}

/** Die zum Datum gültige freigegebene Preisliste */
function liste_gueltig(?string $datum = null): ?array
{
    $st = db()->prepare("SELECT * FROM preislisten WHERE status = 'frei' AND gueltig_ab <= ? ORDER BY gueltig_ab DESC, nr DESC LIMIT 1");
    $st->execute([$datum ?? date('Y-m-d')]);
    return $st->fetch() ?: null;
}

function liste_entwurf(): ?array
{
    return db()->query("SELECT * FROM preislisten WHERE status = 'entwurf' ORDER BY nr DESC LIMIT 1")->fetch() ?: null;
}

/** Gueltiger Preis (EUR/lfm) zum Datum oder null, wenn nicht verfuegbar. Leere Felder werden nie als 0 gefuehrt (PRICE-06). */
function ek_preis(string $holz, string $profil, string $seite, string $ausf, int $breite, int $staerke, ?string $datum = null): ?array
{
    $l = liste_gueltig($datum);
    if (!$l) {
        return null;
    }
    $st = db()->prepare('SELECT * FROM preise WHERE liste_id = ? AND holz = ? AND profil = ? AND seite = ? AND ausfuehrung = ? AND breite = ? AND staerke = ?
        AND deleted_at IS NULL ORDER BY id DESC LIMIT 1');
    $st->execute([(int)$l['id'], $holz, $profil, $seite, $ausf, $breite, $staerke]);
    $r = $st->fetch();
    if ($r) {
        $r['liste_nr'] = (int)$l['nr'];
    }
    return $r ?: null;
}

/** Entwurf holen oder als Kopie der zuletzt freigegebenen Liste anlegen */
function entwurf_holen(int $uid): array
{
    $e = liste_entwurf();
    if ($e) {
        return $e;
    }
    $pdo = db();
    $pdo->beginTransaction();
    $nr = (int)$pdo->query('SELECT COALESCE(MAX(nr), 0) + 1 FROM preislisten')->fetchColumn();
    $pdo->prepare("INSERT INTO preislisten (nr, gueltig_ab, status, created_by) VALUES (?, ?, 'entwurf', ?)")->execute([$nr, date('Y-m-d'), $uid]);
    $id = (int)$pdo->lastInsertId();
    $src = $pdo->query("SELECT id FROM preislisten WHERE status = 'frei' ORDER BY gueltig_ab DESC, nr DESC LIMIT 1")->fetchColumn();
    if ($src) {
        $pdo->prepare('INSERT INTO preise (holz, profil, seite, ausfuehrung, breite, staerke, ek_lfm, vk_lfm, gueltig_ab, lieferant, quelle, created_by, liste_id)
            SELECT holz, profil, seite, ausfuehrung, breite, staerke, ek_lfm, vk_lfm, ?, lieferant, quelle, ?, ? FROM preise WHERE liste_id = ? AND deleted_at IS NULL')
            ->execute([date('Y-m-d'), $uid, $id, (int)$src]);
    }
    $pdo->commit();
    audit($uid, 'preisliste_entwurf', (string)$nr);
    return liste_entwurf();
}

/** Preis im Entwurf setzen (anlegen oder ändern) */
function entwurf_preis(array $e, string $holz, string $profil, string $seite, string $ausf, int $br, int $stk, float $ek, string $quelle, int $uid, $vk = false): void
{
    // $vk: false = eigenen Listenpreis unverändert lassen, null = entfernen (Preis aus Marge), Zahl = eigener Listenpreis €/lfm
    $st = db()->prepare('SELECT id FROM preise WHERE liste_id = ? AND holz = ? AND profil = ? AND seite = ? AND ausfuehrung = ? AND breite = ? AND staerke = ? AND deleted_at IS NULL');
    $st->execute([(int)$e['id'], $holz, $profil, $seite, $ausf, $br, $stk]);
    $id = $st->fetchColumn();
    if ($id) {
        db()->prepare('UPDATE preise SET ek_lfm = ?, quelle = ?, updated_by = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?')->execute([round($ek, 4), $quelle, $uid, (int)$id]);
        if ($vk !== false) {
            db()->prepare('UPDATE preise SET vk_lfm = ? WHERE id = ?')->execute([$vk === null ? null : round((float)$vk, 4), (int)$id]);
        }
    } else {
        db()->prepare('INSERT INTO preise (holz, profil, seite, ausfuehrung, breite, staerke, ek_lfm, vk_lfm, gueltig_ab, quelle, created_by, liste_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$holz, $profil, $seite, $ausf, $br, $stk, round($ek, 4), $vk === false || $vk === null ? null : round((float)$vk, 4), $e['gueltig_ab'], $quelle, $uid, (int)$e['id']]);
    }
}

/** Zeilen einer Liste, mit Vergleich zur vorherigen freigegebenen Liste */
function liste_zeilen(int $id): array
{
    $l = db()->prepare('SELECT * FROM preislisten WHERE id = ?');
    $l->execute([$id]);
    $l = $l->fetch();
    if (!$l) {
        throw new InputError('Preisliste nicht gefunden.');
    }
    $prev = db()->prepare("SELECT * FROM preislisten WHERE status = 'frei' AND id != ? AND nr < ? ORDER BY nr DESC LIMIT 1");
    $prev->execute([$id, (int)$l['nr']]);
    $prev = $prev->fetch() ?: null;
    $key = fn($r) => implode('|', [$r['holz'], $r['profil'], $r['seite'], $r['ausfuehrung'], $r['breite'], $r['staerke']]);
    $q = db()->prepare('SELECT * FROM preise WHERE liste_id = ? AND deleted_at IS NULL ORDER BY holz, ausfuehrung, profil, seite, staerke, breite');
    $old = [];
    if ($prev) {
        $q->execute([(int)$prev['id']]);
        foreach ($q->fetchAll() as $r) {
            $old[$key($r)] = (float)$r['ek_lfm'];
        }
    }
    $q->execute([$id]);
    $rows = [];
    $seen = [];
    foreach ($q->fetchAll() as $r) {
        $k = $key($r);
        $seen[$k] = true;
        $rows[] = ['id' => (int)$r['id'], 'holz' => $r['holz'], 'profil' => $r['profil'], 'seite' => $r['seite'], 'ausfuehrung' => $r['ausfuehrung'],
            'breite' => (int)$r['breite'], 'staerke' => (int)$r['staerke'], 'ek_lfm' => (float)$r['ek_lfm'], 'quelle' => $r['quelle'],
            'vk_lfm' => isset($r['vk_lfm']) ? (float)$r['vk_lfm'] : null,
            'alt' => $prev ? ($old[$k] ?? null) : null, 'neu' => $prev && !isset($old[$k])];
    }
    $weg = [];
    foreach ($old as $k => $v) {
        if (!isset($seen[$k])) {
            [$h, $p, $s, $a, $b, $st] = explode('|', $k);
            $weg[] = ['holz' => $h, 'profil' => $p, 'seite' => $s, 'ausfuehrung' => $a, 'breite' => (int)$b, 'staerke' => (int)$st, 'ek_lfm' => $v];
        }
    }
    $geaendert = count(array_filter($rows, fn($r) => $r['neu'] || ($r['alt'] !== null && abs($r['alt'] - $r['ek_lfm']) > 0.00001)));
    return ['liste' => liste_info($l), 'vorher' => $prev ? liste_info($prev) : null, 'zeilen' => $rows, 'entfernt' => $weg, 'aenderungen' => $geaendert + count($weg)];
}

function liste_info(array $l): array
{
    return ['id' => (int)$l['id'], 'nr' => (int)$l['nr'], 'gueltig_ab' => $l['gueltig_ab'], 'status' => $l['status'], 'notiz' => $l['notiz'],
        'freigegeben_at' => $l['freigegeben_at']];
}

/** Übersicht aller Listen (nur GF) */
function preislisten(): array
{
    $g = liste_gueltig();
    $rows = db()->query('SELECT l.*, (SELECT COUNT(*) FROM preise p WHERE p.liste_id = l.id AND p.deleted_at IS NULL) AS n FROM preislisten l ORDER BY nr DESC')->fetchAll();
    return array_map(fn($l) => liste_info($l) + ['preise' => (int)$l['n'], 'aktuell' => $g && (int)$g['id'] === (int)$l['id']], $rows);
}

/** Preise einer Liste, Schlüssel = Holz|Profil|Seiten|Ausführung|Breite|Stärke */
function liste_map(int $id): array
{
    $st = db()->prepare('SELECT * FROM preise WHERE liste_id = ? AND deleted_at IS NULL');
    $st->execute([$id]);
    $m = [];
    foreach ($st->fetchAll() as $r) {
        $m[implode('|', [$r['holz'], $r['profil'], $r['seite'], $r['ausfuehrung'], $r['breite'], $r['staerke']])] = $r;
    }
    return $m;
}

function preis_gleich(array $a, array $b): bool
{
    return abs((float)$a['ek_lfm'] - (float)$b['ek_lfm']) < 0.000001 && abs((float)($a['vk_lfm'] ?? 0) - (float)($b['vk_lfm'] ?? 0)) < 0.000001;
}

function liste_preis_setzen(int $listeId, string $ab, array $r): void
{
    db()->prepare('DELETE FROM preise WHERE liste_id = ? AND holz = ? AND profil = ? AND seite = ? AND ausfuehrung = ? AND breite = ? AND staerke = ?')
        ->execute([$listeId, $r['holz'], $r['profil'], $r['seite'], $r['ausfuehrung'], $r['breite'], $r['staerke']]);
    db()->prepare('INSERT INTO preise (holz, profil, seite, ausfuehrung, breite, staerke, ek_lfm, vk_lfm, gueltig_ab, lieferant, quelle, created_by, liste_id)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$r['holz'], $r['profil'], $r['seite'], $r['ausfuehrung'], $r['breite'], $r['staerke'], $r['ek_lfm'], $r['vk_lfm'] ?? null, $ab,
            $r['lieferant'], $r['quelle'], $r['created_by'], $listeId]);
}

/**
 * Jede Preisliste ist ein vollständiger Stand. Der Entwurf wurde von der neuesten Liste kopiert.
 * Gilt er ab einem Datum VOR dieser neuesten Liste (z. B. heute, während eine Erhöhung ab 1. März schon geplant ist),
 * dann: Entwurf = Stand an diesem Datum + nur die eingetragenen Änderungen, und die Änderungen auch in spätere Listen übernehmen,
 * soweit diese den Preis nicht selbst geändert haben. So gilt bis zum Vortag immer der alte Preis und nichts springt zu früh.
 */
function liste_zeitlich_einordnen(int $entwurfId, string $ab): void
{
    $pdo = db();
    $srcId = (int)$pdo->query("SELECT id FROM preislisten WHERE status = 'frei' ORDER BY gueltig_ab DESC, nr DESC LIMIT 1")->fetchColumn();
    if (!$srcId) {
        return;
    }
    $st = $pdo->prepare("SELECT id FROM preislisten WHERE status = 'frei' AND gueltig_ab <= ? ORDER BY gueltig_ab DESC, nr DESC LIMIT 1");
    $st->execute([$ab]);
    $basisId = (int)$st->fetchColumn();
    if ($basisId === $srcId) {
        return;                                    // normaler Fall: neuer Stand kommt nach allen bisherigen
    }
    $draft = liste_map($entwurfId);
    $src = liste_map($srcId);
    $set = [];
    $weg = [];
    foreach ($draft as $k => $r) {
        if (!isset($src[$k]) || !preis_gleich($src[$k], $r)) {
            $set[$k] = $r;
        }
    }
    foreach ($src as $k => $r) {
        if (!isset($draft[$k])) {
            $weg[$k] = true;
        }
    }
    $basis = $basisId ? liste_map($basisId) : [];
    // Feldweise: nur was wirklich geändert wurde (Einkauf und/oder eigener Verkaufspreis) wandert in andere Stände
    $felder = [];
    foreach ($set as $k => $r) {
        $q = $src[$k] ?? null;
        $felder[$k] = [
            'ek_lfm' => !$q || abs((float)$q['ek_lfm'] - (float)$r['ek_lfm']) > 0.000001,
            'vk_lfm' => !$q || abs((float)($q['vk_lfm'] ?? 0) - (float)($r['vk_lfm'] ?? 0)) > 0.000001,
        ];
    }
    $anwenden = function (?array $ziel, array $r, array $f): array {
        if (!$ziel) {
            return $r;
        }
        foreach ($f as $feld => $ch) {
            if ($ch) {
                $ziel[$feld] = $r[$feld];
            }
        }
        return $ziel;
    };
    // Entwurf neu aufbauen: Stand am Stichtag + Änderungen
    $pdo->prepare('DELETE FROM preise WHERE liste_id = ?')->execute([$entwurfId]);
    foreach ($basis as $k => $r) {
        if (!isset($weg[$k]) && !isset($set[$k])) {
            liste_preis_setzen($entwurfId, $ab, $r);
        }
    }
    foreach ($set as $k => $r) {
        liste_preis_setzen($entwurfId, $ab, $anwenden($basis[$k] ?? null, $r, $felder[$k]));
    }
    // spätere Listen: je Feld übernehmen, wo sie es nicht selbst geändert haben
    $st = $pdo->prepare("SELECT id, gueltig_ab FROM preislisten WHERE status = 'frei' AND gueltig_ab > ? ORDER BY gueltig_ab, nr");
    $st->execute([$ab]);
    foreach ($st->fetchAll() as $l) {
        $m = liste_map((int)$l['id']);
        foreach ($set as $k => $r) {
            if (!isset($m[$k])) {
                if (!isset($basis[$k])) {
                    liste_preis_setzen((int)$l['id'], (string)$l['gueltig_ab'], $r);   // neu angelegt → auch später verfügbar
                }
                continue;
            }
            $f = [];
            foreach ($felder[$k] as $feld => $ch) {
                $f[$feld] = $ch && isset($basis[$k]) && abs((float)($m[$k][$feld] ?? 0) - (float)($basis[$k][$feld] ?? 0)) < 0.000001;
            }
            if (in_array(true, $f, true)) {
                liste_preis_setzen((int)$l['id'], (string)$l['gueltig_ab'], $anwenden($m[$k], $r, $f));
            }
        }
        foreach ($weg as $k => $_) {
            if (isset($m[$k], $basis[$k]) && preis_gleich($m[$k], $basis[$k])) {
                $pdo->prepare('DELETE FROM preise WHERE id = ?')->execute([(int)$m[$k]['id']]);
            }
        }
    }
}

function liste_freigeben(array $in, int $uid): array
{
    $e = liste_entwurf();
    if (!$e) {
        throw new InputError('Es gibt keinen Entwurf.');
    }
    $ab = (string)($in['gueltig_ab'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $ab)) {
        throw new InputError('Bitte ein gültiges Datum angeben.');
    }
    if ((int)db()->query('SELECT COUNT(*) FROM preise WHERE liste_id = ' . (int)$e['id'] . ' AND deleted_at IS NULL')->fetchColumn() === 0) {
        throw new InputError('Die Preisliste ist leer.');
    }
    $pdo = db();
    $pdo->beginTransaction();
    liste_zeitlich_einordnen((int)$e['id'], $ab);
    $pdo->prepare("UPDATE preislisten SET status = 'frei', gueltig_ab = ?, notiz = ?, freigegeben_by = ?, freigegeben_at = CURRENT_TIMESTAMP WHERE id = ?")
        ->execute([$ab, mb_substr(trim((string)($in['notiz'] ?? '')), 0, 500), $uid, (int)$e['id']]);
    $pdo->prepare('UPDATE preise SET gueltig_ab = ? WHERE liste_id = ?')->execute([$ab, (int)$e['id']]);
    $pdo->commit();
    audit($uid, 'preisliste_freigabe', (string)$e['nr']);
    return liste_info(db()->query('SELECT * FROM preislisten WHERE id = ' . (int)$e['id'])->fetch());
}

/** Verkaufspreisliste je Ausführung und Mengenstaffel – abgeleitet aus der gültigen EK-Liste. EK und DB nur für die GF. */
function verkaufsliste(bool $gf, string $gruppe, float $provPct, bool $skonto): array
{
    $l = liste_gueltig();
    if (!$l) {
        return ['liste' => null, 'stufen' => [], 'zeilen' => []];
    }
    if (!isset(KUNDENGRUPPEN[$gruppe])) {
        $gruppe = 'Privat';
    }
    $stufen = [['25–49 m²', 2.20], ['50–99 m²', 2.10], ['100–199 m²', 2.00], ['200–299 m²', 1.88], ['300–499 m²', 1.80], ['500 m²', 1.75]];
    $rabatt = KUNDENGRUPPEN[$gruppe];
    $prov = max(0.0, min(50.0, $provPct)) / 100;
    $sk = $skonto ? 0.02 : 0.0;
    $q = db()->prepare('SELECT * FROM preise WHERE liste_id = ? AND deleted_at IS NULL ORDER BY holz, ausfuehrung, seite, staerke, breite, profil');
    $q->execute([(int)$l['id']]);
    $all = $q->fetchAll();
    $sh = [];
    foreach ($all as $r) {
        if ($r['profil'] === 'SH') {
            $sh[implode('|', [$r['holz'], $r['seite'], $r['ausfuehrung'], $r['breite'], $r['staerke']])] = (float)$r['ek_lfm'];
        }
    }
    $out = [];
    foreach ($all as $r) {
        $b = (int)$r['breite'] / 1000;
        $shEk = $sh[implode('|', [$r['holz'], $r['seite'], $r['ausfuehrung'], $r['breite'], $r['staerke']])] ?? null;
        $z = ['holz' => $r['holz'], 'ausfuehrung' => $r['ausfuehrung'], 'profil' => $r['profil'], 'profil_de' => PROFILE[$r['profil']][0] ?? $r['profil'],
            'seite' => $r['seite'], 'breite' => (int)$r['breite'], 'staerke' => (int)$r['staerke'], 'vk' => [], 'db' => []];
        $auf = $r['profil'] === 'SH' ? 0.0 : PROFILAUFSCHLAG;
        $basisM2 = vk_basis($shEk === null ? null : ['ek_lfm' => $shEk, 'holz' => $r['holz']], $r, (int)$r['breite'], $auf);
        if ($basisM2 !== null && $b > 0) {
            $ekM2 = (float)$r['ek_lfm'] / $b;
            $z['eigen'] = !empty($r['vk_lfm']);
            foreach ($stufen as [, $f]) {
                $vk = round($basisM2 * $f * (1 - $rabatt) + $auf, 2);
                $z['vk'][] = $vk;
                $z['db'][] = round($vk * (1 - $sk) * (1 - $prov) - $ekM2, 2);
            }
            if ($gf) {
                $z['ek_m2'] = round($ekM2, 2);
                $z['ek_lfm'] = (float)$r['ek_lfm'];
            }
        }
        if (!$gf) {
            unset($z['db']);
        }
        $out[] = $z;
    }
    return ['liste' => liste_info($l), 'gruppe' => $gruppe, 'stufen' => array_column($stufen, 0), 'mindest_db' => MINDEST_DB, 'gf' => $gf, 'zeilen' => $out,
        'profilaufschlag' => PROFILAUFSCHLAG, 'faktoren' => $gf ? array_column($stufen, 1) : null, 'rabatt' => $rabatt];
}

/** Katalog: Familien, Profile und verfuegbare Varianten. EK nur fuer GF. */
/**
 * Preisverlauf einer Holzart + Ausführung über alle freigegebenen Preislisten (nur GF).
 * Liefert je Stichtag (gültig ab) nur die Ausführungen, deren Preis sich geändert hat, die neu dazukamen oder wegfielen.
 */
function preisverlauf(string $holz, string $ausf): array
{
    $ls = db()->query("SELECT * FROM preislisten WHERE status = 'frei' ORDER BY gueltig_ab, nr")->fetchAll();
    $q = db()->prepare('SELECT profil, seite, breite, staerke, ek_lfm, vk_lfm FROM preise WHERE liste_id = ? AND holz = ? AND ausfuehrung = ? AND deleted_at IS NULL');
    $vkPrev = [];
    $prev = [];
    $out = [];
    $heute = date('Y-m-d');
    foreach ($ls as $l) {
        $q->execute([(int)$l['id'], $holz, $ausf]);
        $cur = [];
        $vkCur = [];
        foreach ($q->fetchAll() as $r) {
            $cur[$r['seite'] . '|' . $r['profil'] . '|' . $r['breite'] . '|' . $r['staerke']] = (float)$r['ek_lfm'];
            $vkCur[$r['seite'] . '|' . $r['profil'] . '|' . $r['breite'] . '|' . $r['staerke']] = $r['vk_lfm'] !== null ? (float)$r['vk_lfm'] : null;
        }
        $ch = [];
        foreach ($cur as $k => $v) {
            $vkA = $vkPrev[$k] ?? null;
            $vkN = $vkCur[$k] ?? null;
            if (!isset($prev[$k]) || abs($prev[$k] - $v) > 0.00001 || abs((float)$vkA - (float)$vkN) > 0.00001) {
                $ch[] = ['key' => $k, 'vorher' => $prev[$k] ?? null, 'neu' => $v, 'vk_vorher' => isset($prev[$k]) ? $vkA : null, 'vk_neu' => $vkN];
            }
        }
        foreach ($prev as $k => $v) {
            if (!isset($cur[$k])) {
                $ch[] = ['key' => $k, 'vorher' => $v, 'neu' => null, 'vk_vorher' => $vkPrev[$k] ?? null, 'vk_neu' => null];
            }
        }
        if ($ch) {
            $ch = array_map(function ($c) {
                [$s, $p, $b, $st] = explode('|', $c['key']);
                return ['seite' => $s, 'profil' => $p, 'breite' => (int)$b, 'staerke' => (int)$st, 'vorher' => $c['vorher'], 'neu' => $c['neu'],
                    'vk_vorher' => $c['vk_vorher'], 'vk_neu' => $c['vk_neu']];
            }, $ch);
            usort($ch, fn($a, $b) => [$a['seite'], array_search($a['profil'], array_keys(PROFILE)), $a['breite'], $a['staerke']]
                <=> [$b['seite'], array_search($b['profil'], array_keys(PROFILE)), $b['breite'], $b['staerke']]);
            $out[] = ['gueltig_ab' => $l['gueltig_ab'], 'nr' => (int)$l['nr'], 'notiz' => $l['notiz'], 'kommt' => $l['gueltig_ab'] > $heute, 'aenderungen' => $ch];
        }
        $prev = $cur;
        $vkPrev = $vkCur;
    }
    return array_reverse($out);
}

function katalog(bool $gf): array
{
    $fam = db()->query('SELECT * FROM produktfamilien WHERE deleted_at IS NULL ORDER BY sort, id')->fetchAll();
    $gl = liste_gueltig();
    $q = db()->prepare('SELECT * FROM preise WHERE liste_id = ? AND deleted_at IS NULL ORDER BY holz, profil, seite, ausfuehrung, staerke, breite');
    $q->execute([$gl ? (int)$gl['id'] : -1]);
    $rows = $q->fetchAll();
    $var = array_map(function ($r) use ($gf) {
        $v = ['holz' => $r['holz'], 'profil' => $r['profil'], 'seite' => $r['seite'], 'ausfuehrung' => $r['ausfuehrung'],
            'breite' => (int)$r['breite'], 'staerke' => (int)$r['staerke']];
        if ($gf) {
            $v += ['id' => (int)$r['id'], 'ek_lfm' => (float)$r['ek_lfm'], 'gueltig_ab' => $r['gueltig_ab'], 'quelle' => $r['quelle'],
                'vk_lfm' => isset($r['vk_lfm']) && $r['vk_lfm'] !== null && $r['vk_lfm'] !== '' ? (float)$r['vk_lfm'] : null];
        }
        return $v;
    }, $rows);
    return [
        'familien' => array_map(fn($f) => ['id' => (int)$f['id'], 'code' => $f['code'], 'name' => $f['name'], 'holz' => $f['holz'],
            'ausfuehrung' => $f['ausfuehrung'], 'oberflaeche' => $f['oberflaeche'], 'kategorie' => $f['kategorie'],
            'laengen' => array_map('intval', explode(',', $f['laengen'])), 'status' => $f['status'], 'aktiv' => (bool)$f['aktiv'],
            'art' => $f['art'] ?? 'projekt', 'einheit' => $f['einheit'] ?? 'm²', 'mindest' => (float)($f['mindest'] ?? 25), 'lieferzeit' => $f['lieferzeit'] ?? '',
            'bestand' => isset($f['bestand']) ? (float)$f['bestand'] : null], $fam),
        'profile' => PROFILE, 'gruppen' => array_keys(KUNDENGRUPPEN), 'varianten' => $var, 'gf' => $gf,
        'preisliste' => $gl ? ['id' => (int)$gl['id'], 'nr' => (int)$gl['nr'], 'gueltig_ab' => $gl['gueltig_ab']] : null,
        'entwurf' => $gf && ($e = liste_entwurf()) ? ['id' => (int)$e['id'], 'nr' => (int)$e['nr']] : null,
        'listen_faktor' => $gf ? LISTEN_FAKTOR : null, 'profilaufschlag' => PROFILAUFSCHLAG, 'margen' => $gf ? (object)margen() : null,
    ];
}

function sku(array $fam, string $seite, string $profil, int $breite, int $staerke, int $laenge): string
{
    return $fam['code'] . '-' . $seite . '-' . $profil . '-' . $breite . '-' . $staerke . ($laenge ? '-' . $laenge : '');
}

/**
 * Kalkulation einer Holzposition. Reihenfolge laut PRICE-07:
 * SH-EK/lfm ÷ SH-Referenzbreite → × Mengenfaktor → − Kundenrabatt → + Profilaufschlag (ohne Rabatt) → Mindest-DB-Prüfung.
 * Keine gerundeten Zwischenwerte; VK am Ende auf Cent, DB = gerundeter VK − ungerundeter EK.
 */
function kalkulieren(array $in, bool $gf): array
{
    $st = db()->prepare('SELECT * FROM produktfamilien WHERE code = ? AND deleted_at IS NULL');
    $st->execute([(string)($in['familie'] ?? '')]);
    $fam = $st->fetch();
    if (!$fam) {
        throw new InputError('Bitte ein Produkt wählen.');
    }
    $seite = ($in['seite'] ?? '3S') === '4S' ? '4S' : '3S';
    $profil = (string)($in['profil'] ?? 'SH');
    if (!isset(PROFILE[$profil])) {
        throw new InputError('Unbekanntes Profil.');
    }
    $breite = (int)($in['breite'] ?? 0);
    $staerke = (int)($in['staerke'] ?? 21);
    $laenge = (int)($in['laenge'] ?? 0);
    if (!in_array($laenge, array_map('intval', explode(',', $fam['laengen'])), true)) {
        $laenge = 0;
    }
    $gruppe = (string)($in['gruppe'] ?? 'Privat');
    if (!isset(KUNDENGRUPPEN[$gruppe])) {
        $gruppe = 'Privat';
    }
    $hinweise = [];
    $sperre = [];
    $warn = [];

    // --- Mengen (WOOD-02): Breiten in Metern
    $b = $breite / 1000;
    $sb = (float)($in['sichtbreite'] ?? 0) / 1000;
    $modus = ($in['modus'] ?? 'brett') === 'sicht' ? 'sicht' : 'brett';
    $menge = max(0.0, (float)($in['menge'] ?? 0));
    if ($b <= 0) {
        throw new InputError('Bitte eine Breite wählen.');
    }
    if ($modus === 'sicht' && $sb <= 0) {
        throw new InputError('Für die Berechnung über die Sichtfläche bitte die Sichtbreite angeben.');
    }
    $brettBedarf = $modus === 'sicht' ? $menge * $b / $sb : $menge;   // vor Rundung
    $lfmBedarf = $brettBedarf / $b;
    $bretter = $laenge ? (int)ceil($lfmBedarf / ($laenge / 1000) - 1e-9) : null;
    $lfm = $laenge ? $bretter * $laenge / 1000 : $lfmBedarf;
    $brettM2 = $lfm * $b;
    $sichtM2 = $sb > 0 ? $lfm * $sb : null;
    if (!$laenge) {
        $hinweise[] = 'Ohne Länge wird nicht auf ganze Bretter gerundet.';
    }

    // --- Preise (PRICE-06/07)
    $ek = ek_preis($fam['holz'], $profil, $seite, $fam['ausfuehrung'], $breite, $staerke);
    $ekSh = ek_preis($fam['holz'], 'SH', $seite, $fam['ausfuehrung'], $breite, $staerke);
    if (!$ek) {
        throw new InputError("Für {$fam['name']} {$seite} {$profil} {$breite}×{$staerke} gibt es keinen gültigen EN-Wood-Preis – Ausführung nicht verfügbar oder Preis fehlt.");
    }
    if (!$ekSh && empty($ek['vk_lfm'])) {
        $sperre[] = "SH-Referenzpreis für {$breite} mm fehlt – Zuordnung durch GF bestätigen, bis dahin keine Verkaufspreisfreigabe (PRICE-06).";
    }
    $gesamt = (float)($in['gesamt_m2'] ?? 0) > 0 ? (float)$in['gesamt_m2'] : $brettM2;
    $faktor = staffel_faktor($gesamt);
    if ($faktor === 0.0) {
        if (regel_sperrt('min_25')) {
            $sperre[] = 'Unter 25 m² Brettmaß kein Projektgeschäft – Lagerpakete separat (PRICE-07).';
            $faktor = null;
        } else {
            $warn[] = 'Unter 25 m² Brettmaß – eigentlich kein Projektgeschäft. Gerechnet mit Faktor 2,20; bitte prüfen.';
            $faktor = 2.20;
        }
    }
    if ($faktor === null && $gesamt > 500) {
        if ($gf && (float)($in['faktor_manuell'] ?? 0) > 0) {
            $faktor = (float)$in['faktor_manuell'];
            $hinweise[] = 'Über 500 m²: individueller Faktor der GF verwendet.';
        } elseif (regel_sperrt('ueber_500')) {
            $sperre[] = 'Über 500 m²: Faktor individuell durch die Geschäftsführung.';
        } else {
            $faktor = 1.75;
            $warn[] = 'Über 500 m²: vorläufig mit Faktor 1,75 gerechnet – Preis mit der Geschäftsführung abstimmen.';
        }
    }
    $rabatt = KUNDENGRUPPEN[$gruppe];
    $aufschlag = $profil === 'SH' ? 0.0 : PROFILAUFSCHLAG;

    $res = ['sku' => sku($fam, $seite, $profil, $breite, $staerke, $laenge), 'produkt' => $fam['name'], 'profil' => $profil,
        'profil_de' => PROFILE[$profil][0], 'profil_en' => PROFILE[$profil][1], 'seite' => $seite, 'breite' => $breite, 'staerke' => $staerke,
        'laenge' => $laenge, 'bretter' => $bretter, 'lfm' => round($lfm, 2), 'brett_m2' => round($brettM2, 2), 'brett_bedarf' => round($brettBedarf, 4),
        'sicht_m2' => $sichtM2 === null ? null : round($sichtM2, 2), 'gesamt_m2' => round($gesamt, 2), 'gruppe' => $gruppe, 'hinweise' => $hinweise,
        'preisliste' => $ek['liste_nr'] ?? null];

    $basis = vk_basis($ekSh, $ek, $breite, $aufschlag);       // SH-Basis €/m² (bzw. aus eigenem Listenpreis)
    if ($basis !== null && $faktor) {
        if (!empty($ek['vk_lfm'])) {
            $res['hinweise'][] = 'Eigener Listenpreis der Geschäftsführung: ' . number_format((float)$ek['vk_lfm'], 2, ',', '.') . ' €/lfm.';
        }
        $vkU = $basis * $faktor * (1 - $rabatt) + $aufschlag;  // ungerundet
        $vk = round($vkU, 2);
        $ekM2 = $ek['ek_lfm'] / $b;                            // tatsaechlicher profilspezifischer EK
        $skonto = !empty($in['skonto']) ? 0.02 : 0.0;
        $prov = max(0.0, (float)($in['provision_pct'] ?? 0)) / 100;
        $kosten = max(0.0, (float)($in['kosten_m2'] ?? 0));
        $netto = $vk * (1 - $skonto) * (1 - $prov);            // Nettoerloes nach Skonto und Provision
        $db = $netto - $ekM2 - $kosten;
        $ok = round($db, 2) >= MINDEST_DB;
        if (!$ok && !regel_sperrt('mindest_db')) {
            $warn[] = sprintf('Deckungsbeitrag %s €/m² liegt unter dem Mindest-DB von 20,00 €/m² – bitte prüfen.', number_format($db, 2, ',', '.'));
        } elseif (!$ok) {
            $sperre[] = sprintf('Deckungsbeitrag %s €/m² liegt unter dem Mindest-DB von 20,00 €/m² – Freigabe gesperrt, auch für die GF (PRICE-02).', number_format($db, 2, ',', '.'));
        }
        $res += ['vk_m2' => $vk, 'summe' => round($vk * $brettM2, 2), 'mindest_db_ok' => $ok];
        if ($gf) {
            $res += ['ek_sh_lfm' => $ekSh ? (float)$ekSh['ek_lfm'] : null, 'vk_eigen_lfm' => !empty($ek['vk_lfm']) ? (float)$ek['vk_lfm'] : null, 'ek_lfm' => (float)$ek['ek_lfm'], 'sh_basis_m2' => round($basis, 4), 'faktor' => $faktor,
                'rabatt' => $rabatt, 'aufschlag' => $aufschlag, 'ek_m2' => round($ekM2, 4), 'skonto' => $skonto, 'provision' => $prov,
                'kosten_m2' => $kosten, 'db_m2' => round($vk - $ekM2, 2), 'db_netto_m2' => round($db, 2), 'db_summe' => round($db * $brettM2, 2)];
        }
    }
    $res['sperre'] = $sperre;
    $res['warnung'] = $warn;
    $res['freigabe'] = !$sperre && isset($res['vk_m2']);
    return $res;
}

/** CSV-Import der Preisliste (nur GF). Format: holz;profil;seite;ausfuehrung;breite;staerke;ek_lfm;gueltig_ab;quelle */
function preise_import(string $csv, int $uid): array
{
    $n = 0;
    $skip = [];
    $e = entwurf_holen($uid);
    $pdo = db();
    $pdo->beginTransaction();
    foreach (preg_split('/\r\n|\r|\n/', trim($csv)) as $i => $line) {
        $c = array_map('trim', str_getcsv($line, ';'));
        if ($i === 0 && strtolower($c[0] ?? '') === 'holz') {
            continue;
        }
        if (count($c) < 7) {
            $skip[] = 'Zeile ' . ($i + 1) . ': zu wenige Spalten';
            continue;
        }
        [$holz, $profil, $seite, $ausf, $br, $stk, $ek] = $c;
        $quelle = $c[8] ?? '';
        $ek = str_replace(',', '.', $ek);
        if ($ek === '' || !is_numeric($ek) || (float)$ek <= 0) {
            $skip[] = 'Zeile ' . ($i + 1) . ': kein Preis (nicht verfügbar) – übersprungen';
            continue;
        }
        if (!isset(PROFILE[$profil]) || !in_array($seite, ['3S', '4S'], true) || !in_array($ausf, AUSFUEHRUNGEN, true)
            || !ctype_digit($br) || !ctype_digit($stk) || $holz === '') {
            $skip[] = 'Zeile ' . ($i + 1) . ': ungültige Angaben';
            continue;
        }
        $vk = false;
        if (count($c) >= 10) {
            $v = str_replace(',', '.', $c[9]);
            $vk = $v === '' ? null : (is_numeric($v) && (float)$v > 0 ? (float)$v : false);
        }
        entwurf_preis($e, $holz, $profil, $seite, $ausf, (int)$br, (int)$stk, (float)$ek, mb_substr($quelle, 0, 200), $uid, $vk);
        $n++;
    }
    $pdo->commit();
    audit($uid, 'preise_import', "$n Zeilen in Entwurf {$e['nr']}");
    return ['importiert' => $n, 'uebersprungen' => $skip, 'entwurf' => (int)$e['nr']];
}
