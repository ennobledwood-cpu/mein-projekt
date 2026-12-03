# Ennobled ERP / CRM

Eigenes ERP/CRM-Interface. Die App liegt in `public/` und wird bei jeder Änderung auf `main`
automatisch per SFTP auf Mittwald hochgeladen (`.github/workflows/deploy-mittwald.yml`).

## Einmalige Einrichtung

**1. In Mittwald mStudio**
- Im Projekt unter *Apps* eine **statische App** anlegen (oder eine bestehende nehmen) und ihr eine Domain/Subdomain zuweisen, z. B. `erp.deine-domain.at`.
- Den Installationspfad der App notieren (steht in den App-Details, z. B. `/html/erp`).
- Im Projekt unter *SSH/SFTP* (Reiter *SFTP-Benutzer*) einen **SFTP-Benutzer** mit Passwort anlegen.
- Hostname und Benutzername des SFTP-Zugangs notieren.

**2. In GitHub** – Repository → *Settings → Secrets and variables → Actions → New repository secret*:

| Name | Inhalt |
|---|---|
| `MITTWALD_HOST` | SFTP-Hostname aus mStudio (z. B. `ssh.xxxx.project.host`) |
| `MITTWALD_USER` | SFTP-Benutzername |
| `MITTWALD_PASSWORD` | SFTP-Passwort |
| `MITTWALD_PATH` | Installationspfad der App (z. B. `/html/erp`) |

**3. Starten** – Reiter *Actions → Auf Mittwald hochladen → Run workflow*. Danach läuft es bei jeder Änderung von selbst.
