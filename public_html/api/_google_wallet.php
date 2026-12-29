<?php
declare(strict_types=1);

if (basename((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === '_google_wallet.php') {
    http_response_code(403);
    exit('Acceso denegado.');
}

/**
 * Integración pura en PHP 8 (sin Composer ni Node.js) para Google Wallet Loyalty Pass.
 * Usa OpenSSL nativo (RS256) y cURL para crear/actualizar tarjetas de fidelización
 * y generar enlaces firmados "Añadir a Google Wallet".
 */

function gw_base64url_encode(string $data): string
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function gw_find_key_file(array $cfg): ?string
{
    $candidates = [];
    $configured = trim((string)($cfg['google_wallet_key_file'] ?? ''));
    if ($configured !== '') {
        $candidates[] = $configured;
    }
    $candidates[] = __DIR__ . '/google-wallet-key.json';
    $globbed = glob(__DIR__ . '/*.json');
    if (is_array($globbed)) {
        foreach ($globbed as $f) {
            $candidates[] = $f;
        }
    }

    foreach (array_unique($candidates) as $path) {
        if (!is_file($path) || !is_readable($path)) {
            continue;
        }
        $raw = @file_get_contents($path);
        if (!is_string($raw) || $raw === '') {
            continue;
        }
        $json = json_decode($raw, true);
        if (is_array($json) && !empty($json['client_email']) && !empty($json['private_key'])) {
            return $path;
        }
    }
    return null;
}

function gw_credentials(): ?array
{
    static $cached = false;
    if ($cached !== false) {
        return $cached;
    }

    $cfg = load_config();
    $issuerId = preg_replace('/\D+/', '', trim((string)($cfg['google_wallet_issuer_id'] ?? ''))) ?? '';
    $classSuffix = preg_replace('/[^A-Za-z0-9._-]/', '_', trim((string)($cfg['google_wallet_class_suffix'] ?? 'avicola_diloch_fidelizacion_v1'))) ?? 'avicola_diloch_fidelizacion_v1';

    $keyFile = gw_find_key_file($cfg);
    if ($issuerId === '' || $keyFile === null) {
        $cached = null;
        return null;
    }

    $raw = @file_get_contents($keyFile);
    $json = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($json) || empty($json['client_email']) || empty($json['private_key'])) {
        $cached = null;
        return null;
    }

    $appUrl = rtrim(trim((string)($cfg['app_url'] ?? '')), '/');
    if ($appUrl === '' || stripos($appUrl, 'tudominio.com') !== false) {
        $scheme = is_https_request() ? 'https' : 'http';
        $host = (string)($_SERVER['HTTP_HOST'] ?? 'avicoladilochec.com');
        $appUrl = $scheme . '://' . $host;
    }

    $cached = [
        'issuerId' => $issuerId,
        'classSuffix' => $classSuffix !== '' ? $classSuffix : 'avicola_diloch_fidelizacion_v1',
        'clientEmail' => (string)$json['client_email'],
        'privateKey' => (string)$json['private_key'],
        'appUrl' => $appUrl,
        'pointsPerCard' => max(1, (int)($cfg['points_per_card'] ?? 10)),
        'minPurchaseDollars' => ((int)($cfg['min_purchase_for_point_cents'] ?? 1000)) / 100,
    ];
    return $cached;
}

function gw_is_configured(): bool
{
    return gw_credentials() !== null && function_exists('openssl_sign');
}

function gw_sign_jwt(array $claims, string $privateKeyPem): string
{
    $header = ['alg' => 'RS256', 'typ' => 'JWT'];
    $segments = [
        gw_base64url_encode((string)json_encode($header, JSON_UNESCAPED_SLASHES)),
        gw_base64url_encode((string)json_encode($claims, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
    ];
    $signingInput = implode('.', $segments);

    $signature = '';
    $ok = openssl_sign($signingInput, $signature, $privateKeyPem, OPENSSL_ALGO_SHA256);
    if (!$ok) {
        throw new RuntimeException('No se pudo firmar el token JWT de Google Wallet.');
    }

    $segments[] = gw_base64url_encode($signature);
    return implode('.', $segments);
}

function gw_http_request(string $method, string $url, array $headers = [], ?string $body = null): array
{
    if (!function_exists('curl_init')) {
        return ['status' => 0, 'body' => ''];
    }
    $ch = curl_init($url);
    if ($ch === false) {
        return ['status' => 0, 'body' => ''];
    }
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_HTTPHEADER => $headers,
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    $resp = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    return [
        'status' => $status,
        'body' => is_string($resp) ? $resp : '',
    ];
}

function gw_get_access_token(array $creds): ?string
{
    static $tokenCache = null;
    if (is_array($tokenCache) && ($tokenCache['expires'] ?? 0) > time() + 60) {
        return (string)$tokenCache['token'];
    }

    $now = time();
    $assertion = gw_sign_jwt([
        'iss' => $creds['clientEmail'],
        'scope' => 'https://www.googleapis.com/auth/wallet_object.issuer',
        'aud' => 'https://oauth2.googleapis.com/token',
        'iat' => $now,
        'exp' => $now + 3600,
    ], $creds['privateKey']);

    $form = http_build_query([
        'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
        'assertion' => $assertion,
    ]);

    $res = gw_http_request('POST', 'https://oauth2.googleapis.com/token', [
        'Content-Type: application/x-www-form-urlencoded',
    ], $form);

    if ($res['status'] !== 200) {
        return null;
    }
    $data = json_decode($res['body'], true);
    if (!is_array($data) || empty($data['access_token'])) {
        return null;
    }

    $tokenCache = [
        'token' => (string)$data['access_token'],
        'expires' => $now + max(300, (int)($data['expires_in'] ?? 3600)),
    ];
    return (string)$data['access_token'];
}

function gw_class_id(array $creds): string
{
    return $creds['issuerId'] . '.' . $creds['classSuffix'];
}

function gw_object_id(array $creds, string $accountCode): string
{
    $clean = preg_replace('/[^A-Za-z0-9._-]/', '_', strtoupper(trim($accountCode))) ?? 'CARD';
    return $creds['issuerId'] . '.diloch_' . $clean;
}

function gw_hero_image_url(array $creds, int $points): string
{
    $clamped = max(0, min(10, $points));
    return $creds['appUrl'] . '/images/wallet-stamps/stamps-' . $clamped . '.png?v=3';
}

function gw_build_loyalty_class(array $creds, bool $includeTemplateOverride = true): array
{
    $logoUrl = $creds['appUrl'] . '/images/logo-diloch.jpg';
    $waHref = 'https://wa.me/593963914531?text=' . rawurlencode('Holaa, quiero comprar en la sucursal...');
    $cls = [
        'id' => gw_class_id($creds),
        'issuerName' => 'Avícola Diloch',
        'localizedIssuerName' => [
            'defaultValue' => ['language' => 'es', 'value' => 'Avícola Diloch'],
        ],
        'programName' => 'Tarjeta Diloch',
        'localizedProgramName' => [
            'defaultValue' => ['language' => 'es', 'value' => 'Tarjeta Diloch'],
        ],
        'programLogo' => [
            'sourceUri' => ['uri' => $logoUrl],
            'contentDescription' => [
                'defaultValue' => ['language' => 'es', 'value' => 'Logo de Avícola Diloch'],
            ],
        ],
        'heroImage' => [
            'sourceUri' => ['uri' => gw_hero_image_url($creds, 0)],
            'contentDescription' => [
                'defaultValue' => ['language' => 'es', 'value' => 'Tarjeta de sellos Avícola Diloch'],
            ],
        ],
        'hexBackgroundColor' => '#C8102E',
        'accountNameLabel' => 'Cliente',
        'accountIdLabel' => 'Código',
        'countryCode' => 'EC',
        'reviewStatus' => 'UNDER_REVIEW',
        'valueAddedModuleData' => [
            [
                'header' => [
                    'defaultValue' => ['language' => 'es', 'value' => 'Ver promociones vigentes'],
                ],
                'body' => [
                    'defaultValue' => ['language' => 'es', 'value' => 'Ofertas y combos de Avícola Diloch'],
                ],
                'image' => [
                    'sourceUri' => ['uri' => $logoUrl],
                    'contentDescription' => [
                        'defaultValue' => ['language' => 'es', 'value' => 'Promociones Avícola Diloch'],
                    ],
                ],
                'uri' => $creds['appUrl'] . '/#promociones',
                'sortIndex' => 0,
            ],
            [
                'header' => [
                    'defaultValue' => ['language' => 'es', 'value' => 'Pedir por WhatsApp'],
                ],
                'body' => [
                    'defaultValue' => ['language' => 'es', 'value' => 'Haz tu pedido directo en tu sucursal'],
                ],
                'uri' => $waHref,
                'sortIndex' => 1,
            ],
            [
                'header' => [
                    'defaultValue' => ['language' => 'es', 'value' => 'Nuestras sucursales'],
                ],
                'body' => [
                    'defaultValue' => ['language' => 'es', 'value' => 'Horarios y ubicaciones en Guayaquil'],
                ],
                'uri' => $creds['appUrl'] . '/#ubicaciones',
                'sortIndex' => 2,
            ],
        ],
        'linksModuleData' => [
            'uris' => [
                [
                    'uri' => $creds['appUrl'] . '/#promociones',
                    'description' => 'Ver promociones vigentes',
                    'id' => 'promos',
                ],
                [
                    'uri' => $waHref,
                    'description' => 'Pedir por WhatsApp',
                    'id' => 'whatsapp',
                ],
                [
                    'uri' => $creds['appUrl'] . '/#tarjeta',
                    'description' => 'Ver mi tarjeta digital',
                    'id' => 'website',
                ],
                [
                    'uri' => $creds['appUrl'] . '/#ubicaciones',
                    'description' => 'Nuestras sucursales en Guayaquil',
                    'id' => 'locations',
                ],
            ],
        ],
    ];

    if ($includeTemplateOverride) {
        $cls['classTemplateInfo'] = [
            'cardTemplateOverride' => [
                'cardRowTemplateInfos' => [
                    [
                        'twoItems' => [
                            'startItem' => [
                                'firstValue' => [
                                    'fields' => [['fieldPath' => 'object.accountName']],
                                ],
                            ],
                            'endItem' => [
                                'firstValue' => [
                                    'fields' => [['fieldPath' => 'object.accountId']],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }

    return $cls;
}

function gw_build_loyalty_object(array $creds, array $customer): array
{
    $accountCode = (string)$customer['accountCode'];
    $fullCode = 'DILOCH-' . $accountCode;
    $points = max(0, (int)($customer['points'] ?? 0));
    $pointsPerCard = (int)$creds['pointsPerCard'];
    $remaining = max(0, $pointsPerCard - $points);
    $minDollars = number_format((float)$creds['minPurchaseDollars'], 0);
    $pendingTitle = trim((string)($customer['pendingRewardTitle'] ?? ''));

    $qrUrl = $creds['appUrl'] . '/?cliente=' . rawurlencode($fullCode) . '#caja';

    $statusText = $pendingTitle !== ''
        ? 'Premio listo para retirar: ' . $pendingTitle
        : ($points >= $pointsPerCard
            ? '¡Tarjeta completa! Elige tu premio en la web.'
            : "Te faltan {$remaining} sello(s) para completar tu tarjeta.");

    $obj = [
        'id' => gw_object_id($creds, $accountCode),
        'classId' => gw_class_id($creds),
        'state' => 'ACTIVE',
        'accountName' => mb_substr((string)($customer['fullName'] ?? 'Cliente Diloch'), 0, 80),
        'accountId' => $fullCode,
        'heroImage' => [
            'sourceUri' => ['uri' => gw_hero_image_url($creds, $points)],
            'contentDescription' => [
                'defaultValue' => ['language' => 'es', 'value' => "Tarjeta Diloch: {$points} de {$pointsPerCard} sellos"],
            ],
        ],
        'barcode' => [
            'type' => 'QR_CODE',
            'value' => $qrUrl,
            'alternateText' => $fullCode,
        ],
        'loyaltyPoints' => [
            'label' => 'Sellos',
            'balance' => [
                'string' => "{$points} / {$pointsPerCard}",
            ],
        ],
        'secondaryLoyaltyPoints' => [
            'label' => $pendingTitle !== '' ? 'Premio' : 'Faltan',
            'balance' => [
                'string' => $pendingTitle !== ''
                    ? mb_substr($pendingTitle, 0, 20)
                    : ($remaining === 0 ? '¡Completa!' : "{$remaining} sellos"),
            ],
        ],
        'textModulesData' => [
            [
                'id' => 'estado',
                'header' => 'Estado de tu tarjeta',
                'body' => $statusText,
            ],
            [
                'id' => 'reglas',
                'header' => 'Cómo funciona',
                'body' => "Cada compra de \${$minDollars} o más suma 1 sello. Muestra este QR en caja en Matriz, 15 y 4 de Noviembre o Vergeles.",
            ],
        ],
    ];

    return $obj;
}

function gw_build_loyalty_class_patch(array $creds, bool $includeTemplateOverride = true): array
{
    $full = gw_build_loyalty_class($creds, $includeTemplateOverride);
    unset($full['id'], $full['reviewStatus'], $full['countryCode']);
    return $full;
}

function gw_build_loyalty_object_patch(array $creds, array $customer): array
{
    $full = gw_build_loyalty_object($creds, $customer);
    unset($full['id'], $full['classId']);
    return $full;
}

function gw_load_customer_pass_data(PDO $pdo, int $walletId): ?array
{
    $st = $pdo->prepare(
        'SELECT w.id AS walletId, w.account_code AS accountCode, w.current_balance AS points,
                u.full_name AS fullName,
                (SELECT r.reward_title FROM redemptions r WHERE r.wallet_id = w.id AND r.status = "PENDING_PICKUP" ORDER BY r.id DESC LIMIT 1) AS pendingRewardTitle
         FROM wallet_accounts w
         INNER JOIN users u ON u.id = w.user_id
         WHERE w.id = ?
         LIMIT 1'
    );
    $st->execute([$walletId]);
    $row = $st->fetch();
    return $row ?: null;
}

/**
 * Sincroniza la clase y el objeto Loyalty en Google Wallet REST API.
 * Seguro de llamar después de cualquier compra o canje (nunca lanza error fatal al flujo principal).
 */
function gw_sync_wallet_pass(PDO $pdo, int $walletId, bool $createIfMissing = false, ?array &$debug = null): bool
{
    $dbg = ['token' => false, 'classHttp' => 0, 'objectHttp' => 0];
    try {
        $creds = gw_credentials();
        if ($creds === null || !function_exists('openssl_sign')) {
            if ($debug !== null) {
                $debug = $dbg;
            }
            return false;
        }
        $customer = gw_load_customer_pass_data($pdo, $walletId);
        if ($customer === null) {
            if ($debug !== null) {
                $debug = $dbg;
            }
            return false;
        }

        $token = gw_get_access_token($creds);
        if ($token === null) {
            if ($debug !== null) {
                $debug = $dbg;
            }
            return false;
        }
        $dbg['token'] = true;

        $authHeaders = [
            'Authorization: Bearer ' . $token,
            'Content-Type: application/json; charset=utf-8',
        ];
        $base = 'https://walletobjects.googleapis.com/walletobjects/v1';
        $classId = gw_class_id($creds);
        $objectId = gw_object_id($creds, (string)$customer['accountCode']);

        // 1) Asegurar que la LoyaltyClass exista y mantener actualizado su diseño visual
        $clsCheck = gw_http_request('GET', $base . '/loyaltyClass/' . rawurlencode($classId), $authHeaders);
        if ($clsCheck['status'] === 404) {
            $clsPayload = json_encode(gw_build_loyalty_class($creds), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $clsCreate = gw_http_request('POST', $base . '/loyaltyClass', $authHeaders, (string)$clsPayload);
            $dbg['classHttp'] = $clsCreate['status'];
            if ($clsCreate['status'] < 200 || $clsCreate['status'] >= 300) {
                if ($debug !== null) {
                    $debug = $dbg;
                }
                return false;
            }
        } elseif ($clsCheck['status'] === 200) {
            $dbg['classHttp'] = 200;
            if ($createIfMissing) {
                $clsPatchPayload = json_encode(gw_build_loyalty_class_patch($creds, true), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $clsPatch = gw_http_request('PATCH', $base . '/loyaltyClass/' . rawurlencode($classId), $authHeaders, (string)$clsPatchPayload);
                if ($clsPatch['status'] >= 400) {
                    $clsPatchPayload = json_encode(gw_build_loyalty_class_patch($creds, false), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    $clsPatch = gw_http_request('PATCH', $base . '/loyaltyClass/' . rawurlencode($classId), $authHeaders, (string)$clsPatchPayload);
                }
                $dbg['classHttp'] = $clsPatch['status'];
            }
        } else {
            $dbg['classHttp'] = $clsCheck['status'];
            if ($debug !== null) {
                $debug = $dbg;
            }
            return false;
        }

        // 2) Actualizar si ya existe el LoyaltyObject, o crearlo si se solicita
        $objCheck = gw_http_request('GET', $base . '/loyaltyObject/' . rawurlencode($objectId), $authHeaders);
        if ($objCheck['status'] === 200) {
            $objPatchPayload = json_encode(gw_build_loyalty_object_patch($creds, $customer), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $patch = gw_http_request('PATCH', $base . '/loyaltyObject/' . rawurlencode($objectId), $authHeaders, (string)$objPatchPayload);
            $dbg['objectHttp'] = $patch['status'];
            if ($debug !== null) {
                $debug = $dbg;
            }
            return $patch['status'] >= 200 && $patch['status'] < 300;
        }
        if ($objCheck['status'] === 404 && $createIfMissing) {
            $objPayload = json_encode(gw_build_loyalty_object($creds, $customer), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $create = gw_http_request('POST', $base . '/loyaltyObject', $authHeaders, (string)$objPayload);
            $dbg['objectHttp'] = $create['status'];
            if ($debug !== null) {
                $debug = $dbg;
            }
            return $create['status'] >= 200 && $create['status'] < 300;
        }

        $dbg['objectHttp'] = $objCheck['status'];
        if ($debug !== null) {
            $debug = $dbg;
        }
        return false;
    } catch (Throwable) {
        if ($debug !== null) {
            $debug = $dbg;
        }
        return false;
    }
}

/**
 * Genera el enlace firmado "https://pay.google.com/gp/v/save/<JWT>" para el cliente.
 */
function gw_generate_save_url(PDO $pdo, int $walletId, ?array &$debug = null): string
{
    $creds = gw_credentials();
    if ($creds === null || !function_exists('openssl_sign')) {
        throw new RuntimeException('Google Wallet aún no está configurado en el servidor.');
    }

    $customer = gw_load_customer_pass_data($pdo, $walletId);
    if ($customer === null) {
        throw new RuntimeException('Billetera de cliente no encontrada.');
    }

    $syncDbg = [];
    $synced = gw_sync_wallet_pass($pdo, $walletId, true, $syncDbg);
    if ($debug !== null) {
        $debug = $syncDbg;
    }
    $objectId = gw_object_id($creds, (string)$customer['accountCode']);

    $payload = $synced
        ? ['loyaltyObjects' => [['id' => $objectId]]]
        : [
            'loyaltyClasses' => [gw_build_loyalty_class($creds)],
            'loyaltyObjects' => [gw_build_loyalty_object($creds, $customer)],
        ];

    $claims = [
        'iss' => $creds['clientEmail'],
        'aud' => 'google',
        'origins' => [$creds['appUrl']],
        'typ' => 'savetowallet',
        'iat' => time(),
        'payload' => $payload,
    ];

    $jwt = gw_sign_jwt($claims, $creds['privateKey']);
    return 'https://pay.google.com/gp/v/save/' . $jwt;
}

/**
 * Envía una notificación push gratuita al Google Wallet de un cliente específico (addMessage).
 */
function gw_send_object_message(PDO $pdo, int $walletId, string $header, string $body): bool
{
    try {
        $creds = gw_credentials();
        if ($creds === null || !function_exists('openssl_sign')) {
            return false;
        }
        $customer = gw_load_customer_pass_data($pdo, $walletId);
        if ($customer === null) {
            return false;
        }
        $token = gw_get_access_token($creds);
        if ($token === null) {
            return false;
        }

        $objectId = gw_object_id($creds, (string)$customer['accountCode']);
        $url = 'https://walletobjects.googleapis.com/walletobjects/v1/loyaltyObject/' . rawurlencode($objectId) . '/addMessage';
        $payload = json_encode([
            'message' => [
                'id' => 'msg_' . gmdate('YmdHis') . '_' . bin2hex(random_bytes(3)),
                'header' => mb_substr(trim($header), 0, 80),
                'body' => mb_substr(trim($body), 0, 300),
                'messageType' => 'TEXT_AND_NOTIFY',
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $res = gw_http_request('POST', $url, [
            'Authorization: Bearer ' . $token,
            'Content-Type: application/json; charset=utf-8',
        ], (string)$payload);

        return $res['status'] >= 200 && $res['status'] < 300;
    } catch (Throwable) {
        return false;
    }
}

/**
 * Envía una notificación push gratuita a TODOS los clientes que guardaron su Tarjeta Diloch en Google Wallet.
 */
function gw_send_class_message(string $header, string $body): array
{
    try {
        $creds = gw_credentials();
        if ($creds === null || !function_exists('openssl_sign')) {
            return ['ok' => false, 'status' => 0, 'error' => 'Google Wallet no configurado'];
        }
        $token = gw_get_access_token($creds);
        if ($token === null) {
            return ['ok' => false, 'status' => 0, 'error' => 'No se pudo obtener token OAuth de Google'];
        }

        $classId = gw_class_id($creds);
        $url = 'https://walletobjects.googleapis.com/walletobjects/v1/loyaltyClass/' . rawurlencode($classId) . '/addMessage';
        $payload = json_encode([
            'message' => [
                'id' => 'promo_' . gmdate('YmdHis') . '_' . bin2hex(random_bytes(3)),
                'header' => mb_substr(trim($header), 0, 80),
                'body' => mb_substr(trim($body), 0, 300),
                'messageType' => 'TEXT_AND_NOTIFY',
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $res = gw_http_request('POST', $url, [
            'Authorization: Bearer ' . $token,
            'Content-Type: application/json; charset=utf-8',
        ], (string)$payload);

        return [
            'ok' => $res['status'] >= 200 && $res['status'] < 300,
            'status' => $res['status'],
        ];
    } catch (Throwable $e) {
        return ['ok' => false, 'status' => 0, 'error' => $e->getMessage()];
    }
}
