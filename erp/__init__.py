"""Einfaches ERP-System: Kunden, Artikel und Rechnungen."""

import os
import secrets
from datetime import timedelta

from flask import Flask, render_template

from . import anmeldung, db
from .hilfen import cent_als_euro, summen


def create_app(test_config=None):
    app = Flask(__name__, instance_relative_config=True)
    os.makedirs(app.instance_path, exist_ok=True)
    app.config.from_mapping(
        SECRET_KEY=os.environ.get("ERP_SECRET_KEY") or _geheimer_schluessel(app.instance_path),
        DATABASE=os.path.join(app.instance_path, "erp.sqlite"),
        PERMANENT_SESSION_LIFETIME=timedelta(hours=12),
        SESSION_COOKIE_HTTPONLY=True,
        SESSION_COOKIE_SAMESITE="Lax",
        # Im Internet (HTTPS) ERP_HTTPS=1 setzen, damit das Cookie nur verschlüsselt gesendet wird
        SESSION_COOKIE_SECURE=os.environ.get("ERP_HTTPS") == "1",
        # Vorschau-Modus: Beispieldaten und Demo-Zugang werden automatisch angelegt
        VORSCHAU=os.environ.get("ERP_VORSCHAU") == "1",
    )
    if test_config:
        app.config.update(test_config)

    db.init_app(app)
    anmeldung.init_app(app)
    app.add_template_filter(cent_als_euro, "euro")

    from . import artikel, kunden, rechnungen

    app.register_blueprint(kunden.bp)
    app.register_blueprint(artikel.bp)
    app.register_blueprint(rechnungen.bp)

    # Tabellen beim Start automatisch anlegen
    with app.app_context():
        db.init_db()
        if app.config["VORSCHAU"]:
            db.demo_daten_einfuegen()
            anmeldung.demo_benutzer_anlegen()

    @app.context_processor
    def vorschau_daten():
        return {"vorschau": app.config["VORSCHAU"], "demo_zugang": anmeldung.DEMO_ZUGANG}

    @app.route("/")
    def start():
        d = db.get_db()
        anzahl = {
            "kunden": d.execute("SELECT COUNT(*) FROM kunde").fetchone()[0],
            "artikel": d.execute("SELECT COUNT(*) FROM artikel").fetchone()[0],
            "rechnungen": d.execute("SELECT COUNT(*) FROM rechnung").fetchone()[0],
        }
        offene = d.execute(
            "SELECT r.id, r.nummer, r.datum, k.name AS kunde FROM rechnung r"
            " JOIN kunde k ON k.id = r.kunde_id WHERE r.status = 'offen'"
            " ORDER BY r.datum DESC, r.id DESC"
        ).fetchall()
        offen_summe = 0
        offene_mit_betrag = []
        for r in offene:
            pos = d.execute(
                "SELECT menge, einzelpreis_cent, mwst_satz FROM rechnungsposition"
                " WHERE rechnung_id = ?",
                (r["id"],),
            ).fetchall()
            brutto = summen(pos)["brutto"]
            offen_summe += brutto
            offene_mit_betrag.append({**dict(r), "brutto": brutto})
        return render_template(
            "start.html", anzahl=anzahl, offene=offene_mit_betrag, offen_summe=offen_summe
        )

    @app.after_request
    def sicherheits_header(antwort):
        antwort.headers.setdefault("X-Frame-Options", "DENY")
        antwort.headers.setdefault("X-Content-Type-Options", "nosniff")
        antwort.headers.setdefault("Referrer-Policy", "same-origin")
        return antwort

    return app


def _geheimer_schluessel(ordner):
    """Liest den geheimen Schlüssel aus instance/secret_key oder erzeugt ihn beim ersten Start."""
    pfad = os.path.join(ordner, "secret_key")
    if not os.path.exists(pfad):
        # Erst in eine Hilfsdatei schreiben, dann umbenennen: so liest nie jemand eine halbe Datei
        hilfsdatei = f"{pfad}.{os.getpid()}"
        fd = os.open(hilfsdatei, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600)
        with os.fdopen(fd, "w") as f:
            f.write(secrets.token_hex(32))
        try:
            os.link(hilfsdatei, pfad)   # schlägt fehl, wenn ein anderer Prozess schneller war
        except FileExistsError:
            pass
        finally:
            os.unlink(hilfsdatei)
    with open(pfad) as f:
        return f.read().strip()
