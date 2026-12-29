<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/_google_wallet.php';

$action = (string)($_GET['action'] ?? 'me');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
verify_same_origin($method === 'POST' && $action === 'avatar_upload');
$pdo = db();
$cfg = load_config();
$pointsPerCard = (int)($cfg['points_per_card'] ?? 10);
$minPurchaseDollars = ((int)($cfg['min_purchase_for_point_cents'] ?? 1000)) / 100;

if ($method === 'GET' && $action === 'me') {
    $user = require_role(['CUSTOMER', 'OPERATOR', 'AUDITOR', 'ADMIN']);
    ensure_growth_schema($pdo);

    $birthDate = '';
    $avatarUrl = (string)($user['avatarUrl'] ?? '');
    $referralStats = ['invitedCount' => 0, 'rewardedCount' => 0];
    try {
        $bSt = $pdo->prepare('SELECT birth_date, avatar_url FROM users WHERE id = ? LIMIT 1');
        $bSt->execute([$user['id']]);
        $bRow = $bSt->fetch();
        if ($bRow) {
            $birthDate = (string)($bRow['birth_date'] ?? '');
            $avatarUrl = (string)($bRow['avatar_url'] ?? '');
        }

        $rfSt = $pdo->prepare(
            'SELECT COUNT(*) AS total, SUM(CASE WHEN status = "REWARDED" THEN 1 ELSE 0 END) AS rewarded
             FROM referrals
             WHERE referrer_user_id = ?'
        );
        $rfSt->execute([$user['id']]);
        $rfRow = $rfSt->fetch();
        if ($rfRow) {
            $referralStats = [
                'invitedCount' => (int)($rfRow['total'] ?? 0),
                'rewardedCount' => (int)($rfRow['rewarded'] ?? 0),
            ];
        }
    } catch (Throwable) {
    }
    $user['birthDate'] = $birthDate;
    $user['avatarUrl'] = $avatarUrl;

    $wSt = $pdo->prepare('SELECT id, account_code, current_balance, unit_label, status FROM wallet_accounts WHERE user_id = ? LIMIT 1');
    $wSt->execute([$user['id']]);
    $wallet = $wSt->fetch();

    $options = $pdo->query(
        'SELECT id, title, points_required FROM reward_options WHERE is_active = 1 ORDER BY sort_order ASC, id ASC'
    )->fetchAll();

    if (!$wallet) {
        json_response(200, [
            'user' => $user,
            'wallet' => null,
            'purchases' => [],
            'redemptions' => [],
            'pendingRedemption' => null,
            'rewardOptions' => $options,
            'pointsPerCard' => $pointsPerCard,
            'minPurchaseDollars' => $minPurchaseDollars,
            'googleWalletEnabled' => gw_is_configured(),
        ]);
    }

    $walletId = (int)$wallet['id'];

    $pSt = $pdo->prepare(
        'SELECT p.id, p.product_name, p.quantity, p.amount_cents, p.points_awarded, p.note, p.source, p.invoice_number, p.created_at, b.name AS branch_name
         FROM purchases p
         INNER JOIN branches b ON b.id = p.branch_id
         WHERE p.wallet_id = ?
         ORDER BY p.created_at DESC
         LIMIT 50'
    );
    $pSt->execute([$walletId]);
    $purchases = $pSt->fetchAll();

    $rSt = $pdo->prepare(
        'SELECT r.id, r.voucher_code, r.reward_title, r.amount, r.status, r.created_at, r.delivered_at, b.name AS branch_name
         FROM redemptions r
         LEFT JOIN branches b ON b.id = r.branch_id
         WHERE r.wallet_id = ?
         ORDER BY r.created_at DESC
         LIMIT 30'
    );
    $rSt->execute([$walletId]);
    $allRedemptions = $rSt->fetchAll();

    $pending = null;
    $completed = [];
    foreach ($allRedemptions as $r) {
        if ($r['status'] === 'PENDING_PICKUP' && $pending === null) {
            $pending = $r;
        } elseif ($r['status'] === 'COMPLETED') {
            $completed[] = $r;
        }
    }

    json_response(200, [
        'user' => $user,
        'wallet' => [
            'id' => $walletId,
            'accountCode' => $wallet['account_code'],
            'qrPayload' => 'DILOCH-' . $wallet['account_code'],
            'currentBalance' => (int)$wallet['current_balance'],
            'unitLabel' => $wallet['unit_label'],
            'status' => $wallet['status'],
        ],
        'purchases' => $purchases,
        'redemptions' => $completed,
        'pendingRedemption' => $pending,
        'rewardOptions' => $options,
        'pointsPerCard' => $pointsPerCard,
        'minPurchaseDollars' => $minPurchaseDollars,
        'googleWalletEnabled' => gw_is_configured(),
        'referralStats' => $referralStats,
    ]);
}

