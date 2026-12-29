<?php
declare(strict_types=1);
ini_set('display_errors', '0');
ini_set('log_errors', '0');
ini_set('zend.exception_ignore_args', '1');
umask(0077);
header('Cache-Control: no-store, private, max-age=0');
header('Referrer-Policy: same-origin');
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow, noarchive');
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
const HOST = 'd.anytoour.ru';
const PAGE = '/direct-connect.php';
const STORAGE = '/var/www/anytoour/data/.anytour-direct-profiles';
const CONN = STORAGE . '/connect';
function reply(array $data, int $status=200): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_THROW_ON_ERROR);
    exit;
}
function fail(string $error, int $status=400): never {
    reply(['status'=>'error','error'=>$error], $status);
}
set_exception_handler(static function(Throwable $e): void { fail('temporary', 503); });
if (($_SERVER['HTTP_HOST'] ?? '') !== HOST || ($_SERVER['HTTPS'] ?? '') !== 'on'
    || ($_SERVER['REQUEST_URI'] ?? '') !== PAGE) fail('bad_request', 404);
if (realpath(CONN) !== CONN || !is_readable(CONN . '/handle.php')) fail('temporary', 503);
require CONN . '/handle.php';
