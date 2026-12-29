<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/_google_wallet.php';
require_once __DIR__ . '/_sri_xml.php';

$action = (string)($_GET['action'] ?? 'overview');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
verify_same_origin($method === 'POST' && $action === 'promo_upload');
$pdo = db();
$cfg = load_config();
$minPurchaseCents = (int)($cfg['min_purchase_for_point_cents'] ?? 1000);
$pointsPerCard = (int)($cfg['points_per_card'] ?? 10);

if ($method === 'GET' && $action === 'overview') {
    require_permission('resumen.ver');
    ensure_growth_schema($pdo);
    $q = strtolower(trim((string)($_GET['q'] ?? '')));
    $period = strtolower(trim((string)($_GET['period'] ?? 'all')));
    $dateFrom = trim((string)($_GET['dateFrom'] ?? ''));
    $dateTo = trim((string)($_GET['dateTo'] ?? ''));
    $branchFilterRaw = trim((string)($_GET['branchId'] ?? 'ALL'));
    $branchFilterId = (strtoupper($branchFilterRaw) !== 'ALL' && (int)$branchFilterRaw > 0) ? (int)$branchFilterRaw : null;
    $schemaWarnings = [];

    // Calcular rango de fechas en hora Ecuador (UTC-5) convertido a UTC para comparar contra created_at
    $ecTz = new DateTimeZone('America/Guayaquil');
    $utcTz = new DateTimeZone('UTC');
    $nowEc = new DateTimeImmutable('now', $ecTz);
    $startUtc = null;
    $endUtc = null;

    if ($period === 'today') {
        $startUtc = $nowEc->setTime(0, 0, 0)->setTimezone($utcTz)->format('Y-m-d H:i:s');
        $endUtc = $nowEc->setTime(23, 59, 59)->setTimezone($utcTz)->format('Y-m-d H:i:s');
    } elseif ($period === 'week') {
        $startUtc = $nowEc->modify('-6 days')->setTime(0, 0, 0)->setTimezone($utcTz)->format('Y-m-d H:i:s');
        $endUtc = $nowEc->setTime(23, 59, 59)->setTimezone($utcTz)->format('Y-m-d H:i:s');
    } elseif ($period === 'month') {
        $startUtc = $nowEc->modify('first day of this month')->setTime(0, 0, 0)->setTimezone($utcTz)->format('Y-m-d H:i:s');
        $endUtc = $nowEc->setTime(23, 59, 59)->setTimezone($utcTz)->format('Y-m-d H:i:s');
    } elseif ($period === 'custom') {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
            $startUtc = (new DateTimeImmutable($dateFrom . ' 00:00:00', $ecTz))->setTimezone($utcTz)->format('Y-m-d H:i:s');
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
            $endUtc = (new DateTimeImmutable($dateTo . ' 23:59:59', $ecTz))->setTimezone($utcTz)->format('Y-m-d H:i:s');
        }
    }

    $pConds = [];
    $pParams = [];
    if ($startUtc !== null) {
        $pConds[] = 'p.created_at >= ?';
        $pParams[] = $startUtc;
    }
    if ($endUtc !== null) {
        $pConds[] = 'p.created_at <= ?';
        $pParams[] = $endUtc;
    }
    if ($branchFilterId !== null) {
        $pConds[] = 'p.branch_id = ?';
        $pParams[] = $branchFilterId;
    }
    $pWhere = $pConds !== [] ? ('WHERE ' . implode(' AND ', $pConds)) : '';
    $pJoinAnd = $pConds !== [] ? ('AND ' . implode(' AND ', $pConds)) : '';

    try {
        $branches = $pdo->query('SELECT id, code, name, address, schedule, maps_url, allowed_ips FROM branches WHERE is_active = 1 ORDER BY id ASC')->fetchAll();
    } catch (Throwable) {
        $schemaWarnings[] = 'Faltan columnas nuevas en la tabla branches (maps_url / allowed_ips).';
        $branches = $pdo->query('SELECT id, code, name, address, schedule, "" AS maps_url, "" AS allowed_ips FROM branches WHERE is_active = 1 ORDER BY id ASC')->fetchAll();
    }

    try {
        $products = $pdo->query('SELECT id, sku, name, unit_price_cents FROM products WHERE is_active = 1 ORDER BY id ASC')->fetchAll();
    } catch (Throwable) {
        $schemaWarnings[] = 'Falta la tabla products.';
        $products = [];
    }

    $bsSt = $pdo->prepare(
        "SELECT b.id AS branchId, b.name AS branchName,
                COUNT(p.id) AS purchaseCount,
                COALESCE(SUM(p.amount_cents), 0) AS totalAmountCents,
                COALESCE(SUM(p.points_awarded), 0) AS totalPointsAwarded
         FROM branches b
         LEFT JOIN purchases p ON p.branch_id = b.id {$pJoinAnd}
         WHERE b.is_active = 1" . ($branchFilterId !== null ? ' AND b.id = ?' : '') . "
         GROUP BY b.id, b.name
         ORDER BY b.id ASC"
    );
    $bsParams = $pParams;
    if ($branchFilterId !== null) {
        $bsParams[] = $branchFilterId;
    }
    $bsSt->execute($bsParams);
    $branchStats = $bsSt->fetchAll();

    // Resumen de ventas de HOY por sucursal (para la barra de turno en Caja)
    $todayStartUtc = $nowEc->setTime(0, 0, 0)->setTimezone($utcTz)->format('Y-m-d H:i:s');
    $todayEndUtc = $nowEc->setTime(23, 59, 59)->setTimezone($utcTz)->format('Y-m-d H:i:s');
    $tbSt = $pdo->prepare(
        'SELECT b.id AS branchId, b.name AS branchName,
                COUNT(p.id) AS orderCount,
                COALESCE(SUM(p.amount_cents), 0) AS totalAmountCents,
                COALESCE(SUM(p.points_awarded), 0) AS totalPointsAwarded
         FROM branches b
         LEFT JOIN purchases p ON p.branch_id = b.id AND p.created_at BETWEEN ? AND ?
         WHERE b.is_active = 1
         GROUP BY b.id, b.name
         ORDER BY b.id ASC'
    );
    $tbSt->execute([$todayStartUtc, $todayEndUtc]);
    $todayBranchSummary = $tbSt->fetchAll();

    $productStats = [];
    try {
        $psSt = $pdo->prepare(
            "SELECT pi.product_name AS productName,
                    ROUND(COALESCE(SUM(pi.quantity), 0), 2) AS unitsSold,
                    COUNT(DISTINCT pi.purchase_id) AS orderCount,
                    COALESCE(SUM(pi.total_cents), 0) AS totalAmountCents
             FROM purchase_items pi
             INNER JOIN purchases p ON p.id = pi.purchase_id
             {$pWhere}
             GROUP BY pi.product_name
             ORDER BY unitsSold DESC, totalAmountCents DESC
             LIMIT 8"
        );
        $psSt->execute($pParams);
        $productStats = $psSt->fetchAll();
    } catch (Throwable) {
        $schemaWarnings[] = 'Falta la tabla purchase_items (detalle de facturas SRI).';
    }

    if ($productStats === []) {
        try {
            $ps2St = $pdo->prepare(
                "SELECT p.product_name AS productName,
                        COALESCE(SUM(p.quantity), 0) AS unitsSold,
                        COUNT(p.id) AS orderCount,
                        COALESCE(SUM(p.amount_cents), 0) AS totalAmountCents
                 FROM purchases p
                 {$pWhere}
                 GROUP BY p.product_name
                 ORDER BY unitsSold DESC, totalAmountCents DESC
                 LIMIT 8"
            );
            $ps2St->execute($pParams);
            $productStats = $ps2St->fetchAll();
        } catch (Throwable) {
            $productStats = [];
        }
    }

    $dsSt = $pdo->prepare(
        "SELECT DATE(DATE_SUB(p.created_at, INTERVAL 5 HOUR)) AS saleDate,
                COUNT(*) AS orderCount,
                COALESCE(SUM(p.amount_cents), 0) AS totalAmountCents
         FROM purchases p
         {$pWhere}
         GROUP BY DATE(DATE_SUB(p.created_at, INTERVAL 5 HOUR))
         ORDER BY saleDate DESC
         LIMIT 10"
    );
    $dsSt->execute($pParams);
    $dailySales = array_reverse($dsSt->fetchAll());

    try {
        $rpSt = $pdo->prepare(
            "SELECT p.id, p.product_name, p.quantity, p.amount_cents, p.points_awarded, p.note, p.source, p.invoice_number, p.created_at,
                    b.name AS branch_name, u.full_name AS customer_name, w.account_code
             FROM purchases p
             INNER JOIN branches b ON b.id = p.branch_id
             INNER JOIN wallet_accounts w ON w.id = p.wallet_id
             INNER JOIN users u ON u.id = w.user_id
             {$pWhere}
             ORDER BY p.created_at DESC
             LIMIT 25"
        );
        $rpSt->execute($pParams);
        $recentPurchases = $rpSt->fetchAll();
    } catch (Throwable) {
        $schemaWarnings[] = 'Faltan columnas product_name/quantity en la tabla purchases.';
        $recentPurchases = [];
    }

    $allClients = $pdo->query(
        'SELECT w.id AS walletId, w.account_code AS accountCode, w.current_balance AS points, w.status AS walletStatus,
                u.id AS userId, u.full_name AS fullName, COALESCE(u.phone, "") AS phone, COALESCE(u.tax_id, "") AS taxId,
                COALESCE(u.birth_date, "") AS birthDate, u.email, u.created_at AS registeredAt,
                COUNT(p.id) AS purchaseCount, COALESCE(SUM(p.amount_cents), 0) AS totalSpentCents,
                MAX(p.created_at) AS lastPurchaseAt,
                (SELECT r.reward_title FROM redemptions r WHERE r.wallet_id = w.id AND r.status = "PENDING_PICKUP" LIMIT 1) AS pendingRewardTitle
         FROM wallet_accounts w
         INNER JOIN users u ON u.id = w.user_id
         LEFT JOIN purchases p ON p.wallet_id = w.id
         WHERE u.role = "CUSTOMER"
         GROUP BY w.id, w.account_code, w.current_balance, w.status, u.id, u.full_name, u.phone, u.tax_id, u.birth_date, u.email, u.created_at
         ORDER BY w.id ASC'
    )->fetchAll();

    $filteredClients = $q === '' ? $allClients : array_values(array_filter($allClients, static function (array $c) use ($q): bool {
        $hay = strtolower($c['fullName'] . ' ' . $c['email'] . ' ' . $c['phone'] . ' ' . $c['taxId'] . ' ' . $c['accountCode']);
        return strpos($hay, $q) !== false;
    }));

    $pendingRedemptions = $pdo->query(
        'SELECT r.id, r.voucher_code, r.reward_title, r.created_at, w.account_code, u.full_name AS customer_name
         FROM redemptions r
         INNER JOIN wallet_accounts w ON w.id = r.wallet_id
         INNER JOIN users u ON u.id = w.user_id
         WHERE r.status = "PENDING_PICKUP"
         ORDER BY r.created_at ASC'
    )->fetchAll();

    $deliveredRedemptions = $pdo->query(
        'SELECT r.id, r.voucher_code, r.reward_title, r.delivered_at, b.name AS branch_name, u.full_name AS customer_name, w.account_code
         FROM redemptions r
         INNER JOIN wallet_accounts w ON w.id = r.wallet_id
         INNER JOIN users u ON u.id = w.user_id
         LEFT JOIN branches b ON b.id = r.branch_id
         WHERE r.status = "COMPLETED"
         ORDER BY r.delivered_at DESC
         LIMIT 20'
    )->fetchAll();

    $deliveredCount = (int)$pdo->query('SELECT COUNT(*) FROM redemptions WHERE status = "COMPLETED"')->fetchColumn();
    $rewardOptions = $pdo->query('SELECT id, title FROM reward_options WHERE is_active = 1 ORDER BY sort_order ASC, id ASC')->fetchAll();

    $totalPurchases = 0;
    $totalSalesCents = 0;
    $totalPointsIssued = 0;
    foreach ($branchStats as $bs) {
        $totalPurchases += (int)$bs['purchaseCount'];
        $totalSalesCents += (int)$bs['totalAmountCents'];
        $totalPointsIssued += (int)$bs['totalPointsAwarded'];
    }

    $avgTicketCents = $totalPurchases > 0 ? (int)round($totalSalesCents / $totalPurchases) : 0;
    $topProduct = $productStats[0] ?? null;

    $currentIp = client_ip();
    $detectedBranch = detect_branch_by_ip($currentIp);

    json_response(200, [
        'branches' => $branches,
        'products' => $products,
        'currentIp' => $currentIp,
        'detectedBranch' => $detectedBranch,
        'schemaWarnings' => array_values(array_unique($schemaWarnings)),
        'kpis' => [
            'totalClients' => count($allClients),
            'totalPurchases' => $totalPurchases,
            'totalSalesCents' => $totalSalesCents,
            'avgTicketCents' => $avgTicketCents,
            'topProductName' => $topProduct ? (string)$topProduct['productName'] : 'Sin ventas aún',
            'topProductUnits' => $topProduct ? (int)$topProduct['unitsSold'] : 0,
            'totalPointsIssued' => $totalPointsIssued,
            'deliveredRewards' => $deliveredCount,
            'pendingRewards' => count($pendingRedemptions),
        ],
        'branchStats' => $branchStats,
        'todayBranchSummary' => $todayBranchSummary,
        'productStats' => $productStats,
        'dailySales' => $dailySales,
        'recentPurchases' => $recentPurchases,
        'clients' => $filteredClients,
        'pendingRedemptions' => $pendingRedemptions,
        'deliveredRedemptions' => $deliveredRedemptions,
        'rewardOptions' => $rewardOptions,
    ]);
}

