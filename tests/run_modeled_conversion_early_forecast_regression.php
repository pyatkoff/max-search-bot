<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once dirname(__DIR__).'/services/ModeledConversionEarlyForecast.php';

function modeledEarlyFixture(array $messages):array
{
    $now=1793002000;$subject=['project_key'=>'anytour','platform'=>'telegram','customer_key'=>'7','conversation_id'=>'9'];
    $scope=$subject+['episode_key'=>'unresolved-prefix:9'];$rows=[];$evidence=[];
    foreach($messages as$i=>$message){
        $id=(string)($i+1);$role=$message['role']??'customer';$at=$now+$i*10;
        $snap=['source_kind'=>'message','source_id'=>$id,'source_status'=>'present','payload_status'=>'copied',
            'source_created_at_unix'=>$at,'source_timestamp_basis'=>'database_session_timezone_to_unix',
            'payload'=>['text'=>$message['text'],'metadata_json'=>'{"type":"message"}']]+$subject;
        if(($message['clock']??true)===false)unset($snap['source_created_at_unix']);
        $rows[]=['journal_id'=>$id,'source_kind'=>'message','source_id'=>$id,'source_version_no'=>1,
            'observed_at_unix'=>$at+1,'snapshot'=>$snap];
        if(($message['admitted']??true)===true){
            $ref=['source'=>'message','id'=>'journal:'.$id,'at'=>gmdate('Y-m-d\\TH:i:s\\Z',$at),'available_at'=>gmdate('Y-m-d\\TH:i:s\\Z',$at+1)];
            $evidence[]=['id'=>'message:journal:'.$id,'kind'=>$role.'_message','subject'=>$scope,
                'at'=>$ref['at'],'available_at'=>$ref['available_at'],'references'=>[$ref]];
        }
    }
    $at=gmdate('Y-m-d\\TH:i:s\\Z',$now+1000);$cursor=(string)max(1,count($rows));
    $case=['subject'=>$subject,'rows'=>array_reverse($rows),'window_limited'=>false,'access_denied'=>false];
    $wrapper=['subject'=>$subject,'journal_cursor'=>$cursor,'source_fence_journal_id'=>$cursor,
        'access_status'=>'allowed','coverage'=>['errors'=>[]],
        'profile'=>['prediction_at'=>$at,'observation_input'=>['subject'=>$scope,'prediction_at'=>$at,'evidence'=>$evidence]]];
    $document=['requested_at'=>$at,'journal_cursor'=>$cursor,'source_fence_journal_id'=>$cursor];
    return [$case,$wrapper,$document];
}
function modeledEarlyRun(array $messages):array{return ModeledConversionEarlyForecast::freeze(...modeledEarlyFixture($messages));}

/** Synthetic canonical input/receipt; real producer admission is exercised by the stream suite. */
function modeledWizardFixture(array $between=[],array $after=[]):array
{
    $parts=modeledEarlyFixture([['text'=>'Подберите тур в Турцию на 7 ночей, 2 взрослых.'],
        ...$between,['text'=>'saved wizard value','admitted'=>false],...$after]);
    $receiptId=(string)(count($between)+2);$text=$parts[0]['rows'][count($parts[0]['rows'])-1]['snapshot']['payload']['text'];
    foreach($parts[0]['rows']as&$row){
        if(!in_array($row['journal_id'],['1',$receiptId],true))continue;
        $at=$row['snapshot']['source_created_at_unix'];
        $row['snapshot']['source_timestamp_basis']='canonical_recording_unix_v1';
        if($row['journal_id']==='1'){
            $row['snapshot']['payload']=['direction'=>'inbound','sender_type'=>'customer','text'=>$text,
                'metadata_json'=>json_encode(ConversationRecordClock::stamp(['type'=>'message'],$at),JSON_THROW_ON_ERROR)];
        }else{
            $row['source_kind']=$row['snapshot']['source_kind']='event';
            $row['snapshot']['payload']=['event_type'=>'wizard_value_applied','actor_type'=>'system',
                'payload_json'=>json_encode(ConversationRecordClock::stamp(['version'=>1,
                    'origin'=>'existing_wizard_step_application','input_message_id'=>'1','input_kind'=>'message',
                    'input_text_sha256'=>hash('sha256',$text),'field'=>'adults','storage_value'=>'2'],$at),JSON_THROW_ON_ERROR)];
        }
    }
    unset($row);
    $parts[1]['wizard_applications']=['version'=>'admitted_wizard_applications_v1',
        'receipts'=>[['receipt_ref'=>'journal:'.$receiptId,'input_ref'=>'journal:1']]];
    return $parts;
}

function modeledWizardAssertions(callable $check):void
{
    $parts=modeledWizardFixture();$clean=$parts;
    $clean[0]['rows']=[$clean[0]['rows'][1]];$clean[1]['wizard_applications']['receipts']=[];
    $before=ModeledConversionEarlyForecast::freeze(...$clean);$after=ModeledConversionEarlyForecast::freeze(...$parts);
    $a=$before['semantic_prediction'];$b=$after['semantic_prediction'];
    $check('wizard continuity preserves the same admitted request without adding customer meaning',
        $a['status']==='predicted'&&$b['status']===$a['status']
        &&$b['current_request_anchor']===$a['current_request_anchor']&&$b['stage']===$a['stage']
        &&$b['estimated_probability']===$a['estimated_probability']&&$b['base_probability']===$a['base_probability']
        &&$b['current_customer_turn_count']===$a['current_customer_turn_count']&&$b['features']===$a['features']
        &&$b['outcome_observations']===[]
        &&$after['contextual_signals']['coverage']['prediction_source_continuity']['preserved_handoff_receipts']===0);
    $p=ModeledConversionEarlyForecast::freeze(...modeledWizardFixture([], [['text'=>'Да']]));
    $check('wizard continuity does not turn a later bare confirmation into agency or payment intent',
        $p['contextual_signals']['goal_counts']['agency_purchase_intent']===0
        &&$p['contextual_signals']['goal_counts']['payment_self_report']===0
        &&$p['semantic_prediction']['outcome_observations']===[]);
    $mutations=[
        'unknown event'=>static function(array &$p,array &$e,array &$m,array &$data):void{$e['snapshot']['payload']['event_type']='unknown_fixture_event';},
        'edited receipt'=>static function(array &$p,array &$e,array &$m,array &$data):void{$e['source_version_no']=2;},
        'edited input'=>static function(array &$p,array &$e,array &$m,array &$data):void{$m['source_version_no']=2;},
        'foreign receipt'=>static function(array &$p,array &$e,array &$m,array &$data):void{$e['snapshot']['conversation_id']='99';},
        'hash mismatch'=>static function(array &$p,array &$e,array &$m,array &$data):void{$data['input_text_sha256']=str_repeat('0',64);},
        'invalid canonical clock'=>static function(array &$p,array &$e,array &$m,array &$data):void{$data['_recorded_clock']['unix']++;},
        'missing canonical input clock'=>static function(array &$p,array &$e,array &$m,array &$data):void{$m['snapshot']['payload']['metadata_json']='{"type":"message"}';},
        'unselected receipt'=>static function(array &$p,array &$e,array &$m,array &$data):void{$p[1]['wizard_applications']['receipts']=[];},
        'wrong input binding'=>static function(array &$p,array &$e,array &$m,array &$data):void{$p[1]['wizard_applications']['receipts'][0]['input_ref']='journal:2';},
        'callback only'=>static function(array &$p,array &$e,array &$m,array &$data):void{
            $data['input_kind']='callback';$meta=json_decode($m['snapshot']['payload']['metadata_json'],true,512,JSON_THROW_ON_ERROR);
            $meta['type']='callback';$m['snapshot']['payload']['metadata_json']=json_encode($meta,JSON_THROW_ON_ERROR);
            $p[1]['profile']['observation_input']['evidence']=[];
        },
    ];
    foreach($mutations as$name=>$mutate){
        $changed=$parts;$event=&$changed[0]['rows'][0];$input=&$changed[0]['rows'][1];
        $data=json_decode($event['snapshot']['payload']['payload_json'],true,512,JSON_THROW_ON_ERROR);
        $mutate($changed,$event,$input,$data);$event['snapshot']['payload']['payload_json']=json_encode($data,JSON_THROW_ON_ERROR);
        unset($event,$input);$p=ModeledConversionEarlyForecast::freeze(...$changed);
        $check('wizard continuity rejects '.$name,
            $p['semantic_prediction']['status']==='insufficient_context'
            &&$p['semantic_prediction']['current_request_anchor']===null
            &&$p['semantic_prediction']['estimated_probability']===null);
    }
    $missing=$parts;$missing[0]['rows']=[$missing[0]['rows'][0]];
    $missing[1]['profile']['observation_input']['evidence']=[];
    $p=ModeledConversionEarlyForecast::freeze(...$missing);
    $check('wizard continuity cannot reconstruct a missing customer input',
        $p['semantic_prediction']['current_request_anchor']===null&&$p['semantic_prediction']['status']==='insufficient_context');
    foreach([false,true]as$newRequest){
        $between=[['text'=>'unavailable source','admitted'=>false]];
        if($newRequest)$between[]=['text'=>'Подберите тур в Египет на 10 ночей.'];
        $p=ModeledConversionEarlyForecast::freeze(...modeledWizardFixture($between));
        $check('wizard continuity cannot revive an old input after a real barrier'.($newRequest?' and a new request':''),
            $p['semantic_prediction']['status']==='insufficient_context'
            &&$p['semantic_prediction']['current_request_anchor']===null
            &&$p['semantic_prediction']['estimated_probability']===null);
    }
    $duplicate=$parts;$row=$duplicate[0]['rows'][0];$row['journal_id']=$row['source_id']=$row['snapshot']['source_id']='3';
    $row['snapshot']['source_created_at_unix']++;$row['observed_at_unix']++;
    $payload=json_decode($row['snapshot']['payload']['payload_json'],true,512,JSON_THROW_ON_ERROR);$payload['_recorded_clock']['unix']++;
    $row['snapshot']['payload']['payload_json']=json_encode($payload,JSON_THROW_ON_ERROR);$duplicate[0]['rows'][]=$row;
    foreach([1,2]as$i)$duplicate[$i]['journal_cursor']=$duplicate[$i]['source_fence_journal_id']='3';
    $p=ModeledConversionEarlyForecast::freeze(...$duplicate);
    $check('wizard continuity leaves an unselected identical duplicate as a barrier',
        $p['semantic_prediction']['status']==='insufficient_context'&&$p['semantic_prediction']['current_request_anchor']===null);
    $stale=$parts;$event=&$stale[0]['rows'][0];$event['snapshot']['source_created_at_unix']+=86401;$event['observed_at_unix']+=86401;
    $payload=json_decode($event['snapshot']['payload']['payload_json'],true,512,JSON_THROW_ON_ERROR);$payload['_recorded_clock']['unix']+=86401;
    $event['snapshot']['payload']['payload_json']=json_encode($payload,JSON_THROW_ON_ERROR);unset($event);
    $cutoff=gmdate('Y-m-d\TH:i:s\Z',1793003000+86401);
    $stale[1]['profile']['prediction_at']=$stale[1]['profile']['observation_input']['prediction_at']=$stale[2]['requested_at']=$cutoff;
    $p=ModeledConversionEarlyForecast::freeze(...$stale);
    $check('wizard continuity does not bridge a customer anchor older than 24 hours',
        $p['semantic_prediction']['status']==='insufficient_context'&&$p['semantic_prediction']['current_request_anchor']===null);
}

/** Synthetic stored AI questions and literal human answers; no producer receipts. */
function modeledQuestionContextFixture():array
{
    $parts=modeledEarlyFixture([
        ['role'=>'manager','text'=>'Сколько будет взрослых туристов?','admitted'=>false],
        ['text'=>'2'],
        ['role'=>'manager','text'=>'Будут дети? Если да — сколько?','admitted'=>false],
        ['text'=>'1'],
        ['role'=>'manager','text'=>'Сколько лет детям?','admitted'=>false],
        ['text'=>'5'],
        ['role'=>'manager','text'=>'На сколько ночей планируете поездку?','admitted'=>false],
        ['text'=>'7'],
        ['text'=>'handoff','admitted'=>false],
    ]);
    foreach($parts[0]['rows']as&$row){
        $at=$row['snapshot']['source_created_at_unix'];
        $row['snapshot']['source_timestamp_basis']='canonical_recording_unix_v1';
        if(in_array($row['journal_id'],['1','3','5','7'],true)){
            $row['snapshot']['payload']=['direction'=>'outbound','sender_type'=>'ai',
                'text'=>$row['snapshot']['payload']['text'],
                'metadata_json'=>json_encode(ConversationRecordClock::stamp(['type'=>'message'],$at),JSON_THROW_ON_ERROR)];
        }elseif($row['journal_id']==='9'){
            $row['source_kind']=$row['snapshot']['source_kind']='event';
            $row['snapshot']['payload']=['event_type'=>'source_handling_choice','actor_type'=>'system',
                'payload_json'=>json_encode(ConversationRecordClock::stamp(
                    ['choice'=>'manager','reason'=>'source_needs_complete'],$at),JSON_THROW_ON_ERROR)];
        }else{
            $row['snapshot']['payload']+=['direction'=>'inbound','sender_type'=>'customer'];
            $row['snapshot']['payload']['metadata_json']=json_encode(ConversationRecordClock::stamp(['type'=>'message'],$at),JSON_THROW_ON_ERROR);
        }
    }unset($row);
    return$parts;
}

