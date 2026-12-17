<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/config.php';
require_once __DIR__.'/lib/ManagerHttp.php';
require_once dirname(__DIR__).'/services/Manager3ReadApp.php';
require_once dirname(__DIR__).'/services/Manager3ReadServer.php';

try {
    header('X-Manager3-Server: '.Manager3ReadServer::load());
} catch (Throwable $error) {
    header_remove('Set-Cookie');
    header('Cache-Control: no-store');
    ManagerHttp::respond(['ok'=>false,'error'=>'unavailable'], 503);
}
Manager3ReadHttp::serve(new Manager3ReadHost(ManagerHttp::startJson(...)));
