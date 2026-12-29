<?php
declare(strict_types=1);

if (basename((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === '_bootstrap.php') {
    http_response_code(403);
    exit('Acceso denegado.');
}

const SESSION_COOKIE_NAME = 'diloch_session';
const MAX_FAILED_LOGIN_ATTEMPTS = 5;
const LOCKOUT_MINUTES = 15;

function load_config(): array
{
    static $cfg = null;
    if ($cfg !== null) {
        return $cfg;
    }

    $configPath = __DIR__ . '/config.php';
    if (!is_file($configPath)) {
        if (PHP_SAPI === 'cli') {
            $configPath = __DIR__ . '/config.example.php';
        } else {
            json_error(500, 'Falta configurar api/config.php en el servidor.');
        }
    }

    /** @var array<string, mixed> $loaded */
    $loaded = require $configPath;
    $cfg = $loaded;
    return $cfg;
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $cfg = load_config();
    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
        (string)($cfg['db_host'] ?? 'localhost'),
        (int)($cfg['db_port'] ?? 3306),
        (string)($cfg['db_name'] ?? '')
    );

    $pdo = new PDO($dsn, (string)($cfg['db_user'] ?? ''), (string)($cfg['db_pass'] ?? ''), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);

    return $pdo;
}

function json_response(int $status, array $payload): never
{
    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
    }
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function json_error(int $status, string $message): never
{
    json_response($status, ['error' => $message]);
}

function read_json_body(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return [];
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        json_error(400, 'JSON inválido.');
    }
    return $decoded;
}

function client_ip(): ?string
{
    $forwarded = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? null;
    if (is_string($forwarded) && $forwarded !== '') {
        $parts = explode(',', $forwarded);
        return substr(trim($parts[0]), 0, 45);
    }
    $remote = $_SERVER['REMOTE_ADDR'] ?? null;
    return is_string($remote) ? substr($remote, 0, 45) : null;
}

function client_user_agent(): ?string
{
    $ua = $_SERVER['HTTP_USER_AGENT'] ?? null;
    return is_string($ua) ? substr($ua, 0, 255) : null;
}

function is_https_request(): bool
{
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        return true;
    }
    return (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
}

function verify_same_origin(bool $allowMultipart = false): void
{
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
        return;
    }

    $contentType = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
    $isJson = strpos($contentType, 'application/json') !== false;
    $isMultipart = $allowMultipart && strpos($contentType, 'multipart/form-data') !== false;
    if (!$isJson && !$isMultipart) {
        json_error(415, $allowMultipart ? 'Content-Type no soportado.' : 'Content-Type debe ser application/json.');
    }
    if ($isMultipart && strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) !== 'xmlhttprequest') {
        json_error(403, 'Solicitud inválida.');
    }

    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    $host = $_SERVER['HTTP_HOST'] ?? '';
    if ($origin !== '' && $host !== '') {
        $originHost = parse_url($origin, PHP_URL_HOST);
        $originPort = parse_url($origin, PHP_URL_PORT);
        $expected = $originPort ? ($originHost . ':' . $originPort) : $originHost;
        if (strcasecmp((string)$expected, (string)$host) !== 0) {
            json_error(403, 'Origen no autorizado.');
        }
    }
}

function app_base_url(): string
{
    $cfg = load_config();
    $appUrl = rtrim(trim((string)($cfg['app_url'] ?? '')), '/');
    if ($appUrl === '' || stripos($appUrl, 'tudominio.com') !== false) {
        $scheme = is_https_request() ? 'https' : 'http';
        $host = (string)($_SERVER['HTTP_HOST'] ?? 'avicoladilochec.com');
        $appUrl = $scheme . '://' . $host;
    }
    return $appUrl;
}

function diloch_smtp_is_configured(): bool
{
    $cfg = load_config();
    return trim((string)($cfg['smtp_host'] ?? '')) !== ''
        && trim((string)($cfg['smtp_user'] ?? '')) !== ''
        && trim((string)($cfg['smtp_pass'] ?? '')) !== '';
}

function diloch_smtp_read($fp): string
{
    $data = '';
    while (!feof($fp)) {
        $line = fgets($fp, 515);
        if ($line === false) {
            break;
        }
        $data .= $line;
        if (strlen($line) < 4 || $line[3] === ' ') {
            break;
        }
    }
    return $data;
}

function diloch_smtp_cmd($fp, string $cmd, array $expectedCodes): bool
{
    fwrite($fp, $cmd . "\r\n");
    $resp = diloch_smtp_read($fp);
    $code = (int)substr(trim($resp), 0, 3);
    return in_array($code, $expectedCodes, true);
}

