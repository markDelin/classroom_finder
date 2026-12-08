<?php
declare(strict_types=1);

// Cron Expire: background job releasing expired room sessions via CLI or web invocation.
require_once __DIR__ . '/../config/helpers.php';

// ponytail: state-changing job — CLI only, or ?key= matching env CRON_KEY.
if (PHP_SAPI !== 'cli') {
    $cronKey = getenv('CRON_KEY');
    if (!is_string($cronKey) || $cronKey === '' || !hash_equals($cronKey, (string)($_GET['key'] ?? ''))) {
        http_response_code(403);
        exit('Forbidden');
    }
}

try {
    // Release active sessions whose end_time has passed
    expire_stale();
    $now = date('Y-m-d H:i:s');
    $msg = "[{$now}] Classroom Finder expire_stale sweep completed successfully.\n";
    if (PHP_SAPI === 'cli') {
        echo $msg;
    } else {
        header('Content-Type: text/plain; charset=utf-8');
        echo $msg;
    }
} catch (Throwable $e) {
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, "[ERROR] " . $e->getMessage() . "\n");
        exit(1);
    }
    http_response_code(500);
    echo "[ERROR] " . $e->getMessage() . "\n";
    exit;
}
