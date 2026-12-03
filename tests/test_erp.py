import pytest
from werkzeug.security import generate_password_hash

from erp import create_app
from erp.db import get_db
from erp.hilfen import cent_als_euro, euro_in_cent, summen

CSRF = "test-token"


@pytest.fixture
def app(tmp_path):
    app = create_app({"TESTING": True, "DATABASE": str(tmp_path / "test.sqlite"),
                      "SECRET_KEY": "test"})
    with app.app_context():
        db = get_db()
        db.execute("INSERT INTO benutzer (benutzername, passwort_hash) VALUES (?, ?)",
                   ("chef", generate_password_hash("geheim123")))
        db.commit()
    return app


class AngemeldeterClient:
    """Test-Client, der angemeldet ist und bei POST automatisch das CSRF-Token mitsendet."""

    def __init__(self, client):
        self._client = client
        with client.session_transaction() as sitzung:
            sitzung["benutzer_id"] = 1
            sitzung["csrf"] = CSRF

    def get(self, *args, **kwargs):
        return self._client.get(*args, **kwargs)

    def post(self, url, data=None, **kwargs):
        return self._client.post(url, data={**(data or {}), "csrf": CSRF}, **kwargs)


@pytest.fixture
def anonym(app):
    return app.test_client()


@pytest.fixture
def client(app):
    return AngemeldeterClient(app.test_client())


def abfrage(app, sql, params=()):
    with app.app_context():
        return get_db().execute(sql, params).fetchall()


# --- Hilfsfunktionen ---------------------------------------------------------

@pytest.mark.parametrize("eingabe, cent", [
    ("12,50", 1250), ("12.50", 1250), ("1.234,56", 123456), ("0", 0),
    ("7", 700), ("19,999", 2000), ("  3,10 € ", 310),
])
def test_euro_in_cent(eingabe, cent):
    assert euro_in_cent(eingabe) == cent


@pytest.mark.parametrize("eingabe", ["", "abc", "-5", "1,2,3", "nan", "inf"])
def test_euro_in_cent_ungueltig(eingabe):
    assert euro_in_cent(eingabe) is None


def test_cent_als_euro():
    assert cent_als_euro(123456) == "1.234,56 €"
    assert cent_als_euro(5) == "0,05 €"
    assert cent_als_euro(-250) == "-2,50 €"


def test_summen_mit_zwei_steuersaetzen():
    s = summen([
        {"menge": 2, "einzelpreis_cent": 1000, "mwst_satz": 19},
        {"menge": 1, "einzelpreis_cent": 3990, "mwst_satz": 7},
    ])
    assert s["netto"] == 5990
    assert s["mwst_je_satz"] == {7: 279, 19: 380}
    assert s["brutto"] == 5990 + 279 + 380


# --- Seiten ------------------------------------------------------------------

def test_alle_seiten_laden(client):
    for url in ("/", "/kunden/", "/kunden/neu", "/artikel/", "/artikel/neu", "/rechnungen/"):
        assert client.get(url).status_code == 200, url


def test_kunde_anlegen_bearbeiten_loeschen(client, app):
    r = client.post("/kunden/neu", data={"name": "Muster GmbH", "ort": "Berlin"},
                    follow_redirects=True)
    assert "Muster GmbH" in r.get_data(as_text=True)
    (kunde,) = abfrage(app, "SELECT * FROM kunde")

    client.post(f"/kunden/{kunde['id']}/bearbeiten", data={"name": "Muster AG"})
    assert abfrage(app, "SELECT name FROM kunde")[0]["name"] == "Muster AG"

    client.post(f"/kunden/{kunde['id']}/loeschen")
    assert abfrage(app, "SELECT * FROM kunde") == []


def test_kunde_ohne_name_wird_abgelehnt(client, app):
    r = client.post("/kunden/neu", data={"name": "  "})
    assert "Bitte einen Namen angeben" in r.get_data(as_text=True)
    assert abfrage(app, "SELECT * FROM kunde") == []


def test_artikel_doppelte_nummer(client, app):
    daten = {"artikelnr": "A-1", "bezeichnung": "Stuhl", "preis": "49,90", "mwst_satz": "19"}
    client.post("/artikel/neu", data=daten)
    r = client.post("/artikel/neu", data=daten)
    assert "gibt es schon" in r.get_data(as_text=True)
    (artikel,) = abfrage(app, "SELECT * FROM artikel")
    assert artikel["preis_cent"] == 4990


