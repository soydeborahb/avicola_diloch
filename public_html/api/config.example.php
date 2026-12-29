<?php
declare(strict_types=1);

/**
 * Copia este archivo a `config.php` en la misma carpeta (`public_html/api/config.php`)
 * y coloca tus credenciales reales de MySQL (local o Hostinger hPanel).
 * NUNCA subas `config.php` con claves reales a GitHub.
 */
return [
    'app_env' => 'production', // 'development' en local, 'production' en Hostinger
    'app_url' => 'https://avicoladilochec.com',
    'mail_from' => 'no-reply@avicoladilochec.com',

    // Envío real de correos por SMTP (Hostinger: smtp.hostinger.com:465 SSL, o Gmail: smtp.gmail.com:465 SSL)
    'smtp_host' => '',
    'smtp_port' => 465,
    'smtp_encryption' => 'ssl',
    'smtp_user' => '',
    'smtp_pass' => '',

    'db_host' => 'localhost',
    'db_port' => 3306,
    'db_name' => 'u123456789_avicola_wallet',
    'db_user' => 'u123456789_wallet_user',
    'db_pass' => 'CAMBIA_ESTA_CLAVE_SEGURA',

    // Clave secreta para sincronización automática de XML SRI desde la PC de caja
    // (cámbiala por una cadena aleatoria larga antes de usar tools/watch-sri-xml.ps1)
    'sri_webhook_key' => 'CAMBIAR_POR_CLAVE_ALEATORIA_PARA_SINCRONIZADOR_SRI',

    // Reglas de la tarjeta de fidelización
    'min_purchase_for_point_cents' => 1000, // $10.00
    'points_per_card' => 10,
    'session_ttl_hours' => 168, // 7 días

    // Google Wallet API (Tarjeta de fidelización digital - opcional)
    // Coloca aquí tu ID de la entidad emisora (Issuer ID) y sube tu archivo JSON a api/google-wallet-key.json
    'google_wallet_issuer_id' => '',
    'google_wallet_class_suffix' => 'avicola_diloch_fidelizacion_v1',
    'google_wallet_key_file' => __DIR__ . '/google-wallet-key.json',

    // Acceso con Google (Google Identity Services - OAuth Client ID web)
    'google_oauth_client_id' => '',
];
