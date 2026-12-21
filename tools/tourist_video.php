<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {http_response_code(404);exit;}
if(count($argv)!==3 || !ctype_digit($argv[1]) || !ctype_digit($argv[2]))exit(2);
try{
    require_once dirname(__DIR__).'/config.php';
    require_once dirname(__DIR__).'/services/TouristVideoWorker.php';
    require_once dirname(__DIR__).'/services/ProjectAccessService.php';
    ProjectAccessService::initializeReadOnly();
    exit(TouristVideoWorker::run((int)$argv[1],(int)$argv[2])?0:1);
}catch(Throwable $ignored){exit(1);}
