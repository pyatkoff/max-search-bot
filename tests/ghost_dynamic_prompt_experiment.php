<?php
/** Offline prompt-size experiment. No production call site, provider, or persisted conversation. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__.'/support/manager-request-profile-fixture.php';
require_once dirname(__DIR__).'/services/ManagerAiDraftService.php';

function ghostExperimentCheck(bool $ok,string $label): void
{
    if (!$ok) throw new RuntimeException('ghost_prompt_experiment: '.$label);
}

/** Keep all trip memory, factual provenance, refusal rules and the complete transcript.
 *  Move optional field manuals after the stable prefix. Use only structural server flags. */
function ghostExperiment(array $context): array
{
    $original=ManagerDraftClient::automaticBody(ManagerAiDraftService::instructions($context),$context,[],true);
    $base=$original['input'][0]['content'][0]['text'];
    $manuals=[];
    $core=[];
    foreach(explode("\n\n",$base) as $block){
        foreach(['origin_posts','travel_reference','selection_snapshots'] as $name){
            if(str_starts_with($block,$name.' — ')){
                ghostExperimentCheck(!isset($manuals[$name]),'duplicate manual');
                $manuals[$name]=$block;
                continue 2;
            }
        }
        if(str_starts_with($block,'Return only the nine schema fields.')){
            ghostExperimentCheck(!isset($fastFormat),'duplicate format');
            $fastFormat=true;
            $block='Return next_action and draft only. clarify=material clarification; answer_question=answer the current question; check_offer=manager checks offer/conditions; prepare_selection=options without invented cards; no_contact=no outgoing text. For no_contact or insufficient evidence to reply safely return draft=null. Keep reasoning, checks and promises internal. Never create tasks, imply completion, or include Markdown or technical IDs.';
        }
        $core[]=$block;
    }
    ghostExperimentCheck(count($manuals)===3&&isset($fastFormat),'base format changed');
    $core[]='Без поста не толкуй код входа, не подставляй старый пост. Без справок не делай выводов о рейсах, подборке, цене или наличии.';
    $posts=$context['origin_posts']??null;
    $routes=$context['travel_reference']??null;
    if(is_array($posts)&&in_array($posts['status']??null,['none','unavailable'],true)
        &&array_key_exists('current',$posts)&&$posts['current']===null&&($posts['history']??null)===[]
        &&($posts['history_truncated']??false)===false)unset($manuals['origin_posts']);
    if(is_array($routes)&&($routes['status']??null)==='unavailable'&&($routes['departures']??null)===[]
        &&($routes['coverage_complete']??null)===false)unset($manuals['travel_reference']);
    if(!array_key_exists('selection_snapshots',$context)&&!array_key_exists('selection_coverage',$context)
        &&($context['selections_link_unread']??null)===false)unset($manuals['selection_snapshots']);
    $candidate=$original;
    $candidate['input'][0]['content'][0]['text']=implode("\n\n",$core);
    if($manuals)$candidate['input'][1]['content'][0]['text']=implode("\n\n",$manuals)."\n\n".$original['input'][1]['content'][0]['text'];
    return [$original,$candidate,array_keys($manuals)];
}

function ghostExperimentSnapshot(): array
{
    $snap=ManagerAiDraftContextService::snapshot(1,1);
    $input=ManagerAiDraftService::prepareInput($snap['context'],$snap['company_knowledge'],null,$snap['reference_context']);
    ghostExperimentCheck(isset($input['context'])&&$input['preflight']===null,'fixture bypassed provider');
    $context=$input['context'];
    return method_exists(ManagerAiDraftService::class,'fastContext')?ManagerAiDraftService::fastContext($context):$context;
}

$db=requestProfileFixture();
$view=static fn()=>ManagerRequestProfileService::read(1,1);
$save=static function(array $command):void{
    ghostExperimentCheck(ManagerRequestProfileService::save(1,1,$command)['ok'],'profile save');
};
$cases=['plain'=>ghostExperimentSnapshot()];
$save(requestProfileCommand($view()));
$cases['fresh']=ghostExperimentSnapshot();
requestProfileMessage($db,12,'customer','На те же даты только на 3-х, 2 взрослых и один ребёнок 12 лет');
$cases['correction']=ghostExperimentSnapshot();
$after=$view();
$command=requestProfileCommand($after);
$command['fields']['party']=['value'=>$after['party_suggestion']['value'],'kind'=>'customer_statement',
    'importance'=>'hard','note'=>'','source_id'=>12,'quote'=>$after['party_suggestion']['quote']];
$save($command);
$cases['confirmed']=ghostExperimentSnapshot();
$db->exec("UPDATE messages SET text='Другие даты: 20 декабря' WHERE id=10");
$cases['edited_source']=ghostExperimentSnapshot();
$save(requestProfileCommand($view(),['new_trip'=>true,'boundary_message_id'=>12,'fields'=>['party'=>$command['fields']['party']]]));
$cases['new_trip']=ghostExperimentSnapshot();
ghostExperimentCheck($cases['correction']['request_profile']['status']==='needs_review'
    &&$cases['correction']['request_profile']['fields']['party']['value']['children']===0
    &&str_contains($cases['correction']['messages'][2]['text'],'12 лет'),'preserve pending correction and stale status');
ghostExperimentCheck($cases['confirmed']['request_profile']['fields']['party']['value']['child_ages']===[12]
    &&$cases['confirmed']['request_profile']['fields']['dates']===$cases['fresh']['request_profile']['fields']['dates'],
    'only party changes');
ghostExperimentCheck($cases['edited_source']['request_profile']['status']==='source_changed'
    &&in_array('dates',$cases['edited_source']['request_profile']['changed_sources'],true),'source correction');
ghostExperimentCheck($cases['new_trip']['request_profile']['trip_id']!==$cases['confirmed']['request_profile']['trip_id']
    &&!isset($cases['new_trip']['request_profile']['fields']['dates']),'no carryover across trips');
$cases['materials']=array_replace($cases['plain'],[
    'origin_posts'=>['status'=>'available','current'=>['text'=>'Номер с видом на море']],
    'travel_reference'=>['status'=>'available','departures'=>[['city'=>'Самара']]],
    'selection_snapshots'=>[['price_basis'=>null]],'history_incomplete'=>true,
]);
$cases['unread']=array_replace($cases['plain'],['selections_link_unread'=>true,'selection_coverage'=>['payload_omitted'=>true]]);
$prefix=null;
foreach($cases as $name=>$context){
    [$a,$b,$manuals]=ghostExperiment($context);
    $prefix??=$b['input'][0];
    ghostExperimentCheck($prefix===$b['input'][0]&&str_starts_with($prefix['content'][0]['text'],TourConsultationPolicy::instructions()),'stable guard prefix');
    ghostExperimentCheck($a['input'][2]===$b['input'][2]&&$a['text']===$b['text']
        &&$a['max_output_tokens']===$b['max_output_tokens'],'input or schema changed');
    ghostExperimentCheck(str_ends_with($b['input'][1]['content'][0]['text'],$a['input'][1]['content'][0]['text']),'conditional policy lost');
    if($name==='materials')ghostExperimentCheck(count($manuals)===3,'material instructions absent');
    if($name==='unread')ghostExperimentCheck(in_array('selection_snapshots',$manuals,true),'unread selection');
    $bytes=static fn(array $body):int=>strlen(json_encode($body,ManagerRequestProfile::FLAGS));
    ghostExperimentCheck($bytes($b)<$bytes($a),'no reduction on sparse case');
    printf("%s %d -> %d bytes; manuals=%d\n",$name,$bytes($a),$bytes($b),count($manuals));
}
