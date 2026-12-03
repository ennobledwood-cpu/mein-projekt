"""Rechnungen mit Positionen.

Ablauf: Rechnung für einen Kunden anlegen, dann Artikel als Positionen hinzufügen.
Solange eine Rechnung „offen“ ist, können Positionen geändert werden; eine „bezahlte“
Rechnung ist gesperrt. Beim Hinzufügen einer Position wird der Lagerbestand verringert,
beim Entfernen wieder erhöht.
"""

from datetime import date

from flask import Blueprint, abort, flash, redirect, render_template, request, url_for

from .db import get_db
from .hilfen import summen

bp = Blueprint("rechnungen", __name__, url_prefix="/rechnungen")


def _rechnung_oder_404(rechnung_id):
    rechnung = get_db().execute(
        "SELECT r.*, k.name AS kunde_name, k.strasse, k.plz, k.ort, k.email"
        " FROM rechnung r JOIN kunde k ON k.id = r.kunde_id WHERE r.id = ?",
        (rechnung_id,),
    ).fetchone()
    if rechnung is None:
        abort(404)
    return rechnung


def _naechste_nummer(db, jahr):
    """Erzeugt die nächste Rechnungsnummer im Format RE-JJJJ-0001."""
    praefix = f"RE-{jahr}-"
    letzte = db.execute(
        "SELECT nummer FROM rechnung WHERE nummer LIKE ? ORDER BY nummer DESC LIMIT 1",
        (praefix + "%",),
    ).fetchone()
    laufend = int(letzte["nummer"].rsplit("-", 1)[1]) + 1 if letzte else 1
    return f"{praefix}{laufend:04d}"


def _positionen(rechnung_id):
    return get_db().execute(
        "SELECT * FROM rechnungsposition WHERE rechnung_id = ? ORDER BY id", (rechnung_id,)
    ).fetchall()


@bp.route("/")
def liste():
    status = request.args.get("status", "")
    sql = ("SELECT r.*, k.name AS kunde_name FROM rechnung r"
           " JOIN kunde k ON k.id = r.kunde_id")
    params = ()
    if status in ("offen", "bezahlt"):
        sql += " WHERE r.status = ?"
        params = (status,)
    rechnungen = []
    for r in get_db().execute(sql + " ORDER BY r.datum DESC, r.id DESC", params).fetchall():
        rechnungen.append({**dict(r), "brutto": summen(_positionen(r["id"]))["brutto"]})
    return render_template("rechnungen/liste.html", rechnungen=rechnungen, status=status)


@bp.route("/neu", methods=("GET", "POST"))
def neu():
    db = get_db()
    kunden = db.execute("SELECT id, name FROM kunde ORDER BY name").fetchall()
    if not kunden:
        flash("Lege zuerst einen Kunden an.", "fehler")
        return redirect(url_for("kunden.neu"))

    heute = date.today().isoformat()
    if request.method == "POST":
        kunde_id = request.form.get("kunde_id", type=int)
        datum_text = request.form.get("datum", "") or heute
        try:
            datum = date.fromisoformat(datum_text)
        except ValueError:
            datum = None
        if not any(k["id"] == kunde_id for k in kunden):
            flash("Bitte einen Kunden auswählen.", "fehler")
        elif datum is None:
            flash("Bitte ein gültiges Datum angeben.", "fehler")
        else:
            nummer = _naechste_nummer(db, datum.year)
            cur = db.execute(
                "INSERT INTO rechnung (nummer, kunde_id, datum) VALUES (?, ?, ?)",
                (nummer, kunde_id, datum.isoformat()),
            )
            db.commit()
            flash(f"Rechnung {nummer} angelegt. Füge jetzt Positionen hinzu.", "erfolg")
            return redirect(url_for("rechnungen.detail", rechnung_id=cur.lastrowid))
    return render_template("rechnungen/neu.html", kunden=kunden, heute=heute,
                           vorauswahl=request.args.get("kunde_id", type=int))


@bp.route("/<int:rechnung_id>")
def detail(rechnung_id):
    rechnung = _rechnung_oder_404(rechnung_id)
    positionen = _positionen(rechnung_id)
    artikel = get_db().execute(
        "SELECT id, artikelnr, bezeichnung, preis_cent, lagerartikel, bestand FROM artikel"
        " ORDER BY artikelnr"
    ).fetchall()
    return render_template("rechnungen/detail.html", rechnung=rechnung, positionen=positionen,
                           artikel=artikel, summe=summen(positionen))


@bp.route("/<int:rechnung_id>/druck")
def druck(rechnung_id):
    rechnung = _rechnung_oder_404(rechnung_id)
    positionen = _positionen(rechnung_id)
    return render_template("rechnungen/druck.html", rechnung=rechnung, positionen=positionen,
                           summe=summen(positionen))


