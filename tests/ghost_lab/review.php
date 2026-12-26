<?php
declare(strict_types=1);

use GhostLab\BlindReview;

if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__.'/../../tools/ghost_lab/BlindReview.php';

function verifyReview(bool $ok): void {
    if (!$ok) throw new RuntimeException('check failed at '.debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS,1)[0]['line']);
}
function example(int $n, string $split='eval'): array {
    return [
        'case'=>hash('sha256','example'.$n), 'dialogue'=>hash('sha256','dialogue'.$n),
        'group'=>hash('sha256','group'.$n), 'prefix'=>hash('sha256','context'.$n),
        'split'=>$split,'admitted'=>true,'seen_in_training'=>false,'hard'=>$n<=100
    ];
}
$rows=array_map('example', range(1,452));
$rows[]=example(453,'train');
$rows[]=array_replace(example(454,'train'),['group'=>$rows[0]['group']]);
$rows[]=array_replace(example(455),['seen_in_training'=>true]);
$rows[]=array_replace(example(456),['seen_in_training'=>null]);
$rows[]=array_replace(example(457,'train'),['admitted'=>false]);
$rows[]=array_replace(example(458,'reserved'),['hard'=>true]);
$rows[]=array_replace(example(459),['group'=>$rows[9]['group'],'hard'=>true]);
$result=BlindReview::plan($rows);
verifyReview($result===BlindReview::plan(array_reverse($rows)));
$changed=$rows;
$changed[1]['prefix']=hash('sha256','corrected');
verifyReview($result['selection_revision']!==BlindReview::plan($changed)['selection_revision']);
verifyReview($result['shortfalls']===['quick'=>0,'main'=>0,'hard'=>1]);
verifyReview($result['excluded_groups']===5 && $result['sets']['train']===[example(453)['case']]);
$all=array_merge(...array_values($result['sets']));
verifyReview(count($all)===450 && count(array_unique($all))===450 && !in_array($rows[0]['case'],$all,true));
$full=BlindReview::plan(array_map('example',range(1,650)),500);
verifyReview(array_map('count',$full['sets'])===['quick'=>50,'main'=>500,'hard'=>100,'train'=>0]);
foreach (['case','prefix','dialogue'] as $field) {
    try {
        BlindReview::plan([example(1),array_replace(example(2,'train'),[$field=>example(1)[$field]])]);
        verifyReview(false);
    } catch (InvalidArgumentException $expected) {}
}
require_once __DIR__.'/../../services/ManagerGhostAuditService.php';
$message=['id'=>111,'sender_type'=>'customer','event_type'=>'message','text'=>'Летим вдвоём в июле.'];
$raw=['conversation_id'=>123,'as_of_message_id'=>111,'messages'=>[$message],'verified_company_facts'=>[],
    'history_incomplete'=>false,'media_unread'=>false,'selections_link_unread'=>false];