function modeledQuestionContextAssertions(callable $check):void
{
    $parts=modeledQuestionContextFixture();$before=json_encode($parts,JSON_THROW_ON_ERROR);
    $p=ModeledConversionEarlyForecast::freeze(...$parts);$v=$p['semantic_prediction'];
    $check('recorded canonical AI questions disambiguate the literal customer questionnaire without new receipts',
        $v['status']==='predicted'&&$v['stage']==='concrete_request'
        &&$v['current_request_anchor']==='journal:2'&&$v['base_probability']===0.083333
        &&$v['estimated_probability']===0.083333&&$v['features']['meaningful_customer_turns']===0
        &&$v['features']['criteria_families']===['dates','party']&&$v['current_customer_turn_count']===4);
    $check('unsupported age question preserves already answered party criteria but adds no age inference',
        $p['contextual_signals']['coverage']['prediction_source_continuity']['preserved_ai_replies']===4
        &&$v['outcome_observations']===[]&&json_encode($parts,JSON_THROW_ON_ERROR)===$before);
    $check('question context does not supply agency choice payment or extra model calls',
        $p['contextual_signals']['goal_counts']['agency_purchase_intent']===0
        &&$p['contextual_signals']['goal_counts']['payment_self_report']===0
        &&$v['model_calls']===0&&$v['provider_calls']===0&&$v['conversion_uploads']===0);

    $parts=modeledQuestionContextFixture();
    foreach($parts[0]['rows']as&$row)if($row['journal_id']==='4')$row['snapshot']['payload']['text']='Нет';
    unset($row);
    $check('a literal no-children answer remains party context instead of declining the trip',
        ModeledConversionEarlyForecast::freeze(...$parts)['semantic_prediction']['stage']==='concrete_request');

    $parts=modeledQuestionContextFixture();
    $parts[0]['rows']=array_values(array_filter($parts[0]['rows'],static fn(array $r):bool=>(int)$r['journal_id']<=4));
    $parts[1]['profile']['observation_input']['evidence']=array_values(array_filter(
        $parts[1]['profile']['observation_input']['evidence'],static fn(array $e):bool=>in_array($e['references'][0]['id'],['journal:2','journal:4'],true)));
    $v=ModeledConversionEarlyForecast::freeze(...$parts)['semantic_prediction'];
    $check('adults and children are one family and cannot create a concrete forecast alone',
        $v['status']==='insufficient_context'&&$v['current_request_anchor']===null);

    foreach(['sender','revision','recording_basis','clock','wording','claimed_payment','reply_forward','no_question','unknown_source','callback']as$kind){
        $parts=modeledQuestionContextFixture();
        foreach($parts[0]['rows']as&$row){
            if($row['journal_id']==='7'){
                if($kind==='sender')$row['snapshot']['payload']['sender_type']='manager';
                elseif($kind==='revision')$row['source_version_no']=2;
                elseif($kind==='recording_basis')$row['snapshot']['source_timestamp_basis']='database_session_timezone_to_unix';
                elseif($kind==='clock')$row['snapshot']['payload']['metadata_json']=json_encode(
                    ConversationRecordClock::stamp(['type'=>'message'],$row['snapshot']['source_created_at_unix']+1),JSON_THROW_ON_ERROR);
                elseif($kind==='wording')$row['snapshot']['payload']['text']='Сколько комнат нужно?';
                elseif($kind==='claimed_payment')$row['snapshot']['payload']['text']='Тур оплачен. На сколько ночей планируете поездку?';
                elseif($kind==='reply_forward')$row['snapshot']['payload']['metadata_json']=json_encode(
                    ConversationRecordClock::stamp(['type'=>'message','linked_message'=>['type'=>'forward']],$row['snapshot']['source_created_at_unix']),JSON_THROW_ON_ERROR);
                elseif($kind==='unknown_source')$row['snapshot']['payload']['sender_type']='unknown';
            }
            if($row['journal_id']==='8'&&$kind==='callback'){
                $row['snapshot']['payload']['metadata_json']=json_encode(
                    ConversationRecordClock::stamp(['type'=>'callback'],$row['snapshot']['source_created_at_unix']),JSON_THROW_ON_ERROR);
            }
        }unset($row);
        if($kind==='no_question')$parts[0]['rows']=array_values(array_filter($parts[0]['rows'],static fn(array $r):bool=>$r['journal_id']!=='7'));
        if($kind==='callback')$parts[1]['profile']['observation_input']['evidence']=array_values(array_filter(
            $parts[1]['profile']['observation_input']['evidence'],static fn(array $e):bool=>$e['references'][0]['id']!=='journal:8'));
        $v=ModeledConversionEarlyForecast::freeze(...$parts)['semantic_prediction'];
        $check('question context fails closed for '.$kind,$v['status']==='insufficient_context'&&$v['current_request_anchor']===null);
    }

    $parts=modeledQuestionContextFixture();
    $new=$parts[0]['rows'][2]; // A copied native question shape, replaced below.
    $new['journal_id']=$new['source_id']=$new['snapshot']['source_id']='10';
    $new['snapshot']['source_kind']=$new['source_kind']='message';
    $at=1793002065;$new['snapshot']['source_created_at_unix']=$at;$new['observed_at_unix']=$at+1;
    $new['snapshot']['payload']=['direction'=>'outbound','sender_type'=>'ai','text'=>'Подождите, уточняю параметры.',
        'metadata_json'=>json_encode(ConversationRecordClock::stamp(['type'=>'message'],$at),JSON_THROW_ON_ERROR)];
    $parts[0]['rows'][]=$new;
    foreach([1,2]as$i)$parts[$i]['journal_cursor']=$parts[$i]['source_fence_journal_id']='10';
    $v=ModeledConversionEarlyForecast::freeze(...$parts)['semantic_prediction'];
    $check('an intervening unrecognised AI reply consumes the previous pending question',
        $v['status']==='insufficient_context'&&$v['current_request_anchor']===null);
}