if ($method === 'GET' && $action === 'export_sales') {
    require_permission('resumen.ver');
    $period = strtolower(trim((string)($_GET['period'] ?? 'all')));
    $dateFrom = trim((string)($_GET['dateFrom'] ?? ''));
    $dateTo = trim((string)($_GET['dateTo'] ?? ''));
    $branchFilterRaw = trim((string)($_GET['branchId'] ?? 'ALL'));
    $branchFilterId = (strtoupper($branchFilterRaw) !== 'ALL' && (int)$branchFilterRaw > 0) ? (int)$branchFilterRaw : null;

    $ecTz = new DateTimeZone('America/Guayaquil');
    $utcTz = new DateTimeZone('UTC');
    $nowEc = new DateTimeImmutable('now', $ecTz);
    $startUtc = null;
    $endUtc = null;
    if ($period === 'today') {
        $startUtc = $nowEc->setTime(0, 0, 0)->setTimezone($utcTz)->format('Y-m-d H:i:s');
        $endUtc = $nowEc->setTime(23, 59, 59)->setTimezone($utcTz)->format('Y-m-d H:i:s');
    } elseif ($period === 'week') {
        $startUtc = $nowEc->modify('-6 days')->setTime(0, 0, 0)->setTimezone($utcTz)->format('Y-m-d H:i:s');
        $endUtc = $nowEc->setTime(23, 59, 59)->setTimezone($utcTz)->format('Y-m-d H:i:s');
    } elseif ($period === 'month') {
        $startUtc = $nowEc->modify('first day of this month')->setTime(0, 0, 0)->setTimezone($utcTz)->format('Y-m-d H:i:s');
        $endUtc = $nowEc->setTime(23, 59, 59)->setTimezone($utcTz)->format('Y-m-d H:i:s');
    } elseif ($period === 'custom') {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
            $startUtc = (new DateTimeImmutable($dateFrom . ' 00:00:00', $ecTz))->setTimezone($utcTz)->format('Y-m-d H:i:s');
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
            $endUtc = (new DateTimeImmutable($dateTo . ' 23:59:59', $ecTz))->setTimezone($utcTz)->format('Y-m-d H:i:s');
        }
    }

    $conds = [];
    $params = [];
    if ($startUtc !== null) { $conds[] = 'p.created_at >= ?'; $params[] = $startUtc; }
    if ($endUtc !== null) { $conds[] = 'p.created_at <= ?'; $params[] = $endUtc; }
    if ($branchFilterId !== null) { $conds[] = 'p.branch_id = ?'; $params[] = $branchFilterId; }
    $where = $conds !== [] ? ('WHERE ' . implode(' AND ', $conds)) : '';

    $st = $pdo->prepare(
        "SELECT p.id, p.created_at, b.name AS branch_name, p.source, COALESCE(p.invoice_number, '') AS invoice_number,
                w.account_code, u.full_name AS customer_name, COALESCE(u.tax_id, '') AS tax_id,
                p.product_name, p.quantity, p.amount_cents, p.points_awarded, p.note
         FROM purchases p
         INNER JOIN branches b ON b.id = p.branch_id
         INNER JOIN wallet_accounts w ON w.id = p.wallet_id
         INNER JOIN users u ON u.id = w.user_id
         {$where}
         ORDER BY p.created_at DESC
         LIMIT 2000"
    );
    $st->execute($params);
    json_response(200, ['sales' => $st->fetchAll()]);
}

if ($method === 'GET' && $action === 'client') {
    require_permission('clientes.ver');
    $code = normalize_customer_code((string)($_GET['code'] ?? ''));
    if ($code === '') {
        json_error(400, 'Código inválido.');
    }

    $st = $pdo->prepare(
        'SELECT w.id AS walletId, w.account_code AS accountCode, w.current_balance AS points, w.status,
                u.id AS userId, u.full_name AS fullName, u.phone, u.tax_id AS taxId, u.email
         FROM wallet_accounts w
         INNER JOIN users u ON u.id = w.user_id
         WHERE w.account_code = ?
         LIMIT 1'
    );
    $st->execute([$code]);
    $client = $st->fetch();
    if (!$client) {
        json_error(404, 'Cliente no encontrado.');
    }

    $walletId = (int)$client['walletId'];

    $pSt = $pdo->prepare(
        'SELECT p.id, p.product_name, p.quantity, p.amount_cents, p.points_awarded, p.note, p.source, p.ledger_entry_id, p.created_at, b.name AS branch_name
         FROM purchases p
         INNER JOIN branches b ON b.id = p.branch_id
         WHERE p.wallet_id = ?
         ORDER BY p.created_at DESC
         LIMIT 50'
    );
    $pSt->execute([$walletId]);
    $purchases = $pSt->fetchAll();

    $rSt = $pdo->prepare(
        'SELECT r.id, r.voucher_code, r.reward_title, r.status, r.created_at, r.delivered_at, b.name AS branch_name
         FROM redemptions r
         LEFT JOIN branches b ON b.id = r.branch_id
         WHERE r.wallet_id = ?
         ORDER BY r.created_at DESC
         LIMIT 30'
    );
    $rSt->execute([$walletId]);
    $reds = $rSt->fetchAll();

    $pending = null;
    $delivered = [];
    foreach ($reds as $r) {
        if ($r['status'] === 'PENDING_PICKUP' && $pending === null) {
            $pending = $r;
        } elseif ($r['status'] === 'COMPLETED') {
            $delivered[] = $r;
        }
    }

    $totalSpent = 0;
    foreach ($purchases as $p) {
        $totalSpent += (int)$p['amount_cents'];
    }

    json_response(200, [
        'client' => [
            'userId' => (int)$client['userId'],
            'walletId' => $walletId,
            'accountCode' => $client['accountCode'],
            'points' => (int)$client['points'],
            'status' => $client['status'],
            'fullName' => $client['fullName'],
            'phone' => $client['phone'] ?? '',
            'taxId' => $client['taxId'] ?? '',
            'email' => $client['email'],
            'totalSpentCents' => $totalSpent,
            'pendingRedemption' => $pending,
            'deliveredRedemptions' => $delivered,
        ],
        'purchases' => $purchases,
    ]);
}

if ($method === 'PUT' && $action === 'client_update') {
    $actor = require_permission('clientes.editar');
    $body = read_json_body();

    $userId = (int)($body['userId'] ?? 0);
    $fullName = trim((string)($body['fullName'] ?? ''));
    $phone = trim((string)($body['phone'] ?? ''));
    $taxId = preg_replace('/\D+/', '', trim((string)($body['taxId'] ?? ''))) ?? '';
    $email = strtolower(trim((string)($body['email'] ?? '')));

    if ($userId <= 0 || mb_strlen($fullName) < 2 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        json_error(400, 'Nombre válido y correo electrónico son obligatorios.');
    }
    if ($taxId !== '' && (strlen($taxId) < 10 || strlen($taxId) > 13)) {
        json_error(400, 'La Cédula o RUC debe tener entre 10 y 13 dígitos.');
    }

    $st = $pdo->prepare('SELECT id, full_name, phone, tax_id, email, role FROM users WHERE id = ? LIMIT 1');
    $st->execute([$userId]);
    $target = $st->fetch();
    if (!$target || (string)$target['role'] !== 'CUSTOMER') {
        json_error(404, 'Cliente no encontrado.');
    }

    $dup = $pdo->prepare('SELECT id FROM users WHERE email = ? AND id <> ? LIMIT 1');
    $dup->execute([$email, $userId]);
    if ($dup->fetch()) {
        json_error(409, 'Ese correo ya está registrado en otra cuenta.');
    }

    $pdo->prepare('UPDATE users SET full_name = ?, phone = ?, tax_id = ?, email = ? WHERE id = ? AND role = "CUSTOMER"')
        ->execute([
            mb_substr($fullName, 0, 140),
            $phone !== '' ? mb_substr($phone, 0, 30) : null,
            $taxId !== '' ? $taxId : null,
            mb_substr($email, 0, 190),
            $userId,
        ]);

    write_audit_log(
        $actor['id'],
        'CLIENT_PROFILE_UPDATED',
        'USER',
        (string)$userId,
        [
            'before' => [
                'fullName' => $target['full_name'],
                'phone' => $target['phone'],
                'taxId' => $target['tax_id'],
                'email' => $target['email'],
            ],
            'after' => [
                'fullName' => $fullName,
                'phone' => $phone,
                'taxId' => $taxId,
                'email' => $email,
            ],
        ],
        'ADMIN',
        "Actualizó datos básicos del cliente #{$userId} ({$email})"
    );

    json_response(200, ['ok' => true]);
}

