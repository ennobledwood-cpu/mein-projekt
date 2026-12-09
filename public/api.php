<?php
declare(strict_types=1);
/** JSON-Schnittstelle fuer das Interface. Nur fuer angemeldete Benutzer. */

require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/data.php';
require __DIR__ . '/lib/kalkulation.php';
require __DIR__ . '/lib/shop.php';
require __DIR__ . '/lib/projektkalkulation.php';
require __DIR__ . '/lib/kundenlink.php';
require __DIR__ . '/lib/zubehoer.php';
require __DIR__ . '/lib/unterlagen.php';

boot();

function out(mixed $data, int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

$user = current_user();
if (!$user) {
    out(['error' => 'Nicht angemeldet.', 'login' => true], 401);
}
if ((int)$user['must_change'] === 1) {
    out(['error' => 'Bitte zuerst ein eigenes Passwort festlegen.', 'login' => true], 403);
}

ensure_kalk_schema();
ensure_schema();
ensure_pk_schema();
ensure_klink_schema();
ensure_zubehoer_schema();
ensure_unterlagen_schema();
daily_backup();

$a = (string)($_GET['a'] ?? '');
$uid = (int)$user['id'];
$gf = $user['role'] === 'admin'; // Geschaeftsfuehrung: sieht EK, Faktoren, DB (SEC-02)

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if ($a === 'all') {
        eingang_pruefen();
        klink_erinnerungen();
        out(load_all($gf, $uid) + ['kalks' => pk_liste(), 'klinks' => klink_liste(), 'zubehoer' => zubehoer_liste($gf), 'texte' => texte_liste(), 'unterlagen' => unterlagen_liste()]);
    }
    if ($a === 'katalog') {
        out(katalog($gf));
    }
    if ($a === 'verkaufsliste') {
        out(verkaufsliste($gf, (string)($_GET['gruppe'] ?? 'Privat'), (float)($_GET['prov'] ?? 0), !empty($_GET['skonto'])));
    }
    if ($a === 'preislisten' || $a === 'preisliste' || $a === 'preisverlauf') {
        if (!$gf) {
            out(['error' => 'Nur für die Geschäftsführung.'], 403);
        }
        if ($a === 'preisverlauf') {
            out(preisverlauf((string)($_GET['holz'] ?? ''), (string)($_GET['ausf'] ?? '')));
        }
        out($a === 'preislisten' ? preislisten() : liste_zeilen((int)($_GET['id'] ?? 0)));
    }
    if ($a === 'settings') {
        out(load_settings() ?? new stdClass());
    }
    if ($a === 'plz') {
        out(['orte' => plz_orte((string)($_GET['land'] ?? 'AT'), (string)($_GET['plz'] ?? ''))]);
    }
    if ($a === 'plz_stand') {
        out(plz_stand());
    }
    if ($a === 'unterlage') {
        unterlage_senden((int)($_GET['id'] ?? 0));
    }
    if ($a === 'zb_bild') {
        zubehoer_bild_senden((int)($_GET['id'] ?? 0));
    }
    if ($a === 'file') {
        send_file((int)($_GET['id'] ?? 0));
    }
    if ($a === 'chat_users') {
        out(chat_users());
    }
    if ($a === 'chat_status') {
        out(['me' => $uid, 'kanaele' => chat_status($uid), 'eingang' => eingang_kurz()]);
    }
    if ($a === 'testdaten_info') {
        out($gf ? testdaten_info() : ['erlaubt' => false, 'anzahl' => []]);
    }
    if ($a === 'shop') {
        out(shop_daten());
    }
    if ($a === 'shop_config') {
        out(shop_config());
    }
    if ($a === 'chat_info') {
        try {
            out(chat_info((string)($_GET['k'] ?? ''), $uid));
        } catch (InputError $e) {
            out(['error' => $e->getMessage()], 403);
        }
    }
    if ($a === 'chat') {
        try {
            out(chat_lesen((string)($_GET['k'] ?? ''), $uid, (int)($_GET['since'] ?? 0), !empty($_GET['ganz'])));
        } catch (InputError $e) {
            out(['error' => $e->getMessage()], 403);
        }
    }
    out(['error' => 'Unbekannte Aktion.'], 404);
}

// Schreibzugriffe: nur mit gueltigem CSRF-Token und von derselben Seite
$token = (string)($_SERVER['HTTP_X_CSRF'] ?? '');
if ($token === '' || !hash_equals(csrf_token(), $token)) {
    out(['error' => 'Sitzung abgelaufen. Bitte Seite neu laden.', 'login' => true], 403);
}

