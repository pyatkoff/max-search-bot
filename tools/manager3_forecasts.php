<?php
declare(strict_types=1);

if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
if ($argc!==2 || !in_array($argv[1],['--capture','--refresh','--report','--coverage'],true)) {
    fwrite(STDERR,"Usage: php tools/manager3_forecasts.php --capture|--refresh|--report|--coverage\n");
    exit(2);
}
try {
    $root=dirname(__DIR__);
    if (!is_file($root.'/config.php')) throw new RuntimeException();
    require_once $root.'/config.php';
    require_once $root.'/services/Manager3ForecastObservations.php';
    require_once $root.'/services/Manager3ForecastCalibration.php';
    require_once $root.'/services/Manager3DialogueObservations.php';
    if (ProjectConfig::projectId()!=='anytour' || !ConversationDb::isConfigured()) throw new RuntimeException();
    $pdo=ConversationDb::connection();
    $now=time();
    $result=[];
    if ($argv[1]==='--coverage') $result['coverage']=Manager3ForecastObservations::coverage($pdo,$now);
    if (in_array($argv[1],['--capture','--refresh'],true)) {
        $result['captured']=Manager3ForecastObservations::capture($pdo,$now);
        $result['dialogues_captured']=Manager3DialogueObservations::capture($pdo,time());
    }
    if (in_array($argv[1],['--report','--refresh'],true)) {
        $result['report']=Manager3ForecastCalibration::report($pdo,$now,$argv[1]==='--refresh');
        $result['dialogues']=Manager3DialogueObservations::report($pdo,time());
    }
    echo json_encode($result,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT)."\n";
} catch (Throwable $error) {
    // No dialogue, database identifiers, customer records or driver messages in cron logs.
    fwrite(STDERR,"Manager3 forecast job unavailable. Check AnyTour configuration, migrations and database access.\n");
    exit(1);
}