if ($method === 'POST' && $action === 'client_reset_password') {
    $actor = require_permission('clientes.editar');
    $body = read_json_body();
    $userId = (int)($body['userId'] ?? 0);
    $newPassword = (string)($body['newPassword'] ?? '');

    if ($userId <= 0 || strlen($newPassword) < 6 || strlen($newPassword) > 128) {
        json_error(400, 'La nueva contraseña debe tener al menos 6 caracteres.');
    }

    $st = $pdo->prepare('SELECT id, email, full_name FROM users WHERE id = ? AND role = "CUSTOMER" LIMIT 1');
    $st->execute([$userId]);
    $target = $st->fetch();
    if (!$target) {
        json_error(404, 'Cliente no encontrado.');
    }

    $hash = password_hash($newPassword, PASSWORD_DEFAULT);
    try {
        $pdo->prepare('UPDATE users SET password_hash = ?, has_password = 1, email_verified_at = COALESCE(email_verified_at, UTC_TIMESTAMP(3)), failed_login_attempts = 0, locked_until = NULL WHERE id = ? AND role = "CUSTOMER"')
            ->execute([$hash, $userId]);
    } catch (Throwable) {
        $pdo->prepare('UPDATE users SET password_hash = ?, failed_login_attempts = 0, locked_until = NULL WHERE id = ? AND role = "CUSTOMER"')
            ->execute([$hash, $userId]);
    }
    $pdo->prepare('UPDATE user_sessions SET revoked_at = UTC_TIMESTAMP(3) WHERE user_id = ? AND revoked_at IS NULL')
        ->execute([$userId]);

    write_audit_log(
        $actor['id'],
        'CLIENT_PASSWORD_RESET_BY_ADMIN',
        'USER',
        (string)$userId,
        ['email' => $target['email']],
        'SECURITY',
        "Restableció contraseña del cliente {$target['email']} desde Admin"
    );

    json_response(200, ['ok' => true]);
}

if ($method === 'POST' && $action === 'reverse_manual_purchase') {
    $actor = require_permission('compras.anular');
    $body = read_json_body();
    $purchaseId = (int)($body['purchaseId'] ?? 0);
    $reason = mb_substr(trim((string)($body['reason'] ?? '')), 0, 140);

    if ($purchaseId <= 0) {
        json_error(400, 'ID de compra inválido.');
    }
    if (mb_strlen($reason) < 5) {
        json_error(400, 'Ingresa un motivo de anulación (mínimo 5 caracteres) para auditoría.');
    }

    $reverseKey = 'reverse-purchase-' . $purchaseId;

    $pdo->beginTransaction();
    try {
        $pSt = $pdo->prepare('SELECT * FROM purchases WHERE id = ? LIMIT 1 FOR UPDATE');
        $pSt->execute([$purchaseId]);
        $purchase = $pSt->fetch();
        if (!$purchase) {
            $pdo->rollBack();
            json_error(404, 'Compra no encontrada.');
        }
        if ((string)$purchase['source'] !== 'MANUAL') {
            $pdo->rollBack();
            json_error(400, 'Solo se pueden anular compras manuales; las facturas XML del SRI son inmutables.');
        }
        if (str_starts_with((string)($purchase['note'] ?? ''), '[ANULADA]')) {
            $pdo->rollBack();
            json_error(409, 'Esta compra manual ya fue anulada previamente.');
        }

        $dupSt = $pdo->prepare('SELECT id FROM ledger_entries WHERE idempotency_key = ? LIMIT 1');
        $dupSt->execute([$reverseKey]);
        if ($dupSt->fetch()) {
            $pdo->rollBack();
            json_error(409, 'Esta compra manual ya tiene un asiento de reverso registrado.');
        }

        $walletId = (int)$purchase['wallet_id'];
        $wSt = $pdo->prepare('SELECT id, account_code, current_balance, version, status FROM wallet_accounts WHERE id = ? LIMIT 1 FOR UPDATE');
        $wSt->execute([$walletId]);
        $wallet = $wSt->fetch();
        if (!$wallet || $wallet['status'] !== 'ACTIVE') {
            $pdo->rollBack();
            json_error(409, 'La billetera del cliente no está activa.');
        }

        $pointsToReverse = (int)$purchase['points_awarded'];
        $balanceBefore = (int)$wallet['current_balance'];
        $balanceAfter = $balanceBefore;
        $reversalLedgerId = null;

        if ($pointsToReverse > 0) {
            if ($balanceBefore < $pointsToReverse) {
                $pdo->rollBack();
                json_error(409, 'No se puede reversar el punto porque el cliente ya lo canjeó y el saldo no puede quedar negativo.');
            }
            $balanceAfter = $balanceBefore - $pointsToReverse;

            $insL = $pdo->prepare(
                'INSERT INTO ledger_entries (wallet_id, direction, entry_type, amount, balance_before, balance_after, idempotency_key, reference_type, reference_id, description, actor_user_id, related_entry_id, metadata)
                 VALUES (?, "DEBIT", "ADJUSTMENT_DEBIT", ?, ?, ?, ?, "PURCHASE_REVERSAL", ?, ?, ?, ?, ?)'
            );
            $insL->execute([
                $walletId,
                $pointsToReverse,
                $balanceBefore,
                $balanceAfter,
                $reverseKey,
                (string)$purchaseId,
                mb_substr("Anulación compra manual #{$purchaseId}: {$reason}", 0, 255),
                $actor['id'],
                $purchase['ledger_entry_id'] !== null ? (int)$purchase['ledger_entry_id'] : null,
                json_encode([
                    'purchaseId' => $purchaseId,
                    'reason' => $reason,
                    'originalAmountCents' => (int)$purchase['amount_cents'],
                ], JSON_UNESCAPED_UNICODE),
            ]);
            $reversalLedgerId = (int)$pdo->lastInsertId();

            $pdo->prepare('UPDATE wallet_accounts SET current_balance = ?, version = version + 1 WHERE id = ? AND version = ?')
                ->execute([$balanceAfter, $walletId, (int)$wallet['version']]);
        }

        $voidNote = mb_substr('[ANULADA] ' . $reason, 0, 160);
        $pdo->prepare('UPDATE purchases SET note = ?, points_awarded = 0 WHERE id = ?')
            ->execute([$voidNote, $purchaseId]);

        $pdo->prepare('UPDATE journal_entries SET status = "VOIDED" WHERE reference = ? AND status = "POSTED"')
            ->execute(['CAJA-' . $purchaseId]);

        $pdo->commit();

        gw_sync_wallet_pass($pdo, $walletId, false);

        write_audit_log(
            $actor['id'],
            'MANUAL_PURCHASE_REVERSED',
            'PURCHASE',
            (string)$purchaseId,
            [
                'walletId' => $walletId,
                'accountCode' => $wallet['account_code'],
                'pointsReversed' => $pointsToReverse,
                'balanceBefore' => $balanceBefore,
                'balanceAfter' => $balanceAfter,
                'reversalLedgerId' => $reversalLedgerId,
                'reason' => $reason,
            ],
            'SECURITY',
            mb_substr("Anuló compra manual #{$purchaseId} (-{$pointsToReverse} pt) · Motivo: {$reason}", 0, 255),
            (int)$purchase['branch_id']
        );

        json_response(200, [
            'ok' => true,
            'pointsReversed' => $pointsToReverse,
            'balanceAfter' => $balanceAfter,
        ]);
    } catch (Throwable) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        json_error(500, 'No se pudo anular la compra manual.');
    }
}

