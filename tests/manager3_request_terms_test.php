<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require_once __DIR__.'/../services/Manager3OfferComparison.php';

// All dialogues are synthetic. The sender supplies the verified prefix, not its own quote.
$sent=strtotime('2027-11-03 15:00:00 UTC');
$day=static fn(string $d):int=>strtotime($d.' 00:00:00 Europe/Moscow');
$read=static function(array $rows) use ($sent): array {
    $turns=[];
    foreach ($rows as $i=>$row) {
        $turns[]=($row[2] ?? [])+['id'=>90+$i,'role'=>$row[0],'text'=>$row[1],'at'=>$sent-300+$i*8,'verified'=>true];
    }
    return Manager3OfferComparison::requestTerms($turns,$sent);
};
$check=static function(bool $ok,string $why): void {
    if (!$ok) throw new RuntimeException('Request history: '.$why);
};
$unknown=['state'=>'unknown','terms'=>[]];
$form=[];
foreach (['date'=>'24.02.2028','city'=>'Уфа','country'=>'Италия','adults'=>'2','children'=>'0','nights'=>'8-9'] as $name=>$value) {
    $form[]=['ai',ModeledConversionQuestionnaireContext::QUESTIONS[$name]];
    $form[]=['customer',$value,['questionnaire_only'=>true]];
}
$result=$read($form);
$expected=['from'=>$day('2028-02-24'),'until'=>$day('2028-02-24'),'city_key'=>Manager3OfferGap::cityKey('Уфа'),
    'destination'=>'Италия','adults'=>2,'children'=>0,'min_nights'=>8,'max_nights'=>9];
$check($result['state']==='parsed' && $result['terms']==$expected,'typed questionnaire, explicit zero');
$check($read([...$form,['customer','До 275 000 рублей за весь тур']])['terms']==$expected+
    ['budget'=>275000,'budget_basis'=>'total','budget_currency'=>'RUB'],'total and currency');
$check($read([...$form,['customer','До 275 000 рублей на троих']])===$unknown,'conflicting party');
$check($read([...$form,['customer','Новый запрос'],['customer','Теперь в Тунис']])===
    ['state'=>'incomplete','terms'=>['destination'=>'Тунис']],'restart cannot inherit criteria');
$check($read([...$form,['customer','Передумали']])===$unknown,'withdrawal');
// A change of trip before a later clarification cannot preserve the old country.
$original=['customer','В Италию из Москвы с 2 марта на 9 ночей, 2 взрослых без детей'];
$replace=['customer','Вместо Италии выбираем Египет'];
$more=['customer','Теперь 10 ночей'];
$revised=$read([$original,$replace,$more]);
$check(!isset($revised['terms']['destination']) && $revised['state']!=='parsed','prior destination superseded before nights');
$check($read([$original,$replace,...$form])['terms']==$expected,'verified form reestablishes context');
$check($read([$original,$more])['terms']['destination']==='Италия','nights alone keep the original destination');
$bad=$form;
$bad[1][1]='31.02.2028';
$check($read($bad)===$unknown,'broken form');
$bad=$form;
$bad[4][2]=['verified'=>false];
$check($read($bad)===$unknown,'unverified prompt');
// The prefix ends at the customer's last answer, before any acknowledgement.
$early=$form;
array_splice($early,3,0,[['customer','Какая цена по раннему бронированию?',['questionnaire_only'=>true]]]);
$check($read($early)===$result,'complete early-booking form without a delivery or confirmation');
foreach (['Вылет из Омска цена по раннему бронированию?', 'Передумали','Откуда вылет?', 'Кипр цена по раннему бронированию?'] as $noise) {
    $bad=$early;
    $bad[3][1]=$noise;
    $check($read($bad)===$unknown,'do not skip an arbitrary second answer');
}
$bad=$early;
$bad[3][2]['verified']=false;
$check($read($bad)===$unknown,'unverified interruption');
$bad=$early;
array_splice($bad,3,0,[$early[3]]);
$check($read($bad)===$unknown,'two interruptions');

$ask=['customer','Нужен тур в Италию из Москвы с 2 марта на 9 ночей'];
foreach (['Вместо Италии выбираем Египет','На 8 или 12 ночей','Из Уфы или Самары'] as $change) {
    $check($read([$ask,['customer',$change]])===$unknown,'unsupported revision');
}
$next=$read([$ask,['manager','В Тунис с 15 апреля на 11 ночей'],['customer','Переносим на 27 марта']]);
$check($next['state']==='incomplete' && $next['terms']==['destination'=>'Италия','city_key'=>Manager3OfferGap::cityKey('Москва'),
    'from'=>$day('2028-03-27'),'until'=>$day('2028-03-27'),'min_nights'=>9,'max_nights'=>9],'date correction, unknown party, no manager terms');
$check($read([$ask,['customer','Турция с 5 августа на 8 ночей']])['terms']==['destination'=>'Турция','from'=>$day('2028-08-05'),
    'until'=>$day('2028-08-05'),'min_nights'=>8,'max_nights'=>8],'different destination resets city');
$flex=$read([['customer',"С 03.03 ± 2 дня\nна 4 ночи"]]);
$check($flex['terms']==['from'=>$day('2028-03-01'),'until'=>$day('2028-03-05'),'min_nights'=>4,'max_nights'=>4],'calendar flexibility');
foreach ([['customer','Кипр или Испания'],['customer','Кипр, Испания']] as $pair) {
    $check($read([$pair])===['state'=>'incomplete','terms'=>['alternatives'=>['Кипр','Испания']]],'literal countries');
}
$a=['customer','В Испанию до 310'];
$b=['customer','На Кипр до 260'];
$check($read([$a,$b])===['state'=>'incomplete','terms'=>['alternatives'=>['Испания','Кипр']]],'parallel limits without amount');
$check($read([$a,['manager','Какой из них?'],$b])['terms']===['destination'=>'Кипр'],'no parallel limits across a reply');
$check($read([$a,['customer','На Кипр до 260',['at'=>$sent-2]]])['terms']===['alternatives'=>['Испания','Кипр']],'within five minutes');
$check($read([['customer',$a[1],['at'=>$sent-650]],$b])['terms']===['destination'=>'Кипр'],'separate country requests');
foreach (['Общий бюджет 220 000 рублей с человека','Бюджет на человека до 120 000 рублей','Бюджет до 150 000 рублей',
    'Общий бюджет 29 000 USD','До 450','Бюджет без ограничений'] as $money) {
    $check(!isset($read([['customer',$money]])['terms']['budget']),'ambiguous budget');
}
$check(!isset($read([['customer','Общий бюджет 490 000 рублей'],['customer','Бюджет без ограничений']])['terms']['budget']),'limit removed');
$check($read([['customer','Письмо test@example.invalid, паспорт 0000 000000']])===$unknown,'no contact text');
foreach ([['id'=>90],['verified'=>false],['at'=>$sent+1],['at'=>$sent-601],['role'=>'callback'],['at'=>null],
    ['text'=>str_repeat('x',4097)],['text'=>"\xff"]] as $override) {
    $check($read([$ask,['customer','Из Уфы',$override]])===$unknown,'invalid prefix');
}
$check($read([])===$unknown && $read([['manager',$ask[1]]])===$unknown,'missing customer boundary');
$check(Manager3OfferComparison::requestTerms([['id'=>1,'role'=>'customer','text'=>$ask[1],'at'=>$sent]],$sent)===$unknown,
    'missing verification');
echo "Manager3 request terms OK\n";
