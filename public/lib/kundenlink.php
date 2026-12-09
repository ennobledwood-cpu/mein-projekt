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
        'created' => $r['created_at'], 'log' => $log[(int)$r['id']] ?? []],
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
    $bis = date('Y-m-d', strtotime('+' . KLINK_TAGE . ' days'));
    $st = $pdo->prepare("SELECT * FROM kundenlinks WHERE kalk_id = ? AND gesperrt = 0 AND gueltig_bis >= date('now') ORDER BY id DESC LIMIT 1");
    $st->execute([(int)$k['id']]);
    if ($alt = $st->fetch()) {
        $pdo->prepare('UPDATE kundenlinks SET varianten = ?, gueltig_bis = ?, updated_at = CURRENT_TIMESTAMP, updated_by = ? WHERE id = ?')
            ->execute([json_encode($keys), $bis, $uid, (int)$alt['id']]);
        audit($uid, 'klink_verlaengert', $k['nr']);
        return ['id' => (int)$alt['id'], 'token' => $alt['token'], 'gueltig_bis' => $bis, 'neu' => false];
    }
    $token = rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
    $pdo->prepare('INSERT INTO kundenlinks (token, kalk_id, firma_id, varianten, gueltig_bis, created_by) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$token, (int)$k['id'], (int)$k['firma_id'], json_encode($keys), $bis, $uid]);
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
    $st = $pdo->prepare('SELECT * FROM kalk_versionen WHERE kalk_id = ? AND deleted_at IS NULL ORDER BY nr DESC');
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
    $pl = ($d['betreuer'] ?? '') ?: 'Geschäftsführung';
    $varName = fn($key) => (array_values(array_filter($x['varianten'], fn($v) => $v['key'] === $key))[0]['name'] ?? null);
    $offen = $d && in_array($d['stage'], PHASEN_OFFEN, true);
    $aufgabe = function (string $titel, string $notiz, bool $schritt, string $thema = '') use ($pdo, $k, $d, $pl) {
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
            case 'wahl':
                $key = (string)($p['variante'] ?? '');
                $name = $varName($key);
                if ($name === null) {
                    throw new InputError('Bitte eine Variante wählen.');
                }
                $pdo->prepare("UPDATE kundenlinks SET gewaehlt = ?, gewaehlt_am = datetime('now','localtime') WHERE id = ?")->execute([$key, (int)$link['id']]);
                $notiz = "Kalkulation {$k['nr']}/V{$x['v']['nr']} · Variante {$key}: {$name}" . ($txt !== '' ? "\nNachricht: $txt" : '');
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
