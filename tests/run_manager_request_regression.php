<?php

declare(strict_types=1);

class MaxSearchApi
{
    public static $claim = null;
    public static int $saveCalls = 0;
    public static array $lastSaved = [];

    public static function getLastClaimForChat($chatId)
    {
        return self::$claim;
    }

    public static function getSavedData($chatId): array
    {
        return ['city'=>1,'country'=>4];
    }

    public static function saveClaim($chatId, $savedData): string
    {
        self::$saveCalls++;
        self::$lastSaved = (array)$savedData;
        self::$claim = ['ID'=>99,'UF_NAME'=>$savedData['NAME'] ?? ''];
        return 'https://example.test/claim';
    }
}

require_once __DIR__ . '/../services/ManagerRequestService.php';
require_once __DIR__ . '/../services/ManagerHandoffContextService.php';

$passed=0;$failed=0;
function mrCheck(string $name,$actual,$expected):void{global$passed,$failed;if($actual===$expected){echo"PASS  {$name}\n";$passed++;return;}echo"FAIL  {$name}\n";echo'      expected: '.json_encode($expected,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)."\n";echo'      actual:   '.json_encode($actual,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)."\n";$failed++;}

MaxSearchApi::$claim = ['ID'=>1];
MaxSearchApi::$saveCalls = 0;
$model = ManagerRequestService::prepare(10,'Pavel',false);
mrCheck('existing claim is reused',MaxSearchApi::$saveCalls,0);
mrCheck('default back callback',$model['back_callback'],'back_check');
mrCheck('manual callback',$model['manual_callback'],'phone_manual');
mrCheck('legacy phone text remains available for explicit phone flows',strpos($model['text'],'номером телефона')!==false,true);
mrCheck('handoff text does not invent online presence',strpos($model['online_text'],'онлайн')===false,true);
mrCheck('handoff text does not raise phone capture',strpos($model['online_text'],'телефон')===false,true);
mrCheck('working wait text confirms handoff',strpos($model['working_wait_text'],'Запрос передан менеджеру')!==false,true);
mrCheck('working wait text does not raise phone capture',strpos($model['working_wait_text'],'телефон')===false,true);
mrCheck('fallback text available after no reply',strpos($model['fallback_text'],'не успел ответить')!==false,true);
mrCheck('outside-hours text states Moscow working hours in this chat',strpos($model['outside_hours_text'],'Он ответит в этом чате в рабочее время: с 11:00 до 21:00 МСК.')!==false,true);

$qualified=ManagerRequestService::prepare(11,needsComplete:true);
foreach (['online_text','working_wait_text','outside_hours_text'] as $key) {
    $nextStep="Менеджер проверит варианты по вашим условиям, итоговую стоимость за всех туристов и возможные доплаты.\n";
    mrCheck('only the next step changes for completed needs: '.$key,
        [substr_count($qualified[$key],$nextStep),str_replace($nextStep,'',$qualified[$key]),str_contains($model[$key],$nextStep)],
        [1,$model[$key],false]);
    foreach ([$model[$key],$qualified[$key]] as $text) {
        mrCheck('confirmation matching preserves exact markup and plain-text boundaries: '.$key,
            [ManagerRequestService::isConfirmation($text),ManagerRequestService::isConfirmation(strip_tags($text)),
             ManagerRequestService::isConfirmation(strip_tags($text),true),ManagerRequestService::isConfirmation($text.'!',true)],
            [true,false,true,false]);
    }
}

MaxSearchApi::$claim = null;
MaxSearchApi::$saveCalls = 0;
$model2 = ManagerRequestService::prepare(11,'Anna',true);
mrCheck('missing claim created once',MaxSearchApi::$saveCalls,1);
mrCheck('name passed into claim',MaxSearchApi::$lastSaved['NAME']??null,'Anna');
mrCheck('after tours back callback',$model2['back_callback'],'tours_checked');
mrCheck('created marker',$model2['claim_created'],true);
mrCheck('created claim returned',$model2['claim']['ID']??null,99);

