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

if (in_array($action, ['register', 'verify_email', 'resend_verification', 'magic_link', 'login', 'google_login', 'complete_google_signup'], true)) {
    ensure_email_auth_schema($pdo);
    ensure_growth_schema($pdo);
}

function attach_referral_if_valid(PDO $pdo, int $newUserId, string $rawRefCode): void
{
    $code = normalize_customer_code($rawRefCode);
    if ($code === '') {
        return;
    }
    try {
        $st = $pdo->prepare('SELECT user_id FROM wallet_accounts WHERE account_code = ? LIMIT 1');
        $st->execute([$code]);
        $referrerId = (int)($st->fetchColumn() ?: 0);
        if ($referrerId <= 0 || $referrerId === $newUserId) {
            return;
        }
        $pdo->prepare('UPDATE users SET referred_by_user_id = ? WHERE id = ? AND referred_by_user_id IS NULL')
            ->execute([$referrerId, $newUserId]);
        $pdo->prepare('INSERT IGNORE INTO referrals (referrer_user_id, referred_user_id, status) VALUES (?, ?, "PENDING")')
            ->execute([$referrerId, $newUserId]);
        write_audit_log($newUserId, 'REFERRAL_LINKED', 'USER', (string)$newUserId, ['referrerUserId' => $referrerId, 'refCode' => $code], 'AUTH', "Nuevo cliente referido por código {$code}");
    } catch (Throwable) {
    }
}

function google_pending_secret(): string
{
    $cfg = load_config();
    return hash('sha256', (string)($cfg['db_pass'] ?? '') . '|' . (string)($cfg['sri_webhook_key'] ?? '') . '|diloch-google-signup-v1');
}

function sign_google_pending_token(array $payload): string
{
    $b64 = rtrim(strtr(base64_encode((string)json_encode($payload, JSON_UNESCAPED_UNICODE)), '+/', '-_'), '=');
    $sig = hash_hmac('sha256', $b64, google_pending_secret());
    return $b64 . '.' . $sig;
}

function verify_google_pending_token(string $token): ?array
{
    $parts = explode('.', $token);
    if (count($parts) !== 2) {
        return null;
    }
    $expected = hash_hmac('sha256', $parts[0], google_pending_secret());
    if (!hash_equals($expected, $parts[1])) {
        return null;
    }
    $raw = base64_decode(strtr($parts[0], '-_', '+/'), true);
    if (!is_string($raw)) {
        return null;
    }
    $data = json_decode($raw, true);
    if (!is_array($data) || empty($data['email']) || (int)($data['exp'] ?? 0) < time()) {
        return null;
    }
    return $data;
}

function verify_google_id_token(string $idToken, string $expectedClientId): ?array
{
    if ($idToken === '' || $expectedClientId === '' || !function_exists('curl_init')) {
        return null;
    }
    $ch = curl_init('https://oauth2.googleapis.com/tokeninfo?id_token=' . rawurlencode($idToken));
    if ($ch === false) {
        return null;
    }
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_CONNECTTIMEOUT => 4,
    ]);
    $resp = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($status !== 200 || !is_string($resp)) {
        return null;
    }
    $data = json_decode($resp, true);
    if (!is_array($data)) {
        return null;
    }

    $aud = (string)($data['aud'] ?? '');
    $iss = (string)($data['iss'] ?? '');
    $exp = (int)($data['exp'] ?? 0);
    $email = strtolower(trim((string)($data['email'] ?? '')));
    $emailVerified = ($data['email_verified'] ?? false) === true || ($data['email_verified'] ?? '') === 'true';

    if ($aud !== $expectedClientId || !in_array($iss, ['https://accounts.google.com', 'accounts.google.com'], true)) {
        return null;
    }
    if ($exp <= time() || !$emailVerified || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return null;
    }

    return [
        'email' => $email,
        'fullName' => trim((string)($data['name'] ?? '')),
    ];
}

