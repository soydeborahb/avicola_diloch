<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';

$cfg = load_config();

try {
    $pdo = db();
    $branches = $pdo->query(
        'SELECT id, code, name, address, schedule, maps_url FROM branches WHERE is_active = 1 ORDER BY id ASC'
    )->fetchAll();

    $options = $pdo->query(
        'SELECT id, title, points_required FROM reward_options WHERE is_active = 1 ORDER BY sort_order ASC, id ASC'
    )->fetchAll();

    $products = $pdo->query(
        'SELECT id, sku, name, unit_price_cents FROM products WHERE is_active = 1 ORDER BY id ASC'
    )->fetchAll();

    json_response(200, [
        'branches' => $branches,
        'rewardOptions' => $options,
        'products' => $products,
        'pointsPerCard' => (int)($cfg['points_per_card'] ?? 10),
        'minPurchaseDollars' => ((int)($cfg['min_purchase_for_point_cents'] ?? 1000)) / 100,
    ]);
} catch (Throwable) {
    json_error(500, 'No se pudo cargar la configuración pública.');
}