def _stammdaten(client, app):
    client.post("/kunden/neu", data={"name": "Muster GmbH"})
    client.post("/artikel/neu", data={"artikelnr": "A-1", "bezeichnung": "Stuhl",
                                      "preis": "100", "mwst_satz": "19",
                                      "lagerartikel": "on", "bestand": "10"})
    kunde = abfrage(app, "SELECT id FROM kunde")[0]["id"]
    artikel = abfrage(app, "SELECT id FROM artikel")[0]["id"]
    return kunde, artikel


def test_rechnung_ablauf(client, app):
    kunde, artikel = _stammdaten(client, app)

    r = client.post("/rechnungen/neu", data={"kunde_id": kunde, "datum": "2026-12-03"})
    assert r.status_code == 302
    (rechnung,) = abfrage(app, "SELECT * FROM rechnung")
    assert rechnung["nummer"] == "RE-2026-0001"
    rid = rechnung["id"]

    client.post(f"/rechnungen/{rid}/position", data={"artikel_id": artikel, "menge": "3"})
    assert abfrage(app, "SELECT bestand FROM artikel")[0]["bestand"] == 7

    seite = client.get(f"/rechnungen/{rid}").get_data(as_text=True)
    assert "300,00 €" in seite   # netto
    assert "57,00 €" in seite    # 19 % MwSt.
    assert "357,00 €" in seite   # brutto
    assert client.get(f"/rechnungen/{rid}/druck").status_code == 200

    # bezahlt -> gesperrt
    client.post(f"/rechnungen/{rid}/status", data={"status": "bezahlt"})
    client.post(f"/rechnungen/{rid}/position", data={"artikel_id": artikel, "menge": "1"})
    assert len(abfrage(app, "SELECT * FROM rechnungsposition")) == 1

    # Kunde mit Rechnung kann nicht gelöscht werden
    r = client.post(f"/kunden/{kunde}/loeschen", follow_redirects=True)
    assert "kann nicht gelöscht werden" in r.get_data(as_text=True)

    # wieder öffnen, Position entfernen -> Bestand zurück
    client.post(f"/rechnungen/{rid}/status", data={"status": "offen"})
    pos = abfrage(app, "SELECT id FROM rechnungsposition")[0]["id"]
    client.post(f"/rechnungen/{rid}/position/{pos}/loeschen")
    assert abfrage(app, "SELECT bestand FROM artikel")[0]["bestand"] == 10


def test_rechnungsnummern_fortlaufend(client, app):
    kunde, _ = _stammdaten(client, app)
    for _ in range(3):
        client.post("/rechnungen/neu", data={"kunde_id": kunde, "datum": "2026-05-01"})
    client.post("/rechnungen/neu", data={"kunde_id": kunde, "datum": "2027-01-02"})
    nummern = [r["nummer"] for r in abfrage(app, "SELECT nummer FROM rechnung ORDER BY id")]
    assert nummern == ["RE-2026-0001", "RE-2026-0002", "RE-2026-0003", "RE-2027-0001"]


def test_rechnung_loeschen_gibt_bestand_zurueck(client, app):
    kunde, artikel = _stammdaten(client, app)
    client.post("/rechnungen/neu", data={"kunde_id": kunde})
    rid = abfrage(app, "SELECT id FROM rechnung")[0]["id"]
    client.post(f"/rechnungen/{rid}/position", data={"artikel_id": artikel, "menge": "4"})
    client.post(f"/rechnungen/{rid}/loeschen")
    assert abfrage(app, "SELECT * FROM rechnung") == []
    assert abfrage(app, "SELECT bestand FROM artikel")[0]["bestand"] == 10


def test_unbekannte_rechnung_404(client):
    assert client.get("/rechnungen/999").status_code == 404


def test_dienstleistung_ohne_lagerbestand(client, app):
    client.post("/kunden/neu", data={"name": "Muster GmbH"})
    client.post("/artikel/neu", data={"artikelnr": "D-1", "bezeichnung": "Beratung",
                                      "einheit": "Std", "preis": "95", "mwst_satz": "19",
                                      "bestand": "5"})  # ohne Haken "lagerartikel"
    (artikel,) = abfrage(app, "SELECT * FROM artikel")
    assert artikel["lagerartikel"] == 0 and artikel["bestand"] == 0

    kunde = abfrage(app, "SELECT id FROM kunde")[0]["id"]
    client.post("/rechnungen/neu", data={"kunde_id": kunde})
    rid = abfrage(app, "SELECT id FROM rechnung")[0]["id"]
    client.post(f"/rechnungen/{rid}/position", data={"artikel_id": artikel["id"], "menge": "4"})
    assert abfrage(app, "SELECT bestand FROM artikel")[0]["bestand"] == 0
    assert "–" in client.get("/artikel/").get_data(as_text=True)