function verify_google_access_token(string $accessToken, string $expectedClientId): ?array
{
    if ($accessToken === '' || $expectedClientId === '' || !function_exists('curl_init')) {
        return null;
    }

    // 1) Verificar que el access_token pertenezca exactamente a nuestro OAuth Client ID
    $ch = curl_init('https://oauth2.googleapis.com/tokeninfo?access_token=' . rawurlencode($accessToken));
    if ($ch === false) {
        return null;
    }
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_CONNECTTIMEOUT => 4,
    ]);
    $resp = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($status !== 200 || !is_string($resp)) {
        return null;
    }
    $info = json_decode($resp, true);
    if (!is_array($info)) {
        return null;
    }
    $aud = (string)($info['aud'] ?? ($info['azp'] ?? ''));
    $exp = (int)($info['exp'] ?? 0);
    if ($aud !== $expectedClientId || ($exp > 0 && $exp <= time())) {
        return null;
    }

    // 2) Obtener correo verificado y nombre real del usuario desde Google UserInfo
    $ch2 = curl_init('https://www.googleapis.com/oauth2/v3/userinfo');
    if ($ch2 === false) {
        return null;
    }
    curl_setopt_array($ch2, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $accessToken],
    ]);
    $uResp = curl_exec($ch2);
    $uStatus = (int)curl_getinfo($ch2, CURLINFO_HTTP_CODE);
    curl_close($ch2);

    if ($uStatus !== 200 || !is_string($uResp)) {
        return null;
    }
    $uData = json_decode($uResp, true);
    if (!is_array($uData)) {
        return null;
    }

    $email = strtolower(trim((string)($uData['email'] ?? '')));
    $emailVerified = ($uData['email_verified'] ?? false) === true || ($uData['email_verified'] ?? '') === 'true';
    if (!$emailVerified || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return null;
    }

    return [
        'email' => $email,
        'fullName' => trim((string)($uData['name'] ?? '')),
    ];
}

if ($action === 'google_login') {
    $cfg = load_config();
    $googleClientId = trim((string)($cfg['google_oauth_client_id'] ?? ''));
    if ($googleClientId === '') {
        json_error(503, 'El acceso con Google aún no está activado en el servidor.');
    }

    $credential = trim((string)($body['credential'] ?? ''));
    $accessToken = trim((string)($body['accessToken'] ?? ''));
    $gUser = $accessToken !== ''
        ? verify_google_access_token($accessToken, $googleClientId)
        : verify_google_id_token($credential, $googleClientId);
    if ($gUser === null) {
        json_error(401, 'No se pudo validar tu cuenta de Google. Intenta de nuevo.');
    }

    $email = $gUser['email'];
    $gName = $gUser['fullName'] !== '' ? mb_substr($gUser['fullName'], 0, 140) : 'Cliente Diloch';

    $st = $pdo->prepare('SELECT * FROM users WHERE email = ? LIMIT 1');
    $st->execute([$email]);
    $user = $st->fetch();

    if ($user) {
        if (!(int)$user['is_active']) {
            json_error(403, 'Esta cuenta se encuentra desactivada.');
        }
        $role = (string)$user['role'];
        if ($role !== 'CUSTOMER') {
            json_error(403, 'Las cuentas internas (Admin/Caja) deben ingresar con su correo y contraseña.');
        }

        $userId = (int)$user['id'];
        $existingTax = trim((string)($user['tax_id'] ?? ''));

        // Actualizar verificación y nombre real de Google si aún tenía nombre genérico
        $newName = (string)$user['full_name'];
        if (str_starts_with($newName, 'Cliente ') && $gName !== 'Cliente Diloch') {
            $newName = $gName;
        }
        $pdo->prepare('UPDATE users SET full_name = ?, email_verified_at = COALESCE(email_verified_at, UTC_TIMESTAMP(3)), failed_login_attempts = 0, locked_until = NULL WHERE id = ?')
            ->execute([$newName, $userId]);

        if ($existingTax === '') {
            $pendingToken = sign_google_pending_token([
                'mode' => 'existing',
                'userId' => $userId,
                'email' => $email,
                'fullName' => $newName,
                'exp' => time() + 600,
            ]);
            json_response(200, [
                'needsTaxId' => true,
                'pendingToken' => $pendingToken,
                'email' => $email,
                'fullName' => $newName,
            ]);
        }

        create_session_cookie($userId, true);
        write_audit_log($userId, 'GOOGLE_LOGIN_SUCCESS', 'USER', (string)$userId, ['email' => $email], 'AUTH', "Ingresó con Google ({$email})");

        json_response(200, [
            'needsTaxId' => false,
            'user' => [
                'id' => $userId,
                'email' => $email,
                'fullName' => $newName,
                'phone' => $user['phone'] !== null ? (string)$user['phone'] : '',
                'taxId' => $existingTax,
                'role' => 'CUSTOMER',
                'branchId' => null,
                'hasPassword' => isset($user['has_password']) ? (bool)$user['has_password'] : true,
                'emailVerified' => true,
                'permissions' => resolve_role_permissions('CUSTOMER'),
            ],
        ]);
    }

    // Cliente nuevo con Google -> pedir únicamente su Cédula/RUC
    $pendingToken = sign_google_pending_token([
        'mode' => 'new',
        'email' => $email,
        'fullName' => $gName,
        'exp' => time() + 600,
    ]);

    json_response(200, [
        'needsTaxId' => true,
        'pendingToken' => $pendingToken,
        'email' => $email,
        'fullName' => $gName,
    ]);
}

