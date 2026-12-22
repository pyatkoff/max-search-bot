<?php
declare(strict_types=1);

if(PHP_SAPI!=='cli')exit(1);

(static function():void {
    require_once dirname(__DIR__,2).'/services/MissingFieldQuestionService.php';
    $age=[
        ['ai',MissingFieldQuestionService::question('child_ages')],['customer','8 лет'],
        ['ai',MissingFieldQuestionService::question('nights')],['customer','9'],
        ['ai',ManagerRequestService::onlineMessageText()],
        ['manager','Из Казани вылет неудобный. Подойдёт Самара?'],
        ['customer','Нужна цена на Кипр для двоих взрослых и одного ребёнка.'],
        ['manager','Могу посмотреть вылет из Самары. Рассмотрим?'],
        ['customer','А можно в Египет из Казани?'],
    ];
    $count=[
        ['ai',MissingFieldQuestionService::question('adults')],['customer','2'],
        ['ai',MissingFieldQuestionService::question('children')],['customer','Нет'],
        ['ai',MissingFieldQuestionService::question('nights')],['customer','8'],
        ['ai',MissingFieldQuestionService::question('date')],['customer','Июнь'],
        ['customer','Кипр'],['ai',MissingFieldQuestionService::question('date')],['customer','на 5 х'],
    ];
    $ageReply='Для Египта из Казани нужно проверить рейсы. Даты остаются прежними и сколько лет будет ребёнку на дату поездки?';
    $partyReply='Кипр вместо Турции или сравнить оба направления? Речь о пятерых или о 5 ночах?';
    $cases=[
        'age'=>[$age,$ageReply,'рейсы. Даты остаются прежними?','сколько лет'],
        'count'=>[$count,$partyReply,'сравнить оба направления?','ноч'],
        'repeat'=>[[
            ['ai','Сколько взрослых поедет?'],['customer','2 взрослых и двое детей 6 и 9 лет'],
            ['ai',MissingFieldQuestionService::question('child_ages')],['customer','6 и 9'],
        ],null,'6 и 9','?'],
    ];
    foreach(['max','telegram'] as $channel){
        foreach($cases as $label=>[$turns,$raw,$keep,$avoid]){
            $modes=['primary','backup','useful','stop'];
            if($label==='repeat')$modes[]='check';
            foreach($modes as $mode){
                $pdo=preparedReplyFixture($channel);
                $stage=$label==='repeat'?'new':'clarifying';
                $pdo->mutate("UPDATE conversations SET lead_stage_key='$stage' WHERE id=101");
                $pdo->mutate('DELETE FROM messages');
                $now=ManagerGhostTriggerLatency::now();
                $stamp=ManagerAutomaticDraftDispatch::stampWebhookMessage(['type'=>'message','_ghost_quiet_ms'=>0],$now-1,$now-2);
                $last=count($turns);
                foreach($turns as $i=>[$sender,$text]){
                    $id=$i+1;
                    $direction=$sender==='customer'?'inbound':'outbound';
                    $meta=$id===$last?$stamp:['type'=>'message'];
                    $pdo->mutate("INSERT INTO messages VALUES($id,101,'$direction','$sender',".$pdo->quote($text).",'".gmdate('Y-m-d H:i:s')."','$channel',".$pdo->quote(json_encode($meta,JSON_THROW_ON_ERROR)).",NULL,'synthetic$id')");
                }
                $before=preparedReplySourceState($pdo);
                $job=ManagerAutomaticDraftService::request(101,$last);
                $reply=match($mode){
                    'useful'=>['draft'=>'Какой вариант перелёта удобнее?','next_action'=>'clarify'],
                    'stop'=>['draft'=>null,'next_action'=>'no_contact'],
                    'check'=>['draft'=>null,'next_action'=>'check_offer'],
                    default=>['draft'=>$raw,'next_action'=>$label==='repeat'?'prepare_selection':'clarify'],
                };
                $sol=static function($rules,$context)use(&$packet,&$instructions,$mode,$reply){
                    $packet=$context;
                    $instructions=$rules;
                    return $mode==='backup'?[]:$reply;
                };
                $run=ManagerAutomaticDraftService::run($job,true,$sol,static fn()=>$reply+['rationale'=>'Проверка состава.']);
                $draft=ManagerAutomaticDraftService::suggestion(101,1,$last)['draft']??null;
                $other=Manager3ConversationSnapshot::read(101,static fn():int=>1)['ghost_audit']['draft']??null;
                $local=$mode==='primary'||$mode==='backup';
                preparedReplyCheck("Ghost party $channel $label $mode preserves the useful part in both cabinets",
                    $run===['state'=>'ready','calls'=>$mode==='backup'?2:1,'fallback'=>(int)$local]
                    &&$draft===$other&&$before===preparedReplySourceState($pdo)
                    &&($local?str_contains($draft??'',$keep)&&!str_contains($draft,$avoid)
                        &&str_contains($draft,$label==='age'?'8 лет':'взросл'):$draft===$reply['draft']));
                $kind=$pdo->query('SELECT result_kind FROM manager_ghost_modes')->fetchColumn();
                preparedReplyCheck("Ghost party $channel $label $mode keeps authorship",
                    $kind===($local?'fallback':($reply['draft']===null?'no_draft':'sol')));
            }
            $fixtures[$label]=$packet;
        }
    }
    preparedReplyCheck('Ghost separates total travellers from nights in the effective prompt',
        str_contains($instructions,'число туристов')&&str_contains($instructions,'возраст'));
    $resolve=static function(array $packet,string $draft):?array {
        return ManagerGhostPartyClarification::correct($packet,$packet['as_of_message_id'],[
            'should_draft'=>true,'next_action'=>'clarify','draft'=>$draft,
        ]);
    };
    foreach([
        'На пятерых выбрать 5 ночей или 7?',
        'Сколько номеров нужно для пятерых на 5 ночей, один или два?',
        'Речь о троих или о 5 ночах?',
        'Правильно поняла, вас будет пятеро, оставляем 8 ночей?',
    ] as $j=>$useful){
        preparedReplyCheck("preserve actual night or room choice $j",$resolve($fixtures['count'],$useful)===null);
    }
    foreach(['на 5 ночей','на 5 дней','с 5 июня','5','отель 5*','на пятерых, не пишите'] as $j=>$value){
        $packet=$fixtures['count'];
        $packet['messages'][10]['text']=$value;
        preparedReplyCheck("no party inference from a different unit $j",$resolve($packet,$partyReply)===null);
    }
    foreach([
        [1,'Дети 6 и 8 лет'],[1,'8 месяцев'],[1,'8 или 9'],[1,'8, скоро будет 9'],
        [6,'Два взрослых и 1 ребёнок 3 года'],[6,'Двое взрослых и 1 ребёнок (3)'],
        [6,'Новый запрос для сестры. На Кипр двое взрослых и один ребёнок.'],
        [6,'Для знакомых на Кипр 2 взрослых и 1 ребёнок'],
        [7,'К вылету ребёнку уже будет 9?'],[7,'Какой возраст у ребёнка на момент вылета?'],
        [7,'К вылету исполнится 9?'],[8,'А можно в Египет из Казани без сына?'],
        [8,'Можно в Египет из Казани в июле следующего года?'],
        [8,'В Египет из Казани теперь с другой семьёй?'],
    ] as $j=>[$index,$value]){
        $packet=$fixtures['age'];
        $packet['messages'][$index]['text']=$value;
        preparedReplyCheck("no carry-over of an uncertain or replaced age $j",$resolve($packet,$ageReply)===null);
    }
    $repeat=$fixtures['repeat'];
    unset($fixtures['repeat']);
    $repeat['origin_posts']=['status'=>'available','current'=>[
        'entry_id'=>61,'version_id'=>62,'text'=>'Летние каникулы','unavailable'=>false,
        'text_truncated'=>false,'media_count'=>1,'media_unread'=>false,
    ]];
    $repeat['photo_evidence']=[['kind'=>'origin_post','status'=>'attached','entry_id'=>61,'version_id'=>62,'image_index'=>1]];
    $afterSelection=static fn(array $p)=>ManagerGhostQuickReply::candidate($p,4,imageCount:1);
    $candidate=$afterSelection($repeat);
    preparedReplyCheck('only an empty selection may use the confirmed ages alongside an origin photo',
        array_keys($candidate??[])===['after_selection']&&$candidate['after_selection']['evidence_message_ids']===[1,2,3,4]
        &&str_contains($candidate['after_selection']['draft'],'6 и 9 лет')&&$candidate['after_selection']['manager_promises']===[]);
    $intro=$repeat;
    foreach($intro['messages'] as &$message)$message['id']+=4;
    unset($message);
    $intro['as_of_message_id']=8;
    $intro['messages']=array_merge([
        ['id'=>1,'sender_type'=>'ai','text'=>'Какие даты подойдут?'],
        ['id'=>2,'sender_type'=>'customer','text'=>'Из Казани с 5 по 12 июня'],
        ['id'=>3,'sender_type'=>'ai','text'=>'Куда хотите поехать?'],
        ['id'=>4,'sender_type'=>'customer','text'=>'Турция, Кемер'],
    ],$intro['messages']);
    preparedReplyCheck('date and destination intake keeps only the two confirmed party exchanges',
        (ManagerGhostQuickReply::candidate($intro,8,imageCount:1)['after_selection']['evidence_message_ids']??[])===[5,6,7,8]);
    $period=$intro;
    $period['messages'][1]['text']='Из Казани с 27 апр. до 4 мая';
    preparedReplyCheck('a short month after a day does not hide the confirmed ages',
        ManagerGhostQuickReply::candidate($period,8,imageCount:1)===ManagerGhostQuickReply::candidate($intro,8,imageCount:1));
    $period['messages'][1]['text'].=', удалите мой номер';
    preparedReplyCheck('a short month does not mask a refusal',
        ManagerGhostQuickReply::candidate($period,8,imageCount:1)===null);
    foreach([1=>'Удалите мой номер из рассылки',2=>'Вас четверо, младшим 6 и 9 лет, верно?'] as $index=>$text){
        $old=$intro;
        $old['messages'][$index]['text']=$text;
        preparedReplyCheck("no repeated confirmation after an opt-out or earlier recap $index",
            ManagerGhostQuickReply::candidate($old,8,imageCount:1)===null);
    }
    foreach(['6 и 7','6–9','6 и 9?','6 и 9 месяцев','6 и 9, не пишите','6 и 9 ночей'] as $i=>$value){
        $bad=$repeat;
        $bad['messages'][3]['text']=$value;
        preparedReplyCheck("changed or ambiguous ages stay outside the fallback $i",$afterSelection($bad)===null);
    }
    foreach([
        ['photo_evidence'=>[['version_id'=>63]]],['photo_evidence'=>[['kind'=>'message']]],
        ['history_incomplete'=>true],['media_unread'=>true],['ghost_trip_state'=>['boundary_message_id'=>1]],
        ['messages'=>[0=>['sender_type'=>'manager']]],['messages'=>[1=>['text_truncated'=>true]]],
        ['messages'=>[2=>['text'=>MissingFieldQuestionService::question('nights')]]],
        ['messages'=>[3=>['media_unread'=>true]]],['request_profile'=>['status'=>'fresh']],
    ] as $i=>$change){
        preparedReplyCheck("no repeated ages across an unsafe context $i",
            $afterSelection(array_replace_recursive($repeat,$change))===null);
    }
    foreach($fixtures as $label=>$packet){
        foreach(['history_incomplete','media_unread','selections_link_unread','request_profile'] as $flag){
            $unsafe=$packet;
            $unsafe[$flag]=true;
            preparedReplyCheck("no rewrite on $label $flag",$resolve($unsafe,$cases[$label][1])===null);
        }
        $packet['ghost_trip_state']['boundary_message_id']=$packet['as_of_message_id'];
        preparedReplyCheck("no party inference across boundary $label",$resolve($packet,$cases[$label][1])===null);
    }
    $packet=$fixtures['age'];
    $packet['messages'][8]['text']='А вылет в Египет из Казани возможен?';
    preparedReplyCheck('departure is not a new age',str_contains($resolve($packet,$ageReply)['draft']??'','8 лет'));
    $packet=$fixtures['count'];
    $packet['messages'][10]['text']='на 3-х';
    $clarify=$resolve($packet,'Сравнить оба направления? И «3» — это на троих или на 3 ночи?');
    preparedReplyCheck('a second count keeps the unrelated destination question only',
        str_starts_with($clarify['draft']??'','Сравнить оба направления? Вас будет 3.')
        &&!str_contains($clarify['draft'],'ночи')&&$clarify['evidence_message_ids']===[11]);
    preparedReplyCheck('no rewrite of a conditional request about changed dates',
        $resolve($fixtures['age'],'Если даты прежние, сколько лет будет ребёнку на дату поездки?')===null);
})();
