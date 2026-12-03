<?php
declare(strict_types=1);
/**
 * Onlineshop (WooCommerce) – Bestellungen und Produkte ins ERP holen.
 *
 * WooCommerce bleibt führend (auch für die Bezahlung). Das ERP liest über die REST-API
 * (/wp-json/wc/v3) und bekommt Änderungen sofort per Webhook (shop_webhook.php).
 * Zugangsdaten (Consumer Key/Secret, Webhook-Secret) liegen in der Tabelle `geheim`
 * und werden nie an den Browser ausgeliefert.
 *
 * Spalten im ERP (entschieden 04.12.2026):
 *   1 eingegangen  – noch nicht bezahlt (Bezahlung ausstehend / Wartestellung ohne Zahlung)
 *   2 bezahlt      – WooCommerce „In Bearbeitung“: an die Spedition melden (Aufgabe Logistik)
 *   3 spedition    – WooCommerce „In Wartestellung“ + bezahlt: Spedition hat das Mail, noch nicht übernommen
 *   4 fertig       – WooCommerce „Abgeschlossen“: von der Spedition übernommen
 *   zu             – storniert, erstattet, fehlgeschlagen
 */

const SHOP_FIRMA = 1; // ENNOBLED GmbH – derzeit nur dieser Shop

function shop_schema(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS geheim (k TEXT PRIMARY KEY, v TEXT NOT NULL, updated_at TEXT, updated_by INTEGER)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS shop_bestellungen (
        id INTEGER PRIMARY KEY,                 -- Bestell-ID in WooCommerce
        firma_id INTEGER NOT NULL DEFAULT 1,
        nr TEXT NOT NULL, status TEXT NOT NULL, bezahlt_am TEXT, erstellt TEXT, geaendert TEXT,
        summe REAL NOT NULL DEFAULT 0, versand REAL NOT NULL DEFAULT 0, waehrung TEXT NOT NULL DEFAULT 'EUR',
        name TEXT NOT NULL DEFAULT '', email TEXT NOT NULL DEFAULT '', tel TEXT NOT NULL DEFAULT '',
        zahlungsart TEXT NOT NULL DEFAULT '', quelle TEXT NOT NULL DEFAULT '',
        daten TEXT NOT NULL DEFAULT '{}',       -- Adressen, Positionen, Notiz (JSON)
        kunde_id INTEGER, aufgabe_id INTEGER, beispiel INTEGER NOT NULL DEFAULT 0,
        synced_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS shop_produkte (
        id INTEGER PRIMARY KEY, firma_id INTEGER NOT NULL DEFAULT 1, name TEXT NOT NULL, sku TEXT NOT NULL DEFAULT '',
        preis REAL, lager INTEGER, lager_status TEXT NOT NULL DEFAULT '', aktiv INTEGER NOT NULL DEFAULT 1, bild TEXT NOT NULL DEFAULT '',
        beispiel INTEGER NOT NULL DEFAULT 0, synced_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
}

function geheim_get(string $k): string
{
    $st = db()->prepare('SELECT v FROM geheim WHERE k = ?');
    $st->execute([$k]);
    return (string)($st->fetchColumn() ?: '');
}

function geheim_set(string $k, string $v, int $uid): void
{
    db()->prepare('INSERT INTO geheim (k, v, updated_at, updated_by) VALUES (?, ?, CURRENT_TIMESTAMP, ?)
        ON CONFLICT(k) DO UPDATE SET v = excluded.v, updated_at = CURRENT_TIMESTAMP, updated_by = excluded.updated_by')->execute([$k, $v, $uid]);
}

/** Was der Browser über die Anbindung wissen darf – nie die Schlüssel selbst */
function shop_config(): array
{
    shop_schema(db());
    $url = geheim_get('shop_url');
    $wh = geheim_get('shop_webhook_secret');
    return ['url' => $url, 'verbunden' => $url !== '' && geheim_get('shop_ck') !== '' && geheim_get('shop_cs') !== '',
        'letzte_sync' => geheim_get('shop_letzte_sync'), 'fehler' => geheim_get('shop_fehler'), 'webhook' => $wh !== ''];
}

function shop_config_save(array $in, int $uid): array
{
    shop_schema(db());
    $url = rtrim(trim((string)($in['url'] ?? '')), '/');
    if ($url !== '' && !preg_match('#^https://[a-z0-9.-]+(/[\w./-]*)?$#i', $url)) {
        throw new InputError('Bitte die Shop-Adresse mit https:// eingeben, z. B. https://shop.ennobled.at');
    }
    geheim_set('shop_url', $url, $uid);
    foreach (['ck' => 'shop_ck', 'cs' => 'shop_cs'] as $f => $k) {
        $v = trim((string)($in[$f] ?? ''));
        if ($v !== '') { // leer = unverändert lassen
            if (!preg_match('/^c[ks]_[a-f0-9]{20,64}$/i', $v)) {
                throw new InputError('Der Schlüssel sieht nicht wie ein WooCommerce-Schlüssel aus (ck_… bzw. cs_…).');
            }
            geheim_set($k, $v, $uid);
        }
    }
    $neu = null;
    if (geheim_get('shop_webhook_secret') === '' || !empty($in['webhook_neu'])) {
        $neu = bin2hex(random_bytes(24));
        geheim_set('shop_webhook_secret', $neu, $uid);
    }
    audit($uid, 'shop_config', $url);
    return shop_config() + ['webhook_secret_neu' => $neu];
}

/** Anfrage an die WooCommerce-REST-API */
function woo(string $method, string $pfad, array $query = [], ?array $body = null): array
{
    $url = geheim_get('shop_url');
    $ck = geheim_get('shop_ck');
    $cs = geheim_get('shop_cs');
    if ($url === '' || $ck === '' || $cs === '') {
        throw new InputError('Der Onlineshop ist noch nicht verbunden (Einstellungen → Onlineshop).');
    }
    $ziel = $url . '/wp-json/wc/v3/' . ltrim($pfad, '/') . ($query ? '?' . http_build_query($query) : '');
    $ch = curl_init($ziel);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25, CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_USERPWD => $ck . ':' . $cs, CURLOPT_HTTPAUTH => CURLAUTH_BASIC, CURLOPT_USERAGENT => 'BRM-ERP/1.0',
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json']]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    }
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($raw === false) {
        throw new InputError('Shop nicht erreichbar: ' . $err);
    }
    $j = json_decode((string)$raw, true);
    if ($code >= 400 || !is_array($j)) {
        $msg = is_array($j) ? (string)($j['message'] ?? '') : '';
        throw new InputError($code === 401 ? 'Shop lehnt den Schlüssel ab (Zugriff verweigert) – Schlüssel und Rechte prüfen.' : "Shop-Fehler $code" . ($msg ? ": $msg" : ''));
    }
    return $j;
}

/** In welche Spalte gehört die Bestellung? Entscheidend ist das Zahlungsdatum, nicht nur der Status */
function shop_spalte(string $status, ?string $bezahlt): string
{
    if (in_array($status, ['cancelled', 'refunded', 'failed', 'trash', 'checkout-draft'], true)) {
        return 'zu';
    }
    if ($status === 'completed') {
        return 'fertig';
    }
    if (!$bezahlt) {
        return 'eingegangen'; // pending, on-hold ohne Zahlung (Überweisung/Vorkasse)
    }
    return $status === 'on-hold' ? 'spedition' : 'bezahlt';
}

/** Eine Bestellung aus WooCommerce speichern; legt Kontakt und Logistik-Aufgabe an */
function shop_bestellung_speichern(array $o, int $uid = 0): void
{
    $pdo = db();
    $b = $o['billing'] ?? [];
    $s = $o['shipping'] ?? [];
    $name = trim(($b['first_name'] ?? '') . ' ' . ($b['last_name'] ?? ''));
    $quelle = '';
    foreach ((array)($o['meta_data'] ?? []) as $m) {
        if (in_array($m['key'] ?? '', ['_wc_order_attribution_utm_source', '_wc_order_attribution_source_type'], true) && $quelle === '') {
            $quelle = (string)$m['value'];
        }
    }
    $pos = array_map(fn($l) => ['name' => (string)($l['name'] ?? ''), 'sku' => (string)($l['sku'] ?? ''), 'menge' => (float)($l['quantity'] ?? 0),
        'preis' => (float)($l['price'] ?? 0), 'summe' => (float)($l['total'] ?? 0) + (float)($l['total_tax'] ?? 0), 'steuer' => (float)($l['total_tax'] ?? 0),
        'produkt_id' => (int)($l['product_id'] ?? 0)], (array)($o['line_items'] ?? []));
    $daten = ['rechnung' => $b, 'lieferung' => $s, 'positionen' => $pos, 'notiz' => (string)($o['customer_note'] ?? ''),
        'transaktion' => (string)($o['transaction_id'] ?? ''), 'steuer' => (float)($o['total_tax'] ?? 0), 'link' => (string)(geheim_get('shop_url') . '/wp-admin/post.php?post=' . (int)$o['id'] . '&action=edit')];
    $bezahlt = $o['date_paid'] ?? null;
    $alt = $pdo->prepare('SELECT * FROM shop_bestellungen WHERE id = ?');
    $alt->execute([(int)$o['id']]);
    $alt = $alt->fetch() ?: null;
    $kunde = $alt['kunde_id'] ?? null;
    $mail = strtolower(trim((string)($b['email'] ?? '')));
    if (!$kunde && $mail !== '') {
        $kunde = shop_kontakt($b, $name, $mail, $uid);
    }
    $pdo->prepare('INSERT INTO shop_bestellungen (id, firma_id, nr, status, bezahlt_am, erstellt, geaendert, summe, versand, waehrung, name, email, tel, zahlungsart, quelle, daten, kunde_id, synced_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)
        ON CONFLICT(id) DO UPDATE SET nr = excluded.nr, status = excluded.status, bezahlt_am = excluded.bezahlt_am, geaendert = excluded.geaendert, summe = excluded.summe,
        versand = excluded.versand, name = excluded.name, email = excluded.email, tel = excluded.tel, zahlungsart = excluded.zahlungsart, quelle = excluded.quelle,
        daten = excluded.daten, kunde_id = COALESCE(shop_bestellungen.kunde_id, excluded.kunde_id), synced_at = CURRENT_TIMESTAMP')
        ->execute([(int)$o['id'], SHOP_FIRMA, (string)($o['number'] ?? $o['id']), (string)($o['status'] ?? ''), $bezahlt, $o['date_created'] ?? null, $o['date_modified'] ?? null,
            (float)($o['total'] ?? 0), (float)($o['shipping_total'] ?? 0), (string)($o['currency'] ?? 'EUR'), $name ?: (string)($b['company'] ?? ''), $mail,
            (string)($b['phone'] ?? ''), (string)($o['payment_method_title'] ?? ''), $quelle, json_encode($daten, JSON_UNESCAPED_UNICODE), $kunde]);
    // bezahlt und „In Bearbeitung“ → Aufgabe für die Logistik (einmal)
    if (shop_spalte((string)$o['status'], $bezahlt) === 'bezahlt' && empty($alt['aufgabe_id'])) {
        $aid = save_record('aufgaben', ['firma' => SHOP_FIRMA, 't' => '🚚 An Spedition übergeben: Bestellung #' . ($o['number'] ?? $o['id']) . ' – ' . $name,
            'wer' => 'Logistik', 'abteilung' => 'Logistik', 'bis' => date('Y-m-d'), 'done' => false, 'kat' => 'job', 'kunde' => $kunde, 'prio' => '1', 'von' => 'Onlineshop',
            'notiz' => implode("\n", array_map(fn($p) => $p['menge'] . ' × ' . $p['name'], $pos))], $uid);
        $pdo->prepare('UPDATE shop_bestellungen SET aufgabe_id = ? WHERE id = ?')->execute([$aid, (int)$o['id']]);
    }
}

/** Käufer als Kontakt: Erkennung über die E-Mail, sonst neu anlegen (Status Kunde in der Shop-Firma) */
function shop_kontakt(array $b, string $name, string $mail, int $uid): ?int
{
    $pdo = db();
    $st = $pdo->prepare('SELECT id FROM kunden WHERE lower(mail) = ? AND deleted_at IS NULL ORDER BY id LIMIT 1');
    $st->execute([$mail]);
    $id = (int)($st->fetchColumn() ?: 0);
    if (!$id) {
        $firma = trim((string)($b['company'] ?? ''));
        $land = strtoupper((string)($b['country'] ?? 'AT')) ?: 'AT';
        $id = save_record('kunden', ['firma' => $firma ?: $name, 'kontakt' => $firma ? $name : '', 'mail' => $mail, 'tel' => (string)($b['phone'] ?? ''),
            'adresse' => trim(($b['address_1'] ?? '') . ' ' . ($b['address_2'] ?? '')), 'plz' => (string)($b['postcode'] ?? ''), 'ort' => (string)($b['city'] ?? ''),
            'land' => strlen($land) === 2 ? $land : 'AT', 'vorname' => (string)($b['first_name'] ?? ''), 'nachname' => (string)($b['last_name'] ?? ''),
            'ist_firma' => $firma !== '', 'rolle' => $firma ? 'Gewerbekunde' : 'Privatkunde'], $uid);
    }
    $hat = $pdo->prepare('SELECT COUNT(*) FROM kundenfirma WHERE kunde_id = ? AND firma_id = ? AND deleted_at IS NULL');
    $hat->execute([$id, SHOP_FIRMA]);
    if (!(int)$hat->fetchColumn()) {
        save_record('kundenfirma', ['kunde' => $id, 'firma' => SHOP_FIRMA, 'typ' => 'Kunde', 'notiz' => 'Onlineshop'], $uid);
    }
    return $id;
}

/** Abgleich: geänderte Bestellungen und alle Produkte holen */
function shop_sync(int $uid): array
{
    shop_schema(db());
    $seit = geheim_get('shop_letzte_sync');
    try {
        $q = ['per_page' => 50, 'orderby' => 'modified', 'order' => 'desc'];
        if ($seit !== '') {
            $q['modified_after'] = gmdate('Y-m-d\TH:i:s', strtotime($seit . ' UTC') - 600);
        }
        $n = 0;
        for ($page = 1; $page <= 10; $page++) {
            $orders = woo('GET', 'orders', $q + ['page' => $page]);
            foreach ($orders as $o) {
                shop_bestellung_speichern($o, $uid);
                $n++;
            }
            if (count($orders) < 50) {
                break;
            }
        }
        $p = 0;
        for ($page = 1; $page <= 10; $page++) {
            $prods = woo('GET', 'products', ['per_page' => 100, 'page' => $page, 'status' => 'any']);
            foreach ($prods as $x) {
                db()->prepare('INSERT INTO shop_produkte (id, firma_id, name, sku, preis, lager, lager_status, aktiv, bild, synced_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)
                    ON CONFLICT(id) DO UPDATE SET name = excluded.name, sku = excluded.sku, preis = excluded.preis, lager = excluded.lager, lager_status = excluded.lager_status,
                    aktiv = excluded.aktiv, bild = excluded.bild, synced_at = CURRENT_TIMESTAMP')
                    ->execute([(int)$x['id'], SHOP_FIRMA, (string)$x['name'], (string)($x['sku'] ?? ''), $x['price'] === '' ? null : (float)$x['price'],
                        isset($x['stock_quantity']) && $x['stock_quantity'] !== null ? (int)$x['stock_quantity'] : null, (string)($x['stock_status'] ?? ''),
                        ($x['status'] ?? '') === 'publish' ? 1 : 0, (string)($x['images'][0]['src'] ?? '')]);
                $p++;
            }
            if (count($prods) < 100) {
                break;
            }
        }
        db()->exec('DELETE FROM shop_bestellungen WHERE beispiel = 1');
        db()->exec('DELETE FROM shop_produkte WHERE beispiel = 1');
        geheim_set('shop_letzte_sync', gmdate('Y-m-d H:i:s'), $uid);
        geheim_set('shop_fehler', '', $uid);
        return ['ok' => true, 'bestellungen' => $n, 'produkte' => $p];
    } catch (InputError $e) {
        geheim_set('shop_fehler', $e->getMessage(), $uid);
        throw $e;
    }
}

/** Spalte im ERP ändern → Status in WooCommerce setzen (3 = In Wartestellung, 4 = Abgeschlossen) */
function shop_status_setzen(int $id, string $spalte, int $uid): array
{
    $st = db()->prepare('SELECT * FROM shop_bestellungen WHERE id = ?');
    $st->execute([$id]);
    $b = $st->fetch();
    if (!$b) {
        throw new InputError('Bestellung nicht gefunden.');
    }
    if (!$b['bezahlt_am']) {
        throw new InputError('Die Bestellung ist noch nicht bezahlt – erst nach Zahlungseingang an die Spedition.');
    }
    $woo = ['spedition' => 'on-hold', 'fertig' => 'completed', 'bezahlt' => 'processing'][$spalte] ?? null;
    if (!$woo) {
        throw new InputError('Ungültige Spalte.');
    }
    if ((int)$b['beispiel'] === 1) {
        db()->prepare('UPDATE shop_bestellungen SET status = ?, geaendert = ? WHERE id = ?')->execute([$woo, gmdate('Y-m-d\TH:i:s'), $id]);
    } else {
        shop_bestellung_speichern(woo('PUT', "orders/$id", [], ['status' => $woo]), $uid);
    }
    audit($uid, 'shop_status', "$id:$woo");
    return ['ok' => true];
}

/** Bestellungen und Produkte für das Interface */
function shop_daten(): array
{
    shop_schema(db());
    shop_beispiele();
    $rows = db()->query('SELECT b.*, a.erledigt AS aufgabe_erledigt FROM shop_bestellungen b LEFT JOIN aufgaben a ON a.id = b.aufgabe_id AND a.deleted_at IS NULL
        ORDER BY COALESCE(b.erstellt, b.synced_at) DESC LIMIT 400')->fetchAll();
    return ['config' => shop_config(),
        'bestellungen' => array_map(fn($r) => ['id' => (int)$r['id'], 'nr' => $r['nr'], 'status' => $r['status'], 'spalte' => shop_spalte($r['status'], $r['bezahlt_am']),
            'bezahlt_am' => $r['bezahlt_am'], 'erstellt' => $r['erstellt'], 'geaendert' => $r['geaendert'], 'summe' => (float)$r['summe'], 'versand' => (float)$r['versand'],
            'name' => $r['name'], 'email' => $r['email'], 'tel' => $r['tel'], 'zahlungsart' => $r['zahlungsart'], 'quelle' => $r['quelle'],
            'daten' => json_decode($r['daten'], true) ?: [], 'kunde' => (int)($r['kunde_id'] ?? 0), 'aufgabe' => (int)($r['aufgabe_id'] ?? 0),
            'aufgabe_erledigt' => (bool)($r['aufgabe_erledigt'] ?? 0), 'beispiel' => (bool)$r['beispiel']], $rows),
        'produkte' => array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['name'], 'sku' => $r['sku'], 'preis' => $r['preis'] === null ? null : (float)$r['preis'],
            'lager' => $r['lager'] === null ? null : (int)$r['lager'], 'lager_status' => $r['lager_status'], 'aktiv' => (bool)$r['aktiv'], 'bild' => $r['bild'], 'beispiel' => (bool)$r['beispiel']],
            db()->query('SELECT * FROM shop_produkte ORDER BY name')->fetchAll())];
}

/** Solange der Shop nicht verbunden ist: ein paar Beispielbestellungen zum Ausprobieren (deutlich markiert) */
function shop_beispiele(): void
{
    if (shop_config()['verbunden']) { // echter Shop verbunden → Beispiele weg
        db()->exec('DELETE FROM shop_bestellungen WHERE beispiel = 1');
        db()->exec('DELETE FROM shop_produkte WHERE beispiel = 1');
        return;
    }
    if ((int)db()->query('SELECT COUNT(*) FROM shop_bestellungen')->fetchColumn() > 0) {
        return;
    }
    $t = fn(int $d, string $h = '10:15') => gmdate('Y-m-d', time() - $d * 86400) . 'T' . $h . ':00';
    $prod = [[9001, 'Schnittkantenöl transparent 1 l', 'ZB-SKO-1', 39.90, 24, 'instock'], [9002, 'Fassadenschrauben Edelstahl A2 5×50 (500 Stk.)', 'ZB-FS-550', 89.00, 3, 'instock'],
        [9003, 'Mustermappe Karbonisiert', 'MU-KARB', 0.0, 120, 'instock'], [9004, 'Fassadenschrauben Edelstahl A2 5×60 (500 Stk.)', 'ZB-FS-560', 96.00, 0, 'outofstock']];
    foreach ($prod as [$id, $n, $sku, $p, $l, $ls]) {
        db()->prepare('INSERT INTO shop_produkte (id, name, sku, preis, lager, lager_status, beispiel) VALUES (?, ?, ?, ?, ?, ?, 1)')->execute([$id, $n, $sku, $p, $l, $ls]);
    }
    $bsp = [
        [8101, 'pending', null, 'Lisa Berger', 'Banküberweisung', [[9001, 'Schnittkantenöl transparent 1 l', 'ZB-SKO-1', 2, 39.90]], 0, 1],
        [8102, 'on-hold', null, 'Tischlerei Holzer', 'Vorkasse', [[9004, 'Fassadenschrauben Edelstahl A2 5×60 (500 Stk.)', 'ZB-FS-560', 2, 96.00]], 14.90, 3],
        [8103, 'processing', 0, 'Maria Gruber', 'Klarna', [[9002, 'Fassadenschrauben Edelstahl A2 5×50 (500 Stk.)', 'ZB-FS-550', 1, 89.00], [9001, 'Schnittkantenöl transparent 1 l', 'ZB-SKO-1', 1, 39.90]], 9.90, 0],
        [8104, 'on-hold', 1, 'Josef Lechner', 'PayPal', [[9002, 'Fassadenschrauben Edelstahl A2 5×50 (500 Stk.)', 'ZB-FS-550', 2, 89.00]], 9.90, 2],
        [8105, 'completed', 6, 'Anna Steiner', 'Kreditkarte', [[9001, 'Schnittkantenöl transparent 1 l', 'ZB-SKO-1', 3, 39.90]], 0, 7],
        [8106, 'cancelled', null, 'Peter Moser', 'Klarna', [[9001, 'Schnittkantenöl transparent 1 l', 'ZB-SKO-1', 1, 39.90]], 0, 4],
    ];
    foreach ($bsp as [$id, $st, $paid, $name, $zahl, $pos, $vers, $alter]) {
        $sum = array_sum(array_map(fn($x) => $x[3] * $x[4], $pos)) + $vers;
        [$vn, $nn] = array_pad(explode(' ', $name, 2), 2, '');
        $daten = ['rechnung' => ['first_name' => $vn, 'last_name' => $nn, 'address_1' => 'Beispielstraße 1', 'postcode' => '5020', 'city' => 'Salzburg', 'country' => 'AT', 'email' => 'beispiel@example.at', 'phone' => '+43 660 0000000'],
            'lieferung' => ['first_name' => $vn, 'last_name' => $nn, 'address_1' => 'Beispielstraße 1', 'postcode' => '5020', 'city' => 'Salzburg', 'country' => 'AT'],
            'positionen' => array_map(fn($x) => ['produkt_id' => $x[0], 'name' => $x[1], 'sku' => $x[2], 'menge' => $x[3], 'preis' => $x[4], 'summe' => $x[3] * $x[4], 'steuer' => round($x[3] * $x[4] / 6, 2)], $pos),
            'notiz' => '', 'transaktion' => '', 'steuer' => round($sum / 6, 2), 'link' => ''];
        db()->prepare('INSERT INTO shop_bestellungen (id, nr, status, bezahlt_am, erstellt, geaendert, summe, versand, name, email, tel, zahlungsart, quelle, daten, beispiel)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)')
            ->execute([$id, (string)$id, $st, $paid === null ? null : $t($paid, '19:10'), $t($alter), $t(max(0, $alter - 1)), $sum, $vers, $name, 'beispiel@example.at', '+43 660 0000000',
                $zahl, 'Google', json_encode($daten, JSON_UNESCAPED_UNICODE)]);
    }
}

/** Webhook von WooCommerce prüfen (Signatur = Base64 HMAC-SHA256 über den Rohtext mit dem Webhook-Secret) */
function shop_webhook(string $raw, string $sig): array
{
    shop_schema(db());
    $secret = geheim_get('shop_webhook_secret');
    if ($secret === '' || $sig === '' || !hash_equals(base64_encode(hash_hmac('sha256', $raw, $secret, true)), $sig)) {
        return ['ok' => false, 'code' => 401];
    }
    $o = json_decode($raw, true);
    if (is_array($o) && isset($o['id'], $o['status'])) {
        shop_bestellung_speichern($o);
    }
    return ['ok' => true, 'code' => 200];
}
