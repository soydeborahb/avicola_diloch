<?php
declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';

try {
    db()->query('SELECT 1');
    json_response(200, [
        'status' => 'ok',
        'database' => 'connected',
        'timestamp' => gmdate('c'),
    ]);
} catch (Throwable) {
    json_response(503, [
        'status' => 'degraded',
        'database' => 'unreachable',
        'timestamp' => gmdate('c'),
    ]);
}