try {
    switch ($a) {
        case 'save':
            $in = json_decode((string)file_get_contents('php://input'), true);
            if (!is_array($in)) {
                out(['error' => 'Ungültige Daten.'], 400);
            }
            $id = save_record((string)($_GET['t'] ?? ''), $in, $uid, $gf);
            out(['id' => $id]);
        case 'delete':
            delete_record((string)($_GET['t'] ?? ''), (int)($_GET['id'] ?? 0), $uid);
            out(['ok' => true]);
        case 'settings':
            if ($user['role'] !== 'admin') {
                out(['error' => 'Nur Administratoren können Einstellungen ändern.'], 403);
            }
            save_settings((string)file_get_contents('php://input'), $uid);
            out(['ok' => true]);
        case 'pk_calc':
            $in = json_decode((string)file_get_contents('php://input'), true);
            out(pk_rechnen(is_array($in) ? $in : [], $gf));
        case 'pk_neu':
        case 'pk_save':
        case 'pk_version':
        case 'pk_freigabe':
        case 'pk_entscheid':
        case 'pk_versendet':
        case 'pk_angebot':
        case 'klink_neu':
        case 'klink_sperren':
        case 'pk_loeschen':
            $in = json_decode((string)file_get_contents('php://input'), true) ?: [];
            out(match ($a) {
                'pk_neu' => pk_neu($in, $uid),
                'pk_save' => pk_speichern($in, $uid),
                'pk_version' => pk_neue_version((int)($in['id'] ?? 0), $uid),
                'pk_freigabe' => pk_freigabe_anfragen($in, $uid),
                'pk_entscheid' => pk_entscheiden($in, $uid),
                'pk_versendet' => pk_versendet($in, $uid),
                'pk_angebot' => pk_angebot($in, $uid),
                'klink_neu' => klink_neu($in, $uid),
                'klink_sperren' => klink_sperren((int)($in['id'] ?? 0), $uid),
                'pk_loeschen' => pk_loeschen((int)($in['id'] ?? 0), $uid),
            });
        case 'calc':
            $in = json_decode((string)file_get_contents('php://input'), true);
            out(kalkulieren(is_array($in) ? $in : [], $gf));
        case 'margen_save':
            if (!$gf) {
                out(['error' => 'Nur die Geschäftsführung darf Margen ändern.'], 403);
            }
            out(margen_save(json_decode((string)file_get_contents('php://input'), true) ?: [], $uid));
        case 'familie_save':
            if (!$gf) {
                out(['error' => 'Nur die Geschäftsführung darf den Produktstamm ändern.'], 403);
            }
            familie_save(json_decode((string)file_get_contents('php://input'), true) ?: [], $uid);
            out(['ok' => true]);
        case 'preise_import':
        case 'preis_save':
        case 'preis_delete':
        case 'preisliste_entwurf':
        case 'preisliste_freigeben':
        case 'preisliste_verwerfen':
            if (!$gf) {
                out(['error' => 'Nur die Geschäftsführung darf Einkaufspreise bearbeiten.'], 403);
            }
            if ($a === 'preise_import') {
                out(preise_import((string)file_get_contents('php://input'), $uid));
            }
            if ($a === 'preisliste_entwurf') {
                out(liste_info(entwurf_holen($uid)));
            }
            if ($a === 'preisliste_freigeben') {
                out(liste_freigeben(json_decode((string)file_get_contents('php://input'), true) ?: [], $uid));
            }
            if ($a === 'preisliste_verwerfen') {
                $e = liste_entwurf();
                if ($e) {
                    db()->prepare('DELETE FROM preise WHERE liste_id = ?')->execute([(int)$e['id']]);
                    db()->prepare('DELETE FROM preislisten WHERE id = ?')->execute([(int)$e['id']]);
                    audit($uid, 'preisliste_verworfen', (string)$e['nr']);
                }
                out(['ok' => true]);
            }
            $e = entwurf_holen($uid);
            if ($a === 'preis_delete') {
                // Ausführung aus dem Entwurf nehmen (= in der neuen Liste nicht mehr verfügbar)
                $st = db()->prepare('SELECT * FROM preise WHERE id = ?');
                $st->execute([(int)($_GET['id'] ?? 0)]);
                $r = $st->fetch();
                if ($r) {
                    db()->prepare('DELETE FROM preise WHERE liste_id = ? AND holz = ? AND profil = ? AND seite = ? AND ausfuehrung = ? AND breite = ? AND staerke = ?')
                        ->execute([(int)$e['id'], $r['holz'], $r['profil'], $r['seite'], $r['ausfuehrung'], $r['breite'], $r['staerke']]);
                }
                audit($uid, 'preis_delete', (string)(int)($_GET['id'] ?? 0));
                out(['ok' => true, 'entwurf' => (int)$e['nr']]);
            }
            $in = json_decode((string)file_get_contents('php://input'), true) ?: [];
            $ek = (float)str_replace(',', '.', (string)($in['ek_lfm'] ?? ''));
            if ($ek <= 0 || !isset(PROFILE[$in['profil'] ?? '']) || !in_array($in['seite'] ?? '', ['3S', '4S'], true)
                || !in_array($in['ausfuehrung'] ?? '', AUSFUEHRUNGEN, true) || trim((string)($in['holz'] ?? '')) === ''
                || (int)($in['breite'] ?? 0) <= 0 || (int)($in['staerke'] ?? 0) <= 0) {
                out(['error' => 'Bitte alle Felder richtig ausfüllen (Preis größer 0).'], 422);
            }
            entwurf_preis($e, trim((string)$in['holz']), (string)$in['profil'], (string)$in['seite'], (string)$in['ausfuehrung'], (int)$in['breite'],
                (int)$in['staerke'], $ek, 'manuell', $uid);
            audit($uid, 'preis_save', 'Entwurf ' . $e['nr']);
            out(['ok' => true, 'entwurf' => (int)$e['nr']]);
        case 'plz_import':
            if (!$gf) {
                out(['error' => 'Nur die Geschäftsführung darf das PLZ-Verzeichnis ändern.'], 403);
            }
            out(plz_import((string)($_GET['land'] ?? ''), (string)file_get_contents('php://input'), $uid));
        case 'zubehoer_save':
        case 'texte_save':
            if (!$gf) {
                out(['error' => 'Nur für die Geschäftsführung.'], 403);
            }
            $in = json_decode((string)file_get_contents('php://input'), true) ?: [];
            out($a === 'zubehoer_save' ? zubehoer_speichern($in, $uid) : texte_speichern($in, $uid));
        case 'unterlage_upload':
        case 'unterlage_entfernen':
            if (!$gf) {
                out(['error' => 'Unterlagen hochladen und entfernen darf nur die Geschäftsführung.'], 403);
            }
            if ($a === 'unterlage_upload') {
                out(unterlage_upload($_POST, $_FILES['file'] ?? [], $uid));
            }
            $in = json_decode((string)file_get_contents('php://input'), true) ?: [];
            out(unterlage_entfernen((int)($in['id'] ?? 0), $uid));
        case 'zubehoer_bild':
            if (!$gf) {
                out(['error' => 'Nur für die Geschäftsführung.'], 403);
            }
            out(zubehoer_bild_upload((int)($_POST['id'] ?? 0), $_FILES['file'] ?? [], $uid));
        case 'upload':
            out(store_upload((string)($_POST['entity'] ?? ''), (int)($_POST['entity_id'] ?? 0), $_FILES['file'] ?? [], $uid, (string)($_POST['art'] ?? '')));
        case 'testdaten_loeschen':
            if (!$gf) {
                out(['error' => 'Nur der Administrator darf Testdaten löschen.'], 403);
            }
            $in = json_decode((string)file_get_contents('php://input'), true) ?: [];
            out(testdaten_loeschen((string)($in['bestaetigung'] ?? ''), $uid));
        case 'shop_sync':
            out(shop_sync($uid));
        case 'shop_status':
            $in = json_decode((string)file_get_contents('php://input'), true) ?: [];
            out(shop_status_setzen((int)($in['id'] ?? 0), (string)($in['spalte'] ?? ''), $uid));
        case 'shop_config_save':
            if (!$gf) {
                out(['error' => 'Nur die Geschäftsführung darf die Shop-Anbindung einstellen.'], 403);
            }
            out(shop_config_save(json_decode((string)file_get_contents('php://input'), true) ?: [], $uid));
        case 'eingang_uebernehmen':
            $in = json_decode((string)file_get_contents('php://input'), true) ?: [];
            out(eingang_uebernehmen((int)($in['id'] ?? 0), (string)($in['wer'] ?? ''), $uid));
        case 'eingang_angelegt':
            $in = json_decode((string)file_get_contents('php://input'), true) ?: [];
            out(eingang_angelegt((int)($in['id'] ?? 0), (int)($in['deal'] ?? 0), $uid, (string)($in['wer'] ?? '')));
        case 'eingang_erledigt':
            $in = json_decode((string)file_get_contents('php://input'), true) ?: [];
            out(eingang_erledigt((int)($in['id'] ?? 0), (string)($in['art'] ?? ''), (string)($in['wer'] ?? ''), (int)($in['deal'] ?? 0), (int)($in['aufgabe'] ?? 0), (string)($in['grund'] ?? ''), $uid));
        case 'chat_neu':
            out(chat_neu(json_decode((string)file_get_contents('php://input'), true) ?: [], $uid));
        case 'chat_mitglieder':
            out(chat_mitglieder_setzen(json_decode((string)file_get_contents('php://input'), true) ?: [], $uid));
        case 'chat_send':
            out(chat_senden(json_decode((string)file_get_contents('php://input'), true) ?: [], $uid));
        case 'geocode':
            out(geocode_projekt((int)($_GET['id'] ?? 0)));
        case 'datei_art':
            $in = json_decode((string)file_get_contents('php://input'), true) ?: [];
            if (!in_array($in['art'] ?? '', DATEI_ARTEN, true)) {
                out(['error' => 'Ungültige Art.'], 422);
            }
            db()->prepare('UPDATE dateien SET art = ? WHERE id = ? AND deleted_at IS NULL')->execute([$in['art'], (int)($in['id'] ?? 0)]);
            out(['ok' => true]);
        default:
            out(['error' => 'Unbekannte Aktion.'], 404);
    }
} catch (InputError $e) {
    out(['error' => $e->getMessage()], 422);
} catch (Throwable $e) {
    error_log('ERP-Fehler: ' . $e->getMessage());
    out(['error' => 'Interner Fehler. Bitte erneut versuchen.'], 500);
}
