<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/config.php';
require_once __DIR__.'/lib/ManagerHttp.php';
require_once dirname(__DIR__).'/services/ManagerGhostReviewService.php';

ManagerHttp::startJson();
if(($_SERVER['REQUEST_METHOD']??'')!=='POST')ManagerHttp::respond(['ok'=>false,'error'=>'method_not_allowed'],405);
try {
    ProjectAccessService::initializeReadOnly();
    $manager=ManagerHttp::requireManager();
    $actor=(int)$manager['id'];
    $input=ManagerHttp::body();
    $action=$input['action']??'';
    if($action==='identity'){
        if(!ManagerGhostReviewService::member($manager))ManagerHttp::respond(['ok'=>false,'error'=>'forbidden'],403);
        ManagerHttp::respond(['ok'=>true,'viewer_id'=>$actor,'owner'=>ManagerHttp::isAdmin($manager),
            'reviewer'=>ManagerGhostReviewTeam::selected(ConversationDb::connection(),$actor),'csrf'=>ManagerHttp::csrf(true)]);
    }
    ManagerHttp::requireCsrf($input);
    if(($input['viewer_id']??null)!==$actor)ManagerHttp::respond(['ok'=>false,'error'=>'forbidden'],403);
    if(in_array($action,['overview','save_team'],true))ManagerHttp::requireAdmin($manager);
    $read=in_array($action,['queue','overview'],true);
    if($read)session_write_close();
    $result=ManagerGhostReviewService::handle($actor,$input);
    if($read)ManagerHttp::revalidateSession($actor,$input['csrf']);
    $status=!empty($result['ok'])?200:match($result['error']??'unavailable'){
        'forbidden'=>403,'not_found'=>404,'case_changed','conflict'=>409,
        'invalid_vote','invalid_request'=>422,default=>503};
    ManagerHttp::respond($result+['viewer_id'=>$actor],$status);
} catch(Throwable $ignored){
    ManagerHttp::respond(['ok'=>false,'error'=>'unavailable'],503);
}
