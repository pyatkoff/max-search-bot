<?php

declare(strict_types=1);

if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
if(count($argv)!==3||$argv[1]!=='sample'||!ctype_digit($argv[2])||(int)$argv[2]<1||(int)$argv[2]>100){
    fwrite(STDERR,"Usage: php tools/manager_ghost_audit.php sample <1-100>\n");
    exit(2);
}
try {
    require_once dirname(__DIR__).'/config.php';
    require_once dirname(__DIR__).'/services/ManagerGhostAuditService.php';
    ProjectAccessService::initializeReadOnly();
    $pdo=ConversationDb::connection();
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql')$pdo->exec('SET TRANSACTION READ ONLY');
    $pdo->beginTransaction();
    try{$sample=ManagerGhostAuditService::sample($pdo,(int)$argv[2]);}
    finally{$pdo->rollBack();}
    echo json_encode(['sample_count'=>count($sample),'pairs'=>$sample],
        JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)."\n";
} catch(Throwable $ignored){
    fwrite(STDERR,"ghost_audit_sample_unavailable\n");
    exit(1);
}