function diloch_send_smtp_mail(
    array $cfg,
    string $fromEmail,
    string $replyTo,
    string $toEmail,
    string $subjectEncoded,
    string $htmlBody
): bool {
    $host = trim((string)($cfg['smtp_host'] ?? ''));
    $port = (int)($cfg['smtp_port'] ?? 465);
    $user = trim((string)($cfg['smtp_user'] ?? ''));
    $pass = (string)($cfg['smtp_pass'] ?? '');
    $enc = strtolower(trim((string)($cfg['smtp_encryption'] ?? ($port === 465 ? 'ssl' : 'tls'))));

    if ($host === '' || $user === '' || $pass === '') {
        return false;
    }

    $remote = ($enc === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
    $ctx = stream_context_create([
        'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => false,
        ],
    ]);
    $fp = @stream_socket_client($remote, $errno, $errstr, 10, STREAM_CLIENT_CONNECT, $ctx);
    if (!is_resource($fp)) {
        return false;
    }
    stream_set_timeout($fp, 10);

    try {
        $greet = diloch_smtp_read($fp);
        if ((int)substr(trim($greet), 0, 3) !== 220) {
            return false;
        }
        $ehloHost = preg_replace('/[^a-zA-Z0-9.-]/', '', (string)($_SERVER['HTTP_HOST'] ?? 'avicoladilochec.com')) ?: 'avicoladilochec.com';
        if (!diloch_smtp_cmd($fp, 'EHLO ' . $ehloHost, [250])) {
            return false;
        }
        if ($enc === 'tls') {
            if (!diloch_smtp_cmd($fp, 'STARTTLS', [220])) {
                return false;
            }
            $crypto = @stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT);
            if ($crypto !== true) {
                return false;
            }
            if (!diloch_smtp_cmd($fp, 'EHLO ' . $ehloHost, [250])) {
                return false;
            }
        }
        if (!diloch_smtp_cmd($fp, 'AUTH LOGIN', [334])) {
            return false;
        }
        if (!diloch_smtp_cmd($fp, base64_encode($user), [334])) {
            return false;
        }
        if (!diloch_smtp_cmd($fp, base64_encode($pass), [235])) {
            return false;
        }

        $envelopeFrom = filter_var($user, FILTER_VALIDATE_EMAIL) ? $user : $fromEmail;
        if (!diloch_smtp_cmd($fp, 'MAIL FROM:<' . $envelopeFrom . '>', [250])) {
            return false;
        }
        if (!diloch_smtp_cmd($fp, 'RCPT TO:<' . $toEmail . '>', [250, 251])) {
            return false;
        }
        if (!diloch_smtp_cmd($fp, 'DATA', [354])) {
            return false;
        }

        $msgId = '<' . bin2hex(random_bytes(12)) . '@' . $ehloHost . '>';
        $rawHeaders = "Date: " . gmdate('r') . "\r\n"
            . "Message-ID: {$msgId}\r\n"
            . "From: Avicola Diloch <{$envelopeFrom}>\r\n"
            . "Reply-To: {$replyTo}\r\n"
            . "To: <{$toEmail}>\r\n"
            . "Subject: {$subjectEncoded}\r\n"
            . "MIME-Version: 1.0\r\n"
            . "Content-Type: text/html; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: base64\r\n";

        $encodedBody = rtrim(chunk_split(base64_encode($htmlBody), 76, "\r\n"));
        $payload = $rawHeaders . "\r\n" . $encodedBody . "\r\n.";
        if (!diloch_smtp_cmd($fp, $payload, [250])) {
            return false;
        }
        @fwrite($fp, "QUIT\r\n");
        return true;
    } finally {
        @fclose($fp);
    }
}

function send_diloch_email(
    PDO $pdo,
    string $toEmail,
    string $subjectText,
    string $heading,
    string $introHtml,
    string $ctaLabel,
    string $ctaUrl,
    string $footerNote = 'Si no solicitaste este mensaje, puedes ignorarlo con seguridad.'
): bool {
    $baseUrl = app_base_url();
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

    $safeHeading = htmlspecialchars($heading, ENT_QUOTES, 'UTF-8');
    $safeCtaLabel = htmlspecialchars($ctaLabel, ENT_QUOTES, 'UTF-8');
    $safeUrl = htmlspecialchars($ctaUrl, ENT_QUOTES, 'UTF-8');
    $safeFooter = htmlspecialchars($footerNote, ENT_QUOTES, 'UTF-8');
    $subject = '=?UTF-8?B?' . base64_encode($subjectText) . '?=';

    $htmlBody = '<!doctype html><html lang="es"><body style="margin:0;padding:24px;background:#FFF8E7;font-family:Arial,sans-serif;color:#3A1410;">'
        . '<div style="max-width:520px;margin:auto;background:#FFFFFF;border:3px solid #3A1410;border-radius:18px;overflow:hidden;">'
        . '<div style="background:#C8102E;color:#FFFFFF;padding:18px 24px;font-size:20px;font-weight:bold;">Avícola <span style="color:#FFC72C;">Diloch</span></div>'
        . '<div style="padding:24px;">'
        . '<h2 style="margin-top:0;color:#3A1410;">' . $safeHeading . '</h2>'
        . '<div style="line-height:1.55;">' . $introHtml . '</div>'
        . '<p style="margin:26px 0;"><a href="' . $safeUrl . '" style="display:inline-block;background:#C8102E;color:#FFFFFF;text-decoration:none;font-weight:bold;font-size:16px;padding:14px 26px;border-radius:999px;border:3px solid #3A1410;">' . $safeCtaLabel . '</a></p>'
        . '<p style="font-size:13px;color:#7A5A52;">Si el botón no abre, copia y pega este enlace en tu navegador:</p>'
        . '<p style="font-size:12px;word-break:break-all;color:#3A1410;">' . $safeUrl . '</p>'
        . '<p style="font-size:13px;color:#7A5A52;margin-top:18px;">' . $safeFooter . '</p>'
        . '</div></div></body></html>';

    // 1) Envío autenticado por SMTP (Hostinger SMTP o Gmail App Password) — entrega garantizada
    if (diloch_smtp_is_configured()) {
        if (diloch_send_smtp_mail($cfg, $mailFrom, $replyTo, $toEmail, $subject, $htmlBody)) {
            return true;
        }
    }

    // 2) Respaldo con PHP mail() si no hay SMTP configurado
    $headers = "MIME-Version: 1.0\r\n"
        . "Content-Type: text/html; charset=UTF-8\r\n"
        . "From: Avicola Diloch <{$mailFrom}>\r\n"
        . "Reply-To: {$replyTo}\r\n"
        . "X-Mailer: AvicolaDiloch-PHP\r\n";

    $safeEnvelope = preg_replace('/[^a-zA-Z0-9._@+-]/', '', $mailFrom) ?? '';
    $sent = $safeEnvelope !== ''
        ? @mail($toEmail, $subject, $htmlBody, $headers, '-f' . $safeEnvelope)
        : false;
    if (!$sent) {
        $sent = @mail($toEmail, $subject, $htmlBody, $headers);
    }
    return (bool)$sent;
}

