<?php
declare(strict_types=1);

// API: Settings autosave endpoint (admin, CSRF, JSON). Accepts subset of fields.
define('CF_WANTS_JSON', true);
require_once __DIR__ . '/../config/helpers.php';
require_once __DIR__ . '/../auth/auth_check.php';
require_once __DIR__ . '/../services/setting_service.php';

$admin = current_user();
if (!$admin || $admin['role'] !== 'admin') {
    json_response(['ok' => false, 'error' => 'Admin access required.', 'code' => 'auth'], 401);
}
if (!check_csrf()) {
    json_response(['ok' => false, 'error' => 'Invalid CSRF token.', 'code' => 'csrf'], 403);
}

$res = settings_save(request_input());
if (!$res['ok']) {
    json_response(['ok' => false, 'errors' => $res['errors']], 422);
}

log_action('SETTINGS_UPDATE', (int)$admin['id'], null, 'Autosaved: ' . implode(',', $res['saved']));
json_response(['ok' => true, 'saved' => $res['saved']]);
