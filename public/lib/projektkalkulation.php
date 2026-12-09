<?php
declare(strict_types=1);
/**
 * Projektkalkulation mit Varianten (KALK-01…08) – mit Hans abgestimmt im Dezember 2026.
 *
 * Ablauf: Anfrage → Projektkalkulation (unverbindliche Preisindikation, Varianten, Versionen) → Kunde wählt eine Variante → Angebot.
 *
 * Preislogik je Variante (baut auf kalkulieren() und der Mengenstaffel auf):
 *  - Listenpreis = Verkaufspreis bei Faktor 2,00 (100–199 m²).
 *  - Unter 100 m² (Faktor 2,10 / 2,20): Mindermengenzuschlag wird automatisch verrechnet – der Verkauf kann ihn erlassen.
 *  - Ab 200 m² (Faktor 1,88 / 1,80 / 1,75): Mengenrabatt wird nur vorgeschlagen – der Verkauf kann ihn gewähren.
 *  - Danach Gruppenrabatt (frei wählbar), dann Sonderrabatt in €, Lieferung als Schätzwert.
 *  - Freigabe der Geschäftsführung nur, wenn der Holzpreis unter „Listenpreis − möglicher Mengenrabatt − Gruppenrabatt laut Kundengruppe“ fällt.
 *  - Mindest-DB 20 €/m² ist unantastbar – auch die Geschäftsführung kann nicht darunter freigeben.
 * Die Staffel zählt die Holzfläche (Brettmaß) der Variante.
 */

const PK_LISTE_FAKTOR = 2.00;
const PK_STATUS = ['entwurf', 'freigabe', 'freigegeben', 'versendet', 'angebot'];
const PK_KEYS = ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'I', 'J'];

function ensure_pk_schema(): void
{
    $pdo = db();
    $meta = 'created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT, created_by INTEGER, updated_by INTEGER, deleted_at TEXT';
    $pdo->exec("CREATE TABLE IF NOT EXISTS kalkulationen (id INTEGER PRIMARY KEY AUTOINCREMENT, firma_id INTEGER NOT NULL, nr TEXT NOT NULL,
        deal_id INTEGER, kunde_id INTEGER, projekt_id INTEGER, $meta)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS kalk_versionen (id INTEGER PRIMARY KEY AUTOINCREMENT, kalk_id INTEGER NOT NULL, nr INTEGER NOT NULL,
        status TEXT NOT NULL DEFAULT 'entwurf', daten TEXT NOT NULL, freigabe TEXT, versendet TEXT, angebot_id INTEGER, $meta,
        UNIQUE (kalk_id, nr))");
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_kalk_deal ON kalkulationen(deal_id)');
}

/** Alle Kalkulationen mit ihren Versionen (für das Interface). Enthält nur Eingaben – keine EK. */
function pk_liste(): array
{
    $pdo = db();
    $vers = [];
    foreach ($pdo->query('SELECT v.*, u.name AS von FROM kalk_versionen v LEFT JOIN users u ON u.id = v.created_by WHERE v.deleted_at IS NULL ORDER BY v.kalk_id, v.nr')->fetchAll() as $v) {
        $vers[(int)$v['kalk_id']][] = ['nr' => (int)$v['nr'], 'status' => $v['status'], 'daten' => json_decode($v['daten'], true) ?: [],
            'freigabe' => $v['freigabe'] ? json_decode($v['freigabe'], true) : null, 'versendet' => $v['versendet'] ? json_decode($v['versendet'], true) : null,
            'angebot' => (int)($v['angebot_id'] ?? 0), 'datum' => substr((string)($v['updated_at'] ?: $v['created_at']), 0, 10), 'von' => $v['von'] ?? ''];
    }
    return array_map(fn($k) => ['id' => (int)$k['id'], 'firma' => (int)$k['firma_id'], 'nr' => $k['nr'], 'deal' => (int)$k['deal_id'],
        'kunde' => (int)$k['kunde_id'], 'projekt' => (int)$k['projekt_id'], 'created' => $k['created_at'], 'versionen' => $vers[(int)$k['id']] ?? []],
        $pdo->query('SELECT * FROM kalkulationen WHERE deleted_at IS NULL ORDER BY id DESC')->fetchAll());
}