/**
 * Aplica de forma segura e idempotente (sin DROP/TRUNCATE) la migración 004
 * de verificación de correo y registro rápido si todavía no existe en MySQL.
 * Debe ejecutarse siempre FUERA de transacciones activas.
 */
function ensure_email_auth_schema(PDO $pdo): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }

    try {
        $hasEv = (bool)$pdo->query("SHOW COLUMNS FROM `users` LIKE 'email_verified_at'")->fetch();
        if (!$hasEv) {
            $pdo->exec('ALTER TABLE `users` ADD COLUMN `email_verified_at` DATETIME(3) NULL AFTER `is_active`');
            $pdo->exec('UPDATE `users` SET `email_verified_at` = COALESCE(`created_at`, UTC_TIMESTAMP(3)) WHERE `email_verified_at` IS NULL');
        }
        $hasPw = (bool)$pdo->query("SHOW COLUMNS FROM `users` LIKE 'has_password'")->fetch();
        if (!$hasPw) {
            $pdo->exec('ALTER TABLE `users` ADD COLUMN `has_password` TINYINT(1) NOT NULL DEFAULT 1 AFTER `password_hash`');
        }
        $hasTbl = (bool)$pdo->query("SHOW TABLES LIKE 'email_auth_tokens'")->fetch();
        if (!$hasTbl) {
            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS `email_auth_tokens` (
                  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                  `user_id` BIGINT UNSIGNED NOT NULL,
                  `purpose` ENUM('VERIFY_EMAIL', 'MAGIC_LOGIN') NOT NULL DEFAULT 'VERIFY_EMAIL',
                  `token_hash` VARCHAR(64) NOT NULL,
                  `poll_token_hash` VARCHAR(64) NULL,
                  `expires_at` DATETIME(3) NOT NULL,
                  `used_at` DATETIME(3) NULL,
                  `poll_claimed_at` DATETIME(3) NULL,
                  `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                  PRIMARY KEY (`id`),
                  UNIQUE KEY `uq_email_auth_token_hash` (`token_hash`),
                  KEY `idx_email_auth_poll_hash` (`poll_token_hash`),
                  KEY `idx_email_auth_user_purpose` (`user_id`, `purpose`, `expires_at`),
                  CONSTRAINT `fk_email_auth_user_id`
                    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
        } else {
            $hasPoll = (bool)$pdo->query("SHOW COLUMNS FROM `email_auth_tokens` LIKE 'poll_token_hash'")->fetch();
            if (!$hasPoll) {
                $pdo->exec('ALTER TABLE `email_auth_tokens` ADD COLUMN `poll_token_hash` VARCHAR(64) NULL AFTER `token_hash`');
                $pdo->exec('ALTER TABLE `email_auth_tokens` ADD KEY `idx_email_auth_poll_hash` (`poll_token_hash`)');
            }
            $hasClaimed = (bool)$pdo->query("SHOW COLUMNS FROM `email_auth_tokens` LIKE 'poll_claimed_at'")->fetch();
            if (!$hasClaimed) {
                $pdo->exec('ALTER TABLE `email_auth_tokens` ADD COLUMN `poll_claimed_at` DATETIME(3) NULL AFTER `used_at`');
            }
        }
        $ready = true;
    } catch (Throwable) {
        $ready = false;
    }
    return $ready;
}

/**
 * Aplica de forma segura e idempotente (sin DROP/TRUNCATE) la migración 005:
 * tabla faqs, tabla referrals y columnas opcionales users.birth_date / referred_by_user_id.
 * Debe ejecutarse siempre FUERA de transacciones activas.
 */
function ensure_growth_schema(PDO $pdo): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }

    try {
        $hasBd = (bool)$pdo->query("SHOW COLUMNS FROM `users` LIKE 'birth_date'")->fetch();
        if (!$hasBd) {
            $pdo->exec('ALTER TABLE `users` ADD COLUMN `birth_date` DATE NULL AFTER `phone`');
        }
        $hasAv = (bool)$pdo->query("SHOW COLUMNS FROM `users` LIKE 'avatar_url'")->fetch();
        if (!$hasAv) {
            $pdo->exec('ALTER TABLE `users` ADD COLUMN `avatar_url` VARCHAR(255) NULL AFTER `birth_date`');
        }
        $hasRef = (bool)$pdo->query("SHOW COLUMNS FROM `users` LIKE 'referred_by_user_id'")->fetch();
        if (!$hasRef) {
            $pdo->exec('ALTER TABLE `users` ADD COLUMN `referred_by_user_id` BIGINT UNSIGNED NULL AFTER `branch_id`');
        }
        $hasFaqs = (bool)$pdo->query("SHOW TABLES LIKE 'faqs'")->fetch();
        if (!$hasFaqs) {
            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS `faqs` (
                  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                  `question` VARCHAR(200) NOT NULL,
                  `answer` TEXT NOT NULL,
                  `sort_order` INT UNSIGNED NOT NULL DEFAULT 0,
                  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
                  `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                  `updated_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
                  PRIMARY KEY (`id`),
                  KEY `idx_faqs_active_sort` (`is_active`, `sort_order`, `id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
            $cnt = (int)$pdo->query('SELECT COUNT(*) FROM `faqs`')->fetchColumn();
            if ($cnt === 0) {
                $insF = $pdo->prepare('INSERT INTO `faqs` (`question`, `answer`, `sort_order`, `is_active`) VALUES (?, ?, ?, 1)');
                $insF->execute(['¿Cómo gano puntos?', 'Con cada compra de $10 o más sumas 1 punto. Muestra tu QR en caja o da tu Cédula/RUC en tu factura electrónica.', 1]);
                $insF->execute(['¿Qué pasa al llegar a 10 puntos?', 'Tu tarjeta queda completa y puedes elegir y canjear tu premio gratis en cualquiera de nuestros locales.', 2]);
                $insF->execute(['No me sumaron un punto', 'Escríbenos por WhatsApp o correo con la fecha y el local de tu compra y lo revisamos al instante.', 3]);
            }
        }
        $hasRefs = (bool)$pdo->query("SHOW TABLES LIKE 'referrals'")->fetch();
        if (!$hasRefs) {
            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS `referrals` (
                  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                  `referrer_user_id` BIGINT UNSIGNED NOT NULL,
                  `referred_user_id` BIGINT UNSIGNED NOT NULL,
                  `status` ENUM('PENDING', 'REWARDED') NOT NULL DEFAULT 'PENDING',
                  `reward_ledger_entry_id` BIGINT UNSIGNED NULL,
                  `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                  `rewarded_at` DATETIME(3) NULL,
                  PRIMARY KEY (`id`),
                  UNIQUE KEY `uq_referrals_referred` (`referred_user_id`),
                  KEY `idx_referrals_referrer_status` (`referrer_user_id`, `status`),
                  CONSTRAINT `fk_referrals_referrer`
                    FOREIGN KEY (`referrer_user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
                  CONSTRAINT `fk_referrals_referred`
                    FOREIGN KEY (`referred_user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
        }
        $ready = true;
    } catch (Throwable) {
        $ready = false;
    }
    return $ready;
}

/**
 * Envía avisos reales (correo si notify_points=1 + push gratis Google Wallet) al acreditar sellos.
 * Nunca lanza excepciones hacia el flujo de caja.
 */
function notify_customer_point_earned(
    PDO $pdo,
    int $walletId,
    int $pointsAwarded,
    int $balanceAfter,
    int $pointsPerCard,
    string $branchName,
    int $amountCents,
    string $reasonLabel = ''
): void {
    if ($pointsAwarded <= 0) {
        return;
    }
    try {
        $st = $pdo->prepare(
            'SELECT u.id, u.email, u.full_name, u.notify_points, w.account_code
             FROM wallet_accounts w
             INNER JOIN users u ON u.id = w.user_id
             WHERE w.id = ?
             LIMIT 1'
        );
        $st->execute([$walletId]);
        $row = $st->fetch();
        if (!$row) {
            return;
        }

        $firstName = explode(' ', trim((string)$row['full_name']))[0] ?: 'cliente';
        $remaining = max(0, $pointsPerCard - $balanceAfter);
        $isComplete = $balanceAfter >= $pointsPerCard;
        $baseUrl = app_base_url();

        // 1) Push gratuito vía Google Wallet (si está configurado)
        if (function_exists('gw_send_object_message')) {
            $gwHeader = $isComplete
                ? '🎉 ¡Tarjeta Diloch completa!'
                : "+{$pointsAwarded} sello en Avícola Diloch";
            $gwBody = $isComplete
                ? "¡Felicidades {$firstName}! Llegaste a {$balanceAfter}/{$pointsPerCard} sellos. Entra a tu tarjeta y elige tu premio gratis."
                : ($reasonLabel !== ''
                    ? "{$reasonLabel}. Ya llevas {$balanceAfter}/{$pointsPerCard} sellos (te faltan {$remaining})."
                    : "Compra registrada en {$branchName}. Ya llevas {$balanceAfter}/{$pointsPerCard} sellos (te faltan {$remaining}).");
            gw_send_object_message($pdo, $walletId, $gwHeader, $gwBody);
        }

        // 2) Correo real si el cliente tiene activado notify_points
        if ((int)($row['notify_points'] ?? 0) === 1 && filter_var((string)$row['email'], FILTER_VALIDATE_EMAIL)) {
            $amtTxt = '$' . number_format($amountCents / 100, 2);
            $safeName = htmlspecialchars($firstName, ENT_QUOTES, 'UTF-8');
            $safeBranch = htmlspecialchars($branchName, ENT_QUOTES, 'UTF-8');
            if ($isComplete) {
                $subject = '🎉 ¡Completaste tu Tarjeta Diloch! Elige tu premio gratis';
                $heading = "¡Felicidades {$firstName}, completaste {$pointsPerCard}/{$pointsPerCard} sellos!";
                $intro = "<p>Hola <b>{$safeName}</b>, acabas de completar tu <b>Tarjeta Diloch</b>"
                    . ($reasonLabel !== '' ? ' (' . htmlspecialchars($reasonLabel, ENT_QUOTES, 'UTF-8') . ')' : " con tu compra de <b>{$amtTxt}</b> en <b>{$safeBranch}</b>")
                    . '.</p><p>Entra ahora a tu tarjeta digital para <b>elegir tu premio gratis</b> y retirarlo en cualquiera de nuestras sucursales.</p>';
                send_diloch_email($pdo, (string)$row['email'], $subject, $heading, $intro, 'Elegir mi premio gratis', $baseUrl . '/#tarjeta', 'Puedes desactivar estos avisos en Configuración dentro de tu panel.');
            } else {
                $subject = "🍗 ¡Sumaste +{$pointsAwarded} sello en Avícola Diloch! ({$balanceAfter}/{$pointsPerCard})";
                $heading = "¡Sumaste +{$pointsAwarded} sello en tu Tarjeta Diloch!";
                $intro = "<p>Hola <b>{$safeName}</b>, "
                    . ($reasonLabel !== '' ? htmlspecialchars($reasonLabel, ENT_QUOTES, 'UTF-8') : "gracias por tu compra de <b>{$amtTxt}</b> en <b>{$safeBranch}</b>")
                    . ".</p><p>Tu avance actual es de <b>{$balanceAfter} / {$pointsPerCard} sellos</b>. ¡Te faltan solo <b>{$remaining}</b> para tu premio gratis!</p>";
                send_diloch_email($pdo, (string)$row['email'], $subject, $heading, $intro, 'Ver mi Tarjeta Diloch', $baseUrl . '/#tarjeta', 'Puedes desactivar estos avisos en Configuración dentro de tu panel.');
            }
        }
    } catch (Throwable) {
        // Nunca bloquear la operación de caja por un fallo de correo/push
    }
}

/**
 * Otorga de forma atómica e idempotente +1 sello PROMO_BONUS al cliente que invitó a un amigo,
 * cuando ese amigo realiza su primera compra calificada (>= mínimo).
 */
function process_pending_referral_bonus(PDO $pdo, int $referredWalletId, int $purchaseId, int $actorUserId, int $pointsPerCard): void
{
    try {
        if (!ensure_growth_schema($pdo)) {
            return;
        }
        $uSt = $pdo->prepare('SELECT user_id FROM wallet_accounts WHERE id = ? LIMIT 1');
        $uSt->execute([$referredWalletId]);
        $referredUserId = (int)($uSt->fetchColumn() ?: 0);
        if ($referredUserId <= 0) {
            return;
        }

        $pdo->beginTransaction();
        $rSt = $pdo->prepare('SELECT id, referrer_user_id, status FROM referrals WHERE referred_user_id = ? FOR UPDATE');
        $rSt->execute([$referredUserId]);
        $ref = $rSt->fetch();
        if (!$ref || (string)$ref['status'] !== 'PENDING') {
            $pdo->rollBack();
            return;
        }

        $referrerUserId = (int)$ref['referrer_user_id'];
        if ($referrerUserId === $referredUserId) {
            $pdo->rollBack();
            return;
        }

        $wSt = $pdo->prepare('SELECT id, current_balance, version, status FROM wallet_accounts WHERE user_id = ? FOR UPDATE');
        $wSt->execute([$referrerUserId]);
        $refWallet = $wSt->fetch();
        if (!$refWallet || (string)$refWallet['status'] !== 'ACTIVE') {
            $pdo->rollBack();
            return;
        }

        $balanceBefore = (int)$refWallet['current_balance'];
        // Si el invitador ya tiene tarjeta llena, dejamos el bono pendiente hasta que canjee
        if ($balanceBefore >= $pointsPerCard) {
            $pdo->rollBack();
            return;
        }

        $balanceAfter = $balanceBefore + 1;
        $idempKey = 'REFERRAL-BONUS-' . (int)$ref['id'];

        $dup = $pdo->prepare('SELECT id FROM ledger_entries WHERE idempotency_key = ? LIMIT 1');
        $dup->execute([$idempKey]);
        if ($dup->fetch()) {
            $pdo->rollBack();
            return;
        }

        $insL = $pdo->prepare(
            'INSERT INTO ledger_entries (wallet_id, direction, entry_type, amount, balance_before, balance_after, idempotency_key, reference_type, reference_id, description, actor_user_id, metadata)
             VALUES (?, "CREDIT", "PROMO_BONUS", 1, ?, ?, ?, "REFERRAL", ?, ?, ?, ?)'
        );
        $insL->execute([
            (int)$refWallet['id'],
            $balanceBefore,
            $balanceAfter,
            $idempKey,
            (string)$ref['id'],
            'Bono +1 sello por invitar a un amigo (primera compra)',
            $actorUserId,
            json_encode(['referralId' => (int)$ref['id'], 'referredUserId' => $referredUserId, 'purchaseId' => $purchaseId], JSON_UNESCAPED_UNICODE),
        ]);
        $ledgerId = (int)$pdo->lastInsertId();

        $pdo->prepare('UPDATE wallet_accounts SET current_balance = ?, version = version + 1 WHERE id = ? AND version = ?')
            ->execute([$balanceAfter, (int)$refWallet['id'], (int)$refWallet['version']]);

        $pdo->prepare('UPDATE referrals SET status = "REWARDED", reward_ledger_entry_id = ?, rewarded_at = UTC_TIMESTAMP(3) WHERE id = ?')
            ->execute([$ledgerId, (int)$ref['id']]);

        $pdo->commit();

        write_audit_log(
            $actorUserId,
            'REFERRAL_BONUS_AWARDED',
            'WALLET_ACCOUNT',
            (string)$refWallet['id'],
            ['referralId' => (int)$ref['id'], 'referredUserId' => $referredUserId, 'purchaseId' => $purchaseId, 'balanceAfter' => $balanceAfter],
            'TRANSACTION',
            "Bono +1 sello por referido #{$ref['id']} acreditado a billetera #{$refWallet['id']}"
        );

        if (function_exists('gw_sync_wallet_pass')) {
            gw_sync_wallet_pass($pdo, (int)$refWallet['id'], false);
        }
        notify_customer_point_earned(
            $pdo,
            (int)$refWallet['id'],
            1,
            $balanceAfter,
            $pointsPerCard,
            'Avícola Diloch',
            0,
            '¡Tu amigo invitado hizo su primera compra y ganaste +1 sello de referido!'
        );
    } catch (Throwable) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }
}

function default_site_settings(): array
{
    return [
        'promo_banner_enabled' => '0',
        'promo_banner_text' => '',
        'whatsapp_number' => '593963914531',
        'whatsapp_message' => 'Holaa, quiero comprar en la sucursal...',
        'support_email' => 'soporte@avicoladiloch.com',
    ];
}

function load_site_settings(PDO $pdo): array
{
    $defaults = default_site_settings();
    $settings = $defaults;
    try {
        $rows = $pdo->query('SELECT setting_key, setting_value FROM site_settings')->fetchAll();
        foreach ($rows as $row) {
            $k = (string)($row['setting_key'] ?? '');
            $v = (string)($row['setting_value'] ?? '');
            if (!array_key_exists($k, $settings)) {
                continue;
            }
            if ($k === 'whatsapp_number' && trim($v) === '') {
                continue;
            }
            if ($k === 'whatsapp_message' && (trim($v) === '' || $v === 'Hola Avícola Diloch, quiero hacer un pedido.' || $v === 'Holaa😊, quiero comprar en la sucursal...')) {
                continue;
            }
            $settings[$k] = $v;
        }
    } catch (Throwable) {
        // Tabla aún no migrada: devolver valores por defecto seguros
    }
    return $settings;
}

function safe_delete_avatar_image(string $imageUrl): void
{
    if (!str_starts_with($imageUrl, 'uploads/avatars/')) {
        return;
    }
    $baseName = basename($imageUrl);
    if ($baseName === '' || $baseName === '.gitkeep' || str_starts_with($baseName, '.')) {
        return;
    }
    $avatarDir = realpath(__DIR__ . '/../uploads/avatars');
    if ($avatarDir === false) {
        return;
    }
    $target = realpath($avatarDir . DIRECTORY_SEPARATOR . $baseName);
    if ($target !== false && str_starts_with($target, $avatarDir . DIRECTORY_SEPARATOR) && is_file($target)) {
        @unlink($target);
    }
}

function safe_delete_promo_image(string $imageUrl): void
{
    if (!str_starts_with($imageUrl, 'uploads/promos/')) {
        return;
    }
    $baseName = basename($imageUrl);
    if ($baseName === '' || $baseName === '.gitkeep' || str_starts_with($baseName, '.')) {
        return;
    }
    $promoDir = realpath(__DIR__ . '/../uploads/promos');
    if ($promoDir === false) {
        return;
    }
    $target = realpath($promoDir . DIRECTORY_SEPARATOR . $baseName);
    if ($target !== false && str_starts_with($target, $promoDir . DIRECTORY_SEPARATOR) && is_file($target)) {
        @unlink($target);
    }
}

function branch_ip_list(string $raw): array
{
    return array_values(array_filter(array_map('trim', explode(',', $raw)), static fn (string $v): bool => $v !== ''));
}

function detect_branch_by_ip(?string $ip): ?array
{
    if ($ip === null || $ip === '') {
        return null;
    }
    try {
        $rows = db()->query('SELECT id, name, allowed_ips FROM branches WHERE is_active = 1 ORDER BY id ASC')->fetchAll();
    } catch (Throwable) {
        return null;
    }
    foreach ($rows as $row) {
        $list = branch_ip_list((string)($row['allowed_ips'] ?? ''));
        if ($list !== [] && in_array($ip, $list, true)) {
            return ['id' => (int)$row['id'], 'name' => (string)$row['name']];
        }
    }
    return null;
}

function check_ip_authorized(?int $branchId, ?string $ip): bool
{
    if ($ip === null || $ip === '') {
        return false;
    }
    if ($branchId !== null && $branchId > 0) {
        try {
            $st = db()->prepare('SELECT allowed_ips FROM branches WHERE id = ? LIMIT 1');
            $st->execute([$branchId]);
            $row = $st->fetch();
        } catch (Throwable) {
            return false;
        }
        if (!$row) {
            return false;
        }
        $list = branch_ip_list((string)($row['allowed_ips'] ?? ''));
        return $list !== [] && in_array($ip, $list, true);
    }

    return detect_branch_by_ip($ip) !== null;
}

function write_audit_log(
    ?int $actorUserId,
    string $action,
    string $targetType,
    string $targetId,
    ?array $metadata = null,
    string $category = 'SYSTEM',
    string $detailsText = '',
    ?int $branchId = null
): void {
    $ip = client_ip();
    $resolvedBranchId = $branchId;
    if ($resolvedBranchId === null) {
        $detected = detect_branch_by_ip($ip);
        $resolvedBranchId = $detected ? $detected['id'] : null;
    }
    $ipAuthorized = check_ip_authorized($resolvedBranchId, $ip) ? 1 : 0;

    try {
        $st = db()->prepare(
            'INSERT INTO audit_logs (actor_user_id, event_category, action, target_type, target_id, branch_id, ip_address, ip_authorized, user_agent, details_text, metadata)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $st->execute([
            $actorUserId,
            substr($category, 0, 32),
            substr($action, 0, 80),
            substr($targetType, 0, 48),
            substr($targetId, 0, 64),
            $resolvedBranchId,
            $ip,
            $ipAuthorized,
            client_user_agent(),
            mb_substr($detailsText, 0, 255),
            $metadata !== null ? json_encode($metadata, JSON_UNESCAPED_UNICODE) : null,
        ]);
    } catch (Throwable) {
        // Fallback para esquemas antiguos sin event_category / details_text
        try {
            $st = db()->prepare(
                'INSERT INTO audit_logs (actor_user_id, action, target_type, target_id, branch_id, ip_address, ip_authorized, user_agent, metadata)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $st->execute([
                $actorUserId,
                substr($action, 0, 80),
                substr($targetType, 0, 48),
                substr($targetId, 0, 64),
                $resolvedBranchId,
                $ip,
                $ipAuthorized,
                client_user_agent(),
                $metadata !== null ? json_encode($metadata, JSON_UNESCAPED_UNICODE) : null,
            ]);
        } catch (Throwable) {
            // No bloquear la operación principal si la tabla de auditoría está incompleta
        }
    }
}

function create_session_cookie(int $userId, bool $longLived = false): void
{
    $cfg = load_config();
    $defaultTtl = $longLived ? 720 : 168; // 30 días para clientes verificados, 7 días por defecto
    $ttlHours = max(1, (int)($cfg['session_ttl_hours'] ?? $defaultTtl));
    if ($longLived && $ttlHours < 720) {
        $ttlHours = 720;
    }
    $rawToken = bin2hex(random_bytes(32));
    $tokenHash = hash('sha256', $rawToken);
    $expiresTs = time() + ($ttlHours * 3600);
    $expiresSql = gmdate('Y-m-d H:i:s', $expiresTs);

    $st = db()->prepare(
        'INSERT INTO user_sessions (user_id, token_hash, ip_address, user_agent, expires_at)
         VALUES (?, ?, ?, ?, ?)'
    );
    $st->execute([$userId, $tokenHash, client_ip(), client_user_agent(), $expiresSql]);

    setcookie(SESSION_COOKIE_NAME, $rawToken, [
        'expires' => $expiresTs,
        'path' => '/',
        'secure' => is_https_request(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function clear_session_cookie(): void
{
    setcookie(SESSION_COOKIE_NAME, '', [
        'expires' => time() - 3600,
        'path' => '/',
        'secure' => is_https_request(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function resolve_role_permissions(string $roleCode): array
{
    $st = db()->prepare('SELECT permissions FROM roles WHERE code = ? LIMIT 1');
    $st->execute([$roleCode]);
    $row = $st->fetch();
    if ($row && is_string($row['permissions'])) {
        $decoded = json_decode($row['permissions'], true);
        if (is_array($decoded)) {
            return array_values(array_map('strval', $decoded));
        }
    }
    if ($roleCode === 'ADMIN') {
        return ['resumen.ver', 'caja.operar', 'clientes.ver', 'clientes.editar', 'compras.anular', 'premios.entregar', 'premios.configurar', 'sitio.gestionar', 'contabilidad.ver', 'contabilidad.registrar', 'auditoria.ver', 'roles.gestionar', 'usuarios.gestionar', 'reconciliar.ejecutar'];
    }
    return [];
}

function current_user(): ?array
{
    $rawToken = $_COOKIE[SESSION_COOKIE_NAME] ?? '';
    if (!is_string($rawToken) || strlen($rawToken) < 32) {
        return null;
    }

    $tokenHash = hash('sha256', $rawToken);
    try {
        $st = db()->prepare(
            'SELECT u.id, u.email, u.full_name, u.phone, u.tax_id, u.avatar_url, u.role, u.branch_id, u.is_active,
                    u.has_password, u.email_verified_at, u.notify_points, u.notify_promos, s.id AS session_id
             FROM user_sessions s
             INNER JOIN users u ON u.id = s.user_id
             WHERE s.token_hash = ?
               AND s.revoked_at IS NULL
               AND s.expires_at > UTC_TIMESTAMP(3)
             LIMIT 1'
        );
        $st->execute([$tokenHash]);
        $row = $st->fetch();
    } catch (Throwable) {
        try {
            $st = db()->prepare(
                'SELECT u.id, u.email, u.full_name, u.phone, u.tax_id, NULL AS avatar_url, u.role, u.branch_id, u.is_active,
                        u.has_password, u.email_verified_at, u.notify_points, u.notify_promos, s.id AS session_id
                 FROM user_sessions s
                 INNER JOIN users u ON u.id = s.user_id
                 WHERE s.token_hash = ?
                   AND s.revoked_at IS NULL
                   AND s.expires_at > UTC_TIMESTAMP(3)
                 LIMIT 1'
            );
            $st->execute([$tokenHash]);
            $row = $st->fetch();
        } catch (Throwable) {
            $st = db()->prepare(
                'SELECT u.id, u.email, u.full_name, u.phone, u.tax_id, NULL AS avatar_url, u.role, u.branch_id, u.is_active,
                        1 AS has_password, UTC_TIMESTAMP(3) AS email_verified_at, u.notify_points, u.notify_promos, s.id AS session_id
                 FROM user_sessions s
                 INNER JOIN users u ON u.id = s.user_id
                 WHERE s.token_hash = ?
                   AND s.revoked_at IS NULL
                   AND s.expires_at > UTC_TIMESTAMP(3)
                 LIMIT 1'
            );
            $st->execute([$tokenHash]);
            $row = $st->fetch();
        }
    }

    if (!$row || !(int)$row['is_active']) {
        return null;
    }

    $role = (string)$row['role'];
    return [
        'id' => (int)$row['id'],
        'email' => (string)$row['email'],
        'fullName' => (string)$row['full_name'],
        'phone' => $row['phone'] !== null ? (string)$row['phone'] : '',
        'taxId' => $row['tax_id'] !== null ? (string)$row['tax_id'] : '',
        'avatarUrl' => isset($row['avatar_url']) && $row['avatar_url'] !== null ? (string)$row['avatar_url'] : '',
        'role' => $role,
        'branchId' => $row['branch_id'] !== null ? (int)$row['branch_id'] : null,
        'permissions' => resolve_role_permissions($role),
        'hasPassword' => isset($row['has_password']) ? (bool)$row['has_password'] : true,
        'emailVerified' => !empty($row['email_verified_at']),
        'notifyPoints' => (bool)$row['notify_points'],
        'notifyPromos' => (bool)$row['notify_promos'],
        'sessionId' => (int)$row['session_id'],
    ];
}

function require_permission(string $permission): array
{
    $user = current_user();
    if ($user === null) {
        json_error(401, 'No autenticado. Inicia sesión primero.');
    }
    if ($user['role'] === 'ADMIN' || in_array($permission, $user['permissions'], true)) {
        return $user;
    }
    write_audit_log(
        $user['id'],
        'RBAC_FORBIDDEN',
        'PERMISSION',
        $permission,
        ['role' => $user['role'], 'uri' => (string)($_SERVER['REQUEST_URI'] ?? '')],
        'SECURITY',
        "Intento sin permiso: {$permission}"
    );
    json_error(403, 'No tienes permisos para realizar esta acción.');
}

function require_role(array $allowedRoles): array
{
    $user = current_user();
    if ($user === null) {
        json_error(401, 'No autenticado. Inicia sesión primero.');
    }
    if (!in_array($user['role'], $allowedRoles, true)) {
        write_audit_log(
            $user['id'],
            'RBAC_FORBIDDEN',
            'API_ENDPOINT',
            (string)($_SERVER['REQUEST_URI'] ?? ''),
            ['required' => $allowedRoles, 'actual' => $user['role']],
            'SECURITY',
            "Acceso denegado a rol {$user['role']}"
        );
        json_error(403, 'No tienes permisos para realizar esta acción.');
    }
    return $user;
}

function normalize_customer_code(string $raw): string
{
    $clean = trim($raw);
    if (stripos($clean, 'cliente=') !== false) {
        $query = parse_url($clean, PHP_URL_QUERY);
        if (is_string($query)) {
            parse_str($query, $qs);
            if (!empty($qs['cliente'])) {
                $clean = (string)$qs['cliente'];
            }
        }
    }
    $clean = strtoupper(trim($clean));
    if (str_starts_with($clean, 'DILOCH-')) {
        $clean = substr($clean, 7);
    }
    return $clean;
}
