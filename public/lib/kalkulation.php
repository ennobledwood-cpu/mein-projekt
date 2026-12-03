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
const KUNDENGRUPPEN = ['Privat' => 0.0, 'Handwerker / Zimmerer' => 0.075, 'Großhandel' => 0.15];
const PROFILAUFSCHLAG = 3.90;   // €/m² netto für Nicht-SH-Standardprofil, nach Rabatt (PRICE-07)
const MINDEST_DB = 20.00;       // €/m² Brettmaß, unantastbar (PRICE-02)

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

/** Gueltiger Preis (EUR/lfm) zum Datum oder null, wenn nicht verfuegbar. Leere Felder werden nie als 0 gefuehrt (PRICE-06). */
function ek_preis(string $holz, string $profil, string $seite, string $ausf, int $breite, int $staerke, ?string $datum = null): ?array
{
    $st = db()->prepare('SELECT * FROM preise WHERE holz = ? AND profil = ? AND seite = ? AND ausfuehrung = ? AND breite = ? AND staerke = ?
        AND gueltig_ab <= ? AND deleted_at IS NULL ORDER BY gueltig_ab DESC, id DESC LIMIT 1');
    $st->execute([$holz, $profil, $seite, $ausf, $breite, $staerke, $datum ?? date('Y-m-d')]);
    $r = $st->fetch();
    return $r ?: null;
}

/** Katalog: Familien, Profile und verfuegbare Varianten. EK nur fuer GF. */
function katalog(bool $gf): array
{
    $fam = db()->query('SELECT * FROM produktfamilien WHERE deleted_at IS NULL ORDER BY sort, id')->fetchAll();
    $rows = db()->query("SELECT p.* FROM preise p WHERE deleted_at IS NULL AND gueltig_ab <= date('now','localtime') AND id = (
        SELECT id FROM preise q WHERE q.holz = p.holz AND q.profil = p.profil AND q.seite = p.seite AND q.ausfuehrung = p.ausfuehrung
        AND q.breite = p.breite AND q.staerke = p.staerke AND q.deleted_at IS NULL AND q.gueltig_ab <= date('now','localtime') ORDER BY q.gueltig_ab DESC, q.id DESC LIMIT 1)
        ORDER BY holz, profil, seite, ausfuehrung, staerke, breite")->fetchAll();
    $var = array_map(function ($r) use ($gf) {
        $v = ['holz' => $r['holz'], 'profil' => $r['profil'], 'seite' => $r['seite'], 'ausfuehrung' => $r['ausfuehrung'],
            'breite' => (int)$r['breite'], 'staerke' => (int)$r['staerke']];
        if ($gf) {
            $v += ['id' => (int)$r['id'], 'ek_lfm' => (float)$r['ek_lfm'], 'gueltig_ab' => $r['gueltig_ab'], 'quelle' => $r['quelle']];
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
    if (!$ekSh) {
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
        'sicht_m2' => $sichtM2 === null ? null : round($sichtM2, 2), 'gesamt_m2' => round($gesamt, 2), 'gruppe' => $gruppe, 'hinweise' => $hinweise];

    if ($ekSh && $faktor) {
        $basis = $ekSh['ek_lfm'] / $b;                         // SH-Basis €/m²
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
            $res += ['ek_sh_lfm' => (float)$ekSh['ek_lfm'], 'ek_lfm' => (float)$ek['ek_lfm'], 'sh_basis_m2' => round($basis, 4), 'faktor' => $faktor,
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
    $pdo = db();
    $pdo->beginTransaction();
    $ins = $pdo->prepare('INSERT INTO preise (holz, profil, seite, ausfuehrung, breite, staerke, ek_lfm, gueltig_ab, quelle, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $dup = $pdo->prepare('SELECT COUNT(*) FROM preise WHERE holz=? AND profil=? AND seite=? AND ausfuehrung=? AND breite=? AND staerke=? AND gueltig_ab=? AND deleted_at IS NULL');
    foreach (preg_split('/\r\n|\r|\n/', trim($csv)) as $i => $line) {
        $c = array_map('trim', str_getcsv($line, ';'));
        if ($i === 0 && strtolower($c[0] ?? '') === 'holz') {
            continue;
        }
        if (count($c) < 8) {
            $skip[] = 'Zeile ' . ($i + 1) . ': zu wenige Spalten';
            continue;
        }
        [$holz, $profil, $seite, $ausf, $br, $stk, $ek, $ab] = $c;
        $quelle = $c[8] ?? '';
        $ek = str_replace(',', '.', $ek);
        if ($ek === '' || !is_numeric($ek) || (float)$ek <= 0) {
            $skip[] = 'Zeile ' . ($i + 1) . ': kein Preis (nicht verfügbar) – übersprungen';
            continue;
        }
        if (!isset(PROFILE[$profil]) || !in_array($seite, ['3S', '4S'], true) || !in_array($ausf, AUSFUEHRUNGEN, true)
            || !ctype_digit($br) || !ctype_digit($stk) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $ab) || $holz === '') {
            $skip[] = 'Zeile ' . ($i + 1) . ': ungültige Angaben';
            continue;
        }
        $dup->execute([$holz, $profil, $seite, $ausf, (int)$br, (int)$stk, $ab]);
        if ((int)$dup->fetchColumn() > 0) {
            $skip[] = 'Zeile ' . ($i + 1) . ': bereits vorhanden';
            continue;
        }
        $ins->execute([$holz, $profil, $seite, $ausf, (int)$br, (int)$stk, round((float)$ek, 4), $ab, mb_substr($quelle, 0, 200), $uid]);
        $n++;
    }
    $pdo->commit();
    audit($uid, 'preise_import', "$n Zeilen");
    return ['importiert' => $n, 'uebersprungen' => $skip];
}