if ($method === 'GET' && $action === 'google_wallet_link') {
    $user = require_role(['CUSTOMER']);
    if (!gw_is_configured()) {
        json_error(503, 'Google Wallet aún no está activado en el servidor.');
    }

    $wSt = $pdo->prepare('SELECT id FROM wallet_accounts WHERE user_id = ? LIMIT 1');
    $wSt->execute([$user['id']]);
    $wallet = $wSt->fetch();
    if (!$wallet) {
        json_error(404, 'Billetera no encontrada.');
    }

    try {
        $syncDbg = [];
        $saveUrl = gw_generate_save_url($pdo, (int)$wallet['id'], $syncDbg);
        write_audit_log($user['id'], 'GOOGLE_WALLET_LINK_CREATED', 'WALLET_ACCOUNT', (string)$wallet['id'], $syncDbg, 'ADMIN', 'Generó enlace de Tarjeta en Google Wallet');
        json_response(200, ['saveUrl' => $saveUrl, 'sync' => $syncDbg]);
    } catch (Throwable $e) {
        json_error(500, $e->getMessage() ?: 'No se pudo generar la tarjeta de Google Wallet.');
    }
}

if ($method === 'GET' && $action === 'purchase_detail') {
    $user = current_user();
    if ($user === null) {
        json_error(401, 'No autenticado.');
    }
    $purchaseId = (int)($_GET['id'] ?? 0);
    if ($purchaseId <= 0) {
        json_error(400, 'ID de compra inválido.');
    }

    $sql = 'SELECT p.id, p.product_name, p.quantity, p.amount_cents, p.points_awarded, p.note,
                   p.source, p.sri_access_key, p.invoice_number, p.customer_tax_id, p.created_at,
                   b.name AS branch_name, u.full_name AS customer_name, w.account_code
            FROM purchases p
            INNER JOIN branches b ON b.id = p.branch_id
            INNER JOIN wallet_accounts w ON w.id = p.wallet_id
            INNER JOIN users u ON u.id = w.user_id
            WHERE p.id = ?';
    $params = [$purchaseId];

    if ($user['role'] === 'CUSTOMER') {
        $sql .= ' AND w.user_id = ?';
        $params[] = $user['id'];
    } elseif ($user['role'] !== 'ADMIN' && !in_array('clientes.ver', $user['permissions'], true) && !in_array('resumen.ver', $user['permissions'], true)) {
        json_error(403, 'No tienes permisos para ver el detalle de esta compra.');
    }
    $sql .= ' LIMIT 1';

    $st = $pdo->prepare($sql);
    $st->execute($params);
    $purchase = $st->fetch();
    if (!$purchase) {
        json_error(404, 'Factura o compra no encontrada.');
    }

    $items = [];
    try {
        $iSt = $pdo->prepare(
            'SELECT product_code, product_name, quantity, unit_price_cents, total_cents
             FROM purchase_items
             WHERE purchase_id = ?
             ORDER BY id ASC'
        );
        $iSt->execute([$purchaseId]);
        $items = $iSt->fetchAll();
    } catch (Throwable) {
        $items = [];
    }

    if ($items === []) {
        $qty = max(1, (int)$purchase['quantity']);
        $totalC = (int)$purchase['amount_cents'];
        $items[] = [
            'product_code' => '-',
            'product_name' => (string)$purchase['product_name'],
            'quantity' => $qty,
            'unit_price_cents' => (int)round($totalC / $qty),
            'total_cents' => $totalC,
        ];
    }

    json_response(200, ['purchase' => $purchase, 'items' => $items]);
}