# --- Anmeldung und Sicherheit -----------------------------------------------

def test_ohne_anmeldung_umleitung(anonym):
    for url in ("/", "/kunden/", "/rechnungen/1", "/rechnungen/1/druck"):
        r = anonym.get(url)
        assert r.status_code == 302 and "/anmelden" in r.headers["Location"], url


def _csrf_von_anmeldeseite(anonym):
    anonym.get("/anmelden")
    with anonym.session_transaction() as sitzung:
        return sitzung["csrf"]


def test_anmelden_und_abmelden(anonym):
    token = _csrf_von_anmeldeseite(anonym)
    r = anonym.post("/anmelden?weiter=/kunden/",
                    data={"benutzername": "chef", "passwort": "geheim123", "csrf": token})
    assert r.status_code == 302 and r.headers["Location"].endswith("/kunden/")
    assert anonym.get("/kunden/").status_code == 200

    with anonym.session_transaction() as sitzung:
        token = sitzung["csrf"]
    anonym.post("/abmelden", data={"csrf": token})
    assert anonym.get("/kunden/").status_code == 302


def test_falsches_passwort(anonym):
    token = _csrf_von_anmeldeseite(anonym)
    r = anonym.post("/anmelden", data={"benutzername": "chef", "passwort": "falsch!!", "csrf": token})
    assert "Benutzername oder Passwort ist falsch" in r.get_data(as_text=True)
    assert anonym.get("/").status_code == 302


def test_keine_weiterleitung_nach_aussen(anonym):
    token = _csrf_von_anmeldeseite(anonym)
    r = anonym.post("/anmelden?weiter=//boese.example/",
                    data={"benutzername": "chef", "passwort": "geheim123", "csrf": token})
    assert r.headers["Location"] == "/"


def test_post_ohne_csrf_wird_abgelehnt(app):
    c = app.test_client()
    with c.session_transaction() as sitzung:
        sitzung["benutzer_id"] = 1
        sitzung["csrf"] = CSRF
    r = c.post("/kunden/neu", data={"name": "Angreifer"})
    assert r.status_code == 400
    r = c.post("/kunden/neu", data={"name": "Angreifer", "csrf": "falsch"})
    assert r.status_code == 400
    assert abfrage(app, "SELECT * FROM kunde") == []


def test_benutzer_anlegen_per_kommandozeile(app):
    runner = app.test_cli_runner()
    r = runner.invoke(args=["benutzer-anlegen", "anna"], input="kurz\nkurz\n")
    assert r.exit_code != 0
    r = runner.invoke(args=["benutzer-anlegen", "anna"], input="sicheres-pw\nsicheres-pw\n")
    assert r.exit_code == 0, r.output
    r = runner.invoke(args=["benutzer-anlegen", "anna"], input="sicheres-pw\nsicheres-pw\n")
    assert "gibt es schon" in r.output
    r = runner.invoke(args=["passwort-aendern", "anna"], input="neues-pw-123\nneues-pw-123\n")
    assert r.exit_code == 0, r.output


def test_vorschau_modus(tmp_path, monkeypatch):
    monkeypatch.setenv("ERP_VORSCHAU", "1")
    app = create_app({"TESTING": True, "DATABASE": str(tmp_path / "v.sqlite"), "SECRET_KEY": "t"})
    assert len(abfrage(app, "SELECT * FROM kunde")) == 2
    c = app.test_client()
    seite = c.get("/anmelden").get_data(as_text=True)
    assert "Vorschau-Zugang" in seite and "demo1234" in seite
    with c.session_transaction() as sitzung:
        token = sitzung["csrf"]
    r = c.post("/anmelden", data={"benutzername": "demo", "passwort": "demo1234", "csrf": token})
    assert r.status_code == 302
    assert "Vorschau mit Beispieldaten" in c.get("/").get_data(as_text=True)

    # zweiter Start legt nichts doppelt an
    create_app({"TESTING": True, "DATABASE": str(tmp_path / "v.sqlite"), "SECRET_KEY": "t"})
    assert len(abfrage(app, "SELECT * FROM kunde")) == 2


def test_ohne_vorschau_kein_demo_zugang(app, anonym):
    assert "demo1234" not in anonym.get("/anmelden").get_data(as_text=True)
    assert abfrage(app, "SELECT * FROM benutzer WHERE benutzername = 'demo'") == []
