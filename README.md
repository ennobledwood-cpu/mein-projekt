# mein-projekt

Ein einfaches ERP-System als Web-App: **Kunden**, **Artikel** (mit Lagerbestand) und **Rechnungen**.

Gebaut mit Python, [Flask](https://flask.palletsprojects.com/) und SQLite. Es wird kein Datenbankserver
gebraucht, alle Daten liegen in einer Datei (`instance/erp.sqlite`).

## Funktionen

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

# 2. Optional: Beispieldaten einfügen
flask --app erp demo-daten

# 3. App starten
flask --app erp run --debug
```

Dann im Browser <http://127.0.0.1:5000> öffnen.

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

- Das ist ein Grundgerüst für den Einstieg. Es gibt noch **keine Benutzeranmeldung**: Die App
  sollte nur lokal oder in einem geschützten Netz laufen.
- Für Rechnungen an echte Kunden fehlen noch die eigenen Firmendaten (Name, Adresse, Steuernummer
  bzw. USt-IdNr., Bankverbindung) und das Leistungsdatum. Das ist ein naheliegender nächster Schritt.
- Für den Echtbetrieb eine eigene geheime Zeichenkette in der Umgebungsvariable `ERP_SECRET_KEY` setzen.
