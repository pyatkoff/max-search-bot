<?php
declare(strict_types=1);
require_once __DIR__.'/../services/ManagerAiDraftService.php';

function fastCheck(bool $ok): void {
    if (!$ok) throw new RuntimeException('ghost_context_regression');
}
function fastWire(array $context): array {
    $instructions=ManagerAiDraftService::instructions($context,true);
    return ManagerDraftClient::automaticBody($instructions,$context,[],true);
}
foreach ([1,10,40,120] as $n) {
    $messages=[];
    for ($i=1;$i<=$n;$i++) {
        $messages[]=['id'=>$i,'sender_type'=>$i===$n||$i%2?'customer':'manager',
            'text'=>$i===$n?'Поправка: 7 ночей, двое взрослых и ребёнок. Не звоните.':
                ($i%2?'Вылет из Казани в июне, до 180 тысяч рублей.':'Какой отель рассматриваете?'),
            'event_type'=>'message','created_at'=>'2026-12-10 10:00:00',
            'media_unread'=>false,'selections_link_unread'=>false];
    }
    $context=['conversation_id'=>1,'as_of_message_id'=>$n,'history_incomplete'=>true,
        'media_unread'=>false,'selections_link_unread'=>false,'verified_company_facts'=>[],'messages'=>$messages];
    $compact=ManagerAiDraftService::fastContext($context);
    $restored=$compact;
    foreach ($restored['messages'] as &$row) $row+=['media_unread'=>false,'selections_link_unread'=>false];
    unset($row);
    fastCheck(array_keys($compact)===['conversation_id','messages','as_of_message_id','history_incomplete',
        'media_unread','selections_link_unread','verified_company_facts']);
    fastCheck(array_replace($context,$restored)===$context && count($restored)===count($context)
        && $context['messages']===$messages);
    fastCheck(ManagerAiDraftService::fastContext($compact)===$compact);
    $a=fastWire($context);$b=fastWire($compact);
    $last=array_key_last($b['input']);
    $payload=$b['input'][$last]['content'][0]['text'];
    fastCheck(json_decode($payload,true,64,JSON_THROW_ON_ERROR)===$compact);
    $receipt=ManagerAiDraftInputEvidence::capture($compact,ManagerAiDraftService::instructions($compact,true).ManagerDraftClient::AUTOMATIC_FAST_SUFFIX);
    fastCheck($receipt!==null&&$receipt->context()===$compact&&$receipt->matches(1,$n,range(1,$n)));
    $bytes=static fn(array $body):int=>strlen(json_encode($body,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
    fastCheck($bytes($b)<$bytes($a));
    echo $n.' messages: '.$bytes($a).' -> '.$bytes($b)." bytes\n";
    $a['input'][$last]['content'][0]['text']=$payload;
    fastCheck($a===$b);
    foreach (['media_unread','selections_link_unread'] as $flag) {
        foreach (['true','missing','mixed','null'] as $case) {
            $input=$context;
            if ($case==='true') $input[$flag]=true;
            if ($case==='missing') unset($input['messages'][0][$flag]);
            if ($case==='mixed') $input['messages'][0][$flag]=true;
            if ($case==='null') $input['messages'][0][$flag]=null;
            $input['messages'][0]['text_truncated']=true;
            $input['origin_posts']=['current'=>['media_unread'=>true,'text'=>'Hotel A']];
            $input['selection_snapshots']=[['price_basis'=>null]];
            $input['photo_evidence']=[['status'=>'unavailable']];
            $out=ManagerAiDraftService::fastContext($input);
            $other=$flag==='media_unread'?'selections_link_unread':'media_unread';
            foreach ($input['messages'] as &$row) unset($row[$other]);
            unset($row);
            fastCheck($out===['conversation_id'=>$input['conversation_id'],'messages'=>$input['messages']]+$input);
        }
    }
}

// Two turns of the same chat. A stable prefix is not proof of provider caching.
function ghostUserText(array $input): string {
    $prepared=ManagerAiDraftService::prepareInput($input);
    $context=ManagerAiDraftService::fastContext($prepared['context']);
    $body=fastWire($context);
    return $body['input'][array_key_last($body['input'])]['content'][0]['text'];
}
$turn=['conversation_id'=>51,'as_of_message_id'=>81,'messages'=>array_slice($messages,0,81),
    'history_incomplete'=>false,'media_unread'=>false,'selections_link_unread'=>false];
$later=array_replace($turn,['as_of_message_id'=>83,'messages'=>array_slice($messages,0,83)]);
$firstWire=ghostUserText($turn);
$continued=ghostUserText($later);
$throughHistory=substr($firstWire,0,strpos($firstWire,'],"as_of_message_id"'));
fastCheck(strlen($throughHistory)>8000 && str_starts_with($continued,$throughHistory)
    && str_ends_with($throughHistory,'}') && json_decode($continued,true)['as_of_message_id']===83);
$later['messages'][0]['text']='Поправка первой реплики';
fastCheck(!str_starts_with(ghostUserText($later),$throughHistory));
echo "Ghost stable history prefix: ".strlen($throughHistory)." bytes".PHP_EOL;
