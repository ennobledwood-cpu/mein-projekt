"""Einfaches ERP-System: Kunden, Artikel und Rechnungen."""

import os

from flask import Flask, render_template

from . import db
from .hilfen import cent_als_euro, summen


def create_app(test_config=None):
    app = Flask(__name__, instance_relative_config=True)
    app.config.from_mapping(
        SECRET_KEY=os.environ.get("ERP_SECRET_KEY", "nur-fuer-die-entwicklung"),
        DATABASE=os.path.join(app.instance_path, "erp.sqlite"),
    )
    if test_config:
        app.config.update(test_config)

    os.makedirs(app.instance_path, exist_ok=True)

    db.init_app(app)
    app.add_template_filter(cent_als_euro, "euro")

    from . import artikel, kunden, rechnungen

    app.register_blueprint(kunden.bp)
    app.register_blueprint(artikel.bp)
    app.register_blueprint(rechnungen.bp)

    # Tabellen beim Start automatisch anlegen
    with app.app_context():
        db.init_db()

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

    return app
