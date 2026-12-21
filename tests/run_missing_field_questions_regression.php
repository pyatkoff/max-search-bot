<?php

declare(strict_types=1);

require_once __DIR__ . '/../contracts/MessengerInterface.php';
require_once __DIR__ . '/../services/ProjectConfig.php';
require_once __DIR__ . '/../services/IntegrationRegistry.php';

class MissingQuestionTestMessenger implements MessengerInterface {
    public array $sent = [];
    public function send($chatId, string $text): bool { $this->sent[] = [$chatId,$text]; return true; }
    public function sendWithButtons($chatId, string $text, array $buttons): bool { return true; }
    public function sendContactRequest($chatId, string $text, string $manualCallback, string $backCallback): bool { return true; }
}
class MaxSearchApi {
    public static $statusAi = 76;
    public static $statusDate = 73;
    public static $statusCheck = 74;
    public static array $statuses = [];
    public static array $lastValues = [];
    public static function setStatus($chatId,$status,$mess=false){ self::$statuses[]=[(int)$chatId,(int)$status]; }
    public static function getAiMissingFields($chatId): array { return []; }
    public static function getLastValue($chatId,$status){ return self::$lastValues[$status] ?? false; }
    public static function funnelLog($chatId,$event,$meta=[]): void {}
    public static function deletePrevMessage($chatId): void {}
    public static function getSavedData($chatId): array { return []; }
    public static function formatSavedData(array $saved): array { return []; }
    public static function saveLastValue($chatId,$status,$value){ self::$lastValues[$status]=$value; return true; }
    public static function getAiSearchContext($chatId): array { return []; }
    public static function getEditMode($chatId): string { return ''; }
}
require_once __DIR__ . '/../services/MissingFieldQuestionService.php';

$passed=0;$failed=0;
function mfqCheck(string $name,$actual,$expected):void{global$passed,$failed;if($actual===$expected){echo"PASS  {$name}\n";$passed++;return;}echo"FAIL  {$name}\n";echo'      expected: '.json_encode($expected,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)."\n";echo'      actual:   '.json_encode($actual,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)."\n";$failed++;}

$m = new MissingQuestionTestMessenger();
IntegrationRegistry::resetForTests($m,null,null);

$period=['from'=>'05.07.2030','to'=>'15.07.2030'];
$key=str_repeat('fe',16);
mfqCheck('period keyboard still works without a local metadata recorder',
    MissingFieldQuestionService::sendPeriodButtons(1,$period,$key),true);
$mirror=new class extends MissingQuestionTestMessenger implements OutboundMetadataMessengerInterface {
    public function sendWithButtonsAndMetadata($chatId,string $text,array $buttons,array $metadata): bool {
        $this->sent[]=[$buttons,$metadata];
        return true;
    }
};
IntegrationRegistry::resetForTests($mirror,null,null);
MissingFieldQuestionService::sendPeriodButtons(1,$period,$key);
mfqCheck('period key fingerprint goes only to the local recorder with the one original keyboard', $mirror->sent,[[[
    [['text'=>'Даты поездки','callback_data'=>'hotel_intent_trip:'.$key]],
    [['text'=>'Любой вылет','callback_data'=>'hotel_intent_window:'.$key]],
    [['text'=>'Позвать менеджера','callback_data'=>'source_choice_manager']],
],['period_button_hash'=>hash('sha256',$key)]]]);
IntegrationRegistry::resetForTests($m,null,null);

mfqCheck('city question', MissingFieldQuestionService::question('city'), 'Из какого города планируете вылет?');
$cityRecovery = MissingFieldQuestionService::question('city', ['unresolved_city'=>true]);
mfqCheck('unresolved departure explains the failed selection', str_contains($cityRecovery, 'Не удалось проверить вылет из этого города онлайн'), true);
mfqCheck('lookup failure is not blamed on spelling', str_contains($cityRecovery, 'Проверьте название'), false);
mfqCheck('unresolved departure offers existing manager request', str_contains($cityRecovery, '«Позвать менеджера»'), true);
mfqCheck('unresolved departure does not claim flights are unavailable', str_contains($cityRecovery, 'нет вылетов'), false);
mfqCheck('departure recovery never replaces another missing question',
    MissingFieldQuestionService::question('country', ['unresolved_city'=>true]), 'Куда хотите поехать?');
mfqCheck('country default question', MissingFieldQuestionService::question('country'), 'Куда хотите поехать?');
mfqCheck('country explicit question', MissingFieldQuestionService::question('country',['country_explicit'=>true]), 'В какую страну хотите поехать?');
mfqCheck('month-only date question', MissingFieldQuestionService::question('date',['month_only'=>true]), 'Подскажите ориентировочную дату вылета в этом месяце — например, в начале, середине или конце.');
mfqCheck('unknown fallback', MissingFieldQuestionService::question('unknown'), 'Уточните, пожалуйста, параметры поездки.');

