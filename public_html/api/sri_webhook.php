<?php
declare(strict_types=1);

/**
 * Webhook seguro para sincronización automática de XML del SRI Ecuador
 * desde la PC de Caja (ej. tools/watch-sri-xml.ps1) o ERP de facturación.
 * Autenticación mediante cabecera `X-API-Key` (configurada en api/config.php).
 */

require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/_sri_xml.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    json_error(405, 'Método no permitido.');
}

$cfg = load_config();
$expectedKey = (string)($cfg['sri_webhook_key'] ?? '');
$providedKey = (string)($_SERVER['HTTP_X_API_KEY'] ?? '');

if (
    $expectedKey === '' ||
    str_starts_with($expectedKey, 'CAMBIAR_') ||
    $providedKey === '' ||
    !hash_equals($expectedKey, $providedKey)
) {
    write_audit_log(null, 'SRI_WEBHOOK_UNAUTHORIZED', 'API_ENDPOINT', 'sri_webhook.php', null, 'SECURITY', 'Intento sin API Key válida en sri_webhook');
    json_error(401, 'API Key inválida o no configurada.');
}

$body = read_json_body();
$xmlContent = (string)($body['xml'] ?? '');
$branchId = (int)($body['branchId'] ?? 1);
$customerCode = isset($body['customerCode']) ? trim((string)$body['customerCode']) : null;

$pdo = db();
$minPurchaseCents = (int)($cfg['min_purchase_for_point_cents'] ?? 1000);
$pointsPerCard = (int)($cfg['points_per_card'] ?? 10);

// Actor del sistema (primer ADMIN activo) para trazabilidad contable/auditoría
$actorId = (int)$pdo->query('SELECT id FROM users WHERE role = "ADMIN" AND is_active = 1 ORDER BY id ASC LIMIT 1')->fetchColumn();
if ($actorId <= 0) {
    json_error(500, 'No existe un usuario ADMIN activo para registrar el movimiento.');
}

try {
    $parsed = parse_sri_invoice_xml($xmlContent);
    $result = commit_sri_invoice(
        $pdo,
        $parsed,
        $branchId,
        $actorId,
        $customerCode,
        $minPurchaseCents,
        $pointsPerCard
    );
    json_response($result['replayed'] ? 200 : 201, $result);
} catch (InvalidArgumentException $e) {
    json_error(400, $e->getMessage());
} catch (RuntimeException $e) {
    $code = $e->getCode() >= 400 && $e->getCode() < 600 ? $e->getCode() : 422;
    json_error($code, $e->getMessage());
} catch (Throwable) {
    json_error(500, 'Error interno al procesar XML del SRI.');
}
