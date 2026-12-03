-- Datenbankschema des ERP-Systems.
-- Geldbeträge werden in Cent (Ganzzahl) gespeichert, um Rundungsfehler zu vermeiden.

CREATE TABLE IF NOT EXISTS kunde (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    name        TEXT    NOT NULL,
    strasse     TEXT    NOT NULL DEFAULT '',
    plz         TEXT    NOT NULL DEFAULT '',
    ort         TEXT    NOT NULL DEFAULT '',
    email       TEXT    NOT NULL DEFAULT '',
    telefon     TEXT    NOT NULL DEFAULT '',
    erstellt_am TEXT    NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE IF NOT EXISTS artikel (
    id           INTEGER PRIMARY KEY AUTOINCREMENT,
    artikelnr    TEXT    NOT NULL UNIQUE,
    bezeichnung  TEXT    NOT NULL,
    einheit      TEXT    NOT NULL DEFAULT 'Stk',
    preis_cent   INTEGER NOT NULL CHECK (preis_cent >= 0),
    mwst_satz    INTEGER NOT NULL DEFAULT 19 CHECK (mwst_satz IN (0, 7, 19)),
    lagerartikel INTEGER NOT NULL DEFAULT 1 CHECK (lagerartikel IN (0, 1)),
    bestand      INTEGER NOT NULL DEFAULT 0,
    erstellt_am  TEXT    NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE IF NOT EXISTS rechnung (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    nummer      TEXT    NOT NULL UNIQUE,
    kunde_id    INTEGER NOT NULL REFERENCES kunde(id) ON DELETE RESTRICT,
    datum       TEXT    NOT NULL,
    status      TEXT    NOT NULL DEFAULT 'offen' CHECK (status IN ('offen', 'bezahlt')),
    erstellt_am TEXT    NOT NULL DEFAULT (datetime('now'))
);

-- Eine Position speichert Bezeichnung, Preis und MwSt. zum Zeitpunkt der Rechnung,
-- damit spätere Preisänderungen am Artikel alte Rechnungen nicht verändern.
CREATE TABLE IF NOT EXISTS rechnungsposition (
    id               INTEGER PRIMARY KEY AUTOINCREMENT,
    rechnung_id      INTEGER NOT NULL REFERENCES rechnung(id) ON DELETE CASCADE,
    artikel_id       INTEGER REFERENCES artikel(id) ON DELETE SET NULL,
    bezeichnung      TEXT    NOT NULL,
    einheit          TEXT    NOT NULL,
    menge            INTEGER NOT NULL CHECK (menge > 0),
    einzelpreis_cent INTEGER NOT NULL,
    mwst_satz        INTEGER NOT NULL
);

CREATE TABLE IF NOT EXISTS benutzer (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    benutzername  TEXT    NOT NULL UNIQUE,
    passwort_hash TEXT    NOT NULL,
    erstellt_am   TEXT    NOT NULL DEFAULT (datetime('now'))
);
