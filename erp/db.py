"""Datenbankzugriff (SQLite)."""

import sqlite3

import click
from flask import current_app, g
from flask.cli import with_appcontext


def get_db():
    """Gibt die Datenbankverbindung der aktuellen Anfrage zurück."""
    if "db" not in g:
        g.db = sqlite3.connect(current_app.config["DATABASE"])
        g.db.row_factory = sqlite3.Row
        g.db.execute("PRAGMA foreign_keys = ON")
    return g.db


def close_db(_exc=None):
    db = g.pop("db", None)
    if db is not None:
        db.close()


def init_db():
    """Legt die Tabellen an, falls sie noch nicht existieren."""
    db = get_db()
    with current_app.open_resource("schema.sql") as f:
        db.executescript(f.read().decode("utf-8"))


@click.command("init-db")
@with_appcontext
def init_db_command():
    """Datenbank anlegen."""
    init_db()
    click.echo("Datenbank angelegt.")


def demo_daten_einfuegen():
    """Fügt Beispieldaten ein, wenn noch keine Kunden da sind. Gibt True zurück, wenn eingefügt."""
    init_db()
    db = get_db()
    # Sperre, damit mehrere gleichzeitig startende Server-Prozesse nicht doppelt einfügen
    db.execute("BEGIN IMMEDIATE")
    if db.execute("SELECT COUNT(*) FROM kunde").fetchone()[0]:
        db.rollback()
        return False
    db.executemany(
        "INSERT INTO kunde (name, strasse, plz, ort, email) VALUES (?, ?, ?, ?, ?)",
        [
            ("Muster GmbH", "Hauptstraße 1", "10115", "Berlin", "info@muster.example"),
            ("Beispiel AG", "Ringweg 7", "80331", "München", "kontakt@beispiel.example"),
        ],
    )
    db.executemany(
        "INSERT INTO artikel (artikelnr, bezeichnung, einheit, preis_cent, mwst_satz,"
        " lagerartikel, bestand) VALUES (?, ?, ?, ?, ?, ?, ?)",
        [
            ("A-1000", "Beratung", "Std", 9500, 19, 0, 0),
            ("A-2000", "Bürostuhl", "Stk", 24900, 19, 1, 12),
            ("A-3000", "Fachbuch", "Stk", 3990, 7, 1, 30),
        ],
    )
    db.commit()
    return True


@click.command("demo-daten")
@with_appcontext
def demo_daten_command():
    """Beispieldaten einfügen (nur in eine leere Datenbank)."""
    if demo_daten_einfuegen():
        click.echo("Beispieldaten eingefügt.")
    else:
        click.echo("Es sind schon Daten vorhanden, es wurde nichts eingefügt.")


def init_app(app):
    app.teardown_appcontext(close_db)
    app.cli.add_command(init_db_command)
    app.cli.add_command(demo_daten_command)
