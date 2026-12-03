<?php
declare(strict_types=1);

// Script CLI exclusivo (NO está dentro de public_html/).
// Uso: php database/seed.php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Solo ejecutable por CLI.');
}

require_once __DIR__ . '/../public_html/api/_bootstrap.php';

$pdo = db();
$defaultPassword = getenv('SEED_DEFAULT_PASSWORD') ?: 'Diloch2026!';
$hash = password_hash($defaultPassword, PASSWORD_DEFAULT);

$staff = [
    ['admin@diloch.com', 'Administrador Diloch', '0990000001', 'ADMIN', 1],
    ['caja@diloch.com', 'Cajero Principal', '0990000002', 'OPERATOR', 1],
    ['contador@diloch.com', 'Contador Diloch', '0990000004', 'CONTADOR', 1],
    ['auditor@diloch.com', 'Auditor Diloch', '0990000003', 'AUDITOR', null],
];

$adminId = 0;
foreach ($staff as [$email, $name, $phone, $role, $branchId]) {
    $st = $pdo->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
    $st->execute([$email]);
    $row = $st->fetch();
    if (!$row) {
        $ins = $pdo->prepare('INSERT INTO users (email, full_name, phone, password_hash, role, branch_id) VALUES (?, ?, ?, ?, ?, ?)');
        $ins->execute([$email, $name, $phone, $hash, $role, $branchId]);
        $id = (int)$pdo->lastInsertId();
    } else {
        $id = (int)$row['id'];
    }
    if ($role === 'ADMIN') {
        $adminId = $id;
    }
}

$branchRows = $pdo->query('SELECT id, name FROM branches ORDER BY id ASC')->fetchAll();
$productRows = $pdo->query('SELECT id, name FROM products ORDER BY id ASC')->fetchAll();

$clients = [
    ['D001', 'María Pérez', '0991234567', 'cliente@ejemplo.com', 6, false],
    ['D002', 'José Zambrano', '0987654321', 'jose@ejemplo.com', 10, false],
    ['D003', 'Lucía Mora', '0974561230', 'lucia@ejemplo.com', 3, true],
];

foreach ($clients as $i => [$code, $name, $phone, $email, $pts, $includeLow]) {
    $st = $pdo->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
    $st->execute([$email]);
    if ($st->fetch()) {
        continue;
    }

    $pdo->beginTransaction();
    try {
        $insU = $pdo->prepare('INSERT INTO users (email, full_name, phone, password_hash, role) VALUES (?, ?, ?, ?, "CUSTOMER")');
        $insU->execute([$email, $name, $phone, $hash]);
        $userId = (int)$pdo->lastInsertId();

        $insW = $pdo->prepare('INSERT INTO wallet_accounts (user_id, account_code, unit_label, unit_scale, current_balance, version, status) VALUES (?, ?, "PTS", 1, ?, ?, "ACTIVE")');
        $insW->execute([$userId, $code, $pts, $pts]);
        $walletId = (int)$pdo->lastInsertId();

        $running = 0;
        $total = $pts + ($includeLow ? 1 : 0);
        for ($k = 0; $k < $total; $k++) {
            $isLow = $includeLow && $k === 1;
            $amountCents = $isLow ? 820 : (10 + (($k * 7 + $i * 5) % 20)) * 100 + 50;
            $branch = $branchRows[($k + $i) % count($branchRows)];
            $prod = $productRows[($k + $i) % count($productRows)];
            $idemp = sprintf('SEED-%s-%d', $code, $k + 1);
            $ledgerId = null;
            $awarded = 0;

            if (!$isLow) {
                $awarded = 1;
                $insL = $pdo->prepare(
                    'INSERT INTO ledger_entries (wallet_id, direction, entry_type, amount, balance_before, balance_after, idempotency_key, reference_type, reference_id, description, actor_user_id)
                     VALUES (?, "CREDIT", "LOYALTY_EARN", 1, ?, ?, ?, "SEED_PURCHASE", ?, ?, ?)'
                );
                $insL->execute([
                    $walletId,
                    $running,
                    $running + 1,
                    'PURCHASE:' . $idemp,
                    $idemp,
                    sprintf('Compra %s en %s ($%.2f)', $prod['name'], $branch['name'], $amountCents / 100),
                    $adminId ?: $userId,
                ]);
                $ledgerId = (int)$pdo->lastInsertId();
                $running++;
            }

            $insP = $pdo->prepare(
                'INSERT INTO purchases (wallet_id, branch_id, product_id, product_name, quantity, amount_cents, points_awarded, note, idempotency_key, ledger_entry_id, processed_by_user_id)
                 VALUES (?, ?, ?, ?, 1, ?, ?, ?, ?, ?, ?)'
            );
            $insP->execute([
                $walletId,
                (int)$branch['id'],
                (int)$prod['id'],
                $prod['name'],
                $amountCents,
                $awarded,
                $isLow ? 'Menos de $10' : '',
                $idemp,
                $ledgerId,
                $adminId ?: $userId,
            ]);
        }

        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

echo "Seed completado correctamente.\n";