if ($method === 'POST' && $action === 'import_xml') {
    $actor = require_permission('caja.operar');
    $body = read_json_body();

    $xmlContent = (string)($body['xml'] ?? '');
    $branchId = (int)($body['branchId'] ?? 0);
    $customerCode = isset($body['customerCode']) && trim((string)$body['customerCode']) !== ''
        ? trim((string)$body['customerCode'])
        : null;

    if ($branchId <= 0 || trim($xmlContent) === '') {
        json_error(400, 'Selecciona una sucursal y un archivo XML válido del SRI.');
    }

    try {
        $parsed = parse_sri_invoice_xml($xmlContent);
        $result = commit_sri_invoice(
            $pdo,
            $parsed,
            $branchId,
            $actor['id'],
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
        json_error(500, 'No se pudo procesar la factura XML del SRI.');
    }
}

if ($method === 'POST' && $action === 'caja') {
    $actor = require_permission('caja.operar');
    $body = read_json_body();

    $code = normalize_customer_code((string)($body['customerCode'] ?? ''));
    $branchId = (int)($body['branchId'] ?? 0);
    $productId = isset($body['productId']) && (int)$body['productId'] > 0 ? (int)$body['productId'] : null;
    $productName = trim((string)($body['productName'] ?? 'Compra general'));
    $quantity = max(1, (int)($body['quantity'] ?? 1));
    $amountDollars = (float)($body['amountDollars'] ?? 0);
    $idempotencyKey = trim((string)($body['idempotencyKey'] ?? ''));
    $amountCents = (int)round($amountDollars * 100);

    if ($code === '' || $branchId <= 0 || $amountCents <= 0 || strlen($idempotencyKey) < 8 || strlen($idempotencyKey) > 128) {
        json_error(400, 'Datos de compra inválidos.');
    }

    if ($productId !== null) {
        $prodSt = $pdo->prepare('SELECT id, name FROM products WHERE id = ? LIMIT 1');
        $prodSt->execute([$productId]);
        $prodRow = $prodSt->fetch();
        if ($prodRow) {
            $productName = (string)$prodRow['name'];
        }
    }

    $pdo->beginTransaction();
    try {
        $exSt = $pdo->prepare('SELECT * FROM purchases WHERE idempotency_key = ? LIMIT 1');
        $exSt->execute([$idempotencyKey]);
        $existing = $exSt->fetch();
        if ($existing) {
            if ((int)$existing['amount_cents'] !== $amountCents) {
                $pdo->rollBack();
                json_error(409, 'La clave de idempotencia ya fue usada con otro monto.');
            }
            $wCur = $pdo->prepare('SELECT current_balance FROM wallet_accounts WHERE id = ? LIMIT 1');
            $wCur->execute([(int)$existing['wallet_id']]);
            $bal = (int)$wCur->fetchColumn();
            $pdo->commit();
            json_response(200, ['replayed' => true, 'purchase' => $existing, 'pointsAfter' => $bal]);
        }

        $bSt = $pdo->prepare('SELECT id, name FROM branches WHERE id = ? AND is_active = 1 LIMIT 1');
        $bSt->execute([$branchId]);
        $branch = $bSt->fetch();
        if (!$branch) {
            $pdo->rollBack();
            json_error(404, 'Sucursal no encontrada o inactiva.');
        }

        $wSt = $pdo->prepare('SELECT id, account_code, current_balance, version, status FROM wallet_accounts WHERE account_code = ? FOR UPDATE');
        $wSt->execute([$code]);
        $wallet = $wSt->fetch();
        if (!$wallet) {
            $pdo->rollBack();
            json_error(404, "No encontramos ninguna tarjeta con código {$code}.");
        }
        if ($wallet['status'] !== 'ACTIVE') {
            $pdo->rollBack();
            json_error(409, "La tarjeta {$wallet['account_code']} está {$wallet['status']}.");
        }

        $walletId = (int)$wallet['id'];
        $balanceBefore = (int)$wallet['current_balance'];
        $balanceAfter = $balanceBefore;

        $pChk = $pdo->prepare('SELECT id FROM redemptions WHERE wallet_id = ? AND status = "PENDING_PICKUP" LIMIT 1');
        $pChk->execute([$walletId]);
        $hasPending = (bool)$pChk->fetch();

        $pointsAwarded = 0;
        $note = '';
        $ledgerEntryId = null;

        if ($balanceBefore >= $pointsPerCard || $hasPending) {
            $note = 'Tarjeta llena: canjea tu premio';
        } elseif ($amountCents >= $minPurchaseCents) {
            $pointsAwarded = 1;
            $balanceAfter = $balanceBefore + 1;

            $insL = $pdo->prepare(
                'INSERT INTO ledger_entries (wallet_id, direction, entry_type, amount, balance_before, balance_after, idempotency_key, reference_type, reference_id, description, actor_user_id, metadata)
                 VALUES (?, "CREDIT", "LOYALTY_EARN", 1, ?, ?, ?, "PURCHASE", ?, ?, ?, ?)'
            );
            $insL->execute([
                $walletId,
                $balanceBefore,
                $balanceAfter,
                'PURCHASE:' . $idempotencyKey,
                $idempotencyKey,
                sprintf('Compra %s x%d en %s ($%.2f)', $productName, $quantity, $branch['name'], $amountCents / 100),
                $actor['id'],
                json_encode(['branchId' => $branchId, 'amountCents' => $amountCents, 'productName' => $productName], JSON_UNESCAPED_UNICODE),
            ]);
            $ledgerEntryId = (int)$pdo->lastInsertId();

            $pdo->prepare('UPDATE wallet_accounts SET current_balance = ?, version = version + 1 WHERE id = ? AND version = ?')
                ->execute([$balanceAfter, $walletId, (int)$wallet['version']]);
        } else {
            $note = 'Menos de $' . number_format($minPurchaseCents / 100, 0);
        }

        $insP = $pdo->prepare(
            'INSERT INTO purchases (wallet_id, branch_id, product_id, product_name, quantity, amount_cents, points_awarded, note, idempotency_key, ledger_entry_id, processed_by_user_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $insP->execute([
            $walletId,
            $branchId,
            $productId,
            mb_substr($productName, 0, 120),
            $quantity,
            $amountCents,
            $pointsAwarded,
            $note,
            $idempotencyKey,
            $ledgerEntryId,
            $actor['id'],
        ]);
        $purchaseId = (int)$pdo->lastInsertId();

        // Asiento contable automático de INGRESO por venta en Caja (101 Caja General -> 401 Ventas Avícolas)
        $accRows = $pdo->query('SELECT id, code FROM accounting_accounts WHERE code IN ("101", "401")')->fetchAll();
        $accMap = [];
        foreach ($accRows as $ar) {
            $accMap[$ar['code']] = (int)$ar['id'];
        }
        if (isset($accMap['101'], $accMap['401'])) {
            $insJ = $pdo->prepare(
                'INSERT INTO journal_entries (entry_date, entry_kind, branch_id, reference, description, amount_cents, status, created_by_user_id)
                 VALUES (CURDATE(), "INCOME", ?, ?, ?, ?, "POSTED", ?)'
            );
            $jDesc = sprintf('Venta Caja #%d: %s x%d (%s)', $purchaseId, $productName, $quantity, $wallet['account_code']);
            $insJ->execute([$branchId, 'CAJA-' . $purchaseId, mb_substr($jDesc, 0, 255), $amountCents, $actor['id']]);
            $jId = (int)$pdo->lastInsertId();

            $insJL = $pdo->prepare('INSERT INTO journal_lines (journal_entry_id, account_id, debit_cents, credit_cents, memo) VALUES (?, ?, ?, ?, ?)');
            $insJL->execute([$jId, $accMap['101'], $amountCents, 0, 'Ingreso efectivo caja']);
            $insJL->execute([$jId, $accMap['401'], 0, $amountCents, mb_substr($productName, 0, 160)]);
        }

        $pdo->commit();

        gw_sync_wallet_pass($pdo, $walletId, false);
        if ($pointsAwarded > 0) {
            notify_customer_point_earned($pdo, $walletId, $pointsAwarded, $balanceAfter, $pointsPerCard, (string)$branch['name'], $amountCents);
            process_pending_referral_bonus($pdo, $walletId, $purchaseId, $actor['id'], $pointsPerCard);
        }

        write_audit_log(
            $actor['id'],
            'PURCHASE_RECORDED',
            'WALLET_ACCOUNT',
            (string)$walletId,
            [
                'purchaseId' => $purchaseId,
                'branchId' => $branchId,
                'productName' => $productName,
                'quantity' => $quantity,
                'amountCents' => $amountCents,
                'pointsAwarded' => $pointsAwarded,
                'balanceAfter' => $balanceAfter,
            ],
            'TRANSACTION',
            sprintf('Venta #%d en %s: %s x%d ($%.2f) -> %s', $purchaseId, $branch['name'], $productName, $quantity, $amountCents / 100, $wallet['account_code']),
            $branchId
        );

        json_response(201, [
            'replayed' => false,
            'purchase' => [
                'id' => $purchaseId,
                'pointsAwarded' => $pointsAwarded,
                'note' => $note,
            ],
            'pointsAfter' => $balanceAfter,
        ]);
    } catch (Throwable) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        json_error(500, 'No se pudo registrar la compra.');
    }
}

if ($method === 'POST' && $action === 'deliver') {
    $actor = require_permission('premios.entregar');
    $body = read_json_body();
    $redemptionId = (int)($body['redemptionId'] ?? 0);
    $branchId = (int)($body['branchId'] ?? 0);

    if ($redemptionId <= 0 || $branchId <= 0) {
        json_error(400, 'Datos de canje inválidos.');
    }

    $pdo->beginTransaction();
    try {
        $bSt = $pdo->prepare('SELECT id, name FROM branches WHERE id = ? AND is_active = 1 LIMIT 1');
        $bSt->execute([$branchId]);
        $branch = $bSt->fetch();
        if (!$branch) {
            $pdo->rollBack();
            json_error(404, 'Sucursal no encontrada.');
        }

        $rSt = $pdo->prepare('SELECT * FROM redemptions WHERE id = ? FOR UPDATE');
        $rSt->execute([$redemptionId]);
        $redemption = $rSt->fetch();
        if (!$redemption) {
            $pdo->rollBack();
            json_error(404, 'Canje no encontrado.');
        }

        if ($redemption['status'] === 'COMPLETED') {
            $pdo->commit();
            json_response(200, ['replayed' => true, 'redemption' => $redemption]);
        }
        if ($redemption['status'] !== 'PENDING_PICKUP') {
            $pdo->rollBack();
            json_error(409, 'Este canje ya no está pendiente.');
        }

        $wSt = $pdo->prepare('SELECT id, current_balance, version, status FROM wallet_accounts WHERE id = ? FOR UPDATE');
        $wSt->execute([(int)$redemption['wallet_id']]);
        $wallet = $wSt->fetch();
        if (!$wallet || $wallet['status'] !== 'ACTIVE') {
            $pdo->rollBack();
            json_error(409, 'La billetera no está activa.');
        }

        $cost = (int)$redemption['amount'];
        $balanceBefore = (int)$wallet['current_balance'];
        if ($balanceBefore < $cost) {
            $pdo->rollBack();
            json_error(409, 'Saldo insuficiente en la billetera para completar el canje.');
        }

        $balanceAfter = $balanceBefore - $cost;

        $insL = $pdo->prepare(
            'INSERT INTO ledger_entries (wallet_id, direction, entry_type, amount, balance_before, balance_after, idempotency_key, reference_type, reference_id, description, actor_user_id, metadata)
             VALUES (?, "DEBIT", "REDEMPTION", ?, ?, ?, ?, "REDEMPTION", ?, ?, ?, ?)'
        );
        $insL->execute([
            (int)$wallet['id'],
            $cost,
            $balanceBefore,
            $balanceAfter,
            'REDEEM:' . $redemptionId,
            (string)$redemptionId,
            sprintf('Canje entregado: %s (%s)', $redemption['reward_title'], $branch['name']),
            $actor['id'],
            json_encode(['branchId' => $branchId, 'voucherCode' => $redemption['voucher_code']], JSON_UNESCAPED_UNICODE),
        ]);
        $ledgerEntryId = (int)$pdo->lastInsertId();

        $pdo->prepare('UPDATE wallet_accounts SET current_balance = ?, version = version + 1 WHERE id = ? AND version = ?')
            ->execute([$balanceAfter, (int)$wallet['id'], (int)$wallet['version']]);

        $pdo->prepare(
            'UPDATE redemptions
             SET status = "COMPLETED", branch_id = ?, ledger_entry_id = ?, processed_by_user_id = ?, delivered_at = UTC_TIMESTAMP(3)
             WHERE id = ?'
        )->execute([$branchId, $ledgerEntryId, $actor['id'], $redemptionId]);

        $pdo->commit();

        gw_sync_wallet_pass($pdo, (int)$wallet['id'], false);

        write_audit_log(
            $actor['id'],
            'REDEMPTION_DELIVERED',
            'REDEMPTION',
            (string)$redemptionId,
            ['walletId' => (int)$wallet['id'], 'branchId' => $branchId, 'ledgerEntryId' => $ledgerEntryId, 'balanceAfter' => $balanceAfter],
            'TRANSACTION',
            "Entregó premio '{$redemption['reward_title']}' en {$branch['name']}",
            $branchId
        );

        json_response(200, ['replayed' => false, 'ok' => true]);
    } catch (Throwable) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        json_error(500, 'No se pudo marcar el premio como retirado.');
    }
}

if ($method === 'PUT' && $action === 'options') {
    $actor = require_permission('premios.configurar');
    $body = read_json_body();
    $options = $body['options'] ?? null;
    if (!is_array($options) || count($options) === 0 || count($options) > 15) {
        json_error(400, 'Ingresa al menos una opción de premio.');
    }

    $clean = [];
    foreach ($options as $opt) {
        $t = trim((string)$opt);
        if ($t !== '') {
            $clean[] = mb_substr($t, 0, 160);
        }
    }
    if ($clean === []) {
        json_error(400, 'Ingresa al menos una opción válida.');
    }

    $pdo->beginTransaction();
    try {
        $pdo->exec('UPDATE reward_options SET is_active = 0 WHERE is_active = 1');
        $ins = $pdo->prepare('INSERT INTO reward_options (title, points_required, is_active, sort_order) VALUES (?, ?, 1, ?)');
        foreach ($clean as $idx => $title) {
            $ins->execute([$title, $pointsPerCard, $idx + 1]);
        }
        $pdo->commit();

        write_audit_log($actor['id'], 'REWARD_OPTIONS_UPDATED', 'REWARD_OPTIONS', 'CATALOG', ['options' => $clean], 'ADMIN', 'Actualizó opciones de premios');
        json_response(200, ['ok' => true]);
    } catch (Throwable) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        json_error(500, 'No se pudieron guardar las opciones.');
    }
}