@bp.route("/<int:rechnung_id>/position", methods=("POST",))
def position_hinzufuegen(rechnung_id):
    rechnung = _rechnung_oder_404(rechnung_id)
    if rechnung["status"] != "offen":
        flash("Eine bezahlte Rechnung kann nicht mehr geändert werden.", "fehler")
        return redirect(url_for("rechnungen.detail", rechnung_id=rechnung_id))

    db = get_db()
    artikel = db.execute(
        "SELECT * FROM artikel WHERE id = ?", (request.form.get("artikel_id", type=int),)
    ).fetchone()
    menge = request.form.get("menge", type=int)
    if artikel is None:
        flash("Bitte einen Artikel auswählen.", "fehler")
    elif not menge or menge <= 0:
        flash("Die Menge muss größer als 0 sein.", "fehler")
    else:
        db.execute(
            "INSERT INTO rechnungsposition (rechnung_id, artikel_id, bezeichnung, einheit,"
            " menge, einzelpreis_cent, mwst_satz) VALUES (?, ?, ?, ?, ?, ?, ?)",
            (rechnung_id, artikel["id"], artikel["bezeichnung"], artikel["einheit"], menge,
             artikel["preis_cent"], artikel["mwst_satz"]),
        )
        db.execute("UPDATE artikel SET bestand = bestand - ? WHERE id = ? AND lagerartikel = 1",
                   (menge, artikel["id"]))
        db.commit()
        if artikel["lagerartikel"] and 0 < artikel["bestand"] < menge:
            flash(f"Hinweis: Vom Artikel „{artikel['bezeichnung']}“ waren nur "
                  f"{artikel['bestand']} auf Lager.", "hinweis")
    return redirect(url_for("rechnungen.detail", rechnung_id=rechnung_id))


@bp.route("/<int:rechnung_id>/position/<int:position_id>/loeschen", methods=("POST",))
def position_loeschen(rechnung_id, position_id):
    rechnung = _rechnung_oder_404(rechnung_id)
    if rechnung["status"] != "offen":
        flash("Eine bezahlte Rechnung kann nicht mehr geändert werden.", "fehler")
        return redirect(url_for("rechnungen.detail", rechnung_id=rechnung_id))
    db = get_db()
    pos = db.execute(
        "SELECT * FROM rechnungsposition WHERE id = ? AND rechnung_id = ?",
        (position_id, rechnung_id),
    ).fetchone()
    if pos is None:
        abort(404)
    db.execute("DELETE FROM rechnungsposition WHERE id = ?", (position_id,))
    if pos["artikel_id"] is not None:
        db.execute("UPDATE artikel SET bestand = bestand + ? WHERE id = ? AND lagerartikel = 1",
                   (pos["menge"], pos["artikel_id"]))
    db.commit()
    flash("Position entfernt.", "erfolg")
    return redirect(url_for("rechnungen.detail", rechnung_id=rechnung_id))


@bp.route("/<int:rechnung_id>/status", methods=("POST",))
def status_aendern(rechnung_id):
    _rechnung_oder_404(rechnung_id)
    neuer_status = request.form.get("status")
    if neuer_status not in ("offen", "bezahlt"):
        abort(400)
    db = get_db()
    db.execute("UPDATE rechnung SET status = ? WHERE id = ?", (neuer_status, rechnung_id))
    db.commit()
    flash("Als bezahlt markiert." if neuer_status == "bezahlt" else "Wieder auf offen gesetzt.",
          "erfolg")
    return redirect(url_for("rechnungen.detail", rechnung_id=rechnung_id))


@bp.route("/<int:rechnung_id>/loeschen", methods=("POST",))
def loeschen(rechnung_id):
    rechnung = _rechnung_oder_404(rechnung_id)
    if rechnung["status"] != "offen":
        flash("Eine bezahlte Rechnung kann nicht gelöscht werden.", "fehler")
        return redirect(url_for("rechnungen.detail", rechnung_id=rechnung_id))
    db = get_db()
    for pos in _positionen(rechnung_id):
        if pos["artikel_id"] is not None:
            db.execute("UPDATE artikel SET bestand = bestand + ? WHERE id = ? AND lagerartikel = 1",
                       (pos["menge"], pos["artikel_id"]))
    db.execute("DELETE FROM rechnung WHERE id = ?", (rechnung_id,))
    db.commit()
    flash(f"Rechnung {rechnung['nummer']} gelöscht.", "erfolg")
    return redirect(url_for("rechnungen.liste"))
