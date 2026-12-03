<?php
declare(strict_types=1);
/**
 * Webhook-Empfänger für WooCommerce (Bestellung erstellt/aktualisiert).
 * Kein Login – geprüft wird die Signatur (X-WC-Webhook-Signature) mit dem Webhook-Secret
 * aus Einstellungen → Onlineshop. Ohne gültige Signatur passiert nichts.
 */
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/data.php';
require __DIR__ . '/lib/shop.php';

force_https();
header('Content-Type: application/json; charset=utf-8');
header('X-Robots-Tag: noindex, nofollow');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    echo '{"ok":true}'; // WooCommerce prüft die Adresse beim Anlegen mit einem Ping
    exit;
}
$raw = (string)file_get_contents('php://input');
if (strlen($raw) > 2_000_000) {
    http_response_code(413);
    exit;
}
try {
    ensure_schema();
    $r = shop_webhook($raw, (string)($_SERVER['HTTP_X_WC_WEBHOOK_SIGNATURE'] ?? ''));
    http_response_code($r['code']);
    echo json_encode(['ok' => $r['ok']]);
} catch (Throwable $e) {
    error_log('ERP-Webhook: ' . $e->getMessage());
    http_response_code(500);
    echo '{"ok":false}';
}