if ($method === 'POST' && $action === 'select-reward') {
    $user = require_role(['CUSTOMER']);
    $body = read_json_body();
    $optionId = (int)($body['rewardOptionId'] ?? 0);
    if ($optionId <= 0) {
        json_error(400, 'Selecciona una opción de premio válida.');
    }

    $optSt = $pdo->prepare('SELECT id, title FROM reward_options WHERE id = ? AND is_active = 1 LIMIT 1');
    $optSt->execute([$optionId]);
    $option = $optSt->fetch();
    if (!$option) {
        json_error(404, 'Opción de premio no disponible.');
    }

    $pdo->beginTransaction();
    try {
        $wSt = $pdo->prepare('SELECT id, current_balance, status FROM wallet_accounts WHERE user_id = ? FOR UPDATE');
        $wSt->execute([$user['id']]);
        $wallet = $wSt->fetch();

        if (!$wallet) {
            $pdo->rollBack();
            json_error(404, 'Billetera no encontrada.');
        }
        if ($wallet['status'] !== 'ACTIVE') {
            $pdo->rollBack();
            json_error(409, 'Tu tarjeta no está activa.');
        }
        if ((int)$wallet['current_balance'] < $pointsPerCard) {
            $pdo->rollBack();
            json_error(400, "Necesitas {$pointsPerCard} puntos para elegir tu premio.");
        }

        $pChk = $pdo->prepare('SELECT id, voucher_code, reward_title, status FROM redemptions WHERE wallet_id = ? AND status = "PENDING_PICKUP" LIMIT 1');
        $pChk->execute([(int)$wallet['id']]);
        $existingPending = $pChk->fetch();
        if ($existingPending) {
            $pdo->commit();
            json_response(200, ['redemption' => $existingPending]);
        }

        $voucherCode = 'CANJE-' . strtoupper(bin2hex(random_bytes(4)));
        $ins = $pdo->prepare(
            'INSERT INTO redemptions (wallet_id, voucher_code, reward_title, amount, status)
             VALUES (?, ?, ?, ?, "PENDING_PICKUP")'
        );
        $ins->execute([(int)$wallet['id'], $voucherCode, $option['title'], $pointsPerCard]);
        $redemptionId = (int)$pdo->lastInsertId();

        $pdo->commit();

        gw_sync_wallet_pass($pdo, (int)$wallet['id'], false);

        write_audit_log($user['id'], 'REWARD_SELECTED', 'REDEMPTION', (string)$redemptionId, [
            'walletId' => (int)$wallet['id'],
            'rewardTitle' => $option['title'],
            'voucherCode' => $voucherCode,
        ]);

        json_response(201, [
            'redemption' => [
                'id' => $redemptionId,
                'voucher_code' => $voucherCode,
                'reward_title' => $option['title'],
                'status' => 'PENDING_PICKUP',
            ],
        ]);
    } catch (Throwable) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        json_error(500, 'No se pudo registrar la selección del premio.');
    }
}