if ($action === 'complete_google_signup') {
    $pendingToken = trim((string)($body['pendingToken'] ?? ''));
    $taxId = preg_replace('/\D+/', '', trim((string)($body['taxId'] ?? ''))) ?? '';
    $acceptedTerms = !empty($body['acceptedTerms']);

    $pending = verify_google_pending_token($pendingToken);
    if ($pending === null) {
        json_error(400, 'La sesión de registro con Google expiró. Pulsa "Acceder con Google" nuevamente.');
    }
    if (!$acceptedTerms) {
        json_error(400, 'Debes aceptar la Política de Privacidad y los Términos del Programa.');
    }
    if (strlen($taxId) < 10 || strlen($taxId) > 13) {
        json_error(400, 'Ingresa tu número de Cédula o RUC válido (10 a 13 dígitos).');
    }

    $email = strtolower((string)$pending['email']);
    $fullName = mb_substr(trim((string)($pending['fullName'] ?? ('Cliente ' . $taxId))), 0, 140);
    if ($fullName === '') {
        $fullName = 'Cliente ' . $taxId;
    }

    if (($pending['mode'] ?? '') === 'existing' && !empty($pending['userId'])) {
        $userId = (int)$pending['userId'];
        $tChk = $pdo->prepare('SELECT id FROM users WHERE tax_id = ? AND id <> ? AND role = "CUSTOMER" LIMIT 1');
        $tChk->execute([$taxId, $userId]);
        if ($tChk->fetch()) {
            json_error(409, 'Esa cédula o RUC ya está registrada en otra Tarjeta Diloch.');
        }

        $pdo->prepare('UPDATE users SET tax_id = ?, email_verified_at = COALESCE(email_verified_at, UTC_TIMESTAMP(3)) WHERE id = ? AND role = "CUSTOMER"')
            ->execute([$taxId, $userId]);

        create_session_cookie($userId, true);
        write_audit_log($userId, 'GOOGLE_TAXID_COMPLETED', 'USER', (string)$userId, ['taxId' => $taxId], 'AUTH', "Completó cédula/RUC tras acceso con Google ({$email})");

        json_response(200, [
            'user' => [
                'id' => $userId,
                'email' => $email,
                'fullName' => $fullName,
                'phone' => '',
                'taxId' => $taxId,
                'role' => 'CUSTOMER',
                'branchId' => null,
                'hasPassword' => false,
                'emailVerified' => true,
                'permissions' => resolve_role_permissions('CUSTOMER'),
            ],
        ]);
    }

    // Crear nuevo cliente verificado con Google + Cédula/RUC
    $eChk = $pdo->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
    $eChk->execute([$email]);
    if ($eChk->fetch()) {
        json_error(409, 'Ese correo ya fue registrado. Intenta pulsar "Acceder con Google" nuevamente.');
    }

    $tChk = $pdo->prepare('SELECT id FROM users WHERE tax_id = ? AND role = "CUSTOMER" LIMIT 1');
    $tChk->execute([$taxId]);
    if ($tChk->fetch()) {
        json_error(409, 'Esa cédula o RUC ya está asociada a una Tarjeta Diloch existente.');
    }

    $hash = password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT);
    $pdo->beginTransaction();
    try {
        $insU = $pdo->prepare(
            'INSERT INTO users (email, full_name, phone, tax_id, password_hash, has_password, role, email_verified_at)
             VALUES (?, ?, NULL, ?, ?, 0, "CUSTOMER", UTC_TIMESTAMP(3))'
        );
        $insU->execute([$email, $fullName, $taxId, $hash]);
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

        attach_referral_if_valid($pdo, $userId, (string)($body['refCode'] ?? ''));

        create_session_cookie($userId, true);
        write_audit_log(
            $userId,
            'USER_REGISTERED_GOOGLE',
            'USER',
            (string)$userId,
            ['accountCode' => $accountCode, 'walletId' => $walletId, 'acceptedTerms' => true],
            'AUTH',
            "Registro con Google + Cédula ({$email}, {$accountCode})"
        );

        json_response(201, [
            'user' => [
                'id' => $userId,
                'email' => $email,
                'fullName' => $fullName,
                'phone' => '',
                'taxId' => $taxId,
                'role' => 'CUSTOMER',
                'branchId' => null,
                'hasPassword' => false,
                'emailVerified' => true,
                'permissions' => resolve_role_permissions('CUSTOMER'),
                'accountCode' => $accountCode,
            ],
        ]);
    } catch (Throwable) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        json_error(500, 'No se pudo completar tu registro con Google.');
    }
}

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
    if (strlen($taxId) < 10 || strlen($taxId) > 13) {
        json_error(400, 'Ingresa tu número de Cédula o RUC (10 a 13 dígitos).');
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
        json_error(409, 'Ese correo ya tiene una cuenta registrada. Puedes iniciar sesión.');
    }

    $tChk = $pdo->prepare('SELECT id FROM users WHERE tax_id = ? AND role = "CUSTOMER" LIMIT 1');
    $tChk->execute([$taxId]);
    if ($tChk->fetch()) {
        json_error(409, 'Esa cédula o RUC ya está asociada a una Tarjeta Diloch existente.');
    }

    $hash = password_hash($password, PASSWORD_DEFAULT);

    $pdo->beginTransaction();
    try {
        $insU = $pdo->prepare(
            'INSERT INTO users (email, full_name, phone, tax_id, password_hash, has_password, role, email_verified_at)
             VALUES (?, ?, ?, ?, ?, 1, "CUSTOMER", UTC_TIMESTAMP(3))'
        );
        $insU->execute([$email, mb_substr($fullName, 0, 140), mb_substr($phone, 0, 30), $taxId, $hash]);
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

        attach_referral_if_valid($pdo, $userId, (string)($body['refCode'] ?? ''));

        create_session_cookie($userId, true);

        write_audit_log(
            $userId,
            'USER_REGISTERED',
            'USER',
            (string)$userId,
            [
                'accountCode' => $accountCode,
                'walletId' => $walletId,
                'acceptedTerms' => true,
                'hasPassword' => true,
            ],
            'AUTH',
            "Registro de cliente {$email} ({$accountCode})"
        );

        json_response(201, [
            'user' => [
                'id' => $userId,
                'email' => $email,
                'fullName' => $fullName,
                'phone' => $phone,
                'taxId' => $taxId,
                'role' => 'CUSTOMER',
                'branchId' => null,
                'hasPassword' => true,
                'emailVerified' => true,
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

if ($action === 'verify_email') {
    $token = trim((string)($body['token'] ?? ''));
    if (!preg_match('/^[a-f0-9]{64}$/i', $token)) {
        json_error(400, 'El enlace de verificación es inválido o está incompleto.');
    }

    $tokenHash = hash('sha256', strtolower($token));
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare(
            'SELECT t.id, t.user_id, t.purpose, u.email, u.full_name, u.phone, u.tax_id, u.role, u.branch_id, u.is_active, u.has_password
             FROM email_auth_tokens t
             INNER JOIN users u ON u.id = t.user_id
             WHERE t.token_hash = ? AND t.used_at IS NULL AND t.expires_at > UTC_TIMESTAMP(3)
             LIMIT 1 FOR UPDATE'
        );
        $st->execute([$tokenHash]);
        $row = $st->fetch();
        if (!$row || !(int)$row['is_active']) {
            $pdo->rollBack();
            json_error(400, 'Este enlace ya fue usado o expiró. Solicita uno nuevo desde Ingresar.');
        }

        $userId = (int)$row['user_id'];
        $purpose = (string)$row['purpose'];

        $pdo->prepare('UPDATE email_auth_tokens SET used_at = UTC_TIMESTAMP(3) WHERE id = ?')
            ->execute([(int)$row['id']]);

        if ($purpose === 'VERIFY_EMAIL') {
            $pdo->prepare('UPDATE users SET email_verified_at = COALESCE(email_verified_at, UTC_TIMESTAMP(3)), failed_login_attempts = 0, locked_until = NULL WHERE id = ?')
                ->execute([$userId]);
        } else {
            $pdo->prepare('UPDATE users SET failed_login_attempts = 0, locked_until = NULL WHERE id = ?')
                ->execute([$userId]);
        }

        $pdo->commit();

        $role = (string)$row['role'];
        create_session_cookie($userId, $role === 'CUSTOMER');

        write_audit_log(
            $userId,
            $purpose === 'VERIFY_EMAIL' ? 'EMAIL_VERIFIED' : 'MAGIC_LOGIN_SUCCESS',
            'USER',
            (string)$userId,
            ['purpose' => $purpose],
            'AUTH',
            $purpose === 'VERIFY_EMAIL' ? "Verificó correo e inició sesión ({$row['email']})" : "Ingresó con enlace de correo ({$row['email']})"
        );

        json_response(200, [
            'purpose' => $purpose,
            'user' => [
                'id' => $userId,
                'email' => (string)$row['email'],
                'fullName' => (string)$row['full_name'],
                'phone' => $row['phone'] !== null ? (string)$row['phone'] : '',
                'taxId' => $row['tax_id'] !== null ? (string)$row['tax_id'] : '',
                'role' => $role,
                'branchId' => $row['branch_id'] !== null ? (int)$row['branch_id'] : null,
                'hasPassword' => (bool)$row['has_password'],
                'emailVerified' => true,
                'permissions' => resolve_role_permissions($role),
            ],
        ]);
    } catch (Throwable) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        json_error(500, 'No se pudo verificar el enlace. Intenta nuevamente.');
    }
}

if ($action === 'resend_verification' || $action === 'magic_link') {
    $email = strtolower(trim((string)($body['email'] ?? '')));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        json_error(400, 'Ingresa un correo electrónico válido.');
    }

    try {
        $st = $pdo->prepare('SELECT id, full_name, role, is_active, email_verified_at FROM users WHERE email = ? LIMIT 1');
        $st->execute([$email]);
        $user = $st->fetch();
    } catch (Throwable) {
        json_error(503, 'Falta aplicar database/004_email_verification_fast_signup.sql en phpMyAdmin.');
    }

    if ($user && (int)$user['is_active'] && (string)$user['role'] === 'CUSTOMER') {
        $userId = (int)$user['id'];
        $isVerified = !empty($user['email_verified_at']);
        $purpose = $isVerified ? 'MAGIC_LOGIN' : 'VERIFY_EMAIL';
        $ttl = $purpose === 'VERIFY_EMAIL' ? 86400 : 900; // 24h verificar, 15m acceso rápido
        $raw = bin2hex(random_bytes(32));

        $pdo->prepare('UPDATE email_auth_tokens SET used_at = UTC_TIMESTAMP(3) WHERE user_id = ? AND purpose = ? AND used_at IS NULL')
            ->execute([$userId, $purpose]);
        $pdo->prepare('INSERT INTO email_auth_tokens (user_id, purpose, token_hash, expires_at) VALUES (?, ?, ?, ?)')
            ->execute([$userId, $purpose, hash('sha256', $raw), gmdate('Y-m-d H:i:s', time() + $ttl)]);

        $linkUrl = app_base_url() . '/#verificar?token=' . $raw;
        $sent = $purpose === 'VERIFY_EMAIL'
            ? send_diloch_email(
                $pdo,
                $email,
                'Verifica tu cuenta · Tarjeta Diloch',
                'Verifica tu Tarjeta Diloch',
                '<p>Pulsa el botón de abajo para verificar tu correo y abrir tu tarjeta digital al instante:</p>',
                '✅ Verificar mi cuenta',
                $linkUrl,
                'Este enlace es válido por 24 horas.'
            )
            : send_diloch_email(
                $pdo,
                $email,
                'Acceso rápido a tu Tarjeta Diloch · Avícola Diloch',
                'Abre tu Tarjeta Diloch en 1 clic',
                '<p>Pulsa el botón de abajo para entrar directo a tu tarjeta de sellos sin escribir contraseña:</p>',
                '🚀 Abrir mi Tarjeta Diloch',
                $linkUrl,
                'Este enlace es válido por 15 minutos y solo se puede usar una vez.'
            );

        write_audit_log(
            $userId,
            $purpose === 'VERIFY_EMAIL' ? 'VERIFICATION_RESENT' : 'MAGIC_LINK_REQUESTED',
            'USER',
            (string)$userId,
            ['mailSent' => $sent],
            'AUTH',
            ($purpose === 'VERIFY_EMAIL' ? 'Reenvió correo de verificación' : 'Solicitó enlace de acceso rápido') . " ({$email})"
        );
    }

    json_response(200, [
        'message' => $action === 'resend_verification'
            ? 'Si tu correo está pendiente de verificación, te enviamos un nuevo botón de confirmación (revisa también Spam).'
            : 'Si tu correo está registrado como cliente, te enviamos un botón para abrir tu Tarjeta Diloch al instante (revisa también Spam).',
    ]);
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
        json_error(401, 'Credenciales inválidas. Verifica tu correo y contraseña (o entra con enlace a tu correo).');
    }

    if ((string)$user['role'] === 'CUSTOMER' && array_key_exists('email_verified_at', $user) && empty($user['email_verified_at'])) {
        json_response(403, [
            'error' => 'Primero debes verificar tu correo. Revisa tu bandeja y pulsa "Verificar mi cuenta", o solicita un reenvío.',
            'needsVerification' => true,
        ]);
    }

    $pdo->prepare('UPDATE users SET failed_login_attempts = 0, locked_until = NULL WHERE id = ?')
        ->execute([(int)$user['id']]);

    $role = (string)$user['role'];
    create_session_cookie((int)$user['id'], $role === 'CUSTOMER');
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

        $resetUrl = app_base_url() . '/#restablecer?token=' . $raw;
        $mailSent = send_diloch_email(
            $pdo,
            $email,
            'Restablece tu contraseña · Avícola Diloch',
            'Hola, ' . (string)$user['full_name'],
            '<p>Recibimos una solicitud para crear o cambiar la contraseña de tu cuenta en <b>Avícola Diloch</b>.</p>'
            . '<p>Este enlace es válido por <b>30 minutos</b> y solo puede usarse una vez.</p>',
            '🔑 Crear nueva contraseña',
            $resetUrl,
            'Si no solicitaste este cambio, puedes ignorar este correo de forma segura.'
        );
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

        try {
            $pdo->prepare('UPDATE users SET password_hash = ?, has_password = 1, email_verified_at = COALESCE(email_verified_at, UTC_TIMESTAMP(3)), failed_login_attempts = 0, locked_until = NULL WHERE id = ?')
                ->execute([$newHash, $userId]);
        } catch (Throwable) {
            $pdo->prepare('UPDATE users SET password_hash = ?, failed_login_attempts = 0, locked_until = NULL WHERE id = ?')
                ->execute([$newHash, $userId]);
        }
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
