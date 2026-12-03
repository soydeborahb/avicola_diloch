<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';

verify_same_origin();

$action = (string)($_GET['action'] ?? '');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$pdo = db();

if ($method === 'GET' && $action === 'me') {
    $user = current_user();
    if ($user === null) {
        json_error(401, 'No autenticado.');
    }
    json_response(200, ['user' => $user]);
}

if ($method !== 'POST') {
    json_error(405, 'Método no permitido.');
}

$body = read_json_body();

if ($action === 'register') {
    $fullName = trim((string)($body['fullName'] ?? ''));
    $phone = trim((string)($body['phone'] ?? ''));
    $taxId = preg_replace('/\D+/', '', trim((string)($body['taxId'] ?? ''))) ?? '';
    $email = strtolower(trim((string)($body['email'] ?? '')));
    $password = (string)($body['password'] ?? '');

    if (mb_strlen($fullName) < 2 || mb_strlen($fullName) > 140) {
        json_error(400, 'Ingresa tu nombre completo.');
    }
    if (strlen($phone) < 7 || strlen($phone) > 30) {
        json_error(400, 'Ingresa un número de celular válido.');
    }
    if ($taxId !== '' && (strlen($taxId) < 10 || strlen($taxId) > 13)) {
        json_error(400, 'La cédula o RUC debe tener entre 10 y 13 dígitos.');
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) {
        json_error(400, 'Ingresa un correo electrónico válido.');
    }
    if (strlen($password) < 6 || strlen($password) > 128) {
        json_error(400, 'La contraseña debe tener al menos 6 caracteres.');
    }

    $chk = $pdo->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
    $chk->execute([$email]);
    if ($chk->fetch()) {
        json_error(409, 'Ese correo ya tiene una cuenta registrada.');
    }

    $hash = password_hash($password, PASSWORD_DEFAULT);

    $pdo->beginTransaction();
    try {
        $insU = $pdo->prepare(
            'INSERT INTO users (email, full_name, phone, tax_id, password_hash, role) VALUES (?, ?, ?, ?, ?, "CUSTOMER")'
        );
        $insU->execute([$email, $fullName, $phone, $taxId !== '' ? $taxId : null, $hash]);
        $userId = (int)$pdo->lastInsertId();

        $lastW = $pdo->query('SELECT COALESCE(MAX(id), 0) AS max_id FROM wallet_accounts FOR UPDATE')->fetch();
        $nextNum = ((int)($lastW['max_id'] ?? 0)) + 1;
        $accountCode = 'D' . str_pad((string)$nextNum, 3, '0', STR_PAD_LEFT);

        $insW = $pdo->prepare(
            'INSERT INTO wallet_accounts (user_id, account_code, unit_label, unit_scale, current_balance, version, status)
             VALUES (?, ?, "PTS", 1, 0, 0, "ACTIVE")'
        );
        $insW->execute([$userId, $accountCode]);
        $walletId = (int)$pdo->lastInsertId();

        $pdo->commit();

        write_audit_log(
            $userId,
            'USER_REGISTERED',
            'USER',
            (string)$userId,
            ['accountCode' => $accountCode, 'walletId' => $walletId],
            'AUTH',
            "Registro de cliente {$email} ({$accountCode})"
        );

        create_session_cookie($userId);
        json_response(201, [
            'user' => [
                'id' => $userId,
                'email' => $email,
                'fullName' => $fullName,
                'phone' => $phone,
                'role' => 'CUSTOMER',
                'permissions' => resolve_role_permissions('CUSTOMER'),
                'accountCode' => $accountCode,
            ],
        ]);
    } catch (Throwable) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        json_error(500, 'No se pudo completar el registro.');
    }
}

