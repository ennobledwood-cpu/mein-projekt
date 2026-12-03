# mein-projekt

Ein einfaches ERP-System als Web-App: **Kunden**, **Artikel** (mit Lagerbestand) und **Rechnungen**.

Gebaut mit Python, [Flask](https://flask.palletsprojects.com/) und SQLite. Es wird kein Datenbankserver
gebraucht, alle Daten liegen in einer Datei (`instance/erp.sqlite`).

## Funktionen

- **Anmeldung** mit Benutzername und Passwort; alle Seiten sind geschützt
- **Übersicht**: Anzahl Kunden/Artikel/Rechnungen, Summe und Liste der offenen Rechnungen
- **Kunden**: anlegen, bearbeiten, suchen, löschen (Kunden mit Rechnungen sind vor dem Löschen geschützt)
- **Artikel**: Artikelnummer, Bezeichnung, Einheit, Nettopreis, MwSt.-Satz (19 %, 7 % oder 0 %),
  Lagerbestand. Dienstleistungen (z. B. Beratung) werden als „kein Lagerartikel“ angelegt.
- **Rechnungen**:
  - fortlaufende Nummern pro Jahr (`RE-2026-0001`, `RE-2026-0002`, …)
  - Positionen aus Artikeln hinzufügen und entfernen; der Lagerbestand wird automatisch angepasst
  - Netto, MwSt. getrennt nach Steuersatz und Gesamtbetrag
  - Status „offen“ / „bezahlt“; bezahlte Rechnungen sind gesperrt
  - Druckansicht, im Browser auch als PDF speicherbar

Preis, Bezeichnung und MwSt. werden beim Hinzufügen in die Rechnung übernommen. Spätere
Preisänderungen am Artikel verändern alte Rechnungen also nicht.

## Starten

Voraussetzung: Python 3.10 oder neuer.

```bash
# 1. Virtuelle Umgebung anlegen und Abhängigkeiten installieren
python3 -m venv .venv
source .venv/bin/activate          # Windows: .venv\Scripts\activate
pip install -r requirements.txt

# 2. Benutzer für die Anmeldung anlegen (fragt nach dem Passwort, mind. 8 Zeichen)
flask --app erp benutzer-anlegen DEINNAME

# 3. Optional: Beispieldaten einfügen
flask --app erp demo-daten

# 4. App starten
flask --app erp run --debug
```

Dann im Browser <http://127.0.0.1:5000> öffnen und anmelden.

Passwort vergessen? `flask --app erp passwort-aendern DEINNAME`

## Live-Vorschau (Render)

Die Datei `render.yaml` richtet auf [Render](https://render.com) eine Vorschau-Website ein. Jede
Änderung im Zweig `main` wird dort automatisch veröffentlicht. Die Vorschau läuft mit Beispieldaten
und dem Zugang **demo / demo1234**; alle Änderungen werden beim nächsten Update zurückgesetzt.
**Keine echten Daten in die Vorschau eingeben.**

Einrichten: bei Render anmelden → **New** → **Blueprint** → dieses Repository auswählen → **Apply**.

## Im Internet veröffentlichen (echter Betrieb)

Schritt-für-Schritt-Anleitung für PythonAnywhere: [VEROEFFENTLICHEN.md](VEROEFFENTLICHEN.md)

## Tests

```bash
pip install -r requirements-dev.txt
python -m pytest
```

## Projektstruktur

```
erp/
  __init__.py      App-Start und Übersichtsseite
  db.py            Datenbankverbindung, Befehle init-db und demo-daten
  anmeldung.py     Anmeldung, Benutzer-Befehle, Schutz gegen gefälschte Formulare (CSRF)
  schema.sql       Tabellen
  hilfen.py        Geldbeträge (in Cent) und Rechnungssummen
  kunden.py        Kundenverwaltung
  artikel.py       Artikelverwaltung
  rechnungen.py    Rechnungen und Positionen
  templates/       HTML-Seiten
  static/style.css Design
tests/
  test_erp.py      automatische Tests
```

## Hinweise

- Das ist ein Grundgerüst für den Einstieg. Alle Benutzer haben die gleichen Rechte; es gibt
  noch keine Rollen (z. B. „nur lesen“).
- Für Rechnungen an echte Kunden fehlen noch die eigenen Firmendaten (Name, Adresse, Steuernummer
  bzw. USt-IdNr., Bankverbindung) und das Leistungsdatum. Das ist ein naheliegender nächster Schritt.
- Der geheime Schlüssel für die Anmelde-Cookies wird beim ersten Start automatisch in
  `instance/secret_key` erzeugt (alternativ über die Umgebungsvariable `ERP_SECRET_KEY`).
- Läuft die App über HTTPS, die Umgebungsvariable `ERP_HTTPS=1` setzen.
