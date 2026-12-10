<?php
declare(strict_types=1);
/**
 * Kundenansicht einer Kalkulation über den Kundenlink (ohne Anmeldung).
 * Zeigt nur diese eine Preisindikation; der Kunde kann wählen und das Angebot anfordern, fragen, Rückruf und Muster anfordern.
 */
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/data.php';
require __DIR__ . '/lib/kalkulation.php';
require __DIR__ . '/lib/projektkalkulation.php';
require __DIR__ . '/lib/kundenlink.php';
require __DIR__ . '/lib/zubehoer.php';

force_https();
header("Content-Security-Policy: default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; script-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow, noarchive, nosnippet');
header('Content-Type: text/html; charset=utf-8');

ensure_schema();
ensure_pk_schema();
ensure_klink_schema();
ensure_zubehoer_schema();

function h($s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}
function eur($n): string
{
    return '€ ' . number_format((float)$n, 2, ',', '.');
}
function zahl($n): string
{
    $s = number_format((float)$n, 1, ',', '.');
    return str_ends_with($s, ',0') ? substr($s, 0, -2) : $s;
}
function seite(string $titel, string $body, int $code = 200): never
{
    http_response_code($code);
    echo '<!DOCTYPE html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow">'
        . '<title>' . h($titel) . '</title><style>
        :root{--ink:#0a2540;--mut:#5b6b7c;--line:#dfe6ee;--sea:#1d6fa5;--pink:#ff5a87;--ok:#1f8a4c;--bg:#f4f7fa}
        *{box-sizing:border-box}body{margin:0;font:16px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;color:var(--ink);background:var(--bg)}
        .w{max-width:900px;margin:0 auto;padding:20px 16px 60px}.kopf{display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;align-items:flex-end;margin:6px 0 18px}
        .logo{font-size:22px;font-weight:700;letter-spacing:.02em}.sm{font-size:13px;color:var(--mut)}h1{font-size:26px;margin:6px 0 4px}h2{font-size:19px;margin:0 0 8px}
        .card{background:#fff;border:1px solid var(--line);border-radius:14px;padding:18px;margin-bottom:16px}
        .var img.hero{width:100%;height:200px;object-fit:cover;border-radius:10px;margin:4px 0 12px}
        table{width:100%;border-collapse:collapse;font-size:14px}td,th{padding:8px 4px;border-bottom:1px solid var(--line);text-align:left;vertical-align:top}th{font-size:12px;color:var(--mut);font-weight:600}
        .r{text-align:right;white-space:nowrap}.tot{text-align:right;font-size:18px;margin:10px 0 4px}.tot b{font-size:22px}
        .btn{display:inline-flex;align-items:center;justify-content:center;gap:6px;border:1px solid var(--line);background:#fff;color:var(--ink);border-radius:10px;padding:12px 16px;font:inherit;font-weight:600;cursor:pointer;min-height:48px;text-decoration:none}
        .btn.p{background:var(--pink);border-color:var(--pink);color:#fff}.btn.w100{width:100%}
        textarea,input[type=text],input[type=tel]{width:100%;font:inherit;padding:10px 12px;border:1px solid var(--line);border-radius:10px;background:#fbfcfd;margin:6px 0 10px}
        details{border-top:1px solid var(--line);padding-top:10px;margin-top:10px}summary{cursor:pointer;font-weight:600;padding:6px 0}
        .ok{background:#e7f6ec;border:1px solid #b6e2c4;color:#145c33;border-radius:12px;padding:14px 16px;margin-bottom:16px;font-weight:600}
        .err{background:#fde8ee;border:1px solid #f6b7c8;color:#8a1538;border-radius:12px;padding:14px 16px;margin-bottom:16px}
        .tag{display:inline-block;background:var(--ok);color:#fff;border-radius:999px;padding:2px 10px;font-size:13px;margin-left:6px}
        .aktionen{display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:12px}.hp{position:absolute;left:-9999px}
        label.chk{display:flex;gap:8px;align-items:center;margin:4px 0}
        @media print{.noprint{display:none}body{background:#fff}.card{border:0}}
        </style></head><body><div class="w">' . $body . '</div></body></html>';
    exit;
}

$token = (string)($_GET['t'] ?? '');
$link = klink_holen($token);
if (!$link) {
    seite('Link nicht mehr gültig', '<div class="card"><h1>Dieser Link ist nicht mehr gültig</h1><p>Der Link ist abgelaufen oder wurde ersetzt. Bitte melden Sie sich kurz bei Ihrem Ansprechpartner – wir schicken Ihnen gerne einen neuen.</p></div>', 404);
}
if (isset($_GET['zb'])) {
    zubehoer_bild_senden((int)$_GET['zb']); // Produktbild (nicht vertraulich), nur mit gültigem Link
}
$x = klink_daten($link);
if (!$x) {
    seite('In Bearbeitung', '<div class="card"><h1>Die Preisindikation wird gerade überarbeitet</h1><p>Bitte schauen Sie in Kürze wieder vorbei oder melden Sie sich bei uns.</p></div>');
}

$meldung = '';
$fehler = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    // Nur Formulare dieser Seite (gleicher Host), Spam-Falle muss leer bleiben
    $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    if (($origin !== '' && parse_url($origin, PHP_URL_HOST) . (parse_url($origin, PHP_URL_PORT) ? ':' . parse_url($origin, PHP_URL_PORT) : '') !== $host) || ($_POST['website'] ?? '') !== '') {
        http_response_code(403);
        exit;
    }
    try {
        $meldung = klink_aktion($link, $x, $_POST);
        header('Location: k.php?t=' . rawurlencode($token) . '&ok=' . rawurlencode((string)($_POST['art'] ?? '')), true, 303);
        exit;
    } catch (InputError $e) {
        $fehler = $e->getMessage();
    }
} else {
    if (!isset($_GET['ok'])) {
        klink_geoeffnet($link, $x);
    }
}
$link = klink_holen($token) ?? $link;
$danke = ['wahl' => 'Vielen Dank für Ihre Wahl! Wir erstellen Ihnen jetzt das verbindliche Angebot und melden uns in Kürze.',
    'frage' => 'Danke für Ihre Nachricht – wir melden uns so rasch wie möglich.', 'rueckruf' => 'Danke! Wir rufen Sie so bald wie möglich zurück.',
    'muster' => 'Danke! Ihre Muster sind bestellt und werden in den nächsten Tagen verschickt.', 'zurueck' => 'Ihre Auswahl ist zurückgenommen – Sie können jetzt neu wählen.', 'passt_nicht' => 'Danke für Ihre ehrliche Rückmeldung! Wir melden uns persönlich – vielleicht finden wir gemeinsam eine passende Lösung.'][(string)($_GET['ok'] ?? '')] ?? '';

$k = $x['k'];
$v = $x['v'];
$opt = klink_optionen($x);
$texte = texte_liste();
$sprache = (string)($x['kunde']['sprache'] ?? 'DE');
$konfig = $link['konfig'] ? (json_decode((string)$link['konfig'], true) ?: []) : [];
$kd = $x['kunde'];
$f = $x['firma'];
$bild = fn(string $code) => preg_match('/^[A-Z0-9-]+$/', $code) && is_file(__DIR__ . '/bilder/' . $code . '.jpg') ? 'bilder/' . $code . '.jpg' : '';
/** „ · Länge 4 m“ – wie in der Kundenansicht (Länge in mm, 0 = ohne feste Länge) */
function laenge_txt(array $hz): string
{
    $l = (float)($hz['laenge'] ?? 0);
    return $l > 0 ? ' · Länge ' . rtrim(rtrim(number_format($l / 1000, 2, ',', ''), '0'), ',') . ' m' : '';
}
$self = 'k.php?t=' . rawurlencode($token);
$hp = '<input class="hp" type="text" name="website" tabindex="-1" autocomplete="off" aria-hidden="true">';

$logo = is_file(__DIR__ . '/bilder/logo-' . (int)$k['firma_id'] . '.png') ? 'bilder/logo-' . (int)$k['firma_id'] . '.png' : '';
$html = '<div class="kopf"><div>' . ($logo ? '<img src="' . h($logo) . '" alt="' . h($f['name'] ?? '') . '" style="height:44px;max-width:300px;object-fit:contain;display:block;margin-bottom:6px">' : '<div class="logo">' . h($f['name'] ?? '') . '</div>') . '<div class="sm">' . h($f['adresse'] ?? '') . '</div></div>'
    . '<div class="sm" style="text-align:right">Preisindikation <b>' . h($k['nr']) . '/V' . (int)$v['nr'] . '</b><br>gültig bis ' . h(date('d.m.Y', strtotime((string)$link['gueltig_bis'])))
    . ($x['ansprechpartner'] ? '<br>Ihr Ansprechpartner: ' . h($x['ansprechpartner']) : '') . '</div></div>';
if ($danke) {
    $html .= '<div class="ok">✓ ' . h($danke) . '</div>';
}
if ($fehler) {
    $html .= '<div class="err">' . h($fehler) . '</div>';
}
$name = trim((string)($kd['firma'] ?? ''));
$html .= '<div class="card"><h1>Ihre Preisindikation' . ($x['projekt'] ? ' – ' . h($x['projekt']['name']) : '') . '</h1>'
    . '<p style="margin:4px 0 0">' . ($name !== '' ? 'Für ' . h($name) . '. ' : '') . 'Vielen Dank für Ihre Anfrage. '
    . ((string)($link['gewaehlt'] ?? '') !== '' ? 'Ihre Auswahl ist bei uns eingegangen – unten sehen Sie Ihre Zusammenstellung zum Ausdrucken.' : (count($x['varianten']) > 1 ? 'Wir haben ' . count($x['varianten']) . ' Varianten für Sie gerechnet – wählen Sie einfach die passende aus, dann erstellen wir Ihnen das verbindliche Angebot.' : 'Passt die Variante, fordern Sie mit einem Klick das verbindliche Angebot an.'))
    . '</p><p class="sm" style="margin:8px 0 0">Unverbindliche Preisindikation · alle Preise in Euro netto zzgl. MwSt. · Mengen in m² Brettmaß, Maße ca.</p></div>';

$gewaehlt = (string)($link['gewaehlt'] ?? '');
$gVar = $gewaehlt !== '' ? (array_values(array_filter($x['varianten'], fn($vv) => $vv['key'] === $gewaehlt))[0] ?? null) : null;
if ($gVar) {
    // Auswahl abgeschickt: nichts mehr änderbar – nur noch drucken oder „Auswahl zurücknehmen“ (solange noch kein Angebot erstellt ist)
    $va = $gVar;
    $kf = $konfig;
    $summe = (float)$va['summe'];
    $zeilen = '';
    foreach ($va['holz'] as $hz) {
        $pr = $kf['profile'][$hz['id']] ?? '';
        $alt = $pr ? (array_values(array_filter($opt['profile'][$va['key']][$hz['id']] ?? [], fn($a) => $a['profil'] === $pr))[0] ?? null) : null;
        if ($alt) {
            $summe += $alt['delta'];
        }
        $zeilen .= '<tr><td><b>' . h($hz['produkt'] ?? '') . '</b><div class="sm">Profil: ' . h($alt ? $alt['name'] : ($hz['profil_de'] ?? '')) . ' · ca. ' . ($hz['staerke'] ?? '') . '×' . ($hz['breite'] ?? '') . ' mm' . h(laenge_txt($hz)) . '</div></td><td class="r">' . zahl($hz['brett_m2'] ?? 0) . ' m²</td><td class="r">' . eur(($hz['summe'] ?? 0) + ($alt['delta'] ?? 0)) . '</td></tr>';
    }
    foreach ($va['inkl'] as $e) {
        $zeilen .= '<tr><td>' . h($e['name']) . '</td><td class="r">' . zahl($e['menge']) . ' ' . h($e['einheit']) . '</td><td class="r">' . eur($e['summe']) . '</td></tr>';
    }
    foreach ($va['opt'] as $e) {
        if (!in_array($e['id'], $kf['optionen'] ?? [], true)) {
            continue;
        }
        $summe += $e['summe'];
        $nm = trim(str_replace((string)($e['auswahl'] ?? ''), '', $e['name']), ' ·') . (($kf['auswahl'][$e['id']] ?? '') !== '' ? ' · ' . $kf['auswahl'][$e['id']] : '');
        $zeilen .= '<tr><td>' . h($nm) . '</td><td class="r">' . zahl($e['menge']) . ' ' . h($e['einheit']) . '</td><td class="r">' . eur($e['summe']) . '</td></tr>';
    }
    $angebot = ($x['v']['status'] ?? '') === 'angebot';
    $erste = '';
    foreach ($va['holz'] as $hz) {
        if ($erste === '' && ($b = $bild((string)($hz['familie'] ?? ''))) !== '') {
            $erste = $b;
        }
    }
    $html .= '<div class="card var" style="border:2px solid var(--ok)"><h2>✓ Ihre Auswahl <span class="sm" style="font-weight:400">– ' . h(date('d.m.Y H:i', strtotime((string)$link['gewaehlt_am']))) . '</span></h2>'
        . '<p style="margin:0 0 10px">' . h($va['name']) . ($angebot ? ' – <b>Ihr verbindliches Angebot ist in Arbeit.</b>' : ' – wir erstellen Ihnen jetzt das verbindliche Angebot.') . '</p>'
        . ($erste ? '<img class="hero" src="' . h($erste) . '" alt="">' : '')
        . '<table><thead><tr><th>Position</th><th class="r">Menge</th><th class="r">Gesamt</th></tr></thead><tbody>' . $zeilen
        . (($va['rabatt_summe'] ?? 0) > 0.004 ? '<tr><td colspan="3" class="sm">inkl. Ihr Rabatt' . ($va['rabatt_pct'] ? ' (' . zahl($va['rabatt_pct']) . ' %)' : '') . '</td></tr>' : '')
        . ($va['mengenrabatt'] ? '<tr><td>Mengenrabatt</td><td></td><td class="r">− ' . eur($va['mengenrabatt']) . '</td></tr>' : '')
        . ($va['sonderrabatt'] ? '<tr><td>Sonderrabatt</td><td></td><td class="r">− ' . eur($va['sonderrabatt']) . '</td></tr>' : '')
        . '<tr><td>' . ($va['liefer_art'] === 'lieferung' ? 'Lieferung (Schätzwert)' : 'Abholung ab Lager') . '</td><td></td><td class="r">' . ($va['liefer_art'] === 'lieferung' ? eur($va['lieferung']) : '–') . '</td></tr>'
        . '</tbody></table><div class="tot">Summe netto <b>' . eur($summe) . '</b><div class="sm">zuzüglich der gesetzlichen Mehrwertsteuer · unverbindliche Preisindikation</div></div>'
        . '<div class="noprint" style="display:flex;gap:10px;flex-wrap:wrap;margin-top:12px"><button type="button" class="btn p" onclick="window.print()">🖨 Auswahl drucken</button>'
        . ($angebot ? '<span class="sm" style="align-self:center">Änderungen? Bitte rufen Sie uns an oder schreiben Sie uns unten.</span>'
            : '<form method="post" action="' . h($self) . '" style="margin:0" onsubmit="return confirm(\'Auswahl zurücknehmen und neu wählen?\')">' . $hp . '<input type="hidden" name="art" value="zurueck"><button class="btn">↩ Auswahl zurücknehmen und neu starten</button></form>')
        . '</div></div>';
} else {
foreach ($x['varianten'] as $i => $va) {
    $erste = '';
    foreach ($va['holz'] as $hz) {
        if ($erste === '' && ($b = $bild((string)($hz['familie'] ?? ''))) !== '') {
            $erste = $b;
        }
    }
    $gew = (string)$link['gewaehlt'] === (string)$va['key'];
    $html .= '<div class="card var"' . ($gew ? ' style="border:2px solid var(--ok)"' : '') . '><h2>' . (count($x['varianten']) > 1 ? 'Variante ' . ($i + 1) . ': ' : '') . h($va['name'])
        . ($gew ? '<span class="tag">✓ Ihre Wahl</span>' : '') . '</h2>' . ($erste ? '<img class="hero" src="' . h($erste) . '" alt="">' : '')
        . (($t = produkt_text((string)($va['holz'][0]['familie'] ?? ''), $sprache, $texte)) !== '' ? '<p style="margin:0 0 10px">' . nl2br(h($t)) . '</p>' : '')
        . '<table><thead><tr><th>Beschreibung</th><th class="r">Menge</th><th class="r">Preis/m²</th><th class="r">Gesamt</th></tr></thead><tbody>';
    $mitRabatt = ($va['rabatt_summe'] ?? 0) > 0.004;
    foreach ($va['holz'] as $hz) {
        $pm = $mitRabatt ? ($hz['preis_vor'] ?? $hz['preis_m2'] ?? 0) : ($hz['preis_m2'] ?? 0);
        $sm = $mitRabatt ? ($hz['summe_vor'] ?? $hz['summe'] ?? 0) : ($hz['summe'] ?? 0);
        $html .= '<tr><td><b>' . h($hz['produkt'] ?? '') . '</b><div class="sm">' . h(trim(($hz['anwendung'] ? $hz['anwendung'] . ' · ' : '') . ($hz['profil_de'] ?? '') . ' · ca. ' . ($hz['staerke'] ?? '') . '×' . ($hz['breite'] ?? '') . ' mm' . laenge_txt($hz)))
            . (!empty($hz['sicht_m2']) ? ' · ca. ' . zahl($hz['sicht_m2']) . ' m² Sichtfläche' : '') . '</div></td><td class="r">' . zahl($hz['brett_m2'] ?? 0) . ' m²</td><td class="r">' . eur($pm) . '</td><td class="r">' . eur($sm) . '</td></tr>';
    }
    if ($mitRabatt) {
        $html .= '<tr><td><b>Ihr Rabatt' . ($va['rabatt_pct'] ? ' (' . zahl($va['rabatt_pct']) . ' %)' : '') . '</b></td><td></td><td></td><td class="r"><b>− ' . eur($va['rabatt_summe']) . '</b></td></tr>';
    }
    if ($va['mengenrabatt']) {
        $html .= '<tr><td>Mengenrabatt</td><td></td><td></td><td class="r">− ' . eur($va['mengenrabatt']) . '</td></tr>';
    }
    if ($va['zuschlag_erlassen']) {
        $html .= '<tr><td>Mindermengenzuschlag <s>' . eur($va['zuschlag_erlassen']) . '</s> – entfällt für Sie</td><td></td><td></td><td class="r">–</td></tr>';
    }
    foreach ($va['inkl'] as $e) {
        $html .= '<tr><td>' . h($e['name']) . '</td><td class="r">' . zahl($e['menge']) . ' ' . h($e['einheit']) . '</td><td class="r">' . eur($e['preis']) . '</td><td class="r">' . eur($e['summe']) . '</td></tr>';
    }
    if ($va['sonderrabatt']) {
        $html .= '<tr><td>Sonderrabatt</td><td></td><td></td><td class="r">− ' . eur($va['sonderrabatt']) . '</td></tr>';
    }
    $html .= '<tr><td>' . ($va['liefer_art'] === 'lieferung' ? 'Lieferung (Schätzwert)' : 'Abholung ab Lager') . '</td><td></td><td></td><td class="r">' . ($va['liefer_art'] === 'lieferung' ? eur($va['lieferung']) : '–') . '</td></tr>';
    $html .= '</tbody></table>';
    $kf = ($konfig['variante'] ?? '') === $va['key'] ? $konfig : [];
    $form = '';
    foreach ($va['holz'] as $hz) {
        $alts = $opt['profile'][$va['key']][$hz['id']] ?? [];
        if (!$alts) {
            continue;
        }
        $form .= '<label style="display:block;margin:10px 0 4px;font-weight:600">Profil – ' . h($hz['produkt'] ?? '') . '</label><select name="prof[' . h($va['key']) . '][' . h($hz['id']) . ']" data-delta style="width:100%;font:inherit;padding:10px;border:1px solid var(--line);border-radius:10px">'
            . '<option value="" data-d="0">' . h($hz['profil_de'] ?? '') . ' (wie gerechnet)</option>';
        foreach ($alts as $a) {
            $form .= '<option value="' . h($a['profil']) . '" data-d="' . $a['delta'] . '"' . (($kf['profile'][$hz['id']] ?? '') === $a['profil'] ? ' selected' : '') . '>' . h($a['name']) . ' (' . ($a['delta'] >= 0 ? '+ ' : '− ') . eur(abs($a['delta'])) . ')</option>';
        }
        $form .= '</select>';
    }
    foreach ($va['opt'] as $e) {
        $z = $opt['zubehoer'][(int)($e['zb'] ?? 0)] ?? null;
        $an = in_array($e['id'], $kf['optionen'] ?? [], true);
        $basisName = trim(str_replace((string)($e['auswahl'] ?? ''), '', $e['name']), ' ·');
        $form .= '<div style="border:1px solid var(--line);border-radius:10px;padding:10px 12px;margin-top:10px;display:flex;gap:12px;align-items:flex-start">'
            . ($z && $z['bild'] ? '<img src="' . h($self) . '&amp;zb=' . (int)$z['id'] . '" alt="" style="width:64px;height:64px;object-fit:contain;border-radius:6px;background:#fff;flex:none">' : '')
            . '<div style="flex:1"><label class="chk" style="font-weight:600"><input type="checkbox" name="opt[' . h($va['key']) . '][]" value="' . h($e['id']) . '" data-sum="' . $e['summe'] . '"' . ($an ? ' checked' : '') . '> Dazunehmen: ' . h($basisName) . '</label>'
            . '<div class="sm">' . zahl($e['menge']) . ' ' . h($e['einheit']) . ' × ' . eur($e['preis']) . ' = <b>' . eur($e['summe']) . '</b></div>';
        if ($z) {
            $zt = trim((string)($texte['zb:' . $z['id']][strtoupper($sprache)] ?? $texte['zb:' . $z['id']]['DE'] ?? ''));
            if ($zt !== '') {
                $form .= '<div class="sm" style="margin-top:4px">' . nl2br(h($zt)) . '</div>';
            }
            $vorher = array_map('trim', explode('·', (string)($kf['auswahl'][$e['id']] ?? $e['auswahl'] ?? '')));
            foreach (['farbe' => ['farben', 'Farbe'], 'groesse' => ['groessen', 'Länge']] as $f => [$liste, $lab]) {
                if (!$z[$liste]) {
                    continue;
                }
                $form .= '<label class="sm" style="display:inline-flex;gap:6px;align-items:center;margin:6px 12px 0 0">' . $lab . ' <select name="' . $f . '[' . h($va['key']) . '][' . h($e['id']) . ']" style="font:inherit;padding:6px 8px;border:1px solid var(--line);border-radius:8px">';
                foreach ($z[$liste] as $w) {
                    $form .= '<option' . (in_array($w, $vorher, true) ? ' selected' : '') . '>' . h($w) . '</option>';
                }
                $form .= '</select></label>';
            }
        }
        $form .= '</div></div>';
    }
    $html .= '<div class="tot">Summe netto <b data-total="' . $va['summe'] . '">' . eur($va['summe']) . '</b></div>';
    $html .= '<form method="post" action="' . h($self) . '" class="noprint" data-var>' . $hp . '<input type="hidden" name="art" value="wahl"><input type="hidden" name="variante" value="' . h($va['key']) . '">'
        . ($form !== '' ? '<div style="margin:6px 0 4px"><b>Ihre Zusammenstellung</b> <span class="sm">– Profil und Zubehör können Sie hier anpassen, die Summe rechnet mit.</span></div>' . $form : '')
        . '<details' . ($gew ? '' : '') . '><summary>' . ($gew ? 'Nochmals wählen / Nachricht dazu' : 'Anmerkung hinzufügen (optional)') . '</summary><textarea name="text" rows="2" placeholder="z. B. gewünschter Liefertermin, Fragen zur Montage …"></textarea></details>'
        . '<button class="btn p w100" style="margin-top:10px">✓ Diese Variante wählen &amp; verbindliches Angebot anfordern</button></form></div>';
}

}
$prodWahl = '';
foreach ($x['varianten'] as $va) {
    $prodWahl .= '<label class="chk"><input type="checkbox" name="mv[]" value="' . h($va['key']) . '"' . (count($x['varianten']) === 1 ? ' checked' : '') . '> ' . h($va['name']) . '</label>';
}
$adr = trim(implode("\n", array_filter([$kd['firma'] ?? '', $kd['adresse'] ?? '', trim(($kd['plz'] ?? '') . ' ' . ($kd['ort'] ?? ''))])));
if ($gewaehlt === '') {
    $html .= '<div class="card noprint"><h2>🤔 Passt noch nicht ganz?</h2><p class="sm" style="margin:0 0 8px">Sagen Sie uns kurz, was nicht passt – wir melden uns persönlich und suchen eine Lösung.</p>'
        . '<form method="post" action="' . h($self) . '">' . $hp . '<input type="hidden" name="art" value="passt_nicht">'
        . implode('', array_map(fn($g) => '<label class="chk"><input type="radio" name="grund" value="' . $g[0] . '" required> ' . h($g[1]) . '</label>',
            [['preis', 'Preis ist höher als erwartet'], ['termin', 'Projekt verschiebt sich'], ['material', 'anderes Material / anderes Aussehen gewünscht'], ['fragen', 'habe noch Fragen'], ['anbieter', 'anderer Anbieter'], ['sonstiges', 'Sonstiges']]))
        . '<textarea name="text" rows="2" placeholder="Möchten Sie uns noch etwas mitteilen? (optional)"></textarea><button class="btn w100">Rückmeldung senden</button></form></div>';
}
$html .= '<div class="aktionen noprint">'
    . '<div class="card"><h2>❓ Frage stellen</h2><form method="post" action="' . h($self) . '">' . $hp . '<input type="hidden" name="art" value="frage"><textarea name="text" rows="3" required placeholder="Ihre Frage an uns"></textarea><button class="btn w100">Nachricht senden</button></form></div>'
    . '<div class="card"><h2>📞 Rückruf</h2><form method="post" action="' . h($self) . '">' . $hp . '<input type="hidden" name="art" value="rueckruf"><input type="tel" name="tel" placeholder="Telefon (falls andere Nummer)"><input type="text" name="text" placeholder="Wann passt es am besten? (optional)"><button class="btn w100">Bitte um Rückruf</button></form></div>'
    . '<div class="card"><h2>📦 Weitere Muster anfordern</h2><p class="sm" style="margin:0 0 6px">Kostenlos – wir schicken sie an die Adresse unten.</p><form method="post" action="' . h($self) . '">' . $hp . '<input type="hidden" name="art" value="muster">' . $prodWahl
    . '<textarea name="adresse" rows="3" placeholder="Lieferadresse">' . h($adr) . '</textarea><button class="btn w100">Weitere Muster anfordern</button></form></div></div>';
$html .= '<p class="sm" style="margin-top:18px">Diese Preisindikation ist unverbindlich und kein Angebot. Bitte geben Sie bei Rückfragen die Nummer <b>' . h($k['nr']) . '</b> an.</p>';

$html .= '<script>document.querySelectorAll(".var").forEach(function(c){var f=c.querySelector("form[data-var]"),t=c.querySelector("[data-total]");if(!f||!t)return;var b=parseFloat(t.dataset.total);
 function r(){var s=b;f.querySelectorAll("select[data-delta]").forEach(function(x){var o=x.options[x.selectedIndex];s+=parseFloat(o.dataset.d||0)});f.querySelectorAll("input[data-sum]").forEach(function(x){if(x.checked)s+=parseFloat(x.dataset.sum)});
 var p=s.toFixed(2).split(".");t.textContent="€ "+p[0].replace(/\B(?=(\d{3})+(?!\d))/g,".")+","+p[1]}f.addEventListener("change",r);r()});</script>';
seite('Preisindikation ' . $k['nr'], $html);
