"""Kleine Hilfsfunktionen für Geldbeträge und Rechnungssummen."""

from decimal import Decimal, InvalidOperation, ROUND_HALF_UP


def euro_in_cent(text):
    """Wandelt eine Eingabe wie '12,50', '1.234,50' oder '12.5' in Cent um.

    Gibt None zurück, wenn die Eingabe kein gültiger, nicht negativer Betrag ist.
    """
    text = (text or "").strip().replace("€", "").replace(" ", "")
    if not text:
        return None
    if "," in text:
        # Deutsches Format: Punkt = Tausendertrenner, Komma = Dezimaltrenner
        text = text.replace(".", "").replace(",", ".")
    try:
        betrag = Decimal(text)
    except InvalidOperation:
        return None
    if not betrag.is_finite() or betrag < 0:
        return None
    return int((betrag * 100).quantize(Decimal("1"), rounding=ROUND_HALF_UP))


def cent_als_euro(cent):
    """Formatiert Cent als deutschen Eurobetrag, z. B. 123456 -> '1.234,56 €'."""
    cent = int(cent or 0)
    vorzeichen = "-" if cent < 0 else ""
    euro, rest = divmod(abs(cent), 100)
    euro_text = f"{euro:,}".replace(",", ".")
    return f"{vorzeichen}{euro_text},{rest:02d} €"


def summen(positionen):
    """Berechnet Netto, MwSt. (je Steuersatz) und Brutto für Rechnungspositionen.

    Die MwSt. wird je Steuersatz auf die Nettosumme berechnet und kaufmännisch gerundet.
    """
    netto_je_satz = {}
    for p in positionen:
        netto = p["menge"] * p["einzelpreis_cent"]
        netto_je_satz[p["mwst_satz"]] = netto_je_satz.get(p["mwst_satz"], 0) + netto

    mwst_je_satz = {
        satz: int((Decimal(netto) * satz / 100).quantize(Decimal("1"), rounding=ROUND_HALF_UP))
        for satz, netto in sorted(netto_je_satz.items())
    }
    netto = sum(netto_je_satz.values())
    mwst = sum(mwst_je_satz.values())
    return {"netto": netto, "mwst_je_satz": mwst_je_satz, "mwst": mwst, "brutto": netto + mwst}
