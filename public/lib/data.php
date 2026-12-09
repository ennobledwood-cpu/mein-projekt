<?php
declare(strict_types=1);
/**
 * Geschaeftsdaten: Tabellen, Feld-Definitionen, Sicherungen, Dateien.
 * Geloeschte Datensaetze werden nur markiert (deleted_at), nicht entfernt.
 */

const MAX_UPLOAD_BYTES = 15 * 1024 * 1024;
const ALLOWED_MIME = [
    'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif',
    'image/heic' => 'heic', 'image/heif' => 'heif', 'application/pdf' => 'pdf',
    'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx', 'application/msword' => 'doc',
    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx', 'application/vnd.ms-excel' => 'xls',
    'image/vnd.dwg' => 'dwg', 'application/acad' => 'dwg', 'application/x-dwg' => 'dwg', 'image/x-dwg' => 'dwg',
];
const DATEI_ARTEN = ['Bild', 'Plan', 'Unterlage', 'Auftragsbestätigung', 'Rechnung', 'Sonstiges'];
const BACKUP_KEEP = 30;
// Kontaktrollen laut Pflichtenheft CRM-01 (leer = noch nicht zugeordnet)
// Vertriebsstufen laut Pflichtenheft SAL-02
/** Projektphasen: 1–4 Verkauf (von Hand), 5–8 Auftrag (später automatisch über Belege), dazu Pause und Abschlüsse ohne Auftrag */
const PHASEN_VERKAUF = ['Neue Anfrage', 'Bemusterung', 'Angebot', 'Kurz vor Abschluss'];
const PHASEN_AUFTRAG = ['Teilrechnung erstellen', 'Anzahlung offen', 'In Produktion', 'In Auslieferung', 'Schlussrechnung offen', 'Abgeschlossen'];
/** Phasen, aus denen nur Buchhaltung oder Geschäftsführung weiterschieben dürfen (Etappe 2 „Geld“) */
const PHASEN_BUCHHALTUNG = ['Teilrechnung erstellen', 'Anzahlung offen', 'Schlussrechnung offen'];
const STUFEN = [...PHASEN_VERKAUF, ...PHASEN_AUFTRAG, 'Verschoben', 'Verloren', 'Über andere Anfrage'];
const PHASEN_OFFEN = [...PHASEN_VERKAUF, 'Verschoben'];
/** Nur diese Rollen sind Mitbewerber untereinander – alle anderen (Bauherr, Architekt …) gehören zum selben Auftrag */
const HANDWERKER_ROLLEN = ['Holzbaumeister / Zimmerer', 'Tischler', 'Handwerker', 'Montagepartner', 'Dachdecker', 'Spengler'];
const VERLUSTGRUENDE = ['', 'Preis', 'Anderes Holz', 'Andere Fassadenart', 'Mitbewerber', 'Anderer Handwerker', 'Lieferzeit', 'Technik', 'Oberfläche', 'Abgesagt', 'Nicht erreichbar', 'Sonstiger Grund'];
const AUFGABEN_THEMEN = ['', 'Buchhaltung', 'Besprechung', 'Videocall', 'Erstgespräch', 'Rückruf', 'Musterversand', 'Kaufanfrage', 'Anbieter', 'Projektdaten aktualisieren', 'Sonstiges'];
const KONTAKT_ROLLEN = ['', 'Privatkunde', 'Architekt', 'Holzbaumeister / Zimmerer', 'Tischler', 'Handwerker', 'Händler', 'Bauträger',
    'Generalunternehmer', 'Gewerbekunde', 'Empfehlungspartner', 'Montagepartner', 'Showroompartner', 'Lieferant', 'Sonstige'];

/**
 * Tabellen-Definitionen. Pro Feld: [Spalte, Typ, Pflicht, Max/Optionen]
 * Typ: s = Text, i = Ganzzahl (Verweis), f = Zahl, d = Datum, b = ja/nein, e = Auswahl
 */
function schema(): array
{
    return [
        // Zentraler Kontaktstamm: jede Person/Organisation genau einmal
        'kunden' => [
            'firma' => ['firma', 's', true, 200], 'kontakt' => ['kontakt', 's', false, 200],
            'rolle' => ['rolle', 'e', false, KONTAKT_ROLLEN], 'adresse' => ['adresse', 's', false, 300],
            'ort' => ['ort', 's', false, 120], 'tel' => ['tel', 's', false, 60], 'mail' => ['mail', 's', false, 200],
            'plz' => ['plz', 's', false, 12], 'land' => ['land', 's', false, 2], 'sprache' => ['sprache', 'e', false, ['', 'DE', 'EN', 'IT']],
            'ist_firma' => ['ist_firma', 'b', false, null],
            'anrede' => ['anrede', 'e', false, ['', 'Herr', 'Frau']], 'titel' => ['titel', 's', false, 60],
            'vorname' => ['vorname', 's', false, 100], 'nachname' => ['nachname', 's', false, 100],
            'interessen' => ['interessen', 's', false, 1000],
            // v27: wie aufmerksam geworden, zusätzliche Rollen (z. B. Architekt, der auch vermittelt), „Reicht so“ trotz fehlender Angaben
            'quelle' => ['quelle', 's', false, 200], 'zusatz' => ['zusatzrollen', 's', false, 100],
            'vollst_ok' => ['vollst_ok', 'b', false, null],
            'rechtsform' => ['rechtsform', 's', false, 40], 'uidnr' => ['uid_nr', 's', false, 40], // v29: GmbH, OG … und UID (ATU…) der Firma
            'mobil' => ['mobil', 's', false, 60], // v28: Mobil zusätzlich zu tel (Festnetz/Office bzw. Zentrale bei Firmen)
        ],
        // v28: Ansprechpartner einer Firma (mehrere je Firma)
        'ansprechpartner' => [
            'kunde' => ['kunde_id', 'i', true, 'kunden'], 'anrede' => ['anrede', 'e', false, ['', 'Herr', 'Frau']], 'titel' => ['titel', 's', false, 60],
            'vorname' => ['vorname', 's', false, 100], 'nachname' => ['nachname', 's', true, 100], 'position' => ['position', 's', false, 100],
            'mobil' => ['mobil', 's', false, 60], 'office' => ['office', 's', false, 60], 'mail' => ['mail', 's', false, 200],
            'notiz' => ['notiz', 's', false, 1000], 'haupt' => ['haupt', 'b', false, null],
        ],
        // Kundenbeziehung je Firma: eigene Nummer, Adressen, Status, Einwilligung
        'kundenfirma' => [
            'kunde' => ['kunde_id', 'i', true, 'kunden'], 'firma' => ['firma_id', 'g', true, null],
            'typ' => ['typ', 'e', true, ['Interessent', 'Kunde', 'Partner']], 'betreuer' => ['betreuer', 's', false, 120],
            'kundennr' => ['kundennr', 's', false, 30], 'rechnung' => ['rechnung', 's', false, 1000], 'liefer' => ['liefer', 's', false, 1000],
            'uid' => ['uid', 's', false, 40], 'newsletter' => ['newsletter', 'b', false, null], 'notiz' => ['notiz', 's', false, 5000],
        ],
        'deals' => [
            'firma' => ['firma_id', 'g', true, null],
            'kunde' => ['kunde_id', 'i', true, 'kunden'], 'titel' => ['titel', 's', true, 200],
            'projekt' => ['projekt_id', 'o', false, 'projekte'],
            'wert' => ['wert', 'f', false, null], 'm2' => ['m2', 'f', false, null], 'produkt' => ['produkt', 's', false, 500],
            'stage' => ['stage', 'e', true, STUFEN], 'wahrsch' => ['wahrsch', 'p', false, null],
            'next_action' => ['next_action', 's', false, 300], 'next_date' => ['next_date', 'd', false, null],
            'verlust' => ['verlust_grund', 'e', false, VERLUSTGRUENDE], 'verlust_notiz' => ['verlust_notiz', 's', false, 1000],
            'quelle' => ['quelle', 's', false, 200], 'betreuer' => ['betreuer', 's', false, 120],
            'quelle_detail' => ['quelle_detail', 's', false, 200],
            'kanal' => ['kanal', 'e', false, ['', 'Telefon', 'E-Mail', 'Kontaktformular', 'Onlineshop', 'Persönlich']],
            'empfehler' => ['empfehler_id', 'o', false, 'kunden'], 'empfehler_name' => ['empfehler_name', 's', false, 200],
            'ap' => ['ap_id', 'o', false, 'ansprechpartner'], // v28: mit welchem Ansprechpartner der Firma
            // Etappe 2 „Geld“: Anzahlung, Teilrechnung, Zahlung, GF-Freigabe, Schlussrechnung
            'anzahlung_pct' => ['anzahlung_pct', 'f', false, null], 'tr_nr' => ['tr_nr', 's', false, 60], 'tr_betrag' => ['tr_betrag', 'f', false, null],
            'tr_datum' => ['tr_datum', 'd', false, null], 'zahlung_datum' => ['zahlung_datum', 'd', false, null], 'zahlung_betrag' => ['zahlung_betrag', 'f', false, null],
            'freigabe' => ['gf_freigabe', 's', false, 500], 'sr_nr' => ['sr_nr', 's', false, 60], 'sr_betrag' => ['sr_betrag', 'f', false, null],
            'sr_datum' => ['sr_datum', 'd', false, null], 'sz_datum' => ['sz_datum', 'd', false, null],
        ],
        // Bauvorhaben (CRM-02): getrennt von Kontakt und Anfrage
        'projekte' => [
            'firma' => ['firma_id', 'g', true, null], 'name' => ['name', 's', true, 200],
            'adresse' => ['adresse', 's', false, 300], 'plz' => ['plz', 's', false, 12], 'ort' => ['ort', 's', false, 120], 'land' => ['land', 's', false, 2],
            'bauherr' => ['bauherr', 's', false, 200], 'architekt' => ['architekt', 's', false, 200],
            'phase' => ['phase', 'e', false, ['', 'Planung', 'Rohbau', 'Finalisierung']], 'anwendung' => ['anwendung', 's', false, 200],
            'flaeche' => ['flaeche', 'f', false, null], 'entscheidung' => ['entscheidung', 'd', false, null], 'lieferwunsch' => ['lieferwunsch', 'd', false, null],
            'fachberater' => ['fachberater', 's', false, 120], 'notiz' => ['notiz', 's', false, 5000],
            'produkt' => ['produkt', 's', false, 500], 'profil' => ['profil', 's', false, 100], 'masse' => ['masse', 's', false, 60],
            'bauherr_id' => ['bauherr_id', 'o', false, 'kunden'], 'architekt_id' => ['architekt_id', 'o', false, 'kunden'],
            'handwerker_id' => ['handwerker_id', 'o', false, 'kunden'], 'kein_handwerker' => ['kein_handwerker', 'b', false, null],
            'foto_status' => ['foto_status', 'e', false, ['', 'fotografiert']], 'foto_am' => ['foto_am', 'd', false, null],
            'foto_erlaubnis' => ['foto_erlaubnis', 'e', false, ['', 'ja', 'angefragt', 'nein']],
        ],
        'auftraege' => [
            'firma' => ['firma_id', 'g', true, null],
            'nr' => ['nr', 's', true, 40], 'kunde' => ['kunde_id', 'i', true, 'kunden'], 'datum' => ['datum', 'd', true, null],
            'status' => ['status', 'e', true, ['Entwurf', 'Versendet', 'Angenommen', 'In Produktion', 'Ausgeliefert', 'Abgelehnt']],
            'projekt' => ['projekt_id', 'o', false, 'projekte'], 'gueltig_bis' => ['gueltig_bis', 'd', false, null],
            'gruppe' => ['gruppe', 'e', false, ['', 'Privat', 'Handwerker / Zimmerer', 'Großhandel']], 'skonto' => ['skonto', 'b', false, null],
            'betreuer' => ['betreuer', 's', false, 120], 'notiz' => ['notiz', 's', false, 3000],
            'liefer_kw' => ['liefer_kw', 'd', false, null],
        ],
        'muster' => [
            'firma' => ['firma_id', 'g', true, null],
            'kunde' => ['kunde_id', 'i', true, 'kunden'], 'artikel' => ['artikel', 's', true, 500], 'projekt' => ['projekt_id', 'o', false, 'projekte'],
            'datum' => ['datum', 'd', true, null], 'status' => ['status', 'e', true, ['Offen', 'Versendet']],
            'adresse' => ['lieferadresse', 's', false, 500],
        ],
        'aufgaben' => [
            'firma' => ['firma_id', 'g', true, null],
            't' => ['titel', 's', true, 500], 'wer' => ['wer', 's', false, 120],
            'bis' => ['bis', 'd', false, null], 'done' => ['erledigt', 'b', false, null],
            'deal' => ['deal_id', 'o', false, 'deals'], 'von' => ['von', 's', false, 120],
            'typ' => ['typ', 'e', false, ['', 'Übergabe', 'Delegiert', 'Info']], 'ergebnis' => ['ergebnis', 's', false, 2000],
            'kat' => ['kat', 'e', false, ['', 'job', 'intern', 'privat']], // privat = „Mein To-do“: nur für den, der es angelegt hat
            'kunde' => ['kunde_id', 'o', false, 'kunden'], 'projekt' => ['projekt_id', 'o', false, 'projekte'], 'notiz' => ['notiz', 's', false, 3000],
            'thema' => ['thema', 'e', false, AUFGABEN_THEMEN], 'abteilung' => ['abteilung', 's', false, 60],
            'kname' => ['kontakt_name', 's', false, 200], 'ktel' => ['kontakt_tel', 's', false, 60],
            'prio' => ['prio', 'e', false, ['', '1', '2', '3']],
            'schritt' => ['schritt', 'b', false, null], // v29: „nächster Schritt“ einer Anfrage
        ],
        'eingang' => [ // Anfrage-Eingang: rohe Anfragen (Mail, Formular, Telefon …) – erfassen ≠ übernehmen
            'firma' => ['firma_id', 'g', true, null], 'quelle' => ['quelle', 'e', true, ['E-Mail', 'Kontaktformular', 'Telefon', 'Onlineshop', 'Persönlich', 'Sonstiges']],
            'text' => ['text', 's', false, 20000], 'name' => ['name', 's', false, 200], 'tel' => ['tel', 's', false, 60], 'mail' => ['mail', 's', false, 200],
            'plz' => ['plz', 's', false, 12], 'ort' => ['ort', 's', false, 120], 'betreff' => ['betreff', 's', false, 300], 'erfasst_von' => ['erfasst_von', 's', false, 120],
            'zugewiesen_an' => ['zugewiesen_an', 's', false, 120], 'zugewiesen_von' => ['zugewiesen_von', 's', false, 120], 'zugewiesen_am' => ['zugewiesen_am', 's', false, 30],
            'status' => ['status', 'e', true, ['neu', 'zugewiesen', 'uebernommen', 'angelegt', 'verworfen']],
            'deal' => ['deal_id', 'o', false, 'deals'], 'notiz' => ['notiz', 's', false, 2000],
        ],
        'pinfos' => [ // Infos zum Bauvorhaben (z. B. vom Architekten): wer soll anfragen, wer hat den Zuschlag
            'firma' => ['firma_id', 'g', true, null], 'projekt' => ['projekt_id', 'i', true, 'projekte'],
            'name' => ['name', 's', true, 200], 'kunde' => ['kunde_id', 'o', false, 'kunden'], 'tel' => ['tel', 's', false, 60],
            'rolle' => ['rolle', 's', false, 80], 'art' => ['art', 'e', true, ['soll_anfragen', 'zuschlag']],
            'quelle' => ['quelle', 's', false, 200], 'datum' => ['datum', 'd', false, null], 'notiz' => ['notiz', 's', false, 2000],
        ],
        'verlauf' => [
            'firma' => ['firma_id', 'g', true, null],
            'deal' => ['deal_id', 'o', false, 'deals'], 'kunde' => ['kunde_id', 'o', false, 'kunden'],
            'art' => ['art', 'e', true, ['Anruf', 'Notiz', 'E-Mail', 'Termin', 'Aktion']], 'ergebnis' => ['ergebnis', 's', false, 100],
            'notiz' => ['notiz', 's', false, 3000], 'wer' => ['wer', 's', false, 120], 'datum' => ['datum', 'd', true, null],
        ],
    ];
}

