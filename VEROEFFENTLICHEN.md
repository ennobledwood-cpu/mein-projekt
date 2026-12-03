# Im Internet veröffentlichen (PythonAnywhere)

Diese Anleitung bringt das ERP auf [PythonAnywhere](https://www.pythonanywhere.com). Der Einstieg ist
kostenlos, es wird keine Kreditkarte gebraucht, und die Datenbank-Datei bleibt dauerhaft erhalten.
Danach ist das ERP unter `https://DEINNAME.pythonanywhere.com` erreichbar, natürlich nur mit Anmeldung.

> Überall, wo unten **DEINNAME** steht, deinen PythonAnywhere-Benutzernamen einsetzen.

## 1. Konto anlegen

1. Auf <https://www.pythonanywhere.com> auf **Pricing & signup** klicken.
2. **Create a Beginner account** wählen und registrieren. Den Benutzernamen gut wählen: Er wird Teil
   der Adresse (`DEINNAME.pythonanywhere.com`).
3. Die E-Mail-Adresse bestätigen.

## 2. Code holen und einrichten

1. Oben auf **Consoles** klicken, dann unter „Start a new console“ auf **Bash**.
2. In der Konsole nacheinander eingeben (jeweils Enter):

   ```bash
   git clone https://github.com/ennobledwood-cpu/mein-projekt.git
   ```

   ```bash
   cd mein-projekt
   ```

   ```bash
   python3 --version
   ```

   Die angezeigte Version merken (z. B. `Python 3.12.x` → **3.12**). Sie wird in Schritt 3 gebraucht.

   ```bash
   python3 -m venv .venv
   ```

   ```bash
   .venv/bin/pip install -r requirements.txt
   ```

3. **Deinen Benutzer für die Anmeldung anlegen** (Name frei wählbar, z. B. dein Vorname). Das
   Passwort wird beim Tippen nicht angezeigt; es muss mindestens 8 Zeichen haben:

   ```bash
   .venv/bin/flask --app erp benutzer-anlegen DEIN-BENUTZER
   ```

## 3. Web-App anlegen

1. Oben rechts auf **☰** bzw. **Web** klicken, dann **Add a new web app**.
2. **Next** → **Manual configuration** (nicht „Flask“!) → die Python-Version aus Schritt 2 wählen → **Next**.
3. Auf der Seite der Web-App folgende Einstellungen vornehmen:

   **Virtualenv**: auf „Enter path to a virtualenv“ klicken und eintragen:

   ```
   /home/DEINNAME/mein-projekt/.venv
   ```

   **Code → WSGI configuration file**: auf den Link (`/var/www/DEINNAME_pythonanywhere_com_wsgi.py`)
   klicken. Den **gesamten** Inhalt der Datei löschen und durch Folgendes ersetzen:

   ```python
   import os
   import sys

   pfad = "/home/DEINNAME/mein-projekt"
   if pfad not in sys.path:
       sys.path.insert(0, pfad)

   os.environ["ERP_HTTPS"] = "1"

   from erp import create_app
   application = create_app()
   ```

   Oben rechts auf **Save** klicken und zurück zur Web-Seite gehen.

   **Security → Force HTTPS**: auf **Enabled** stellen.

4. Ganz oben auf den grünen Knopf **Reload DEINNAME.pythonanywhere.com** klicken.

Fertig! Jetzt `https://DEINNAME.pythonanywhere.com` öffnen und mit dem Benutzer aus Schritt 2 anmelden.

## Später: Neue Version einspielen

Wenn es auf GitHub Änderungen gibt (z. B. neue Funktionen), in einer **Bash**-Konsole:

```bash
cd ~/mein-projekt
```

```bash
git pull
```

```bash
.venv/bin/pip install -r requirements.txt
```

Danach unter **Web** auf **Reload** klicken.

## Wichtig

- **Datensicherung:** Alle Daten stecken in der Datei `mein-projekt/instance/erp.sqlite`. Unter
  **Files** kannst du sie herunterladen. Mach das regelmäßig.
- **Kostenloses Konto:** PythonAnywhere schaltet kostenlose Web-Apps nach einiger Zeit ab, wenn man
  sie nicht verlängert. Auf der **Web**-Seite steht, bis wann sie läuft, und daneben der Knopf zum
  Verlängern. PythonAnywhere schickt vorher auch eine E-Mail.
- **Passwort vergessen?** In einer Bash-Konsole:

  ```bash
  cd ~/mein-projekt && .venv/bin/flask --app erp passwort-aendern DEIN-BENUTZER
  ```

- **Weitere Benutzer** (z. B. für Mitarbeiter) legst du genauso mit `benutzer-anlegen` an.