/** Eingaben einer Version prüfen und bereinigen */
function pk_input(array $in): array
{
    $vin = is_array($in['varianten'] ?? null) ? $in['varianten'] : [];
    $keys = [];
    foreach ($vin as $x) {
        $k = (string)($x['key'] ?? '');
        if (in_array($k, PK_KEYS, true) && !in_array($k, $keys, true)) {
            $keys[] = $k;
        }
    }
    if (!$keys) {
        throw new InputError('Mindestens eine Variante.');
    }
    $varianten = [];
    foreach ($keys as $k) {
        $x = array_values(array_filter($vin, fn($y) => (string)($y['key'] ?? '') === $k))[0];
        $varianten[] = ['key' => $k, 'name' => mb_substr(trim((string)($x['name'] ?? '')), 0, 80), 'mengenrabatt' => !empty($x['mengenrabatt']),
            'zuschlag_erlassen' => !empty($x['zuschlag_erlassen']), 'sonderrabatt' => round(max(0.0, min(1e7, (float)($x['sonderrabatt'] ?? 0))), 2)];
    }
    $holz = [];
    foreach (array_slice(is_array($in['holz'] ?? null) ? $in['holz'] : [], 0, 30) as $i => $h) {
        $holz[] = ['id' => preg_replace('/[^a-z0-9]/i', '', (string)($h['id'] ?? '')) ?: 'h' . $i,
            'familie' => mb_substr((string)($h['familie'] ?? ''), 0, 20), 'seite' => ($h['seite'] ?? '3S') === '4S' ? '4S' : '3S',
            'profil' => isset(PROFILE[$h['profil'] ?? '']) ? $h['profil'] : 'SH', 'breite' => max(0, (int)($h['breite'] ?? 0)),
            'staerke' => max(0, (int)($h['staerke'] ?? 21)), 'laenge' => max(0, (int)($h['laenge'] ?? 0)),
            'modus' => ($h['modus'] ?? 'sicht') === 'brett' ? 'brett' : 'sicht', 'menge' => max(0.0, min(1e6, (float)($h['menge'] ?? 0))),
            'sichtbreite' => max(0, (int)($h['sichtbreite'] ?? 0)), 'anwendung' => mb_substr(trim((string)($h['anwendung'] ?? '')), 0, 40),
            'var' => array_values(array_intersect($keys, array_map('strval', (array)($h['var'] ?? []))))];
    }
    $extras = [];
    foreach (array_slice(is_array($in['extras'] ?? null) ? $in['extras'] : [], 0, 30) as $i => $e) {
        $name = trim((string)($e['name'] ?? ''));
        if ($name === '') {
            throw new InputError('Jede Zusatzleistung braucht eine Bezeichnung.');
        }
        $vv = [];
        foreach ((array)($e['var'] ?? []) as $k => $m) {
            if (in_array((string)$k, $keys, true) && in_array($m, ['inkl', 'opt'], true)) {
                $vv[(string)$k] = $m;
            }
        }
        $extras[] = ['id' => preg_replace('/[^a-z0-9]/i', '', (string)($e['id'] ?? '')) ?: 'e' . $i, 'name' => mb_substr($name, 0, 150),
            'einheit' => mb_substr(trim((string)($e['einheit'] ?? 'Stk')), 0, 24) ?: 'Stk', 'menge' => max(0.0, min(1e7, (float)($e['menge'] ?? 0))),
            'preis' => round(max(0.0, min(1e6, (float)($e['preis'] ?? 0))), 2), 'var' => $vv ?: new stdClass(),
            'zb' => max(0, (int)($e['zb'] ?? 0)), 'auswahl' => mb_substr(trim((string)($e['auswahl'] ?? '')), 0, 60)];
    }
    $gruppe = isset(KUNDENGRUPPEN[$in['gruppe'] ?? '']) ? (string)$in['gruppe'] : 'Privat';
    $rabatt = (float)($in['rabatt'] ?? KUNDENGRUPPEN[$gruppe] * 100);
    if ($rabatt < 0 || $rabatt > 50) {
        throw new InputError('Der Rabatt muss zwischen 0 und 50 % liegen.');
    }
    $art = ($in['lieferung']['art'] ?? 'lieferung') === 'abholung' ? 'abholung' : 'lieferung';
    return ['gruppe' => $gruppe, 'rabatt' => round($rabatt, 2), 'holz' => $holz, 'extras' => $extras, 'varianten' => $varianten,
        'lieferung' => ['art' => $art, 'betrag' => $art === 'lieferung' ? round(max(0.0, min(1e6, (float)($in['lieferung']['betrag'] ?? 0))), 2) : 0.0]];
}