MissingFieldQuestionService::sendForMissing(321,['children']);
mfqCheck('send uses messenger', $m->sent[0] ?? null, [321,'Будут дети? Если да — сколько?']);
mfqCheck('send restores ai status', MaxSearchApi::$statuses[0] ?? null, [321,76]);

$source = (string)file_get_contents(__DIR__ . '/../handlers/AiMessageHandler.php');
mfqCheck('AiMessageHandler has no direct MaxSend', strpos($source,'MaxSearchApi::MaxSend(') === false, true);
mfqCheck('AiMessageHandler uses shared service', strpos($source,'MissingFieldQuestionService::sendForMissing') !== false, true);

$shortSource = (string)file_get_contents(__DIR__ . '/../handlers/AiShortAnswerHandler.php');
mfqCheck('AiShortAnswerHandler uses shared need progression', strpos($shortSource,'NeedProgressionService::advance($chat_id)') !== false, true);
mfqCheck('AiShortAnswerHandler no longer owns duplicate question copy', strpos($shortSource,"'city'=>'Из какого города планируете вылет?'") === false, true);
mfqCheck('AiShortAnswerHandler no longer chooses or sends next question directly', strpos($shortSource,'MissingFieldQuestionService::sendForMissing(') === false, true);
mfqCheck('AiShortAnswerHandler no longer completes progression directly', strpos($shortSource,'DialogueView::check(') === false, true);

$progressionSource = (string)file_get_contents(__DIR__ . '/../services/NeedProgressionService.php');
mfqCheck('NeedProgressionService reads canonical missing-field order', strpos($progressionSource,'MaxSearchApi::getAiMissingFields($chatId)') !== false, true);
mfqCheck('NeedProgressionService completes through DialogueView', strpos($progressionSource,'DialogueView::check($chatId)') !== false, true);
mfqCheck('NeedProgressionService asks through shared question service', strpos($progressionSource,'MissingFieldQuestionService::sendForMissing($chatId, $missing, $questionOptions)') !== false, true);
mfqCheck('NeedProgressionService exposes selected next field', strpos($progressionSource,"'next_field' => (string)\$missing[0]") !== false, true);
mfqCheck('NeedProgressionService reuses current check row for one-time optional budget prompt', strpos($progressionSource,'MaxSearchApi::getLastValue($chatId, MaxSearchApi::$statusCheck) !== false') !== false, true);

// The first complete check may offer the skippable budget clarification once.
// Re-completing the same start-session after a correction must not send it again.
require_once __DIR__ . '/../services/NeedProgressionService.php';
$optionalBefore = count($m->sent);
NeedProgressionService::advance(321);
mfqCheck('first completed check offers optional budget once', count($m->sent), $optionalBefore + 1);
mfqCheck('first optional budget copy remains skippable', strpos($m->sent[$optionalBefore][1] ?? '', 'Бюджет — необязательно') !== false, true);
NeedProgressionService::advance(321);
mfqCheck('second completed check in same session does not repeat optional budget', count($m->sent), $optionalBefore + 1);
MaxSearchApi::$lastValues = [];
NeedProgressionService::advance(321);
mfqCheck('fresh start boundary can offer optional budget again', count($m->sent), $optionalBefore + 2);


mfqCheck('named-month interval requests an agreed departure, not an endpoint',
    MissingFieldQuestionService::question('date',['ambiguous_range'=>true]),
    'Поняла, подходят даты в указанном диапазоне. Не буду выбирать день за вас. Для первого просмотра на сайте напишите удобное число из диапазона; для сравнения дат — «Позвать менеджера».');
mfqCheck('flexible month offers approximate start without claiming exact departure',
    MissingFieldQuestionService::question('date',['flexible_month'=>true]),
    'Поняла, подойдёт любой день указанного месяца. Для первого просмотра на сайте нужна ориентировочная дата, а не окончательное ограничение поездки. Напишите «начало», «середина» или «конец» месяца. Для сравнения цен за весь месяц — «Позвать менеджера».');
mfqCheck('range copy does not invent the user-selected day',
    str_contains(MissingFieldQuestionService::question('date',['ambiguous_range'=>true]),'Вы выбрали'), false);

IntegrationRegistry::resetForTests();
ProjectConfig::resetForTests(null);
$total=$passed+$failed;echo"\n--------------------------\n";echo"TOTAL {$total} | PASS {$passed} | FAIL {$failed}\n";exit($failed>0?1:0);