/* ---------- ROLES DINÁMICOS, USUARIOS INTERNOS E IPs AUTORIZADAS ---------- */
if ($action === 'roles') {
    if ($method === 'GET') {
        require_permission('roles.gestionar');
        $roles = $pdo->query('SELECT id, code, name, description, permissions, is_system, created_at FROM roles ORDER BY is_system DESC, id ASC')->fetchAll();
        foreach ($roles as &$r) {
            $r['permissions'] = json_decode((string)$r['permissions'], true) ?: [];
        }
        unset($r);

        $staff = $pdo->query(
            'SELECT u.id, u.email, u.full_name, u.phone, u.role, u.branch_id, u.is_active, b.name AS branch_name
             FROM users u
             LEFT JOIN branches b ON b.id = u.branch_id
             WHERE u.role <> "CUSTOMER"
             ORDER BY u.id ASC'
        )->fetchAll();

        $branches = $pdo->query('SELECT id, name, allowed_ips FROM branches WHERE is_active = 1 ORDER BY id ASC')->fetchAll();
        $currentIp = client_ip();

        json_response(200, [
            'roles' => $roles,
            'staff' => $staff,
            'branches' => $branches,
            'currentIp' => $currentIp,
            'detectedBranch' => detect_branch_by_ip($currentIp),
        ]);
    }

    if ($method === 'POST') {
        $actor = require_permission('roles.gestionar');
        $body = read_json_body();
        $code = strtoupper(preg_replace('/[^A-Za-z0-9_]/', '_', trim((string)($body['code'] ?? ''))) ?? '');
        $name = trim((string)($body['name'] ?? ''));
        $description = trim((string)($body['description'] ?? ''));
        $permissions = $body['permissions'] ?? [];

        if (strlen($code) < 2 || strlen($code) > 48 || mb_strlen($name) < 2) {
            json_error(400, 'Código y nombre del rol son obligatorios.');
        }
        if (!is_array($permissions) || count($permissions) === 0) {
            json_error(400, 'Selecciona al menos un permiso para el rol.');
        }

        $chk = $pdo->prepare('SELECT id FROM roles WHERE code = ? LIMIT 1');
        $chk->execute([$code]);
        if ($chk->fetch()) {
            json_error(409, 'Ya existe un rol con ese código.');
        }

        $cleanPerms = array_values(array_unique(array_map('strval', $permissions)));
        $ins = $pdo->prepare('INSERT INTO roles (code, name, description, permissions, is_system) VALUES (?, ?, ?, ?, 0)');
        $ins->execute([$code, mb_substr($name, 0, 100), mb_substr($description, 0, 255), json_encode($cleanPerms)]);

        write_audit_log($actor['id'], 'ROLE_CREATED', 'ROLE', $code, ['permissions' => $cleanPerms], 'ADMIN', "Creó rol {$name} ({$code})");
        json_response(201, ['ok' => true, 'code' => $code]);
    }

    if ($method === 'PUT') {
        $actor = require_permission('roles.gestionar');
        $body = read_json_body();
        $code = strtoupper(trim((string)($body['code'] ?? '')));
        $name = isset($body['name']) ? trim((string)$body['name']) : null;
        $description = isset($body['description']) ? trim((string)$body['description']) : null;
        $permissions = $body['permissions'] ?? [];
        if ($code === 'ADMIN' || $code === 'CUSTOMER') {
            json_error(400, 'Este rol del sistema no se puede modificar así.');
        }
        if (!is_array($permissions) || count($permissions) === 0) {
            json_error(400, 'Selecciona al menos un permiso.');
        }

        $chk = $pdo->prepare('SELECT id, name, description FROM roles WHERE code = ? LIMIT 1');
        $chk->execute([$code]);
        $existing = $chk->fetch();
        if (!$existing) {
            json_error(404, 'Rol no encontrado.');
        }

        $cleanPerms = array_values(array_unique(array_map('strval', $permissions)));
        $newName = ($name !== null && mb_strlen($name) >= 2) ? mb_substr($name, 0, 100) : (string)$existing['name'];
        $newDesc = $description !== null ? mb_substr($description, 0, 255) : (string)$existing['description'];
        $pdo->prepare('UPDATE roles SET name = ?, description = ?, permissions = ? WHERE code = ?')
            ->execute([$newName, $newDesc, json_encode($cleanPerms), $code]);
        write_audit_log($actor['id'], 'ROLE_UPDATED', 'ROLE', $code, ['name' => $newName, 'permissions' => $cleanPerms], 'ADMIN', "Actualizó rol {$code}");
        json_response(200, ['ok' => true]);
    }

    if ($method === 'DELETE') {
        $actor = require_permission('roles.gestionar');
        $body = read_json_body();
        $code = strtoupper(trim((string)($body['code'] ?? ($_GET['code'] ?? ''))));
        if ($code === '') {
            json_error(400, 'Código de rol requerido.');
        }
        $chk = $pdo->prepare('SELECT id, name, is_system FROM roles WHERE code = ? LIMIT 1');
        $chk->execute([$code]);
        $roleRow = $chk->fetch();
        if (!$roleRow) {
            json_error(404, 'Rol no encontrado.');
        }
        if ((int)$roleRow['is_system'] === 1) {
            json_error(400, 'No se puede eliminar un rol base del sistema.');
        }
        $inUse = $pdo->prepare('SELECT COUNT(*) FROM users WHERE role = ?');
        $inUse->execute([$code]);
        if ((int)$inUse->fetchColumn() > 0) {
            json_error(409, 'Hay usuarios asignados a este rol. Cámbiales el rol antes de eliminarlo.');
        }
        $pdo->prepare('DELETE FROM roles WHERE code = ? AND is_system = 0')->execute([$code]);
        write_audit_log($actor['id'], 'ROLE_DELETED', 'ROLE', $code, ['name' => $roleRow['name']], 'SECURITY', "Eliminó rol personalizado {$code}");
        json_response(200, ['ok' => true]);
    }
}

if ($action === 'staff_user' && $method === 'POST') {
    $actor = require_permission('usuarios.gestionar');
    $body = read_json_body();
    $fullName = trim((string)($body['fullName'] ?? ''));
    $email = strtolower(trim((string)($body['email'] ?? '')));
    $phone = trim((string)($body['phone'] ?? ''));
    $roleCode = strtoupper(trim((string)($body['role'] ?? '')));
    $branchId = isset($body['branchId']) && (int)$body['branchId'] > 0 ? (int)$body['branchId'] : null;
    $password = (string)($body['password'] ?? '');

    if (mb_strlen($fullName) < 2 || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 6 || $roleCode === '' || $roleCode === 'CUSTOMER') {
        json_error(400, 'Datos inválidos para usuario interno.');
    }

    $rChk = $pdo->prepare('SELECT code FROM roles WHERE code = ? LIMIT 1');
    $rChk->execute([$roleCode]);
    if (!$rChk->fetch()) {
        json_error(404, 'El rol seleccionado no existe.');
    }

    $uChk = $pdo->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
    $uChk->execute([$email]);
    if ($uChk->fetch()) {
        json_error(409, 'Ese correo ya existe.');
    }

    $hash = password_hash($password, PASSWORD_DEFAULT);
    $ins = $pdo->prepare('INSERT INTO users (email, full_name, phone, password_hash, role, branch_id) VALUES (?, ?, ?, ?, ?, ?)');
    $ins->execute([$email, $fullName, $phone ?: null, $hash, $roleCode, $branchId]);
    $newId = (int)$pdo->lastInsertId();

    write_audit_log($actor['id'], 'STAFF_USER_CREATED', 'USER', (string)$newId, ['email' => $email, 'role' => $roleCode, 'branchId' => $branchId], 'ADMIN', "Creó usuario {$email} con rol {$roleCode}");
    json_response(201, ['ok' => true, 'id' => $newId]);
}

if ($action === 'staff_role' && $method === 'PUT') {
    $actor = require_permission('usuarios.gestionar');
    $body = read_json_body();
    $userId = (int)($body['userId'] ?? 0);
    $roleCode = strtoupper(trim((string)($body['role'] ?? '')));
    if ($userId <= 0 || $roleCode === '' || $roleCode === 'CUSTOMER' || $userId === $actor['id']) {
        json_error(400, 'Operación inválida sobre usuario.');
    }
    $rChk = $pdo->prepare('SELECT code FROM roles WHERE code = ? LIMIT 1');
    $rChk->execute([$roleCode]);
    if (!$rChk->fetch()) {
        json_error(404, 'El rol seleccionado no existe.');
    }
    $pdo->prepare('UPDATE users SET role = ? WHERE id = ? AND role <> "CUSTOMER"')->execute([$roleCode, $userId]);
    write_audit_log($actor['id'], 'USER_ROLE_CHANGED', 'USER', (string)$userId, ['newRole' => $roleCode], 'SECURITY', "Cambió rol de usuario #{$userId} a {$roleCode}");
    json_response(200, ['ok' => true]);
}