/** Rechnet alle Varianten einer Version. EK und DB nur für die Geschäftsführung. */
function pk_rechnen(array $d, bool $gf): array
{
    $d = pk_input($d);
    $gmax = KUNDENGRUPPEN[$d['gruppe']];
    $g = $d['rabatt'] / 100;
    // Material und Basispreis je Holzposition (einmal, auch wenn sie in mehreren Varianten vorkommt)
    $basis = [];
    foreach ($d['holz'] as $h) {
        $params = array_intersect_key($h, array_flip(['familie', 'seite', 'profil', 'breite', 'staerke', 'laenge', 'modus', 'menge', 'sichtbreite']));
        if ($params['modus'] === 'sicht' && $params['sichtbreite'] <= 0) {
            $params['sichtbreite'] = max(1, $params['breite'] - 10);      // Annahme, falls keine Sichtbreite angegeben
        }
        try {
            $r = kalkulieren($params + ['gruppe' => 'Privat', 'gesamt_m2' => 150], true);
            $fehler = isset($r['sh_basis_m2']) ? null : ($r['sperre'][0] ?? 'Kein Preis vorhanden.');
        } catch (InputError $e) {
            $r = [];
            $fehler = $e->getMessage();
        }
        $basis[$h['id']] = ['h' => $h, 'r' => $r, 'fehler' => $fehler];
    }
    $out = [];
    foreach ($d['varianten'] as $va) {
        $rows = array_values(array_filter($basis, fn($b) => in_array($va['key'], $b['h']['var'], true)));
        $m2 = array_sum(array_map(fn($b) => $b['fehler'] ? 0 : (float)$b['r']['brett_m2'], $rows));
        $hinweise = [];
        $fehler = array_values(array_filter(array_map(fn($b) => $b['fehler'], $rows)));
        $f = staffel_faktor($m2);
        if ($rows && !$fehler && $f === 0.0) {
            if (regel_sperrt('min_25')) {
                $fehler[] = 'Unter 25 m² Brettmaß kein Projektgeschäft – bitte über den Onlineshop bzw. als Lagerpaket.';
            }
            $f = 2.20;
        }
        if ($f === null) {
            $f = 1.75;
            $hinweise[] = 'Über 500 m²: gerechnet mit Faktor 1,75 – Preis bitte mit der Geschäftsführung abstimmen.';
        }
        $holz = [];
        $grenze = $ek = $mrMoeglich = $mr = $zuErlassen = 0.0;
        foreach ($rows as $b) {
            $h = $b['h'];
            $r = $b['r'];
            $z = ['id' => $h['id'], 'anwendung' => $h['anwendung'], 'menge' => $h['menge'], 'modus' => $h['modus'], 'fehler' => $b['fehler']];
            if ($b['fehler']) {
                $holz[] = $z + ['produkt' => $r['produkt'] ?? (famName($h['familie']) ?: 'Produkt')];
                continue;
            }
            $bm = (float)$r['brett_m2'];
            $sb = (float)$r['sh_basis_m2'];
            $auf = (float)$r['aufschlag'];
            $fZeile = ($f > PK_LISTE_FAKTOR && !$va['zuschlag_erlassen']) ? $f : PK_LISTE_FAKTOR;
            $preis = round($sb * $fZeile * (1 - $g) + $auf, 2);
            $summe = round($preis * $bm, 2);
            $moeg = $f < PK_LISTE_FAKTOR ? round($sb * (PK_LISTE_FAKTOR - $f) * (1 - $g) * $bm, 2) : 0.0;
            $mrMoeglich += $moeg;
            $mr += $va['mengenrabatt'] ? $moeg : 0.0;
            $zuErlassen += ($f > PK_LISTE_FAKTOR && $va['zuschlag_erlassen']) ? round($sb * ($f - PK_LISTE_FAKTOR) * (1 - $g) * $bm, 2) : 0.0;
            $grenze += ($sb * min(PK_LISTE_FAKTOR, $f) * (1 - $gmax) + $auf) * $bm;
            $ek += (float)$r['ek_m2'] * $bm;
            $holz[] = $z + ['produkt' => $r['produkt'], 'sku' => $r['sku'], 'familie' => $h['familie'], 'seite' => $r['seite'], 'profil' => $r['profil'],
                'profil_de' => $r['profil_de'], 'breite' => $r['breite'], 'staerke' => $r['staerke'], 'laenge' => $r['laenge'],
                'bretter' => $r['bretter'], 'lfm' => $r['lfm'], 'brett_m2' => $r['brett_m2'], 'sicht_m2' => $r['sicht_m2'],
                'listenpreis' => round($sb * PK_LISTE_FAKTOR + $auf, 2), 'zuschlag' => $fZeile > PK_LISTE_FAKTOR, 'preis_m2' => $preis, 'summe' => $summe,
                // für den Kunden: Preis vor seinem Rabatt – der Rabatt steht als eigene Zeile „Ihr Rabatt“
                'preis_vor' => round($sb * $fZeile + $auf, 2), 'summe_vor' => round(round($sb * $fZeile + $auf, 2) * $bm, 2)];
        }
        $ex = array_map(fn($e) => $e + ['modus' => ((array)$e['var'])[$va['key']] ?? null, 'summe' => round($e['menge'] * $e['preis'], 2)], $d['extras']);
        $inkl = array_values(array_filter($ex, fn($e) => $e['modus'] === 'inkl'));
        $opt = array_values(array_filter($ex, fn($e) => $e['modus'] === 'opt'));
        $holzSumme = round(array_sum(array_column($holz, 'summe')), 2);
        $holzNetto = round($holzSumme - $mr, 2);
        $sonder = $va['sonderrabatt'];
        $lief = $d['lieferung']['betrag'];
        $dbM2 = $m2 > 0 ? ($holzNetto - $sonder - $ek) / $m2 : null;
        $dbOk = $dbM2 === null || round($dbM2, 2) >= MINDEST_DB;
        $leer = !$rows;
        $x = ['key' => $va['key'], 'name' => $va['name'] ?: (implode(' + ', array_unique(array_column($holz, 'produkt'))) ?: 'Variante ' . $va['key']),
            'name_auto' => $va['name'] === '', 'holz' => $holz, 'inkl' => $inkl, 'opt' => $opt, 'm2' => round($m2, 2),
            'holz_summe' => $holzSumme, 'rabatt_pct' => $d['rabatt'], 'rabatt_summe' => round(array_sum(array_map(fn($z) => (float)($z['summe_vor'] ?? 0), $holz)) - $holzSumme, 2),
            'mengenrabatt' => round($mr, 2), 'mr_moeglich' => round($mrMoeglich, 2), 'zuschlag_erlassen' => round($zuErlassen, 2),
            'hat_zuschlag' => $f > PK_LISTE_FAKTOR && $rows && !$fehler, 'extras_summe' => round(array_sum(array_column($inkl, 'summe')), 2), 'sonderrabatt' => $sonder,
            'lieferung' => $lief, 'liefer_art' => $d['lieferung']['art'], 'summe' => round($holzNetto + array_sum(array_column($inkl, 'summe')) - $sonder + $lief, 2),
            'fehler' => $fehler, 'hinweise' => $hinweise, 'leer' => $leer,
            'unter_grenze' => !$leer && !$fehler && ($holzNetto - $sonder) < $grenze - 0.01 * $m2 - 0.05, 'db_ok' => $dbOk,   // Toleranz: Cent-Rundung je m²
            'einstellungen' => ['mengenrabatt' => $va['mengenrabatt'], 'zuschlag_erlassen' => $va['zuschlag_erlassen']]];
        if ($gf) {
            $x += ['faktor' => $f, 'ek' => round($ek, 2), 'db_m2' => $dbM2 === null ? null : round($dbM2, 2), 'db_summe' => round($holzNetto - $sonder - $ek, 2), 'grenze' => round($grenze, 2)];
        }
        $out[] = $x;
    }
    usort($out, fn($a, $b) => [$a['leer'], $a['summe']] <=> [$b['leer'], $b['summe']]);
    $aktiv = array_filter($out, fn($x) => !$x['leer']);
    return ['varianten' => $out, 'gruppe' => $d['gruppe'], 'rabatt' => $d['rabatt'], 'gruppe_max' => $gmax * 100,
        'freigabe_noetig' => (bool)array_filter($aktiv, fn($x) => $x['unter_grenze']),
        'gesperrt' => (bool)array_filter($aktiv, fn($x) => $x['fehler'] || !$x['db_ok']),
        'sendbar' => $aktiv && !array_filter($aktiv, fn($x) => $x['fehler'] || !$x['db_ok'])];
}