if ($action === 'login') {
    $email = strtolower(trim((string)($body['email'] ?? '')));
    $password = (string)($body['password'] ?? '');

    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $password === '') {
        json_error(400, 'Ingresa un correo y contraseña válidos.');
    }

    $st = $pdo->prepare('SELECT * FROM users WHERE email = ? LIMIT 1');
    $st->execute([$email]);
    $user = $st->fetch();

    if (!$user || !(int)$user['is_active']) {
        write_audit_log(null, 'LOGIN_FAILED', 'AUTH', $email, ['reason' => 'invalid_credentials'], 'SECURITY', "Intento fallido para {$email}");
        json_error(401, 'Credenciales inválidas. Verifica tu correo y contraseña.');
    }

    if (!empty($user['locked_until']) && strtotime((string)$user['locked_until'] . ' UTC') > time()) {
        json_error(429, 'Cuenta bloqueada temporalmente por varios intentos fallidos. Intenta en unos minutos.');
    }

    if (!password_verify($password, (string)$user['password_hash'])) {
        $attempts = ((int)$user['failed_login_attempts']) + 1;
        $lockedSql = $attempts >= MAX_FAILED_LOGIN_ATTEMPTS
            ? gmdate('Y-m-d H:i:s', time() + LOCKOUT_MINUTES * 60)
            : null;

        $pdo->prepare('UPDATE users SET failed_login_attempts = ?, locked_until = ? WHERE id = ?')
            ->execute([$attempts, $lockedSql, (int)$user['id']]);

        write_audit_log(
            (int)$user['id'],
            'LOGIN_FAILED',
            'USER',
            (string)$user['id'],
            ['failedAttempts' => $attempts],
            'SECURITY',
            "Contraseña incorrecta ({$attempts} intentos)"
        );
        json_error(401, 'Credenciales inválidas. Verifica tu correo y contraseña.');
    }

    $pdo->prepare('UPDATE users SET failed_login_attempts = 0, locked_until = NULL WHERE id = ?')
        ->execute([(int)$user['id']]);

    create_session_cookie((int)$user['id']);
    $role = (string)$user['role'];
    $branchId = $user['branch_id'] !== null ? (int)$user['branch_id'] : null;

    write_audit_log(
        (int)$user['id'],
        'LOGIN_SUCCESS',
        'USER',
        (string)$user['id'],
        ['role' => $role],
        'AUTH',
        "Inicio de sesión ({$role})",
        $branchId
    );

    json_response(200, [
        'user' => [
            'id' => (int)$user['id'],
            'email' => $user['email'],
            'fullName' => $user['full_name'],
            'phone' => $user['phone'] ?? '',
            'role' => $role,
            'branchId' => $branchId,
            'permissions' => resolve_role_permissions($role),
        ],
    ]);
}

if ($action === 'logout') {
    $user = current_user();
    if ($user !== null) {
        $pdo->prepare('UPDATE user_sessions SET revoked_at = UTC_TIMESTAMP(3) WHERE id = ?')
            ->execute([$user['sessionId']]);
        write_audit_log($user['id'], 'LOGOUT', 'USER', (string)$user['id'], null, 'AUTH', 'Cierre de sesión');
    }
    clear_session_cookie();
    json_response(200, ['ok' => true]);
}

if ($action === 'recover') {
    $email = strtolower(trim((string)($body['email'] ?? '')));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        json_error(400, 'Ingresa un correo válido.');
    }

    $st = $pdo->prepare('SELECT id, is_active FROM users WHERE email = ? LIMIT 1');
    $st->execute([$email]);
    $user = $st->fetch();

    if ($user && (int)$user['is_active']) {
        $raw = bin2hex(random_bytes(32));
        $pdo->prepare('INSERT INTO password_reset_tokens (user_id, token_hash, expires_at) VALUES (?, ?, ?)')
            ->execute([(int)$user['id'], hash('sha256', $raw), gmdate('Y-m-d H:i:s', time() + 1800)]);
        write_audit_log((int)$user['id'], 'PASSWORD_RESET_REQUESTED', 'USER', (string)$user['id'], null, 'AUTH', 'Solicitud de recuperación de clave');
    }

    json_response(200, [
        'message' => 'Si el correo existe en nuestro sistema, recibirás instrucciones para restablecer tu contraseña.',
    ]);
}

json_error(404, 'Acción no encontrada.');
