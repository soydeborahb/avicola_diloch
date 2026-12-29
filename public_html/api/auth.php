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
    $acceptedTerms = !empty($body['acceptedTerms']);

    if (!$acceptedTerms) {
        json_error(400, 'Debes aceptar la Política de Privacidad y los Términos del Programa para registrarte.');
    }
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
            ['accountCode' => $accountCode, 'walletId' => $walletId, 'acceptedTerms' => true],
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
        null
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

    $st = $pdo->prepare('SELECT id, full_name, is_active FROM users WHERE email = ? LIMIT 1');
    $st->execute([$email]);
    $user = $st->fetch();

    if ($user && (int)$user['is_active']) {
        $raw = bin2hex(random_bytes(32));
        $userId = (int)$user['id'];

        $pdo->prepare('UPDATE password_reset_tokens SET used_at = UTC_TIMESTAMP(3) WHERE user_id = ? AND used_at IS NULL')
            ->execute([$userId]);
        $pdo->prepare('INSERT INTO password_reset_tokens (user_id, token_hash, expires_at) VALUES (?, ?, ?)')
            ->execute([$userId, hash('sha256', $raw), gmdate('Y-m-d H:i:s', time() + 1800)]);

        $baseUrl = app_base_url();
        $resetUrl = $baseUrl . '/#restablecer?token=' . $raw;
        $cfg = load_config();
        $settings = load_site_settings($pdo);
        $host = parse_url($baseUrl, PHP_URL_HOST) ?: 'avicoladilochec.com';
        $mailFrom = trim((string)($cfg['mail_from'] ?? ('no-reply@' . $host)));
        if (!filter_var($mailFrom, FILTER_VALIDATE_EMAIL)) {
            $mailFrom = 'no-reply@avicoladilochec.com';
        }
        $replyTo = trim((string)($settings['support_email'] ?? $mailFrom));
        if (!filter_var($replyTo, FILTER_VALIDATE_EMAIL)) {
            $replyTo = $mailFrom;
        }

        $safeName = htmlspecialchars((string)$user['full_name'], ENT_QUOTES, 'UTF-8');
        $safeUrl = htmlspecialchars($resetUrl, ENT_QUOTES, 'UTF-8');
        $subject = '=?UTF-8?B?' . base64_encode('Restablece tu contraseña · Avícola Diloch') . '?=';
        $htmlBody = '<!doctype html><html lang="es"><body style="margin:0;padding:24px;background:#FFF8E7;font-family:Arial,sans-serif;color:#3A1410;">'
            . '<div style="max-width:520px;margin:auto;background:#FFFFFF;border:3px solid #3A1410;border-radius:18px;overflow:hidden;">'
            . '<div style="background:#C8102E;color:#FFFFFF;padding:18px 24px;font-size:20px;font-weight:bold;">Avícola <span style="color:#FFC72C;">Diloch</span></div>'
            . '<div style="padding:24px;">'
            . '<h2 style="margin-top:0;color:#3A1410;">Hola, ' . $safeName . '</h2>'
            . '<p style="line-height:1.5;">Recibimos una solicitud para restablecer la contraseña de tu cuenta en <b>Avícola Diloch</b>.</p>'
            . '<p style="margin:24px 0;"><a href="' . $safeUrl . '" style="display:inline-block;background:#C8102E;color:#FFFFFF;text-decoration:none;font-weight:bold;padding:12px 22px;border-radius:999px;border:2px solid #3A1410;">Crear nueva contraseña</a></p>'
            . '<p style="font-size:13px;color:#7A5A52;">Este enlace es válido por <b>30 minutos</b> y solo puede usarse una vez. Si el botón no abre, copia y pega esta dirección en tu navegador:</p>'
            . '<p style="font-size:12px;word-break:break-all;color:#3A1410;">' . $safeUrl . '</p>'
            . '<p style="font-size:13px;color:#7A5A52;">Si no solicitaste este cambio, puedes ignorar este correo de forma segura.</p>'
            . '</div></div></body></html>';

        $headers = "MIME-Version: 1.0\r\n"
            . "Content-Type: text/html; charset=UTF-8\r\n"
            . "From: Avicola Diloch <{$mailFrom}>\r\n"
            . "Reply-To: {$replyTo}\r\n"
            . "X-Mailer: AvicolaDiloch-PHP\r\n";

        $mailSent = @mail($email, $subject, $htmlBody, $headers);
        write_audit_log(
            $userId,
            'PASSWORD_RESET_REQUESTED',
            'USER',
            (string)$userId,
            ['mailSent' => (bool)$mailSent],
            'AUTH',
            'Solicitud de recuperación de clave' . ($mailSent ? ' (correo enviado)' : ' (pendiente envío SMTP)')
        );
    }

    json_response(200, [
        'message' => 'Si el correo existe en nuestro sistema, recibirás un enlace para restablecer tu contraseña (revisa también Spam/Correo no deseado).',
    ]);
}

if ($action === 'reset_password') {
    $token = trim((string)($body['token'] ?? ''));
    $newPassword = (string)($body['newPassword'] ?? '');

    if (!preg_match('/^[a-f0-9]{64}$/i', $token)) {
        json_error(400, 'El enlace de recuperación es inválido o está incompleto.');
    }
    if (strlen($newPassword) < 6 || strlen($newPassword) > 128) {
        json_error(400, 'La nueva contraseña debe tener al menos 6 caracteres.');
    }

    $tokenHash = hash('sha256', strtolower($token));
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare(
            'SELECT id, user_id FROM password_reset_tokens
             WHERE token_hash = ? AND used_at IS NULL AND expires_at > UTC_TIMESTAMP(3)
             LIMIT 1 FOR UPDATE'
        );
        $st->execute([$tokenHash]);
        $row = $st->fetch();
        if (!$row) {
            $pdo->rollBack();
            json_error(400, 'El enlace de recuperación es inválido o ya expiró. Solicita uno nuevo.');
        }

        $userId = (int)$row['user_id'];
        $newHash = password_hash($newPassword, PASSWORD_DEFAULT);

        $pdo->prepare('UPDATE users SET password_hash = ?, failed_login_attempts = 0, locked_until = NULL WHERE id = ?')
            ->execute([$newHash, $userId]);
        $pdo->prepare('UPDATE password_reset_tokens SET used_at = UTC_TIMESTAMP(3) WHERE id = ?')
            ->execute([(int)$row['id']]);
        $pdo->prepare('UPDATE user_sessions SET revoked_at = UTC_TIMESTAMP(3) WHERE user_id = ? AND revoked_at IS NULL')
            ->execute([$userId]);

        $pdo->commit();

        write_audit_log($userId, 'PASSWORD_RESET_COMPLETED', 'USER', (string)$userId, null, 'AUTH', 'Restableció contraseña mediante enlace de correo');
        json_response(200, ['ok' => true, 'message' => 'Tu contraseña ha sido actualizada. Ya puedes ingresar.']);
    } catch (Throwable) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        json_error(500, 'No se pudo restablecer la contraseña.');
    }
}

json_error(404, 'Acción no encontrada.');
