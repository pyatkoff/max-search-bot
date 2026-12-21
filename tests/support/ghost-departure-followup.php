<?php
declare(strict_types=1);

if(PHP_SAPI!=='cli')exit(1);

function ghostDepartureFollowupChecks():void
{
    $prompt='Из какого города вылетаете?';
    $only='Вылет только из SVO, не из DME.';
    $packet=static function(string $answer,array $prior=[],string $ask='Из какого города вылетаете?',string $sender='ai'):array {
        $messages=[];
        foreach([...$prior,[$sender,$ask],['customer',$answer]] as $i=>[$role,$text]){
            $messages[]=['id'=>$i+1,'sender_type'=>$role,'text'=>$text,'event_type'=>'message'];
        }
        return ['history_incomplete'=>false,'selections_link_unread'=>false,'media_unread'=>false,
            'ghost_trip_state'=>['crm_stage'=>'new'],'messages'=>$messages,'as_of_message_id'=>count($messages)];
    };
    foreach([
        ['Из Мск',[], 'из Москвы?', $prompt],
        ['Из Питера',[], 'из Санкт-Петербурга?', 'Откуда вы летите?'],
        ['Екб',[], 'из Екатеринбурга?', 'Из какого города вы планируете вылететь?'],
        [$only,[], 'Куда', $prompt],
        ['Только из Шереметьево, не из Домодедово.',[['customer','Подберите тур в Турцию на двоих.']], 'дат', $prompt],
        ['Из Мск',[['customer','Подберите тур в Турцию на двоих, бюджет 200000 рублей.']], 'дат', $prompt],
        ['Из Казани',[['ai','Куда хотите поехать?'],['customer','Египет']], 'дат', $prompt],
        ['Из Нск',[['customer','Подберите тур в Египет в июне, на 7 ночей.']], 'Сколько', $prompt],
        [$only,[['customer','Подберите тур в Турцию в июне, едем вдвоём.']], 'ночей', $prompt],
    ] as $i=>[$answer,$prior,$expect,$ask]){
        $context=$packet($answer,$prior,$ask,$i%2?'manager':'ai');
        $before=$context;
        $input=$context['as_of_message_id'];
        $action=$i%2?'check_offer':'prepare_selection';
        $proposal=ManagerGhostQuickReply::proposal($context,$input,$action);
        $draft=$proposal['draft']??'';
        preparedReplyCheck('confirmed departure continues with just the missing trip fact #'.$i,
            str_contains($draft,$expect)&&substr_count($draft,'?')===1
            &&!preg_match('/из какого города|дет(?:и|ей)|реб[её]н|максим|бюджет|DME|Домодедово|места есть|проверю|забронирую/iu',$draft)
            &&(mb_stripos($answer,'только')===false||str_contains($draft,'только из SVO'))
            &&$proposal['next_action']===$action&&$proposal['evidence_message_ids']===range(1,$input)
            &&$proposal['manager_promises']===[]&&$context===$before);
    }
    foreach(['Владик','Шарик','Мск или Екб','через Мск','по МСК','MСК','из Мск в 14:00 МСК',
        'Из Мск?','Из Мск？','Не из Мск','Из Мск, не пишите','Вылет только из SVO, не из ШРМ.',
        'Вылет только из SVO, не из неизвестного.','Вылет только из SVO или DME.', 'Из SVO, DME.',
        'Вылет только из SVO, не из DME, не звоните.', 'Вылет только из SVO, не из DME?'] as $i=>$text){
        preparedReplyCheck('unverified or negative departure cannot trigger a follow-up #'.$i,
            ManagerGhostQuickReply::candidate($packet($text),2,'prepare_selection')===null);
    }
    foreach([
        [['customer','Не пишите мне больше.']],
        [['manager','Сейчас всё проверю.']],
        [['customer','Подберите тур в Египет из Казани.']],
        [['customer','Подберите тур в Египет в июне на двоих на 7 ночей, бюджет 200000 рублей.']],
    ] as $i=>$prior){
        preparedReplyCheck('never restart intake over restrictions, promises or complete trip #'.$i,
            ManagerGhostQuickReply::candidate($packet('Из Мск',$prior),3,'check_offer')===null);
    }
    foreach(['Вы летите через Москву?', 'Из какого города вылетаете и какой бюджет?', 'Куда хотите поехать?'] as $ask){
        preparedReplyCheck('only a whole departure question: '.$ask,ManagerGhostQuickReply::candidate($packet('Из Мск',[],$ask),2)===null);
    }
    $context=$packet($only);
    preparedReplyCheck('no-contact and unrelated actions retain authority',
        ManagerGhostQuickReply::candidate($context,2,'no_contact')===null&&ManagerGhostQuickReply::candidate($context,2,'answer_question')===null);
    foreach(['history_incomplete','media_unread','selections_link_unread','request_profile','working_selection'] as $key){
        $context=$packet($only);
        $context[$key]=true;
        preparedReplyCheck('no departure follow-up with '.$key,ManagerGhostQuickReply::candidate($context,2,'check_offer')===null);
    }
}