if ($method === 'PATCH' && $action === 'profile') {
    $user = require_role(['CUSTOMER', 'OPERATOR', 'AUDITOR', 'ADMIN']);
    ensure_growth_schema($pdo);
    $body = read_json_body();

    $fields = [];
    $params = [];

    if (array_key_exists('fullName', $body)) {
        $name = trim((string)$body['fullName']);
        if (mb_strlen($name) < 2 || mb_strlen($name) > 140) {
            json_error(400, 'Nombre inválido.');
        }
        $fields[] = 'full_name = ?';
        $params[] = $name;
    }
    if (array_key_exists('phone', $body)) {
        $phone = trim((string)$body['phone']);
        if ($phone !== '' && (strlen($phone) < 7 || strlen($phone) > 30)) {
            json_error(400, 'Celular inválido.');
        }
        $fields[] = 'phone = ?';
        $params[] = $phone !== '' ? $phone : null;
    }
    if (array_key_exists('birthDate', $body)) {
        $bd = trim((string)$body['birthDate']);
        if ($bd !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $bd)) {
            json_error(400, 'Fecha de cumpleaños inválida (usa AAAA-MM-DD).');
        }
        $fields[] = 'birth_date = ?';
        $params[] = $bd !== '' ? $bd : null;
    }
    if (array_key_exists('taxId', $body)) {
        $taxId = preg_replace('/\D+/', '', trim((string)$body['taxId'])) ?? '';
        if ($taxId !== '' && (strlen($taxId) < 10 || strlen($taxId) > 13)) {
            json_error(400, 'Cédula o RUC inválido (10 a 13 dígitos).');
        }
        $fields[] = 'tax_id = ?';
        $params[] = $taxId !== '' ? $taxId : null;
    }
    if (array_key_exists('email', $body)) {
        $email = strtolower(trim((string)$body['email']));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) {
            json_error(400, 'Correo inválido.');
        }
        if ($email !== $user['email']) {
            $cSt = $pdo->prepare('SELECT id FROM users WHERE email = ? AND id <> ? LIMIT 1');
            $cSt->execute([$email, $user['id']]);
            if ($cSt->fetch()) {
                json_error(409, 'Ese correo ya está en uso por otra cuenta.');
            }
            $fields[] = 'email = ?';
            $params[] = $email;
        }
    }
    if (array_key_exists('notifyPoints', $body)) {
        $fields[] = 'notify_points = ?';
        $params[] = $body['notifyPoints'] ? 1 : 0;
    }
    if (array_key_exists('notifyPromos', $body)) {
        $fields[] = 'notify_promos = ?';
        $params[] = $body['notifyPromos'] ? 1 : 0;
    }

    if ($fields !== []) {
        $params[] = $user['id'];
        $sql = 'UPDATE users SET ' . implode(', ', $fields) . ' WHERE id = ?';
        $pdo->prepare($sql)->execute($params);
        write_audit_log($user['id'], 'PROFILE_UPDATED', 'USER', (string)$user['id']);

        if (array_key_exists('fullName', $body)) {
            $wIdSt = $pdo->prepare('SELECT id FROM wallet_accounts WHERE user_id = ? LIMIT 1');
            $wIdSt->execute([$user['id']]);
            $wId = (int)($wIdSt->fetchColumn() ?: 0);
            if ($wId > 0) {
                gw_sync_wallet_pass($pdo, $wId, false);
            }
        }
    }

    json_response(200, ['ok' => true]);
}

if ($method === 'POST' && $action === 'avatar_upload') {
    $user = require_role(['CUSTOMER', 'OPERATOR', 'AUDITOR', 'ADMIN']);
    ensure_growth_schema($pdo);

    if (!isset($_FILES['avatar']) || !is_array($_FILES['avatar'])) {
        json_error(400, 'Selecciona una foto para subir.');
    }
    $file = $_FILES['avatar'];
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        json_error(400, 'Error al subir la foto. Intenta con otra imagen (máx. 3 MB).');
    }
    $size = (int)($file['size'] ?? 0);
    if ($size <= 0 || $size > 3 * 1024 * 1024) {
        json_error(400, 'La foto debe pesar máximo 3 MB.');
    }

    $tmpPath = (string)($file['tmp_name'] ?? '');
    if ($tmpPath === '' || !is_uploaded_file($tmpPath)) {
        json_error(400, 'Archivo subido inválido.');
    }

    $imgInfo = @getimagesize($tmpPath);
    if ($imgInfo === false || empty($imgInfo['mime'])) {
        json_error(400, 'Solo se permiten fotos JPG, PNG o WebP.');
    }
    $mime = (string)$imgInfo['mime'];
    if (class_exists('finfo')) {
        $fi = new finfo(FILEINFO_MIME_TYPE);
        $realMime = (string)$fi->file($tmpPath);
        if ($realMime !== '') {
            $mime = $realMime;
        }
    }
    $extMap = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];
    if (!isset($extMap[$mime])) {
        json_error(400, 'Formato no permitido. Usa JPG, PNG o WebP.');
    }

    $uploadDir = __DIR__ . '/../uploads/avatars';
    if (!is_dir($uploadDir) && !@mkdir($uploadDir, 0755, true)) {
        json_error(500, 'No se pudo preparar la carpeta de fotos de perfil.');
    }

    $fileName = 'av_' . (int)$user['id'] . '_' . bin2hex(random_bytes(8)) . '.' . $extMap[$mime];
    $destPath = $uploadDir . '/' . $fileName;
    if (!@move_uploaded_file($tmpPath, $destPath)) {
        json_error(500, 'No se pudo guardar la foto en el servidor.');
    }
    @chmod($destPath, 0644);

    $newUrl = 'uploads/avatars/' . $fileName;
    $oldUrl = (string)($user['avatarUrl'] ?? '');

    $pdo->prepare('UPDATE users SET avatar_url = ? WHERE id = ?')->execute([$newUrl, $user['id']]);
    if ($oldUrl !== '' && $oldUrl !== $newUrl) {
        safe_delete_avatar_image($oldUrl);
    }
    write_audit_log($user['id'], 'AVATAR_UPDATED', 'USER', (string)$user['id'], ['avatarUrl' => $newUrl], 'AUTH', 'Actualizó su foto de perfil');

    json_response(200, ['ok' => true, 'avatarUrl' => $newUrl]);
}

