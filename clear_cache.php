<?php

declare(strict_types=1);

session_start();
require_once __DIR__ . '/app/auth.php';

$user = current_user();
if (!$user || ($user['role_code'] ?? '') !== 'admin') {
    http_response_code(403);
    exit('غير مصرح.');
}

if (function_exists('opcache_reset')) {
    @opcache_reset();
}
echo "Cache cleared!";
