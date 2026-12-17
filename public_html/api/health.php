<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/_google_wallet.php';

try {
    db()->query('SELECT 1');
    $cfg = load_config();
    $hasIssuer = trim((string)($cfg['google_wallet_issuer_id'] ?? '')) !== '';
    $hasKey = gw_find_key_file($cfg) !== null;
    json_response(200, [
        'status' => 'ok',
        'database' => 'connected',
        'googleWallet' => [
            'configured' => gw_is_configured(),
            'hasIssuerId' => $hasIssuer,
            'hasKeyFile' => $hasKey,
            'openssl' => function_exists('openssl_sign'),
        ],
        'timestamp' => gmdate('c'),
    ]);
} catch (Throwable) {
    json_response(503, [
        'status' => 'degraded',
        'database' => 'unreachable',
        'timestamp' => gmdate('c'),
    ]);
}