if ($method === 'POST' && $action === 'avatar_remove') {
    $user = require_role(['CUSTOMER', 'OPERATOR', 'AUDITOR', 'ADMIN']);
    ensure_growth_schema($pdo);
    $oldUrl = (string)($user['avatarUrl'] ?? '');
    $pdo->prepare('UPDATE users SET avatar_url = NULL WHERE id = ?')->execute([$user['id']]);
    if ($oldUrl !== '') {
        safe_delete_avatar_image($oldUrl);
    }
    write_audit_log($user['id'], 'AVATAR_REMOVED', 'USER', (string)$user['id'], null, 'AUTH', 'Quitó su foto de perfil');
    json_response(200, ['ok' => true]);
}

if ($method === 'POST' && $action === 'password') {
    $user = require_role(['CUSTOMER', 'OPERATOR', 'AUDITOR', 'ADMIN']);
    $body = read_json_body();
    $currentPassword = (string)($body['currentPassword'] ?? '');
    $newPassword = (string)($body['newPassword'] ?? '');

    if (strlen($newPassword) < 6 || strlen($newPassword) > 128) {
        json_error(400, 'La nueva contraseña debe tener al menos 6 caracteres.');
    }

    $st = $pdo->prepare('SELECT password_hash, has_password FROM users WHERE id = ? LIMIT 1');
    try {
        $st->execute([$user['id']]);
        $row = $st->fetch();
    } catch (Throwable) {
        $st = $pdo->prepare('SELECT password_hash, 1 AS has_password FROM users WHERE id = ? LIMIT 1');
        $st->execute([$user['id']]);
        $row = $st->fetch();
    }
    if (!$row) {
        json_error(404, 'Usuario no encontrado.');
    }
    $alreadyHasPassword = !isset($row['has_password']) || (int)$row['has_password'] === 1;
    if ($alreadyHasPassword && !password_verify($currentPassword, (string)$row['password_hash'])) {
        json_error(400, 'La contraseña actual es incorrecta.');
    }

    $newHash = password_hash($newPassword, PASSWORD_DEFAULT);
    try {
        $pdo->prepare('UPDATE users SET password_hash = ?, has_password = 1 WHERE id = ?')->execute([$newHash, $user['id']]);
    } catch (Throwable) {
        $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([$newHash, $user['id']]);
    }
    $pdo->prepare('UPDATE user_sessions SET revoked_at = UTC_TIMESTAMP(3) WHERE user_id = ? AND revoked_at IS NULL')->execute([$user['id']]);

    create_session_cookie($user['id'], $user['role'] === 'CUSTOMER');
    write_audit_log($user['id'], 'PASSWORD_CHANGED', 'USER', (string)$user['id']);

    json_response(200, ['ok' => true]);
}

json_error(404, 'Acción no encontrada.');
