"""Anmeldung mit Benutzername und Passwort sowie Schutz gegen gefälschte Formulare (CSRF).

Alle Seiten außer der Anmeldeseite erfordern eine Anmeldung. Benutzer werden über die
Kommandozeile angelegt:

    flask --app erp benutzer-anlegen NAME
"""

import functools
import hmac
import secrets
import sqlite3

import click
from flask import (Blueprint, abort, flash, g, redirect, render_template, request, session,
                   url_for)
from flask.cli import with_appcontext
from markupsafe import Markup
from werkzeug.security import check_password_hash, generate_password_hash

from .db import get_db, init_db

bp = Blueprint("anmeldung", __name__)

MIN_PASSWORT_LAENGE = 8

# Seiten, die ohne Anmeldung erreichbar sind
OEFFENTLICH = {"anmeldung.anmelden", "static"}

# Ein gültiger Hash, um auch bei unbekanntem Benutzernamen gleich lange zu prüfen
_DUMMY_HASH = generate_password_hash(secrets.token_hex(16))


# --- CSRF-Schutz -------------------------------------------------------------

def csrf_token():
    if "csrf" not in session:
        session["csrf"] = secrets.token_urlsafe(32)
    return session["csrf"]


def csrf_feld():
    """Verstecktes Formularfeld mit dem CSRF-Token, zur Verwendung in Templates."""
    return Markup(f'<input type="hidden" name="csrf" value="{csrf_token()}">')


def _csrf_pruefen():
    if request.method != "POST":
        return
    gesendet = request.form.get("csrf", "")
    erwartet = session.get("csrf", "")
    if not erwartet or not hmac.compare_digest(gesendet, erwartet):
        abort(400, "Das Formular ist abgelaufen. Bitte die Seite neu laden und erneut senden.")


# --- Anmeldung ---------------------------------------------------------------

def _vor_jeder_anfrage():
    _csrf_pruefen()
    benutzer_id = session.get("benutzer_id")
    g.benutzer = None
    if benutzer_id is not None:
        g.benutzer = get_db().execute(
            "SELECT id, benutzername FROM benutzer WHERE id = ?", (benutzer_id,)
        ).fetchone()
        if g.benutzer is None:
            session.clear()
    if g.benutzer is None and request.endpoint not in OEFFENTLICH:
        return redirect(url_for("anmeldung.anmelden", weiter=request.full_path.rstrip("?")))
    return None


def _sicheres_ziel(ziel):
    """Nur relative Adressen dieser Website erlauben (keine Weiterleitung nach außen)."""
    if ziel and ziel.startswith("/") and not ziel.startswith("//") and "\\" not in ziel:
        return ziel
    return url_for("start")


@bp.route("/anmelden", methods=("GET", "POST"))
def anmelden():
    if g.get("benutzer"):
        return redirect(url_for("start"))
    keine_benutzer = get_db().execute("SELECT COUNT(*) FROM benutzer").fetchone()[0] == 0
    if request.method == "POST":
        name = request.form.get("benutzername", "").strip()
        passwort = request.form.get("passwort", "")
        benutzer = get_db().execute(
            "SELECT * FROM benutzer WHERE benutzername = ?", (name,)
        ).fetchone()
        hash_ = benutzer["passwort_hash"] if benutzer else _DUMMY_HASH
        if check_password_hash(hash_, passwort) and benutzer:
            session.clear()
            session["benutzer_id"] = benutzer["id"]
            session.permanent = True
            return redirect(_sicheres_ziel(request.args.get("weiter")))
        flash("Benutzername oder Passwort ist falsch.", "fehler")
    return render_template("anmelden.html", keine_benutzer=keine_benutzer)


@bp.route("/abmelden", methods=("POST",))
def abmelden():
    session.clear()
    flash("Du bist abgemeldet.", "erfolg")
    return redirect(url_for("anmeldung.anmelden"))


# --- Vorschau ----------------------------------------------------------------

# Nur im Vorschau-Modus (ERP_VORSCHAU=1) aktiv; dort gibt es ausschließlich Beispieldaten.
DEMO_ZUGANG = ("demo", "demo1234")


def demo_benutzer_anlegen():
    db = get_db()
    name, passwort = DEMO_ZUGANG
    # OR IGNORE: kein Fehler, wenn ein gleichzeitig startender Prozess schneller war
    db.execute("INSERT OR IGNORE INTO benutzer (benutzername, passwort_hash) VALUES (?, ?)",
               (name, generate_password_hash(passwort)))
    db.commit()


# --- Kommandozeile -----------------------------------------------------------

def _passwort_pruefen(passwort):
    if len(passwort) < MIN_PASSWORT_LAENGE:
        raise click.BadParameter(f"Das Passwort muss mindestens {MIN_PASSWORT_LAENGE} Zeichen haben.")
    return passwort


@click.command("benutzer-anlegen")
@with_appcontext
@click.argument("benutzername")
@click.password_option("--passwort", prompt="Passwort", confirmation_prompt="Passwort wiederholen",
                       callback=lambda ctx, param, wert: _passwort_pruefen(wert))
def benutzer_anlegen_command(benutzername, passwort):
    """Neuen Benutzer anlegen."""
    init_db()
    db = get_db()
    try:
        db.execute("INSERT INTO benutzer (benutzername, passwort_hash) VALUES (?, ?)",
                   (benutzername.strip(), generate_password_hash(passwort)))
        db.commit()
    except sqlite3.IntegrityError:
        raise click.ClickException(f"Den Benutzer „{benutzername}“ gibt es schon.")
    click.echo(f"Benutzer „{benutzername}“ angelegt.")


@click.command("passwort-aendern")
@with_appcontext
@click.argument("benutzername")
@click.password_option("--passwort", prompt="Neues Passwort", confirmation_prompt="Passwort wiederholen",
                       callback=lambda ctx, param, wert: _passwort_pruefen(wert))
def passwort_aendern_command(benutzername, passwort):
    """Passwort eines Benutzers ändern."""
    db = get_db()
    cur = db.execute("UPDATE benutzer SET passwort_hash = ? WHERE benutzername = ?",
                     (generate_password_hash(passwort), benutzername.strip()))
    db.commit()
    if cur.rowcount == 0:
        raise click.ClickException(f"Den Benutzer „{benutzername}“ gibt es nicht.")
    click.echo("Passwort geändert.")


def init_app(app):
    app.before_request(_vor_jeder_anfrage)
    app.jinja_env.globals["csrf_feld"] = csrf_feld
    app.register_blueprint(bp)
    app.cli.add_command(benutzer_anlegen_command)
    app.cli.add_command(passwort_aendern_command)
