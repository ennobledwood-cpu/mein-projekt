"""Artikelverwaltung (inkl. einfachem Lagerbestand)."""

import sqlite3

from flask import Blueprint, abort, flash, redirect, render_template, request, url_for

from .db import get_db
from .hilfen import euro_in_cent

bp = Blueprint("artikel", __name__, url_prefix="/artikel")

MWST_SAETZE = (19, 7, 0)


def _artikel_oder_404(artikel_id):
    artikel = get_db().execute("SELECT * FROM artikel WHERE id = ?", (artikel_id,)).fetchone()
    if artikel is None:
        abort(404)
    return artikel


def _formular_lesen():
    """Liest das Formular. Gibt (Formularwerte, gespeicherte Werte, Fehler) zurück."""
    form = {
        "artikelnr": request.form.get("artikelnr", "").strip(),
        "bezeichnung": request.form.get("bezeichnung", "").strip(),
        "einheit": request.form.get("einheit", "").strip() or "Stk",
        "preis": request.form.get("preis", "").strip(),
        "mwst_satz": request.form.get("mwst_satz", "19"),
        "lagerartikel": "lagerartikel" in request.form,
        "bestand": request.form.get("bestand", "0").strip() or "0",
    }
    fehler = []
    if not form["artikelnr"]:
        fehler.append("Bitte eine Artikelnummer angeben.")
    if not form["bezeichnung"]:
        fehler.append("Bitte eine Bezeichnung angeben.")
    preis_cent = euro_in_cent(form["preis"])
    if preis_cent is None:
        fehler.append("Bitte einen gültigen Preis angeben, z. B. 12,50.")
    try:
        mwst_satz = int(form["mwst_satz"])
        if mwst_satz not in MWST_SAETZE:
            raise ValueError
    except ValueError:
        mwst_satz = 19
        fehler.append("Ungültiger MwSt.-Satz.")
    try:
        bestand = int(form["bestand"]) if form["lagerartikel"] else 0
    except ValueError:
        bestand = 0
        fehler.append("Der Bestand muss eine ganze Zahl sein.")
    werte = (
        form["artikelnr"], form["bezeichnung"], form["einheit"], preis_cent, mwst_satz,
        int(form["lagerartikel"]), bestand,
    )
    return form, werte, fehler


def _als_formular(artikel):
    return {
        "artikelnr": artikel["artikelnr"],
        "bezeichnung": artikel["bezeichnung"],
        "einheit": artikel["einheit"],
        "preis": f"{artikel['preis_cent'] / 100:.2f}".replace(".", ","),
        "mwst_satz": str(artikel["mwst_satz"]),
        "lagerartikel": bool(artikel["lagerartikel"]),
        "bestand": str(artikel["bestand"]),
    }


@bp.route("/")
def liste():
    suche = request.args.get("suche", "").strip()
    sql = "SELECT * FROM artikel"
    params = ()
    if suche:
        sql += " WHERE artikelnr LIKE ? OR bezeichnung LIKE ?"
        params = (f"%{suche}%",) * 2
    artikel = get_db().execute(sql + " ORDER BY artikelnr", params).fetchall()
    return render_template("artikel/liste.html", artikel=artikel, suche=suche)


@bp.route("/neu", methods=("GET", "POST"))
def neu():
    form = {"artikelnr": "", "bezeichnung": "", "einheit": "Stk", "preis": "",
            "mwst_satz": "19", "lagerartikel": True, "bestand": "0"}
    if request.method == "POST":
        form, werte, fehler = _formular_lesen()
        if not fehler:
            db = get_db()
            try:
                db.execute(
                    "INSERT INTO artikel (artikelnr, bezeichnung, einheit, preis_cent,"
                    " mwst_satz, lagerartikel, bestand) VALUES (?, ?, ?, ?, ?, ?, ?)",
                    werte,
                )
                db.commit()
                flash(f"Artikel „{form['bezeichnung']}“ angelegt.", "erfolg")
                return redirect(url_for("artikel.liste"))
            except sqlite3.IntegrityError:
                db.rollback()
                fehler.append("Diese Artikelnummer gibt es schon.")
        for f in fehler:
            flash(f, "fehler")
    return render_template("artikel/formular.html", artikel=form, titel="Neuer Artikel",
                           mwst_saetze=MWST_SAETZE)


@bp.route("/<int:artikel_id>/bearbeiten", methods=("GET", "POST"))
def bearbeiten(artikel_id):
    form = _als_formular(_artikel_oder_404(artikel_id))
    if request.method == "POST":
        form, werte, fehler = _formular_lesen()
        if not fehler:
            db = get_db()
            try:
                db.execute(
                    "UPDATE artikel SET artikelnr=?, bezeichnung=?, einheit=?, preis_cent=?,"
                    " mwst_satz=?, lagerartikel=?, bestand=? WHERE id=?",
                    (*werte, artikel_id),
                )
                db.commit()
                flash("Artikel gespeichert.", "erfolg")
                return redirect(url_for("artikel.liste"))
            except sqlite3.IntegrityError:
                db.rollback()
                fehler.append("Diese Artikelnummer gibt es schon.")
        for f in fehler:
            flash(f, "fehler")
    return render_template("artikel/formular.html", artikel=form, titel="Artikel bearbeiten",
                           mwst_saetze=MWST_SAETZE)


@bp.route("/<int:artikel_id>/loeschen", methods=("POST",))
def loeschen(artikel_id):
    artikel = _artikel_oder_404(artikel_id)
    db = get_db()
    db.execute("DELETE FROM artikel WHERE id = ?", (artikel_id,))
    db.commit()
    flash(f"Artikel „{artikel['bezeichnung']}“ gelöscht.", "erfolg")
    return redirect(url_for("artikel.liste"))