if ($action === 'staff_update' && $method === 'PUT') {
    $actor = require_permission('usuarios.gestionar');
    $body = read_json_body();
    $userId = (int)($body['userId'] ?? 0);
    if ($userId <= 0) {
        json_error(400, 'Usuario inválido.');
    }

    $st = $pdo->prepare('SELECT id, email, role, branch_id, is_active FROM users WHERE id = ? AND role <> "CUSTOMER" LIMIT 1');
    $st->execute([$userId]);
    $target = $st->fetch();
    if (!$target) {
        json_error(404, 'Usuario interno no encontrado.');
    }

    $newRole = isset($body['role']) ? strtoupper(trim((string)$body['role'])) : (string)$target['role'];
    $newBranchId = array_key_exists('branchId', $body)
        ? ((int)$body['branchId'] > 0 ? (int)$body['branchId'] : null)
        : ($target['branch_id'] !== null ? (int)$target['branch_id'] : null);
    $newActive = array_key_exists('isActive', $body) ? ((bool)$body['isActive'] ? 1 : 0) : (int)$target['is_active'];
    $newPassword = isset($body['newPassword']) ? (string)$body['newPassword'] : '';

    if ($userId === $actor['id']) {
        if ($newActive === 0 || $newRole !== (string)$target['role']) {
            json_error(400, 'No puedes cambiar tu propio rol ni desactivar tu propia cuenta.');
        }
    }

    if ($newRole === '' || $newRole === 'CUSTOMER') {
        json_error(400, 'Rol inválido para usuario interno.');
    }
    $rChk = $pdo->prepare('SELECT code FROM roles WHERE code = ? LIMIT 1');
    $rChk->execute([$newRole]);
    if (!$rChk->fetch()) {
        json_error(404, 'El rol seleccionado no existe.');
    }
    if ($newBranchId !== null) {
        $bChk = $pdo->prepare('SELECT id FROM branches WHERE id = ? LIMIT 1');
        $bChk->execute([$newBranchId]);
        if (!$bChk->fetch()) {
            json_error(404, 'La sucursal seleccionada no existe.');
        }
    }
    if ($newPassword !== '' && strlen($newPassword) < 6) {
        json_error(400, 'La nueva contraseña debe tener al menos 6 caracteres.');
    }

    if ($newPassword !== '') {
        $hash = password_hash($newPassword, PASSWORD_DEFAULT);
        $pdo->prepare('UPDATE users SET role = ?, branch_id = ?, is_active = ?, password_hash = ? WHERE id = ?')
            ->execute([$newRole, $newBranchId, $newActive, $hash, $userId]);
    } else {
        $pdo->prepare('UPDATE users SET role = ?, branch_id = ?, is_active = ? WHERE id = ?')
            ->execute([$newRole, $newBranchId, $newActive, $userId]);
    }

    // Revocar sesiones activas inmediatamente al desactivar o restablecer contraseña
    if ($newActive === 0 || $newPassword !== '') {
        $pdo->prepare('UPDATE user_sessions SET revoked_at = UTC_TIMESTAMP(3) WHERE user_id = ? AND revoked_at IS NULL')
            ->execute([$userId]);
    }

    write_audit_log(
        $actor['id'],
        'STAFF_USER_UPDATED',
        'USER',
        (string)$userId,
        [
            'email' => $target['email'],
            'role' => $newRole,
            'branchId' => $newBranchId,
            'isActive' => (bool)$newActive,
            'passwordReset' => $newPassword !== '',
        ],
        'SECURITY',
        "Actualizó usuario interno {$target['email']} (rol={$newRole}, activo={$newActive})" . ($newPassword !== '' ? ' + clave restablecida' : '')
    );

    json_response(200, ['ok' => true]);
}

if ($action === 'branch_ips' && $method === 'PUT') {
    $actor = require_permission('roles.gestionar');
    $body = read_json_body();
    $branchId = (int)($body['branchId'] ?? 0);
    $allowedIps = trim((string)($body['allowedIps'] ?? ''));
    if ($branchId <= 0 || $allowedIps === '') {
        json_error(400, 'Sucursal e IPs autorizadas requeridas.');
    }
    $pdo->prepare('UPDATE branches SET allowed_ips = ? WHERE id = ?')->execute([substr($allowedIps, 0, 255), $branchId]);
    write_audit_log($actor['id'], 'BRANCH_IPS_UPDATED', 'BRANCH', (string)$branchId, ['allowedIps' => $allowedIps], 'SECURITY', "Actualizó IPs autorizadas de sucursal #{$branchId}", $branchId);
    json_response(200, ['ok' => true]);
}

/* ---------- TRACKER DE CLICS UI & AUDITORÍA FORENSE ---------- */
if ($method === 'POST' && $action === 'track') {
    $user = current_user();
    if ($user === null) {
        json_response(200, ['ok' => true]);
    }
    $body = read_json_body();
    $target = trim((string)($body['target'] ?? ''));
    $label = trim((string)($body['label'] ?? ''));

    if ($target !== '') {
        write_audit_log(
            $user['id'],
            'UI_CLICK',
            'UI',
            substr($target, 0, 64),
            ['label' => mb_substr($label, 0, 100), 'selectedBranchId' => isset($body['branchId']) ? (int)$body['branchId'] : null],
            'CLICK',
            mb_substr("Clic en: {$label}", 0, 255),
            null
        );
    }
    json_response(200, ['ok' => true]);
}

if ($method === 'GET' && $action === 'audit') {
    require_permission('auditoria.ver');

    $userFilter = trim((string)($_GET['user'] ?? ''));
    $category = strtoupper(trim((string)($_GET['category'] ?? 'ALL')));
    $onlySuspicious = ($_GET['onlySuspicious'] ?? '0') === '1';

    $runs = $pdo->query(
        'SELECT r.id, r.total_wallets_checked, r.mismatched_wallets, r.total_discrepancy_amount,
                r.status, r.created_at, u.full_name AS executed_by_name
         FROM reconciliation_runs r
         INNER JOIN users u ON u.id = r.executed_by_user_id
         ORDER BY r.created_at DESC
         LIMIT 15'
    )->fetchAll();

    $sql = 'SELECT a.id, a.event_category, a.action, a.target_type, a.target_id,
                   a.ip_address, a.ip_authorized, a.details_text, a.created_at,
                   u.email AS actor_email, u.full_name AS actor_name, u.role AS actor_role,
                   b.name AS branch_name
            FROM audit_logs a
            LEFT JOIN users u ON u.id = a.actor_user_id
            LEFT JOIN branches b ON b.id = a.branch_id
            WHERE 1=1';
    $params = [];

    if ($userFilter !== '') {
        $sql .= ' AND (LOWER(COALESCE(u.email, "")) LIKE ? OR LOWER(COALESCE(u.full_name, "")) LIKE ?)';
        $like = '%' . strtolower($userFilter) . '%';
        $params[] = $like;
        $params[] = $like;
    }
    if ($category !== 'ALL' && in_array($category, ['CLICK', 'AUTH', 'TRANSACTION', 'ACCOUNTING', 'SECURITY', 'ADMIN', 'SYSTEM'], true)) {
        $sql .= ' AND a.event_category = ?';
        $params[] = $category;
    }
    if ($onlySuspicious) {
        $sql .= ' AND a.ip_authorized = 0';
    }

    $sql .= ' ORDER BY a.created_at DESC, a.id DESC LIMIT 120';
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $logs = $st->fetchAll();

    json_response(200, ['runs' => $runs, 'auditLogs' => $logs, 'currentIp' => client_ip()]);
}

if ($method === 'POST' && $action === 'reconcile') {
    $actor = require_permission('reconciliar.ejecutar');

    $balanceRows = $pdo->query(
        'SELECT w.id AS walletId, w.account_code AS accountCode, w.current_balance AS cachedBalance,
                COALESCE(SUM(CASE WHEN l.direction = "CREDIT" THEN l.amount WHEN l.direction = "DEBIT" THEN -l.amount ELSE 0 END), 0) AS computedBalance
         FROM wallet_accounts w
         LEFT JOIN ledger_entries l ON l.wallet_id = w.id
         GROUP BY w.id, w.account_code, w.current_balance'
    )->fetchAll();

    $chainRows = $pdo->query(
        'WITH ordered_entries AS (
            SELECT id, wallet_id, balance_before, balance_after,
                   LAG(balance_after) OVER (PARTITION BY wallet_id ORDER BY id ASC) AS prev_balance_after
            FROM ledger_entries
         )
         SELECT id, wallet_id, prev_balance_after, balance_before, balance_after
         FROM ordered_entries
         WHERE (prev_balance_after IS NOT NULL AND prev_balance_after <> balance_before)
            OR balance_before < 0 OR balance_after < 0'
    )->fetchAll();

    $mismatches = [];
    $totalDiscrepancy = 0;
    foreach ($balanceRows as $row) {
        $cached = (int)$row['cachedBalance'];
        $computed = (int)$row['computedBalance'];
        $diff = $cached - $computed;
        if ($diff !== 0 || $cached < 0) {
            $mismatches[] = [
                'walletId' => (int)$row['walletId'],
                'accountCode' => $row['accountCode'],
                'cachedBalance' => $cached,
                'computedBalance' => $computed,
                'discrepancy' => $diff,
            ];
            $totalDiscrepancy += abs($diff);
        }
    }

    $status = ($mismatches === [] && $chainRows === []) ? 'MATCHED' : 'DISCREPANCY_FOUND';

    $ins = $pdo->prepare(
        'INSERT INTO reconciliation_runs (executed_by_user_id, total_wallets_checked, mismatched_wallets, total_discrepancy_amount, status, details)
         VALUES (?, ?, ?, ?, ?, ?)'
    );
    $ins->execute([
        $actor['id'],
        count($balanceRows),
        count($mismatches),
        $totalDiscrepancy,
        $status,
        json_encode(['mismatches' => $mismatches, 'chainBreaksCount' => count($chainRows)], JSON_UNESCAPED_UNICODE),
    ]);
    $runId = (int)$pdo->lastInsertId();

    write_audit_log(
        $actor['id'],
        'RECONCILIATION_RUN',
        'RECONCILIATION',
        (string)$runId,
        ['totalWalletsChecked' => count($balanceRows), 'mismatchedWallets' => count($mismatches), 'status' => $status],
        'ADMIN',
        "Ejecutó conciliación de billetera: {$status}"
    );

    json_response(201, [
        'result' => [
            'id' => $runId,
            'totalWalletsChecked' => count($balanceRows),
            'mismatchedWallets' => count($mismatches),
            'status' => $status,
        ],
    ]);
}

/* ---------- GESTIÓN DEL SITIO: BANNER, WHATSAPP, PROMOS, SUCURSALES Y PRECIOS ---------- */
if ($method === 'GET' && $action === 'site_config') {
    require_permission('sitio.gestionar');
    ensure_growth_schema($pdo);
    $schemaMissing = false;
    $siteSettings = default_site_settings();
    $promotions = [];
    $faqs = [];

    try {
        $siteSettings = load_site_settings($pdo);
        $promotions = $pdo->query(
            'SELECT id, title, description, price_cents, original_price_cents, badge_text, image_url, sort_order, is_active, created_at
             FROM promotions
             ORDER BY sort_order ASC, id DESC'
        )->fetchAll();
    } catch (Throwable) {
        $schemaMissing = true;
    }

    try {
        $faqs = $pdo->query('SELECT id, question, answer, sort_order, is_active FROM faqs ORDER BY sort_order ASC, id ASC')->fetchAll();
    } catch (Throwable) {
        $faqs = [];
    }

    $branches = $pdo->query('SELECT id, code, name, address, schedule, maps_url, is_active FROM branches ORDER BY id ASC')->fetchAll();
    $products = [];
    try {
        $products = $pdo->query('SELECT id, sku, name, unit_price_cents, is_active FROM products ORDER BY id ASC')->fetchAll();
    } catch (Throwable) {
        $products = [];
    }

    json_response(200, [
        'schemaMissing' => $schemaMissing,
        'googleWalletConfigured' => gw_is_configured(),
        'siteSettings' => $siteSettings,
        'promotions' => $promotions,
        'branches' => $branches,
        'products' => $products,
        'faqs' => $faqs,
    ]);
}