$aiContext=[
    'city'=>'Москва','country'=>'Египет','adults'=>1,'children'=>0,
    'stars'=>4,'meal'=>'all_inclusive','nights'=>'6-8','date'=>'30.08.2026',
];
$messages=[
    ['direction'=>'inbound','sender_type'=>'customer','text'=>'pick_date_30.08.2026'],
    ['direction'=>'inbound','sender_type'=>'customer','text'=>'g1_deadbeef_show_tours'],
    ['direction'=>'inbound','sender_type'=>'customer','text'=>'Октябрь'],
    ['direction'=>'inbound','sender_type'=>'customer','text'=>'3х разовое'],
    ['direction'=>'inbound','sender_type'=>'customer','text'=>'Хочу спокойный отель 18+ со средней территорией'],
    ['direction'=>'inbound','sender_type'=>'customer','text'=>'Dubai'],
    ['direction'=>'inbound','sender_type'=>'customer','text'=>'ok'],
    ['direction'=>'inbound','sender_type'=>'customer','text'=>'Rixos'],
    ['direction'=>'inbound','sender_type'=>'customer','text'=>'79158966837'],
];
$summary=ManagerHandoffContextService::build($aiContext,$messages);
mrCheck('handoff summary includes route',strpos($summary,'Маршрут: Москва → Египет')!==false,true);
mrCheck('handoff summary includes tourists',strpos($summary,'Туристы: 1 взр. + 0 реб.')!==false,true);
mrCheck('handoff summary includes hotel and meal',strpos($summary,'Отель: от 4★')!==false&&strpos($summary,'Питание: Всё включено')!==false,true);
mrCheck('handoff summary preserves meaningful free-text note',strpos($summary,'Дополнение туриста: Хочу спокойный отель 18+ со средней территорией')!==false,true);
mrCheck('raw transcript is explicitly labelled',strpos($summary,'🗣 Что писал турист')!==false,true);
mrCheck('raw transcript preserves short month answer',strpos($summary,'• Октябрь')!==false,true);
mrCheck('raw transcript preserves exact meal wording',strpos($summary,'• 3х разовое')!==false,true);
mrCheck('raw transcript preserves meaningful customer wording',strpos($summary,'• Хочу спокойный отель 18+ со средней территорией')!==false,true);
mrCheck('raw transcript preserves genuine Latin destination text',strpos($summary,'• Dubai')!==false,true);
mrCheck('raw transcript preserves genuine short Latin acknowledgement',strpos($summary,'• ok')!==false,true);
mrCheck('raw transcript preserves genuine Latin hotel token',strpos($summary,'• Rixos')!==false,true);
mrCheck('raw transcript excludes callback payloads',strpos($summary,'pick_date_30.08.2026')===false,true);
mrCheck('raw transcript excludes generated callback payloads',strpos($summary,'g1_deadbeef_show_tours')===false,true);
mrCheck('phone is not misclassified as free-text note',strpos($summary,'Дополнение туриста: 79158966837')===false,true);
$guidance=ManagerHandoffContextService::firstReplyGuidance();
mrCheck('first reply guidance says verbatim tourist messages are visible',strpos($guidance,'дословные сообщения туриста')!==false,true);
mrCheck('first reply guidance forbids asking tourist to repeat needs',strpos($guidance,'Не просите туриста повторять уже указанные пожелания')!==false,true);
mrCheck('first reply guidance points manager to missing budget or details',strpos($guidance,'бюджет')!==false,true);
mrCheck('first reply guidance does not pretend budget and wishes are site filters',strpos($guidance,'не подтверждает их применение как фильтров')!==false,true);
mrCheck('no manager reply is detected before handoff response',ManagerHandoffContextService::hasManagerReply($messages),false);
$messages[]=['direction'=>'outbound','sender_type'=>'manager','text'=>'Здравствуйте'];
mrCheck('manager reply suppresses first-response context injection',ManagerHandoffContextService::hasManagerReply($messages),true);

