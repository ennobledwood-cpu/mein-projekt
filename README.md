# Ennobled ERP / CRM

Eigenes ERP/CRM-Interface. Die App liegt in `public/` und wird bei jeder Änderung auf `main`
automatisch per SFTP auf Mittwald hochgeladen (`.github/workflows/deploy-mittwald.yml`).

## Einmalige Einrichtung

Server, Benutzer und Zielordner stehen direkt in `.github/workflows/deploy-mittwald.yml`
(`p717723.webspaceconfig.de`, `p717723`, `/html/erp`). Nur das Passwort ist geheim:

1. GitHub → *Settings → Secrets and variables → Actions → New repository secret*
   Name: `MITTWALD_PASSWORD`, Wert: das FTP/SSH-Passwort aus dem Mittwald-Agenturlogin.
2. *Actions → Auf Mittwald hochladen → Run workflow*.

Test-Adresse: http://p717723.mittwaldserver.info/erp/