if ($method === 'PUT' && $action === 'site_settings') {
    $actor = require_permission('sitio.gestionar');
    $body = read_json_body();

    $bannerEnabled = !empty($body['promo_banner_enabled']) && $body['promo_banner_enabled'] !== '0' ? '1' : '0';
    $bannerText = mb_substr(trim((string)($body['promo_banner_text'] ?? '')), 0, 240);
    $whatsappNumber = preg_replace('/\D+/', '', trim((string)($body['whatsapp_number'] ?? ''))) ?? '';
    if (strlen($whatsappNumber) === 10 && str_starts_with($whatsappNumber, '0')) {
        $whatsappNumber = '593' . substr($whatsappNumber, 1);
    } elseif (strlen($whatsappNumber) === 9 && str_starts_with($whatsappNumber, '9')) {
        $whatsappNumber = '593' . $whatsappNumber;
    }
    $whatsappMessage = mb_substr(trim((string)($body['whatsapp_message'] ?? 'Holaa, quiero comprar en la sucursal...')), 0, 240);
    $supportEmail = strtolower(trim((string)($body['support_email'] ?? '')));

    if ($whatsappNumber !== '' && (strlen($whatsappNumber) < 8 || strlen($whatsappNumber) > 15)) {
        json_error(400, 'El número de WhatsApp debe incluir código de país (ej. 593991234567).');
    }
    if ($supportEmail !== '' && !filter_var($supportEmail, FILTER_VALIDATE_EMAIL)) {
        json_error(400, 'El correo de soporte no es válido.');
    }

    $pairs = [
        'promo_banner_enabled' => $bannerEnabled,
        'promo_banner_text' => $bannerText,
        'whatsapp_number' => $whatsappNumber,
        'whatsapp_message' => $whatsappMessage !== '' ? $whatsappMessage : 'Holaa, quiero comprar en la sucursal...',
        'support_email' => $supportEmail !== '' ? $supportEmail : 'soporte@avicoladiloch.com',
    ];

    try {
        $st = $pdo->prepare(
            'INSERT INTO site_settings (setting_key, setting_value, updated_by_user_id)
             VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by_user_id = VALUES(updated_by_user_id)'
        );
        foreach ($pairs as $k => $v) {
            $st->execute([$k, $v, $actor['id']]);
        }
    } catch (Throwable) {
        json_error(500, 'Ejecuta primero database/003_admin_cms_promos.sql en phpMyAdmin.');
    }

    write_audit_log($actor['id'], 'SITE_SETTINGS_UPDATED', 'SITE_SETTINGS', 'GLOBAL', $pairs, 'ADMIN', 'Actualizó banner promocional y contacto WhatsApp/Soporte');
    json_response(200, ['ok' => true, 'siteSettings' => $pairs]);
}

if ($method === 'PUT' && ($action === 'branch_schedule' || $action === 'branch_update')) {
    $actor = require_permission('sitio.gestionar');
    $body = read_json_body();
    $branchId = (int)($body['branchId'] ?? 0);
    $schedule = mb_substr(trim((string)($body['schedule'] ?? '')), 0, 120);

    if ($branchId <= 0 || mb_strlen($schedule) < 3) {
        json_error(400, 'Sucursal y horario de atención son obligatorios.');
    }

    $chk = $pdo->prepare('SELECT id, name, address, schedule, maps_url, is_active FROM branches WHERE id = ? LIMIT 1');
    $chk->execute([$branchId]);
    $branch = $chk->fetch();
    if (!$branch) {
        json_error(404, 'Sucursal no encontrada.');
    }

    $name = array_key_exists('name', $body) ? mb_substr(trim((string)$body['name']), 0, 100) : (string)$branch['name'];
    $address = array_key_exists('address', $body) ? mb_substr(trim((string)$body['address']), 0, 200) : (string)$branch['address'];
    $mapsUrl = array_key_exists('mapsUrl', $body) ? mb_substr(trim((string)$body['mapsUrl']), 0, 255) : (string)$branch['maps_url'];
    $isActive = array_key_exists('isActive', $body) ? ((bool)$body['isActive'] ? 1 : 0) : (int)$branch['is_active'];

    if (mb_strlen($name) < 2 || mb_strlen($address) < 4) {
        json_error(400, 'Nombre y dirección de la sucursal son obligatorios.');
    }
    if ($mapsUrl !== '' && !preg_match('#^https://(maps\.app\.goo\.gl/|(www\.)?google\.com/maps)#i', $mapsUrl)) {
        json_error(400, 'El enlace de Google Maps debe empezar con https://maps.app.goo.gl/ o https://www.google.com/maps.');
    }

    $pdo->prepare('UPDATE branches SET name = ?, address = ?, schedule = ?, maps_url = ?, is_active = ? WHERE id = ?')
        ->execute([$name, $address, $schedule, $mapsUrl, $isActive, $branchId]);

    write_audit_log(
        $actor['id'],
        'BRANCH_UPDATED',
        'BRANCH',
        (string)$branchId,
        ['name' => $name, 'address' => $address, 'schedule' => $schedule, 'mapsUrl' => $mapsUrl, 'isActive' => (bool)$isActive],
        'ADMIN',
        "Actualizó sucursal {$name} (activo={$isActive}): {$schedule}",
        $branchId
    );
    json_response(200, ['ok' => true]);
}

if ($method === 'POST' && $action === 'branch_create') {
    $actor = require_permission('sitio.gestionar');
    $body = read_json_body();
    $name = mb_substr(trim((string)($body['name'] ?? '')), 0, 100);
    $address = mb_substr(trim((string)($body['address'] ?? '')), 0, 200);
    $schedule = mb_substr(trim((string)($body['schedule'] ?? '')), 0, 120);
    $mapsUrl = mb_substr(trim((string)($body['mapsUrl'] ?? '')), 0, 255);

    if (mb_strlen($name) < 2 || mb_strlen($address) < 4 || mb_strlen($schedule) < 3) {
        json_error(400, 'Nombre, dirección y horario de la nueva sucursal son obligatorios.');
    }
    if ($mapsUrl !== '' && !preg_match('#^https://(maps\.app\.goo\.gl/|(www\.)?google\.com/maps)#i', $mapsUrl)) {
        json_error(400, 'El enlace de Google Maps debe empezar con https://maps.app.goo.gl/ o https://www.google.com/maps.');
    }

    $ascii = function_exists('iconv') ? (@iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name) ?: $name) : $name;
    $slug = strtoupper(preg_replace('/[^A-Za-z0-9]+/', '_', $ascii) ?? 'SUCURSAL');
    $slug = trim($slug, '_');
    if ($slug === '') {
        $slug = 'SUCURSAL';
    }
    $code = substr($slug, 0, 24);
    $suffix = 1;
    $chk = $pdo->prepare('SELECT id FROM branches WHERE code = ? LIMIT 1');
    while (true) {
        $chk->execute([$code]);
        if (!$chk->fetch()) {
            break;
        }
        $suffix++;
        $code = substr($slug, 0, 20) . '_' . $suffix;
    }

    $ins = $pdo->prepare(
        'INSERT INTO branches (code, name, address, schedule, maps_url, allowed_ips, is_active)
         VALUES (?, ?, ?, ?, ?, "", 1)'
    );
    $ins->execute([$code, $name, $address, $schedule, $mapsUrl]);
    $newId = (int)$pdo->lastInsertId();

    write_audit_log(
        $actor['id'],
        'BRANCH_CREATED',
        'BRANCH',
        (string)$newId,
        ['code' => $code, 'name' => $name, 'address' => $address, 'schedule' => $schedule],
        'ADMIN',
        "Agregó nueva sucursal: {$name}",
        $newId
    );
    json_response(201, ['ok' => true, 'id' => $newId, 'code' => $code]);
}

if ($method === 'POST' && $action === 'promo_upload') {
    $actor = require_permission('sitio.gestionar');

    if (!isset($_FILES['image']) || !is_array($_FILES['image'])) {
        json_error(400, 'Selecciona una imagen para subir.');
    }
    $file = $_FILES['image'];
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        json_error(400, 'Error al subir la imagen. Intenta con otro archivo (máx. 5 MB).');
    }
    $size = (int)($file['size'] ?? 0);
    if ($size <= 0 || $size > 5 * 1024 * 1024) {
        json_error(400, 'La imagen debe pesar máximo 5 MB.');
    }

    $tmpPath = (string)($file['tmp_name'] ?? '');
    if ($tmpPath === '' || !is_uploaded_file($tmpPath)) {
        json_error(400, 'Archivo subido inválido.');
    }

    $imgInfo = @getimagesize($tmpPath);
    if ($imgInfo === false || empty($imgInfo['mime'])) {
        json_error(400, 'Solo se permiten imágenes JPG, PNG o WebP válidas.');
    }
    $mime = (string)$imgInfo['mime'];
    if (class_exists('finfo')) {
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $detectedMime = (string)$finfo->file($tmpPath);
        if ($detectedMime !== '' && $detectedMime !== $mime) {
            json_error(400, 'El archivo no coincide con un formato de imagen válido.');
        }
    }
    $allowed = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];
    if (!isset($allowed[$mime])) {
        json_error(400, 'Solo se permiten imágenes JPG, PNG o WebP.');
    }

    $destDir = __DIR__ . '/../uploads/promos';
    if (!is_dir($destDir) && !@mkdir($destDir, 0755, true)) {
        json_error(500, 'No se pudo preparar la carpeta de imágenes en el servidor.');
    }

    $fileName = 'promo_' . bin2hex(random_bytes(12)) . '.' . $allowed[$mime];
    $destPath = $destDir . '/' . $fileName;
    if (!move_uploaded_file($tmpPath, $destPath)) {
        json_error(500, 'No se pudo guardar la imagen en el servidor.');
    }

    $imageUrl = 'uploads/promos/' . $fileName;
    write_audit_log($actor['id'], 'PROMO_IMAGE_UPLOADED', 'PROMOTION', $fileName, ['mime' => $mime, 'size' => $size], 'ADMIN', "Subió imagen de promoción {$fileName}");
    json_response(201, ['ok' => true, 'imageUrl' => $imageUrl]);
}

