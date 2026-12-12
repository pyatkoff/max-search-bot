<?php
declare(strict_types=1);

header('Cache-Control: no-store');
header('Vary: Cookie');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');
if (($_SERVER['SCRIPT_NAME'] ?? '') !== '/manager/manager3-preview.php') {
    http_response_code(404);
    return;
}
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)) {
    http_response_code(405);
    header('Allow: GET, HEAD');
    return;
}
// Refuse anonymous visits before PHP can mint a session cookie.
$cookie = $_COOKIE['anytour_manager_panel'] ?? null;
if (!is_string($cookie) || $cookie === '') {
    header('Location: /manager/', true, 302);
    return;
}

require_once dirname(__DIR__).'/config.php';
require_once __DIR__.'/lib/ManagerHttp.php';
require_once dirname(__DIR__).'/services/Manager3PreviewAccess.php';
ManagerHttp::start();
Manager3PreviewAccess::serve(dirname(__DIR__));