function ensure_schema(): void
{
    $pdo = db();
    $v = (int)$pdo->query('PRAGMA user_version')->fetchColumn();
    if ($v === 1) {
        $pdo->exec("CREATE TABLE IF NOT EXISTS settings (key TEXT PRIMARY KEY, json TEXT NOT NULL, updated_at TEXT, updated_by INTEGER); PRAGMA user_version = 2;");
        $v = 2;
    }
    if ($v === 2) {
        migrate_v3($pdo);
        $v = 3;
    }
    if ($v === 3) {
        migrate_v4($pdo);
        $v = 4;
    }
    if ($v === 4) {
        migrate_v5($pdo);
        $v = 5;
    }
    if ($v === 5) {
        migrate_v6($pdo);
        $v = 6;
    }
    if ($v === 6) {
        migrate_v7($pdo);
        $v = 7;
    }
    if ($v === 7) {
        migrate_v8($pdo);
        $v = 8;
    }
    if ($v === 8) {
        migrate_v9($pdo);
        $v = 9;
    }
    if ($v === 9) {
        migrate_v10($pdo);
        $v = 10;
    }
    if ($v === 10) {
        migrate_v11($pdo);
        $v = 11;
    }
    if ($v === 11) {
        migrate_v12($pdo);
        $v = 12;
    }
    if ($v === 12) {
        migrate_v13($pdo);
        $v = 13;
    }
    if ($v === 13) {
        migrate_v14($pdo);
        $v = 14;
    }
    if ($v === 14) {
        migrate_v15($pdo);
        $v = 15;
    }
    if ($v === 15) {
        migrate_v16($pdo);
        $v = 16;
    }
    if ($v === 16) {
        migrate_v17($pdo);
        $v = 17;
    }
    if ($v === 17) {
        migrate_v18($pdo);
        $v = 18;
    }
    if ($v === 18) {
        migrate_v19($pdo);
        $v = 19;
    }
    if ($v === 19) {
        migrate_v20($pdo);
        $v = 20;
    }
    if ($v === 20) {
        migrate_v21($pdo);
        $v = 21;
    }
    if ($v === 21) {
        migrate_v22($pdo);
        $v = 22;
    }
    if ($v === 22) {
        migrate_v23($pdo);
        $v = 23;
    }
    if ($v === 23) {
        migrate_v24($pdo);
        $v = 24;
    }
    if ($v === 24) {
        migrate_v25($pdo);
        $v = 25;
    }
    if ($v === 25) {
        migrate_v26($pdo);
        $v = 26;
    }
    if ($v === 26) {
        migrate_v27($pdo);
        $v = 27;
    }
    if ($v === 27) {
        migrate_v28($pdo);
        $v = 28;
    }
    if ($v === 28) {
        migrate_v29($pdo);
        $v = 29;
    }
    if ($v >= 1) {
        return; // bestehende Datenbank ist aktuell
    }
    $meta = 'created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT, created_by INTEGER, updated_by INTEGER, deleted_at TEXT';
    $pdo->exec("BEGIN;
    CREATE TABLE IF NOT EXISTS kunden (id INTEGER PRIMARY KEY AUTOINCREMENT, firma TEXT NOT NULL, kontakt TEXT, ort TEXT, tel TEXT, mail TEXT,
        typ TEXT NOT NULL DEFAULT 'Interessent', betreuer TEXT, notiz TEXT, $meta);
    CREATE TABLE IF NOT EXISTS deals (id INTEGER PRIMARY KEY AUTOINCREMENT, kunde_id INTEGER REFERENCES kunden(id), titel TEXT NOT NULL,
        wert REAL NOT NULL DEFAULT 0, stage TEXT NOT NULL DEFAULT 'Lead', $meta);
    CREATE TABLE IF NOT EXISTS auftraege (id INTEGER PRIMARY KEY AUTOINCREMENT, nr TEXT NOT NULL, kunde_id INTEGER REFERENCES kunden(id),
        datum TEXT, status TEXT NOT NULL DEFAULT 'Entwurf', $meta);
    CREATE TABLE IF NOT EXISTS auftrag_positionen (id INTEGER PRIMARY KEY AUTOINCREMENT, auftrag_id INTEGER NOT NULL REFERENCES auftraege(id) ON DELETE CASCADE,
        sort INTEGER NOT NULL DEFAULT 0, text TEXT NOT NULL, menge REAL NOT NULL DEFAULT 1, preis REAL NOT NULL DEFAULT 0);
    CREATE TABLE IF NOT EXISTS muster (id INTEGER PRIMARY KEY AUTOINCREMENT, kunde_id INTEGER REFERENCES kunden(id), artikel TEXT NOT NULL,
        datum TEXT, status TEXT NOT NULL DEFAULT 'Offen', $meta);
    CREATE TABLE IF NOT EXISTS aufgaben (id INTEGER PRIMARY KEY AUTOINCREMENT, titel TEXT NOT NULL, wer TEXT, bis TEXT, erledigt INTEGER NOT NULL DEFAULT 0, $meta);
    CREATE TABLE IF NOT EXISTS dateien (id INTEGER PRIMARY KEY AUTOINCREMENT, entity TEXT NOT NULL, entity_id INTEGER NOT NULL, name TEXT NOT NULL,
        mime TEXT NOT NULL, size INTEGER NOT NULL, stored TEXT NOT NULL UNIQUE, $meta);
    CREATE INDEX IF NOT EXISTS idx_dateien_entity ON dateien(entity, entity_id);
    CREATE INDEX IF NOT EXISTS idx_pos_auftrag ON auftrag_positionen(auftrag_id);
    CREATE TABLE IF NOT EXISTS settings (key TEXT PRIMARY KEY, json TEXT NOT NULL, updated_at TEXT, updated_by INTEGER);
    PRAGMA user_version = 2;
    COMMIT;");
    migrate_v3($pdo);
    migrate_v4($pdo);
    migrate_v5($pdo);
    migrate_v6($pdo);
    migrate_v7($pdo);
    migrate_v8($pdo);
    migrate_v9($pdo);
    migrate_v10($pdo);
    migrate_v11($pdo);
    migrate_v12($pdo);
    migrate_v13($pdo);
    migrate_v14($pdo);
    migrate_v15($pdo);
    migrate_v16($pdo);
    migrate_v17($pdo);
    migrate_v18($pdo);
    migrate_v19($pdo);
    migrate_v20($pdo);
    migrate_v21($pdo);
    migrate_v22($pdo);
    migrate_v23($pdo);
    migrate_v24($pdo);
    migrate_v25($pdo);
    migrate_v26($pdo);
    migrate_v27($pdo);
    migrate_v28($pdo);
    migrate_v29($pdo);
}

/** v28: Ansprechpartner je Firma (Position, Mobil, Office), Mobil bei Kontakten, Anfrage → Ansprechpartner */
function migrate_v28(PDO $pdo): void
{
    $pdo->beginTransaction();
    $pdo->exec("CREATE TABLE IF NOT EXISTS ansprechpartner (
        id INTEGER PRIMARY KEY AUTOINCREMENT, kunde_id INTEGER NOT NULL, anrede TEXT NOT NULL DEFAULT '', titel TEXT NOT NULL DEFAULT '',
        vorname TEXT NOT NULL DEFAULT '', nachname TEXT NOT NULL DEFAULT '', position TEXT NOT NULL DEFAULT '',
        mobil TEXT NOT NULL DEFAULT '', office TEXT NOT NULL DEFAULT '', mail TEXT NOT NULL DEFAULT '', notiz TEXT NOT NULL DEFAULT '', haupt INTEGER NOT NULL DEFAULT 0,
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT, created_by INTEGER, updated_by INTEGER, deleted_at TEXT)");
    $pdo->exec('CREATE INDEX IF NOT EXISTS ansprechpartner_kunde ON ansprechpartner (kunde_id)');
    $cols = array_column($pdo->query('PRAGMA table_info(kunden)')->fetchAll(), 'name');
    if (!in_array('mobil', $cols, true)) {
        $pdo->exec("ALTER TABLE kunden ADD COLUMN mobil TEXT NOT NULL DEFAULT ''");
    }
    $cols = array_column($pdo->query('PRAGMA table_info(deals)')->fetchAll(), 'name');
    if (!in_array('ap_id', $cols, true)) {
        $pdo->exec('ALTER TABLE deals ADD COLUMN ap_id INTEGER');
    }
    // bisherige Ansprechperson einer Firma wird Haupt-Ansprechpartner
    $pdo->exec("INSERT INTO ansprechpartner (kunde_id, anrede, titel, vorname, nachname, haupt)
        SELECT id, COALESCE(anrede, ''), COALESCE(titel, ''), COALESCE(vorname, ''), COALESCE(NULLIF(nachname, ''), kontakt), 1 FROM kunden
        WHERE deleted_at IS NULL AND ist_firma = 1 AND (COALESCE(nachname, '') <> '' OR COALESCE(kontakt, '') <> '')
        AND id NOT IN (SELECT kunde_id FROM ansprechpartner)");
    $pdo->exec('PRAGMA user_version = 28');
    $pdo->commit();
}
/** v27: Kontakt – Quelle, Zusatzrollen (Vermittler/Lieferant), „Reicht so“ (gilt trotz fehlender Angaben als vollständig) */
function migrate_v27(PDO $pdo): void
{
    $pdo->beginTransaction();
    $cols = array_column($pdo->query('PRAGMA table_info(kunden)')->fetchAll(), 'name');
    foreach ([['quelle', "TEXT NOT NULL DEFAULT ''"], ['zusatzrollen', "TEXT NOT NULL DEFAULT ''"], ['vollst_ok', 'INTEGER NOT NULL DEFAULT 0']] as [$c, $d]) {
        if (!in_array($c, $cols, true)) {
            $pdo->exec("ALTER TABLE kunden ADD COLUMN $c $d");
        }
    }
    $pdo->exec('PRAGMA user_version = 27');
    $pdo->commit();
}

/** v26: Anfrage-Eingang (erfassen → übernehmen/zuweisen → anlegen) */
function migrate_v26(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS eingang (
        id INTEGER PRIMARY KEY AUTOINCREMENT, firma_id INTEGER NOT NULL DEFAULT 1, quelle TEXT NOT NULL DEFAULT 'E-Mail',
        text TEXT NOT NULL DEFAULT '', name TEXT NOT NULL DEFAULT '', tel TEXT NOT NULL DEFAULT '', mail TEXT NOT NULL DEFAULT '',
        plz TEXT NOT NULL DEFAULT '', ort TEXT NOT NULL DEFAULT '', betreff TEXT NOT NULL DEFAULT '', erfasst_von TEXT NOT NULL DEFAULT '',
        zugewiesen_an TEXT NOT NULL DEFAULT '', zugewiesen_von TEXT NOT NULL DEFAULT '', zugewiesen_am TEXT NOT NULL DEFAULT '',
        status TEXT NOT NULL DEFAULT 'neu',      -- neu | zugewiesen | uebernommen | angelegt | verworfen
        uebernommen_von TEXT NOT NULL DEFAULT '', uebernommen_am TEXT, aufgabe_id INTEGER, deal_id INTEGER, angelegt_am TEXT,
        eskaliert_am TEXT, notiz TEXT NOT NULL DEFAULT '',
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT, created_by INTEGER, updated_by INTEGER, deleted_at TEXT)");
    $pdo->exec('CREATE INDEX IF NOT EXISTS eingang_status ON eingang (status)');
    $pdo->exec('PRAGMA user_version = 26');
}

/** Arbeitsminuten (Mo–Fr 8–17 Uhr, Ortszeit) zwischen zwei Zeitpunkten */
function arbeitsminuten(int $von, int $bis): int
{
    $min = 0;
    $tz = new DateTimeZone('Europe/Vienna');
    $d = (new DateTimeImmutable('@' . $von))->setTimezone($tz)->setTime(0, 0);
    $ende = (new DateTimeImmutable('@' . $bis))->setTimezone($tz);
    for ($i = 0; $i < 60 && $d <= $ende; $i++, $d = $d->modify('+1 day')) {
        if ((int)$d->format('N') >= 6) {
            continue;
        }
        $a = max($von, $d->setTime(8, 0)->getTimestamp());
        $b = min($bis, $d->setTime(17, 0)->getTimestamp());
        if ($b > $a) {
            $min += intdiv($b - $a, 60);
        }
    }
    return $min;
}

/** Übernehmen (oder zugewiesene Anfrage annehmen): atomar – wer zuerst klickt, hat sie. Legt „Erstkontakt“ (24 Arbeitsstunden) an. */
function eingang_uebernehmen(int $id, string $wer, int $uid): array
{
    $pdo = db();
    $wer = trim(mb_substr($wer, 0, 120)) ?: user_name($pdo, $uid);
    if (!hat_rolle($uid, ['Fachberater', 'Geschäftsführung'])) {
        throw new InputError('Übernehmen kann nur der Verkauf (Fachberater). Du kannst die Anfrage zuweisen.');
    }
    $pdo->beginTransaction();
    $st = $pdo->prepare('SELECT * FROM eingang WHERE id = ? AND deleted_at IS NULL');
    $st->execute([$id]);
    $e = $st->fetch();
    if (!$e) {
        $pdo->rollBack();
        throw new InputError('Anfrage nicht gefunden.');
    }
    if (!in_array($e['status'], ['neu', 'zugewiesen'], true)) {
        $pdo->rollBack();
        throw new InputError($e['uebernommen_von'] ? "Zu spät – {$e['uebernommen_von']} hat diese Anfrage schon übernommen." : 'Diese Anfrage ist nicht mehr offen.');
    }
    if ($e['status'] === 'zugewiesen' && $e['zugewiesen_an'] !== '' && strcasecmp($e['zugewiesen_an'], $wer) !== 0 && !hat_rolle($uid, ['Geschäftsführung'])) {
        $pdo->rollBack();
        throw new InputError("Diese Anfrage ist {$e['zugewiesen_an']} zugewiesen.");
    }
    $pdo->prepare("UPDATE eingang SET status = 'uebernommen', uebernommen_von = ?, uebernommen_am = datetime('now'), updated_at = CURRENT_TIMESTAMP, updated_by = ? WHERE id = ?")
        ->execute([$wer, $uid, $id]);
    $titel = '📞 Erstkontakt: ' . ($e['name'] ?: 'neue Anfrage') . ($e['ort'] ? ' (' . trim($e['plz'] . ' ' . $e['ort']) . ')' : '') . ' – innerhalb 24 Std. melden und anlegen';
    $pdo->prepare("INSERT INTO aufgaben (titel, wer, bis, erledigt, firma_id, von, kat, prio, abteilung, notiz, kontakt_name, kontakt_tel, created_by)
        VALUES (?, ?, date('now', '+1 day'), 0, ?, 'Anfrage-Eingang', 'job', '1', '', ?, ?, ?, ?)")
        ->execute([$titel, $wer, (int)$e['firma_id'], 'Aus dem Anfrage-Eingang #' . $id . ". Kunden kontaktieren und im Eingang „Jetzt anlegen“ klicken.

" . mb_substr($e['text'], 0, 1500), $e['name'], $e['tel'], $uid]);
    $pdo->prepare('UPDATE eingang SET aufgabe_id = ? WHERE id = ?')->execute([(int)$pdo->lastInsertId(), $id]);
    $pdo->commit();
    audit($uid, 'eingang_uebernommen', "$id:$wer");
    return ['ok' => true];
}

/** Anfrage ist sauber angelegt → Eingang erledigt, Erstkontakt-Aufgabe abhaken */
function eingang_angelegt(int $id, int $dealId, int $uid, string $wer = ''): array
{
    return eingang_erledigt($id, 'angelegt', $wer, $dealId, 0, '', $uid);
}

/**
 * Anfrage aus dem Eingang erledigt – immer mit Ergebnis:
 *  angelegt  = Projekt (Pitch) oder Aufgabe angelegt, $wer hat sie (Übernommen von)
 *  verworfen = „Nicht interessant“ mit Grund
 * Eine alte „Erstkontakt“-Aufgabe wird geschlossen, eine neue Aufgabe ($aufgabeId) verknüpft.
 */
function eingang_erledigt(int $id, string $art, string $wer, int $dealId, int $aufgabeId, string $grund, int $uid): array
{
    $pdo = db();
    $st = $pdo->prepare('SELECT * FROM eingang WHERE id = ? AND deleted_at IS NULL');
    $st->execute([$id]);
    $e = $st->fetch();
    if (!$e) {
        throw new InputError('Anfrage nicht gefunden.');
    }
    $art = $art === 'verworfen' ? 'verworfen' : 'angelegt';
    $wer = trim(mb_substr($wer, 0, 120)) ?: (string)$e['uebernommen_von'] ?: ($art === 'verworfen' ? user_name($pdo, $uid) : '');
    $notiz = (string)$e['notiz'];
    if ($art === 'verworfen') {
        $notiz = trim($notiz . "\nNicht interessant (" . user_name($pdo, $uid) . '): ' . mb_substr(trim($grund) ?: 'ohne Grund', 0, 300));
    }
    $pdo->prepare("UPDATE eingang SET status = ?, deal_id = ?, uebernommen_von = ?, uebernommen_am = COALESCE(uebernommen_am, datetime('now')),
        angelegt_am = datetime('now'), aufgabe_id = ?, notiz = ?, updated_at = CURRENT_TIMESTAMP, updated_by = ? WHERE id = ?")
        ->execute([$art, $dealId ?: ($e['deal_id'] ?: null), $wer, $aufgabeId ?: ($e['aufgabe_id'] ?: null), mb_substr($notiz, 0, 2000), $uid, $id]);
    $alt = (int)$e['aufgabe_id'];
    if ($alt && $alt !== $aufgabeId) {
        $pdo->prepare("UPDATE aufgaben SET erledigt = 1, erledigt_am = datetime('now'), ergebnis = ? WHERE id = ? AND erledigt = 0")
            ->execute([$art === 'verworfen' ? 'Nicht interessant' : 'Anfrage angelegt', $alt]);
    }
    audit($uid, 'eingang_' . $art, "$id:$wer");
    return ['ok' => true];
}

/**
 * Regeln des Eingangs (läuft beim Laden):
 *  – nicht übernommen nach 2 Arbeitsstunden → Hinweis an Innendienst + GF (einmal)
 *  – übernommen, aber nach 24 Arbeitsstunden nicht angelegt und Erstkontakt offen → zurück in den Eingang, GF bekommt Info
 */
function eingang_pruefen(): void
{
    $pdo = db();
    $jetzt = time();
    foreach ($pdo->query("SELECT * FROM eingang WHERE deleted_at IS NULL AND status IN ('neu','zugewiesen') AND eskaliert_am IS NULL")->fetchAll() as $e) {
        if (arbeitsminuten(strtotime($e['created_at'] . ' UTC'), $jetzt) < 120) {
            continue;
        }
        $pdo->prepare("UPDATE eingang SET eskaliert_am = datetime('now') WHERE id = ?")->execute([(int)$e['id']]);
        $t = '⏰ Anfrage wartet seit über 2 Std.: ' . ($e['name'] ?: $e['betreff'] ?: 'Eingang #' . $e['id']) . ' – bitte zuweisen';
        $pdo->prepare("INSERT INTO aufgaben (titel, wer, bis, erledigt, firma_id, von, kat, prio, typ, notiz) VALUES (?, 'Innendienst', date('now'), 0, ?, 'Anfrage-Eingang', 'job', '1', 'Info', ?)")
            ->execute([$t, (int)$e['firma_id'], 'Unter „Neue Anfragen“ einem Fachberater zuweisen.']);
        mail_rolle('Geschäftsführung', $t, $t . "

Bitte im BRM-ERP unter „Neue Anfragen“ zuweisen.");
    }
    // im Pitch angelegt, aber Projektleiter „noch zuordnen“: gleiche Regel – nach 2 Arbeitsstunden Hinweis an Innendienst und GF (einmal)
    $offen = implode(',', array_map(fn($x) => $pdo->quote($x), PHASEN_OFFEN));
    foreach ($pdo->query("SELECT d.* FROM deals d WHERE d.deleted_at IS NULL AND COALESCE(d.betreuer, '') = '' AND d.stage IN ($offen)
        AND NOT EXISTS (SELECT 1 FROM aufgaben a WHERE a.deal_id = d.id AND a.titel LIKE '⏰ Anfrage ohne Projektleiter%')")->fetchAll() as $d) {
        if (arbeitsminuten(strtotime($d['created_at'] . ' UTC'), $jetzt) < 120) {
            continue;
        }
        $t = '⏰ Anfrage ohne Projektleiter seit über 2 Std.: ' . $d['titel'] . ' – bitte zuweisen';
        $pdo->prepare("INSERT INTO aufgaben (titel, wer, bis, erledigt, firma_id, deal_id, kunde_id, projekt_id, von, kat, prio, typ, notiz) VALUES (?, 'Innendienst', date('now'), 0, ?, ?, ?, ?, 'Anfrage-Eingang', 'job', '1', 'Info', ?)")
            ->execute([$t, (int)$d['firma_id'], (int)$d['id'], (int)$d['kunde_id'], $d['projekt_id'] ?: null, 'Unter „Neue Anfragen“ einem Fachberater zuweisen.']);
        mail_rolle('Geschäftsführung', $t, $t . "\n\nBitte im BRM-ERP unter „Neue Anfragen“ zuweisen.");
    }
    // Kurz-Anfragen ohne Bauprojekt mit „noch zuordnen“ (Aufgabe ohne Empfänger): gleiche 2-Stunden-Regel
    foreach ($pdo->query("SELECT a.* FROM aufgaben a WHERE a.deleted_at IS NULL AND a.erledigt = 0 AND COALESCE(a.wer, '') = '' AND COALESCE(a.kat, 'job') = 'job'
        AND a.deal_id IS NULL AND (a.thema IN ('Kaufanfrage', 'Anbieter', 'Sonstiges') OR a.titel LIKE 'Interessent nachfassen%')
        AND NOT EXISTS (SELECT 1 FROM aufgaben b WHERE b.notiz = 'Kurz-Anfrage #' || a.id)")->fetchAll() as $k) {
        if (arbeitsminuten(strtotime($k['created_at'] . ' UTC'), $jetzt) < 120) {
            continue;
        }
        $t = '⏰ Anfrage wartet seit über 2 Std.: ' . $k['titel'] . ' – bitte zuweisen';
        $pdo->prepare("INSERT INTO aufgaben (titel, wer, bis, erledigt, firma_id, kunde_id, von, kat, prio, typ, notiz) VALUES (?, 'Innendienst', date('now'), 0, ?, ?, 'Anfrage-Eingang', 'job', '1', 'Info', ?)")
            ->execute([$t, (int)$k['firma_id'], $k['kunde_id'] ?: null, 'Kurz-Anfrage #' . $k['id']]);
        mail_rolle('Geschäftsführung', $t, $t . "\n\nBitte im BRM-ERP unter „Neue Anfragen“ zuweisen.");
    }
    // Sicherheitsnetz: jede laufende Anfrage mit Projektleiter braucht einen offenen Schritt – sonst „Wie geht's weiter?“ an den Projektleiter
    foreach ($pdo->query("SELECT d.* FROM deals d WHERE d.deleted_at IS NULL AND COALESCE(d.betreuer, '') <> '' AND d.stage IN ($offen)
        AND NOT EXISTS (SELECT 1 FROM aufgaben a WHERE a.deal_id = d.id AND a.schritt = 1 AND a.erledigt = 0 AND a.deleted_at IS NULL AND COALESCE(a.wer, '') NOT IN ('Verkauf','Innendienst','Buchhaltung','Einkauf','Logistik','Marketing','Geschäftsführung'))")->fetchAll() as $d) {
        schritt_anlegen($pdo, $d, (int)$d['id'], "⚠ Wie geht's weiter? – " . $d['titel'], (string)$d['betreuer'], date('Y-m-d'), 'ERP (Sicherheitsnetz)', 0,
            'Diese Anfrage hatte keinen offenen Schritt mehr. Bitte festlegen, wie es weitergeht – oder die Anfrage abschließen (gewonnen / verloren).');
        schritte_sync($pdo, (int)$d['id']);
    }
    foreach ($pdo->query("SELECT e.*, a.erledigt AS a_fertig FROM eingang e LEFT JOIN aufgaben a ON a.id = e.aufgabe_id WHERE e.deleted_at IS NULL AND e.status = 'uebernommen'")->fetchAll() as $e) {
        if ((int)$e['a_fertig'] === 1 || arbeitsminuten(strtotime($e['uebernommen_am'] . ' UTC'), $jetzt) < 24 * 60) {
            continue;
        }
        $notiz = trim($e['notiz'] . "
Zurück in den Eingang: {$e['uebernommen_von']} hat sich nicht innerhalb von 24 Arbeitsstunden gemeldet (" . date('d.m.Y') . ').');
        $pdo->prepare("UPDATE eingang SET status = 'neu', uebernommen_von = '', uebernommen_am = NULL, zugewiesen_an = '', eskaliert_am = NULL, notiz = ? WHERE id = ?")
            ->execute([$notiz, (int)$e['id']]);
        if ($e['aufgabe_id']) {
            $pdo->prepare("UPDATE aufgaben SET erledigt = 1, erledigt_am = datetime('now'), ergebnis = 'Zurück in den Eingang (nicht gemeldet)' WHERE id = ?")->execute([(int)$e['aufgabe_id']]);
        }
        $t = "↩ Anfrage zurück im Eingang – {$e['uebernommen_von']} hat sich nicht gemeldet: " . ($e['name'] ?: 'Eingang #' . $e['id']);
        $pdo->prepare("INSERT INTO aufgaben (titel, wer, bis, erledigt, firma_id, von, kat, prio, typ) VALUES (?, 'Geschäftsführung', date('now'), 0, ?, 'Anfrage-Eingang', 'job', '1', 'Info')")
            ->execute([$t, (int)$e['firma_id']]);
        mail_gf($t, $t);
    }
}

/** Kurzinfo für die Benachrichtigung (über den Chat-Abgleich alle 20 Sek.) */
function eingang_kurz(): array
{
    $r = db()->query("SELECT COUNT(*) AS n, MAX(id) AS last FROM eingang WHERE deleted_at IS NULL AND status = 'neu'")->fetch();
    $l = db()->query("SELECT id, name, ort, plz, betreff, quelle FROM eingang WHERE deleted_at IS NULL ORDER BY id DESC LIMIT 1")->fetch() ?: [];
    return ['neu' => (int)$r['n'], 'last_id' => (int)($l['id'] ?? 0), 'text' => trim(($l['name'] ?? '') . ' ' . trim(($l['plz'] ?? '') . ' ' . ($l['ort'] ?? ''))) ?: ($l['betreff'] ?? '')];
}
/** v25: Etappe 2 „Geld“ – Teilrechnung, Anzahlung, Zahlung, GF-Freigabe, Schlussrechnung; „AB gesendet“ → „Teilrechnung erstellen“ */
function migrate_v25(PDO $pdo): void
{
    $pdo->beginTransaction();
    $cols = array_column($pdo->query('PRAGMA table_info(deals)')->fetchAll(), 'name');
    foreach ([['anzahlung_pct', 'REAL'], ['tr_nr', "TEXT NOT NULL DEFAULT ''"], ['tr_betrag', 'REAL'], ['tr_datum', 'TEXT'], ['zahlung_datum', 'TEXT'],
              ['zahlung_betrag', 'REAL'], ['gf_freigabe', "TEXT NOT NULL DEFAULT ''"], ['sr_nr', "TEXT NOT NULL DEFAULT ''"], ['sr_betrag', 'REAL'],
              ['sr_datum', 'TEXT'], ['sz_datum', 'TEXT']] as [$c, $t]) {
        if (!in_array($c, $cols, true)) {
            $pdo->exec("ALTER TABLE deals ADD COLUMN $c $t");
        }
    }
    $pdo->exec("UPDATE deals SET stage = 'Teilrechnung erstellen', anzahlung_pct = COALESCE(anzahlung_pct, 50) WHERE stage = 'AB gesendet'");
    $pdo->exec('PRAGMA user_version = 25');
    $pdo->commit();
}

/** v29: mehrere „nächste Schritte“ je Anfrage (= Aufgaben mit schritt = 1); bisherige nächste Aktion wird erster Schritt */
function migrate_v29(PDO $pdo): void
{
    $pdo->beginTransaction();
    $cols = array_column($pdo->query('PRAGMA table_info(aufgaben)')->fetchAll(), 'name');
    if (!in_array('schritt', $cols, true)) {
        $pdo->exec('ALTER TABLE aufgaben ADD COLUMN schritt INTEGER NOT NULL DEFAULT 0');
    }
    $cols = array_column($pdo->query('PRAGMA table_info(kunden)')->fetchAll(), 'name');
    foreach (['rechtsform', 'uid_nr'] as $c) {
        if (!in_array($c, $cols, true)) {
            $pdo->exec("ALTER TABLE kunden ADD COLUMN $c TEXT NOT NULL DEFAULT ''");
        }
    }
    // UID-Nummer gehört zur Firma selbst (bisher je Gesellschaft gespeichert)
    $pdo->exec("UPDATE kunden SET uid_nr = (SELECT uid FROM kundenfirma kf WHERE kf.kunde_id = kunden.id AND COALESCE(kf.uid, '') <> '' AND kf.deleted_at IS NULL ORDER BY kf.id LIMIT 1)
        WHERE uid_nr = '' AND EXISTS (SELECT 1 FROM kundenfirma kf WHERE kf.kunde_id = kunden.id AND COALESCE(kf.uid, '') <> '' AND kf.deleted_at IS NULL)");
    // Rechtsform aus dem Firmennamen erkennen
    foreach (['GmbH & Co KG' => '%GmbH & Co%KG%', 'GmbH' => '%GmbH%', 'OG' => '% OG%', 'KG' => '% KG%', 'AG' => '% AG%', 'e.U.' => '%e.U.%'] as $rf => $like) {
        $pdo->prepare("UPDATE kunden SET rechtsform = ? WHERE rechtsform = '' AND ist_firma = 1 AND firma LIKE ?")->execute([$rf, $like]);
    }
    $offen = implode(',', array_map(fn($x) => $pdo->quote($x), PHASEN_OFFEN));
    $pdo->exec("INSERT INTO aufgaben (titel, wer, bis, erledigt, firma_id, deal_id, von, typ, kat, kunde_id, projekt_id, notiz, thema, abteilung, schritt, created_by)
        SELECT next_action, COALESCE(betreuer, ''), next_date, 0, firma_id, id, COALESCE(betreuer, ''), '', 'job', kunde_id, projekt_id, '', '', '', 1, created_by FROM deals
        WHERE deleted_at IS NULL AND stage IN ($offen) AND COALESCE(next_action, '') <> ''
        AND id NOT IN (SELECT deal_id FROM aufgaben WHERE schritt = 1 AND deal_id IS NOT NULL)");
    $pdo->exec('PRAGMA user_version = 29');
    $pdo->commit();
}

/** Name des Benutzers im Team (über die Login-E-Mail unter Team & Rollen), sonst der Login-Name */
function team_name(PDO $pdo, int $uid): string
{
    $st = $pdo->prepare('SELECT email, name FROM users WHERE id = ?');
    $st->execute([$uid]);
    $u = $st->fetch();
    if (!$u) {
        return '';
    }
    foreach ((load_settings()['team'] ?? []) as $n => $t) {
        if (is_string($n) && strcasecmp(trim((string)($t['login'] ?? '')), (string)$u['email']) === 0) {
            return $n;
        }
    }
    $team = array_filter(array_keys(load_settings()['team'] ?? []), 'is_string');
    if (in_array((string)$u['name'], $team, true)) {
        return (string)$u['name'];
    }
    // wie in der Oberfläche: eindeutiger Vorname
    $vn = explode(' ', trim((string)$u['name']))[0];
    $gleich = array_values(array_filter($team, fn($n) => $n === $vn || explode(' ', $n)[0] === $vn));
    return count($gleich) === 1 ? $gleich[0] : (string)$u['name'];
}

/** Projektleiter (Betreuer der Anfrage) oder Geschäftsführung? */
function ist_pl_oder_gf(PDO $pdo, int $uid, string $projektleiter): bool
{
    if ($projektleiter !== '' && strcasecmp(team_name($pdo, $uid), $projektleiter) === 0) {
        return true;
    }
    return hat_rolle($uid, ['Geschäftsführung']);
}

/** Erster offener Schritt wird zur „nächsten Aktion“ der Anfrage (für Board, Fokus, Rückrufe) */
function schritte_sync(PDO $pdo, int $did): void
{
    if ($did <= 0) {
        return;
    }
    $st = $pdo->prepare("SELECT titel, bis FROM aufgaben WHERE deal_id = ? AND schritt = 1 AND erledigt = 0 AND deleted_at IS NULL ORDER BY COALESCE(bis, '9999'), id LIMIT 1");
    $st->execute([$did]);
    $r = $st->fetch();
    $pdo->prepare('UPDATE deals SET next_action = ?, next_date = ? WHERE id = ?')->execute([$r ? $r['titel'] : '', $r ? $r['bis'] : null, $did]);
}

/** Abteilungen: deren Aufgaben laufen nebenher und zählen nicht als „nächster Schritt“ */
const ABTEILUNGEN_NAMEN = ['Verkauf', 'Innendienst', 'Buchhaltung', 'Einkauf', 'Logistik', 'Marketing', 'Geschäftsführung'];

/**
 * Regel „ein offener Schritt je Anfrage“: ein neuer Schritt ersetzt die offenen Schritte anderer Personen/des Verkaufs.
 * Abteilungs-Schritte bleiben, ebenso $behalten (z. B. der Schritt, der gerade vom Client selbst erledigt wird).
 * Wer seinen Schritt verliert, bekommt eine Mitteilung.
 */
function schritte_ersetzen(PDO $pdo, int $did, string $neuTitel, string $neuWer, string $ich, array $behalten = []): void
{
    if ($did <= 0 || in_array($neuWer, ABTEILUNGEN_NAMEN, true)) {
        return;
    }
    $st = $pdo->prepare('SELECT * FROM aufgaben WHERE deal_id = ? AND schritt = 1 AND erledigt = 0 AND deleted_at IS NULL');
    $st->execute([$did]);
    foreach ($st->fetchAll() as $a) {
        if (in_array((int)$a['id'], $behalten, true) || in_array((string)$a['wer'], ABTEILUNGEN_NAMEN, true)) {
            continue;
        }
        $pdo->prepare("UPDATE aufgaben SET erledigt = 1, erledigt_am = datetime('now'), ergebnis = ? WHERE id = ?")
            ->execute([mb_substr('↪ Ersetzt durch: ' . $neuTitel . ($ich !== '' ? ' (' . $ich . ')' : ''), 0, 500), (int)$a['id']]);
        $wer = trim((string)$a['wer']);
        if ($wer !== '' && strcasecmp($wer, $ich) !== 0 && strcasecmp($wer, $neuWer) !== 0) {
            $pdo->prepare("INSERT INTO aufgaben (titel, wer, bis, erledigt, firma_id, deal_id, kunde_id, projekt_id, von, kat, typ, notiz, thema, abteilung, prio)
                VALUES (?, ?, date('now'), 0, ?, ?, ?, ?, ?, 'job', 'Info', ?, '', '', '')")
                ->execute([mb_substr('↪ Dein Schritt „' . $a['titel'] . '“ wurde ersetzt', 0, 500), $wer, $a['firma_id'], $did, $a['kunde_id'] ?: null, $a['projekt_id'] ?: null,
                    $ich ?: 'ERP', 'Neuer Schritt: ' . $neuTitel . ($neuWer !== '' ? ' → ' . $neuWer : '')]);
        }
    }
}

function schritt_anlegen(PDO $pdo, array $d, int $did, string $titel, string $wer, ?string $bis, string $von, int $uid, string $notiz = ''): void
{
    schritte_ersetzen($pdo, $did, $titel, $wer, $von, array_map('intval', $GLOBALS['SCHRITT_BEHALTEN'] ?? []));
    $pdo->prepare("INSERT INTO aufgaben (titel, wer, bis, erledigt, firma_id, deal_id, von, typ, kat, kunde_id, projekt_id, notiz, thema, abteilung, schritt, created_by)
        VALUES (?, ?, ?, 0, ?, ?, ?, '', 'job', ?, ?, ?, '', '', 1, ?)")
        ->execute([mb_substr($titel, 0, 500), mb_substr($wer, 0, 120), $bis, $d['firma_id'], $did, $von, $d['kunde_id'], $d['projekt_id'] ?? null, $notiz, $uid]);
}

/** Zugewiesene Aufgabe erledigt → wer sie vergeben hat, bekommt eine Mitteilung („Elisa hat erledigt: …“) */
function erledigt_info(PDO $pdo, array $alt, array $row, int $uid): void
{
    if ((int)$alt['erledigt'] === 1 || (int)($row['erledigt'] ?? 0) !== 1) {
        return;
    }
    $von = trim((string)$alt['von']);
    if ($von === '' || ($alt['typ'] ?? '') === 'Info' || ($alt['kat'] ?? '') === 'privat' || preg_match('/^(ERP|Anfrage-Eingang)/u', $von)) {
        return;
    }
    if (strcasecmp(trim((string)$alt['wer']), $von) === 0) {
        return; // sich selbst gegeben – keine Mitteilung
    }
    $ich = team_name($pdo, $uid) ?: user_name($pdo, $uid);
    if (strcasecmp($ich, $von) === 0) {
        return; // selbst erledigt – keine Mitteilung an sich selbst
    }
    $vn = explode(' ', $ich)[0] ?: $ich;
    $erg = trim((string)($row['ergebnis'] ?? ''));
    $pdo->prepare("INSERT INTO aufgaben (titel, wer, bis, erledigt, firma_id, deal_id, kunde_id, projekt_id, von, kat, typ, notiz, thema, abteilung, prio, created_by)
        VALUES (?, ?, date('now'), 0, ?, ?, ?, ?, ?, ?, 'Info', ?, '', '', '', ?)")
        ->execute([mb_substr('✓ ' . $vn . ' hat erledigt: ' . $alt['titel'], 0, 500), $von, $alt['firma_id'], $alt['deal_id'] ?: null, $alt['kunde_id'] ?: null, $alt['projekt_id'] ?: null,
            $ich, ($alt['kat'] ?? '') === 'intern' ? 'intern' : 'job', $erg !== '' ? 'Ergebnis: ' . mb_substr($erg, 0, 1500) : '', $uid]);
}

/** Regeln beim Ändern eines Schritts: letzter offener Schritt nur mit Nachfolger, fremde Schritte verschieben nur Projektleiter/GF */
function schritt_regeln(PDO $pdo, array $alt, array $row, array $in, int $uid): void
{
    $st = $pdo->prepare('SELECT * FROM deals WHERE id = ? AND deleted_at IS NULL');
    $st->execute([(int)$alt['deal_id']]);
    $d = $st->fetch();
    if (!$d || !in_array($d['stage'], PHASEN_OFFEN, true)) {
        return;
    }
    $ich = team_name($pdo, $uid);
    $fremd = (string)$alt['wer'] !== '' && strcasecmp($ich, (string)$alt['wer']) !== 0; // Schritte ohne Person darf jeder vergeben
    if ($fremd && ((string)$row['wer'] !== (string)$alt['wer'] || (string)$row['bis'] !== (string)$alt['bis']) && !ist_pl_oder_gf($pdo, $uid, (string)$d['betreuer'])) {
        throw new InputError('Schritte anderer Mitarbeiter kann nur der Projektleiter (' . ($d['betreuer'] ?: '–') . ') oder die Geschäftsführung verschieben.');
    }
    if ((int)$row['erledigt'] === 1 && (int)$alt['erledigt'] === 0) {
        $st = $pdo->prepare("SELECT COUNT(*) FROM aufgaben WHERE deal_id = ? AND schritt = 1 AND erledigt = 0 AND deleted_at IS NULL AND id <> ? AND COALESCE(wer, '') NOT IN ('Verkauf','Innendienst','Buchhaltung','Einkauf','Logistik','Marketing','Geschäftsführung')");
        $st->execute([(int)$alt['deal_id'], (int)$alt['id']]);
        if ((int)$st->fetchColumn() === 0 && !in_array((string)$alt['wer'], ABTEILUNGEN_NAMEN, true)) {
            if (empty($in['_zurueck'])) {
                throw new InputError('Das ist der letzte offene Schritt dieser Anfrage – bitte zuerst den nächsten Schritt festlegen oder an den Projektleiter zurückgeben.');
            }
            schritt_anlegen($pdo, $d, (int)$d['id'], 'Nächsten Schritt festlegen', (string)$d['betreuer'], date('Y-m-d'), $ich, $uid,
                'Zurückgegeben von ' . $ich . ' nach „' . $alt['titel'] . '“' . (trim((string)($row['ergebnis'] ?? '')) !== '' ? ': ' . $row['ergebnis'] : ''));
        }
    }
}

/** Anfrage geschlossen: offene Schritte anderer automatisch erledigen und die Betroffenen informieren */
function schritte_schliessen(PDO $pdo, array $d, int $did, int $uid): void
{
    $ich = team_name($pdo, $uid);
    $st = $pdo->prepare('SELECT * FROM aufgaben WHERE deal_id = ? AND schritt = 1 AND erledigt = 0 AND deleted_at IS NULL');
    $st->execute([$did]);
    foreach ($st->fetchAll() as $a) {
        $pdo->prepare("UPDATE aufgaben SET erledigt = 1, erledigt_am = datetime('now'), ergebnis = ? WHERE id = ?")
            ->execute(['Automatisch erledigt – Anfrage geschlossen (' . $d['stage'] . ')', $a['id']]);
        if ($a['wer'] !== '' && strcasecmp($a['wer'], $ich) !== 0) {
            $pdo->prepare("INSERT INTO aufgaben (titel, wer, bis, erledigt, firma_id, deal_id, von, typ, kat, kunde_id, projekt_id, notiz, thema, abteilung, created_by)
                VALUES (?, ?, date('now','localtime'), 0, ?, ?, ?, 'Info', 'job', ?, ?, ?, '', '', ?)")
                ->execute(['ℹ️ Anfrage geschlossen: ' . $d['titel'], $a['wer'], $d['firma_id'], $did, $ich, $d['kunde_id'], $d['projekt_id'] ?? null,
                    'Dein Schritt „' . $a['titel'] . '“ ist damit erledigt. Neuer Stand: ' . $d['stage'] . '.', $uid]);
        }
    }
}

/** Hat der Benutzer eine der Rollen? Solange „jeder hat jede Rolle“ gilt (Einstellungen), immer ja; Admin immer ja */
function hat_rolle(int $uid, array $rollen): bool
{
    $st = db()->prepare('SELECT email, role FROM users WHERE id = ?');
    $st->execute([$uid]);
    $u = $st->fetch();
    if (!$u) {
        return false; // z. B. Webhook ohne Benutzer
    }
    if ($u['role'] === 'admin') {
        return true;
    }
    $set = load_settings() ?? [];
    if (($set['alleRollen'] ?? true) !== false) {
        return true;
    }
    foreach (($set['team'] ?? []) as $t) {
        if (strcasecmp(trim((string)($t['login'] ?? '')), (string)$u['email']) === 0 && array_intersect($rollen, (array)($t['roles'] ?? []))) {
            return true;
        }
    }
    return false;
}

/** Regeln Etappe 2: wer darf die Auftragsphasen schieben, was muss dabei erfasst sein */
function geld_regeln(?array $alt, array $row, int $uid): void
{
    $von = $alt['stage'] ?? '';
    $nach = $row['stage'];
    if ($von === $nach) {
        return;
    }
    $bh = fn() => hat_rolle($uid, ['Buchhaltung', 'Geschäftsführung']);
    if ((in_array($von, PHASEN_BUCHHALTUNG, true) || $nach === 'Abgeschlossen' && in_array($von, PHASEN_AUFTRAG, true)) && !$bh()) {
        throw new InputError("Aus der Phase „{$von}“ darf nur die Buchhaltung oder die Geschäftsführung weiterschieben.");
    }
    if ($nach === 'Anzahlung offen' && trim((string)($row['tr_nr'] ?? '')) === '') {
        throw new InputError('Bitte die Nummer der Teilrechnung eintragen.');
    }
    if ($nach === 'In Produktion' && in_array($von, ['Teilrechnung erstellen', 'Anzahlung offen'], true) && empty($row['zahlung_datum'])) {
        if (!hat_rolle($uid, ['Geschäftsführung'])) {
            throw new InputError('Produktion ohne Zahlungseingang nur mit Freigabe der Geschäftsführung.');
        }
        if (trim((string)($row['gf_freigabe'] ?? '')) === '') {
            throw new InputError('Bitte den Grund für die Freigabe ohne Zahlung eintragen.');
        }
    }
    if ($nach === 'Abgeschlossen' && in_array($von, PHASEN_AUFTRAG, true) && empty($row['sz_datum']) && !hat_rolle($uid, ['Geschäftsführung'])) {
        throw new InputError('Abgeschlossen erst nach Eingang der Schlusszahlung.');
    }
}

/** Aufgabe + E-Mail an die Buchhaltung (Teilrechnung bzw. Schlussrechnung fällig) */
function buchhaltung_info(PDO $pdo, array $row, int $id, int $uid, string $was): void
{
    $pct = (float)($row['anzahlung_pct'] ?? 50) ?: 50;
    $wert = (float)($row['wert'] ?? 0);
    $betrag = $was === 'tr' ? round($wert * $pct / 100, 2) : null;
    $kunde = $pdo->prepare('SELECT firma FROM kunden WHERE id = ?');
    $kunde->execute([(int)$row['kunde_id']]);
    $kn = (string)$kunde->fetchColumn();
    $titel = $was === 'tr'
        ? "💶 Teilrechnung {$pct} % erstellen – {$row['titel']} ({$kn})" . ($wert ? ' – ' . number_format($betrag, 2, ',', '.') . ' € netto' : '')
        : "💶 Schlussrechnung erstellen – {$row['titel']} ({$kn})";
    $pdo->prepare("INSERT INTO aufgaben (titel, wer, bis, erledigt, firma_id, deal_id, kunde_id, projekt_id, von, kat, prio, abteilung, notiz, created_by)
        VALUES (?, 'Buchhaltung', date('now'), 0, ?, ?, ?, ?, ?, 'job', '1', 'Buchhaltung', ?, ?)")
        ->execute([$titel, (int)$row['firma_id'], $id, (int)$row['kunde_id'], $row['projekt_id'] ?: null, user_name($pdo, $uid),
            $was === 'tr' ? 'Auftragsbestätigung liegt bei der Anfrage. Teilrechnung in sevDesk erstellen, danach im ERP „Teilrechnung erstellt“ mit Nummer und Betrag eintragen.'
                : 'Rest + tatsächliche Lieferkosten ± Mengenänderung. Danach im ERP „Schlussrechnung erstellt“ eintragen.', $uid]);
    mail_rolle('Buchhaltung', $titel, $titel . "

" . ($was === 'tr' ? 'Die Auftragsbestätigung liegt im ERP bei der Anfrage.' : '') . "
Bitte im BRM-ERP unter „Laufende Projekte → Aufträge“ erledigen.");
}
/** v24: Infos zum Bauvorhaben (wer soll anfragen / wer hat den Zuschlag – oft vom Architekten) */
function migrate_v24(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS pinfos (
        id INTEGER PRIMARY KEY AUTOINCREMENT, firma_id INTEGER NOT NULL DEFAULT 1, projekt_id INTEGER NOT NULL,
        name TEXT NOT NULL, kunde_id INTEGER, tel TEXT NOT NULL DEFAULT '', rolle TEXT NOT NULL DEFAULT '',
        art TEXT NOT NULL,                -- soll_anfragen | zuschlag
        quelle TEXT NOT NULL DEFAULT '', datum TEXT, notiz TEXT NOT NULL DEFAULT '',
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT, created_by INTEGER, updated_by INTEGER, deleted_at TEXT)");
    $pdo->exec('CREATE INDEX IF NOT EXISTS pinfos_projekt ON pinfos (projekt_id)');
    $pdo->exec('PRAGMA user_version = 24');
}

/** v23: Projekt- und Gruppenchats mit Beteiligten (nur Mitarbeiter) */
function migrate_v23(PDO $pdo): void
{
    $pdo->beginTransaction();
    $pdo->exec("CREATE TABLE IF NOT EXISTS chat_gruppen (
        kanal TEXT PRIMARY KEY,           -- 'p:<projekt_id>' (Projekt-Chat) oder 'g:<id>' (Gruppe ohne Projekt)
        name TEXT NOT NULL DEFAULT '',
        projekt_id INTEGER,
        created_by INTEGER, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
    $pdo->exec('CREATE TABLE IF NOT EXISTS chat_mitglieder (kanal TEXT NOT NULL, user_id INTEGER NOT NULL, PRIMARY KEY (kanal, user_id))');
    // bestehende Projekt-Chats: wer schon geschrieben hat, ist beteiligt
    $pdo->exec("INSERT OR IGNORE INTO chat_gruppen (kanal, projekt_id) SELECT DISTINCT kanal, CAST(substr(kanal, 3) AS INTEGER) FROM chat WHERE kanal LIKE 'p:%'");
    $pdo->exec("INSERT OR IGNORE INTO chat_mitglieder (kanal, user_id) SELECT DISTINCT kanal, user_id FROM chat WHERE kanal LIKE 'p:%'");
    $pdo->exec('PRAGMA user_version = 23');
    $pdo->commit();
}

/** v22: Teamchat (Direktnachrichten, Projekt-Chats) + Bauvorhaben mit Karte (Koordinaten) und Foto-Status */
function migrate_v22(PDO $pdo): void
{
    $pdo->beginTransaction();
    $pdo->exec("CREATE TABLE IF NOT EXISTS chat (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        kanal TEXT NOT NULL,              -- 'dm:<kleinere user_id>-<größere user_id>' oder 'p:<projekt_id>'
        user_id INTEGER NOT NULL,
        text TEXT NOT NULL DEFAULT '',
        link_ent TEXT, link_id INTEGER,   -- verlinktes Projekt/Kontakt/Angebot
        datei_id INTEGER,                 -- Anhang (liegt in dateien beim Projekt)
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
    $pdo->exec('CREATE INDEX IF NOT EXISTS chat_kanal ON chat (kanal, id)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS chat_gelesen (user_id INTEGER NOT NULL, kanal TEXT NOT NULL, last_id INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (user_id, kanal))');
    $cols = array_column($pdo->query('PRAGMA table_info(projekte)')->fetchAll(), 'name');
    foreach ([['lat', 'REAL'], ['lng', 'REAL'], ['geo_status', "TEXT NOT NULL DEFAULT ''"], ['foto_status', "TEXT NOT NULL DEFAULT ''"],
              ['foto_am', 'TEXT'], ['foto_erlaubnis', "TEXT NOT NULL DEFAULT ''"]] as [$c, $t]) {
        if (!in_array($c, $cols, true)) {
            $pdo->exec("ALTER TABLE projekte ADD COLUMN $c $t");
        }
    }
    $pdo->exec('PRAGMA user_version = 22');
    $pdo->commit();
}

/** v21: 11 Verkaufsstufen → 8 Projektphasen; Produktinteressen am Kontakt (Interessenten ohne Projekt) */
function migrate_v21(PDO $pdo): void
{
    $pdo->beginTransaction();
    $map = ['Neu' => 'Neue Anfrage', 'Erstkontakt' => 'Neue Anfrage', 'Materialauswahl versendet' => 'Bemusterung', 'Muster versendet' => 'Bemusterung',
        'Beratung' => 'Bemusterung', 'Technische Klärung' => 'Angebot', 'Verhandlung' => 'Kurz vor Abschluss', 'Mündlich bestätigt' => 'Kurz vor Abschluss',
        'AB versendet' => 'AB gesendet', 'Zahlung ausstehend' => 'AB gesendet', 'Gewonnen' => 'AB gesendet'];
    $up = $pdo->prepare('UPDATE deals SET stage = ? WHERE stage = ?');
    foreach ($map as $alt => $neu) {
        $up->execute([$neu, $alt]);
    }
    // gewonnene Anfragen anhand des Auftragsstatus einordnen
    $pdo->exec("UPDATE deals SET stage = 'In Produktion' WHERE stage = 'AB gesendet' AND EXISTS (SELECT 1 FROM auftraege a WHERE a.kunde_id = deals.kunde_id
        AND (deals.projekt_id IS NULL OR a.projekt_id = deals.projekt_id) AND a.status = 'In Produktion' AND a.deleted_at IS NULL)");
    $pdo->exec("UPDATE deals SET stage = 'Abgeschlossen' WHERE stage = 'AB gesendet' AND EXISTS (SELECT 1 FROM auftraege a WHERE a.kunde_id = deals.kunde_id
        AND (deals.projekt_id IS NULL OR a.projekt_id = deals.projekt_id) AND a.status = 'Ausgeliefert' AND a.deleted_at IS NULL)");
    if (!in_array('interessen', array_column($pdo->query('PRAGMA table_info(kunden)')->fetchAll(), 'name'), true)) {
        $pdo->exec("ALTER TABLE kunden ADD COLUMN interessen TEXT NOT NULL DEFAULT ''");
    }
    $pdo->exec('PRAGMA user_version = 21');
    $pdo->commit();
}

/**
 * Auftrag gewonnen: übrige offene Anfragen zum selben Bauvorhaben schließen.
 * Andere Handwerker (Rolle) → „Verloren / Anderer Handwerker“; alle anderen (Bauherr, Architekt …) → „Über andere Anfrage“ (weder Verlust noch Auftrag).
 */
function andere_anfragen_schliessen(PDO $pdo, array $d, int $id, int $uid): void
{
    $pid = (int)($d['projekt_id'] ?? 0);
    if (!$pid) {
        return;
    }
    $p = $pdo->prepare('SELECT * FROM projekte WHERE id = ?');
    $p->execute([$pid]);
    $p = $p->fetch();
    $ph = implode(',', array_fill(0, count(PHASEN_OFFEN), '?'));
    $st = $pdo->prepare("SELECT * FROM deals WHERE projekt_id = ? AND id != ? AND deleted_at IS NULL AND stage IN ($ph)");
    $st->execute([$pid, $id, ...PHASEN_OFFEN]);
    $andere = $st->fetchAll();
    if (!$andere) {
        return;
    }
    $k = $pdo->prepare('SELECT firma FROM kunden WHERE id = ?');
    $k->execute([(int)$d['kunde_id']]);
    $gewinner = (string)($k->fetchColumn() ?: '');
    $wer = user_name($pdo, $uid);
    $namen = [];
    foreach ($andere as $x) {
        $kr = $pdo->prepare('SELECT rolle FROM kunden WHERE id = ?');
        $kr->execute([(int)$x['kunde_id']]);
        $istHandwerker = in_array((string)$kr->fetchColumn(), HANDWERKER_ROLLEN, true);
        $beteiligt = !$istHandwerker || ($p && in_array((int)$x['kunde_id'], [(int)($p['bauherr_id'] ?? 0), (int)($p['architekt_id'] ?? 0)], true));
        $stage = $beteiligt ? 'Über andere Anfrage' : 'Verloren';
        $pdo->prepare("UPDATE deals SET stage = ?, verlust_grund = ?, verlust_notiz = ?, geschlossen_am = date('now'), updated_at = CURRENT_TIMESTAMP, updated_by = ? WHERE id = ?")
            ->execute([$stage, $beteiligt ? '' : 'Anderer Handwerker', 'Auftrag ging über: ' . $gewinner, $uid, (int)$x['id']]);
        schritte_schliessen($pdo, ['stage' => $stage] + $x, (int)$x['id'], $uid);
        schritte_sync($pdo, (int)$x['id']);
        $pdo->prepare("INSERT INTO verlauf (firma_id, deal_id, kunde_id, art, ergebnis, notiz, wer, datum, created_by) VALUES (?, ?, ?, 'Notiz', ?, ?, ?, date('now','localtime'), ?)")
            ->execute([$x['firma_id'], $x['id'], $x['kunde_id'], $beteiligt ? 'Über andere Anfrage' : 'Verloren – anderer Handwerker',
                'Automatisch geschlossen: Der Auftrag zu diesem Bauvorhaben ging über ' . $gewinner . '.', $wer, $uid]);
        if (!$beteiligt) {
            $kk = $pdo->prepare('SELECT firma FROM kunden WHERE id = ?');
            $kk->execute([(int)$x['kunde_id']]);
            $namen[] = (string)$kk->fetchColumn();
        }
    }
    if ($namen) {
        $titel = 'Auftrag gewonnen – ' . count($namen) . ' Mitbewerber-Anfrage(n) geschlossen: ' . ($p['name'] ?? '');
        $pdo->prepare("INSERT INTO aufgaben (titel, wer, bis, erledigt, firma_id, deal_id, von, typ, kat, kunde_id, projekt_id, notiz, thema, abteilung, created_by)
            VALUES (?, 'Geschäftsführung', date('now','localtime'), 0, ?, ?, ?, 'Info', 'job', ?, ?, ?, '', 'Geschäftsführung', ?)")
            ->execute([$titel, $d['firma_id'], $id, $wer, $d['kunde_id'], $pid, 'Auftrag über ' . $gewinner . '. Geschlossen (anderer Handwerker): ' . implode(', ', $namen), $uid]);
        mail_gf($titel, "Der Auftrag zum Bauvorhaben " . ($p['name'] ?? '') . " ging über $gewinner.\n\nAutomatisch als verloren (anderer Handwerker) geschlossen:\n- " . implode("\n- ", $namen) . "\n\nGeschlossen durch: $wer");
    }
}

/** v20: Priorität und Erledigt-Zeitpunkt an Aufgaben, Art (Bild/Plan/Unterlage/Sonstiges) an Dateien */
function migrate_v20(PDO $pdo): void
{
    $pdo->beginTransaction();
    $add = function (string $t, string $c, string $def) use ($pdo) {
        if (!in_array($c, array_column($pdo->query("PRAGMA table_info($t)")->fetchAll(), 'name'), true)) {
            $pdo->exec("ALTER TABLE $t ADD COLUMN $c $def");
        }
    };
    $add('aufgaben', 'prio', "TEXT NOT NULL DEFAULT '2'");
    $add('aufgaben', 'erledigt_am', 'TEXT');
    $add('dateien', 'art', "TEXT NOT NULL DEFAULT ''");
    $pdo->exec("UPDATE aufgaben SET erledigt_am = COALESCE(updated_at, created_at) WHERE erledigt = 1 AND erledigt_am IS NULL");
    $pdo->exec("UPDATE dateien SET art = CASE WHEN mime LIKE 'image/%' THEN 'Bild' ELSE 'Unterlage' END WHERE art = ''");
    $pdo->exec('PRAGMA user_version = 20');
    $pdo->commit();
}

const TITEL_VORNE = ['Ing.', 'DI', 'Dipl.-Ing.', 'DI(FH)', 'Mag.', 'Mag.a', 'Dr.', 'DDr.', 'Prof.', 'Arch.', 'Bmstr.', 'BM', 'Dkfm.'];

/** „Frau DI Anna Maier“ → [Frau, DI, Anna, Maier]; Firmennamen bleiben unzerlegt (null) */
function name_zerlegen(string $n): ?array
{
    $n = trim(preg_replace('/\s+/', ' ', $n));
    if ($n === '' || preg_match('/\b(GmbH|KG|OG|AG|e\.U\.|Co\.?|Familie|Fam\.|Büro|Zimmerei|Tischlerei|Holzbau|Bau|Architekt\w*|Planung|Studio|Partner|&)\b/iu', $n)) {
        return null;
    }
    $t = explode(' ', $n);
    $anrede = '';
    if (in_array($t[0], ['Herr', 'Frau', 'Hr.', 'Fr.'], true)) {
        $anrede = in_array(array_shift($t), ['Frau', 'Fr.'], true) ? 'Frau' : 'Herr';
    }
    $titel = [];
    while (count($t) > 1 && in_array($t[0], TITEL_VORNE, true)) {
        $titel[] = array_shift($t);
    }
    if (!$t) {
        return null;
    }
    $nach = array_pop($t);
    return [$anrede, implode(' ', $titel), implode(' ', $t), $nach];
}

/** v19: Anrede/Titel/Vorname/Nachname (bestehende Namen werden aufgeteilt) und PLZ-Verzeichnis */
function migrate_v19(PDO $pdo): void
{
    $pdo->beginTransaction();
    $cols = array_column($pdo->query('PRAGMA table_info(kunden)')->fetchAll(), 'name');
    foreach (['anrede', 'titel', 'vorname', 'nachname'] as $c) {
        if (!in_array($c, $cols, true)) {
            $pdo->exec("ALTER TABLE kunden ADD COLUMN $c TEXT NOT NULL DEFAULT ''");
        }
    }
    $up = $pdo->prepare('UPDATE kunden SET anrede = ?, titel = ?, vorname = ?, nachname = ? WHERE id = ?');
    foreach ($pdo->query('SELECT id, firma, kontakt, ist_firma FROM kunden')->fetchAll() as $k) {
        $z = name_zerlegen((string)((int)$k['ist_firma'] || trim((string)$k['kontakt']) !== '' ? $k['kontakt'] : $k['firma']));
        if ($z) {
            $up->execute([...$z, $k['id']]);
        }
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS plz (land TEXT NOT NULL, plz TEXT NOT NULL, ort TEXT NOT NULL, PRIMARY KEY (land, plz, ort))");
    $pdo->exec('PRAGMA user_version = 19');
    $pdo->commit();
}

/** Orte zu einer PLZ (aus dem importierten Verzeichnis) */
function plz_orte(string $land, string $plz): array
{
    $st = db()->prepare('SELECT ort FROM plz WHERE land = ? AND plz = ? ORDER BY ort LIMIT 20');
    $st->execute([strtoupper(substr($land, 0, 2)), trim($plz)]);
    return $st->fetchAll(PDO::FETCH_COLUMN);
}

/** PLZ-Verzeichnis importieren: CSV/Text mit Spalten PLZ und Ort (z. B. Export der Post-Liste). Ersetzt die Liste des Landes. */
function plz_import(string $land, string $csv, int $uid): array
{
    $land = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $land), 0, 2));
    if (strlen($land) !== 2) {
        throw new InputError('Bitte ein Land wählen.');
    }
    $zeilen = preg_split('/\r\n|\r|\n/', trim($csv));
    $sep = substr_count($zeilen[0] ?? '', ';') >= substr_count($zeilen[0] ?? '', ',') ? ';' : ',';
    if (substr_count($zeilen[0] ?? '', "\t") > 0) {
        $sep = "\t";
    }
    $iP = 0;
    $iO = 1;
    $kopf = array_map(fn($x) => mb_strtolower(trim($x, " \"\xEF\xBB\xBF")), str_getcsv($zeilen[0] ?? '', $sep));
    if (in_array('plz', $kopf, true)) {
        $iP = array_search('plz', $kopf, true);
        foreach (['ort', 'ortschaft', 'bezeichnung', 'gemeinde', 'stadt', 'city'] as $o) {
            if (($j = array_search($o, $kopf, true)) !== false) {
                $iO = $j;
                break;
            }
        }
        array_shift($zeilen);
    }
    $pdo = db();
    $pdo->beginTransaction();
    $pdo->prepare('DELETE FROM plz WHERE land = ?')->execute([$land]);
    $ins = $pdo->prepare('INSERT OR IGNORE INTO plz (land, plz, ort) VALUES (?, ?, ?)');
    $n = 0;
    foreach ($zeilen as $z) {
        $c = str_getcsv($z, $sep);
        $p = trim((string)($c[$iP] ?? ''));
        $o = trim((string)($c[$iO] ?? ''));
        if ($p === '' || $o === '' || !preg_match('/^[0-9A-Z -]{3,10}$/i', $p)) {
            continue;
        }
        $ins->execute([$land, $p, mb_substr($o, 0, 120)]);
        $n++;
    }
    $pdo->commit();
    audit($uid, 'plz_import', "$land: $n");
    return ['land' => $land, 'eintraege' => $n];
}

function plz_stand(): array
{
    return db()->query('SELECT land, COUNT(*) AS n FROM plz GROUP BY land ORDER BY land')->fetchAll(PDO::FETCH_KEY_PAIR);
}

/** v18: Kontakt mit PLZ/Land/Sprache/Firma, Bauvorhaben mit verknüpftem Bauherr/Architekt/Handwerker, Lieferadresse beim Muster */
function migrate_v18(PDO $pdo): void
{
    $pdo->beginTransaction();
    $add = function (string $t, string $c, string $def) use ($pdo) {
        $cols = array_column($pdo->query("PRAGMA table_info($t)")->fetchAll(), 'name');
        if (!in_array($c, $cols, true)) {
            $pdo->exec("ALTER TABLE $t ADD COLUMN $c $def");
        }
    };
    $add('kunden', 'plz', "TEXT NOT NULL DEFAULT ''");
    $add('kunden', 'land', "TEXT NOT NULL DEFAULT 'AT'");
    $add('kunden', 'sprache', "TEXT NOT NULL DEFAULT 'DE'");
    $add('kunden', 'ist_firma', 'INTEGER NOT NULL DEFAULT 0');
    foreach (['bauherr_id', 'architekt_id', 'handwerker_id'] as $c) {
        $add('projekte', $c, 'INTEGER');
    }
    $add('projekte', 'kein_handwerker', 'INTEGER NOT NULL DEFAULT 0');
    $add('muster', 'lieferadresse', "TEXT NOT NULL DEFAULT ''");
    $pdo->exec('PRAGMA user_version = 18');
    $pdo->commit();
}

/** v17: vorgemerkter Kontakt an der Aufgabe (Name/Telefon, solange noch kein Kontakt angelegt ist) */
function migrate_v17(PDO $pdo): void
{
    $pdo->beginTransaction();
    $cols = array_column($pdo->query('PRAGMA table_info(aufgaben)')->fetchAll(), 'name');
    foreach (['kontakt_name', 'kontakt_tel'] as $c) {
        if (!in_array($c, $cols, true)) {
            $pdo->exec("ALTER TABLE aufgaben ADD COLUMN $c TEXT NOT NULL DEFAULT ''");
        }
    }
    $pdo->exec('PRAGMA user_version = 17');
    $pdo->commit();
}

/** v16: Änderungsprotokoll, Aktions-Status im Verlauf, Abschlussdatum der Chance */
function migrate_v16(PDO $pdo): void
{
    $pdo->beginTransaction();
    $pdo->exec('CREATE TABLE IF NOT EXISTS aenderungen (id INTEGER PRIMARY KEY AUTOINCREMENT, tabelle TEXT NOT NULL, datensatz INTEGER NOT NULL,
        feld TEXT NOT NULL, alt TEXT, neu TEXT, user_id INTEGER, name TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_aend ON aenderungen(tabelle, datensatz)');
    $cols = array_column($pdo->query('PRAGMA table_info(verlauf)')->fetchAll(), 'name');
    if (!in_array('aktion', $cols, true)) {
        $pdo->exec("ALTER TABLE verlauf ADD COLUMN aktion TEXT NOT NULL DEFAULT ''");
    }
    $cols = array_column($pdo->query('PRAGMA table_info(deals)')->fetchAll(), 'name');
    if (!in_array('geschlossen_am', $cols, true)) {
        $pdo->exec('ALTER TABLE deals ADD COLUMN geschlossen_am TEXT');
        $pdo->exec("UPDATE deals SET geschlossen_am = substr(COALESCE(updated_at, created_at), 1, 10) WHERE stage IN ('Gewonnen', 'Verloren')");
    }
    $pdo->exec('PRAGMA user_version = 16');
    $pdo->commit();
}

function user_name(PDO $pdo, int $uid): string
{
    $st = $pdo->prepare('SELECT name FROM users WHERE id = ?');
    $st->execute([$uid]);
    return (string)($st->fetchColumn() ?: '');
}

/** E-Mail an alle Personen mit Rolle Geschäftsführung (Login-E-Mail unter Team). Fehler beim Versand blockieren nie das Speichern. */
function mail_gf(string $betreff, string $text): void
{
    mail_rolle('Geschäftsführung', $betreff, $text);
}

/** E-Mail an alle Teammitglieder mit dieser Rolle (Login-E-Mail unter Team) */
function mail_rolle(string $rolle, string $betreff, string $text): void
{
    $team = load_settings()['team'] ?? [];
    $an = [];
    foreach ($team as $t) {
        $mail = trim((string)($t['login'] ?? ''));
        if (in_array($rolle, (array)($t['roles'] ?? []), true) && filter_var($mail, FILTER_VALIDATE_EMAIL)) {
            $an[] = $mail;
        }
    }
    if (!$an || !function_exists('mail')) {
        return;
    }
    $host = preg_replace('/[^a-z0-9.-]/i', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
    $head = "From: BRM-ERP <noreply@$host>\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit";
    @mail(implode(',', array_unique($an)), '=?UTF-8?B?' . base64_encode($betreff) . '?=', $text, $head);
}

/** Info an die Geschäftsführung, wenn eine Chance als verloren geschlossen wird */
function gf_info_verloren(PDO $pdo, array $d, int $id, int $uid): void
{
    $wer = user_name($pdo, $uid);
    $grund = trim(($d['verlust_grund'] ?? '') . (($d['verlust_notiz'] ?? '') !== '' ? ' – ' . $d['verlust_notiz'] : ''));
    $st = $pdo->prepare('SELECT firma FROM kunden WHERE id = ?');
    $st->execute([(int)$d['kunde_id']]);
    $kunde = (string)($st->fetchColumn() ?: '');
    $pdo->prepare("INSERT INTO aufgaben (titel, wer, bis, erledigt, firma_id, deal_id, von, typ, kat, kunde_id, projekt_id, notiz, thema, abteilung, created_by)
        VALUES (?, 'Geschäftsführung', date('now','localtime'), 0, ?, ?, ?, 'Info', 'job', ?, ?, ?, '', 'Geschäftsführung', ?)")
        ->execute(['Chance verloren: ' . $d['titel'], $d['firma_id'], $id, $wer, $d['kunde_id'], $d['projekt_id'] ?? null,
            'Grund: ' . ($grund ?: 'keiner angegeben') . ' · Betreuer: ' . ($d['betreuer'] ?: '–'), $uid]);
    mail_gf('Chance verloren: ' . $d['titel'], "Eine Verkaufschance wurde als verloren geschlossen.\n\nChance: {$d['titel']}\nKunde: $kunde\n"
        . 'Fläche: ' . ($d['m2'] ? $d['m2'] . ' m²' : '–') . "\nGrund: " . ($grund ?: 'keiner angegeben') . "\nBetreuer: " . ($d['betreuer'] ?: '–')
        . "\nGeschlossen von: $wer am " . date('d.m.Y') . "\n\nDetails im BRM-ERP unter Verkaufschancen.");
}

/** v15: geplante Liefer-/Produktionswoche am Auftrag (Kapazitätsplanung) */
function migrate_v15(PDO $pdo): void
{
    $pdo->beginTransaction();
    $cols = array_column($pdo->query('PRAGMA table_info(auftraege)')->fetchAll(), 'name');
    if (!in_array('liefer_kw', $cols, true)) {
        $pdo->exec('ALTER TABLE auftraege ADD COLUMN liefer_kw TEXT');
    }
    $pdo->exec('PRAGMA user_version = 15');
    $pdo->commit();
}

/** v14: Thema der Aufgabe und Abteilung (Abteilungsaufgaben werden intern einer Person zugewiesen) */
function migrate_v14(PDO $pdo): void
{
    $pdo->beginTransaction();
    $cols = array_column($pdo->query('PRAGMA table_info(aufgaben)')->fetchAll(), 'name');
    foreach ([['thema', "TEXT NOT NULL DEFAULT ''"], ['abteilung', 'TEXT']] as [$c, $d]) {
        if (!in_array($c, $cols, true)) {
            $pdo->exec("ALTER TABLE aufgaben ADD COLUMN $c $d");
        }
    }
    $pdo->exec('PRAGMA user_version = 14');
    $pdo->commit();
}

/** v13: Aufgaben mit Kunde und Bauvorhaben verknüpfen, Notiz */
function migrate_v13(PDO $pdo): void
{
    $pdo->beginTransaction();
    $cols = array_column($pdo->query('PRAGMA table_info(aufgaben)')->fetchAll(), 'name');
    foreach ([['kunde_id', 'INTEGER'], ['projekt_id', 'INTEGER'], ['notiz', 'TEXT']] as [$c, $d]) {
        if (!in_array($c, $cols, true)) {
            $pdo->exec("ALTER TABLE aufgaben ADD COLUMN $c $d");
        }
    }
    $pdo->exec('PRAGMA user_version = 13');
    $pdo->commit();
}

/** v12: Eingangskanal der Anfrage (Telefon, E-Mail, Kontaktformular, Onlineshop, persönlich) */
function migrate_v12(PDO $pdo): void
{
    $pdo->beginTransaction();
    $cols = array_column($pdo->query('PRAGMA table_info(deals)')->fetchAll(), 'name');
    if (!in_array('kanal', $cols, true)) {
        $pdo->exec("ALTER TABLE deals ADD COLUMN kanal TEXT NOT NULL DEFAULT ''");
    }
    $pdo->exec('PRAGMA user_version = 12');
    $pdo->commit();
}

/** v11: Projektmappe – gewähltes Produkt, Profil, Breite × Stärke am Bauvorhaben */
function migrate_v11(PDO $pdo): void
{
    $pdo->beginTransaction();
    $cols = array_column($pdo->query('PRAGMA table_info(projekte)')->fetchAll(), 'name');
    foreach (['produkt', 'profil', 'masse'] as $c) {
        if (!in_array($c, $cols, true)) {
            $pdo->exec("ALTER TABLE projekte ADD COLUMN $c TEXT");
        }
    }
    $pdo->exec('PRAGMA user_version = 11');
    $pdo->commit();
}

/** v10: Aufgaben-Kategorie – Jobaufgaben (Kunden/Projekte) und interne To-dos (Büro) */
function migrate_v10(PDO $pdo): void
{
    $pdo->beginTransaction();
    $cols = array_column($pdo->query('PRAGMA table_info(aufgaben)')->fetchAll(), 'name');
    if (!in_array('kat', $cols, true)) {
        $pdo->exec("ALTER TABLE aufgaben ADD COLUMN kat TEXT NOT NULL DEFAULT 'job'");
    }
    $pdo->exec('PRAGMA user_version = 10');
    $pdo->commit();
}

/** v9: Übergabe Innendienst -> Fachberater und delegierte Aufgaben mit Ergebnis */
function migrate_v9(PDO $pdo): void
{
    $pdo->beginTransaction();
    $cols = array_column($pdo->query('PRAGMA table_info(aufgaben)')->fetchAll(), 'name');
    foreach ([['deal_id', 'INTEGER'], ['von', 'TEXT'], ['typ', "TEXT NOT NULL DEFAULT ''"], ['ergebnis', 'TEXT']] as [$c, $d]) {
        if (!in_array($c, $cols, true)) {
            $pdo->exec("ALTER TABLE aufgaben ADD COLUMN $c $d");
        }
    }
    $pdo->exec('PRAGMA user_version = 9');
    $pdo->commit();
}

/** v8: Gesprächsverlauf (Anrufe, Notizen) je Verkaufschance */
function migrate_v8(PDO $pdo): void
{
    $meta = 'created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT, created_by INTEGER, updated_by INTEGER, deleted_at TEXT';
    $pdo->beginTransaction();
    $pdo->exec("CREATE TABLE IF NOT EXISTS verlauf (id INTEGER PRIMARY KEY AUTOINCREMENT, firma_id INTEGER NOT NULL DEFAULT 1, deal_id INTEGER, kunde_id INTEGER,
        art TEXT NOT NULL, ergebnis TEXT, notiz TEXT, wer TEXT, datum TEXT NOT NULL, $meta)");
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_verlauf_deal ON verlauf(deal_id)');
    $pdo->exec('PRAGMA user_version = 8');
    $pdo->commit();
}

/** v7: Anfragequelle und Empfehler (Grundlage Partner-/Empfehlungsprogramm) */
function migrate_v7(PDO $pdo): void
{
    $pdo->beginTransaction();
    $cols = array_column($pdo->query('PRAGMA table_info(deals)')->fetchAll(), 'name');
    foreach ([['quelle_detail', 'TEXT'], ['empfehler_id', 'INTEGER'], ['empfehler_name', 'TEXT']] as [$c, $d]) {
        if (!in_array($c, $cols, true)) {
            $pdo->exec("ALTER TABLE deals ADD COLUMN $c $d");
        }
    }
    $pdo->exec('PRAGMA user_version = 7');
    $pdo->commit();
}

/** v6: Angebote mit Holzpositionen aus der Kalkulation (QUO-01..03) */
function migrate_v6(PDO $pdo): void
{
    $pdo->beginTransaction();
    $add = function (string $t, string $col, string $def) use ($pdo) {
        $cols = array_column($pdo->query("PRAGMA table_info($t)")->fetchAll(), 'name');
        if (!in_array($col, $cols, true)) {
            $pdo->exec("ALTER TABLE $t ADD COLUMN $col $def");
        }
    };
    foreach ([['projekt_id', 'INTEGER'], ['gueltig_bis', 'TEXT'], ['gruppe', "TEXT NOT NULL DEFAULT ''"], ['skonto', 'INTEGER NOT NULL DEFAULT 0'],
        ['betreuer', 'TEXT'], ['notiz', 'TEXT']] as [$c, $d]) {
        $add('auftraege', $c, $d);
    }
    foreach ([['typ', "TEXT NOT NULL DEFAULT 'frei'"], ['art', "TEXT NOT NULL DEFAULT 'haupt'"], ['ref', 'INTEGER'], ['params', 'TEXT'], ['sku', 'TEXT'],
        ['einheit', 'TEXT'], ['ek_m2', 'REAL'], ['db_m2', 'REAL'], ['gesperrt', 'TEXT']] as [$c, $d]) {
        $add('auftrag_positionen', $c, $d);
    }
    $pdo->exec('PRAGMA user_version = 6');
    $pdo->commit();
}

/** v5: Bauvorhaben, erweiterte Verkaufschancen (SAL-02/03), Muster am Bauvorhaben */
function migrate_v5(PDO $pdo): void
{
    $meta = 'created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT, created_by INTEGER, updated_by INTEGER, deleted_at TEXT';
    $pdo->beginTransaction();
    $pdo->exec("CREATE TABLE IF NOT EXISTS projekte (id INTEGER PRIMARY KEY AUTOINCREMENT, firma_id INTEGER NOT NULL DEFAULT 1, name TEXT NOT NULL,
        adresse TEXT, plz TEXT, ort TEXT, land TEXT, bauherr TEXT, architekt TEXT, phase TEXT, anwendung TEXT, flaeche REAL, entscheidung TEXT,
        lieferwunsch TEXT, fachberater TEXT, notiz TEXT, $meta)");
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_projekte_plz ON projekte(firma_id, plz)');
    $add = function (string $t, string $col, string $def) use ($pdo) {
        $cols = array_column($pdo->query("PRAGMA table_info($t)")->fetchAll(), 'name');
        if (!in_array($col, $cols, true)) {
            $pdo->exec("ALTER TABLE $t ADD COLUMN $col $def");
        }
    };
    foreach ([['projekt_id', 'INTEGER'], ['m2', 'REAL'], ['produkt', 'TEXT'], ['wahrsch', 'INTEGER'], ['next_action', 'TEXT'], ['next_date', 'TEXT'],
        ['verlust_grund', 'TEXT'], ['verlust_notiz', 'TEXT'], ['quelle', 'TEXT'], ['betreuer', 'TEXT']] as [$c, $d]) {
        $add('deals', $c, $d);
    }
    $add('muster', 'projekt_id', 'INTEGER');
    // alte Stufen auf neue abbilden
    $pdo->exec("UPDATE deals SET stage = 'Neu' WHERE stage = 'Lead'");
    $pdo->exec("UPDATE deals SET next_action = COALESCE(next_action, 'Nachfassen'), next_date = COALESCE(next_date, date('now', '+7 day'))
        WHERE stage NOT IN ('Gewonnen', 'Verloren')");
    $pdo->exec("UPDATE deals SET verlust_grund = COALESCE(NULLIF(verlust_grund, ''), 'Sonstiger Grund'), verlust_notiz = COALESCE(verlust_notiz, 'aus Altbestand')
        WHERE stage = 'Verloren'");
    $pdo->exec('PRAGMA user_version = 5');
    $pdo->commit();
}

/** v4: Kundenliste je Firma (kundenfirma) + Kontaktrolle; bestehende Kunden -> Kunde bei Firma 1 */
function migrate_v4(PDO $pdo): void
{
    $meta = 'created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT, created_by INTEGER, updated_by INTEGER, deleted_at TEXT';
    $pdo->beginTransaction();
    $cols = array_column($pdo->query('PRAGMA table_info(kunden)')->fetchAll(), 'name');
    if (!in_array('rolle', $cols, true)) {
        $pdo->exec("ALTER TABLE kunden ADD COLUMN rolle TEXT NOT NULL DEFAULT ''");
    }
    if (!in_array('adresse', $cols, true)) {
        $pdo->exec('ALTER TABLE kunden ADD COLUMN adresse TEXT');
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS kundenfirma (id INTEGER PRIMARY KEY AUTOINCREMENT, kunde_id INTEGER NOT NULL REFERENCES kunden(id),
        firma_id INTEGER NOT NULL, typ TEXT NOT NULL DEFAULT 'Interessent', betreuer TEXT, kundennr TEXT, rechnung TEXT, liefer TEXT, uid TEXT,
        newsletter INTEGER NOT NULL DEFAULT 0, newsletter_at TEXT, notiz TEXT, $meta)");
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_kf_firma ON kundenfirma(firma_id, kunde_id)');
    $pdo->exec("INSERT INTO kundenfirma (kunde_id, firma_id, typ, betreuer, notiz, kundennr)
        SELECT k.id, 1, k.typ, k.betreuer, k.notiz, 'K-' || printf('%04d', k.id) FROM kunden k
        WHERE k.deleted_at IS NULL AND NOT EXISTS (SELECT 1 FROM kundenfirma f WHERE f.kunde_id = k.id)");
    $pdo->exec('PRAGMA user_version = 4');
    $pdo->commit();
}

/** v3: jeder Vorgang gehoert genau einer Firma (ARCH-07). Bestehende Daten -> Firma 1. */
function migrate_v3(PDO $pdo): void
{
    $pdo->beginTransaction();
    foreach (['deals', 'auftraege', 'muster', 'aufgaben'] as $t) {
        $cols = array_column($pdo->query("PRAGMA table_info($t)")->fetchAll(), 'name');
        if (!in_array('firma_id', $cols, true)) {
            $pdo->exec("ALTER TABLE $t ADD COLUMN firma_id INTEGER NOT NULL DEFAULT 1");
        }
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_{$t}_firma ON $t(firma_id)");
    }
    $pdo->exec('PRAGMA user_version = 3');
    $pdo->commit();
}

/* ---------- Sicherung: einmal pro Tag eine Kopie, 30 Tage aufbewahren ---------- */
function daily_backup(): void
{
    $dir = data_dir() . '/backups';
    if (!is_dir($dir) && !@mkdir($dir, 0700, true)) {
        return;
    }
    $file = $dir . '/erp-' . date('Y-m-d') . '.sqlite';
    if (is_file($file)) {
        return;
    }
    try {
        db()->exec('VACUUM INTO ' . db()->quote($file));
    } catch (Throwable $e) {
        error_log('Backup fehlgeschlagen: ' . $e->getMessage());
        return;
    }
    $all = glob($dir . '/erp-*.sqlite') ?: [];
    sort($all);
    foreach (array_slice($all, 0, max(0, count($all) - BACKUP_KEEP)) as $old) {
        @unlink($old);
    }
}

/* ---------- Lesen ---------- */
function load_all(bool $gf = false, int $uid = 0): array
{
    $pdo = db();
    $q = fn(string $sql) => $pdo->query($sql)->fetchAll();
    $out = [];
    $out['kunden'] = array_map(fn($r) => [
        'id' => (int)$r['id'], 'firma' => $r['firma'], 'kontakt' => $r['kontakt'], 'rolle' => $r['rolle'], 'adresse' => $r['adresse'],
        'ort' => $r['ort'], 'tel' => $r['tel'], 'mail' => $r['mail'], 'plz' => $r['plz'] ?? '', 'land' => $r['land'] ?: 'AT',
        'sprache' => $r['sprache'] ?: 'DE', 'ist_firma' => (bool)($r['ist_firma'] ?? 0),
        'anrede' => $r['anrede'] ?? '', 'titel' => $r['titel'] ?? '', 'vorname' => $r['vorname'] ?? '', 'nachname' => $r['nachname'] ?? '',
        'interessen' => $r['interessen'] ?? '',
        'quelle' => $r['quelle'] ?? '', 'zusatz' => $r['zusatzrollen'] ?? '', 'vollst_ok' => (bool)($r['vollst_ok'] ?? 0),
        'created' => $r['created_at'], 'mine' => $uid > 0 && (int)$r['created_by'] === $uid, 'mobil' => $r['mobil'] ?? '',
        'rechtsform' => $r['rechtsform'] ?? '', 'uidnr' => $r['uid_nr'] ?? '',
    ], $q('SELECT * FROM kunden WHERE deleted_at IS NULL ORDER BY firma COLLATE NOCASE'));
    $out['ansprechpartner'] = array_map(fn($r) => [
        'id' => (int)$r['id'], 'kunde' => (int)$r['kunde_id'], 'anrede' => $r['anrede'], 'titel' => $r['titel'], 'vorname' => $r['vorname'], 'nachname' => $r['nachname'],
        'position' => $r['position'], 'mobil' => $r['mobil'], 'office' => $r['office'], 'mail' => $r['mail'], 'notiz' => $r['notiz'], 'haupt' => (bool)$r['haupt'],
    ], $q('SELECT * FROM ansprechpartner WHERE deleted_at IS NULL ORDER BY haupt DESC, nachname COLLATE NOCASE'));
    $out['kf'] = array_map(fn($r) => [
        'id' => (int)$r['id'], 'kunde' => (int)$r['kunde_id'], 'firma' => (int)$r['firma_id'], 'typ' => $r['typ'], 'betreuer' => $r['betreuer'],
        'kundennr' => $r['kundennr'], 'rechnung' => $r['rechnung'], 'liefer' => $r['liefer'], 'uid' => $r['uid'],
        'newsletter' => (bool)$r['newsletter'], 'newsletter_at' => $r['newsletter_at'], 'notiz' => $r['notiz'],
    ], $q('SELECT * FROM kundenfirma WHERE deleted_at IS NULL ORDER BY id'));
    $out['deals'] = array_map(fn($r) => [
        'id' => (int)$r['id'], 'firma' => (int)$r['firma_id'], 'kunde' => (int)$r['kunde_id'], 'titel' => $r['titel'], 'wert' => (float)$r['wert'], 'stage' => $r['stage'],
        'projekt' => (int)$r['projekt_id'], 'm2' => $r['m2'] === null ? null : (float)$r['m2'], 'produkt' => $r['produkt'], 'wahrsch' => $r['wahrsch'] === null ? null : (int)$r['wahrsch'],
        'next_action' => $r['next_action'], 'next_date' => $r['next_date'], 'verlust' => $r['verlust_grund'], 'verlust_notiz' => $r['verlust_notiz'],
        'quelle' => $r['quelle'], 'betreuer' => $r['betreuer'], 'created' => $r['created_at'],
        'quelle_detail' => $r['quelle_detail'] ?? '', 'empfehler' => (int)($r['empfehler_id'] ?? 0), 'empfehler_name' => $r['empfehler_name'] ?? '', 'kanal' => $r['kanal'] ?? '',
        'geschlossen_am' => $r['geschlossen_am'] ?? null, 'ap' => (int)($r['ap_id'] ?? 0),
        'anzahlung_pct' => $r['anzahlung_pct'] === null ? null : (float)$r['anzahlung_pct'], 'tr_nr' => $r['tr_nr'] ?? '', 'tr_betrag' => $r['tr_betrag'] === null ? null : (float)$r['tr_betrag'],
        'tr_datum' => $r['tr_datum'] ?? null, 'zahlung_datum' => $r['zahlung_datum'] ?? null, 'zahlung_betrag' => $r['zahlung_betrag'] === null ? null : (float)$r['zahlung_betrag'],
        'freigabe' => $r['gf_freigabe'] ?? '', 'sr_nr' => $r['sr_nr'] ?? '', 'sr_betrag' => $r['sr_betrag'] === null ? null : (float)$r['sr_betrag'],
        'sr_datum' => $r['sr_datum'] ?? null, 'sz_datum' => $r['sz_datum'] ?? null,
    ], $q('SELECT * FROM deals WHERE deleted_at IS NULL ORDER BY id'));
    $out['projekte'] = array_map(fn($r) => [
        'id' => (int)$r['id'], 'firma' => (int)$r['firma_id'], 'name' => $r['name'], 'adresse' => $r['adresse'], 'plz' => $r['plz'], 'ort' => $r['ort'],
        'land' => $r['land'], 'bauherr' => $r['bauherr'], 'architekt' => $r['architekt'], 'phase' => $r['phase'], 'anwendung' => $r['anwendung'],
        'flaeche' => $r['flaeche'] === null ? null : (float)$r['flaeche'], 'entscheidung' => $r['entscheidung'], 'lieferwunsch' => $r['lieferwunsch'],
        'fachberater' => $r['fachberater'], 'notiz' => $r['notiz'], 'created' => $r['created_at'],
        'produkt' => $r['produkt'] ?? '', 'profil' => $r['profil'] ?? '', 'masse' => $r['masse'] ?? '',
        'bauherr_id' => (int)($r['bauherr_id'] ?? 0), 'architekt_id' => (int)($r['architekt_id'] ?? 0), 'handwerker_id' => (int)($r['handwerker_id'] ?? 0),
        'kein_handwerker' => (bool)($r['kein_handwerker'] ?? 0),
        'lat' => $r['lat'] === null ? null : (float)$r['lat'], 'lng' => $r['lng'] === null ? null : (float)$r['lng'], 'geo' => $r['geo_status'] ?? '',
        'foto_status' => $r['foto_status'] ?? '', 'foto_am' => $r['foto_am'] ?? null, 'foto_erlaubnis' => $r['foto_erlaubnis'] ?? '',
    ], $q('SELECT * FROM projekte WHERE deleted_at IS NULL ORDER BY id DESC'));
    $pos = [];
    foreach ($q('SELECT * FROM auftrag_positionen ORDER BY auftrag_id, sort') as $p) {
        $x = ['t' => $p['text'], 'm' => (float)$p['menge'], 'p' => (float)$p['preis'], 'typ' => $p['typ'], 'art' => $p['art'],
            'ref' => $p['ref'] === null ? null : (int)$p['ref'], 'sku' => $p['sku'], 'einheit' => $p['einheit'] ?: 'Stk', 'gesperrt' => $p['gesperrt']];
        if ($p['params']) {
            $j = json_decode($p['params'], true) ?: [];
            $x['params'] = $j['in'] ?? [];
            $x['t2'] = $j['zusatz'] ?? '';
            $x['info'] = $j['info'] ?? [];
            if (!$gf) {
                unset($x['info']['faktor']);
            }
        }
        if ($gf) {
            $x['ek_m2'] = $p['ek_m2'] === null ? null : (float)$p['ek_m2'];
            $x['db_m2'] = $p['db_m2'] === null ? null : (float)$p['db_m2'];
        }
        $pos[(int)$p['auftrag_id']][] = $x;
    }
    $out['auftraege'] = array_map(fn($r) => [
        'id' => (int)$r['id'], 'firma' => (int)$r['firma_id'], 'nr' => $r['nr'], 'kunde' => (int)$r['kunde_id'], 'datum' => $r['datum'], 'status' => $r['status'],
        'projekt' => (int)$r['projekt_id'], 'gueltig_bis' => $r['gueltig_bis'], 'gruppe' => $r['gruppe'], 'skonto' => (bool)$r['skonto'],
        'betreuer' => $r['betreuer'], 'notiz' => $r['notiz'], 'liefer_kw' => $r['liefer_kw'] ?? null,
        'pos' => $pos[(int)$r['id']] ?? [],
    ], $q('SELECT * FROM auftraege WHERE deleted_at IS NULL ORDER BY datum DESC, id DESC'));
    $out['muster'] = array_map(fn($r) => [
        'id' => (int)$r['id'], 'firma' => (int)$r['firma_id'], 'kunde' => (int)$r['kunde_id'], 'artikel' => $r['artikel'], 'projekt' => (int)$r['projekt_id'], 'datum' => $r['datum'], 'status' => $r['status'], 'adresse' => $r['lieferadresse'] ?? '',
    ], $q('SELECT * FROM muster WHERE deleted_at IS NULL ORDER BY datum DESC, id DESC'));
    $out['aufgaben'] = array_map(fn($r) => [
        'id' => (int)$r['id'], 'firma' => (int)$r['firma_id'], 't' => $r['titel'], 'wer' => $r['wer'], 'bis' => $r['bis'], 'done' => (bool)$r['erledigt'],
        'deal' => (int)($r['deal_id'] ?? 0), 'von' => $r['von'] ?? '', 'typ' => $r['typ'] ?? '', 'ergebnis' => $r['ergebnis'] ?? '', 'kat' => in_array($r['kat'] ?? '', ['intern', 'privat'], true) ? $r['kat'] : 'job',
        'kunde' => (int)($r['kunde_id'] ?? 0), 'projekt' => (int)($r['projekt_id'] ?? 0), 'notiz' => $r['notiz'] ?? '',
        'thema' => $r['thema'] ?? '', 'abteilung' => $r['abteilung'] ?? '',
        'kname' => $r['kontakt_name'] ?? '', 'ktel' => $r['kontakt_tel'] ?? '',
        'prio' => (int)(($r['prio'] ?? '') ?: 2), 'am' => $r['created_at'] ?? null, 'erledigt_am' => $r['erledigt_am'] ?? null,
        'schritt' => (bool)($r['schritt'] ?? 0),
    ], array_values(array_filter($q('SELECT * FROM aufgaben WHERE deleted_at IS NULL ORDER BY id'),
        fn($r) => ($r['kat'] ?? '') !== 'privat' || (int)$r['created_by'] === $uid))); // „Mein To-do“ sieht niemand sonst, auch nicht die GF
    $out['verlauf'] = array_map(fn($r) => [
        'id' => (int)$r['id'], 'firma' => (int)$r['firma_id'], 'deal' => (int)$r['deal_id'], 'kunde' => (int)$r['kunde_id'], 'art' => $r['art'],
        'ergebnis' => $r['ergebnis'], 'notiz' => $r['notiz'], 'wer' => $r['wer'], 'datum' => $r['datum'], 'created' => $r['created_at'], 'aktion' => $r['aktion'] ?? '',
    ], $q('SELECT * FROM verlauf WHERE deleted_at IS NULL ORDER BY datum, id'));
    $out['eingang'] = array_map(fn($r) => [
        'id' => (int)$r['id'], 'firma' => (int)$r['firma_id'], 'quelle' => $r['quelle'], 'text' => $r['text'], 'name' => $r['name'], 'tel' => $r['tel'], 'mail' => $r['mail'],
        'plz' => $r['plz'], 'ort' => $r['ort'], 'betreff' => $r['betreff'], 'erfasst_von' => $r['erfasst_von'], 'zugewiesen_an' => $r['zugewiesen_an'],
        'zugewiesen_von' => $r['zugewiesen_von'], 'zugewiesen_am' => $r['zugewiesen_am'], 'status' => $r['status'], 'uebernommen_von' => $r['uebernommen_von'],
        'uebernommen_am' => $r['uebernommen_am'], 'deal' => (int)($r['deal_id'] ?? 0), 'notiz' => $r['notiz'], 'eskaliert_am' => $r['eskaliert_am'],
        'aufgabe' => (int)($r['aufgabe_id'] ?? 0), 'created' => $r['created_at'], 'angelegt_am' => $r['angelegt_am'],
    ], $q("SELECT * FROM eingang WHERE deleted_at IS NULL AND (status IN ('neu','zugewiesen','uebernommen') OR created_at > datetime('now','-120 days')) ORDER BY id DESC"));
    $out['pinfos'] = array_map(fn($r) => [
        'id' => (int)$r['id'], 'firma' => (int)$r['firma_id'], 'projekt' => (int)$r['projekt_id'], 'name' => $r['name'], 'kunde' => (int)($r['kunde_id'] ?? 0),
        'tel' => $r['tel'], 'rolle' => $r['rolle'], 'art' => $r['art'], 'quelle' => $r['quelle'], 'datum' => $r['datum'], 'notiz' => $r['notiz'], 'created' => $r['created_at'],
    ], $q('SELECT * FROM pinfos WHERE deleted_at IS NULL ORDER BY id'));
    $out['aenderungen'] = array_map(fn($r) => ['t' => $r['tabelle'], 'id' => (int)$r['datensatz'], 'feld' => $r['feld'], 'alt' => $r['alt'], 'neu' => $r['neu'],
        'wer' => $r['name'], 'am' => $r['created_at']], $q('SELECT * FROM aenderungen ORDER BY id DESC LIMIT 3000'));
    $out['dateien'] = array_map(fn($r) => [
        'id' => (int)$r['id'], 'entity' => $r['entity'], 'entity_id' => (int)$r['entity_id'], 'name' => $r['name'],
        'mime' => $r['mime'], 'size' => (int)$r['size'], 'art' => $r['art'] ?? '', 'am' => $r['created_at'] ?? null, 'von' => $r['von'] ?? '',
    ], $q('SELECT d.*, u.name AS von FROM dateien d LEFT JOIN users u ON u.id = d.created_by WHERE d.deleted_at IS NULL ORDER BY d.id'));
    return $out;
}

/* ---------- Schreiben ---------- */
class InputError extends RuntimeException {}

function clean_record(string $table, array $in): array
{
    $def = schema()[$table] ?? null;
    if (!$def) {
        throw new InputError('Unbekannte Tabelle.');
    }
    $row = [];
    foreach ($def as $key => [$col, $type, $required, $opt]) {
        $v = $in[$key] ?? null;
        switch ($type) {
            case 's':
                $v = trim((string)($v ?? ''));
                if (mb_strlen($v) > $opt) {
                    throw new InputError("Feld „{$key}“ ist zu lang.");
                }
                if ($required && $v === '') {
                    throw new InputError("Feld „{$key}“ darf nicht leer sein.");
                }
                break;
            case 'e':
                $v = (string)$v;
                if (!in_array($v, $opt, true)) {
                    throw new InputError("Ungültiger Wert für „{$key}“.");
                }
                break;
            case 'i':
                $v = (int)$v;
                $st = db()->prepare("SELECT COUNT(*) FROM $opt WHERE id = ? AND deleted_at IS NULL");
                $st->execute([$v]);
                if ((int)$st->fetchColumn() === 0) {
                    throw new InputError('Der gewählte Kunde existiert nicht (mehr).');
                }
                break;
            case 'o':
                $v = (int)$v;
                if ($v === 0) {
                    $v = null;
                    break;
                }
                $st = db()->prepare("SELECT COUNT(*) FROM $opt WHERE id = ? AND deleted_at IS NULL");
                $st->execute([$v]);
                if ((int)$st->fetchColumn() === 0) {
                    throw new InputError('Verknüpfter Datensatz existiert nicht (mehr).');
                }
                break;
            case 'p':
                $v = max(0, min(100, (int)$v));
                break;
            case 'g':
                $v = (int)$v;
                $ids = array_map(fn($g) => (int)($g['id'] ?? 0), (load_settings()['gesellschaften'] ?? [['id' => 1]]));
                if (!in_array($v, $ids, true)) {
                    throw new InputError('Unbekannte Firma.');
                }
                break;
            case 'f':
                $v = is_numeric($v) ? round((float)$v, 2) : 0.0;
                if ($v < 0 || $v > 1e12) {
                    throw new InputError("Ungültige Zahl bei „{$key}“.");
                }
                break;
            case 'd':
                $v = (string)($v ?? '');
                if ($v === '' && !$required) {
                    $v = null;
                    break;
                }
                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || !checkdate((int)substr($v, 5, 2), (int)substr($v, 8, 2), (int)substr($v, 0, 4))) {
                    throw new InputError("Ungültiges Datum bei „{$key}“.");
                }
                break;
            case 'b':
                $v = $v ? 1 : 0;
                break;
        }
        $row[$col] = $v;
    }
    return $row;
}

/**
 * Angebotspositionen. Holzpositionen werden serverseitig neu kalkuliert (Preis, EK, DB) – der Browser liefert nur die Auswahl.
 * Staffel über die gesamte Holzfläche der Hauptpositionen (PRICE-07). Rueckgabe: [Zeilen, Sperrgruende].
 */
function build_positions(mixed $pos, array $row): array
{
    if (!is_array($pos) || count($pos) > 200) {
        throw new InputError('Ungültige Positionen.');
    }
    $calc = function (array $params, float $gesamt) use ($row): array {
        $in = $params + ['gruppe' => $row['gruppe'] ?: 'Privat', 'skonto' => (bool)$row['skonto'], 'gesamt_m2' => $gesamt];
        try {
            return kalkulieren($in, true);
        } catch (InputError $e) {
            return ['sperre' => [$e->getMessage()], 'freigabe' => false, 'brett_m2' => 0.0];
        }
    };
    // 1. Durchlauf: Holzflaeche der Hauptpositionen fuer die Staffel
    $gesamt = 0.0;
    foreach ($pos as $p) {
        if (($p['typ'] ?? '') === 'holz' && ($p['art'] ?? 'haupt') === 'haupt' && is_array($p['params'] ?? null)) {
            $gesamt += (float)($calc($p['params'], 0)['brett_m2'] ?? 0);
        }
    }
    $out = [];
    $sperren = [];
    foreach (array_values($pos) as $i => $p) {
        $typ = in_array($p['typ'] ?? '', ['holz', 'fracht', 'frei'], true) ? $p['typ'] : 'frei';
        $art = in_array($p['art'] ?? '', ['haupt', 'alternative', 'optional'], true) ? $p['art'] : 'haupt';
        $ref = isset($p['ref']) && is_numeric($p['ref']) ? (int)$p['ref'] : null;
        if ($typ === 'holz') {
            $params = array_intersect_key((array)($p['params'] ?? []), array_flip(['familie', 'seite', 'profil', 'breite', 'staerke', 'laenge', 'modus', 'menge', 'sichtbreite', 'fix']));
            // fix = vereinbarter Preis €/m² aus der Projektkalkulation (KALK-07). Menge, Material und EK rechnet der Server weiter selbst.
            $fix = isset($params['fix']) && is_numeric($params['fix']) && (float)$params['fix'] > 0 ? round((float)$params['fix'], 2) : null;
            if ($fix === null) {
                unset($params['fix']);
            }
            $r = $calc($params, $gesamt);
            if ($fix !== null && isset($r['ek_m2'])) {
                $skonto = !empty($row['skonto']) ? 0.02 : 0.0;
                $dbFix = round($fix * (1 - $skonto) - (float)$r['ek_m2'], 2);
                $r['sperre'] = array_values(array_filter($r['sperre'] ?? [], fn($x) => !str_contains($x, 'Mindest-DB')));
                if ($dbFix < MINDEST_DB) {
                    $r['sperre'][] = 'Deckungsbeitrag unter dem Mindest-DB von 20,00 €/m² – gesperrt, auch für die GF (PRICE-02).';
                }
                $r['vk_m2'] = $fix;
                $r['db_netto_m2'] = $dbFix;
            }
            $txt = isset($r['produkt']) ? sprintf('%s %s %s %d×%d mm%s', $r['produkt'], $r['seite'], $r['profil'], $r['staerke'], $r['breite'],
                $r['laenge'] ? ', Länge ' . number_format($r['laenge'] / 1000, 1, ',', '') . ' m' : '') : 'Holzposition';
            $zusatz = trim((string)($p['t2'] ?? ''));
            $info = array_intersect_key($r, array_flip(['bretter', 'lfm', 'sicht_m2', 'profil_de', 'profil_en', 'gesamt_m2', 'laenge', 'faktor', 'warnung']));
            if ($fix !== null) {
                $info['fixpreis'] = true;
            }
            if ($r['sperre']) {
                $sperren[] = 'Pos. ' . ($i + 1) . ': ' . $r['sperre'][0];
            }
            $out[] = ['typ' => 'holz', 'art' => $art, 'ref' => $ref, 'text' => $txt . ($zusatz !== '' ? ' – ' . mb_substr($zusatz, 0, 300) : ''),
                'menge' => round((float)($r['brett_m2'] ?? 0), 3), 'preis' => (float)($r['vk_m2'] ?? 0), 'einheit' => 'm²', 'sku' => $r['sku'] ?? '',
                'params' => json_encode(['in' => $params, 'zusatz' => $zusatz, 'info' => $info], JSON_UNESCAPED_UNICODE),
                'ek_m2' => $r['ek_m2'] ?? null, 'db_m2' => $r['db_netto_m2'] ?? null, 'gesperrt' => $r['sperre'] ? implode(' ', $r['sperre']) : null];
            continue;
        }
        $t = trim((string)($p['t'] ?? ''));
        if ($t === '') {
            continue;
        }
        $m = is_numeric($p['m'] ?? null) ? (float)$p['m'] : 0;
        $pr = is_numeric($p['p'] ?? null) ? (float)$p['p'] : 0;
        if (mb_strlen($t) > 500 || $m < 0 || $m > 1e9 || abs($pr) > 1e9) {
            throw new InputError('Ungültige Position ' . ($i + 1) . '.');
        }
        $out[] = ['typ' => $typ, 'art' => $art, 'ref' => $ref, 'text' => $t, 'menge' => round($m, 3), 'preis' => round($pr, 2),
            'einheit' => mb_substr(trim((string)($p['einheit'] ?? 'Stk')), 0, 20), 'sku' => null, 'params' => null, 'ek_m2' => null, 'db_m2' => null, 'gesperrt' => null];
    }
    return [$out, $sperren];
}

function clean_positions(mixed $pos): array
{
    if (!is_array($pos) || count($pos) > 200) {
        throw new InputError('Ungültige Positionen.');
    }
    $out = [];
    foreach ($pos as $p) {
        $t = trim((string)($p['t'] ?? ''));
        if ($t === '') {
            continue;
        }
        if (mb_strlen($t) > 500) {
            throw new InputError('Positionstext zu lang.');
        }
        $m = is_numeric($p['m'] ?? null) ? (float)$p['m'] : 0;
        $pr = is_numeric($p['p'] ?? null) ? (float)$p['p'] : 0;
        if ($m < 0 || $m > 1e9 || $pr < -1e9 || $pr > 1e9) {
            throw new InputError('Ungültige Menge oder ungültiger Preis.');
        }
        $out[] = [$t, round($m, 3), round($pr, 2)];
    }
    return $out;
}

function save_record(string $table, array $in, int $uid, bool $gf = false): int
{
    $row = clean_record($table, $in);
    if ($table === 'kunden') {
        // nur Vermittler/Lieferant als Zusatzrolle
        $row['zusatzrollen'] = implode(',', array_values(array_intersect(['Vermittler', 'Lieferant'], array_map('trim', explode(',', (string)$row['zusatzrollen'])))));
        // Formulare, die diese Felder nicht kennen (z. B. Pitch), überschreiben sie nicht
        if ((int)($in['id'] ?? 0) > 0) {
            foreach (['quelle' => 'quelle', 'zusatz' => 'zusatzrollen', 'vollst_ok' => 'vollst_ok', 'rechtsform' => 'rechtsform', 'uidnr' => 'uid_nr'] as $k => $c) {
                if (!array_key_exists($k, $in)) {
                    unset($row[$c]);
                }
            }
        }
    }
    if ($table === 'deals') {
        $aktiv = in_array($row['stage'], PHASEN_OFFEN, true);
        if ($aktiv && (int)($in['id'] ?? 0) === 0 && ($row['next_action'] === '' || $row['next_date'] === null) && regel_sperrt('next_action')) {
            throw new InputError('Jede aktive Verkaufschance braucht eine nächste Aktion mit Datum.');
        }
        if ($row['stage'] === 'Verloren' && ($row['verlust_grund'] ?? '') === '' && regel_sperrt('verlust_grund')) {
            throw new InputError('Bitte einen Verlustgrund angeben.');
        }
        if ($row['stage'] === 'Verloren' && $row['verlust_grund'] === 'Sonstiger Grund' && $row['verlust_notiz'] === '' && regel_sperrt('verlust_grund')) {
            throw new InputError('Bitte den sonstigen Grund kurz beschreiben.');
        }
    }
    $pdo = db();
    $id = (int)($in['id'] ?? 0);
    $pdo->beginTransaction();
    try {
        if ($id > 0) {
            $st = $pdo->prepare("SELECT COUNT(*) FROM $table WHERE id = ? AND deleted_at IS NULL");
            $st->execute([$id]);
            if ((int)$st->fetchColumn() === 0) {
                throw new InputError('Der Datensatz existiert nicht mehr.');
            }
            $alt = null;
            if (in_array($table, ['deals', 'projekte'], true)) {
                $q = $pdo->prepare("SELECT * FROM $table WHERE id = ?");
                $q->execute([$id]);
                $alt = $q->fetch();
                aenderungen_protokollieren($pdo, $table, $id, $alt, $row, $uid);
            }
            if ($table === 'aufgaben') {
                privat_pruefen($id, $uid);
                $q = $pdo->prepare('SELECT * FROM aufgaben WHERE id = ?');
                $q->execute([$id]);
                $altA = $q->fetch();
                if ($altA && (int)$altA['schritt'] === 1 && (int)$altA['deal_id'] > 0) {
                    $row['schritt'] = 1;
                    $row['deal_id'] = $altA['deal_id'];
                    schritt_regeln($pdo, $altA, $row, $in, $uid);
                }
                if ($altA) {
                    erledigt_info($pdo, $altA, $row, $uid);
                }
            }
            if ($table === 'deals') {
                // Projektleiter: nur er selbst oder die GF dürfen ihn ändern bzw. die Anfrage schließen
                $pl = (string)($alt['betreuer'] ?? '');
                if ($pl !== '' && (string)$row['betreuer'] !== $pl && !ist_pl_oder_gf($pdo, $uid, $pl)) {
                    throw new InputError('Den Projektleiter kann nur ' . $pl . ' selbst oder die Geschäftsführung ändern.');
                }
                if (in_array($alt['stage'], PHASEN_OFFEN, true) && !in_array($row['stage'], PHASEN_OFFEN, true) && !ist_pl_oder_gf($pdo, $uid, $pl)) {
                    throw new InputError('Schließen kann diese Anfrage nur der Projektleiter (' . ($pl ?: '–') . ') oder die Geschäftsführung.');
                }
                // Geld-Felder, die ein Formular nicht mitschickt, bleiben erhalten
                foreach (['anzahlung_pct' => 'anzahlung_pct', 'tr_nr' => 'tr_nr', 'tr_betrag' => 'tr_betrag', 'tr_datum' => 'tr_datum', 'zahlung_datum' => 'zahlung_datum',
                          'zahlung_betrag' => 'zahlung_betrag', 'freigabe' => 'gf_freigabe', 'sr_nr' => 'sr_nr', 'sr_betrag' => 'sr_betrag', 'sr_datum' => 'sr_datum', 'sz_datum' => 'sz_datum'] as $k => $c) {
                    if (!array_key_exists($k, $in) && array_key_exists($c, $alt)) {
                        $row[$c] = $alt[$c];
                    }
                }
                geld_regeln($alt, $row, $uid);
                naechste_aktion($pdo, $alt, $row, $in, $id, $uid);
                if (!in_array($row['stage'], PHASEN_OFFEN, true)) {
                    $row['geschlossen_am'] = !in_array($alt['stage'], PHASEN_OFFEN, true) ? ($alt['geschlossen_am'] ?? date('Y-m-d')) : date('Y-m-d');
                } else {
                    $row['geschlossen_am'] = null;
                }
            }
            $set = implode(', ', array_map(fn($c) => "$c = ?", array_keys($row)));
            $pdo->prepare("UPDATE $table SET $set, updated_at = CURRENT_TIMESTAMP, updated_by = ? WHERE id = ?")
                ->execute([...array_values($row), $uid, $id]);
            if ($table === 'projekte' && $alt) {
                foreach (['adresse', 'plz', 'ort', 'land'] as $c) {
                    if ((string)($alt[$c] ?? '') !== (string)($row[$c] ?? '')) {
                        $pdo->prepare("UPDATE projekte SET lat = NULL, lng = NULL, geo_status = '' WHERE id = ?")->execute([$id]);
                        break;
                    }
                }
            }
            if ($table === 'deals' && $alt && is_array($in['_aktion'] ?? null) && in_array($row['stage'], PHASEN_OFFEN, true)) {
                // alte „erledigt / nicht erledigt“-Wege: erster offener Schritt wird erledigt, die neue Aktion wird ein Schritt
                $st = $pdo->prepare("SELECT id FROM aufgaben WHERE deal_id = ? AND schritt = 1 AND erledigt = 0 AND deleted_at IS NULL ORDER BY COALESCE(bis, '9999'), id LIMIT 1");
                $st->execute([$id]);
                $sid = (int)$st->fetchColumn();
                if ($sid) {
                    $pdo->prepare("UPDATE aufgaben SET erledigt = 1, erledigt_am = datetime('now'), ergebnis = ? WHERE id = ?")
                        ->execute([mb_substr((string)($in['_aktion']['ergebnis'] ?? 'erledigt'), 0, 200), $sid]);
                }
                $wer = trim((string)($in['_aktion']['wer'] ?? '')) ?: (string)$row['betreuer'];
                schritt_anlegen($pdo, $row + ['projekt_id' => $alt['projekt_id']], $id, (string)$row['next_action'], $wer, $row['next_date'], team_name($pdo, $uid), $uid);
                schritte_sync($pdo, $id);
            }
            if ($table === 'deals' && $alt && in_array($alt['stage'], PHASEN_OFFEN, true) && !in_array($row['stage'], PHASEN_OFFEN, true)) {
                schritte_schliessen($pdo, $row + ['projekt_id' => $alt['projekt_id']], $id, $uid);
                schritte_sync($pdo, $id);
            }
            if ($table === 'aufgaben') {
                $pdo->prepare("UPDATE aufgaben SET erledigt_am = CASE WHEN erledigt = 1 THEN COALESCE(erledigt_am, datetime('now')) ELSE NULL END WHERE id = ?")->execute([$id]);
            }
            // erledigte Buchhaltungs-Schritte haken die passende Aufgabe ab
            if ($table === 'deals' && $alt) {
                $fertig = $pdo->prepare("UPDATE aufgaben SET erledigt = 1, erledigt_am = datetime('now'), ergebnis = ? WHERE deal_id = ? AND wer = 'Buchhaltung' AND erledigt = 0 AND titel LIKE ?");
                if ($alt['stage'] === 'Teilrechnung erstellen' && $row['stage'] !== 'Teilrechnung erstellen') {
                    $fertig->execute(['Teilrechnung ' . ($row['tr_nr'] ?? ''), $id, '💶 Teilrechnung%']);
                }
                if (trim((string)($row['sr_nr'] ?? '')) !== '' || ($alt['stage'] === 'Schlussrechnung offen' && $row['stage'] !== 'Schlussrechnung offen')) {
                    $fertig->execute(['Schlussrechnung ' . ($row['sr_nr'] ?? ''), $id, '💶 Schlussrechnung%']);
                }
            }
            if ($table === 'deals' && $alt && $row['stage'] === 'Teilrechnung erstellen' && $alt['stage'] !== 'Teilrechnung erstellen') {
                buchhaltung_info($pdo, $row + ['firma_id' => $alt['firma_id'], 'kunde_id' => $alt['kunde_id'], 'projekt_id' => $alt['projekt_id']], $id, $uid, 'tr');
            }
            if ($table === 'deals' && $alt && $row['stage'] === 'Schlussrechnung offen' && $alt['stage'] !== 'Schlussrechnung offen') {
                buchhaltung_info($pdo, $row + ['firma_id' => $alt['firma_id'], 'kunde_id' => $alt['kunde_id'], 'projekt_id' => $alt['projekt_id']], $id, $uid, 'sr');
            }
            if ($table === 'deals' && $alt && in_array($row['stage'], PHASEN_AUFTRAG, true) && !in_array($alt['stage'], PHASEN_AUFTRAG, true)) {
                andere_anfragen_schliessen($pdo, $row, $id, $uid);
            }
            if ($table === 'deals' && $alt && $row['stage'] === 'Verloren' && $alt['stage'] !== 'Verloren') {
                gf_info_verloren($pdo, $row, $id, $uid);
            }
        } else {
            if ($table === 'kundenfirma') {
                $st = $pdo->prepare('SELECT COUNT(*) FROM kundenfirma WHERE kunde_id = ? AND firma_id = ? AND deleted_at IS NULL');
                $st->execute([$row['kunde_id'], $row['firma_id']]);
                if ((int)$st->fetchColumn() > 0) {
                    throw new InputError('Dieser Kontakt ist bei dieser Firma bereits Kunde.');
                }
                if (($row['kundennr'] ?? '') === '') {
                    $pre = '';
                    foreach (load_settings()['gesellschaften'] ?? [] as $g) {
                        if ((int)$g['id'] === (int)$row['firma_id']) {
                            $pre = preg_replace('/[^A-Z0-9]/', '', strtoupper((string)($g['praefix'] ?? '')));
                        }
                    }
                    $st = $pdo->prepare('SELECT COUNT(*) FROM kundenfirma WHERE firma_id = ?');
                    $st->execute([$row['firma_id']]);
                    $row['kundennr'] = 'K-' . ($pre !== '' ? $pre . '-' : '') . sprintf('%04d', (int)$st->fetchColumn() + 1);
                }
            }
            $cols = implode(', ', array_keys($row));
            $qs = implode(', ', array_fill(0, count($row), '?'));
            $pdo->prepare("INSERT INTO $table ($cols, created_by) VALUES ($qs, ?)")->execute([...array_values($row), $uid]);
            $id = (int)$pdo->lastInsertId();
            if ($table === 'aufgaben' && !empty($row['schritt']) && (int)($row['deal_id'] ?? 0) > 0 && empty($row['erledigt'])) {
                // ein offener Schritt je Anfrage: der neue ersetzt die anderen (außer Abteilungen und dem Vorgänger, den der Client gleich selbst erledigt)
                schritte_ersetzen($pdo, (int)$row['deal_id'], (string)$row['titel'], (string)$row['wer'], team_name($pdo, $uid) ?: user_name($pdo, $uid), [$id, (int)($in['_vorgaenger'] ?? 0)]);
                schritte_sync($pdo, (int)$row['deal_id']);
            }
            if ($table === 'deals' && in_array($row['stage'], PHASEN_OFFEN, true)) {
                // neue Anfrage: Schritte aus dem Pitch, sonst die nächste Aktion als erster Schritt (für den Projektleiter)
                $von = team_name($pdo, $uid);
                $liste = is_array($in['_schritte'] ?? null) ? array_slice($in['_schritte'], 0, 10) : [];
                $n = 0;
                $einer = false; // ein offener Schritt je Anfrage – weitere nur für Abteilungen
                foreach ($liste as $sx) {
                    $t = trim((string)($sx['t'] ?? ''));
                    $b = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($sx['bis'] ?? '')) ? $sx['bis'] : null;
                    $w = trim((string)($sx['wer'] ?? '')) ?: (string)$row['betreuer'];
                    if ($t !== '' && $b && !in_array($w, ABTEILUNGEN_NAMEN, true)) {
                        if ($einer) {
                            continue;
                        }
                        $einer = true;
                    }
                    if ($t !== '' && $b) {
                        schritt_anlegen($pdo, $row, $id, $t, trim((string)($sx['wer'] ?? '')) ?: (string)$row['betreuer'], $b, $von, $uid, trim(mb_substr((string)($sx['notiz'] ?? ''), 0, 2000)));
                        $n++;
                    }
                }
                if (!$n && $row['next_action'] !== '') {
                    schritt_anlegen($pdo, $row, $id, (string)$row['next_action'], (string)$row['betreuer'], $row['next_date'], $von, $uid);
                }
                schritte_sync($pdo, $id);
            }
        }
        if ($table === 'aufgaben' && !empty($row['schritt']) && (int)($row['deal_id'] ?? 0) > 0) {
            schritte_sync($pdo, (int)$row['deal_id']);
        }
        if ($table === 'kundenfirma') {
            // Zeitpunkt der Newsletter-Einwilligung dokumentieren
            $pdo->prepare("UPDATE kundenfirma SET newsletter_at = CASE WHEN newsletter = 1 THEN COALESCE(newsletter_at, CURRENT_TIMESTAMP) ELSE NULL END WHERE id = ?")
                ->execute([$id]);
        }
        if ($table === 'auftraege') {
            [$pos, $sperren] = build_positions($in['pos'] ?? [], $row);
            if ($sperren && $row['status'] !== 'Entwurf' && $row['status'] !== 'Abgelehnt') {
                throw new InputError('Angebot kann nicht ' . $row['status'] . ' werden – ' . $sperren[0]);
            }
            if ($row['status'] === 'Angenommen' && $row['gueltig_bis'] !== null && $row['gueltig_bis'] < date('Y-m-d')) {
                throw new InputError('Angebot ist abgelaufen – Annahme gesperrt. Bitte prüfen und die Gültigkeit neu setzen (QUO-03).');
            }
            $pdo->prepare('DELETE FROM auftrag_positionen WHERE auftrag_id = ?')->execute([$id]);
            $st = $pdo->prepare('INSERT INTO auftrag_positionen (auftrag_id, sort, text, menge, preis, typ, art, ref, params, sku, einheit, ek_m2, db_m2, gesperrt)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            foreach ($pos as $i => $p) {
                $st->execute([$id, $i, $p['text'], $p['menge'], $p['preis'], $p['typ'], $p['art'], $p['ref'], $p['params'], $p['sku'], $p['einheit'],
                    $p['ek_m2'], $p['db_m2'], $p['gesperrt']]);
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    audit($uid, 'save_' . $table, (string)$id);
    return $id;
}

function delete_record(string $table, int $id, int $uid): void
{
    if (!isset(schema()[$table]) && $table !== 'dateien') {
        throw new InputError('Unbekannte Tabelle.');
    }
    $schrittDeal = 0;
    if ($table === 'aufgaben') {
        privat_pruefen($id, $uid);
        $st = db()->prepare('SELECT a.deal_id, a.erledigt, a.schritt, d.stage, d.betreuer FROM aufgaben a LEFT JOIN deals d ON d.id = a.deal_id WHERE a.id = ?');
        $st->execute([$id]);
        $r = $st->fetch();
        if ($r && (int)$r['schritt'] === 1 && (int)$r['deal_id'] > 0) {
            $schrittDeal = (int)$r['deal_id'];
            if ((int)$r['erledigt'] === 0 && in_array($r['stage'], PHASEN_OFFEN, true)) {
                if (!ist_pl_oder_gf(db(), $uid, (string)$r['betreuer'])) {
                    throw new InputError('Schritte löschen kann nur der Projektleiter oder die Geschäftsführung.');
                }
                $st = db()->prepare('SELECT COUNT(*) FROM aufgaben WHERE deal_id = ? AND schritt = 1 AND erledigt = 0 AND deleted_at IS NULL AND id <> ?');
                $st->execute([$schrittDeal, $id]);
                if ((int)$st->fetchColumn() === 0) {
                    throw new InputError('Das ist der letzte offene Schritt – eine Anfrage braucht immer einen nächsten Schritt.');
                }
            }
        }
    }
    if ($table === 'kunden') {
        $st = db()->prepare('SELECT COUNT(*) FROM kundenfirma WHERE kunde_id = ? AND deleted_at IS NULL');
        $st->execute([$id]);
        if ((int)$st->fetchColumn() > 0) {
            throw new InputError('Dieser Kontakt ist noch bei einer Firma als Kunde eingetragen.');
        }
    }
    if ($table === 'kundenfirma') {
        $st = db()->prepare('SELECT kunde_id, firma_id FROM kundenfirma WHERE id = ?');
        $st->execute([$id]);
        $rel = $st->fetch();
        if ($rel) {
            foreach (['deals', 'auftraege', 'muster'] as $t) {
                $st = db()->prepare("SELECT COUNT(*) FROM $t WHERE kunde_id = ? AND firma_id = ? AND deleted_at IS NULL");
                $st->execute([$rel['kunde_id'], $rel['firma_id']]);
                if ((int)$st->fetchColumn() > 0) {
                    throw new InputError('Dieser Kunde hat bei dieser Firma noch Verkaufschancen, Angebote oder Musteranfragen. Bitte diese zuerst löschen.');
                }
            }
        }
    }
    db()->prepare("UPDATE $table SET deleted_at = CURRENT_TIMESTAMP, updated_by = ? WHERE id = ? AND deleted_at IS NULL")->execute([$uid, $id]);
    audit($uid, 'delete_' . $table, (string)$id);
    if ($schrittDeal) {
        schritte_sync(db(), $schrittDeal);
    }
}

/* ---------- Dateien / Fotos ---------- */
function upload_dir(): string
{
    $dir = data_dir() . '/uploads';
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    return $dir;
}

function store_upload(string $entity, int $entityId, array $file, int $uid, string $art = ''): array
{
    $art = in_array($art, DATEI_ARTEN, true) ? $art : '';
    if (!isset(schema()[$entity])) {
        throw new InputError('Unbekannte Zuordnung.');
    }
    $st = db()->prepare("SELECT COUNT(*) FROM $entity WHERE id = ? AND deleted_at IS NULL");
    $st->execute([$entityId]);
    if ((int)$st->fetchColumn() === 0) {
        throw new InputError('Datensatz nicht gefunden.');
    }
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
        throw new InputError('Hochladen fehlgeschlagen (Datei zu groß?).');
    }
    if ($file['size'] > MAX_UPLOAD_BYTES) {
        throw new InputError('Datei ist größer als 15 MB.');
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']) ?: '';
    if (!isset(ALLOWED_MIME[$mime])) {
        throw new InputError('Nur Fotos (JPG, PNG, WebP, GIF, HEIC) und PDF sind erlaubt.');
    }
    $stored = bin2hex(random_bytes(16)) . '.' . ALLOWED_MIME[$mime];
    if (!move_uploaded_file($file['tmp_name'], upload_dir() . '/' . $stored)) {
        throw new InputError('Datei konnte nicht gespeichert werden.');
    }
    @chmod(upload_dir() . '/' . $stored, 0600);
    $name = mb_substr(preg_replace('/[^\p{L}\p{N} ._()-]/u', '_', basename((string)$file['name'])) ?: 'datei', 0, 150);
    if ($art === '') {
        $art = str_starts_with($mime, 'image/') && !str_contains($mime, 'dwg') ? 'Bild' : (str_contains($mime, 'dwg') ? 'Plan' : 'Unterlage');
    }
    db()->prepare('INSERT INTO dateien (entity, entity_id, name, mime, size, stored, created_by, art) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$entity, $entityId, $name, $mime, (int)$file['size'], $stored, $uid, $art]);
    $id = (int)db()->lastInsertId();
    audit($uid, 'upload', "$entity:$entityId:$id");
    if ($entity === 'projekte' && $art === 'Bild') {
        // Referenzfoto: ausgeliefertes Bauvorhaben gilt damit als fotografiert (Fahne ✅)
        db()->prepare("UPDATE projekte SET foto_status = 'fotografiert', foto_am = COALESCE(foto_am, date('now')) WHERE id = ? AND foto_status = ''
            AND EXISTS (SELECT 1 FROM deals d WHERE d.projekt_id = projekte.id AND d.deleted_at IS NULL AND d.stage IN ('In Auslieferung', 'Schlussrechnung offen', 'Abgeschlossen'))")
            ->execute([$entityId]);
    }
    return ['id' => $id, 'entity' => $entity, 'entity_id' => $entityId, 'name' => $name, 'mime' => $mime, 'size' => (int)$file['size'], 'art' => $art,
        'am' => gmdate('Y-m-d H:i:s'), 'von' => user_name(db(), $uid)];
}

function send_file(int $id): never
{
    $st = db()->prepare('SELECT * FROM dateien WHERE id = ? AND deleted_at IS NULL');
    $st->execute([$id]);
    $f = $st->fetch();
    $path = $f ? upload_dir() . '/' . basename($f['stored']) : '';
    if (!$f || !is_file($path)) {
        http_response_code(404);
        exit('Nicht gefunden');
    }
    header_remove('Content-Security-Policy');
    header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox");
    header('Content-Type: ' . $f['mime']);
    header('Content-Length: ' . filesize($path));
    $dl = isset($_GET['dl']) ? 'attachment' : 'inline';
    header('Content-Disposition: ' . $dl . "; filename*=UTF-8''" . rawurlencode($f['name']));
    header('Cache-Control: private, max-age=3600');
    readfile($path);
    exit;
}

/* ---------- Geschaeftsregeln: Sperre oder nur Warnung (GF stellt ein) ---------- */
const REGEL_DEFAULTS = ['mindest_db' => 'sperre', 'min_25' => 'warnung', 'ueber_500' => 'warnung', 'next_action' => 'sperre', 'verlust_grund' => 'sperre'];

/** Felder aus der Anfrage (40-Sek-Pitch): ausgefüllt = mit Schloss gesperrt; Änderungen nur bewusst über das Schloss, werden protokolliert. */
const GESPERRT = [
    'deals' => ['kunde_id' => 'Kunde', 'titel' => 'Titel', 'projekt_id' => 'Bauvorhaben', 'produkt' => 'Produkt', 'm2' => 'Fläche', 'wert' => 'Wert',
        'quelle' => 'Quelle', 'quelle_detail' => 'Quelle (Detail)', 'kanal' => 'Kanal', 'empfehler_id' => 'Empfehler', 'empfehler_name' => 'Empfehler'],
    'projekte' => ['name' => 'Projektname', 'adresse' => 'Projektadresse', 'plz' => 'PLZ', 'ort' => 'Ort', 'bauherr' => 'Bauherr', 'architekt' => 'Architekt',
        'anwendung' => 'Anwendung', 'flaeche' => 'Fläche', 'produkt' => 'Produkt', 'profil' => 'Profil', 'masse' => 'Maße', 'entscheidung' => 'Entscheidung',
        'lieferwunsch' => 'Lieferwunsch', 'notiz' => 'Notiz'],
];

/**
 * Nächste Aktion einer Chance: einmal gesetzt, bleiben Aktion und Datum gesperrt. Weiter geht es nur über
 * „erledigt“ oder „nicht erledigt“ (mit Grund) – beides verlangt die nächste Aktion mit Datum und landet im Verlauf.
 */
function naechste_aktion(PDO $pdo, array $alt, array &$row, array $in, int $id, int $uid): void
{
    $gesetzt = ($alt['next_action'] ?? '') !== '' || ($alt['next_date'] ?? null) !== null;
    $ak = is_array($in['_aktion'] ?? null) ? $in['_aktion'] : null;
    $offen = in_array($row['stage'], PHASEN_OFFEN, true);
    if (!$ak) {
        if ($gesetzt) {
            $row['next_action'] = $alt['next_action'];
            $row['next_date'] = $alt['next_date'];
        }
        return;
    }
    $status = ($ak['status'] ?? '') === 'nicht' ? 'nicht erledigt' : 'erledigt';
    $grund = trim(mb_substr((string)($ak['grund'] ?? ''), 0, 500));
    if ($status === 'nicht erledigt' && $grund === '') {
        throw new InputError('Bitte angeben, warum die Aktion nicht erledigt wurde.');
    }
    if ($offen && ($row['next_action'] === '' || $row['next_date'] === null)) {
        throw new InputError('Bitte die nächste Aktion mit Datum festlegen.');
    }
    $art = in_array($ak['art'] ?? '', ['Anruf', 'Notiz', 'E-Mail', 'Termin'], true) ? $ak['art'] : 'Aktion';
    $erg = trim(mb_substr((string)($ak['ergebnis'] ?? ''), 0, 100)) ?: ($status === 'erledigt' ? 'Erledigt' : 'Nicht erledigt');
    $txt = [];
    if ($gesetzt) {
        $txt[] = 'Aktion „' . ($alt['next_action'] ?: '–') . '“' . ($alt['next_date'] ? ' (fällig ' . date('d.m.', strtotime($alt['next_date'])) . ')' : '') . ': ' . $status
            . ($grund !== '' ? ' – ' . $grund : '');
    }
    $notiz = trim((string)($ak['notiz'] ?? ''));
    if ($notiz !== '') {
        $txt[] = $notiz;
    }
    if ($offen) {
        $txt[] = 'Nächste Aktion: ' . $row['next_action'] . ' am ' . date('d.m.Y', strtotime($row['next_date']));
    }
    $pdo->prepare('INSERT INTO verlauf (firma_id, deal_id, kunde_id, art, ergebnis, notiz, wer, datum, aktion, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, date(\'now\',\'localtime\'), ?, ?)')
        ->execute([$row['firma_id'], $id, $row['kunde_id'], $art, $erg, mb_substr(implode("\n", $txt), 0, 3000), user_name($pdo, $uid), $gesetzt ? $status : '', $uid]);
}

/** Änderungen an bereits ausgefüllten Feldern protokollieren (Schloss geöffnet) */
function aenderungen_protokollieren(PDO $pdo, string $table, int $id, array $old, array $row, int $uid): void
{
    $leer = fn($v) => $v === null || $v === '' || (is_numeric($v) && (float)$v == 0.0);
    $name = null;
    foreach (GESPERRT[$table] ?? [] as $col => $label) {
        if (!array_key_exists($col, $row) || $leer($old[$col] ?? null)) {
            continue;
        }
        $a = $old[$col];
        $b = $row[$col];
        if (is_numeric($a) && is_numeric($b) ? abs((float)$a - (float)$b) < 0.00001 : (string)$a === (string)$b) {
            continue;
        }
        $name ??= user_name($pdo, $uid);
        $pdo->prepare('INSERT INTO aenderungen (tabelle, datensatz, feld, alt, neu, user_id, name) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$table, $id, $label, mb_substr((string)$a, 0, 500), mb_substr((string)($b ?? ''), 0, 500), $uid, $name]);
    }
}

/** true = harte Sperre, false = nur Warnung */
function regel_sperrt(string $key): bool
{
    static $r = null;
    if ($r === null) {
        $s = load_settings();
        $r = REGEL_DEFAULTS;
        foreach ((array)($s['regeln'] ?? []) as $k => $v) {
            if (isset($r[$k]) && in_array($v, ['sperre', 'warnung'], true)) {
                $r[$k] = $v;
            }
        }
    }
    return ($r[$key] ?? 'sperre') === 'sperre';
}

/* ---------- Einstellungen (Gesellschaften, Marken, Rollen) ---------- */
function load_settings(): ?array
{
    $st = db()->prepare("SELECT json FROM settings WHERE key = 'main'");
    $st->execute();
    $j = $st->fetchColumn();
    return $j ? json_decode((string)$j, true) : null;
}

function save_settings(string $raw, int $uid): void
{
    if (strlen($raw) > 200000) {
        throw new InputError('Einstellungen zu groß.');
    }
    $in = json_decode($raw, true);
    foreach (['gesellschaften', 'marken', 'hersteller', 'rollen', 'team'] as $k) {
        if (!isset($in[$k]) || !is_array($in[$k])) {
            throw new InputError('Ungültige Einstellungen.');
        }
    }
    db()->prepare("INSERT INTO settings (key, json, updated_at, updated_by) VALUES ('main', ?, CURRENT_TIMESTAMP, ?)
        ON CONFLICT(key) DO UPDATE SET json = excluded.json, updated_at = excluded.updated_at, updated_by = excluded.updated_by")
        ->execute([json_encode($in, JSON_UNESCAPED_UNICODE), $uid]);
    audit($uid, 'settings_saved');
}


/* ===================== Teamchat ===================== */
/** Prüft den Kanal: Direktnachricht nur für die beiden Beteiligten, Projekt-Chat für alle im Team */
function chat_kanal_ok(string $k, int $uid): bool
{
    if (preg_match('/^dm:(\d+)-(\d+)$/', $k, $m)) {
        return (int)$m[1] < (int)$m[2] && in_array($uid, [(int)$m[1], (int)$m[2]], true);
    }
    if (preg_match('/^p:(\d+)$/', $k, $m)) {
        // Projekt-Chat: das ganze Team darf mitlesen (Projektmappe); benachrichtigt werden nur Beteiligte
        $st = db()->prepare('SELECT COUNT(*) FROM projekte WHERE id = ? AND deleted_at IS NULL');
        $st->execute([(int)$m[1]]);
        return (int)$st->fetchColumn() > 0;
    }
    if (preg_match('/^g:\d+$/', $k)) {
        return chat_ist_mitglied($k, $uid);
    }
    return false;
}

function chat_ist_mitglied(string $k, int $uid): bool
{
    $st = db()->prepare('SELECT COUNT(*) FROM chat_mitglieder WHERE kanal = ? AND user_id = ?');
    $st->execute([$k, $uid]);
    return (int)$st->fetchColumn() > 0;
}

/** Legt einen Projekt- oder Gruppenchat an (bzw. ergänzt Beteiligte) – liefert den Kanal */
function chat_neu(array $in, int $uid): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', (array)($in['mitglieder'] ?? [])))));
    if (($in['typ'] ?? '') === 'p') {
        $pid = (int)($in['projekt_id'] ?? 0);
        $k = "p:$pid";
        if (!chat_kanal_ok($k, $uid)) {
            throw new InputError('Bauvorhaben nicht gefunden.');
        }
        db()->prepare('INSERT OR IGNORE INTO chat_gruppen (kanal, projekt_id, created_by) VALUES (?, ?, ?)')->execute([$k, $pid, $uid]);
    } else {
        $name = trim(mb_substr((string)($in['name'] ?? ''), 0, 80));
        if ($name === '') {
            throw new InputError('Bitte einen Namen für den Gruppenchat eingeben.');
        }
        $nr = (int)db()->query("SELECT COALESCE(MAX(CAST(substr(kanal, 3) AS INTEGER)), 0) + 1 FROM chat_gruppen WHERE kanal LIKE 'g:%'")->fetchColumn();
        $k = "g:$nr";
        db()->prepare('INSERT INTO chat_gruppen (kanal, name, created_by) VALUES (?, ?, ?)')->execute([$k, $name, $uid]);
    }
    $add = db()->prepare('INSERT OR IGNORE INTO chat_mitglieder (kanal, user_id) SELECT ?, id FROM users WHERE id = ? AND active = 1');
    foreach ([$uid, ...$ids] as $id) {
        $add->execute([$k, $id]);
    }
    return ['k' => $k];
}

/** Beteiligte festlegen (wer im Chat ist, darf Beteiligte ändern; Projekt-Chat: jeder im Team) */
function chat_mitglieder_setzen(array $in, int $uid): array
{
    $k = (string)($in['k'] ?? '');
    if (!preg_match('/^(p|g):\d+$/', $k) || !chat_kanal_ok($k, $uid)) {
        throw new InputError('Kein Zugriff auf diesen Chat.');
    }
    if (str_starts_with($k, 'p:')) {
        db()->prepare('INSERT OR IGNORE INTO chat_gruppen (kanal, projekt_id, created_by) VALUES (?, ?, ?)')->execute([$k, (int)substr($k, 2), $uid]);
    }
    $ids = array_values(array_unique(array_filter(array_map('intval', (array)($in['mitglieder'] ?? [])))));
    if (!empty($in['nur_ich'])) {
        db()->prepare('INSERT OR IGNORE INTO chat_mitglieder (kanal, user_id) VALUES (?, ?)')->execute([$k, $uid]);
        return chat_info($k, $uid);
    }
    if (!$ids) {
        throw new InputError('Mindestens eine Person muss beteiligt sein.');
    }
    db()->prepare('DELETE FROM chat_mitglieder WHERE kanal = ?')->execute([$k]);
    $add = db()->prepare('INSERT OR IGNORE INTO chat_mitglieder (kanal, user_id) SELECT ?, id FROM users WHERE id = ? AND active = 1');
    foreach ($ids as $id) {
        $add->execute([$k, $id]);
    }
    return chat_info($k, $uid);
}

function chat_info(string $k, int $uid): array
{
    if (!chat_kanal_ok($k, $uid)) {
        throw new InputError('Kein Zugriff auf diesen Chat.');
    }
    $st = db()->prepare('SELECT name, projekt_id FROM chat_gruppen WHERE kanal = ?');
    $st->execute([$k]);
    $g = $st->fetch() ?: [];
    $m = db()->prepare('SELECT user_id FROM chat_mitglieder WHERE kanal = ? ORDER BY user_id');
    $m->execute([$k]);
    $ids = array_map('intval', $m->fetchAll(PDO::FETCH_COLUMN));
    return ['k' => $k, 'name' => $g['name'] ?? '', 'mitglieder' => $ids, 'dabei' => in_array($uid, $ids, true)];
}

function chat_users(): array
{
    return array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['name']],
        db()->query('SELECT id, name FROM users WHERE active = 1 ORDER BY name')->fetchAll());
}

/** Nachrichten eines Kanals (ab since), markiert sie als gelesen */
function chat_lesen(string $k, int $uid, int $since, bool $ganz = false): array
{
    if (!chat_kanal_ok($k, $uid)) {
        throw new InputError('Kein Zugriff auf diesen Chat.');
    }
    $st = db()->prepare('SELECT c.*, u.name AS von, f.name AS datei_name, f.mime AS datei_mime FROM chat c LEFT JOIN users u ON u.id = c.user_id
        LEFT JOIN dateien f ON f.id = c.datei_id AND f.deleted_at IS NULL WHERE c.kanal = ? AND c.id > ? ORDER BY c.id DESC LIMIT ' . ($ganz ? 20000 : 300));
    $st->execute([$k, $since]);
    $rows = array_reverse($st->fetchAll());
    if ($rows) {
        db()->prepare('INSERT INTO chat_gelesen (user_id, kanal, last_id) VALUES (?, ?, ?) ON CONFLICT(user_id, kanal) DO UPDATE SET last_id = MAX(last_id, excluded.last_id)')
            ->execute([$uid, $k, (int)end($rows)['id']]);
    }
    return array_map(fn($r) => ['id' => (int)$r['id'], 'uid' => (int)$r['user_id'], 'von' => $r['von'] ?? '?', 'text' => $r['text'], 'am' => $r['created_at'],
        'link_ent' => $r['link_ent'], 'link_id' => (int)($r['link_id'] ?? 0), 'datei' => $r['datei_id'] && $r['datei_name'] !== null
            ? ['id' => (int)$r['datei_id'], 'name' => $r['datei_name'], 'mime' => $r['datei_mime']] : null], $rows);
}

function chat_senden(array $in, int $uid): array
{
    $k = (string)($in['k'] ?? '');
    if (!chat_kanal_ok($k, $uid)) {
        throw new InputError('Kein Zugriff auf diesen Chat.');
    }
    $text = trim(mb_substr((string)($in['text'] ?? ''), 0, 4000));
    $ent = in_array($in['link_ent'] ?? '', ['projekte', 'kunden', 'auftraege', 'deals'], true) ? $in['link_ent'] : null;
    $lid = $ent ? (int)($in['link_id'] ?? 0) : null;
    $did = (int)($in['datei_id'] ?? 0) ?: null;
    if ($text === '' && !$ent && !$did) {
        throw new InputError('Leere Nachricht.');
    }
    db()->prepare('INSERT INTO chat (kanal, user_id, text, link_ent, link_id, datei_id) VALUES (?, ?, ?, ?, ?, ?)')->execute([$k, $uid, $text, $ent, $lid, $did]);
    $id = (int)db()->lastInsertId();
    if (str_starts_with($k, 'p:')) {
        // wer im Projekt-Chat schreibt, ist ab jetzt beteiligt
        db()->prepare('INSERT OR IGNORE INTO chat_gruppen (kanal, projekt_id, created_by) VALUES (?, ?, ?)')->execute([$k, (int)substr($k, 2), $uid]);
        db()->prepare('INSERT OR IGNORE INTO chat_mitglieder (kanal, user_id) VALUES (?, ?)')->execute([$k, $uid]);
    }
    db()->prepare('INSERT INTO chat_gelesen (user_id, kanal, last_id) VALUES (?, ?, ?) ON CONFLICT(user_id, kanal) DO UPDATE SET last_id = MAX(last_id, excluded.last_id)')
        ->execute([$uid, $k, $id]);
    return ['id' => $id];
}

/** Übersicht: je Kanal letzte Nachricht und Zahl ungelesener Nachrichten anderer */
function chat_status(int $uid): array
{
    $out = [];
    // Projekt- und Gruppenchats, an denen ich beteiligt bin – auch ohne Nachricht
    $g = db()->prepare('SELECT g.kanal, g.name FROM chat_mitglieder m JOIN chat_gruppen g ON g.kanal = m.kanal WHERE m.user_id = ?');
    $g->execute([$uid]);
    foreach ($g->fetchAll() as $r) {
        $out[$r['kanal']] = ['neu' => 0, 'last_id' => 0, 'text' => '', 'von' => '', 'am' => '', 'name' => $r['name'], 'dabei' => true];
    }
    $st = db()->prepare("SELECT c.kanal, MAX(c.id) AS last_id, SUM(CASE WHEN c.user_id <> :u AND c.id > COALESCE(g.last_id, 0) THEN 1 ELSE 0 END) AS neu
        FROM chat c LEFT JOIN chat_gelesen g ON g.kanal = c.kanal AND g.user_id = :u
        WHERE c.kanal IN (SELECT kanal FROM chat_mitglieder WHERE user_id = :u) OR c.kanal LIKE 'dm:' || :u || '-%' OR c.kanal LIKE 'dm:%-' || :u GROUP BY c.kanal");
    $st->execute([':u' => $uid]);
    $last = db()->prepare('SELECT c.text, c.created_at, c.link_ent, c.datei_id, u.name FROM chat c LEFT JOIN users u ON u.id = c.user_id WHERE c.id = ?');
    foreach ($st->fetchAll() as $r) {
        if (!chat_kanal_ok($r['kanal'], $uid)) {
            continue;
        }
        $last->execute([(int)$r['last_id']]);
        $l = $last->fetch() ?: [];
        $out[$r['kanal']] = ['neu' => (int)$r['neu'], 'last_id' => (int)$r['last_id'],
            'text' => mb_substr((string)($l['text'] ?? '') !== '' ? (string)$l['text'] : (!empty($l['datei_id']) ? '📎 Datei' : '🔗 Verlinkung'), 0, 120),
            'von' => $l['name'] ?? '', 'am' => $l['created_at'] ?? '', 'name' => $out[$r['kanal']]['name'] ?? '', 'dabei' => true];
    }
    return $out;
}

/* ===================== Karte: Adresse → Koordinaten (OpenStreetMap Nominatim) ===================== */
/** Ermittelt die Koordinaten eines Bauvorhabens. Höchstens 1 Anfrage pro Sekunde (Nutzungsregeln Nominatim). */
function geocode_projekt(int $id): array
{
    $st = db()->prepare('SELECT * FROM projekte WHERE id = ? AND deleted_at IS NULL');
    $st->execute([$id]);
    $p = $st->fetch();
    if (!$p) {
        throw new InputError('Bauvorhaben nicht gefunden.');
    }
    if ($p['lat'] !== null) {
        return ['lat' => (float)$p['lat'], 'lng' => (float)$p['lng'], 'geo' => 'ok'];
    }
    $land = strtoupper((string)($p['land'] ?: 'AT'));
    $versuche = array_values(array_unique(array_filter([
        trim(implode(', ', array_filter([$p['adresse'], trim($p['plz'] . ' ' . $p['ort'])]))),
        trim($p['plz'] . ' ' . $p['ort']),
    ])));
    if (!$versuche) {
        db()->prepare("UPDATE projekte SET geo_status = 'nf' WHERE id = ?")->execute([$id]);
        return ['geo' => 'nf'];
    }
    $sperre = data_dir() . '/geocode.lock';
    $fh = fopen($sperre, 'c');
    flock($fh, LOCK_EX);
    $res = null;
    foreach ($versuche as $q) {
        $wait = 1.1 - (microtime(true) - (float)@file_get_contents($sperre . '.t'));
        if ($wait > 0) {
            usleep((int)($wait * 1e6));
        }
        $url = 'https://nominatim.openstreetmap.org/search?format=json&limit=1&countrycodes=' . rawurlencode(strtolower($land)) . '&q=' . rawurlencode($q);
        $ctx = stream_context_create(['http' => ['timeout' => 8, 'header' => "User-Agent: BRM-ERP/1.0 (ENNOBLED interne Projektkarte)\r\nAccept-Language: de\r\n"]]);
        $json = @file_get_contents($url, false, $ctx);
        file_put_contents($sperre . '.t', (string)microtime(true));
        $arr = $json ? json_decode($json, true) : null;
        if ($json === false) {
            break; // keine Verbindung – später erneut versuchen
        }
        if (is_array($arr) && isset($arr[0]['lat'])) {
            $res = [(float)$arr[0]['lat'], (float)$arr[0]['lon']];
            break;
        }
    }
    flock($fh, LOCK_UN);
    fclose($fh);
    if ($res) {
        db()->prepare("UPDATE projekte SET lat = ?, lng = ?, geo_status = 'ok' WHERE id = ?")->execute([$res[0], $res[1], $id]);
        return ['lat' => $res[0], 'lng' => $res[1], 'geo' => 'ok'];
    }
    if ($json !== false) {
        db()->prepare("UPDATE projekte SET geo_status = 'nf' WHERE id = ?")->execute([$id]);
        return ['geo' => 'nf'];
    }
    return ['geo' => 'offline'];
}


/** „Mein To-do“ darf nur bearbeiten/löschen, wer es angelegt hat */
function privat_pruefen(int $id, int $uid): void
{
    $st = db()->prepare('SELECT kat, created_by FROM aufgaben WHERE id = ?');
    $st->execute([$id]);
    $r = $st->fetch();
    if ($r && $r['kat'] === 'privat' && (int)$r['created_by'] !== $uid) {
        throw new InputError('Dieses To-do ist privat.');
    }
}

/* ===================== Testdaten löschen (nur Testseite, nur Admin) ===================== */
/** Tabellen mit Eingaben aus dem Testbetrieb – Stammdaten (Benutzer, Team, Produkte, Preise, Einstellungen) bleiben */
const TESTDATEN_TABELLEN = ['ansprechpartner', 'pinfos', 'eingang', 'aenderungen', 'verlauf', 'aufgaben', 'muster',
    'auftrag_positionen', 'auftraege', 'kundenlink_log', 'kundenlinks', 'kalk_versionen', 'kalkulationen', 'deals', 'projekte', 'kundenfirma', 'kunden', 'dateien'];
// Teamchat (Direktnachrichten, Gruppen) und Onlineshop-Bestellungen bleiben – nur Projekt-Chats und Verweise auf gelöschte Daten gehen weg

/** Nur auf der Testseite (/erp-test) bzw. lokal erlaubt – nie im Echtbetrieb (/erp) */
function ist_testseite(): bool
{
    return basename(dirname(__DIR__)) !== 'erp';
}

function testdaten_info(): array
{
    $pdo = db();
    $da = array_column($pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(), 'name');
    $n = [];
    foreach (TESTDATEN_TABELLEN as $t) {
        if (in_array($t, $da, true)) {
            $n[$t] = (int)$pdo->query("SELECT COUNT(*) FROM $t")->fetchColumn();
        }
    }
    if (in_array('chat', $da, true)) {
        $n['projektchat'] = (int)$pdo->query("SELECT COUNT(*) FROM chat WHERE kanal LIKE 'p:%'")->fetchColumn();
    }
    return ['erlaubt' => ist_testseite(), 'anzahl' => $n];
}

function testdaten_loeschen(string $bestaetigung, int $uid): array
{
    if (!ist_testseite()) {
        throw new InputError('Im Echtbetrieb gesperrt.');
    }
    if ($bestaetigung !== 'LÖSCHEN') {
        throw new InputError('Zum Bestätigen bitte LÖSCHEN eintippen.');
    }
    $pdo = db();
    // 1) Sicherung direkt vor dem Löschen
    $dir = data_dir() . '/backups';
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    $sicherung = $dir . '/vor-testdaten-loeschen-' . date('Y-m-d-His') . '.sqlite';
    $pdo->exec('VACUUM INTO ' . $pdo->quote($sicherung));
    if (!is_file($sicherung)) {
        throw new InputError('Sicherung fehlgeschlagen – es wurde nichts gelöscht.');
    }
    // 2) hochgeladene Dateien merken (werden nach dem Löschen entfernt)
    $dateien = [];
    $da = array_column($pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(), 'name');
    if (in_array('dateien', $da, true)) {
        $dateien = array_column($pdo->query('SELECT stored FROM dateien')->fetchAll(), 'stored');
    }
    // 3) löschen
    $vorher = testdaten_info()['anzahl'];
    $pdo->beginTransaction();
    foreach (TESTDATEN_TABELLEN as $t) {
        if (in_array($t, $da, true)) {
            $pdo->exec("DELETE FROM $t");
        }
    }
    if (in_array('sqlite_sequence', $da, true)) {
        $in = implode(',', array_map(fn($t) => $pdo->quote($t), TESTDATEN_TABELLEN));
        $pdo->exec("DELETE FROM sqlite_sequence WHERE name IN ($in)"); // Nummern starten wieder bei 1
    }
    foreach (['chat', 'chat_gelesen', 'chat_mitglieder', 'chat_gruppen'] as $t) { // Projekt-Chats hängen an gelöschten Bauvorhaben
        if (in_array($t, $da, true)) {
            $pdo->exec("DELETE FROM $t WHERE kanal LIKE 'p:%'");
        }
    }
    if (in_array('chat', $da, true)) { // verlinkte Kontakte/Projekte/Angebote und Anhänge gibt es nicht mehr
        $pdo->exec('UPDATE chat SET link_ent = NULL, link_id = NULL, datei_id = NULL WHERE link_ent IS NOT NULL OR datei_id IS NOT NULL');
    }
    if (in_array('shop_bestellungen', $da, true)) { // Bestellungen bleiben, Verknüpfung zu Kontakt/Aufgabe wird gelöst
        $pdo->exec('UPDATE shop_bestellungen SET kunde_id = NULL, aufgabe_id = NULL');
    }
    $pdo->commit();
    $weg = 0;
    foreach ($dateien as $f) {
        $p = upload_dir() . '/' . basename((string)$f);
        if ($f && is_file($p) && @unlink($p)) {
            $weg++;
        }
    }
    audit($uid, 'testdaten_geloescht', json_encode($vorher) . ' Sicherung: ' . basename($sicherung));
    return ['ok' => true, 'geloescht' => $vorher, 'dateien' => $weg, 'sicherung' => basename($sicherung)];
}