$makeCase=static function (array $context, array $images=[]) {
    $job=ManagerPreparedReplyService::AUTOMATIC_JOB_PREFIX.str_repeat('e',52);
    $packet=['ok'=>true,'job_id'=>$job,'revision'=>str_repeat('a',64),'preparation_scope'=>'assigned_manager',
        'latest_message_id'=>$context['as_of_message_id'],'context'=>$context,
        'company_knowledge'=>['facts'=>[],'revision'=>str_repeat('b',64)],
        'instructions'=>'Только проверка','instruction_revision'=>str_repeat('c',64)];
    $e=ManagerPreparedInputEvidence::capture($packet,$images);
    verifyReview($e!==null);
    $input=['available'=>true,'provenance'=>'server_issued_context','input_receipt'=>str_repeat('f',64),
        'input_sha256'=>$e->hash(),'prepared_packet'=>$packet,'input_evidence'=>json_decode($e->input()->json(),true)];
    $ctx=ManagerGhostAuditService::context($context);
    $row=['context'=>$ctx,'sol_draft'=>'Из какого города вылетаете?',
        'manager_reply'=>'Сколько человек летит?','disposition'=>'accepted_edited',
        'job_id'=>$job,'input_sha256'=>$e->hash(),'receipt_id'=>$input['input_receipt'],
        'ghost_id'=>str_repeat('d',64),'review_revision'=>hash('sha256','view-'.$e->hash())];
    $review=['ghost_id'=>$row['ghost_id'],'revision'=>$row['review_revision'],'draft'=>$row['sol_draft'],
        'incomplete'=>false,'messages'=>$ctx['messages'],'post'=>null];
    return [$row,compact('input','review')];
};
[$sample,$source]=$makeCase($raw);
$context=$sample['context'];
$never=static fn()=>throw new RuntimeException('unsafe judge call');
$rejectCase=static function(array $row, ?array $proof=null) use($never) {
    verifyReview(BlindReview::compare($row,$never,$proof)===['decision'=>'insufficient']);
};
// Distinct receipts collapse to one projection. The original source must block a vote even
// if an incomplete review was incorrectly labelled as complete.
foreach ([['selections_link_unread'=>true],['origin_posts'=>['current'=>['unavailable'=>true]]],
    ['messages'=>[['media_unread'=>true]+$message]],['selection_snapshots'=>[['id'=>1]]],
    ['selection_coverage'=>['payload_omitted'=>true]],['reference_coverage'=>['payload_omitted'=>true]],
    ['as_of_message_id'=>112,'messages'=>[$message,['id'=>112,'sender_type'=>'customer',
        'event_type'=>'callback','text'=>'Нажата кнопка: result']]]] as $patch) {
    [$row,$proof]=$makeCase($patch+$raw);
    verifyReview($row['context']===$context);
    $rejectCase($row,$proof);
}
[$img,$proof]=$makeCase($raw,[['type'=>'input_image','image_url'=>'data:image/png;base64,QUJD','detail'=>'high']]);
$rejectCase($img,$proof);
$proof['input']['input_evidence']=$source['input']['input_evidence'];
$rejectCase($img,$proof);
$rejectCase($sample);
$legacy=array_intersect_key($sample,array_flip(['context','sol_draft','manager_reply','disposition']));
$rejectCase($legacy,$source);
foreach (['input_sha256','review_revision','job_id','receipt_id','ghost_id'] as $f)
    $rejectCase([$f=>str_repeat('0',64)]+$sample,$source);
foreach ([['input','available',false],['input','provenance','unknown'],['review','incomplete',true],
          ['review','draft','Другой ответ'],['review','messages',[]]] as [$section,$field,$value]){
    $bad=$source;
    $bad[$section][$field]=$value;
    $rejectCase($sample,$bad);
}
$bad=$source;
$bad['input']['prepared_packet']['context']['conversation_id']++;
$rejectCase($sample,$bad);
[$postRow,$posted]=$makeCase(['origin_posts'=>['current'=>['title'=>'Отдых','text'=>'Туры в июле']]]+$raw);
$rejectCase($postRow,$posted);
$posted['review']['post']="Отдых\nТуры в июле";
verifyReview(BlindReview::compare($postRow,fn()=>['decision'=>'tie'],$posted)['decision']==='tie');
$calls=[];
$judge=static function($in) use (&$calls,$sample) {
    verifyReview(array_keys($in)===['context','A','B'] && $in['context']===['messages'=>$sample['context']['messages'],'origin_post'=>null]);
    $calls[]=$in['A'];
    return ['decision'=>$in['A']===$sample['sol_draft']?'A':'B','facts_ok'=>true,'trip_ok'=>true];
};
verifyReview(BlindReview::compare($sample,$judge,$source)===['decision'=>'sol']);
verifyReview(count($calls)===2 && $calls[0]!==$calls[1]);
verifyReview(BlindReview::compare($sample,fn()=>['decision'=>'A','facts_ok'=>true,'trip_ok'=>true],$source)['decision']==='order_conflict');
verifyReview(BlindReview::compare($sample,fn()=>['decision'=>'A','facts_ok'=>false,'trip_ok'=>true],$source)['decision']==='insufficient');
foreach (['tie','both_bad','insufficient'] as $v) verifyReview(BlindReview::compare($sample,fn()=>['decision'=>$v],$source)['decision']===$v);
foreach ([['context'=>['history_incomplete'=>true]+$context],['context'=>['media_unread'=>true]+$context],
          ['manager_reply'=>'Напишите @sample_handle'],['sol_draft'=>'[фрагмент скрыт]'],['sol_draft'=>'https://example.invalid']] as $patch)
    $rejectCase($patch+$sample,$source);
verifyReview(BlindReview::compare(['manager_reply'=>$sample['sol_draft']]+$sample,$never,$source)['decision']==='identical');
echo "group isolation and blind review OK\n";