if ($method === 'POST' && $action === 'promo_save') {
    $actor = require_permission('sitio.gestionar');
    $body = read_json_body();

    $id = (int)($body['id'] ?? 0);
    $title = mb_substr(trim((string)($body['title'] ?? '')), 0, 140);
    $description = mb_substr(trim((string)($body['description'] ?? '')), 0, 400);
    $priceDollars = (float)($body['priceDollars'] ?? 0);
    $origRaw = $body['originalPriceDollars'] ?? null;
    $origCents = ($origRaw !== null && $origRaw !== '' && (float)$origRaw > 0) ? (int)round((float)$origRaw * 100) : null;
    $badgeText = mb_substr(trim((string)($body['badgeText'] ?? 'PROMO')), 0, 40);
    $imageUrl = trim((string)($body['imageUrl'] ?? ''));
    $sortOrder = max(0, (int)($body['sortOrder'] ?? 0));
    $isActive = array_key_exists('isActive', $body) ? ((bool)$body['isActive'] ? 1 : 0) : 1;

    if (mb_strlen($title) < 2) {
        json_error(400, 'Escribe un título para la promoción.');
    }
    if ($priceDollars < 0 || $priceDollars > 10000) {
        json_error(400, 'Precio promocional inválido.');
    }
    if ($imageUrl !== '' && !preg_match('#^(uploads/promos/[a-zA-Z0-9._-]+|images/[a-zA-Z0-9._-]+)$#', $imageUrl)) {
        json_error(400, 'Ruta de imagen inválida. Sube la imagen desde el panel.');
    }

    $priceCents = (int)round($priceDollars * 100);

    try {
        if ($id > 0) {
            $oldSt = $pdo->prepare('SELECT id, image_url FROM promotions WHERE id = ? LIMIT 1');
            $oldSt->execute([$id]);
            $old = $oldSt->fetch();
            if (!$old) {
                json_error(404, 'Promoción no encontrada.');
            }
            $pdo->prepare(
                'UPDATE promotions
                 SET title = ?, description = ?, price_cents = ?, original_price_cents = ?, badge_text = ?, image_url = ?, sort_order = ?, is_active = ?
                 WHERE id = ?'
            )->execute([$title, $description, $priceCents, $origCents, $badgeText, $imageUrl, $sortOrder, $isActive, $id]);

            $oldImg = (string)($old['image_url'] ?? '');
            if ($oldImg !== '' && $oldImg !== $imageUrl) {
                safe_delete_promo_image($oldImg);
            }
            write_audit_log($actor['id'], 'PROMO_UPDATED', 'PROMOTION', (string)$id, ['title' => $title, 'priceCents' => $priceCents, 'isActive' => (bool)$isActive], 'ADMIN', "Editó promoción: {$title}");
            json_response(200, ['ok' => true, 'id' => $id]);
        }

        $ins = $pdo->prepare(
            'INSERT INTO promotions (title, description, price_cents, original_price_cents, badge_text, image_url, sort_order, is_active, created_by_user_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $ins->execute([$title, $description, $priceCents, $origCents, $badgeText, $imageUrl, $sortOrder, $isActive, $actor['id']]);
        $newId = (int)$pdo->lastInsertId();
        write_audit_log($actor['id'], 'PROMO_CREATED', 'PROMOTION', (string)$newId, ['title' => $title, 'priceCents' => $priceCents], 'ADMIN', "Creó promoción: {$title}");
        json_response(201, ['ok' => true, 'id' => $newId]);
    } catch (Throwable) {
        json_error(500, 'No se pudo guardar la promoción. Verifica que database/003_admin_cms_promos.sql esté aplicado en phpMyAdmin.');
    }
}

if ($method === 'DELETE' && $action === 'promo_delete') {
    $actor = require_permission('sitio.gestionar');
    $body = read_json_body();
    $id = (int)($body['id'] ?? ($_GET['id'] ?? 0));
    if ($id <= 0) {
        json_error(400, 'ID de promoción inválido.');
    }

    $st = $pdo->prepare('SELECT id, title, image_url FROM promotions WHERE id = ? LIMIT 1');
    $st->execute([$id]);
    $promo = $st->fetch();
    if (!$promo) {
        json_error(404, 'Promoción no encontrada.');
    }

    $pdo->prepare('DELETE FROM promotions WHERE id = ?')->execute([$id]);
    safe_delete_promo_image((string)($promo['image_url'] ?? ''));

    write_audit_log($actor['id'], 'PROMO_DELETED', 'PROMOTION', (string)$id, ['title' => $promo['title']], 'ADMIN', "Eliminó promoción: {$promo['title']}");
    json_response(200, ['ok' => true]);
}

if ($method === 'POST' && $action === 'product_save') {
    $actor = require_permission('sitio.gestionar');
    $body = read_json_body();
    $id = (int)($body['id'] ?? 0);
    $sku = strtoupper(preg_replace('/[^A-Za-z0-9_-]/', '', trim((string)($body['sku'] ?? ''))) ?? '');
    $name = mb_substr(trim((string)($body['name'] ?? '')), 0, 120);
    $priceDollars = (float)($body['priceDollars'] ?? 0);
    $isActive = array_key_exists('isActive', $body) ? ((bool)$body['isActive'] ? 1 : 0) : 1;

    if (mb_strlen($name) < 2 || $priceDollars <= 0 || $priceDollars > 10000) {
        json_error(400, 'Nombre y precio válido son obligatorios.');
    }
    $priceCents = (int)round($priceDollars * 100);

    if ($id > 0) {
        $chk = $pdo->prepare('SELECT id, sku, name FROM products WHERE id = ? LIMIT 1');
        $chk->execute([$id]);
        if (!$chk->fetch()) {
            json_error(404, 'Producto no encontrado.');
        }
        $pdo->prepare('UPDATE products SET name = ?, unit_price_cents = ?, is_active = ? WHERE id = ?')
            ->execute([$name, $priceCents, $isActive, $id]);
        write_audit_log($actor['id'], 'PRODUCT_UPDATED', 'PRODUCT', (string)$id, ['name' => $name, 'unitPriceCents' => $priceCents, 'isActive' => (bool)$isActive], 'ADMIN', "Actualizó precio interno: {$name}");
        json_response(200, ['ok' => true, 'id' => $id]);
    }

    if ($sku === '') {
        $sku = 'PROD-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
    }
    $sku = substr($sku, 0, 32);
    $dup = $pdo->prepare('SELECT id FROM products WHERE sku = ? LIMIT 1');
    $dup->execute([$sku]);
    if ($dup->fetch()) {
        json_error(409, 'Ya existe un producto con ese código SKU.');
    }

    $ins = $pdo->prepare('INSERT INTO products (sku, name, unit_price_cents, is_active) VALUES (?, ?, ?, ?)');
    $ins->execute([$sku, $name, $priceCents, $isActive]);
    $newId = (int)$pdo->lastInsertId();
    write_audit_log($actor['id'], 'PRODUCT_CREATED', 'PRODUCT', (string)$newId, ['sku' => $sku, 'name' => $name, 'unitPriceCents' => $priceCents], 'ADMIN', "Agregó producto interno: {$name} ({$sku})");
    json_response(201, ['ok' => true, 'id' => $newId]);
}

if ($method === 'POST' && $action === 'faq_save') {
    $actor = require_permission('sitio.gestionar');
    ensure_growth_schema($pdo);
    $body = read_json_body();

    $id = (int)($body['id'] ?? 0);
    $question = mb_substr(trim((string)($body['question'] ?? '')), 0, 200);
    $answer = mb_substr(trim((string)($body['answer'] ?? '')), 0, 1200);
    $sortOrder = max(0, (int)($body['sortOrder'] ?? 0));
    $isActive = array_key_exists('isActive', $body) ? ((bool)$body['isActive'] ? 1 : 0) : 1;

    if (mb_strlen($question) < 4 || mb_strlen($answer) < 4) {
        json_error(400, 'Escribe una pregunta y una respuesta válidas.');
    }

    if ($id > 0) {
        $pdo->prepare('UPDATE faqs SET question = ?, answer = ?, sort_order = ?, is_active = ? WHERE id = ?')
            ->execute([$question, $answer, $sortOrder, $isActive, $id]);
        write_audit_log($actor['id'], 'FAQ_UPDATED', 'FAQ', (string)$id, ['question' => $question], 'ADMIN', "Editó FAQ: {$question}");
        json_response(200, ['ok' => true, 'id' => $id]);
    }

    $ins = $pdo->prepare('INSERT INTO faqs (question, answer, sort_order, is_active) VALUES (?, ?, ?, ?)');
    $ins->execute([$question, $answer, $sortOrder, $isActive]);
    $newId = (int)$pdo->lastInsertId();
    write_audit_log($actor['id'], 'FAQ_CREATED', 'FAQ', (string)$newId, ['question' => $question], 'ADMIN', "Agregó FAQ: {$question}");
    json_response(201, ['ok' => true, 'id' => $newId]);
}

if ($method === 'DELETE' && $action === 'faq_delete') {
    $actor = require_permission('sitio.gestionar');
    ensure_growth_schema($pdo);
    $body = read_json_body();
    $id = (int)($body['id'] ?? ($_GET['id'] ?? 0));
    if ($id <= 0) {
        json_error(400, 'ID de pregunta inválido.');
    }
    $pdo->prepare('DELETE FROM faqs WHERE id = ?')->execute([$id]);
    write_audit_log($actor['id'], 'FAQ_DELETED', 'FAQ', (string)$id, null, 'ADMIN', "Eliminó FAQ #{$id}");
    json_response(200, ['ok' => true]);
}

if ($method === 'POST' && $action === 'notify_promo') {
    $actor = require_permission('sitio.gestionar');
    $body = read_json_body();
    $title = mb_substr(trim((string)($body['title'] ?? '')), 0, 80);
    $message = mb_substr(trim((string)($body['message'] ?? '')), 0, 300);
    $sendWallet = !empty($body['sendWallet']);
    $sendEmail = !empty($body['sendEmail']);

    if (mb_strlen($title) < 3 || mb_strlen($message) < 5) {
        json_error(400, 'Escribe un título y mensaje para la notificación.');
    }
    if (!$sendWallet && !$sendEmail) {
        json_error(400, 'Marca al menos un canal (Google Wallet o Correo).');
    }

    $walletRes = ['ok' => false, 'status' => 0];
    if ($sendWallet) {
        $walletRes = gw_send_class_message($title, $message);
    }

    $emailsSent = 0;
    if ($sendEmail) {
        $baseUrl = app_base_url();
        $safeMsg = nl2br(htmlspecialchars($message, ENT_QUOTES, 'UTF-8'));
        $recipients = $pdo->query(
            'SELECT email, full_name FROM users WHERE role = "CUSTOMER" AND is_active = 1 AND notify_promos = 1 ORDER BY id DESC LIMIT 150'
        )->fetchAll();
        foreach ($recipients as $rec) {
            if (!filter_var((string)$rec['email'], FILTER_VALIDATE_EMAIL)) {
                continue;
            }
            $fn = htmlspecialchars(explode(' ', trim((string)$rec['full_name']))[0] ?: 'cliente', ENT_QUOTES, 'UTF-8');
            $intro = "<p>Hola <b>{$fn}</b>,</p><p>{$safeMsg}</p>";
            if (send_diloch_email($pdo, (string)$rec['email'], '🔥 ' . $title . ' · Avícola Diloch', $title, $intro, 'Ver promociones ahora', $baseUrl . '/#promociones', 'Puedes gestionar estos avisos en Configuración dentro de tu Tarjeta Diloch.')) {
                $emailsSent++;
            }
        }
    }

    write_audit_log(
        $actor['id'],
        'PROMO_NOTIFICATION_SENT',
        'PROMOTION',
        'BROADCAST',
        ['title' => $title, 'walletOk' => $walletRes['ok'], 'walletHttp' => $walletRes['status'], 'emailsSent' => $emailsSent],
        'ADMIN',
        "Notificó promoción '{$title}' (Wallet=" . ($walletRes['ok'] ? 'OK' : 'NO') . ", correos={$emailsSent})"
    );

    json_response(200, [
        'ok' => true,
        'walletOk' => (bool)$walletRes['ok'],
        'walletStatus' => (int)($walletRes['status'] ?? 0),
        'emailsSent' => $emailsSent,
    ]);
}

json_error(404, 'Acción no encontrada.');