// Synthetic fixtures only. URLs have already passed conversation authorization
// and ManagerMessageMediaService::hydrate; never rebuild them with summary ID 0.
$projectMedia=static function(array $rows):array{
    return method_exists(ManagerHandoffContextService::class,'customerAttachments')
        ? ManagerHandoffContextService::customerAttachments($rows) : [];
};
$photo=['type'=>'image','url'=>'media-file.php?message_id=41&attachment=2','name'=>'Фото'];
$maxPhoto=['type'=>'image','url'=>'https://media.example.test/photo.jpg?fixture=1','name'=>'Вариант тура'];
$mediaMessages=[
    ['id'=>41,'direction'=>'inbound','sender_type'=>'customer','text'=>'📎 Фото','attachments'=>[
        $photo+['provider'=>'telegram','file_id'=>'private-fixture-id','token'=>'private-fixture-token'],
    ]],
    ['id'=>42,'direction'=>'inbound','sender_type'=>'customer','text'=>'Подпись к фото','attachments'=>[$maxPhoto]],
    ['id'=>43,'direction'=>'outbound','sender_type'=>'manager','text'=>'Ответ','attachments'=>[$photo]],
    ['id'=>0,'direction'=>'outbound','sender_type'=>'ai','text'=>'Сводка','attachments'=>[$photo]],
    ['id'=>44,'direction'=>'inbound','sender_type'=>'customer','text'=>'📎 Фото','attachments'=>[['type'=>'image','token'=>'no-download-url']]],
    ['id'=>45,'direction'=>'inbound','sender_type'=>'customer','text'=>'Фото','attachments'=>[['type'=>'image','url'=>'javascript:alert(1)']]],
    ['id'=>46,'direction'=>'inbound','sender_type'=>'customer','text'=>'Кнопка','attachments'=>[['type'=>'inline_keyboard','url'=>'https://example.test/']]],
    ['id'=>0,'direction'=>'inbound','sender_type'=>'customer','text'=>'Нет сохранённого ID','attachments'=>[$photo]],
    ['id'=>47,'direction'=>'inbound','sender_type'=>'unknown','text'=>'Не турист','attachments'=>[$photo]],
];
$mediaBefore=$mediaMessages;
mrCheck('handoff exposes original Telegram and MAX customer photos',$projectMedia($mediaMessages),[$photo,$maxPhoto]);
mrCheck('handoff media projection does not mutate original messages',$mediaMessages,$mediaBefore);
mrCheck('text-only handoff remains attachment-free',$projectMedia($messages),[]);
mrCheck('missing URL never becomes an apparently downloadable attachment',$projectMedia([$mediaMessages[4]]),[]);
mrCheck('unsafe URL is not copied into summary media',$projectMedia([$mediaMessages[5]]),[]);
mrCheck('synthetic or unsaved message cannot own summary media',$projectMedia([$mediaMessages[3],$mediaMessages[7]]),[]);
mrCheck('duplicate source message does not duplicate summary media',$projectMedia([$mediaMessages[0],$mediaMessages[0]]),[$photo]);
$album=[
    ['type'=>'image','url'=>'media-file.php?message_id=51&attachment=0','name'=>'Первое фото'],
    ['type'=>'image','url'=>'media-file.php?message_id=51&attachment=3','name'=>'Второе фото'],
];
mrCheck('captionless album retains original source indices and ordering',$projectMedia([
    ['id'=>51,'direction'=>'inbound','sender_type'=>'customer','text'=>'','attachments'=>$album],
]),$album);
$otherMedia=[];
foreach(['video','audio','file'] as $index=>$type){
    $otherMedia[]=['type'=>$type,'url'=>'media-file.php?message_id=52&attachment='.$index,'name'=>$type];
}
mrCheck('other supported customer attachments remain openable',$projectMedia([
    ['id'=>52,'direction'=>'inbound','sender_type'=>'customer','text'=>'','attachments'=>$otherMedia],
]),$otherMedia);
$many=[];
for($i=101;$i<=125;$i++){
    $many[]=['id'=>$i,'direction'=>'inbound','sender_type'=>'customer','text'=>'📎 Фото','attachments'=>[
        ['type'=>'image','url'=>'media-file.php?message_id='.$i.'&attachment=0','name'=>'Фото'],
    ]];
}
$bounded=$projectMedia($many);
mrCheck('summary media is bounded to twenty recent attachments',count($bounded),20);
mrCheck('bounded media retains newest originals without synthetic IDs',array_column($bounded,'url'),array_map(static function($id){return'media-file.php?message_id='.$id.'&attachment=0';},range(106,125)));

