<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/config.php';
require_once __DIR__.'/lib/ManagerHttp.php';
require_once dirname(__DIR__).'/services/Manager3ReadApp.php';
require_once dirname(__DIR__).'/services/Manager3ReadHttp.php';

Manager3ReadHttp::serve(new Manager3ReadHost(ManagerHttp::startJson(...)));