/** Full synthetic admitted request + canonical producer receipts + later text. */
function modeledOfferFixture(string $reaction,array $between=[],string $query='Подберите тур в Турцию',array $after=[]):array
{
    $parts=modeledEarlyFixture([['text'=>$query],['role'=>'manager','text'=>'prepared'],
        ['role'=>'manager','text'=>'delivered'],...$between,['text'=>$reaction],...$after]);
    $snapshot=['hotel'=>'Fixture Beach A','departure'=>'Fixture city','room'=>'Standard','meal'=>'AI',
        'date_from'=>'2026-11-10','date_to'=>'2026-11-17','amount'=>'200000','currency'=>'RUB',
        'price_basis'=>'party','is_demo'=>false,'price_verified'=>false];
    $data=[2=>['schema'=>1,'binding'=>['project_key'=>'anytour','channel'=>'telegram',
        'external_chat_id'=>'7','external_user_id'=>'7'],'snapshot'=>$snapshot,'token_hash'=>str_repeat('a',64)],
        3=>['offer_id'=>2,'native_mid'=>'synthetic-native-mid','native_chat_id'=>'7']];
    $refs=[];
    foreach($parts[0]['rows']as&$row){
        $id=(int)$row['journal_id'];if(!isset($data[$id]))continue;
        $at=$row['snapshot']['source_created_at_unix'];
        $clock=['version'=>1,'basis'=>'server_recording_unix','unix'=>$at];
        $row['source_kind']='event';$row['snapshot']['source_kind']='event';
        $row['snapshot']['source_timestamp_basis']='canonical_recording_unix_v1';
        $row['snapshot']['payload']=['event_type'=>$id===2?'tour_offer_prepared':'tour_offer_delivered',
            'actor_type'=>'system','payload_json'=>json_encode($data[$id]+['_recorded_clock'=>$clock],JSON_THROW_ON_ERROR)];
        $refs[$id]=['journal_id'=>(string)$id,'source_id'=>(string)$id,'source_version_no'=>1,
            'recorded_at'=>gmdate('Y-m-d\\TH:i:s\\Z',$at),
            'available_at'=>gmdate('Y-m-d\\TH:i:s\\Z',$row['observed_at_unix'])];
    }
    unset($row);
    $parts[1]['profile']['observation_input']['evidence']=array_values(array_filter(
        $parts[1]['profile']['observation_input']['evidence'],
        static fn(array $e):bool=>!in_array($e['references'][0]['id'],['journal:2','journal:3'],true)));
    $parts[1]['offer_journey']=['version'=>'admitted_offer_journey_v1','offers'=>[
        ['snapshot'=>$snapshot,'prepared'=>$refs[2],'delivery'=>$refs[3],'reaction'=>null,
            'state'=>'delivered','customer_response'=>'unknown','available_at'=>$refs[3]['available_at']]]];
    return $parts;
}
/** Move synthetic dependencies together; recording, availability and cutoff stay coherent. */
function modeledOfferMoveTimes(array $parts,array $deltas):array
{
    $clocks=[];
    foreach($parts[0]['rows']as&$row){
        $id=$row['journal_id'];$delta=$deltas[$id]??0;
        $row['snapshot']['source_created_at_unix']+=$delta;$row['observed_at_unix']+=$delta;
        if($row['source_kind']==='event'){
            $data=json_decode($row['snapshot']['payload']['payload_json'],true,512,JSON_THROW_ON_ERROR);
            $data['_recorded_clock']['unix']+=$delta;
            $row['snapshot']['payload']['payload_json']=json_encode($data,JSON_THROW_ON_ERROR);
        }
        $clocks['journal:'.$id]=['at'=>gmdate('Y-m-d\\TH:i:s\\Z',$row['snapshot']['source_created_at_unix']),
            'available_at'=>gmdate('Y-m-d\\TH:i:s\\Z',$row['observed_at_unix'])];
    }
    unset($row);
    foreach($parts[1]['profile']['observation_input']['evidence']as&$e){
        $clock=$clocks[$e['references'][0]['id']];
        foreach($clock as$key=>$value)$e[$key]=$e['references'][0][$key]=$value;
    }
    unset($e);
    foreach($parts[1]['offer_journey']['offers']as&$offer){
        foreach(['prepared','delivery']as$key){
            $clock=$clocks['journal:'.$offer[$key]['journal_id']];
            $offer[$key]['recorded_at']=$clock['at'];$offer[$key]['available_at']=$clock['available_at'];
        }
        $offer['available_at']=$offer['delivery']['available_at'];
    }
    unset($offer);
    $cutoff=gmdate('Y-m-d\\TH:i:s\\Z',1793003000+max($deltas));
    $parts[1]['profile']['prediction_at']=$parts[1]['profile']['observation_input']['prediction_at']=$cutoff;
    $parts[2]['requested_at']=$cutoff;
    return $parts;
}
/** Known outbound AI uses the canonical recorder's role and recording-clock envelope. */
function modeledServiceReplyFixture(string $reply,string $request='Подберите тур в Турцию на 7 ночей.',array $after=[],int $delay=0):array
{
    $parts=modeledEarlyFixture([['text'=>$request],['role'=>'manager','text'=>$reply,'admitted'=>false],...$after]);
    foreach($parts[0]['rows']as&$row)if($row['journal_id']==='2'){
        $row['snapshot']['source_created_at_unix']+=$delay;$row['observed_at_unix']+=$delay;
        $recorded=$row['snapshot']['source_created_at_unix'];
        $row['snapshot']['source_timestamp_basis']='canonical_recording_unix_v1';
        $row['snapshot']['payload']=['direction'=>'outbound','sender_type'=>'ai','text'=>$reply,
            'metadata_json'=>json_encode(ConversationRecordClock::stamp([],$recorded),JSON_THROW_ON_ERROR)];
    }
    unset($row);
    if($delay>0){
        $cutoff=gmdate('Y-m-d\TH:i:s\Z',1793003000+$delay);
        $parts[1]['profile']['prediction_at']=$parts[1]['profile']['observation_input']['prediction_at']=$parts[2]['requested_at']=$cutoff;
    }
    return $parts;
}
/** Same canonical event envelopes written by delivery, handoff and assignment owners. */
function modeledServiceEventFixture(string $type='manager_message',string $actor='manager',
    array $payload=['channel'=>'telegram','project_key'=>'anytour'],array $after=[],int $delay=0):array
{
    $parts=modeledEarlyFixture([['text'=>'Подберите тур в Турцию на 7 ночей.'],
        ['role'=>'manager','text'=>'not a semantic message','admitted'=>false],...$after]);
    foreach($parts[0]['rows']as&$row)if($row['journal_id']==='2'){
        $row['source_kind']=$row['snapshot']['source_kind']='event';
        $row['snapshot']['source_created_at_unix']+=$delay;$row['observed_at_unix']+=$delay;
        $row['snapshot']['source_timestamp_basis']='canonical_recording_unix_v1';
        $row['snapshot']['payload']=['event_type'=>$type,'actor_type'=>$actor,
            'payload_json'=>json_encode(ConversationRecordClock::stamp($payload,$row['snapshot']['source_created_at_unix']),JSON_THROW_ON_ERROR)];
    }
    unset($row);
    if($delay>0){
        $cutoff=gmdate('Y-m-d\\TH:i:s\\Z',1793003000+$delay);
        $parts[1]['profile']['prediction_at']=$parts[1]['profile']['observation_input']['prediction_at']=$parts[2]['requested_at']=$cutoff;
    }
    return $parts;
}
/** Exact legacy emitOnce payload; the real producer-to-journal path is covered in the stream suite. */
function modeledObservationalEventFixture(string $target='max_bot_activity_start',
    string $request='Подберите тур в Турцию на 7 ночей.',array $after=[],int $delay=0):array
{
    $parts=modeledServiceEventFixture('metrika_'.$target,'system',['target'=>$target],$after,$delay);
    foreach($parts[0]['rows']as&$row){
        if($row['journal_id']==='1')$row['snapshot']['payload']['text']=$request;
        if($row['journal_id']!=='2')continue;
        $row['snapshot']['source_clock']='database_persistence_not_provider_occurrence';
        $row['snapshot']['source_timestamp_basis']='database_session_timezone_to_unix';
        $row['snapshot']['payload']['payload_json']=json_encode(['target'=>$target],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    }
    unset($row);return $parts;
}

function modeledObservationalEventAssertions(callable $check):void
{
    foreach(['max_bot_activity_start','max_manager_request','max_manager_reply','max_customer_reply_after_manager']as$target){
        $p=ModeledConversionEarlyForecast::freeze(...modeledObservationalEventFixture($target));
        $prediction=$p['semantic_prediction'];
        $check('exact observational receipt preserves but never upgrades customer meaning '.$target,
            $prediction['status']==='predicted'&&$prediction['estimated_probability']===0.083333
            &&$prediction['current_request_anchor']==='journal:1'&&$prediction['current_customer_turn_count']===1
            &&$prediction['features']['meaningful_customer_turns']===1&&$prediction['outcome_observations']===[]
            &&$p['contextual_signals']['goal_counts']['agency_purchase_intent']===0
            &&$p['contextual_signals']['coverage']['prediction_source_continuity']['preserved_handoff_receipts']===0
            &&$p['contextual_signals']['coverage']['prediction_source_continuity']['unavailable_event_barriers']===0);
    }
    foreach(['edited','scope','source_id','kind','deleted','omitted','actor','unknown_type','target_mismatch',
        'extra_payload','malformed','duplicate_target','clock_kind','clock_basis']as$kind){
        $parts=modeledObservationalEventFixture();
        foreach($parts[0]['rows']as&$row)if($row['journal_id']==='2'){
            if($kind==='edited')$row['source_version_no']=2;
            elseif($kind==='scope')$row['snapshot']['customer_key']='99';
            elseif($kind==='source_id')$row['snapshot']['source_id']='99';
            elseif($kind==='kind')$row['snapshot']['source_kind']='message';
            elseif($kind==='deleted')$row['snapshot']['source_status']='deleted';
            elseif($kind==='omitted')$row['snapshot']['payload_status']='oversize_not_copied';
            elseif($kind==='actor')$row['snapshot']['payload']['actor_type']='customer';
            elseif($kind==='unknown_type')$row['snapshot']['payload']['event_type']='metrika_max_bot_activity_start_extra';
            elseif($kind==='target_mismatch')$row['snapshot']['payload']['payload_json']='{"target":"max_manager_request"}';
            elseif($kind==='extra_payload')$row['snapshot']['payload']['payload_json']='{"target":"max_bot_activity_start","text":"Бронируем у вас"}';
            elseif($kind==='malformed')$row['snapshot']['payload']['payload_json']='{';
            elseif($kind==='duplicate_target')$row['snapshot']['payload']['payload_json']='{"target":"max_sale","target":"max_bot_activity_start"}';
            elseif($kind==='clock_kind')$row['snapshot']['source_clock']='provider_occurrence';
            else$row['snapshot']['source_timestamp_basis']='canonical_recording_unix_v1';
        }
        unset($row);$p=ModeledConversionEarlyForecast::freeze(...$parts);
        $check('unrecognized observational envelope remains a barrier '.$kind,
            $p['semantic_prediction']['estimated_probability']===null
            &&$p['semantic_prediction']['current_request_anchor']===null
            &&$p['contextual_signals']['coverage']['prediction_source_continuity']['unavailable_event_barriers']===1);
    }
    foreach(['max_lead_working','max_offer_sent','max_booking','max_sale']as$target){
        $p=ModeledConversionEarlyForecast::freeze(...modeledObservationalEventFixture($target));
        $check('no metrika prefix or sales-stage wildcard is admitted '.$target,
            $p['semantic_prediction']['estimated_probability']===null&&$p['semantic_prediction']['outcome_observations']===[]);
    }
    foreach(['missing','reversed','future']as$clock){
        $parts=modeledObservationalEventFixture(after:[['text'=>'Спасибо']]);
        foreach($parts[0]['rows']as&$row)if($row['journal_id']==='2'){
            if($clock==='missing')unset($row['snapshot']['source_created_at_unix']);
            elseif($clock==='reversed')$row['observed_at_unix']=$row['snapshot']['source_created_at_unix']-1;
            else$row['observed_at_unix']=strtotime($parts[2]['requested_at'])+1;
        }
        unset($row);$p=ModeledConversionEarlyForecast::freeze(...$parts);
        $check('observational receipt cannot bypass unresolved-clock isolation '.$clock,
            $p['contextual_signals']['coverage']['context_linking_disabled']===true
            &&$p['contextual_signals']['coverage']['prediction_source_continuity']['unresolved_clock_barriers']===3
            &&$p['semantic_prediction']['estimated_probability']===null);
    }
    $p=ModeledConversionEarlyForecast::freeze(...modeledObservationalEventFixture(request:'Здравствуйте'));
    $check('observational receipt cannot establish customer interest',
        $p['semantic_prediction']['current_request_anchor']===null&&$p['semantic_prediction']['estimated_probability']===null);
    foreach([86401,2678400]as$delay){
        $parts=modeledObservationalEventFixture(delay:$delay);
        $p=ModeledConversionEarlyForecast::freeze(...[...$parts,null,strtotime($parts[2]['requested_at'])]);
        $check('observational receipt cannot renew stale customer meaning '.$delay,
            $p['semantic_prediction']['current_request_anchor']===null&&$p['semantic_prediction']['estimated_probability']===null);
    }
    $parts=modeledObservationalEventFixture(delay:72000);
    $within=ModeledConversionEarlyForecast::freeze(...[...$parts,null,strtotime($parts[2]['requested_at'])]);
    $later=$parts[0]['rows'][0];$later['journal_id']=$later['source_id']=$later['snapshot']['source_id']='3';
    $later['snapshot']['source_created_at_unix']=1793002000+86401;$later['observed_at_unix']=1793002000+86402;
    $later['snapshot']['payload']=['event_type'=>'metrika_max_customer_reply_after_manager','actor_type'=>'system',
        'payload_json'=>'{"target":"max_customer_reply_after_manager"}'];
    $parts[0]['rows'][]=$later;
    foreach([1,2]as$i)$parts[$i]['journal_cursor']=$parts[$i]['source_fence_journal_id']='3';
    $cutoff=gmdate('Y-m-d\TH:i:s\Z',1793002000+87400);
    $parts[1]['profile']['prediction_at']=$parts[1]['profile']['observation_input']['prediction_at']=$parts[2]['requested_at']=$cutoff;
    $p=ModeledConversionEarlyForecast::freeze(...[...$parts,null,strtotime($cutoff)]);
    $check('a chain of observational receipts never refreshes the last meaningful customer time',
        $within['semantic_prediction']['estimated_probability']===0.083333
        &&$p['semantic_prediction']['estimated_probability']===null&&$p['semantic_prediction']['current_request_anchor']===null);
    $p=ModeledConversionEarlyForecast::freeze(...modeledObservationalEventFixture(after:[['text'=>'Да']]));
    $check('observational receipt preserves the human short-answer boundary',
        $p['semantic_prediction']['estimated_probability']===0.083333
        &&$p['contextual_signals']['goal_counts']['agency_purchase_intent']===0);
    $p=ModeledConversionEarlyForecast::freeze(...modeledObservationalEventFixture(
        after:[['text'=>'Подберите тур в Египет на другую поездку на 10 ночей.']]));
    $check('a later explicit trip boundary still starts a different request',
        $p['semantic_prediction']['current_request_anchor']==='journal:3'
        &&$p['semantic_prediction']['features']['meaningful_customer_turns']===1);
    $p=ModeledConversionEarlyForecast::freeze(...modeledObservationalEventFixture(request:'Оплатил тур'));
    $check('observational receipt cannot erase a real outcome',
        $p['semantic_prediction']['status']==='known_outcome'&&$p['semantic_prediction']['estimated_probability']===null);
    $parts=modeledObservationalEventFixture();$parts[0]['access_denied']=true;$parts[1]['access_status']='denied';
    $p=ModeledConversionEarlyForecast::freeze(...$parts);
    $check('observational receipt never crosses denied access',
        $p['semantic_prediction']['status']==='access_denied'&&$p['semantic_prediction']['current_request_anchor']===null);
}

/** Ghost receipts describe manager UI activity and carry no customer evidence. */
function modeledGhostAssertions(callable $check):void
{
    $job=['job_id'=>'a620d2af8afe'.str_repeat('b',52)];
    $version=['cabinet'=>'manager2','ghost_id'=>str_repeat('a',64)];
    $ms=modeledServiceEventFixture()[0]['rows'][0]['snapshot']['source_created_at_unix']*1000;
    $observed=['cabinet'=>'manager3','stage_ms'=>$ms,'foreground_ms'=>0];
    $diff=['ghost_id'=>$version['ghost_id'],'cabinet'=>'manager2','message_id'=>42,'result'=>'replaced','accepted'=>false];
    $valid=[
        'manager_waiting_ghost_at_take'=>['ready'=>false],
        'manager_ghost_observed'=>$observed,
        'manager_ghost_received'=>$version+['stage_ms'=>$ms-1,'foreground_ms'=>60000],
        'manager_ghost_blocked'=>$version+['stage_ms'=>$ms,'reason'=>'typing'],
        'manager_ghost_visible'=>$version+['stage_ms'=>$ms,'render_ms'=>3600000],
        'manager_ghost_shown'=>$version+['shown_ms'=>$ms,'foreground_ms'=>0,'render_ms'=>0],
        'manager_ghost_accepted'=>$version,
        'manager_ghost_edited'=>$version,
        'manager_ghost_sent_diff'=>$diff,
    ];
    $run=static fn(array $parts):array=>ModeledConversionEarlyForecast::freeze(
        ...[...$parts,null,strtotime($parts[2]['requested_at']),null,true]);
    $fixture=static function(string $type,array $meta,string $platform='telegram')use($job):array{
        $parts=modeledServiceEventFixture($type,'manager',array_replace($job,$meta));
        $parts[0]['subject']['platform']=$parts[1]['subject']['platform']=$platform;
        $parts[1]['profile']['observation_input']['subject']['platform']=$platform;
        $parts[1]['profile']['observation_input']['evidence'][0]['subject']['platform']=$platform;
        foreach($parts[0]['rows']as&$row){
            $row['snapshot']['platform']=$platform;
            $row['snapshot']['source_clock']='database_persistence_not_provider_occurrence';
        }
        unset($row);return $parts;
    };
    foreach(['telegram','max']as$platform){
        $base=$fixture('manager_ghost_observed',$observed,$platform);array_shift($base[0]['rows']);
        $before=$run($base);
        foreach($valid as$type=>$meta){
            $after=$run($fixture($type,$meta,$platform));
            $check($platform.' preserves the same request and probability through '.$type,
                $before['semantic_prediction']['stage']==='concrete_request'
                &&$before['semantic_prediction']===$after['semantic_prediction']
                &&($after['contextual_signals']['preserved_ghost']['journal_id']??null)==='2'
                &&$before['contextual_signals']['events']===$after['contextual_signals']['events']);
        }
        foreach(['shown'=>['shown_ms'=>$ms],'accepted'=>[],'edited'=>[]]as$suffix=>$meta){
            $after=$run($fixture('manager_ghost_'.$suffix,$meta,$platform));
            $check($platform.' unversioned manager receipt preserves the same request '.$suffix,
                $before['semantic_prediction']===$after['semantic_prediction']);
        }
    }
    $later=$run(modeledServiceEventFixture('manager_waiting_ghost_at_take','manager',$job+['ready'=>false],
        [['text'=>'Другая поездка. Подберите тур в Египет на 8 ночей.']]));
    $check('an earlier receipt cannot authorize a different request',
        $later['semantic_prediction']['current_request_anchor']==='journal:3'&&!isset($later['contextual_signals']['preserved_ghost']));
    $parts=modeledQuestionContextFixture();
    $parts[0]['rows'][0]['snapshot']['source_clock']='database_persistence_not_provider_occurrence';
    $parts[0]['rows'][0]['snapshot']['payload']=['event_type'=>'manager_waiting_ghost_at_take','actor_type'=>'manager',
        'payload_json'=>json_encode(ConversationRecordClock::stamp($job+['ready'=>true],
            $parts[0]['rows'][0]['snapshot']['source_created_at_unix']),JSON_THROW_ON_ERROR)];
    $prediction=$run($parts)['semantic_prediction'];
    $check('taking a chat retains the customer questionnaire even without a free-text request',
        $prediction['stage']==='concrete_request'&&$prediction['current_request_anchor']==='journal:2'
        &&$prediction['features']['criteria_families']===['dates','party']&&$prediction['features']['meaningful_customer_turns']===0);

    $invalid=[
        ['unknown event','new_event',$version],
        ['unexpected text','observed',$observed+['text'=>'Оплатил тур']],
        ['explicit null','observed',$observed+['ghost_id'=>null]],
        ['manual job','accepted',$version+['job_id'=>str_repeat('a',64)]],
        ['foreign cabinet','observed',['cabinet'=>'manager1']+$observed],
        ['unexpected version','observed',$observed+$version],
        ['invalid version','received',['ghost_id'=>'bad','stage_ms'=>$ms]+$version],
        ['missing timestamp','visible',$version],
        ['future timestamp','observed',['stage_ms'=>$ms+1000]+$observed],
        ['stale timestamp','shown',$version+['shown_ms'=>$ms-2000]],
        ['excess focus','observed',['foreground_ms'=>60001]+$observed],
        ['string focus','observed',['foreground_ms'=>'0']+$observed],
        ['negative delay','visible',$version+['stage_ms'=>$ms,'render_ms'=>-1]],
        ['unknown obstacle','blocked',$version+['stage_ms'=>$ms,'reason'=>'new']],
        ['wrong cabinet for edit','edited',['cabinet'=>'manager3']+$version],
        ['invalid comparison','sent_diff',['result'=>'draft']+$diff],
        ['nonboolean accepted','sent_diff',['accepted'=>1]+$diff],
        ['invalid sent message','sent_diff',['message_id'=>0]+$diff],
    ];
    $blocked=static function(string $name,array $parts)use($run,$check):void{
        $p=$run($parts)['semantic_prediction'];
        $check('Ghost receipt remains a barrier for '.$name,$p['status']==='insufficient_context'
            &&$p['current_request_anchor']===null&&$p['estimated_probability']===null);
    };
    foreach($invalid as[$name,$suffix,$meta])$blocked($name,$fixture('manager_ghost_'.$suffix,$meta));
    $blocked('nonboolean ready',$fixture('manager_waiting_ghost_at_take',['ready'=>1]));
    foreach(['actor','subject','revision','clock','duplicate key']as$name){
        $parts=$fixture('manager_ghost_observed',$observed);$row=&$parts[0]['rows'][0];
        $raw=&$row['snapshot']['payload']['payload_json'];
        if($name==='actor')$row['snapshot']['payload']['actor_type']='customer';
        elseif($name==='subject')$row['snapshot']['conversation_id']='99';
        elseif($name==='revision')$row['source_version_no']=2;
        elseif($name==='clock')$row['snapshot']['source_timestamp_basis']='database_session_timezone_to_unix';
        else$raw='{"cabinet":"other",'.substr($raw,1);
        unset($row,$raw);$blocked($name,$parts);
    }
    $parts=$fixture('manager_ghost_observed',$observed);
    $parts[0]['rows'][1]['snapshot']['payload']['text']='Здравствуйте';
    $blocked('missing customer request',$parts);
    $parts=modeledServiceEventFixture('manager_waiting_ghost_at_take','manager',$job+['ready'=>true],delay:86401);
    $parts[0]['rows'][0]['snapshot']['source_clock']='database_persistence_not_provider_occurrence';
    $blocked('expired customer request',$parts);
}

function modeledEarlyAssertions(callable $check):void
{
    modeledGhostAssertions($check);
    modeledObservationalEventAssertions($check);
    modeledWizardAssertions($check);
    $p=modeledEarlyRun([['text'=>'Подберите тур для семьи.'],
        ['text'=>'Выбрали отель Fixture Bay, давайте начнем оформлять бронь.']]);
    $check('selected accommodation commitment reaches the frozen live readiness packet without claiming payment',
        $p['contextual_signals']['goal_counts']['general_purchase_intent']===1
        &&$p['contextual_signals']['goal_counts']['agency_purchase_intent']===1
        &&$p['semantic_prediction']['stage']==='agency_purchase_intent'
        &&$p['semantic_prediction']['outcome_observations']===[]
        &&$p['contextual_signals']['extractor_sha256']===hash_file('sha256',dirname(__DIR__).'/services/ArchiveResearchSemanticExtractor.php')
        &&$p['early_forecast']['purchase_with_us']['probability']===null
        &&!$p['semantic_prediction']['export_allowed']);
    $p=modeledEarlyRun([['text'=>'Подберите тур для семьи.'],
        ['text'=>'Можно приобрести у вас авиабилеты только? Потом забронируем дом сами.']]);
    $check('separate flight inquiry and self booking do not freeze a tour purchase commitment',
        $p['contextual_signals']['goal_counts']['general_purchase_intent']===0
        &&$p['contextual_signals']['goal_counts']['agency_purchase_intent']===0
        &&$p['semantic_prediction']['stage']!=='agency_purchase_intent'
        &&$p['semantic_prediction']['stage']!=='general_purchase_intent'
        &&$p['semantic_prediction']['outcome_observations']===[]);
    $p=modeledEarlyRun([['text'=>'Подберите тур в Турцию. Бюджет до 200 тысяч.']]);
    $f=$p['early_forecast'];
    $check('early quality is a distinct non-monetary candidate with unresolved trip',
        $f['early_quality']['state']==='substantive_request'
        &&$f['early_quality']['trip_status']==='unknown'
        &&!$f['early_quality']['evaluation_eligible']&&!$f['early_quality']['export_allowed']
        &&$f['early_quality']['specific_offer_preferences']===[]);
    $service=modeledServiceReplyFixture('Готовы забронировать, оплату вижу.');
    $p=ModeledConversionEarlyForecast::freeze(...$service);$prediction=$p['semantic_prediction'];
    $check('a verified AI reply preserves the customer request without supplying intent or payment',
        $prediction['status']==='predicted'&&$prediction['stage']==='concrete_request'
        &&$prediction['base_probability']===0.083333&&$prediction['current_request_anchor']==='journal:1'
        &&$prediction['current_customer_turn_count']===1&&$prediction['outcome_observations']===[]
        &&$p['contextual_signals']['engagement']['manager_turns']===0
        &&$p['contextual_signals']['goal_counts']['manager_payment_ack']===0
        &&$p['contextual_signals']['goal_counts']['agency_purchase_intent']===0
        &&$p['early_forecast']['purchase_with_us']['probability']===null);
    $p=ModeledConversionEarlyForecast::freeze(...modeledServiceReplyFixture('Давайте бронировать?',after:[['text'=>'Да']]));
    $check('a short yes after excluded AI text cannot become agency purchase intent',
        $p['semantic_prediction']['stage']==='concrete_request'
        &&$p['contextual_signals']['goal_counts']['agency_purchase_intent']===0
        &&$p['semantic_prediction']['base_probability']===0.083333);
    foreach(['edited','scope','source_id','direction','role','forward','metadata_type','missing_clock','wrong_clock','oversize']as$kind){
        $changed=$service;
        foreach($changed[0]['rows']as&$row)if($row['journal_id']==='2'){
            if($kind==='edited')$row['source_version_no']=2;
            elseif($kind==='scope')$row['snapshot']['customer_key']='99';
            elseif($kind==='source_id')$row['snapshot']['source_id']='99';
            elseif($kind==='direction')$row['snapshot']['payload']['direction']='inbound';
            elseif($kind==='role')$row['snapshot']['payload']['sender_type']='system';
            elseif($kind==='oversize')$row['snapshot']['payload']['text']=str_repeat('x',ArchiveResearchSemanticExtractor::MAX_TEXT_BYTES+1);
            else{
                $meta=json_decode($row['snapshot']['payload']['metadata_json'],true,32,JSON_THROW_ON_ERROR);
                if($kind==='forward')$meta['linked_message']=['type'=>'forward'];
                elseif($kind==='metadata_type')$meta['type']='callback';
                elseif($kind==='missing_clock')$meta=[];
                else$meta['_recorded_clock']['unix']++;
                $row['snapshot']['payload']['metadata_json']=json_encode($meta,JSON_THROW_ON_ERROR);
            }
        }
        unset($row);
        $p=ModeledConversionEarlyForecast::freeze(...$changed);
        $check('untrusted service content still breaks prediction continuity '.$kind,
            $p['semantic_prediction']['estimated_probability']===null&&$p['semantic_prediction']['current_request_anchor']===null);
    }
    $changed=modeledServiceReplyFixture('Служебный ответ',delay:86401);
    $p=ModeledConversionEarlyForecast::freeze(...[...$changed,null,strtotime($changed[2]['requested_at'])]);
    $check('service replies cannot renew meaningful customer interest beyond one day',
        $p['semantic_prediction']['estimated_probability']===null);
    $changed=modeledServiceReplyFixture('Купим только у вас');
    $changed[0]['rows']=array_values(array_filter($changed[0]['rows'],static fn(array $r):bool=>$r['journal_id']!=='1'));
    $changed[1]['profile']['observation_input']['evidence']=[];
    $p=ModeledConversionEarlyForecast::freeze(...$changed);
    $check('AI output alone cannot establish a customer request or probability',
        $p['semantic_prediction']['current_request_anchor']===null&&$p['semantic_prediction']['estimated_probability']===null
        &&$p['contextual_signals']['engagement']['customer_turns']===0);
    $handoffSummary=['summary'=>'Оплату вижу, бронируем только у вас.','from_tours'=>false,
        'manager_available'=>true,'within_working_hours'=>true];
    foreach([['manager_message','manager',['channel'=>'telegram','project_key'=>'anytour']],
        ['manager_taken','manager',[]],['manager_request','ai',$handoffSummary],
        ['manager_request_deferred','ai',$handoffSummary],['waiting_manager','customer',$handoffSummary],
        ['source_handling_choice','system',['choice'=>'manager','reason'=>'source_needs_complete']],
        ['manager_request','system',['source'=>'source_policy','manager_available'=>false,'within_working_hours'=>false]]]as[$type,$actor,$payload]){
        $p=ModeledConversionEarlyForecast::freeze(...modeledServiceEventFixture($type,$actor,$payload));
        $check('canonical service receipt preserves only the preceding customer request '.$type.' '.$actor,
            $p['semantic_prediction']['estimated_probability']===0.083333
            &&$p['semantic_prediction']['stage']==='concrete_request'
            &&$p['semantic_prediction']['outcome_observations']===[]
            &&$p['contextual_signals']['goal_counts']['agency_purchase_intent']===0
            &&$p['contextual_signals']['coverage']['prediction_source_continuity']['preserved_handoff_receipts']===1);
    }
    foreach(['other reason','handoff back','customer choice','extra keys','actor','edited','missing clock']as$kind){
        $parts=modeledServiceEventFixture('source_handling_choice','system',['choice'=>'manager','reason'=>'source_needs_complete']);
        foreach($parts[0]['rows']as&$row)if($row['journal_id']==='2'){
            if($kind==='edited')$row['source_version_no']=2;
            elseif($kind==='actor')$row['snapshot']['payload']['actor_type']='customer';
            else{
                $payload=json_decode($row['snapshot']['payload']['payload_json'],true,32,JSON_THROW_ON_ERROR);
                if($kind==='other reason')$payload['reason']='source_needs_first';
                elseif($kind==='handoff back'){$payload['choice']='ai';$payload['reason']='handoff_back';}
                elseif($kind==='customer choice')$payload['reason']='customer_choice';
                elseif($kind==='extra keys')$payload['customer_confirmed']=true;
                else unset($payload['_recorded_clock']);
                $row['snapshot']['payload']['payload_json']=json_encode($payload,JSON_THROW_ON_ERROR);
            }
        }
        unset($row);$p=ModeledConversionEarlyForecast::freeze(...$parts);
        $check('source completion continuity rejects '.$kind,
            $p['semantic_prediction']['estimated_probability']===null&&$p['semantic_prediction']['current_request_anchor']===null
            &&$p['contextual_signals']['coverage']['prediction_source_continuity']['preserved_handoff_receipts']===0);
    }
    foreach(['edited','scope','source_id','role','event_type','channel','project','extra_payload','missing_clock','wrong_clock']as$kind){
        $parts=modeledServiceEventFixture();
        foreach($parts[0]['rows']as&$row)if($row['journal_id']==='2'){
            if($kind==='edited')$row['source_version_no']=2;
            elseif($kind==='scope')$row['snapshot']['customer_key']='99';
            elseif($kind==='source_id')$row['snapshot']['source_id']='99';
            elseif($kind==='role')$row['snapshot']['payload']['actor_type']='customer';
            elseif($kind==='event_type')$row['snapshot']['payload']['event_type']='manager_message_edited';
            else{
                $payload=json_decode($row['snapshot']['payload']['payload_json'],true,32,JSON_THROW_ON_ERROR);
                if($kind==='channel')$payload['channel']='max';
                elseif($kind==='project')$payload['project_key']='anex';
                elseif($kind==='extra_payload')$payload['arbitrary']='unknown';
                elseif($kind==='missing_clock')unset($payload['_recorded_clock']);
                else$payload['_recorded_clock']['unix']++;
                $row['snapshot']['payload']['payload_json']=json_encode($payload,JSON_THROW_ON_ERROR);
            }
        }
        unset($row);
        $p=ModeledConversionEarlyForecast::freeze(...$parts);
        $check('untrusted service receipt remains a prediction barrier '.$kind,
            $p['semantic_prediction']['estimated_probability']===null
            &&$p['contextual_signals']['coverage']['prediction_source_continuity']['unavailable_event_barriers']===1);
    }
    $parts=modeledServiceEventFixture(delay:86401);
    $p=ModeledConversionEarlyForecast::freeze(...[...$parts,null,strtotime($parts[2]['requested_at'])]);
    $check('handoff receipts cannot renew day-old customer meaning',$p['semantic_prediction']['estimated_probability']===null);
    $parts=modeledServiceEventFixture();$parts[0]['rows']=array_values(array_filter($parts[0]['rows'],static fn(array $r):bool=>$r['journal_id']!=='1'));
    $parts[1]['profile']['observation_input']['evidence']=[];
    $p=ModeledConversionEarlyForecast::freeze(...$parts);
    $check('service receipt without a customer request cannot create probability',$p['semantic_prediction']['estimated_probability']===null);
    $parts=modeledServiceEventFixture(after:[['text'=>'Да']]);
    $p=ModeledConversionEarlyForecast::freeze(...$parts);
    $check('bare yes after service receipt cannot create agency readiness',
        $p['semantic_prediction']['estimated_probability']===0.083333
        &&$p['contextual_signals']['goal_counts']['agency_purchase_intent']===0);
    $priceReply='Fixture Beach A дорого, найдите дешевле с таким же пляжем';
    $parts=modeledOfferFixture($priceReply);
    $p=ModeledConversionEarlyForecast::freeze(...$parts);$quality=$p['early_forecast']['early_quality'];
    $check('explicit named-offer price alternative binds request delivery and text without claiming purchase',
        $quality['state']==='specific_options_discussion'
        &&$quality['request_offer_links'][0]['source_refs']===['journal:1','journal:2','journal:3']
        &&$quality['specific_option_discussions'][0]['source_refs']===['journal:1','journal:2','journal:3','journal:4']
        &&$quality['specific_option_discussions'][0]['reaction']==='price_alternative_request'
        &&$quality['specific_option_discussions'][0]['search_continuation']==='explicit_request'
        &&$quality['specific_option_discussions'][0]['available_at']==='2026-10-26T08:07:11Z'
        &&$quality['trip_status']==='unknown'&&!$quality['export_allowed']&&!$quality['evaluation_eligible']
        &&$p['contextual_signals']['goal_counts']['deferral']===0
        &&$p['contextual_signals']['goal_counts']['payment_self_report']===0);
    $check('reaction projection stores grounds but no hotel text native message ID or token',
        !str_contains(json_encode($quality),'Fixture Beach A')
        &&!str_contains(json_encode($quality),'synthetic-native-mid')
        &&!str_contains(json_encode($quality),str_repeat('a',64)));
    foreach(['preparation'=>[2=>2678400,3=>2678400,4=>2678400],
        'delivery'=>[3=>2678400,4=>2678400],'reaction'=>[4=>2678400]]as$where=>$deltas){
        $changed=modeledOfferMoveTimes($parts,$deltas);
        $p=ModeledConversionEarlyForecast::freeze(...[...$changed,null,strtotime($changed[2]['requested_at'])]);
        $q=$p['early_forecast']['early_quality'];
        $check('canonical long gap ending at '.$where.' cannot promote the old request',
            $q['specific_option_discussions']===[]&&$q['state']!=='specific_options_discussion'
            &&($where==='reaction'||$q['request_offer_links']===[])
            &&$p['contextual_signals']['flags']['long_observation_gap']===true);
    }
    $changed=modeledOfferMoveTimes($parts,[1=>2678400,2=>2678400,3=>2678400,4=>2678400]);
    $old=modeledEarlyFixture([['text'=>'Подберите тур в Турцию']]);
    $oldRow=$old[0]['rows'][0];$oldRow['journal_id']=$oldRow['source_id']=$oldRow['snapshot']['source_id']='5';
    $changed[0]['rows'][]=$oldRow;$oldEvidence=$old[1]['profile']['observation_input']['evidence'][0];
    $oldEvidence['id']='message:journal:5';$oldEvidence['references'][0]['id']='journal:5';
    $changed[1]['profile']['observation_input']['evidence'][]=$oldEvidence;
    foreach([1,2]as$i)$changed[$i]['journal_cursor']=$changed[$i]['source_fence_journal_id']='5';
    $p=ModeledConversionEarlyForecast::freeze(...[...$changed,null,strtotime($changed[2]['requested_at'])]);
    $q=$p['early_forecast']['early_quality'];
    $check('fresh substantive request after a canonical gap anchors a later delivered offer',
        $q['state']==='specific_options_discussion'
        &&$q['request_offer_links'][0]['source_refs']===['journal:1','journal:2','journal:3']
        &&$q['specific_option_discussions'][0]['source_refs']===['journal:1','journal:2','journal:3','journal:4']
        &&$q['specific_option_discussions'][0]['current_candidate']);
    $changed=modeledOfferMoveTimes($parts,[2=>2591990,3=>2591990,4=>2591990]);
    $p=ModeledConversionEarlyForecast::freeze(...[...$changed,null,strtotime($changed[2]['requested_at'])]);
    $check('exact thirty-day receipt gap preserves the existing strict canonical threshold',
        $p['early_forecast']['early_quality']['state']==='specific_options_discussion');
    foreach(['Да','Fixture Beach A','Fixture Beach A дорого','Дорого, найдите дешевле с таким же пляжем',
        'Fixture Other дорого, найдите дешевле','Fixture Beach A дорога, найдите дешевле',
        'Fixture Beach A дорого, Fixture Other хороший; найдите дешевле',
        'Если Fixture Beach A дорого, найдите дешевле','В прошлом году Fixture Beach A дорого, найдите дешевле',
        'Мне сказали: Fixture Beach A дорого, найдите дешевле']as$text){
        $p=ModeledConversionEarlyForecast::freeze(...modeledOfferFixture($text));
        $check('unqualified or ungrounded reaction stays unlinked '.hash('sha256',$text),
            $p['early_forecast']['early_quality']['specific_option_discussions']===[]
            &&$p['early_forecast']['early_quality']['state']!=='specific_options_discussion');
    }
    foreach(['missing_delivery','wrong_chat','wrong_actor','edited','scope','snapshot','future_receipt','missing_request',
        'invalid_token','wrong_receipt_clock']as$kind){
        $changed=$parts;
        if($kind==='missing_delivery')$changed[1]['offer_journey']['offers'][0]['delivery']=null;
        elseif($kind==='snapshot')$changed[1]['offer_journey']['offers'][0]['snapshot']['amount']='1';
        elseif($kind==='future_receipt')$changed[1]['offer_journey']['offers'][0]['delivery']['available_at']='2099-01-01T00:00:00Z';
        elseif($kind==='missing_request')$changed=modeledOfferFixture($priceReply,[],'Здравствуйте');
        else foreach($changed[0]['rows']as&$row)if($row['journal_id']===($kind==='invalid_token'?'2':'3')){
            if($kind==='wrong_actor')$row['snapshot']['payload']['actor_type']='customer';
            elseif($kind==='edited')$row['source_version_no']=2;
            elseif($kind==='scope')$row['snapshot']['customer_key']='8';
            else{$data=json_decode($row['snapshot']['payload']['payload_json'],true);
                if($kind==='invalid_token')$data['token_hash']='invalid';
                elseif($kind==='wrong_receipt_clock')$data['_recorded_clock']['unix']++;
                else$data['native_chat_id']='8';
                $row['snapshot']['payload']['payload_json']=json_encode($data);}
        }
        unset($row);
        $p=ModeledConversionEarlyForecast::freeze(...$changed);
        $check('incomplete or changed offer chain cannot establish discussion '.$kind,
            $p['early_forecast']['early_quality']['specific_option_discussions']===[]);
    }
    foreach([['text'=>'Новая поездка, теперь хочу поехать в Египет'],
        ['text'=>'unavailable','admitted'=>false],['text'=>'unknown clock','admitted'=>false,'clock'=>false]]as$i=>$middle){
        $p=ModeledConversionEarlyForecast::freeze(...modeledOfferFixture($priceReply,[$middle]));
        $check('new candidate or omitted content prevents crossing delivery reaction linkage '.$i,
            $p['early_forecast']['early_quality']['specific_option_discussions']===[]);
    }
    $p=ModeledConversionEarlyForecast::freeze(...modeledOfferFixture($priceReply,[],
        'Подберите тур в Турцию',[['text'=>'Новая поездка, теперь хочу поехать в Египет']]));
    $check('earlier discussion is retained as history but cannot promote a later request',
        count($p['early_forecast']['early_quality']['specific_option_discussions'])===1
        &&!$p['early_forecast']['early_quality']['specific_option_discussions'][0]['current_candidate']
        &&$p['early_forecast']['early_quality']['state']==='substantive_request');
    $changed=$parts;$changed[0]['access_denied']=true;$changed[1]['access_status']='denied';
    $p=ModeledConversionEarlyForecast::freeze(...$changed);
    $check('denied scope suppresses both request offer links and textual discussion',
        $p['early_forecast']['early_quality']['request_offer_links']===[]
        &&$p['early_forecast']['early_quality']['specific_option_discussions']===[]);
    $changed=$parts;
    foreach($changed[1]['profile']['observation_input']['evidence']as&$e)
        if($e['references'][0]['id']==='journal:4')$e['kind']='manager_message';
    unset($e);$p=ModeledConversionEarlyForecast::freeze(...$changed);
    $check('manager price-alternative statement is not a customer discussion',
        $p['early_forecast']['early_quality']['specific_option_discussions']===[]);
    foreach([15,20]as$offset){
        $changed=$parts;$at=1793002000+$offset;
        foreach($changed[0]['rows']as&$row)if($row['journal_id']==='4'){
            $row['snapshot']['source_created_at_unix']=$at;$row['observed_at_unix']=$at+1;
        }
        unset($row);
        foreach($changed[1]['profile']['observation_input']['evidence']as&$e)if($e['references'][0]['id']==='journal:4'){
            $e['at']=$e['references'][0]['at']=gmdate('Y-m-d\\TH:i:s\\Z',$at);
            $e['available_at']=$e['references'][0]['available_at']=gmdate('Y-m-d\\TH:i:s\\Z',$at+1);
        }
        unset($e);$p=ModeledConversionEarlyForecast::freeze(...$changed);
        $check('reaction before delivery or at an ambiguous same-second order stays unlinked '.$offset,
            $p['early_forecast']['early_quality']['specific_option_discussions']===[]);
    }
    $changed=$parts;
    foreach($changed[0]['rows']as&$row)if($row['journal_id']==='3')$row['observed_at_unix']=1793002100;
    unset($row);
    $changed[1]['offer_journey']['offers'][0]['delivery']['available_at']='2026-10-26T08:08:20Z';
    $p=ModeledConversionEarlyForecast::freeze(...$changed);
    $check('late actual receipt availability is retained instead of backdating to the customer reply',
        $p['early_forecast']['early_quality']['specific_option_discussions'][0]['available_at']==='2026-10-26T08:08:20Z');
    $changed=$parts;$extra=$changed[1]['offer_journey']['offers'][0];
    foreach([2=>6,3=>7]as$old=>$new){
        foreach($parts[0]['rows']as$row)if($row['journal_id']===(string)$old){$copy=$row;break;}
        $copy['journal_id']=$copy['source_id']=$copy['snapshot']['source_id']=(string)$new;
        $copy['snapshot']['source_created_at_unix']++;$copy['observed_at_unix']++;
        $data=json_decode($copy['snapshot']['payload']['payload_json'],true);
        $data['_recorded_clock']['unix']++;
        if($old===2)$data['snapshot']['amount']='180000';else$data['offer_id']=6;
        $copy['snapshot']['payload']['payload_json']=json_encode($data);
        $changed[0]['rows'][]=$copy;
        $which=$old===2?'prepared':'delivery';
        $extra[$which]=['journal_id'=>(string)$new,'source_id'=>(string)$new,'source_version_no'=>1,
            'recorded_at'=>gmdate('Y-m-d\\TH:i:s\\Z',$copy['snapshot']['source_created_at_unix']),
            'available_at'=>gmdate('Y-m-d\\TH:i:s\\Z',$copy['observed_at_unix'])];
    }
    $extra['snapshot']['amount']='180000';$changed[1]['offer_journey']['offers'][]=$extra;
    foreach([1,2]as$i){$changed[$i]['journal_cursor']='7';$changed[$i]['source_fence_journal_id']='7';}
    $p=ModeledConversionEarlyForecast::freeze(...$changed);
    $check('same named hotel across two delivered offers is ambiguous rather than arbitrarily attributed',
        count($p['early_forecast']['early_quality']['request_offer_links'])===2
        &&$p['early_forecast']['early_quality']['specific_option_discussions']===[]
        &&$p['early_forecast']['early_quality']['linking_omissions']['ambiguous_named_offer']===1);
    $check('new prefix freezes an initial ordinal assessment with no invented probability or money',
        $f['snapshot_kind']==='initial_observation'&&$f['status']==='early_assessment'
        &&$f['purchase_anywhere']['readiness_band']==='interest'&&$f['purchase_anywhere']['probability']===null
        &&$f['purchase_with_us']['probability']===null&&$f['expected_value_rub']===null
        &&!$f['export_allowed']&&!$f['evaluation_eligible']&&$f['coverage']['trip_status']==='unknown'
        &&strtotime($f['horizon_end_at'])-strtotime($f['prediction_at'])===2592000);
    $parts=modeledEarlyFixture([['text'=>'Давайте бронировать этот тур']]);
    $update=ModeledConversionEarlyForecast::freeze(...[...$parts,'1']);
    $check('subsequent prefix retains the first immutable cursor and explicit update identity',
        $update['early_forecast']['snapshot_kind']==='updated_observation'
        &&$update['early_forecast']['first_snapshot_journal_cursor']==='1'
        &&$update['early_forecast']['purchase_with_us']['readiness_band']==='intent');
    $p=modeledEarlyRun([['role'=>'manager','text'=>'Бронируем тур?'],['text'=>'Да']]);
    $check('canonical ordinary reply can use the preceding admitted booking question',
        $p['contextual_signals']['goal_counts']['agency_purchase_intent']===1
        &&$p['contextual_signals']['engagement']['median_reply_seconds']===10);
    foreach(['callback','forwarded statement','unknown role','empty turn']as$kind){
        $p=modeledEarlyRun([['role'=>'manager','text'=>'Бронируем тур?'],['text'=>'Давайте бронировать','admitted'=>false],['text'=>'Да']]);
        $check('omitted '.$kind.' is a barrier and cannot be restored by raw text',
            $p['contextual_signals']['goal_counts']['agency_purchase_intent']===0
            &&$p['contextual_signals']['goal_counts']['general_purchase_intent']===0
            &&$p['contextual_signals']['engagement']['observed_customer_replies']===0);
    }
    $p=modeledEarlyRun([['role'=>'manager','text'=>'Бронируем тур?'],['text'=>'unknown','admitted'=>false,'clock'=>false],['text'=>'Да']]);
    $check('an unplaceable source clock prevents all contextual linking but retains direct signals',
        $p['contextual_signals']['coverage']['context_linking_disabled']
        &&$p['contextual_signals']['goal_counts']['agency_purchase_intent']===0);
    $p=modeledEarlyRun([['role'=>'manager','text'=>'Бронируем тур?'],['text'=>str_repeat('😀',9000)],['text'=>'Да']]);
    $check('valid canonical Unicode message above semantic byte limit becomes a barrier without aborting',
        ($p['contextual_signals']['coverage']['semantic_omissions']['text_too_large']??0)===1
        &&$p['contextual_signals']['goal_counts']['agency_purchase_intent']===0
        &&$p['contextual_signals']['flags']['semantic_text_too_large']===true);
    $p=modeledEarlyRun([['role'=>'manager','text'=>'Бронируем тур?'],['text'=>str_repeat('http://a.b ',1000)],['text'=>'Да']]);
    $check('redaction growth above semantic byte limit also becomes an explicit barrier',
        ($p['contextual_signals']['coverage']['semantic_omissions']['text_too_large']??0)===1
        &&$p['contextual_signals']['goal_counts']['agency_purchase_intent']===0);
    $p=modeledEarlyRun([['text'=>'Подберите тур'],['role'=>'manager','text'=>'Ссылка на оплату https://example.test/pay']]);
    $check('a manager payment link alone is not a payment or observed purchase',
        $p['contextual_signals']['goal_counts']['payment_self_report']===0
        &&$p['contextual_signals']['goal_counts']['manager_payment_ack']===0
        &&$p['early_forecast']['status']==='early_assessment');
    foreach([['customer','Оплатил тур'],['manager','Оплату вижу'],['manager','Бронь подтверждена']]as[$role,$text]){
        $p=modeledEarlyRun([['text'=>'Подберите тур'],['role'=>$role,'text'=>$text]]);
        $check('already observed '.$role.' outcome cannot become a successful early forecast',
            $p['early_forecast']['status']==='target_already_observed'
            &&$p['early_forecast']['purchase_anywhere']['readiness_band']==='not_assessed');
    }
    $p=modeledEarlyRun([['text'=>'Давайте бронировать этот тур'],['text'=>'Пока подумаем и обсудим с мужем']]);
    $check('explicit deferral prevents monotonic readiness despite earlier intent',
        $p['early_forecast']['purchase_with_us']['readiness_band']==='deferred'
        &&$p['early_forecast']['current_readiness_status']==='unknown_after_contrary_signal'
        &&$p['early_forecast']['early_quality']['state']==='unknown'
        &&in_array('deferral',$p['early_forecast']['contrary_goal_ids'],true));
    $parts=modeledEarlyFixture([['text'=>'Подберите тур в Турцию']]);
    $subject=$parts[0]['subject'];$at=1793002010;
    foreach(['tour_offer_prepared','tour_offer_delivered','tour_offer_liked']as$i=>$kind){
        $id=(string)($i+2);
        $parts[0]['rows'][]=['journal_id'=>$id,'source_kind'=>'event','source_id'=>$id,'source_version_no'=>1,
            'observed_at_unix'=>$at+$i*10+1,'snapshot'=>$subject+['source_kind'=>'event','source_id'=>$id,
                'source_status'=>'present','payload_status'=>'copied','source_created_at_unix'=>$at+$i*10,
                'source_timestamp_basis'=>'database_session_timezone_to_unix','payload'=>['event_type'=>$kind]]];
    }
    $refs=[];
    foreach(['prepared','delivery','reaction']as$i=>$kind)$refs[$kind]=['journal_id'=>(string)($i+2),
        'available_at'=>gmdate('Y-m-d\\TH:i:s\\Z',$at+$i*10+1)];
    $parts[1]['offer_journey']=['version'=>'admitted_offer_journey_v1','offers'=>[
        $refs+['state'=>'liked','customer_response'=>'explicit_offer_preference','snapshot'=>['is_demo'=>false],
            'available_at'=>$refs['reaction']['available_at']]]];
    foreach([1,2]as$i){$parts[$i]['journal_cursor']='4';$parts[$i]['source_fence_journal_id']='4';}
    $p=ModeledConversionEarlyForecast::freeze(...$parts);
    $check('joined saved offer preference retains exact references without promoting an unresolved trip',
        $p['early_forecast']['early_quality']['specific_offer_preferences']===[[
            'source_refs'=>['journal:2','journal:3','journal:4'],'available_at'=>$refs['reaction']['available_at']]]
        &&$p['early_forecast']['early_quality']['state']==='substantive_request'
        &&$p['early_forecast']['early_quality']['discussion_status']==='offer_preference_observed_episode_unverified'
        &&!$p['early_forecast']['early_quality']['export_allowed']);
    $changed=$parts;$changed[1]['offer_journey']['offers'][0]['available_at']='2099-01-01T00:00:00Z';
    $p=ModeledConversionEarlyForecast::freeze(...$changed);
    $check('a future offer preference cannot leak into an earlier frozen quality candidate',
        $p['early_forecast']['early_quality']['specific_offer_preferences']===[]);
    $changed=$parts;$changed[1]['offer_journey']['offers'][0]['reaction']['journal_id']='5';
    $p=ModeledConversionEarlyForecast::freeze(...$changed);
    $check('a preference outside the admitted journal prefix cannot be projected',
        $p['early_forecast']['early_quality']['specific_offer_preferences']===[]);
    $changed=$parts;$changed[0]['access_denied']=true;$changed[1]['access_status']='denied';
    $p=ModeledConversionEarlyForecast::freeze(...$changed);
    $check('denied scope suppresses both the early quality and retained offer preference',
        $p['early_forecast']['early_quality']['state']==='unknown'
        &&$p['early_forecast']['early_quality']['specific_offer_preferences']===[]);
    $p=modeledEarlyRun([['text'=>'Давайте бронировать этот тур'],['text'=>'Купили в другом агентстве']]);
    $check('another seller purchase excludes an early assessment and remains separate evidence',
        $p['early_forecast']['status']==='target_already_observed'
        &&$p['contextual_signals']['goal_counts']['purchased_elsewhere']===1);
    $parts=modeledEarlyFixture([['text'=>'Подберите тур'],['text'=>'Давайте бронировать этот тур']]);
    $forward=ModeledConversionEarlyForecast::freeze(...[...$parts,null,1793004000]);$parts[0]['rows']=array_reverse($parts[0]['rows']);
    $parts[0]['subject']=array_reverse($parts[0]['subject'],true);
    $check('input collection order cannot change the deterministic chronological packet',
        $forward===ModeledConversionEarlyForecast::freeze(...[...$parts,null,1793004000]));
    $parts=modeledEarlyFixture([['text'=>'Оплатил тур']]);$parts[0]['access_denied']=true;$parts[1]['access_status']='denied';
    $p=ModeledConversionEarlyForecast::freeze(...$parts);
    $check('denied scope yields no events even when a prior wrapper still has evidence',
        $p['early_forecast']['status']==='access_denied'&&$p['contextual_signals']['events']===[]);
    $parts=modeledEarlyFixture([['text'=>'Давайте бронировать этот тур']]);
    $parts[1]['profile']['observation_input']['evidence'][0]['references'][0]['available_at']='2099-01-01T00:00:00Z';
    try{ModeledConversionEarlyForecast::freeze(...$parts);$ok=false;}catch(RuntimeException $e){$ok=str_starts_with($e->getMessage(),'modeled_early_forecast_');}
    $check('future or changed canonical reference is rejected before persistence',$ok);
    $parts=modeledEarlyFixture([['text'=>'Давайте бронировать этот тур']]);$parts[0]['rows'][0]['snapshot']['customer_key']='8';
    try{ModeledConversionEarlyForecast::freeze(...$parts);$ok=false;}catch(RuntimeException $e){$ok=$e->getMessage()==='modeled_early_forecast_admitted_row';}
    $check('scope substitution cannot reuse an admitted message reference',$ok);
    $p=modeledEarlyRun([['text'=>'Подберите тур. Телефон +7 900 123-45-67, test@example.test, @privatehandle']]);
    $json=json_encode($p,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
    $check('derived signal packet persists references and counters without customer text',
        !str_contains($json,'123-45-67')&&!str_contains($json,'test@example.test')&&!str_contains($json,'privatehandle')
        &&str_contains($json,'journal:1')&&!str_contains($json,'archive_message:'));
    $receipt=ModeledConversionEarlyForecast::accumulate(ModeledConversionEarlyForecast::emptyReceipt(),$p);
    $check('aggregate receipt counts snapshots rather than claiming unique conversions',
        $receipt['snapshots']===1&&$receipt['initial_observations']===1&&$receipt['early_assessments']===1
        &&!str_contains(json_encode($receipt),'journal:')&&!str_contains(json_encode($receipt),'customer_key'));
}

require_once dirname(__DIR__).'/services/ModeledConversionAssignedValue.php';

function modeledAssignedValueAssertions(callable $check):void
{
    $now=1793004000;
    $member=['record_id'=>'10','external_user_id'=>'700','source_id'=>'20','state'=>'subscribed',
        'subscribed_at_unix'=>$now-3600,'retention_checked_at_unix'=>null,'retention_record_id'=>null];
    $v=ModeledConversionAssignedValue::member($member,$now);
    $check('subscriber without any messages receives 50', $v['known_subtotal_rub']===50);
    $check('elapsed 30 minutes does not manufacture retention', $v['stages']['retention_30m']['status']==='unknown');
    $member['retention_checked_at_unix']=$now-1800;$member['retention_record_id']='11';
    $v=ModeledConversionAssignedValue::member($member,$now);
    $check('actual period-bound observed check yields 75', $v['known_subtotal_rub']===75);
    $repeat=ModeledConversionAssignedValue::member($member,$now);
    $check('retry is the same current value, not another accrual', $repeat===$v);
    $rejoin=$member;$rejoin['record_id']='12';
    $check('new subscription row does not mint another value scope',ModeledConversionAssignedValue::member($rejoin,$now)['value_scope']===$v['value_scope']);
    $bad=$member;$bad['retention_checked_at_unix']=$now+1;
    $check('future observed check cannot award retention',ModeledConversionAssignedValue::member($bad,$now)['known_subtotal_rub']===50);
    $bad['retention_checked_at_unix']=$member['subscribed_at_unix']+1799;
    $check('1799-second check cannot award retention',ModeledConversionAssignedValue::member($bad,$now)['known_subtotal_rub']===50);
    $greeting=modeledEarlyFixture([['text'=>'Здравствуйте']]);
    foreach($greeting[0]['rows']as&$r){$r['snapshot']['payload']['direction']='inbound';$r['snapshot']['payload']['sender_type']='customer';}unset($r);
    $greetingPacket=$greeting[1]+ModeledConversionEarlyForecast::freeze(...$greeting);
    $check('a real text greeting is dialogue without a concrete request',ModeledConversionAssignedValue::profile($greetingPacket,$greeting[0])['known_subtotal_rub']===50);
    $command=modeledEarlyFixture([['text'=>'/start']]);
    foreach($command[0]['rows']as&$r){$r['snapshot']['payload']['direction']='inbound';$r['snapshot']['payload']['sender_type']='customer';}unset($r);
    $commandPacket=$command[1]+ModeledConversionEarlyForecast::freeze(...$command);
    $check('a start command is not dialogue value',ModeledConversionAssignedValue::profile($commandPacket,$command[0])['known_subtotal_rub']===0);
    $parts=modeledOfferFixture('Fixture Beach A дорого, найдите дешевле с таким же пляжем');
    $packet=ModeledConversionEarlyForecast::freeze(...$parts);$wrapper=$parts[1]+$packet;
    $profile=ModeledConversionAssignedValue::profile($wrapper);
    $check('actual canonical request and discussion project 200 without membership', $profile['known_subtotal_rub']===200);
    $full=ModeledConversionAssignedValue::merge($v,$profile);
    $check('five configured stages sum to 275', $full['known_subtotal_rub']===275);
    $check('multiple current profile revisions are not summed',ModeledConversionAssignedValue::merge($full,$profile)['known_subtotal_rub']===275);
    $check('extra discussion weight remains disabled',$full['discussion_extra']['enabled']===false);
    $check('business weights do not enable advertising export',!$full['export_allowed']&&$full['conversion_uploads']===0);
    $check('reaction remains a price-change request, not a payment', $full['reaction_type']==='price_alternative_request');
    $check('existing frozen probability/value remain null',$packet['early_forecast']['expected_value_rub']===null&&$packet['early_forecast']['purchase_with_us']['probability']===null);
    $parts=modeledOfferFixture('Спасибо');$w=$parts[1]+ModeledConversionEarlyForecast::freeze(...$parts);
    $check('unlinked thanks cannot receive offer-reaction credit', ModeledConversionAssignedValue::profile($w)['stages']['offer_reply']['status']==='unknown');
    $wrapper['access_status']='scope_excluded';
    $check('excluded source awards nothing and stays partial',ModeledConversionAssignedValue::profile($wrapper)['known_subtotal_rub']===0&&ModeledConversionAssignedValue::profile($wrapper)['completeness']==='partial');
    $wrapper['access_status']='allowed';$wrapper['early_forecast']['early_quality']['specific_option_discussions'][0]['available_at']='2099-01-01T00:00:00Z';
    $check('late reaction is not backdated',ModeledConversionAssignedValue::profile($wrapper)['stages']['offer_reply']['status']==='unknown');
    require_once dirname(__DIR__).'/services/ModeledConversionValueRegistry.php';
    $pdo=new PDO('sqlite::memory:');$pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE conversations(id INTEGER,project_key TEXT,channel TEXT,is_test INTEGER,customer_id TEXT,customer_channel_id INTEGER,external_chat_id TEXT)');
    $pdo->exec('CREATE TABLE customer_channels(id INTEGER,customer_id TEXT,project_key TEXT,channel TEXT,external_user_id TEXT)');
    $pdo->exec('CREATE TABLE modeled_conversion_profile_versions(id INTEGER,project_key TEXT,platform TEXT,customer_key TEXT,conversation_id TEXT,observed_at_unix INTEGER,profile_json TEXT)');
    $registry=new ModeledConversionValueRegistry($pdo);
    $member['attribution']=['status'=>'unknown'];
    $page=['members'=>[$member],'observed_at_unix'=>$now,'has_more'=>false,'next_after'=>'10','coverage'=>'fixture'];
    $rows=$registry->members($page);
    $check('registry includes subscriber with no conversation at all',count($rows['rows'])===1&&$rows['rows'][0]['known_subtotal_rub']===75&&$rows['rows'][0]['profile_binding']==='no_dialogue');
    $pdo->exec("INSERT INTO customer_channels VALUES(7,'7','anytour','max','700')");
    $pdo->exec("INSERT INTO conversations VALUES(9,'anytour','max',0,'7',7,'-700')");
    $q=$pdo->prepare('INSERT INTO modeled_conversion_profile_versions VALUES(?,?,?,?,?,?,?)');
    $q->execute([1,'anytour','telegram','7','9',$now-1000,json_encode($parts[1]+ModeledConversionEarlyForecast::freeze(...$parts))]);
    $check('registry never merges a Telegram profile into a MAX member',$registry->members($page)['rows'][0]['known_subtotal_rub']===75);
    $proof=modeledOfferFixture('Fixture Beach A дорого, найдите дешевле с таким же пляжем');
    $proof=json_decode(str_replace(['"telegram"'],['"max"'],json_encode($proof)),true);
    foreach($proof[0]['rows']as&$r)if($r['source_kind']==='event'){
        $d=json_decode($r['snapshot']['payload']['payload_json'],true);
        if(isset($d['binding']))$d['binding']=['project_key'=>'anytour','channel'=>'max','external_chat_id'=>'-700','external_user_id'=>'700'];
        if(isset($d['native_chat_id']))$d['native_chat_id']='-700';
        $r['snapshot']['payload']['payload_json']=json_encode($d);
    }unset($r);
    $proofWrapper=$proof[1]+ModeledConversionEarlyForecast::freeze(...$proof);
    $pdo->prepare('INSERT INTO modeled_conversion_profile_versions VALUES(?,?,?,?,?,?,?)')->execute([2,'anytour','max','7','9',$now-500,json_encode($proofWrapper)]);
    $check('one exact bound current MAX profile completes the same member at 275',$registry->members($page)['rows'][0]['known_subtotal_rub']===275);
    $pdo->exec("UPDATE modeled_conversion_profile_versions SET customer_key='8' WHERE id=2");
    $check('customer rebinding cannot reuse the old profile awards',$registry->members($page)['rows'][0]['known_subtotal_rub']===75);
    $check('current registry does not reuse a profile after channel rebinding',count($registry->profiles('0',$now)['rows'])===0);
    $pdo->exec("UPDATE conversations SET channel='telegram' WHERE id=9");
    $pdo->exec("UPDATE customer_channels SET channel='telegram' WHERE id=7");
    $check('dialogue page is a usable current value projection',count($registry->profiles('0',$now)['rows'])===1);
    $check('registry reads do not add award or profile rows',(int)$pdo->query('SELECT COUNT(*) FROM modeled_conversion_profile_versions')->fetchColumn()===2);
}


/** Synthetic complete wizard, including the existing applied-input receipts. */
function modeledCompleteQuestionnaireFixture(string $nights='На 8 – 10',string $navigation='g1_1234abcd_show_tours'):array
{
    $seq=[
        ['q'=>'Из какого города планируете вылет?'],['a'=>'Казань','field'=>'city'],
        ['q'=>'Куда хотите поехать?'],['a'=>'Малайзия','field'=>'country'],
        ['q'=>'Сколько будет взрослых туристов?'],['a'=>'2','field'=>'adults'],
        ['q'=>'Будут дети? Если да — сколько?'],['a'=>'Нет','field'=>'children'],
        ['q'=>'На сколько ночей планируете поездку?'],['a'=>$nights,'field'=>'nights'],
        ['navigation'=>$navigation],['q'=>'Поиск по вашим параметрам готов.'],
    ];
    $messages=[];$shape=[];
    foreach($seq as$item){
        $messages[]=['text'=>$item['q']??$item['a']??$item['navigation'],
            'role'=>isset($item['q'])?'manager':'customer','admitted'=>isset($item['a'])];
        $shape[count($messages)]=$item;
        if(isset($item['a'])){$messages[]=['text'=>'synthetic applied receipt','admitted'=>false];$shape[count($messages)]=['receipt'=>$item,'input'=>(string)(count($messages)-1)];}
    }
    $parts=modeledEarlyFixture($messages);$bindings=[];
    foreach($parts[0]['rows']as&$row){
        $id=(int)$row['journal_id'];$item=$shape[$id];$at=$row['snapshot']['source_created_at_unix'];
        $row['snapshot']['source_timestamp_basis']='canonical_recording_unix_v1';
        if(isset($item['receipt'])){
            $row['source_kind']=$row['snapshot']['source_kind']='event';
            $data=['version'=>1,'origin'=>'existing_wizard_step_application','input_message_id'=>$item['input'],
                'input_kind'=>'message','input_text_sha256'=>hash('sha256',$item['receipt']['a']),
                'field'=>$item['receipt']['field'],'storage_value'=>$item['receipt']['a']];
            $row['snapshot']['payload']=['event_type'=>'wizard_value_applied','actor_type'=>'system',
                'payload_json'=>json_encode(ConversationRecordClock::stamp($data,$at),JSON_THROW_ON_ERROR)];
            $bindings[]=['receipt_ref'=>'journal:'.$id,'input_ref'=>'journal:'.$item['input']];
        }else{
            $row['snapshot']['payload']=['direction'=>isset($item['q'])?'outbound':'inbound',
                'sender_type'=>isset($item['q'])?'ai':'customer','text'=>$item['q']??$item['a']??$item['navigation'],
                'metadata_json'=>json_encode(ConversationRecordClock::stamp(['type'=>isset($item['navigation'])?'callback':'message'],$at),JSON_THROW_ON_ERROR)];
        }
    }unset($row);
    $parts[1]['wizard_applications']=['version'=>'admitted_wizard_applications_v1','receipts'=>$bindings];
    return $parts;
}
function modeledCompleteQuestionnaireAssertions(callable $check):void
{
    foreach(['На 8 – 10','8-10','на 8 — 10 ночей','10']as$nights){
        $parts=modeledCompleteQuestionnaireFixture($nights);$before=json_encode($parts,JSON_THROW_ON_ERROR);
        $packet=ModeledConversionEarlyForecast::freeze(...$parts);$p=$packet['semantic_prediction'];
        $check('complete literal questionnaire retains its request through normal search navigation '.$nights,
            $p['status']==='predicted'&&$p['stage']==='concrete_request'
            &&$p['features']['criteria_families']===['dates','destination','party']
            &&$p['features']['meaningful_customer_turns']===0&&$p['estimated_probability']===0.083333
            &&$p['outcome_observations']===[]&&$p['current_customer_turn_count']===5
            &&json_encode($parts,JSON_THROW_ON_ERROR)===$before);
        $check('questionnaire and navigation do not infer agency choice or payment '.$nights,
            $packet['contextual_signals']['goal_counts']['agency_purchase_intent']===0
            &&$packet['contextual_signals']['goal_counts']['payment_self_report']===0);
    }
    foreach(['show_tours','g1_1234abcd_show_tours']as$nav){
        $parts=modeledCompleteQuestionnaireFixture('10',$nav);
        $check('both actual search payload formats preserve only the current request '.$nav,
            ModeledConversionEarlyForecast::freeze(...$parts)['semantic_prediction']['stage']==='concrete_request');
    }
    foreach(['unknown_callback','restart','show_tours_extra','g1_BADTOKEN_show_tours']as$nav){
        $parts=modeledCompleteQuestionnaireFixture('10',$nav);
        $check('unknown or new-trip navigation still breaks context '.$nav,
            ModeledConversionEarlyForecast::freeze(...$parts)['semantic_prediction']['status']==='insufficient_context');
    }
    foreach(['source_revision','scope','sender','clock','forward','not_callback']as$kind){
        $parts=modeledCompleteQuestionnaireFixture();
        foreach($parts[0]['rows']as&$row)if(($row['snapshot']['payload']['text']??null)==='g1_1234abcd_show_tours'){
            if($kind==='source_revision')$row['source_version_no']=2;
            elseif($kind==='scope')$row['snapshot']['customer_key']='99';
            elseif($kind==='sender')$row['snapshot']['payload']['sender_type']='manager';
            else{
                $data=['type'=>$kind==='not_callback'?'message':'callback'];
                if($kind==='forward')$data['linked_message']=['type'=>'forward'];
                $row['snapshot']['payload']['metadata_json']=json_encode(
                    ConversationRecordClock::stamp($data,$row['snapshot']['source_created_at_unix']+($kind==='clock'?1:0)),JSON_THROW_ON_ERROR);
            }
        }unset($row);
        $check('navigation continuity preserves native guards '.$kind,
            ModeledConversionEarlyForecast::freeze(...$parts)['semantic_prediction']['status']==='insufficient_context');
    }
    foreach(['Да','Нет','Не знаю','Рассматриваю варианты','Как оплатить?','+79990000000','https://example.test']as$answer){
        $check('location question does not manufacture destination for '.$answer,
            !ModeledConversionQuestionnaireContext::accepts('country',$answer));
    }
    foreach(['На 0','На 10-8','На 29','Если на 8','На 8?']as$answer)
        $check('invalid nights remain unknown '.$answer,!ModeledConversionQuestionnaireContext::accepts('nights',$answer));
    $check('departure alone is not a destination or a concrete purchase request',
        ModeledConversionQuestionnaireContext::field('Из какого города планируете вылет?')==='city'
        &&ModeledConversionQuestionnaireContext::field('В какую страну хотите поехать?')==='country'
        &&ModeledConversionQuestionnaireContext::field('Тур оплачен. Куда хотите поехать?')===null);
}


/** Canonical selected MAX subscription after a complete questionnaire; no customer meaning in the event. */
function modeledSubscriptionObservationFixture():array
{
    $parts=modeledCompleteQuestionnaireFixture();$subject=$parts[0]['subject'];$subject['platform']='max';
    $parts[0]['subject']=$parts[1]['subject']=$subject;$parts[1]['profile']['subject']=$subject;
    $parts[1]['profile']['observation_input']['subject']['platform']='max';
    foreach($parts[1]['profile']['observation_input']['evidence']as&$e)$e['subject']['platform']='max';
    unset($e);
    $recorded=0;$id=0;
    foreach($parts[0]['rows']as&$row){
        $row['snapshot']['platform']='max';$recorded=max($recorded,$row['snapshot']['source_created_at_unix']);$id=max($id,(int)$row['journal_id']);
    }unset($row);
    $id=(string)($id+1);$recorded+=10;$available=$recorded+1;$occurred=$recorded-60;
    $payload=['version'=>1,'origin'=>'existing_membership_producer','source'=>'max_membership_history',
        'identity_scope'=>'same_chat_and_source','state'=>'subscribed','occurred_at_unix'=>$occurred];
    $parts[0]['rows'][]=['journal_id'=>$id,'source_kind'=>'event','source_id'=>$id,'source_version_no'=>1,
        'observed_at_unix'=>$available,'snapshot'=>['source_kind'=>'event','source_id'=>$id,'source_status'=>'present',
            'payload_status'=>'copied','source_created_at_unix'=>$recorded,'source_timestamp_basis'=>'canonical_recording_unix_v1',
            'payload'=>['event_type'=>'channel_subscription_observed','actor_type'=>'system',
                'payload_json'=>json_encode(ConversationRecordClock::stamp($payload,$recorded),JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)]]+$subject];
    $parts[1]['profile']['early_signals']=['version'=>'membership_early_signals_v1',
        'prediction_at'=>$parts[1]['profile']['prediction_at'],
        'subscription'=>['status'=>'known','state'=>'subscribed','source'=>'max_membership_history',
            'at'=>gmdate('Y-m-d\TH:i:s\Z',$occurred),'recorded_at'=>gmdate('Y-m-d\TH:i:s\Z',$recorded),
            'available_at'=>gmdate('Y-m-d\TH:i:s\Z',$available),'receipt_id'=>'journal:'.$id],
        'retention_30m'=>['status'=>'unknown','reason'=>'retention_receipt_missing']];
    $parts[1]['journal_cursor']=$parts[1]['source_fence_journal_id']=$parts[2]['journal_cursor']=$parts[2]['source_fence_journal_id']=$id;
    return $parts;
}

function modeledSubscriptionObservationAssertions(callable $check):void
{
    $parts=modeledSubscriptionObservationFixture();$before=json_encode($parts,JSON_THROW_ON_ERROR);
    $p=ModeledConversionEarlyForecast::freeze(...$parts);$v=$p['semantic_prediction'];
    $check('a selected canonical subscription preserves the established request without adding meaning',
        $v['status']==='predicted'&&$v['stage']==='concrete_request'&&$v['estimated_probability']===0.083333
        &&$v['features']['criteria_families']===['dates','destination','party']
        &&$v['features']['meaningful_customer_turns']===0&&$v['current_customer_turn_count']===5
        &&$v['outcome_observations']===[]&&$v['model_calls']===0&&$v['conversion_uploads']===0
        &&$p['contextual_signals']['coverage']['prediction_source_continuity']['unavailable_event_barriers']===0
        &&$p['contextual_signals']['goal_counts']['general_purchase_intent']===0
        &&$p['contextual_signals']['goal_counts']['agency_purchase_intent']===0
        &&$p['contextual_signals']['goal_counts']['payment_self_report']===0
        &&json_encode($parts,JSON_THROW_ON_ERROR)===$before);
    foreach(['actor','revision','scope','source_id','recording_basis','malformed','extra_payload','duplicate_payload',
        'version','origin','source','identity_scope','state','future_occurrence','recorded_mismatch',
        'unadmitted','receipt_ref','receipt_clock','profile_scope']as$kind){
        $bad=modeledSubscriptionObservationFixture();$last=count($bad[0]['rows'])-1;$row=&$bad[0]['rows'][$last];
        $raw=$row['snapshot']['payload']['payload_json'];$data=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
        if($kind==='actor')$row['snapshot']['payload']['actor_type']='customer';
        elseif($kind==='revision')$row['source_version_no']=2;
        elseif($kind==='scope')$row['snapshot']['customer_key']='8';
        elseif($kind==='source_id')$row['snapshot']['source_id']='999';
        elseif($kind==='recording_basis')$row['snapshot']['source_timestamp_basis']='database_session_timezone_to_unix';
        elseif($kind==='malformed')$row['snapshot']['payload']['payload_json']='{';
        elseif($kind==='duplicate_payload')$row['snapshot']['payload']['payload_json']='{"version":1,'.substr($raw,1);
        elseif($kind==='unadmitted')$bad[1]['profile']['early_signals']['subscription']=['status'=>'unknown','reason'=>'identity_scope_unverified'];
        elseif($kind==='receipt_ref')$bad[1]['profile']['early_signals']['subscription']['receipt_id']='journal:999';
        elseif($kind==='receipt_clock')$bad[1]['profile']['early_signals']['subscription']['available_at']='2000-01-01T00:00:00Z';
        elseif($kind==='profile_scope')$bad[1]['profile']['subject']['customer_key']='8';
        else{
            if($kind==='extra_payload')$data['extra']=true;
            elseif($kind==='version')$data['version']=2;
            elseif($kind==='origin')$data['origin']='unverified';
            elseif($kind==='source')$data['source']='telegram_membership_history';
            elseif($kind==='identity_scope')$data['identity_scope']='source_only';
            elseif($kind==='state')$data['state']='unsubscribed';
            elseif($kind==='future_occurrence')$data['occurred_at_unix']=$row['snapshot']['source_created_at_unix']+1;
            elseif($kind==='recorded_mismatch')$data['_recorded_clock']['unix']++;
            $row['snapshot']['payload']['payload_json']=json_encode($data,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
        }
        unset($row);$v=ModeledConversionEarlyForecast::freeze(...$bad)['semantic_prediction'];
        $check('unverified subscription remains a context barrier '.$kind,
            $v['status']==='insufficient_context'&&$v['current_request_anchor']===null);
    }
    $parts=modeledSubscriptionObservationFixture();$parts[0]['rows']=[end($parts[0]['rows'])];
    $parts[1]['profile']['observation_input']['evidence']=[];
    $p=ModeledConversionEarlyForecast::freeze(...$parts);$v=$p['semantic_prediction'];
    $check('a subscription by itself cannot create a request probability or payment',
        $v['status']==='insufficient_context'&&$v['stage']===null&&$v['estimated_probability']===null
        &&$v['current_request_anchor']===null&&$v['features']['criteria_families']===[]
        &&array_sum($p['contextual_signals']['goal_counts'])===0);
    $parts=modeledSubscriptionObservationFixture();$last=count($parts[0]['rows'])-1;$row=&$parts[0]['rows'][$last];
    $recorded=$row['snapshot']['source_created_at_unix']+86401;$available=$recorded+1;
    $data=json_decode($row['snapshot']['payload']['payload_json'],true,32,JSON_THROW_ON_ERROR);
    $data['_recorded_clock']['unix']=$recorded;$row['snapshot']['source_created_at_unix']=$recorded;$row['observed_at_unix']=$available;
    $row['snapshot']['payload']['payload_json']=json_encode($data,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);unset($row);
    $cutoff=gmdate('Y-m-d\TH:i:s\Z',$available+1);
    $parts[1]['profile']['prediction_at']=$parts[1]['profile']['observation_input']['prediction_at']=$parts[2]['requested_at']=$cutoff;
    $parts[1]['profile']['early_signals']['prediction_at']=$cutoff;
    $parts[1]['profile']['early_signals']['subscription']['recorded_at']=gmdate('Y-m-d\TH:i:s\Z',$recorded);
    $parts[1]['profile']['early_signals']['subscription']['available_at']=gmdate('Y-m-d\TH:i:s\Z',$available);
    $check('a subscription cannot renew day-old customer meaning',
        ModeledConversionEarlyForecast::freeze(...$parts)['semantic_prediction']['status']==='insufficient_context');
    $customerAt=1793002000;$questionAt=$customerAt+86401;
    $cutoff=gmdate('Y-m-d\TH:i:s\Z',$questionAt+3);
    $subject=['project_key'=>'anytour','platform'=>'max','customer_key'=>'7','conversation_id'=>'9'];
    $model=new ModeledConversionSemanticPrediction($subject,$cutoff,$cutoff,$cutoff,'3','3');
    $text='Подберите тур в Турцию на 7 ночей, 2 взрослых.';
    $semantic=ArchiveResearchSemanticExtractor::step(['source_ref'=>'journal:1','created_at'=>$customerAt,
        'read_status'=>'available','text'=>$text,'role'=>'customer','direction'=>'inbound',
        'role_verified'=>true,'text_minimized'=>true,'forwarded'=>false,'media'=>[],
        'media_contents_read'=>false,'selection_links_unread'=>false,'links_redacted'=>false],ArchiveResearchSemanticExtractor::initialState());
    $model->observeMessage('customer',$text,'journal:1',$customerAt,$customerAt+1,1,$semantic);
    $asked=$model->observeServiceQuestion('В какую страну хотите поехать?','journal:2',$questionAt,$questionAt+1,1);
    $before=$model->finish(['early_forecast'=>['status'=>'early_assessment']]);
    $preserved=$model->canPreserveSubscriptionContext($questionAt+1);
    $check('a fresh AI question cannot renew day-old customer meaning for a subscription',
        $asked&&$before['current_request_anchor']==='journal:1'&&!$preserved
        &&$model->finish(['early_forecast'=>['status'=>'early_assessment']])===$before);

}


/** Future producer-marked MAX entry pair; legacy events deliberately have no such proof. */
function modeledPreservedEntryFixture(string $request='Подберите тур в Турцию на 7 ночей, 2 взрослых.',array $after=[]):array
{
    $parts=modeledEarlyFixture([['text'=>$request],['text'=>'start receipt','admitted'=>false],
        ['text'=>'post receipt','admitted'=>false],...$after]);
    $parts[0]['subject']['platform']=$parts[1]['subject']['platform']='max';
    $parts[1]['profile']['observation_input']['subject']['platform']='max';
    foreach($parts[1]['profile']['observation_input']['evidence']as&$e)$e['subject']['platform']='max';
    unset($e);
    foreach($parts[0]['rows']as&$row){
        $row['snapshot']['platform']='max';
        if(!in_array($row['journal_id'],['2','3'],true))continue;
        $start=$row['journal_id']==='2';$at=$row['snapshot']['source_created_at_unix'];
        $proof=['version'=>1,'origin'=>'max_start_source_policy','reason'=>'existing_handoff_without_reset','conversation_id'=>'9'];
        if(!$start)$proof['start_event_id']='2';
        $data=$start?['source_key'=>'max_anytour_msk1','context_preserved'=>$proof]:
            ['entry_id'=>7,'publication_id'=>8,'version_id'=>9,'source_key'=>'max_anytour_msk1','context_preserved'=>$proof];
        $row['source_kind']=$row['snapshot']['source_kind']='event';
        $row['snapshot']['source_timestamp_basis']='canonical_recording_unix_v1';
        $row['snapshot']['payload']=['event_type'=>$start?'bot_started':'channel_post_entry',
            'actor_type'=>$start?'system':'customer',
            'payload_json'=>json_encode(ConversationRecordClock::stamp($data,$at),
                JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)];
    }
    unset($row);return $parts;
}
function modeledPreservedEntryRun(array $parts):array
{
    return ModeledConversionEarlyForecast::freeze(...[...$parts,null,strtotime($parts[2]['requested_at']),null,true]);
}
function modeledPreservedEntryAssertions(callable $check):void
{
    $parts=modeledPreservedEntryFixture();$original=json_encode($parts,JSON_THROW_ON_ERROR);
    $clean=$parts;$clean[0]['rows']=array_values(array_filter($clean[0]['rows'],static fn(array $r):bool=>$r['source_kind']!=='event'));
    $before=modeledPreservedEntryRun($clean);$after=modeledPreservedEntryRun($parts);
    $a=$before['semantic_prediction'];$b=$after['semantic_prediction'];
    $check('proved no-reset entry preserves exact original customer meaning and anchor',
        $a['status']==='predicted'&&$b['status']===$a['status']&&$b['stage']==='concrete_request'
        &&$b['current_request_anchor']===$a['current_request_anchor']&&$b['anchor_source_version_no']===$a['anchor_source_version_no']
        &&$b['estimated_probability']===$a['estimated_probability']&&$b['base_probability']===$a['base_probability']
        &&$b['current_customer_turn_count']===$a['current_customer_turn_count']&&$b['features']===$a['features']
        &&$b['evidence']===$a['evidence']&&$b['outcome_observations']===$a['outcome_observations']);
    $check('entry preservation is pure and adds no source/provider/model/financial work',
        json_encode($parts,JSON_THROW_ON_ERROR)===$original
        &&$b['provider_calls']===0&&$b['model_calls']===0&&$b['conversion_uploads']===0
        &&$after['contextual_signals']['goal_counts']===$before['contextual_signals']['goal_counts']);
    foreach(['legacy_start','legacy_post','start_actor','post_actor','edited_start','edited_post','foreign_start',
        'foreign_marker','wrong_start','different_source','unavailable_post','missing_clock','clock_mismatch',
        'unknown_origin','unknown_reason','extra_proof','duplicate_json_key','reversed_source_id']as$kind){
        $bad=$parts;
        foreach($bad[0]['rows']as&$row){
            $isStart=$row['journal_id']==='2';$isPost=$row['journal_id']==='3';
            if(!$isStart&&!$isPost)continue;
            $data=json_decode($row['snapshot']['payload']['payload_json'],true,32,JSON_THROW_ON_ERROR);
            if($kind==='legacy_start'&&$isStart)unset($data['context_preserved']);
            elseif($kind==='legacy_post'&&$isPost)unset($data['context_preserved']);
            elseif($kind==='start_actor'&&$isStart)$row['snapshot']['payload']['actor_type']='customer';
            elseif($kind==='post_actor'&&$isPost)$row['snapshot']['payload']['actor_type']='system';
            elseif($kind==='edited_start'&&$isStart)$row['source_version_no']=2;
            elseif($kind==='edited_post'&&$isPost)$row['source_version_no']=2;
            elseif($kind==='foreign_start'&&$isStart)$row['snapshot']['customer_key']='99';
            elseif($kind==='foreign_marker'&&$isPost)$data['context_preserved']['conversation_id']='99';
            elseif($kind==='wrong_start'&&$isPost)$data['context_preserved']['start_event_id']='99';
            elseif($kind==='different_source'&&$isPost)$data['source_key']='other_source';
            elseif($kind==='unavailable_post'&&$isPost)$data=['entry_id'=>7,'unavailable'=>true,'_recorded_clock'=>$data['_recorded_clock']];
            elseif($kind==='missing_clock'&&$isPost)unset($data['_recorded_clock']);
            elseif($kind==='clock_mismatch'&&$isPost)$data['_recorded_clock']['unix']++;
            elseif($kind==='unknown_origin'&&$isPost)$data['context_preserved']['origin']='other_policy';
            elseif($kind==='unknown_reason'&&$isPost)$data['context_preserved']['reason']='new_trip';
            elseif($kind==='extra_proof'&&$isPost)$data['context_preserved']['purchase_intent']=true;
            elseif($kind==='reversed_source_id'&&$isPost)$row['source_id']=$row['snapshot']['source_id']='1';
            $raw=json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
            if($kind==='duplicate_json_key'&&$isPost)$raw=substr($raw,0,-1).',"source_key":"max_anytour_msk1"}';
            $row['snapshot']['payload']['payload_json']=$raw;
        }
        unset($row);$p=modeledPreservedEntryRun($bad)['semantic_prediction'];
        $check('unproved or changed entry remains a barrier '.$kind,
            $p['status']==='insufficient_context'&&$p['current_request_anchor']===null&&$p['estimated_probability']===null);
    }
    $unknown=$parts;$extra=$unknown[0]['rows'][count($unknown[0]['rows'])-1];
    $extra['journal_id']=$extra['source_id']=$extra['snapshot']['source_id']='4';
    $extra['snapshot']['source_created_at_unix']=1793002005;$extra['observed_at_unix']=1793002006;
    $extra['snapshot']['payload']['text']='unavailable customer input';
    $unknown[0]['rows'][]=$extra;
    foreach([1,2]as$i)$unknown[$i]['journal_cursor']=$unknown[$i]['source_fence_journal_id']='4';
    $p=modeledPreservedEntryRun($unknown)['semantic_prediction'];
    $check('a no-reset receipt cannot revive an anchor erased by an intervening unknown input',
        $p['status']==='insufficient_context'&&$p['current_request_anchor']===null);
    $p=modeledPreservedEntryRun(modeledPreservedEntryFixture('Здравствуйте'))['semantic_prediction'];
    $check('entry receipts alone create neither interest nor a probability',
        $p['stage']===null&&$p['estimated_probability']===null&&$p['features']['criteria_families']===[]&&$p['outcome_observations']===[]);
    $p=modeledPreservedEntryRun(modeledPreservedEntryFixture(after:[['text'=>'Да']]))['semantic_prediction'];
    $check('a neutral entry does not turn a later bare yes into booking or seller choice',
        $p['current_request_anchor']==='journal:1'&&$p['stage']==='concrete_request'
        &&$p['estimated_probability']===$a['estimated_probability']&&$p['outcome_observations']===[]);
    $p=modeledPreservedEntryRun(modeledPreservedEntryFixture(after:[['text'=>'Подберите тур в Египет на другую поездку на 10 ночей.']]))['semantic_prediction'];
    $check('an explicit later trip still receives its own customer anchor',
        $p['current_request_anchor']==='journal:4'&&$p['current_customer_turn_count']===1);
    $aged=$parts;
    foreach($aged[0]['rows']as&$row)if($row['source_kind']==='event'){
        $at=1793002000+86401+(int)$row['journal_id'];
        $row['snapshot']['source_created_at_unix']=$at;$row['observed_at_unix']=$at+1;
        $data=json_decode($row['snapshot']['payload']['payload_json'],true,32,JSON_THROW_ON_ERROR);
        $data['_recorded_clock']['unix']=$at;
        $row['snapshot']['payload']['payload_json']=json_encode($data,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    }
    unset($row);$cutoff=gmdate('Y-m-d\TH:i:s\Z',1793002000+87400);
    $aged[1]['profile']['prediction_at']=$aged[1]['profile']['observation_input']['prediction_at']=$aged[2]['requested_at']=$cutoff;
    $check('proved entry never renews customer meaning older than one day',
        modeledPreservedEntryRun($aged)['semantic_prediction']['status']==='insufficient_context');
    $sameSecond=$parts;
    foreach($sameSecond[0]['rows']as&$row)if($row['source_kind']==='event'){
        $row['snapshot']['source_created_at_unix']=1793002000;$row['observed_at_unix']=1793002001;
        $data=json_decode($row['snapshot']['payload']['payload_json'],true,32,JSON_THROW_ON_ERROR);
        $data['_recorded_clock']['unix']=1793002000;
        $row['snapshot']['payload']['payload_json']=json_encode($data,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    }
    unset($row);
    $check('same-second entry order cannot make a later publication price precede the customer anchor',
        modeledPreservedEntryRun($sameSecond)['semantic_prediction']['status']==='insufficient_context');
    require_once dirname(__DIR__).'/services/ModeledConversionDealValue.php';
    foreach([false,true]as$knownBudget){
        $p=$parts;
        if($knownBudget){
            $e=$p[1]['profile']['observation_input']['evidence'][0];
            $p[1]['profile']['fields']['budget']=['status'=>'known','usable_at_prediction'=>true,
                'available_at'=>$e['available_at'],'references'=>$e['references'],
                'value'=>['currency'=>'RUB','unit'=>'party_total','minimum'=>200000,'maximum'=>200000]];
        }
        foreach($p[0]['rows']as&$row)if($row['journal_id']==='3')$row['snapshot']['payload']['_modeled_price_context']=[
            'version'=>'entry_price_context_v1','captured_at_unix'=>$row['observed_at_unix'],
            'range'=>['low'=>500000,'high'=>500000,'point'=>500000,'unit'=>'party_total','party_size'=>2,'basis'=>'advertised_range_proxy']];
        unset($row);
        $without=$p;$without[0]['rows']=array_values(array_filter($without[0]['rows'],static fn(array $r):bool=>$r['source_kind']!=='event'));
        $moneyBefore=ModeledConversionDealValue::freeze(array_replace($without[1],modeledPreservedEntryRun($without)),$without[0]);
        $moneyAfter=ModeledConversionDealValue::freeze(array_replace($p[1],modeledPreservedEntryRun($p)),$p[0]);
        $check('no-reset entry retains commission amount and ignores a later advert price '.($knownBudget?'known_budget':'unknown_price'),
            $moneyBefore['status']==='estimated'&&$moneyAfter['status']==='estimated'
            &&$moneyAfter['current_request_anchor']===$moneyBefore['current_request_anchor']
            &&$moneyAfter['full_value_base_rub']===$moneyBefore['full_value_base_rub']
            &&$moneyAfter['deal_amount_rub']===$moneyBefore['deal_amount_rub']
            &&$moneyAfter['value_rub']===$moneyBefore['value_rub']
            &&$moneyAfter['full_value_base_rub']===($knownBudget?14000:10000));
    }
    $priced=$parts;$old=$priced[0]['rows'][0];
    $old['journal_id']='4';$old['source_id']=$old['snapshot']['source_id']='1';
    $old['snapshot']['source_created_at_unix']=1793001900;$old['observed_at_unix']=1793001901;
    $old['snapshot']['payload']=['event_type'=>'channel_post_entry','actor_type'=>'customer',
        'payload_json'=>'{"entry_id":1,"publication_id":2,"version_id":3,"source_key":"max_anytour_msk1"}',
        '_modeled_price_context'=>['version'=>'entry_price_context_v1','captured_at_unix'=>1793001901,
            'range'=>['low'=>200000,'high'=>200000,'point'=>200000,'unit'=>'party_total','party_size'=>2,'basis'=>'advertised_range_proxy']]];
    $old['snapshot']['source_timestamp_basis']='database_session_timezone_to_unix';$priced[0]['rows'][]=$old;
    foreach([1,2]as$i)$priced[$i]['journal_cursor']=$priced[$i]['source_fence_journal_id']='4';
    foreach($priced[0]['rows']as&$row)if($row['journal_id']==='3')$row['snapshot']['payload']['_modeled_price_context']=[
        'version'=>'entry_price_context_v1','captured_at_unix'=>$row['observed_at_unix'],
        'range'=>['low'=>500000,'high'=>500000,'point'=>500000,'unit'=>'party_total','party_size'=>2,'basis'=>'advertised_range_proxy']];
    unset($row);
    $without=$priced;$without[0]['rows']=array_values(array_filter($without[0]['rows'],static fn(array $r):bool=>!in_array($r['journal_id'],['2','3'],true)));
    $moneyBefore=ModeledConversionDealValue::freeze(array_replace($without[1],modeledPreservedEntryRun($without)),$without[0]);
    $moneyAfter=ModeledConversionDealValue::freeze(array_replace($priced[1],modeledPreservedEntryRun($priced)),$priced[0]);
    $check('a later proved entry retains the original admissible publication price and commission',
        $moneyBefore['status']==='estimated'&&$moneyAfter['status']==='estimated'
        &&$moneyAfter['current_request_anchor']===$moneyBefore['current_request_anchor']
        &&$moneyBefore['full_value_base_rub']===14000&&$moneyAfter['full_value_base_rub']===14000
        &&$moneyAfter['deal_amount_rub']===$moneyBefore['deal_amount_rub']
        &&$moneyAfter['deal_amount_rub']['point']===200000&&$moneyAfter['value_rub']===$moneyBefore['value_rub']);
}

if(realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__){
    $passed=0;$check=static function(string $name,bool $ok)use(&$passed){if(!$ok)throw new RuntimeException('FAIL '.$name);$passed++;echo 'PASS '.$name.PHP_EOL;};
    modeledEarlyAssertions($check);
    modeledQuestionContextAssertions($check);
    modeledCompleteQuestionnaireAssertions($check);
    modeledSubscriptionObservationAssertions($check);
    modeledPreservedEntryAssertions($check);
    modeledAssignedValueAssertions($check);echo 'MODELED EARLY FORECAST PASSED '.$passed.PHP_EOL;
}


