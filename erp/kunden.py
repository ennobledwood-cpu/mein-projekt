"""Kundenverwaltung."""

import sqlite3

from flask import Blueprint, abort, flash, redirect, render_template, request, url_for

from .db import get_db

bp = Blueprint("kunden", __name__, url_prefix="/kunden")

FELDER = ("name", "strasse", "plz", "ort", "email", "telefon")


def _kunde_oder_404(kunde_id):
    kunde = get_db().execute("SELECT * FROM kunde WHERE id = ?", (kunde_id,)).fetchone()
    if kunde is None:
        abort(404)
    return kunde


def _formular_lesen():
    daten = {f: request.form.get(f, "").strip() for f in FELDER}
    fehler = []
    if not daten["name"]:
        fehler.append("Bitte einen Namen angeben.")
    return daten, fehler


@bp.route("/")
def liste():
    suche = request.args.get("suche", "").strip()
    sql = "SELECT * FROM kunde"
    params = ()
    if suche:
        sql += " WHERE name LIKE ? OR ort LIKE ? OR email LIKE ?"
        params = (f"%{suche}%",) * 3
    kunden = get_db().execute(sql + " ORDER BY name", params).fetchall()
    return render_template("kunden/liste.html", kunden=kunden, suche=suche)


@bp.route("/neu", methods=("GET", "POST"))
def neu():
    daten = {f: "" for f in FELDER}
    if request.method == "POST":
        daten, fehler = _formular_lesen()
        if not fehler:
            db = get_db()
            db.execute(
                "INSERT INTO kunde (name, strasse, plz, ort, email, telefon)"
                " VALUES (?, ?, ?, ?, ?, ?)",
                tuple(daten[f] for f in FELDER),
            )
            db.commit()
            flash(f"Kunde „{daten['name']}“ angelegt.", "erfolg")
            return redirect(url_for("kunden.liste"))
        for f in fehler:
            flash(f, "fehler")
    return render_template("kunden/formular.html", kunde=daten, titel="Neuer Kunde")


@bp.route("/<int:kunde_id>/bearbeiten", methods=("GET", "POST"))
def bearbeiten(kunde_id):
    kunde = _kunde_oder_404(kunde_id)
    if request.method == "POST":
        daten, fehler = _formular_lesen()
        if not fehler:
            db = get_db()
            db.execute(
                "UPDATE kunde SET name=?, strasse=?, plz=?, ort=?, email=?, telefon=?"
                " WHERE id=?",
                (*[daten[f] for f in FELDER], kunde_id),
            )
            db.commit()
            flash("Kunde gespeichert.", "erfolg")
            return redirect(url_for("kunden.liste"))
        for f in fehler:
            flash(f, "fehler")
        kunde = daten
    return render_template("kunden/formular.html", kunde=kunde, titel="Kunde bearbeiten")


@bp.route("/<int:kunde_id>/loeschen", methods=("POST",))
def loeschen(kunde_id):
    kunde = _kunde_oder_404(kunde_id)
    db = get_db()
    try:
        db.execute("DELETE FROM kunde WHERE id = ?", (kunde_id,))
        db.commit()
        flash(f"Kunde „{kunde['name']}“ gelöscht.", "erfolg")
    except sqlite3.IntegrityError:
        db.rollback()
        flash("Dieser Kunde hat Rechnungen und kann nicht gelöscht werden.", "fehler")
    return redirect(url_for("kunden.liste"))