function famName(string $code): string
{
    $st = db()->prepare('SELECT name FROM produktfamilien WHERE code = ?');
    $st->execute([$code]);
    return (string)($st->fetchColumn() ?: '');
}

function pk_holen(int $id): array
{
    $st = db()->prepare('SELECT * FROM kalkulationen WHERE id = ? AND deleted_at IS NULL');
    $st->execute([$id]);
    return $st->fetch() ?: throw new InputError('Kalkulation nicht gefunden.');
}

function pk_version(int $kid, int $nr): array
{
    $st = db()->prepare('SELECT * FROM kalk_versionen WHERE kalk_id = ? AND nr = ? AND deleted_at IS NULL');
    $st->execute([$kid, $nr]);
    $v = $st->fetch() ?: throw new InputError('Version nicht gefunden.');
    $v['daten'] = json_decode($v['daten'], true) ?: [];
    return $v;
}

function gruppe_fuer_kunde(int $kundeId): string
{
    $st = db()->prepare('SELECT rolle FROM kunden WHERE id = ?');
    $st->execute([$kundeId]);
    $rolle = (string)$st->fetchColumn();
    if (in_array($rolle, ['Holzbaumeister / Zimmerer', 'Tischler', 'Handwerker'], true)) {
        return 'Handwerker / Zimmerer';
    }
    return $rolle === 'Händler' ? 'Großhandel' : 'Privat';
}