mrCheck('channel entry uses owner greeting and invites the question',ManagerRequestService::sourceEntryMessageText(true),"Здравствуйте! 👋\nМенеджер скоро присоединится к вам и с удовольствием ответит.\nПока можете написать ваш вопрос ниже");
mrCheck('night channel entry avoids soon promise',strpos(ManagerRequestService::sourceEntryMessageText(false),'скоро')===false,true);
mrCheck('night channel entry states Moscow working hours',ManagerRequestService::sourceEntryMessageText(false),"Здравствуйте! 👋\nМенеджер ответит в рабочее время: с 11:00 до 21:00 МСК.\nПока можете написать ваш вопрос ниже");
mrCheck('night channel entry invites the question now',strpos(ManagerRequestService::sourceEntryMessageText(false),'Пока можете написать ваш вопрос ниже')!==false,true);
mrCheck('regular handoff invites additions rather than repeating the request',strpos($model['online_text'],'Если хотите что-то добавить, напишите здесь.')!==false,true);
mrCheck('night handoff does not raise phone capture',strpos($model['outside_hours_text'],'телефон')===false,true);

$managerActionSource = (string)file_get_contents(__DIR__ . '/../actions/ManagerAction.php');
$callbackActionSource = (string)file_get_contents(__DIR__ . '/../actions/callbacks/ManagerCallbackAction.php');
$dispatchSource = (string)file_get_contents(__DIR__ . '/../services/ManagerHandoffDispatchService.php');
mrCheck('AI manager action delegates presentation to shared dispatch',strpos($managerActionSource,'ManagerHandoffDispatchService::dispatch')!==false,true);
mrCheck('callback manager action delegates presentation to shared dispatch',strpos($callbackActionSource,'ManagerHandoffDispatchService::dispatch')!==false,true);
mrCheck('callback no longer bypasses availability with direct manager request view',strpos($callbackActionSource,'DialogueView::managerRequest($chatId, self::userName($query), $afterTours)')===false,true);
mrCheck('shared dispatch checks live manager availability',strpos($dispatchSource,'ManagerAvailabilityService::anyWorkingForConversation')!==false,true);
mrCheck('shared dispatch gates availability lookup by working hours',strpos($dispatchSource,'if ($withinWorkingHours && $conversation)')!==false,true);
mrCheck('working-hours handoff always stays in chat',strpos($dispatchSource,'if ($withinWorkingHours)')!==false && strpos($dispatchSource,"\$model['working_wait_text']")!==false,true);
mrCheck('working-hours uncertain availability does not open contact request',strpos($dispatchSource,"\$managerAvailable ? \$model['online_text'] : \$model['working_wait_text']")!==false,true);
mrCheck('outside-hours path confirms queue without initial phone capture',strpos($dispatchSource,"\$model['outside_hours_text']")!==false && strpos($dispatchSource,'DialogueView::managerRequest')===false,true);
mrCheck('five-minute fallback remains separate from initial handoff',strpos($dispatchSource,'ManagerPhoneFallbackService')===false,true);
mrCheck('callback waiting event carries actual availability decision',strpos($callbackActionSource,"'manager_available'=>\$handoff['manager_available']")!==false,true);

$managerApiSource=(string)file_get_contents(__DIR__ . '/../manager/api.php');
mrCheck('manager detail builds panel-only handoff context',strpos($managerApiSource,'ManagerHandoffContextService::build')!==false,true);
mrCheck('manager detail returns request as separate panel context',strpos($managerApiSource,"\$d['handoff_context']=['summary'=>\$summary")!==false,true);
mrCheck('manager detail appends explicit first reply guidance',strpos($managerApiSource,'ManagerHandoffContextService::firstReplyGuidance()')!==false,true);
mrCheck('manager context is not injected after human reply',strpos($managerApiSource,'$beforeId===0 && !$d[\'has_manager_reply\']')!==false,true);
mrCheck('manager summary delegates already-hydrated attachments to canonical context owner',strpos($managerApiSource,'ManagerHandoffContextService::customerAttachments')!==false,true);

$total=$passed+$failed;echo"\n--------------------------\n";echo"TOTAL {$total} | PASS {$passed} | FAIL {$failed}\n";exit($failed>0?1:0);
