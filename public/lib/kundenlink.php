<?php
declare(strict_types=1);
/**
 * Kundenlink zur Kalkulation (Dez. 2026, mit Hans abgestimmt):
 * Der Kunde sieht ohne Anmeldung nur diese eine Preisindikation (keine EK/DB/internen Werte),
 * kann eine Variante wählen und das verbindliche Angebot anfordern, Fragen stellen, Rückruf und Muster anfordern.
 * Jede Aktion wird eine Aufgabe für den Projektleiter und landet im Projektverlauf.
 * Link: lang und zufällig, 30 Tage gültig, jederzeit sperrbar, nicht in Suchmaschinen.
 */

const KLINK_TAGE = 30;
const KLINK_MAX_AKTIONEN_TAG = 30;

function ensure_klink_schema(): void
{
    $pdo = db();
    $pdo->exec("CREATE TABLE IF NOT EXISTS kundenlinks (id INTEGER PRIMARY KEY AUTOINCREMENT, token TEXT NOT NULL UNIQUE, kalk_id INTEGER NOT NULL,
        firma_id INTEGER, varianten TEXT NOT NULL DEFAULT '[]', gueltig_bis TEXT NOT NULL, gesperrt INTEGER NOT NULL DEFAULT 0,
        oeffnungen INTEGER NOT NULL DEFAULT 0, geoeffnet_erst TEXT, geoeffnet_zuletzt TEXT, gewaehlt TEXT, gewaehlt_am TEXT,
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, created_by INTEGER, updated_at TEXT, updated_by INTEGER)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS kundenlink_log (id INTEGER PRIMARY KEY AUTOINCREMENT, link_id INTEGER NOT NULL, art TEXT NOT NULL,
        text TEXT NOT NULL DEFAULT '', created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_klink_kalk ON kundenlinks(kalk_id)');
    $cols = array_column($pdo->query('PRAGMA table_info(kundenlinks)')->fetchAll(), 'name');
    if (!in_array('konfig', $cols, true)) {
        $pdo->exec('ALTER TABLE kundenlinks ADD COLUMN konfig TEXT'); // Wahl des Kunden: Profile, Zubehör (Farbe/Länge)
    }
    foreach (['version_nr' => 'INTEGER', 'gesendet_am' => 'TEXT', 'erinnert' => "TEXT NOT NULL DEFAULT ''"] as $c => $t) {
        if (!in_array($c, $cols, true)) {
            $pdo->exec("ALTER TABLE kundenlinks ADD COLUMN $c $t"); // Version, die der Kunde sieht · Basis für Erinnerungen · erledigte Erinnerungen
        }
    }
}

/**
 * Was der Kunde ändern darf: je Holzposition andere Profile in gleicher Stärke × Breite (mit Preisunterschied der Variante),
 * und optionales Zubehör mit Farbe/Länge. Breiten, Längen und Dimensionen bleiben fest.
 */
function klink_optionen(array $x): array
{
    $daten = json_decode((string)$x['v']['daten'], true) ?: [];
    $basis = [];
    foreach ($x['varianten'] as $va) {
        $basis[$va['key']] = (float)$va['summe'];
    }
    $profile = [];
    foreach ($daten['holz'] ?? [] as $i => $h) {
        foreach (array_keys(PROFILE) as $p) {
            if ($p === $h['profil'] || $p === 'SP') {
                continue;
            }
            $d2 = $daten;
            $d2['holz'][$i]['profil'] = $p;
            try {
                $r2 = pk_rechnen($d2, false);
            } catch (Throwable $e) {
                continue;
            }
            foreach ($r2['varianten'] as $v2) {
                if (!isset($basis[$v2['key']]) || $v2['fehler'] || !in_array($h['id'], array_column($v2['holz'], 'id'), true)) {
                    continue;
                }
                $profile[$v2['key']][$h['id']][] = ['profil' => $p, 'name' => PROFILE[$p][0], 'delta' => round($v2['summe'] - $basis[$v2['key']], 2)];
            }
        }
    }
    $zb = [];
    foreach (zubehoer_liste(false) as $z) {
        $zb[$z['id']] = $z;
    }
    return ['profile' => $profile, 'zubehoer' => $zb];
}

/** Für das Interface: Status der Links je Kalkulation */
function klink_liste(): array
{
    $log = [];
    foreach (db()->query("SELECT link_id, art, text, created_at FROM kundenlink_log WHERE art <> 'offen' ORDER BY id")->fetchAll() as $l) {
        $log[(int)$l['link_id']][] = ['art' => $l['art'], 'text' => $l['text'], 'am' => $l['created_at']];
    }
    return array_map(fn($r) => ['id' => (int)$r['id'], 'kalk' => (int)$r['kalk_id'], 'token' => $r['token'], 'varianten' => json_decode($r['varianten'], true) ?: [],
        'gueltig_bis' => $r['gueltig_bis'], 'gesperrt' => (bool)$r['gesperrt'], 'oeffnungen' => (int)$r['oeffnungen'],
        'erst' => $r['geoeffnet_erst'], 'zuletzt' => $r['geoeffnet_zuletzt'], 'gewaehlt' => $r['gewaehlt'], 'gewaehlt_am' => $r['gewaehlt_am'],
        'created' => $r['created_at'], 'log' => $log[(int)$r['id']] ?? [], 'konfig' => $r['konfig'] ? json_decode($r['konfig'], true) : null],
        db()->query('SELECT * FROM kundenlinks ORDER BY id DESC')->fetchAll());
}

/** Link erstellen (oder den bestehenden aktiven Link dieser Kalkulation verlängern). Markiert die Version als versendet. */
function klink_neu(array $in, int $uid): array
{
    $k = pk_holen((int)($in['id'] ?? 0));
    $v = pk_version((int)$k['id'], (int)($in['v'] ?? 0));
    $r = pk_sendbar($v); // prüft Freigabe und Preise – „versendet“ markiert der Mitarbeiter selbst
    $wahl = array_map('strval', (array)($in['varianten'] ?? []));
    $keys = array_values(array_filter(array_column(array_filter($r['varianten'], fn($x) => !$x['leer']), 'key'), fn($x) => in_array($x, $wahl, true)));
    if (!$keys) {
        throw new InputError('Mindestens eine Variante auswählen.');
    }
    $pdo = db();
    // Was beim Kunden ist, bleibt unverändert: die Version wird gesperrt (versendet). Ändern geht nur über „Neue Version“.
    if (in_array($v['status'], ['entwurf', 'freigegeben'], true)) {
        $pdo->prepare('UPDATE kalk_versionen SET status = ?, versendet = ?, updated_at = CURRENT_TIMESTAMP, updated_by = ? WHERE id = ?')
            ->execute(['versendet', json_encode(['am' => date('Y-m-d'), 'von' => user_name($pdo, $uid), 'varianten' => $keys, 'per' => 'Link']), $uid, (int)$v['id']]);
    }
    $bis = date('Y-m-d', strtotime('+' . KLINK_TAGE . ' days'));
    $st = $pdo->prepare("SELECT * FROM kundenlinks WHERE kalk_id = ? AND gesperrt = 0 AND gueltig_bis >= date('now') ORDER BY id DESC LIMIT 1");
    $st->execute([(int)$k['id']]);
    if ($alt = $st->fetch()) {
        $neueVersion = (int)($alt['version_nr'] ?? 0) !== (int)$v['nr'];
        $pdo->prepare('UPDATE kundenlinks SET varianten = ?, gueltig_bis = ?, version_nr = ?, updated_at = CURRENT_TIMESTAMP, updated_by = ?' .
            ($neueVersion ? ", gewaehlt = NULL, gewaehlt_am = NULL, konfig = NULL, gesendet_am = datetime('now','localtime'), erinnert = ''" : '') . ' WHERE id = ?')
            ->execute([json_encode($keys), $bis, (int)$v['nr'], $uid, (int)$alt['id']]);
        if ($neueVersion) {
            $pdo->prepare('INSERT INTO kundenlink_log (link_id, art, text) VALUES (?, ?, ?)')->execute([(int)$alt['id'], 'version', 'Neue Version V' . $v['nr'] . ' im Link']);
        }
        audit($uid, 'klink_verlaengert', $k['nr'] . '/V' . $v['nr']);
        return ['id' => (int)$alt['id'], 'token' => $alt['token'], 'gueltig_bis' => $bis, 'neu' => false, 'version_neu' => $neueVersion];
    }
    $token = rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
    $pdo->prepare("INSERT INTO kundenlinks (token, kalk_id, firma_id, varianten, gueltig_bis, version_nr, gesendet_am, created_by) VALUES (?, ?, ?, ?, ?, ?, datetime('now','localtime'), ?)")
        ->execute([$token, (int)$k['id'], (int)$k['firma_id'], json_encode($keys), $bis, (int)$v['nr'], $uid]);
    audit($uid, 'klink_neu', $k['nr']);
    return ['id' => (int)$pdo->lastInsertId(), 'token' => $token, 'gueltig_bis' => $bis, 'neu' => true];
}

function klink_sperren(int $id, int $uid): array
{
    db()->prepare('UPDATE kundenlinks SET gesperrt = 1, updated_at = CURRENT_TIMESTAMP, updated_by = ? WHERE id = ?')->execute([$uid, $id]);
    audit($uid, 'klink_gesperrt', (string)$id);
    return ['ok' => true];
}

/** Gültigen Link zum Token holen (null = ungültig, abgelaufen oder gesperrt) */
function klink_holen(string $token): ?array
{
    if (!preg_match('/^[A-Za-z0-9_-]{24,64}$/', $token)) {
        return null;
    }
    $st = db()->prepare("SELECT * FROM kundenlinks WHERE token = ? AND gesperrt = 0 AND gueltig_bis >= date('now')");
    $st->execute([$token]);
    return $st->fetch() ?: null;
}

/**
 * Was der Kunde sieht: die neueste versendbare Version (freigegeben/versendet/angebot oder Entwurf ohne Freigabebedarf).
 * Nur Kundenwerte – pk_rechnen ohne GF-Felder.
 */
function klink_daten(array $link): ?array
{
    $pdo = db();
    $st = $pdo->prepare('SELECT * FROM kalkulationen WHERE id = ? AND deleted_at IS NULL');
    $st->execute([(int)$link['kalk_id']]);
    $k = $st->fetch();
    if (!$k) {
        return null;
    }
    $st = $pdo->prepare('SELECT * FROM kalk_versionen WHERE kalk_id = ? AND deleted_at IS NULL ' . ((int)($link['version_nr'] ?? 0) ? 'AND nr = ' . (int)$link['version_nr'] : '') . ' ORDER BY nr DESC');
    $st->execute([(int)$k['id']]);
    foreach ($st->fetchAll() as $v) {
        if ($v['status'] === 'freigabe') {
            continue;
        }
        $daten = json_decode($v['daten'], true) ?: [];
        try {
            $r = pk_rechnen($daten, false);
        } catch (Throwable $e) {
            continue;
        }
        if (!$r['sendbar'] || ($v['status'] === 'entwurf' && $r['freigabe_noetig'])) {
            continue;
        }
        $wahl = json_decode((string)$link['varianten'], true) ?: [];
        $alle = array_values(array_filter($r['varianten'], fn($x) => !$x['leer'] && !$x['fehler']));
        $sel = array_values(array_filter($alle, fn($x) => in_array($x['key'], $wahl, true)));
        $kd = $pdo->prepare('SELECT * FROM kunden WHERE id = ?');
        $kd->execute([(int)$k['kunde_id']]);
        $pj = null;
        if ($k['projekt_id']) {
            $p = $pdo->prepare('SELECT name, plz, ort FROM projekte WHERE id = ?');
            $p->execute([(int)$k['projekt_id']]);
            $pj = $p->fetch() ?: null;
        }
        $deal = null;
        if ($k['deal_id']) {
            $d = $pdo->prepare('SELECT * FROM deals WHERE id = ?');
            $d->execute([(int)$k['deal_id']]);
            $deal = $d->fetch() ?: null;
        }
        $firma = [];
        foreach (load_settings()['gesellschaften'] ?? [] as $g) {
            if ((int)$g['id'] === (int)$k['firma_id']) {
                $firma = $g;
            }
        }
        return ['k' => $k, 'v' => $v, 'varianten' => $sel ?: $alle, 'kunde' => $kd->fetch() ?: [], 'projekt' => $pj, 'deal' => $deal, 'firma' => $firma,
            'ansprechpartner' => $deal['betreuer'] ?? ''];
    }
    return null;
}

/** Öffnen zählen; der Projektleiter bekommt beim ersten Öffnen und danach höchstens einmal am Tag eine Info */
function klink_geoeffnet(array $link, array $x): void
{
    $pdo = db();
    $info = !$link['geoeffnet_zuletzt'] || strtotime((string)$link['geoeffnet_zuletzt']) < time() - 86400;
    $pdo->prepare("UPDATE kundenlinks SET oeffnungen = oeffnungen + 1, geoeffnet_erst = COALESCE(geoeffnet_erst, datetime('now','localtime')),
        geoeffnet_zuletzt = datetime('now','localtime') WHERE id = ?")->execute([(int)$link['id']]);
    if ($info && $x['deal']) {
        $d = $x['deal'];
        $pdo->prepare("INSERT INTO aufgaben (titel, wer, bis, erledigt, firma_id, deal_id, kunde_id, projekt_id, von, typ, kat, notiz, thema, abteilung)
            VALUES (?, ?, date('now','localtime'), 0, ?, ?, ?, ?, 'Kunde (online)', 'Info', 'job', ?, '', '')")
            ->execute(['👀 ' . ($x['kunde']['firma'] ?? 'Kunde') . ' hat die Kalkulation ' . $x['k']['nr'] . ' geöffnet', $d['betreuer'] ?: 'Geschäftsführung',
                (int)$x['k']['firma_id'], (int)$d['id'], (int)$d['kunde_id'], $d['projekt_id'] ?: null, 'Guter Moment zum Anrufen.']);
    }
}

/** Aktion des Kunden: wahl (Variante + verbindliches Angebot), frage, rueckruf, muster */
function klink_aktion(array $link, array $x, array $p): string
{
    $pdo = db();
    $st = $pdo->prepare("SELECT COUNT(*) FROM kundenlink_log WHERE link_id = ? AND art <> 'offen' AND created_at >= datetime('now','-1 day')");
    $st->execute([(int)$link['id']]);
    if ((int)$st->fetchColumn() >= KLINK_MAX_AKTIONEN_TAG) {
        throw new InputError('Zu viele Anfragen – bitte rufen Sie uns an.');
    }
    $art = (string)($p['art'] ?? '');
    $txt = trim(mb_substr(str_replace("\r", '', (string)($p['text'] ?? '')), 0, 2000));
    $k = $x['k'];
    $d = $x['deal'];
    $kunde = $x['kunde']['firma'] ?? 'Kunde';
    $ersteller = (int)($k['created_by'] ?? 0) > 0 ? team_name($pdo, (int)$k['created_by']) : '';
    $pl = ($d['betreuer'] ?? '') ?: ($ersteller ?: 'Geschäftsführung');
    $varName = fn($key) => (array_values(array_filter($x['varianten'], fn($v) => $v['key'] === $key))[0]['name'] ?? null);
    $offen = $d && in_array($d['stage'], PHASEN_OFFEN, true);
    $aufgabe = function (string $titel, string $notiz, bool $schritt, string $thema = '') use ($pdo, $k, $d, $pl, $ersteller) {
        // wer die Kalkulation erstellt hat, bekommt ein „Update zur Kalkulation“, wenn die Aufgabe an jemand anderen geht
        if ($ersteller !== '' && strcasecmp($ersteller, $pl) !== 0) {
            $pdo->prepare("INSERT INTO aufgaben (titel, wer, bis, erledigt, firma_id, deal_id, kunde_id, projekt_id, von, typ, kat, notiz, thema, abteilung, prio)
                VALUES (?, ?, date('now','localtime'), 0, ?, ?, ?, ?, 'Kunde (online)', 'Info', 'job', ?, '', '', '')")
                ->execute([mb_substr('💬 Update zur Kalkulation ' . $k['nr'] . ': ' . $titel, 0, 500), $ersteller, (int)$k['firma_id'], $d ? (int)$d['id'] : null,
                    (int)$k['kunde_id'], $k['projekt_id'] ?: null, $notiz . "\nAufgabe dazu hat: " . $pl]);
        }
        if ($schritt && $d) {
            schritte_ersetzen($pdo, (int)$d['id'], $titel, $pl, 'Kunde (online)');
        }
        $pdo->prepare("INSERT INTO aufgaben (titel, wer, bis, erledigt, firma_id, deal_id, kunde_id, projekt_id, von, typ, kat, notiz, thema, abteilung, prio, schritt)
            VALUES (?, ?, date('now','localtime'), 0, ?, ?, ?, ?, 'Kunde (online)', '', 'job', ?, ?, '', '1', ?)")
            ->execute([$titel, $pl, (int)$k['firma_id'], $d ? (int)$d['id'] : null, (int)$k['kunde_id'], $k['projekt_id'] ?: null, $notiz, $thema, $schritt ? 1 : 0]);
        if ($schritt && $d) {
            schritte_sync($pdo, (int)$d['id']);
        }
    };
    $verlauf = function (string $erg, string $notiz) use ($pdo, $k, $d) {
        if ($d) {
            $pdo->prepare("INSERT INTO verlauf (firma_id, deal_id, kunde_id, art, ergebnis, notiz, wer, datum) VALUES (?, ?, ?, 'Notiz', ?, ?, 'Kunde (online)', date('now','localtime'))")
                ->execute([(int)$k['firma_id'], (int)$d['id'], (int)$k['kunde_id'], $erg, $notiz]);
        }
    };
    $pdo->beginTransaction();
    try {
        switch ($art) {
            case 'passt_nicht':
                $grund = (string)($p['grund'] ?? '');
                $gruende = ['preis' => 'Preis ist höher als erwartet', 'termin' => 'Projekt verschiebt sich', 'material' => 'anderes Material / anderes Aussehen gewünscht',
                    'fragen' => 'habe noch Fragen', 'anbieter' => 'anderer Anbieter', 'sonstiges' => 'Sonstiges'];
                if (!isset($gruende[$grund])) {
                    throw new InputError('Bitte kurz auswählen, was noch nicht passt.');
                }
                $txt = $gruende[$grund] . ($txt !== '' ? ' – ' . $txt : '');
                $aufgabe("🤔 {$kunde}: passt noch nicht – {$gruende[$grund]} → anrufen", "Kalkulation {$k['nr']}: $txt\nDie Anfrage ist NICHT geschlossen – bitte das Gespräch suchen.", false, 'Rückruf');
                $verlauf('Rückmeldung: passt noch nicht (online)', $txt);
                $danke = 'Danke für Ihre ehrliche Rückmeldung! Wir melden uns persönlich – vielleicht finden wir gemeinsam eine passende Lösung.';
                break;
            case 'zurueck':
                if ((string)($link['gewaehlt'] ?? '') === '') {
                    throw new InputError('Es gibt keine Auswahl zum Zurücknehmen.');
                }
                if (($x['v']['status'] ?? '') === 'angebot') {
                    throw new InputError('Ihr Angebot ist bereits in Arbeit – für Änderungen rufen Sie uns bitte an.');
                }
                $pdo->prepare('UPDATE kundenlinks SET gewaehlt = NULL, gewaehlt_am = NULL, konfig = NULL WHERE id = ?')->execute([(int)$link['id']]);
                if ($d) {
                    $pdo->prepare("UPDATE aufgaben SET erledigt = 1, erledigt_am = datetime('now'), ergebnis = 'Kunde hat die Auswahl zurückgenommen'
                        WHERE deal_id = ? AND erledigt = 0 AND von = 'Kunde (online)' AND titel LIKE '🟢%'")->execute([(int)$d['id']]);
                    $st2 = $pdo->prepare('SELECT COUNT(*) FROM aufgaben WHERE deal_id = ? AND schritt = 1 AND erledigt = 0 AND deleted_at IS NULL');
                    $st2->execute([(int)$d['id']]);
                    if ($offen && (int)$st2->fetchColumn() === 0) {
                        schritt_anlegen($pdo, $d, (int)$d['id'], 'Kunde wählt neu – nachfassen', $pl, date('Y-m-d', strtotime('+3 days')), 'Kunde (online)', 0,
                            "Kalkulation {$k['nr']}: Auswahl zurückgenommen");
                    }
                    schritte_sync($pdo, (int)$d['id']);
                }
                $aufgabe("↩ {$kunde} hat die Auswahl zurückgenommen (Kalkulation {$k['nr']})", 'Status wieder offen – der Kunde wählt neu.' . ($txt !== '' ? "\n$txt" : ''), false);
                $verlauf('Auswahl zurückgenommen (online)', "Kalkulation {$k['nr']} – Status wieder offen");
                $danke = 'Ihre Auswahl ist zurückgenommen – Sie können jetzt neu wählen.';
                break;
            case 'wahl':
                if ((string)($link['gewaehlt'] ?? '') !== '') {
                    throw new InputError('Sie haben bereits gewählt. Für eine Änderung bitte zuerst „Auswahl zurücknehmen“.');
                }
                $key = (string)($p['variante'] ?? '');
                $name = $varName($key);
                if ($name === null) {
                    throw new InputError('Bitte eine Variante wählen.');
                }
                // Zusammenstellung des Kunden prüfen: nur erlaubte Profile und optionales Zubehör dieser Variante
                $opt = klink_optionen($x);
                $va = array_values(array_filter($x['varianten'], fn($v) => $v['key'] === $key))[0];
                $konfig = ['variante' => $key, 'profile' => [], 'optionen' => [], 'auswahl' => []];
                $zeilen = [];
                foreach ((array)($p['prof'][$key] ?? []) as $hid => $pr) {
                    $erl = array_column($opt['profile'][$key][$hid] ?? [], 'profil');
                    if (in_array($pr, $erl, true)) {
                        $konfig['profile'][$hid] = $pr;
                        $zeilen[] = 'Profil geändert: ' . PROFILE[$pr][0];
                    }
                }
                $optIds = array_column($va['opt'], 'id');
                foreach ((array)($p['opt'][$key] ?? []) as $eid) {
                    if (!in_array($eid, $optIds, true)) {
                        continue;
                    }
                    $e = array_values(array_filter($va['opt'], fn($o) => $o['id'] === $eid))[0];
                    $konfig['optionen'][] = $eid;
                    $aus = [];
                    $z = $opt['zubehoer'][(int)($e['zb'] ?? 0)] ?? null;
                    foreach (['farbe' => 'farben', 'groesse' => 'groessen'] as $f => $liste) {
                        $w = (string)($p[$f][$key][$eid] ?? '');
                        if ($z && in_array($w, $z[$liste], true)) {
                            $aus[] = $w;
                        }
                    }
                    if ($aus) {
                        $konfig['auswahl'][$eid] = implode(' · ', $aus);
                    }
                    $zeilen[] = 'Dazu: ' . trim(str_replace((string)($e['auswahl'] ?? ''), '', $e['name']), ' ·') . ($aus ? ' · ' . implode(' · ', $aus) : '') . ' (' . rtrim(rtrim(number_format((float)$e['menge'], 2, ',', '.'), '0'), ',') . ' ' . $e['einheit'] . ')';
                }
                // für die Übersicht im ERP: was der Kunde genau gewählt hat und was es kostet
                $summe = (float)$va['summe'];
                foreach ($konfig['profile'] as $hid => $pr) {
                    foreach ($opt['profile'][$key][$hid] ?? [] as $a) {
                        if ($a['profil'] === $pr) {
                            $summe += $a['delta'];
                        }
                    }
                }
                foreach ($va['opt'] as $e) {
                    if (in_array($e['id'], $konfig['optionen'], true)) {
                        $summe += (float)$e['summe'];
                    }
                }
                $konfig['name'] = $name;
                $konfig['summe'] = round($summe, 2);
                $konfig['zeilen'] = $zeilen;
                $konfig['nachricht'] = $txt;
                $pdo->prepare("UPDATE kundenlinks SET gewaehlt = ?, gewaehlt_am = datetime('now','localtime'), konfig = ? WHERE id = ?")
                    ->execute([$key, json_encode($konfig, JSON_UNESCAPED_UNICODE), (int)$link['id']]);
                $notiz = "Kalkulation {$k['nr']}/V{$x['v']['nr']} · Variante {$key}: {$name}" . ($zeilen ? "\n" . implode("\n", $zeilen) : '') . ($txt !== '' ? "\nNachricht: $txt" : '')
                    . "\n→ In der Kalkulation „Kunde hat gewählt → Angebot“: die Zusammenstellung ist schon eingetragen.";
                $aufgabe("🟢 {$kunde} hat Variante {$key} gewählt – verbindliches Angebot erstellen", $notiz, $offen);
                $verlauf('Kunde hat online gewählt – möchte das verbindliche Angebot', $notiz);
                $danke = 'Vielen Dank! Sie haben „' . $name . '“ gewählt. Wir erstellen Ihnen jetzt das verbindliche Angebot und melden uns in Kürze.';
                break;
            case 'frage':
                if ($txt === '') {
                    throw new InputError('Bitte Ihre Frage eingeben.');
                }
                $aufgabe("❓ Frage von {$kunde} zur Kalkulation {$k['nr']}", $txt, false, 'Rückruf');
                $verlauf('Frage des Kunden (online)', $txt);
                $danke = 'Danke für Ihre Nachricht – wir melden uns so rasch wie möglich.';
                break;
            case 'rueckruf':
                $tel = trim(mb_substr((string)($p['tel'] ?? ''), 0, 40));
                $notiz = trim(($tel !== '' ? "Telefon: $tel\n" : '') . ($txt !== '' ? "Wann/Worum: $txt" : ''));
                $aufgabe("📞 {$kunde} bittet um Rückruf (Kalkulation {$k['nr']})", $notiz ?: 'Rückruf gewünscht', false, 'Rückruf');
                $verlauf('Rückruf gewünscht (online)', $notiz);
                $danke = 'Danke! Wir rufen Sie so bald wie möglich zurück.';
                break;
            case 'muster':
                $keys = array_map('strval', (array)($p['mv'] ?? []));
                $prod = [];
                foreach ($x['varianten'] as $v) {
                    if (in_array($v['key'], $keys, true)) {
                        foreach ($v['holz'] as $h) {
                            $prod[] = $h['produkt'] ?? '';
                        }
                    }
                }
                $prod = array_values(array_unique(array_filter($prod)));
                if (!$prod) {
                    throw new InputError('Bitte mindestens ein Produkt für die Muster wählen.');
                }
                $kd = $x['kunde'];
                $adr = trim(mb_substr((string)($p['adresse'] ?? ''), 0, 500)) ?: trim(implode("\n", array_filter([$kd['firma'] ?? '', $kd['adresse'] ?? '', trim(($kd['plz'] ?? '') . ' ' . ($kd['ort'] ?? ''))])));
                $pdo->prepare("INSERT INTO muster (firma_id, kunde_id, projekt_id, artikel, datum, status, lieferadresse) VALUES (?, ?, ?, ?, date('now','localtime'), 'Offen', ?)")
                    ->execute([(int)$k['firma_id'], (int)$k['kunde_id'], $k['projekt_id'] ?: null, 'Musterset: ' . implode(', ', $prod), $adr]);
                $aufgabe("📦 {$kunde} hat Muster angefordert (Kalkulation {$k['nr']})", 'Musterversand ist angelegt: ' . implode(', ', $prod) . ($txt !== '' ? "\nNachricht: $txt" : ''), false, 'Musterversand');
                $verlauf('Muster angefordert (online)', implode(', ', $prod) . "\nLieferadresse: $adr");
                $danke = 'Danke! Ihre Muster sind bestellt und werden in den nächsten Tagen verschickt.';
                break;
            default:
                throw new InputError('Unbekannte Aktion.');
        }
        $pdo->prepare('INSERT INTO kundenlink_log (link_id, art, text) VALUES (?, ?, ?)')->execute([(int)$link['id'], $art, mb_substr($txt, 0, 500)]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    // Info per Mail an den Projektleiter (Login-E-Mail unter Team), Fehler blockieren nie
    $team = load_settings()['team'] ?? [];
    $mail = trim((string)($team[$pl]['login'] ?? ''));
    if (filter_var($mail, FILTER_VALIDATE_EMAIL) && function_exists('mail')) {
        $host = preg_replace('/[^a-z0-9.-]/i', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
        @mail($mail, '=?UTF-8?B?' . base64_encode("Kunde online: $kunde ({$k['nr']})") . '?=', "$kunde hat über den Kundenlink reagiert: $art\n\n$txt\n\nDetails im ERP unter Mein Fokus.",
            "From: BRM-ERP <noreply@$host>\r\nContent-Type: text/plain; charset=UTF-8");
    }
    return $danke;
}

/**
 * Erinnerungen an den Verkauf (keine Mails an den Kunden – das kommt mit dem Mail-Versand):
 * 2 Tage nie geöffnet · 5 Tage geöffnet, nicht gewählt · 12 Tage 2. Erinnerung · 5 Tage vor Ablauf. Läuft beim Laden der Daten, jede Erinnerung nur einmal.
 */
function klink_erinnerungen(): void
{
    $pdo = db();
    $rows = $pdo->query("SELECT l.*, k.nr, k.deal_id, k.kunde_id, k.projekt_id, k.firma_id AS kfirma FROM kundenlinks l JOIN kalkulationen k ON k.id = l.kalk_id
        WHERE l.gesperrt = 0 AND k.deleted_at IS NULL AND (l.gewaehlt IS NULL OR l.gewaehlt = '') AND l.gueltig_bis >= date('now')")->fetchAll();
    $basis = (isset($_SERVER['HTTP_HOST']) ? (is_https() ? 'https://' : 'http://') . $_SERVER['HTTP_HOST'] . rtrim(dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/')), '/') : '') . '/k.php?t=';
    foreach ($rows as $l) {
        $st = $pdo->prepare('SELECT * FROM deals WHERE id = ? AND deleted_at IS NULL');
        $st->execute([(int)$l['deal_id']]);
        $d = $st->fetch();
        if (!$d || !in_array($d['stage'], PHASEN_OFFEN, true)) {
            continue;
        }
        $v = $pdo->prepare('SELECT status FROM kalk_versionen WHERE kalk_id = ? AND nr = ?');
        $v->execute([(int)$l['kalk_id'], (int)$l['version_nr']]);
        if ($v->fetchColumn() === 'angebot') {
            continue;
        }
        $tage = (int)floor((time() - strtotime((string)($l['gesendet_am'] ?: $l['created_at']))) / 86400);
        $ab = (int)floor((strtotime((string)$l['gueltig_bis']) - time()) / 86400);
        $done = array_filter(explode(',', (string)$l['erinnert']));
        $kn = $pdo->prepare('SELECT firma FROM kunden WHERE id = ?');
        $kn->execute([(int)$l['kunde_id']]);
        $kunde = (string)($kn->fetchColumn() ?: 'Kunde');
        $url = $basis . $l['token'];
        $faelle = [
            ['n2', $tage >= 2 && (int)$l['oeffnungen'] === 0, "📭 {$kunde} hat die Kalkulation {$l['nr']} noch nicht angesehen – kurz nachfragen", '2',
                "Grüß Gott, ist unsere Preisindikation gut angekommen? Hier nochmals der Link: $url – bei Fragen rufen Sie mich gerne an."],
            ['n5', $tage >= 5 && (int)$l['oeffnungen'] > 0, "👀 {$kunde} hat die Kalkulation {$l['nr']} angesehen ({$l['oeffnungen']}×), aber noch nicht gewählt – anrufen", '2',
                "Grüß Gott, haben Sie schon eine passende Variante gefunden? Gerne helfen wir weiter oder schicken Muster. Ihre Auswahl: $url"],
            ['n12', $tage >= 12, "⏰ 2. Erinnerung: {$kunde} hat zur Kalkulation {$l['nr']} noch nicht gewählt", '1',
                "Grüß Gott, darf ich nochmals nachfragen, wie es mit Ihrem Projekt aussieht? Ihre Preisindikation: $url"],
            ['ab', $ab <= 5, "⌛ Kundenlink {$l['nr']} läuft am " . date('d.m.', strtotime((string)$l['gueltig_bis'])) . ' ab – verlängern oder nachfassen', '2',
                "Tipp: In der Kalkulation „Link kopieren“ verlängert den Link um 30 Tage."],
        ];
        foreach ($faelle as [$key, $faellig, $titel, $prio, $text]) {
            if (!$faellig || in_array($key, $done, true)) {
                continue;
            }
            $pdo->prepare("INSERT INTO aufgaben (titel, wer, bis, erledigt, firma_id, deal_id, kunde_id, projekt_id, von, typ, kat, notiz, thema, abteilung, prio)
                VALUES (?, ?, date('now','localtime'), 0, ?, ?, ?, ?, 'ERP (Erinnerung)', '', 'job', ?, 'Rückruf', '', ?)")
                ->execute([$titel, $d['betreuer'] ?: 'Geschäftsführung', (int)$l['kfirma'], (int)$d['id'], (int)$l['kunde_id'], $l['projekt_id'] ?: null,
                    "Text zum Kopieren (Mail/WhatsApp):\n$text", $prio]);
            $done[] = $key;
        }
        $pdo->prepare('UPDATE kundenlinks SET erinnert = ? WHERE id = ?')->execute([implode(',', $done), (int)$l['id']]);
    }
}