/** Neue Kalkulation an einer Anfrage (Verkaufschance). Optional mit Startdaten (z. B. aus der Schnellkalkulation). */
function pk_neu(array $in, int $uid): array
{
    $pdo = db();
    $st = $pdo->prepare('SELECT * FROM deals WHERE id = ? AND deleted_at IS NULL');
    $st->execute([(int)($in['deal'] ?? 0)]);
    $deal = $st->fetch() ?: throw new InputError('Bitte eine Anfrage wählen.');
    $firma = (int)$deal['firma_id'];
    $pre = '';
    foreach (load_settings()['gesellschaften'] ?? [] as $gs) {
        if ((int)$gs['id'] === $firma) {
            $pre = preg_replace('/[^A-Z0-9]/', '', strtoupper((string)($gs['praefix'] ?? '')));
        }
    }
    $jahr = date('Y');
    $st = $pdo->prepare('SELECT COUNT(*) FROM kalkulationen WHERE firma_id = ? AND nr LIKE ?');
    $st->execute([$firma, '%-' . $jahr . '-%']);
    $nr = 'KA-' . ($pre !== '' ? $pre . '-' : '') . $jahr . '-' . sprintf('%03d', (int)$st->fetchColumn() + 1);
    $gruppe = gruppe_fuer_kunde((int)$deal['kunde_id']);
    $start = is_array($in['daten'] ?? null) ? $in['daten'] : [];
    $daten = pk_input(($start ?: ['holz' => [], 'extras' => []]) + ['gruppe' => $gruppe, 'rabatt' => KUNDENGRUPPEN[$gruppe] * 100,
        'varianten' => [['key' => 'A']], 'lieferung' => ['art' => 'lieferung', 'betrag' => 0]]);
    $pdo->beginTransaction();
    $pdo->prepare('INSERT INTO kalkulationen (firma_id, nr, deal_id, kunde_id, projekt_id, created_by) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$firma, $nr, (int)$deal['id'], (int)$deal['kunde_id'], $deal['projekt_id'] ?: null, $uid]);
    $id = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO kalk_versionen (kalk_id, nr, status, daten, created_by) VALUES (?, 1, 'entwurf', ?, ?)")
        ->execute([$id, json_encode($daten, JSON_UNESCAPED_UNICODE), $uid]);
    $pdo->commit();
    audit($uid, 'kalk_neu', $nr);
    return ['id' => $id, 'nr' => $nr];
}

function pk_speichern(array $in, int $uid): array
{
    $k = pk_holen((int)($in['id'] ?? 0));
    $v = pk_version((int)$k['id'], (int)($in['v'] ?? 0));
    if ($v['status'] !== 'entwurf') {
        throw new InputError('Diese Version ist abgeschlossen – bitte „Neue Version“ anlegen.');
    }
    $daten = pk_input((array)($in['daten'] ?? []));
    db()->prepare('UPDATE kalk_versionen SET daten = ?, updated_at = CURRENT_TIMESTAMP, updated_by = ? WHERE id = ?')
        ->execute([json_encode($daten, JSON_UNESCAPED_UNICODE), $uid, (int)$v['id']]);
    return ['ok' => true];
}

function pk_neue_version(int $kid, int $uid): array
{
    $k = pk_holen($kid);
    $pdo = db();
    $st = $pdo->prepare("SELECT COUNT(*) FROM kalk_versionen WHERE kalk_id = ? AND status IN ('entwurf','freigabe') AND deleted_at IS NULL");
    $st->execute([$kid]);
    if ((int)$st->fetchColumn() > 0) {
        throw new InputError('Es gibt bereits eine offene Version.');
    }
    $st = $pdo->prepare('SELECT * FROM kalk_versionen WHERE kalk_id = ? AND deleted_at IS NULL ORDER BY nr DESC LIMIT 1');
    $st->execute([$kid]);
    $last = $st->fetch();
    $nr = (int)$last['nr'] + 1;
    $pdo->prepare("INSERT INTO kalk_versionen (kalk_id, nr, status, daten, created_by) VALUES (?, ?, 'entwurf', ?, ?)")->execute([$kid, $nr, $last['daten'], $uid]);
    audit($uid, 'kalk_version', $k['nr'] . '/V' . $nr);
    return ['nr' => $nr];
}

function pk_freigabe_anfragen(array $in, int $uid): array
{
    $k = pk_holen((int)($in['id'] ?? 0));
    $v = pk_version((int)$k['id'], (int)($in['v'] ?? 0));
    if ($v['status'] !== 'entwurf') {
        throw new InputError('Freigabe kann nur für einen Entwurf angefragt werden.');
    }
    $r = pk_rechnen($v['daten'], true);
    if ($r['gesperrt']) {
        throw new InputError('Dieser Preis ist nicht möglich – bitte Preis anpassen.');
    }
    if (!$r['freigabe_noetig']) {
        throw new InputError('Für diese Version ist keine Freigabe nötig.');
    }
    $pdo = db();
    $wer = user_name($pdo, $uid);
    $grund = mb_substr(trim((string)($in['grund'] ?? '')), 0, 500);
    $pdo->prepare("UPDATE kalk_versionen SET status = 'freigabe', freigabe = ?, updated_at = CURRENT_TIMESTAMP, updated_by = ? WHERE id = ?")
        ->execute([json_encode(['status' => 'angefragt', 'von' => $wer, 'am' => date('Y-m-d'), 'grund' => $grund], JSON_UNESCAPED_UNICODE), $uid, (int)$v['id']]);
    $titel = "Freigabe Kalkulation {$k['nr']}/V{$v['nr']}: Preis unter Gruppenpreis (von $wer)";
    $pdo->prepare("INSERT INTO aufgaben (titel, wer, bis, erledigt, firma_id, deal_id, kunde_id, projekt_id, von, typ, kat, prio, abteilung, notiz, created_by)
        VALUES (?, 'Geschäftsführung', date('now','localtime'), 0, ?, ?, ?, ?, ?, 'Info', 'job', '1', 'Geschäftsführung', ?, ?)")
        ->execute([$titel, (int)$k['firma_id'], $k['deal_id'] ?: null, $k['kunde_id'] ?: null, $k['projekt_id'] ?: null, $wer,
            ($grund !== '' ? 'Grund: ' . $grund . "\n" : '') . 'Im BRM-ERP unter Kalkulation öffnen und freigeben oder ablehnen.', $uid]);
    mail_gf($titel, "$wer bittet um Freigabe.\n\nKalkulation: {$k['nr']} Version {$v['nr']}\n" . ($grund !== '' ? "Grund: $grund\n" : '')
        . "\nBitte im BRM-ERP unter „Kalkulation“ öffnen und freigeben oder ablehnen.");
    audit($uid, 'kalk_freigabe_angefragt', $k['nr'] . '/V' . $v['nr']);
    return ['ok' => true];
}

function pk_entscheiden(array $in, int $uid): array
{
    if (!hat_rolle($uid, ['Geschäftsführung'])) {
        throw new InputError('Freigeben darf nur die Geschäftsführung.');
    }
    $k = pk_holen((int)($in['id'] ?? 0));
    $v = pk_version((int)$k['id'], (int)($in['v'] ?? 0));
    if ($v['status'] !== 'freigabe') {
        throw new InputError('Keine offene Freigabe.');
    }
    $ok = !empty($in['ok']);
    if ($ok && pk_rechnen($v['daten'], true)['gesperrt']) {
        throw new InputError('Mindest-Deckungsbeitrag 20 €/m² unterschritten – das kann niemand freigeben.');
    }
    $pdo = db();
    $wer = user_name($pdo, $uid);
    $fg = json_decode((string)$v['freigabe'], true) ?: [];
    $fg = ['status' => $ok ? 'erteilt' : 'abgelehnt', 'durch' => $wer, 'entschieden' => date('Y-m-d'), 'kommentar' => mb_substr(trim((string)($in['kommentar'] ?? '')), 0, 500)] + $fg;
    $pdo->prepare('UPDATE kalk_versionen SET status = ?, freigabe = ?, updated_at = CURRENT_TIMESTAMP, updated_by = ? WHERE id = ?')
        ->execute([$ok ? 'freigegeben' : 'entwurf', json_encode($fg, JSON_UNESCAPED_UNICODE), $uid, (int)$v['id']]);
    $pdo->prepare("UPDATE aufgaben SET erledigt = 1, erledigt_am = datetime('now'), ergebnis = ? WHERE erledigt = 0 AND wer = 'Geschäftsführung' AND titel LIKE ?")
        ->execute([$ok ? 'Freigegeben' : 'Abgelehnt', 'Freigabe Kalkulation ' . $k['nr'] . '/V' . $v['nr'] . ':%']);
    if (($fg['von'] ?? '') !== '') {
        $pdo->prepare("INSERT INTO aufgaben (titel, wer, bis, erledigt, firma_id, deal_id, kunde_id, projekt_id, von, typ, kat, prio, notiz, created_by)
            VALUES (?, ?, date('now','localtime'), 0, ?, ?, ?, ?, ?, 'Info', 'job', '2', ?, ?)")
            ->execute(["Kalkulation {$k['nr']}/V{$v['nr']}: Freigabe " . ($ok ? 'erteilt' : 'abgelehnt'), $fg['von'], (int)$k['firma_id'], $k['deal_id'] ?: null,
                $k['kunde_id'] ?: null, $k['projekt_id'] ?: null, $wer, $fg['kommentar'], $uid]);
    }
    audit($uid, $ok ? 'kalk_freigegeben' : 'kalk_abgelehnt', $k['nr'] . '/V' . $v['nr']);
    return ['ok' => true];
}

/** Prüft, ob eine Version an den Kunden gehen bzw. zum Angebot werden darf */
function pk_sendbar(array $v): array
{
    if ($v['status'] === 'freigabe') {
        throw new InputError('Die Freigabe der Geschäftsführung ist noch offen.');
    }
    $r = pk_rechnen($v['daten'], true);
    if (!$r['sendbar']) {
        throw new InputError('Dieser Preis ist nicht möglich – bitte Preis anpassen oder die Geschäftsführung kontaktieren.');
    }
    if ($v['status'] === 'entwurf' && $r['freigabe_noetig']) {
        throw new InputError('Preis liegt unter dem Gruppenpreis – bitte zuerst die Freigabe anfragen.');
    }
    return $r;
}

function pk_versendet(array $in, int $uid): array
{
    $k = pk_holen((int)($in['id'] ?? 0));
    $v = pk_version((int)$k['id'], (int)($in['v'] ?? 0));
    $r = pk_sendbar($v);
    $wahl = array_map('strval', (array)($in['varianten'] ?? []));
    $keys = array_values(array_filter(array_column(array_filter($r['varianten'], fn($x) => !$x['leer']), 'key'), fn($x) => in_array($x, $wahl, true)));
    if (!$keys) {
        throw new InputError('Mindestens eine Variante auswählen.');
    }
    $pdo = db();
    $wer = user_name($pdo, $uid);
    $pdo->prepare('UPDATE kalk_versionen SET status = ?, versendet = ?, updated_at = CURRENT_TIMESTAMP, updated_by = ? WHERE id = ?')
        ->execute([$v['status'] === 'angebot' ? 'angebot' : 'versendet', json_encode(['am' => date('Y-m-d'), 'von' => $wer, 'varianten' => $keys]), $uid, (int)$v['id']]);
    if ($k['deal_id']) {
        $st = $pdo->prepare('SELECT * FROM deals WHERE id = ?');
        $st->execute([(int)$k['deal_id']]);
        $deal = $st->fetch();
        if ($deal && in_array($deal['stage'], PHASEN_OFFEN, true)) {
            $g = array_values(array_filter($r['varianten'], fn($x) => in_array($x['key'], $keys, true)))[0];
            $bis = date('Y-m-d', strtotime('+7 days'));
            $pdo->prepare('UPDATE deals SET wert = ?, m2 = ?, updated_at = CURRENT_TIMESTAMP, updated_by = ? WHERE id = ?')
                ->execute([$g['summe'], round($g['m2']), $uid, (int)$deal['id']]);
            // Nachfassen ist ein „nächster Schritt“ der Anfrage (zählt für die Regel „immer ein offener Schritt“)
            schritte_ersetzen($pdo, (int)$deal['id'], "Kalkulation {$k['nr']} nachfassen", (string)($deal['betreuer'] ?: $wer), $wer);
            $pdo->prepare("INSERT INTO aufgaben (titel, wer, bis, erledigt, firma_id, deal_id, kunde_id, projekt_id, von, kat, prio, thema, notiz, schritt, created_by)
                VALUES (?, ?, ?, 0, ?, ?, ?, ?, ?, 'job', '2', 'Rückruf', ?, 1, ?)")
                ->execute(["Kalkulation {$k['nr']} nachfassen – welche Variante passt?", $deal['betreuer'] ?: $wer, $bis, (int)$k['firma_id'], (int)$deal['id'],
                    (int)$deal['kunde_id'], $deal['projekt_id'] ?: null, $wer, 'Versendet: Variante ' . implode(', ', $keys), $uid]);
            schritte_sync($pdo, (int)$deal['id']);
            $pdo->prepare("INSERT INTO verlauf (firma_id, deal_id, kunde_id, art, ergebnis, notiz, wer, datum, created_by) VALUES (?, ?, ?, 'Notiz', ?, ?, ?, date('now','localtime'), ?)")
                ->execute([(int)$k['firma_id'], (int)$deal['id'], (int)$deal['kunde_id'], 'Kalkulation versendet',
                    "{$k['nr']}/V{$v['nr']} · " . count($keys) . ' Variante(n) · ab ' . number_format($g['summe'], 2, ',', '.') . ' € netto', $wer, $uid]);
        }
    }
    audit($uid, 'kalk_versendet', $k['nr'] . '/V' . $v['nr']);
    return ['ok' => true];
}

/** Kalkulation löschen (ausblenden, nicht endgültig) – der Kundenlink wird gesperrt; ein bereits erstelltes Angebot bleibt */
function pk_loeschen(int $id, int $uid): array
{
    $k = pk_holen($id);
    $pdo = db();
    $pdo->prepare('UPDATE kalkulationen SET deleted_at = CURRENT_TIMESTAMP, updated_by = ? WHERE id = ?')->execute([$uid, $id]);
    $pdo->prepare('UPDATE kalk_versionen SET deleted_at = CURRENT_TIMESTAMP, updated_by = ? WHERE kalk_id = ? AND deleted_at IS NULL')->execute([$uid, $id]);
    $pdo->prepare('UPDATE kundenlinks SET gesperrt = 1, updated_at = CURRENT_TIMESTAMP, updated_by = ? WHERE kalk_id = ?')->execute([$uid, $id]);
    audit($uid, 'kalk_geloescht', $k['nr']);
    return ['ok' => true];
}

/** Kunde hat gewählt → Angebot (Entwurf) mit genau den Werten der Variante. Positionen als feste Preise. */
function pk_angebot(array $in, int $uid): array
{
    $k = pk_holen((int)($in['id'] ?? 0));
    $v = pk_version((int)$k['id'], (int)($in['v'] ?? 0));
    // Wahl des Kunden (Kundenlink): anderes Profil je Holzposition, Farbe/Länge beim Zubehör
    $prof = (array)($in['profile'] ?? []);
    if ($prof) {
        foreach ($v['daten']['holz'] as &$hh) {
            if (isset($prof[$hh['id']]) && isset(PROFILE[$prof[$hh['id']]])) {
                $hh['profil'] = $prof[$hh['id']];
            }
        }
        unset($hh);
    }
    $ausw = (array)($in['auswahl'] ?? []);
    foreach ($v['daten']['extras'] as &$ee) {
        if (isset($ausw[$ee['id']]) && ($ee['zb'] ?? 0)) {
            $neu = mb_substr(trim((string)$ausw[$ee['id']]), 0, 60);
            $ee['name'] = trim(str_replace((string)($ee['auswahl'] ?? ''), '', $ee['name']), ' ·') . ($neu !== '' ? ' · ' . $neu : '');
            $ee['auswahl'] = $neu;
        }
    }
    unset($ee);
    $r = pk_sendbar($v);
    $va = array_values(array_filter($r['varianten'], fn($x) => $x['key'] === (string)($in['variante'] ?? '') && !$x['leer']))[0] ?? null;
    if (!$va) {
        throw new InputError('Bitte eine Variante wählen.');
    }
    $wahl = array_map('strval', (array)($in['optionen'] ?? []));
    $pos = [];
    foreach ($va['holz'] as $h) {
        $src = array_values(array_filter($v['daten']['holz'], fn($x) => $x['id'] === $h['id']))[0];
        $params = array_intersect_key($src, array_flip(['familie', 'seite', 'profil', 'breite', 'staerke', 'laenge', 'modus', 'menge', 'sichtbreite']));
        if ($params['modus'] === 'sicht' && (int)$params['sichtbreite'] <= 0) {
            $params['sichtbreite'] = max(1, (int)$params['breite'] - 10);
        }
        $pos[] = ['typ' => 'holz', 'art' => 'haupt', 'params' => $params + ['fix' => $h['preis_m2']], 't2' => $h['anwendung']];
    }
    if ($va['mengenrabatt'] > 0) {
        $pos[] = ['typ' => 'frei', 'art' => 'haupt', 't' => 'Mengenrabatt', 'm' => 1, 'p' => -$va['mengenrabatt'], 'einheit' => 'pausch.'];
    }
    foreach ($va['inkl'] as $e) {
        $pos[] = ['typ' => 'frei', 'art' => 'haupt', 't' => $e['name'], 'm' => $e['menge'], 'p' => $e['preis'], 'einheit' => $e['einheit']];
    }
    foreach ($va['opt'] as $e) {
        $pos[] = ['typ' => 'frei', 'art' => in_array($e['id'], $wahl, true) ? 'haupt' : 'optional', 't' => $e['name'], 'm' => $e['menge'], 'p' => $e['preis'], 'einheit' => $e['einheit']];
    }
    if ($va['sonderrabatt'] > 0) {
        $pos[] = ['typ' => 'frei', 'art' => 'haupt', 't' => 'Sonderrabatt', 'm' => 1, 'p' => -$va['sonderrabatt'], 'einheit' => 'pausch.'];
    }
    if ($va['liefer_art'] === 'lieferung' && $va['lieferung'] > 0) {
        $pos[] = ['typ' => 'fracht', 'art' => 'haupt', 't' => 'Lieferung (Schätzwert, Verrechnung nach Aufwand)', 'm' => 1, 'p' => $va['lieferung'], 'einheit' => 'pausch.'];
    }
    $pdo = db();
    $pre = '';
    foreach (load_settings()['gesellschaften'] ?? [] as $gs) {
        if ((int)$gs['id'] === (int)$k['firma_id']) {
            $pre = (string)($gs['praefix'] ?? '');
        }
    }
    $jahr = date('Y');
    $st = $pdo->prepare('SELECT COUNT(*) FROM auftraege WHERE firma_id = ? AND nr LIKE ?');
    $st->execute([(int)$k['firma_id'], '%-' . $jahr . '-%']);
    $nr = 'AN-' . ($pre ?: 'X') . '-' . $jahr . '-' . sprintf('%03d', (int)$st->fetchColumn() + 1);
    $id = save_record('auftraege', ['firma' => (int)$k['firma_id'], 'nr' => $nr, 'kunde' => (int)$k['kunde_id'], 'datum' => date('Y-m-d'), 'status' => 'Entwurf',
        'projekt' => (int)$k['projekt_id'], 'gueltig_bis' => date('Y-m-d', strtotime('+30 days')), 'gruppe' => $r['gruppe'], 'skonto' => false,
        'betreuer' => user_name($pdo, $uid), 'notiz' => "Grundlage: Ihre Kalkulation {$k['nr']} (Variante {$va['key']}: {$va['name']}).", 'pos' => $pos], $uid, true);
    $pdo->prepare("UPDATE kalk_versionen SET status = 'angebot', angebot_id = ?, updated_at = CURRENT_TIMESTAMP, updated_by = ? WHERE id = ?")->execute([$id, $uid, (int)$v['id']]);
    audit($uid, 'kalk_angebot', $k['nr'] . '/V' . $v['nr'] . ' → ' . $nr);
    return ['id' => $id, 'nr' => $nr];
}
