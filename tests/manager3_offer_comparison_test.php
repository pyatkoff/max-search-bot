<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require_once __DIR__.'/../services/Manager3OfferComparison.php';

$now=strtotime('2026-12-24 09:00:00 UTC');
$n=0;
$run=static function(array $rows,string $status,?string $fit=null,bool $fresh=false) use($now,&$n): array {
    $turns=[];
    foreach ($rows as $i=>$row) {
        $turns[]=($row[2] ?? [])+['id'=>$i+1,'role'=>$row[0],'text'=>$row[1],'at'=>$now-1000+10*$i];
    }
    $out=Manager3OfferComparison::evaluate($turns,$now);
    ++$n;
    if (($out['status'] ?? '')!==$status || ($out['fit'] ?? null)!==$fit || ($out['fresh'] ?? false)!==$fresh
        || array_diff_key($out,array_flip(['status','fit','fresh','days','offer_id','gap']))) {
        throw new RuntimeException("comparison $n ".json_encode($out));
    }
    return $out;
};
$route="✈️ из Казани → Египет, Хургада";
$body=$route."\n📅 12.01 на 🌙 7+1 ночей\n🌴 Palm Beach 4*\n🛌 Standard, 2 взрослых\n🍽 AI\n🔥 210 000 RUB";
$ask=['customer','Нужен тур в Египет из Казани с 12 января на 7 ночей'];
$quote=['manager',$body];
$cheaper=['manager',str_replace(['12.01','210 000'],['14.01','170 000'],$body)];
$run([$ask,['manager','Пришлю подборку позже']], '');
$run([$ask,['customer',$body]],'');
$run([$ask,['manager','Ссылка на подборку туров https://example.invalid/t']], 'no_options');
$run([$ask,['manager','',['offer'=>true]]], 'no_options');
$run([$ask,['manager',$body,['verified'=>false]]], 'unverified');
$run([$ask,['manager',$body,['at'=>null]]], 'unverified');
$run([$ask,['manager',$body,['at'=>$now+1]]], 'unverified');
$run([['customer','Привет'],$quote], 'no_request');
$run([['customer','Есть туры?'],$quote], 'no_request');
$run([['customer','12 января'],$quote], 'no_request');
$run([$ask,['manager',$body.' за человека']], 'no_options');
$run([$ask,['manager',str_replace('12.01','21.12.2026',$body),['at'=>$now-4*86400]]], 'unverified');
$run([['customer',$ask[1],['at'=>$now-5*86400]],['manager',str_replace('12.01','21.12.2026',$body),['at'=>$now-4*86400]]], 'expired');
$run([['customer',$ask[1],['at'=>$now-16*86400]],['manager',$body,['at'=>$now-15*86400]]], 'compared','match');
$run([$ask,$quote,['customer','Какая предоплата?'],['manager','30 процентов.']], 'compared','match',true);
$run([$ask,$quote,['customer','Спасибо!']], 'compared','match',true);
$run([$ask,$quote,['customer','Осталось подумать']], 'compared','match');
$run([$ask,$quote,['customer','Дорого']], 'compared','match');
$run([$ask,$quote,['customer','Уже купили тур в другом месте']], 'changed');
$run([$ask,$quote,['customer','Теперь в Турцию']], 'changed');
$run([$ask,$quote,['customer','А если на другие даты?']], 'changed');
$run([$ask,$quote,['customer','С 8 февраля']], 'changed');
$run([$ask,$quote,['customer','/start']], 'changed');
$run([$ask,$quote,['customer','',['verified'=>false]]], 'unverified');
$run([$ask,$quote,['manager','На этот тур уже нет мест']], 'changed');
$run([$ask,$quote,['manager','Ваша новая подборка https://example.invalid/t']], 'no_options');
$run([$ask,['customer','Пересылаю',['verified'=>false]],$quote], 'unverified');
$run([['customer','Египет'],['customer','Из Казани'],['customer','12 января'],['customer','На 7 ночей'],$quote], 'compared','match',true);
$run([['customer','Хочу в Египет из Самары с 12 января на 7 ночей'],$quote], 'compared','mismatch',true);
$run([['customer','Хочу в Турцию на 7 ночей'],$quote], 'compared','mismatch',true);
$run([['customer','Хочу в Египет с 14 января на 7 ночей'],$quote], 'compared','partial',true);
$run([['customer','Нас 3 взрослых'],['customer','Египет'],$quote], 'compared','mismatch',true);
$run([$ask,['customer','Общий бюджет до 200 000 рублей'],$quote], 'compared','partial',true);
$run([$ask,['customer','Общий бюджет до 200 000 рублей'],['manager',$body."\n".$cheaper[1]]], 'compared','partial',true);
$run([$ask,['manager',$body."\n".$cheaper[1]],['customer','Нам подходит второй вариант']], 'compared','partial',true);
$run([$ask,['manager',$body."\n".$cheaper[1]],['customer','Нам подходит первый вариант']], 'compared','match',true);
$run([$ask,['manager',$body."\n".$cheaper[1]],['customer','Нам подходит пятый вариант']], 'changed');
$run([$ask,['customer','А в Турцию?'],$quote], 'compared','mismatch',true);
// Two parallel ceilings do not select the country named last. With no
// currency or group basis, a route alone cannot establish a price fit.
(static function() use ($run,$quote,$now): void {
    $a=['customer','В Египет бюджет: до 240.'];
    $b=['customer','Турция до 220'];
    $other=['customer','ОАЭ до 230'];
    $run([$a,$b,$quote],'no_request');
    $run([$b,$a,$quote],'no_request');
    $run([$a,['customer','В Турцию до 220'],$quote],'no_request');
    $run([$a,['customer','На Кипр до 310'],$quote],'no_request');
    $run([$quote,$a,$b,$quote],'no_request');
    $run([['customer','Египет до 240 000 рублей'],['customer','Турция до 220 000 рублей'],$quote],'no_request');
    $run([$a,$b,$quote,['customer','Теперь в Турцию']],'compared','mismatch',true);
    $run([$a,$b,$quote,['customer','Теперь в ОАЭ']],'changed');
    $run([$a,$b,$quote,['customer','Спасибо!']],'no_request');
    $run([$a,$b,$quote,['customer','Нас 2 взрослых']],'compared','partial');
    $run([$b,$a,$quote,['customer','Нас 2 взрослых']],'compared','partial');
    $run([['customer','Шарм-эль-Шейх до 220'],$b,$quote],'compared','mismatch',true);
    $run([$other,$b,$quote],'compared','mismatch',true);
    $run([$a,['customer','В Турцию'],$quote],'compared','mismatch',true);
    $run([$a,['manager','Уточните направление'],$b,$quote],'compared','mismatch',true);
    $run([[$a[0],$a[1],['verified'=>false]],$b,$quote],'compared','mismatch',true);
    $run([[$a[0],$a[1],['at'=>$now-2*86400]],$b,$quote],'compared','mismatch',true);
})();
$run([$ask,['customer','Возможно, другие даты'],$quote], 'no_request');
$run([['customer','На 7 ночей или на 10 ночей'],$quote], 'no_request');
$run([['customer','В прошлом году отдыхали в Египте 7 ночей'],$quote], 'no_request');
$run([['customer','Нужен тур в Египет на 7 ночей',['questionnaire_only'=>true]],$quote], 'unverified');
$form=[];
foreach (['city'=>'Казань','country'=>'Египет','adults'=>'2','children'=>'0','nights'=>'7','date'=>'12января'] as $field=>$answer) {
    $form[]=['ai',ModeledConversionQuestionnaireContext::QUESTIONS[$field]];
    $form[]=['customer',$answer,['questionnaire_only'=>true]];
}
$run([...$form,$quote],'compared','match',true);
// A final, separate whole-trip ceiling belongs to this request only.
// The cheaper departure on another day cannot repair the quoted price.
(static function() use ($run,$form,$ask,$quote,$cheaper,$body,$now): void {
    $limit=['customer','Бюджет на двоих до 200 тыс. руб.'];
    $all=['customer','До 200 000 ₽ за весь тур'];
    $mixed=['manager',$body."\n".$cheaper[1]];
    $valid=['manager',str_replace('210 000','200 000',$body)];
    $run([...$form,$limit,$quote],'compared','partial',true);
    $run([...$form,$limit,$mixed],'compared','partial',true);
    $run([...$form,$limit,$valid],'compared','match',true);
    $run([$ask,$all,$quote],'compared','partial',true);
    $run([$ask,$all,$valid],'compared','match',true);
    $run([...$form,['customer','Максимум 199 000 рублей за двоих'],$quote],'compared','partial',true);
    $run([...$form,['customer','Бюджет на троих до 250 тыс. рублей'],$quote],'unverified');
    $run([$ask,$limit,$valid],'compared','partial');
    $run([$limit,$quote],'no_request');
    $run([$ask,$quote,$all],'changed');
    $run([...$form,$limit,$quote,$limit],'compared','partial',true);
    $run([$ask,$all,$quote,['customer','До 230 000 ₽ за весь тур']],'changed');
    $run([$ask,['manager','Проверю цены'],$all,$quote],'no_request');
    $run([$ask,$all,['ai',ManagerRequestService::onlineMessageText(true)],$quote],'compared','partial',true);
    $run([$ask,$all,['ai',ManagerRequestService::onlineMessageText(true),['verified'=>false]],$quote],'unverified');
    $run([$ask,$all,['customer','Теперь в Турцию'],$quote],'compared','mismatch',true);
    $run([$ask,['customer','Уже купили тур'],$all,$quote],'no_request');
    $run([$ask,$all,['manager',$body,['verified'=>false]]],'unverified');
    $run([$ask,['customer',$all[1],['verified'=>false]],$quote],'unverified');
    $run([['customer',$ask[1],['at'=>$now-2*86400]],$all,$quote],'no_request');
    $run([['customer',$ask[1],['at'=>$now-16*86400]],['customer',$all[1],['at'=>$now-16*86400+30]],
        ['manager',$body,['at'=>$now-15*86400]]],'compared','partial');
    foreach (['Бюджет на двоих до 200 тысяч','До 200 000 ₽ на человека','До 200 000 ₽ за ночь',
        'До 200 000 ₽ за весь тур?', 'Бюджет на двоих до 200 000 USD','До 180 или 200 тысяч рублей за весь тур'] as $unclear) {
        $run([['customer',$unclear],$quote],'no_request');
        $run([...$form,['customer',$unclear],$quote],'compared','match',true);
    }
})();
$run([...$form,$form[0],$quote],'unverified');
$run([...$form,$form[0],$form[1],$quote],'unverified');
$run([...array_slice($form,2),$quote],'unverified');
$broken=$form;
$broken[3][2]['verified']=false;
$run([...$broken,$quote],'unverified');
$run([...$form,['customer','На 10 ночей'],$quote],'compared','partial',true);
$run([...$form,['customer','Теперь другая поездка'],$quote],'no_request');
$vacation=[
    ['ai',"Здравствуйте! 👋\nКогда планируете отдых? Можно указать примерные даты."],
    ['customer','Добрый день! 12.01.2027 по 16.01.2027 Египет Хургада'],
    ['ai',ModeledConversionQuestionnaireContext::QUESTIONS['city']],['customer','Казань'],
    ['ai',ModeledConversionQuestionnaireContext::QUESTIONS['adults']],['customer','2 мужчины'],
    ['ai','Запрос передан'],['customer','Спасибо']
];
$run([...$vacation,$quote,['customer','Первый вариант. Какая предоплата?']],'compared','partial',true);
$shorter=str_replace(['7+1','Palm Beach'],['3','Sea Breeze'],$body);
$run([...$vacation,['manager',$body."\n".$shorter],['customer','Первый вариант. Какая предоплата?']],'compared','partial',true);
$run([...$vacation,['manager',$body."\n".$shorter],['customer','Бронируем первый вариант']],'compared','partial',true);
$run([...$vacation,['manager',$body."\n".$shorter],['customer','Нравится Palm Beach']],'compared','partial',true);
$run([...$vacation,['manager',$body."\n".$shorter],['customer','Первый вариант не понравился']],'changed');
$run([...$vacation,['manager',$shorter]],'compared','match',true);
$vacation[5]=['customer','2 или 3 взрослых'];
$run([...$vacation,$quote],'unverified');
$vacation[5]=['customer','2'];
$vacation[1]=['customer','Раньше мы летали в Египет 12.01.2027, а сейчас хотим в Турцию'];
$run([...$vacation,$quote],'unverified');
$run([$ask,['manager',$body."\nПодробнее здесь: https://example.invalid/t/1029384756\n24.12 · 11:49"]],'compared','match',true);
$run([$ask,['manager',$body."\nПодробнее здесь: [ссылка на подборку не прочитана]\n24.12 · 11:49"]],'compared','match',true);
$run([$ask,['manager',$body."\nПодробнее здесь: https://example.invalid/t/1029384756 за человека"]],'no_options');
$run([$ask,['manager',$body."\nПодробнее здесь: https://example.invalid/t/1029384756\n03.01 · 11:49"]],'no_options');
$run([$ask,['customer','Не из Казани'],$quote],'no_request');
$run([$ask,['customer','Даты изменились'],$quote],'no_request');
$run([$ask,$quote,['customer','Даты изменились']],'changed');
$run([$ask,$quote,['customer','Нас 3 взрослых']],'compared','mismatch',true);
$run([$ask,$quote,['customer','Нет, не из Казани']],'changed');
$run([$ask,$quote,['customer','Подумаем']],'compared','match');
$prompt=static fn(string $from,string $to)=>"Что означают эти даты?\n«Даты поездки» — нужно вылететь $from и вернуться $to.\n"
    ."«Любой вылет» — можно вылететь в любой день с $from по $to.\nНапишите подходящий вариант или «Позвать менеджера».";
$qa=ModeledConversionQuestionnaireContext::QUESTIONS;
// A recognized place after a lost prompt is still part of the broken
// questionnaire when more questions immediately follow.
$fragment=[['ai','',['verified'=>false]],['customer','Хургада'],
    ['ai',$qa['adults']],['customer','2'],['ai',$qa['children']],['customer','Нет'],
    ['ai',$qa['nights']],['customer','7'],['ai',ManagerRequestService::onlineMessageText(true)]];
$run([...$fragment,$quote],'unverified');
$run([...$fragment,['manager',str_replace('Хургада','Шарм-эль-Шейх',$body)]],'unverified');
$run([$fragment[0],$ask,$quote],'compared','match',true);

$period=[
    ['ai','Когда планируете отдых? Можно указать примерные даты.'],['customer','12-21.01.2027'],
    ['ai',$prompt('12.01','21.01')],['customer','Даты поездки'],
    ['ai',$qa['city']],['customer','Не принципиально'],
    ['ai',$qa['city']],['customer','Казань'],
    ['ai',$qa['country']],['customer','Хургада'],
    ['ai',$qa['adults']],['customer','2'],
    ['ai',$qa['children']],['customer','Нет'],
    ['ai','Сколько ночей вы хотите провести в отеле? Ночи в дороге не учитывайте.'],['customer','6-7']
];
$run([...$period,$quote],'compared','match',true);
$run([...$period,$cheaper],'compared','partial',true);
// The customer answered the owned period question with a replacement
// departure, outside the initial range. No old return date survives.
$corrected=array_replace($period,[
    1=>['customer','12.01.27-17.01.27'],2=>['ai',$prompt('12.01.2027','17.01.2027')],
    3=>['customer','11.01.27'],15=>['customer','6'],
]);
$later=['manager',str_replace('7+1','6+1',$body)];
$earlier=['manager',str_replace('12.01','11.01',$later[1])];
if (isset($run([...$corrected,$later],'compared','partial',true)['days'])) throw new RuntimeException('old departure uplift');
$run([...$corrected,$earlier],'compared','match',true);
$corrected[3]=['customer','11.01.2027'];
$run([...$corrected,$later],'compared','partial',true);
foreach (['11.01.26','31.02.27','11.01.27?','11.01.27 или 14.01.27','11.01.27-16.01.27'] as $unclear) {
    $run([...array_replace($corrected,[3=>['customer',$unclear]]),$later],'unverified');
}
$run([...array_replace($corrected,[2=>['ai',$prompt('12.01','18.01')]]),$later],'unverified');
// A verified direct quote is compared before historical messages. Both
// readers must respect the same period, even when only later answers fit.
(static function()use($qa,$now,$run,$prompt,$later,$earlier):void {
    $pairs=new ReflectionMethod(Manager3TripAnswers::class,'pairs');
    $direct=static function(array $form,array $offer,string $expected,?int $missing=null)use($pairs,$now) {
        $rows=$refs=[];
        foreach ($form as $i=>[$role,$text]) {
            $refs['message:journal:'.($i+1)]=true;
            $rows[]=$i===$missing ? null : ['journal_id'=>$i+1,'sender_type'=>$role,'body'=>$text,
                'at'=>$now-1000+10*$i,'meta'=>'{}','direction'=>$role==='customer'?'inbound':'outbound'];
        }
        $request=$pairs->invoke(null,array_reverse($rows),$refs,false,false,true);
        $options=Manager3IdeaOutreach::comparisonOptions($offer[1],$now-300);
        $actual=Manager3TripFit::compare($request,$options,$now)['fit']??'unknown';
        if ($actual!==$expected) throw new RuntimeException("direct questionnaire $actual, expected $expected");
    };
    $hotel=['ai',"Помогу подобрать тур в Hotel Spa.\n\nКогда планируете отдых? Можно указать примерные даты."];
    $form=[$hotel,['customer','12.01.27-17.01.27'],['ai',$prompt('12.01.2027','17.01.2027')],['customer','11.01.27'],
        ['ai',$qa['city']],['customer','Казань'],['ai',$qa['adults']],['customer','2'],
        ['ai',$qa['children']],['customer','1'],['ai','Сколько лет детям?'],['customer','4'],
        ['ai',$qa['nights']],['customer','6']];
    $old='Вам нужно вылететь 12.01.2027 и вернуться 17.01.2027 или можно вылететь в любой день с 12.01.2027 по 17.01.2027?';
    foreach ([$form[2][1],$old] as $q) {
        $form[2][1]=$q;
        foreach ([[$later,'partial'],[$earlier,'match']] as [$offer,$fit]) {
            $offer[1]=str_replace('2 взрослых','2 взрослых 1 ребенок (возраст 4)',$offer[1]);
            $direct($form,$offer,$fit);
            $run([...$form,['ai','Запрос передан'],$offer],'compared',$fit,true);
            foreach ([0,1,2,3] as $missing) $direct($form,$offer,'unknown',$missing);
        }
    }
    $window=[['ai',"Здравствуйте! 👋\nКогда планируете отдых? Можно указать примерные даты."],
        ['customer','12.01 по 17.01'],['ai',$prompt('12.01.2027','17.01.2027')],['customer','Любой вылет'],
        ['ai',$qa['city']],['customer','Казань'],['ai',$qa['country']],['customer','Египет'],
        ['ai',$qa['adults']],['customer','2'],['ai',$qa['children']],['customer','Нет'],
        ['ai',$qa['nights']],['customer','4-7']];
    $inside=['manager',str_replace('12.01','14.01',$later[1])];
    $trip=array_replace($window,[3=>['customer','Даты поездки']]);
    $short=['manager',str_replace('6+1','4+1',$later[1])];
    foreach ([[$window,$inside,'match'],[$window,$earlier,'partial'],[$trip,$short,'match'],
        [$trip,$later,'partial'],[$trip,$inside,'partial']] as [$data,$offer,$expected]) {
        $direct($data,$offer,$expected);
        $run([...$data,$offer],'compared',$expected,true);
    }
    foreach (['Краби','Китай,Турция'] as $name) {
        $ambiguous=array_replace($window,[7=>['customer',$name],13=>['customer','5']]);
        $direct($ambiguous,$inside,'partial');
        $run([...$ambiguous,$inside],'compared','partial');
        $direct(array_replace($ambiguous,[13=>['customer','6']]),$inside,'unknown');
        $direct($ambiguous,$inside,'unknown',2);
    }
})();
$period[3]=['customer','Любой вылет'];
$run([...$period,$cheaper],'compared','match',true);
$period[2]=['ai',$prompt('12.01','23.01')];
$run([...$period,$quote],'unverified');
$period[2]=['ai',$prompt('12.01.2027','21.01.2027')];
$period[5]=['customer','Самара'];
$run([...$period,$quote],'unverified');
$vacation[1]=['customer','Добрый день! 12.01.2027 по 16.01.2027 Египет Хургада'];
$selection=['manager',implode("\n",[$body,str_replace('Palm Beach','Palm Sun',$body),$shorter])];
$run([...$vacation,$selection,['customer','Первый вариант мне понравился. Какой нужен аванс? Когда платить остаток?'],
    ['manager','Сейчас 30 процентов.']],'compared','partial',true);
$run([...$vacation,$selection,['customer','Первый вариант мне не понравился.']],'changed');
$run([...$vacation,$selection,['customer','Первый вариант совсем не понравился.']],'changed');
$run([['customer','В Хургаду на 7 ночей'],$quote],'compared','match',true);
$run([['customer','В Шарм на 7 ночей'],$quote],'compared','mismatch',true);
$run([['customer','Хургада на 7 ночей'],['manager',str_replace('Хургада','отель Хургада Beach',$body)]],'no_request');
$run([['customer','В Шарм на 7 ночей'],['manager',str_replace(', Хургада','',$body)]],'no_request');
$run([['customer','В Шарм на 7 ночей'],['manager',str_replace('Хургада','Шарм-эль-Шейх',$body)]],'compared','match',true);
$run([['customer','В Шарм на 7 ночей'],['manager',$body."\n".str_replace('Хургада','Шарм-эль-Шейх',$body)]],'compared','match',true);
$run([['customer','В Шарм на 7 ночей'],['manager',$body."\n".str_replace('Хургада','Шарм-эль-Шейх',$body)],
    ['customer','Мне понравился первый вариант']],'compared','mismatch',true);
$dateGap=$run([$ask,$quote,['customer','Египет с 14 февраля 2 взрослых и ребенок']],'changed');
if (($dateGap['gap'] ?? null)!=='date') throw new RuntimeException('missed date conflict');
foreach (['Греция с 14 февраля','А если 14 февраля в Египет?','Египет с 14 февраля?','С 14 февраля','Вылететь 14 февраля'] as $s) {
    if (isset($run([$ask,$quote,['customer',$s]],'changed')['gap'])) throw new RuntimeException('uncertain date conflict');
}
$family=['manager',str_replace('2 взрослых','2 взрослых 1 ребенок (возраст 9)',$body)];
$children=[
    ['ai',$qa['date']],['customer','В любой день'],
    ['ai',$qa['city']],['customer','Казань'],
    ['ai',$qa['adults']],['customer','2'],
    ['ai',$qa['children']],['customer','1'],
    ['ai','Сколько лет детям?'],['customer','9'],
    ['ai',$qa['nights']],['customer','6–7']
];
$run([...$children,$family],'compared','match',true);
$monthly=array_replace($children,[9=>['customer','1 год 11 месяцев']]);
$run([...$monthly,$quote],'compared','partial');
$run([...$monthly,['manager',str_replace('2 взрослых','2 взрослых 2 ребенка',$body)]],'compared','mismatch');
$run([...$monthly,$family],'compared','partial');
$run([...array_replace($monthly,[7=>['customer','2']]),$quote],'unverified');
$run([...array_replace($monthly,[9=>['customer','1 год 12 месяцев']]),$quote],'unverified');
$children[5]=['customer','2',['questionnaire_only'=>true]];
$run([...$children,$family],'unverified');
$children[5]=['customer','2 взрослых 1 ребенок'];
unset($children[6],$children[7]);
$children[9]=['customer','9 лет'];
$children[11]=['customer','От 6'];
$run([...$children,$family],'compared','match',true);
$children[9]=['customer','9, 7'];
$run([...$children,$family],'unverified');
$run([['ai',$qa['date']],['customer','С 12 янв 7 ночей 2 взр'],$quote],'compared','match',true);
$run([['ai',$qa['date']],['customer','12.01.27г 9 ночей'],$quote],'compared','partial',true);
$run([['ai',$qa['date']],['customer','12 января 2027 года на 7 дней'],$quote],'no_request');
$run([['ai',$qa['date']],['customer','12 января 2027 года на 7 дней'],['ai',$qa['country']],['customer','Египет'],
    ['manager',str_replace('7+1','9',$body)]],'compared','partial',true);
$run([$ask,['manager',implode("\n",array_fill(0,12,$body))."\nПодробнее здесь: https://example.invalid/t/123456\n*Чтобы перейти по ссылке, добавьте, пожалуйста, мой телефон в контакты*."]],'compared','match',true);
$run([$ask,['manager',implode("\n",array_fill(0,12,$body)).' за человека']],'no_options');
$option=['departure'=>strtotime('2027-01-12 00:00:00 Europe/Moscow'),'city_key'=>Manager3OfferGap::cityKey('Казань'),
    'amount'=>150000,'nights'=>7,'adults'=>2,'children'=>0,'destination'=>'Египет','resort'=>'Хургада','hotel'=>'Blue Palm'];
$second=['departure'=>$option['departure']+86400,'amount'=>145000,'hotel'=>'New Sunset']+$option;
$cards=['manager','📅 Тур с перелётом',['offer'=>true,'verified'=>true,'options'=>[$option,$second]]];
$run([$ask,$cards],'compared','match',true);
$run([$ask,$cards,['customer','Берём второй вариант']],'compared','partial',true);
$run([$ask,$cards,['customer','Понравился New Sunset']],'compared','partial',true);
$run([['customer','Хургада на 7 ночей'],$cards],'compared','match',true);
$run([['customer','Шарм на 7 ночей'],$cards],'compared','mismatch',true);
$run([['customer','Шарм на 7 ночей'],$cards,['customer','Египет с 14 февраля']],'changed');
$cards[2]['verified']=false;
$run([$ask,$cards],'unverified');
unset($cards[2]['verified']);
$run([$ask,$cards],'unverified');
$cards[2]['verified']=true;
$cards[2]['options']=[];
$run([$ask,$cards],'no_options');
foreach ([['currency'=>'USD'],['amount'=>null],['nights'=>0],['is_demo'=>true],['price_qualifier'=>'from'],
    ['departure'=>null],['resort'=>['unknown']],['departure'=>$option['departure']+1]] as $bad) {
    $cards[2]['options']=[$option,$bad+$second];
    $run([$ask,$cards],'no_options');
}
$cards[2]['options']=array_fill(0,21,$option);
$run([$ask,$cards],'no_options');
foreach (['Спасибо, не нужно','Не будем бронировать','Не хочу в Египет','Больше не интересно','У нас изменились планы',
    'На эти даты нет','Другая поездка','Другой отель','Уже не интересно','Нас не устраивает','Не подходит'] as $s) {
    $run([$ask,$quote,['customer',$s],['manager','Хорошо']],'changed');
    $run([$ask,['customer',$s],$quote],'no_request');
}
$run([$ask,$quote,['customer','Возможно, позже']],'compared','match');
$run([$ask,$quote,['customer','Разница по датам не более одного дня']],'compared','match',true);
$run([$ask,$quote,['customer','Так и не понял, как оплатить']],'compared','match',true);
$url='Варианты https://qui-quo.ru/AA11-BB22';
$pageOption=['hotel'=>'Example Shore','amount'=>null,'display_rub'=>678912,'date_from'=>'2027-01-12',
    'departure'=>'Казань','adults'=>2,'children'=>0,'nights'=>7,'meal'=>'BB','room'=>'standard'];
$page=['version'=>1,'observed_at_unix'=>$now-989,'ordinal_safe'=>true,'offers'=>[$pageOption]];
$linked=static fn(array $p)=>['manager',$url,['offer'=>true,'verified'=>true,'options'=>Manager3OfferComparison::snapshotOptions($p)]];
$direct=['customer','Из Казани с 12 января на 7 ночей'];
$run([$direct,['manager',$url]],'no_options');
$run([$direct,$linked($page)],'compared','match',true);
$run([$ask,$linked($page)],'compared','partial');
$run([['customer','Из Самары с 12 января на 7 ночей'],$linked($page)],'compared','mismatch',true);
$run([['customer','Общий бюджет 220 000 рублей'],$linked($page)],'no_options');
$run([$direct,['customer','Общий бюджет 220 000 рублей'],$linked(['observed_at_unix'=>$now-978]+$page)],'compared','partial');
$run([$direct,$linked(['observed_at_unix'=>$now-991]+$page)],'unverified');
$run([$direct,$linked(['observed_at_unix'=>$now-929]+$page)],'unverified');
$run([$direct,$linked(['observed_at_unix'=>$now-979]+$page),['customer','Мне нравится первый вариант']],'unverified');
$run([$direct,$linked(['observed_at_unix'=>$now-979]+$page),['customer','Какая предоплата?']],'unverified');
$duplicate=['ordinal_safe'=>false,'offers'=>[$pageOption,['nights'=>9]+$pageOption]]+$page;
$run([$direct,$linked($duplicate)],'compared','match',true);
$run([$direct,$linked($duplicate),['customer','Подходит второй вариант']],'changed');
$run([$direct,$linked($duplicate),['customer','Бронируем второй']],'changed');
$run([$direct,$linked($duplicate),['customer','Понравился Example Shore']],'changed');
$unique=$duplicate;
$unique['ordinal_safe']=true;
$unique['offers'][1]['hotel']='Second Beach';
$run([$direct,$linked($unique),['customer','Мне понравился второй вариант']],'compared','partial',true);
$run([$direct,$linked($unique),['customer','Мне понравился второй вариант'],['customer','Подходит первый вариант']],'changed');
// A confirmed choice narrows the comparison to exactly one captured variant.
$mixedPage=$unique;
$mixedPage['offers'][1]['date_from']=null;
$firstChoice=['customer','Мне понравился первый вариант'];
$secondChoice=['customer','Мне понравился второй вариант'];
$run([$direct,$linked($mixedPage),$firstChoice],'compared','match',true);
$run([$direct,$linked($mixedPage),$secondChoice],'no_options');
$run([$direct,$linked($mixedPage)],'no_options');
$run([$direct,$linked($mixedPage),$firstChoice,$secondChoice],'changed');
$mixedPage['offers']=array_reverse($mixedPage['offers']);
$run([$direct,$linked($mixedPage),$secondChoice],'compared','match',true);
$run([$direct,$linked($mixedPage),$firstChoice],'no_options');
$mixedPage['offers'][1]['departure']='Самара';
$run([$direct,$linked($mixedPage),$secondChoice],'compared','mismatch',true);
$mixedPage['offers'][1]['date_from']='2026-12-23';
$run([$direct,$linked($mixedPage),$secondChoice],'expired');
$run([$direct,$linked(['offers'=>[['date_from'=>'2026-12-23']+$pageOption]]+$page)],'expired');
$run([$direct,$linked(['offers'=>[['date_from'=>null]+$pageOption]]+$page)],'no_options');
$costly=['amount'=>260000,'display_rub'=>260000,'hotel'=>'Other Palm']+$pageOption;
$limit=['customer','Общий бюджет 220 000 рублей'];
$run([$limit,$linked(['offers'=>[$costly]]+$page)],'compared','mismatch',true);
$run([$limit,$linked(['offers'=>[$costly,$pageOption]]+$page)],'no_options');
$run([$limit,$linked(['offers'=>[$costly,$pageOption]]+$page),['customer','Первый вариант']],'compared','mismatch',true);
$run([$direct,['manager','Вариант',['verified'=>true,'offer'=>true,'options'=>Manager3OfferComparison::snapshotOptions($page)]]],'unverified');
if (Manager3OfferComparison::snapshotOptions(['ordinal_safe'=>true]+$duplicate)!==[]
    || str_contains(json_encode($linked($page)), '678912')) throw new RuntimeException('unsafe page projection');
// Two independently verified fields on a single option can explain
// partial coverage. A thin comparison must never reweight the lead.
$run([['customer','Из Казани 12 января'],$quote],'compared','partial');
$run([['customer','Египет из Казани'],$quote],'compared','partial');
$run([['customer','Из Казани'],$quote],'no_request');
$run([['customer','Нас 2 взрослых'],$quote],'no_request');
$run([['customer','Нас 2 взрослых без детей'],$quote],'no_request');
$run([['customer','Из Казани 12 января',['verified'=>false]],$quote],'unverified');
$run([['customer','Из Казани 12 января',['questionnaire_only'=>true]],$quote],'unverified');
$run([['customer','Из Казани 12 января'],$quote,['customer','Передумали']],'changed');
$sparse=['amount'=>100000,'departure'=>strtotime('2027-01-12 00:00:00 Europe/Moscow'),'nights'=>7,'destination'=>null];
$published=static fn(array ...$options):array=>['manager','Подборка',['offer'=>true,'verified'=>true,'options'=>$options]];
$city=['city_key'=>Manager3OfferGap::cityKey('Казань')];
$destination=['destination'=>'Египет'];
$routeOnly=['customer','В Египет из Казани'];
$run([$routeOnly,$published($city+$sparse,$destination+$sparse)],'no_request');
$run([$routeOnly,$published($city+$destination+$sparse)],'compared','partial');
$run([$routeOnly,$published($city+$sparse,['departure'=>strtotime('2026-12-11 00:00:00 Europe/Moscow')]+$city+$destination+$sparse)],'no_options');
$run([$routeOnly,$published($city+$sparse,$city+$destination+$sparse),['customer','Первый вариант']],'no_request');
$run([$routeOnly,$published($city+$sparse,$city+$destination+$sparse),['customer','Второй вариант']],'compared','partial');
$legacy=Manager3OfferComparison::evaluate([
    ['id'=>1,'role'=>'customer','text'=>'Из Казани 12 января','at'=>$now-180],
    ['id'=>2,'role'=>'manager','text'=>$body,'at'=>$now-100]],$now,true);
if (($legacy['status'] ?? '')!=='no_request') throw new RuntimeException('legacy comparison changed');
$answers=static function(array $params) use($qa): array {
    $rows=[];
    foreach ($params as $field=>$value) {
        $rows[]=['ai',$qa[$field] ?? 'Сколько лет детям?'];
        $rows[]=['customer',$value,['questionnaire_only'=>true]];
    }
    return $rows;
};
$base=['date'=>'12.01.27г','city'=>'Казань','adults'=>'2','children'=>'Нет'];
$short=$answers($base);
$run([...$short,$quote],'compared','partial');
$run([...$short,$quote,['customer','Спасибо!',['questionnaire_only'=>true]],$cheaper],'compared','partial');
$run([...$short,$quote,['customer','Спасибо!',['questionnaire_only'=>true]]],'compared','partial');
$run([...$short,$quote,['customer','Спасибо, теперь нужны другие даты',['questionnaire_only'=>true]]],'unverified');
$run([...$short,['customer','Спасибо',['questionnaire_only'=>true,'verified'=>false]],$quote],'unverified');
$run([...$short,['customer','3*. 4*.',['questionnaire_only'=>true]],$quote],'compared','partial');
$run([...$answers(['date'=>'Январь 2027']+$base),$quote],'compared','partial');
$run([...$answers(['date'=>'Январь 2026']+$base),$quote],'unverified');
$run([...$answers(['date'=>'12 - 21 января']+$base),$quote],'compared','partial');
$run([...$answers(['date'=>'31-34 января']+$base),$quote],'unverified');
$run([...$answers(['date'=>'12.01.27г','city'=>'Казань','country'=>'Египет','adults'=>'1и 1ребёнок 7','nights'=>'6_7']),$quote],'compared','mismatch',true);
$run([...$answers(['date'=>'12.01.27г','city'=>'Казань','country'=>'Египет','adults'=>'1и 1ребёнок 21','nights'=>'6_7']),$quote],'unverified');
$run([...$answers(['country'=>'Фукуок','nights'=>'6_7']+$base),$quote],'compared','mismatch',true);
$run([...$answers(['city'=>'Н.Новгород','country'=>'Египет','nights'=>'6_7']+$base),$quote],'compared','mismatch',true);
$run([...$answers(['date'=>'Египет с 12 по 21 января,1 взрослый и 1 ребёнок 6 лет','city'=>'Казань','nights'=>'7']),$quote],'compared','mismatch',true);
$run([...$answers(['date'=>'12,13 января на 6-7 ночей к теплому морю 1 вз и 1 реб 6 лет','city'=>'Казань','country'=>'Египет']),$quote],'compared','mismatch',true);
$run([['customer','Египет с 12 по 21 января,1 взрослый и 1 ребёнок 6 лет'],$quote],'compared','mismatch',true);
$run([['customer','Нячанг с 12.01 на двоих'],$quote],'compared','mismatch',true);
$run([['customer','Из Казани'],['customer','Вылет с 11,01 в любой день до 15.01'],$quote],'compared','partial');
$run([['customer','Из Казани'],['customer','Вылет с 16,01 в любой день до 15.01'],$quote],'no_request');
$period[1]=['customer','12-21 января'];
$period[3]=['customer','Вылететь 12 января вернуться 21 января'];
$period[5]=['customer','Не принципиально'];
$run([...$period,$quote],'compared','match',true);
$run([...$period,$cheaper],'compared','partial',true);
$period[3]=['customer','Вылететь 12 января вернуться 22 января'];
$run([...$period,$quote],'unverified');
$compact="12.01, 7н, Palm Hotel 4*, AI - Все включено, 120 000 RUB\nПодробнее здесь: ".$url;
$run([$ask,['manager',$compact]],'compared','partial');
$run([$ask,['manager',$compact],['customer','Первый вариант']],'changed');
$run([$ask,['manager',str_replace('12.01','31.02',$compact)]],'no_options');
$run([$ask,['manager',"нет мест\n".$compact]],'no_options');
$run([$ask,['manager',$compact."\n🔥 170 000 RUB"]],'no_options');
$simple="🌴 Palm 4*\n📅 12.01 на 7+1 ночей\n🔥 170 000 RUB";
$run([$ask,['manager',$simple]],'compared','partial');
$run([$ask,['manager',str_replace('7+1','8',$simple)."\n".str_replace('12.01','13.01',$simple)]],'compared','mismatch');
$run([$ask,['manager',$simple."\n📅 15.01 на 7 ночей"]],'no_options');
$run([$ask,['manager',$simple." за человека"]],'no_options');
$run([['customer','Казань 12 января'],['manager',$simple]],'no_request');
$run([$ask,['manager',"🏩 Отель: Palm\n✈️ Вылет: 12.01\n🌛 Ночей: 7\n🛬 Обратно: 19.01\n🔥 Цена: 170 000 RUB за тур"]],'compared','partial');
$period[2]=['ai','Вам нужно вылететь 12.01.2027 и вернуться 21.01.2027 или можно вылететь в любой день с 12.01.2027 по 21.01.2027?'];
$period[3]=['customer','В любой день'];
$run([...$period,$cheaper],'compared','match',true);
$period[2][1]=str_replace('21.01','20.01',$period[2][1]);
$run([...$period,$cheaper],'unverified');
$run([...$answers(['date'=>'12,01,2027','city'=>'Казань','adults'=>'1и 1ребенок 14лет','nights'=>'от 6 до 8']),$quote],'compared','mismatch');
$run([...$answers(['date'=>'Январь']+$base),['ai',$qa['date']],['customer','12.01.27'],$quote],'compared','partial');
$run([...$answers(['date'=>'Январь']+$base),['ai',$qa['date']],['customer','12.02.27'],$quote],'unverified');
$group=['date'=>'12.01.2027','city'=>'Н.Новгород','country'=>'Египет','adults'=>'2 взрослых 2 ребенок 16лет8 лет','nights'=>'6_7'];
$run([...$answers($group),$quote],'compared','mismatch');
$run([...$answers(['adults'=>'Двое взрослых и дети 14 и 11 лет']+$group),$quote],'compared','mismatch');
foreach (['2 взрослых 2 ребенка 16 лет','2 взрослых 2 ребенка 18лет8 лет','2 взрослых 2 ребенка 6или8 лет',
    '2 взрослых 2 ребенка 6лет8 лет и бабушка','2 взрослых 2 ребенка 68 лет','2 взрослых и дети 1,5 лет'] as $unclear) {
    $run([...$answers(['adults'=>$unclear]+$group),$quote],'unverified');
}
$run([...$answers(['date'=>'С 12 января по 20 января 2027'.PHP_EOL.'2 взрослых 2 детей','city'=>'Казань','ages'=>'11 и 7']),$family],'compared','mismatch');
$run([...$answers(['date'=>'С 20 января по 12 января 2027'.PHP_EOL.'2 взрослых 2 детей','city'=>'Казань','ages'=>'11 и 7']),$quote],'unverified');
$run([...$answers(['date'=>'С 12 января 7 дней','city'=>'Казань','adults'=>'Двое взрослых и дети 14 и 11 лет','nights'=>'от 6 до 7']),$family],'compared','mismatch');
$run([...$answers(['children'=>'Нет детей','country'=>'Египет','nights'=>'7']+$base),$quote],'compared','match',true);
$run([...$answers(['children'=>'Ребенок 9 лет','country'=>'Египет','nights'=>'7']+$base),$family],'compared','partial');
$run([...$answers(['children'=>'Ребенок 7 лет','country'=>'Египет','nights'=>'7']+$base),$family],'compared','partial');
$run([...$answers(['children'=>'Ребенок 19 лет','country'=>'Египет']+$base),$family],'unverified');
foreach (['Сочи'=>'Россия','Коломбо'=>'Шри-Ланка'] as $resort=>$country) {
    $form=$answers(['country'=>$resort,'nights'=>'7']+$base);
    $run([...$form,['manager',str_replace('Египет, Хургада',$country.', '.$resort,$body)]],'compared','match',true);
    $run([...$form,['manager',str_replace('Египет, Хургада',$country,$body)]],'compared','partial');
    $run([...$form,$quote],'compared','mismatch',true);
}
$askAgain=['ai','Вам нужно вылететь 12.01.2027 и вернуться 21.01.2027 или можно вылететь в любой день с 12.01.2027 по 21.01.2027?'];
$window=[['ai',$qa['date']],['customer','12.01.2027-21.01.2027'],$askAgain,['customer','В любой день можно вылететь'],
    ...$answers(['city'=>'Казань','country'=>'Египет','adults'=>'2','children'=>'Нет','nights'=>'7']),$askAgain];
$run([...$window,['customer','Можно вылететь в любой день с 12.01.2027 по 21.01.2027'],$quote],'compared','match',true);
$run([...$window,['customer','Можно вылететь в любой день с 12.01.2027 по 22.01.2027'],$quote],'unverified');
$run([...$window,['customer','Даты поездки'],$quote],'unverified');
// A manager's explicit calendar substitution is evidence even when the
// external page has no usable snapshot. Never infer a price or a live match.
$move=$url."\nПо датам вылета: к сожалению, 14 февраля вылетов нет. Ближайший доступный вариант — 13 февраля, "
    .'но туров на 8 ночей также нет, доступны варианты на 9 ночей.';
$shortStay=$url."\nОбратите внимание: к сожалению, вариантов с возвращением 16-го числа нет. "
    .'На данный момент доступны только туры продолжительностью 5 ночей с возвращением 13-го числа.';
$askMove=['customer','Из Казани с 14 февраля на 8 ночей'];
$nightsRetry=['ai','Вы указали срок поездки в днях. Сколько ночей нужно в отеле? Напишите, например, «6 ночей».'];
$days=$answers(['date'=>'14.02.2027','city'=>'Казань','country'=>'Тайланд- Паттайя','adults'=>'2 взр','nights'=>'На 9 дней']);
$confirmed=['customer','8',['questionnaire_only'=>true]];
$nightForm=$answers(['date'=>'14.02.2027','city'=>'Казань','country'=>'Египет','adults'=>'2','nights'=>'8']);
$run([...$nightForm,['manager',$move]],'compared','mismatch');
$run([...$nightForm,$quote],'unverified');
$run([...$days,$nightsRetry,$confirmed,['manager',$move]],'compared','mismatch');
$run([...$days,$nightsRetry,['customer','9',['questionnaire_only'=>true]],['manager',$move]],'no_options');
$run([...$days,$nightsRetry,['customer','8',['verified'=>false]],['manager',$move]],'unverified');
$run([...$days,$nightsRetry,$confirmed,$quote],'unverified');
$run([$nightsRetry,$confirmed,['manager',$move]],'unverified');
$firstCity=['ai','Вы указали два города вылета. Какой из них взять для первого подбора?'];
$choices=$answers(['date'=>'12.01.2027-15.01.2027 вылет','city'=>'Казань или Москва']);
$rest=$answers(['country'=>'Египет','adults'=>'2','children'=>'Нет','nights'=>'7']);
$run([...$choices,$firstCity,['customer','Казань'],...$rest,$quote],'compared','match',true);
$run([...$choices,$firstCity,['customer','Уфа'],...$rest,$quote],'unverified');
$run([...$choices,$firstCity,['customer','Казань',['verified'=>false]],...$rest,$quote],'unverified');
$directChange=$url."\nНа 14 февраля вылетов нет. Предлагаю вылет 13 февраля на 9 ночей.";
$run([$askMove,['manager',$directChange]],'compared','mismatch');
$run([['customer','С 13 по 15 февраля на 8 ночей'],['manager',$directChange]],'no_options');
$run([$askMove,['manager',$move]],'compared','mismatch');
$run([$askMove,['manager',$move],['customer','Теперь в Турцию']],'changed');
$run([$askMove,['manager',$move,['verified'=>false]]],'unverified');
$run([$askMove,['manager',$move],['customer','Второй вариант']],'changed');
$run([['customer','С 17 февраля на 8 ночей'],['manager',$move]],'no_options');
$run([['customer','С 13 по 15 февраля на 8 ночей'],['manager',$move]],'no_options');
$run([['customer','С 14 февраля на 7 ночей'],['manager',$move]],'no_options');
$stay=[['ai','Когда планируете отдых? Можно указать примерные даты.'],['customer','С 8.01.2027 по 16.01.2027']];
$run([...$stay,['manager',$shortStay]],'compared','mismatch');
$run([...$stay,['manager',str_replace('16-го','18-го',$shortStay)]],'no_options');
foreach ([$move,$shortStay] as $change) {
    if (!Manager3OfferComparison::declaredChange($change)) throw new RuntimeException('missed date substitution');
    foreach (['Если '.$change,$change.'?',str_replace($url,'',$change),$change.' Уже забронировали.',
        $change.' Еще варианты: '.$url,'«'.$change.'»'] as $unsafe) {
        if (Manager3OfferComparison::declaredChange($unsafe)) throw new RuntimeException('ambiguous date substitution');
    }
}
foreach ([str_replace('14 февраля','13 февраля',$move),str_replace('14 февраля','31 февраля',$move),
    str_replace('16-го','13-го',$shortStay)] as $unsafe) {
    if (Manager3OfferComparison::declaredChange($unsafe)) throw new RuntimeException('invalid substitution');
}
$run([['customer','Сколько стоит тур со 12-ого января?'],['customer','На 7 ночей'],$quote],'compared','match',true);
// A request for two people does not tell us whether either is a child.
$two=['customer','Сколько будет стоить тур на двоих со 12-ого января?'];
$run([$two,$linked($page)],'compared','partial');
$run([$two,$linked(['offers'=>[['adults'=>1,'children'=>1]+$pageOption]]+$page)],'compared','partial');
$run([$two,$linked(['offers'=>[['adults'=>3]+$pageOption]]+$page)],'compared','mismatch');
$run([$two,$linked(['offers'=>[['date_from'=>null]+$pageOption]]+$page)],'no_options');
$run([$two,$quote],'compared','partial');
$run([$two,['customer','На 7 ночей'],$quote],'compared','partial');
// A strict form can verify the departure city, duration and party on one
// undated imported variant. Such a partial check never modifies the odds.
$thai=$answers(['date'=>'С 12 января','city'=>'Казань','country'=>'Тай','adults'=>'2','children'=>'Нет','nights'=>'7']);
$thin=['date_from'=>null]+$pageOption;
$atPage=['observed_at_unix'=>$now-1000+count($thai)*10,'offers'=>[$thin]]+$page;
$run([...$thai,$linked($atPage)],'compared','partial');
$run([...$thai,$linked(['offers'=>[['adults'=>null,'children'=>null]+$thin]]+$atPage)],'no_options');
$run([...$thai,$linked(['offers'=>[['adults'=>3]+$thin]]+$atPage)],'no_options');
$run([...$thai,$linked(['offers'=>[['nights'=>6]+$thin]]+$atPage)],'no_options');
$run([...$thai,$linked(['offers'=>[['departure'=>'Москва']+$thin]]+$atPage)],'no_options');
$run([...$thai,$linked(['offers'=>[['hotel'=>'Other Palm','adults'=>3]+$thin,['nights'=>6]+$thin]]+$atPage)],'no_options');
$run([...$thai,$linked($atPage),['customer','А если на другие даты?']],'changed');
// A second card missing its date must not erase a verified partial
// comparison on the first. Keep unknown fields and totals unconfirmed.
$noParty=['adults'=>null,'children'=>null]+$pageOption;
$otherUndated=['hotel'=>'Other Palm','date_from'=>null]+$noParty;
$withUndated=static fn(array $o)=>$linked(['offers'=>[$o,$otherUndated]]+$atPage);
$run([...$thai,$linked(['offers'=>[$noParty]]+$atPage)],'compared','partial');
$run([...$thai,$withUndated($noParty)],'compared','partial');
$run([...$thai,$withUndated($noParty),$secondChoice],'no_options');
$run([...$thai,$withUndated($noParty),['customer','А если на другие даты?']],'changed');
foreach ([['departure'=>'Самара'],['date_from'=>'2027-01-13'],['date_from'=>'2026-12-22'],['nights'=>6]] as $change) {
    $run([...$thai,$withUndated($change+$noParty)],'no_options');
}
$run([...$thai,$withUndated(['adults'=>3]+$pageOption)],'no_options');
$run([...$thai,$withUndated(['children'=>1]+$pageOption)],'no_options');
$datedParty=[['customer','В Египет с 12 января'],['customer','2 взрослых']];
$withParty=static fn(array $o)=>$linked(['observed_at_unix'=>$now-979,'offers'=>[$o,$otherUndated]]+$page);
$run([...$datedParty,$withParty($pageOption)],'compared','partial');
$run([...$datedParty,$withParty($noParty)],'no_options');
$run([...$datedParty,$withParty(['adults'=>3]+$pageOption)],'no_options');
$run([...$datedParty,$withParty(['children'=>1]+$pageOption)],'no_options');
$run([...$datedParty,$withParty(['date_from'=>'2027-01-13']+$pageOption)],'no_options');
$run([...$datedParty,$withParty($pageOption),['customer','Теперь в Турцию']],'changed');
$pricedPair=static fn(array $o)=>$linked(['observed_at_unix'=>$now-969,'offers'=>[$otherUndated,$o]]+$page);
$run([...$datedParty,$limit,$pricedPair($pageOption)],'no_options');
$run([...$datedParty,$limit,$pricedPair(['amount'=>230000,'display_rub'=>230000]+$pageOption)],'no_options');
$run([...$datedParty,$limit,$pricedPair(['amount'=>210000,'display_rub'=>210000]+$pageOption)],'compared','partial');
// A verified one-message request may give a departure tolerance and
// hotel nights on separate lines. Check dates only, never infer a tariff.
$calendarQuote=['manager',"🌴 Test Bay 4*\n📅 13.02 на 8 ночей\n🔥 170 000 RUB"];
$flex="Ищем Египет\nС 11.02 +-2дня\nНа 8-9 ночей\nЦентр или рядом с пляжем";
$blocked=['ai',$qa['date']];
$unknown=['customer','',['verified'=>false]];
$prefix=[$blocked,$unknown,['ai',ManagerRequestService::onlineMessageText(true)]];
$run([...$prefix,['customer',$flex],$calendarQuote],'compared','partial');
$run([['customer',str_replace('+-2дня','± 3 дня',$flex)],$calendarQuote],'compared','partial');
foreach (['не с 11.02 +-2дня','до 11.02 +-2дня','С 31.02 +-2дня','С 11.02 +2дня','С 11.02 +-0дней',
    'С 11.02 +-2дня или с 14.02','С 11.02 +-2дня, возврат 15.02'] as $bad) {
    $run([...$prefix,['customer',str_replace('С 11.02 +-2дня',$bad,$flex)],$calendarQuote],'unverified');
}
$run([...$prefix,['customer',$flex,['verified'=>false]],$calendarQuote],'unverified');
$run([...$prefix,['customer',$flex,['questionnaire_only'=>true]],$calendarQuote],'unverified');
$run([...$prefix,['customer',$flex],$calendarQuote,['customer','А если на другие даты?']],'changed');
$run([...$prefix,['customer',str_replace('+-2','+-1',$flex)],$calendarQuote],'unverified');
$run([...$prefix,['customer',str_replace('8-9','9-11',$flex)],$calendarQuote],'unverified');

$run([['customer',strstr($flex,"\nЦентр",true)],$calendarQuote],'compared','partial');
foreach (['Обратный рейс','Больше не ищем','Только не','Возвращение'] as $bad) {
    $run([...$prefix,['customer',$bad."\n".$flex],$calendarQuote],'unverified');
}
// A separate early-booking question does not supply or replace a city.
$pricing=$answers(['date'=>', с 13 февраля','city'=>'Казань','country'=>'Египет','adults'=>'2','children'=>'Нет','nights'=>'8']);
array_splice($pricing,3,0,[['customer','Отель Пример цена по раннему бронированию?',['questionnaire_only'=>true]]]);
$pricing[]=['ai',ManagerRequestService::onlineMessageText(true)];
$pay=['customer','Спасибо за ответ, при раннем бронировании как происходит оплата?',['questionnaire_only'=>true]];
$run([...$pricing,$calendarQuote],'compared','partial');
$run([...$pricing,$calendarQuote,$pay,['manager','По договору.'],['customer','👌',['questionnaire_only'=>true]]],'compared','partial');
$run([...$pricing,$calendarQuote,['customer','А можно изменить даты?',['questionnaire_only'=>true]]],'unverified');
foreach ([2,3,4,5,11,12] as $at) {
    $invalid=$pricing;
    $invalid[$at][2]['verified']=false;
    $run([...$invalid,$calendarQuote],'unverified');
}
foreach (['Из Уфы','Уже купили','Уже купили цена по раннему бронированию?','Вылет из Уфы цена по раннему бронированию?','Вместо июня цена по раннему бронированию?','С 14.03 цена по раннему бронированию?'] as $noise) {
    $invalid=$pricing;
    $invalid[3][1]=$noise;
    $run([...$invalid,$calendarQuote],'unverified');
}
$run([...$pricing,['manager',str_replace('13.02','16.02',$calendarQuote[1])]],'unverified');
$run([...$pricing,['manager',str_replace('8 ночей','6 ночей',$calendarQuote[1])]],'unverified');
$stale=$pricing;
foreach ($stale as &$entry) $entry[2]['at']=$now-20*86400;
unset($entry);
$run([...$stale,$calendarQuote],'unverified');
// A late fragment after an unavailable prompt cannot certify a full match.
$interrupted=$pricing;
foreach ($interrupted as &$entry) unset($entry[2]);
unset($entry);
$inclusive="📅 13.04 на 8 ночей\n🌴 Blue Resort 4*\n🔥 170 000 RUB\n📅 14.04 на 8 ночей\n🌴 North Bay 5*\n🔥 210 000 RUB\n"
    ."Подробнее здесь: https://qui-quo.ru/TT00-TT01\n✈️ В стоимость включено: авиаперелёт, проживание, питание, трансфер, страховка.";
$run([...$interrupted,['manager',$inclusive]],'unverified');
$interrupted[9]=['ai','',['verified'=>false]];
$run([...$interrupted,['manager',$inclusive]],'unverified');
$run([...$interrupted,['manager',str_replace('.04','.02',$inclusive)]],'unverified');
$run([...$interrupted,...$pricing,$calendarQuote],'compared','partial');

// Require independent confirmation of the chosen city and party, not a
// tariff inferred from a child's age. A single viable alternative vetoes it.
(static function() use ($run,$qa,$body): void {
    $dispatch=['ai',ManagerRequestService::onlineMessageText(true)];
    $origin=[['ai',$qa['city']],['customer','Казань, Самара, Москва'],['ai',$qa['city']],['customer','Самара']];
    $family=[...$origin,['ai',$qa['adults']],['customer','1'],['ai',$qa['children']],['customer','Да, 2 ребенка 6 и 12 лет'],
        ['ai',$qa['nights']],['customer','7'],$dispatch,['manager','Какая страна интересует?'],['customer','Турция, Египет']];
    $other=str_replace('2 взрослых','2 взрослых 2 ребенка (возраст 6, 12)',$body);
    $sameSize=str_replace('2 взрослых','1 взрослый',$other);
    $run([...$family,['manager',$other]],'compared','mismatch');
    $run([...$family,['manager',$other."\n".$sameSize]],'unverified');
    $run([...$family,['manager',$other."\n".str_replace('Казани','Самары',$other)]],'unverified');
    $run([...$family,['manager',str_replace('2 взрослых 2 ребенка (возраст 6, 12)','семейный номер',$other)]],'unverified');
    foreach ([0,1,2,3,4,5,6,7,8,9,10,11,12] as $at) {
        $invalid=$family;
        $invalid[$at][2]['verified']=false;
        $run([...$invalid,['manager',$other]],'unverified');
    }
    foreach ([3=>'Уфа',7=>'Да, 2 ребенка 6 и 22 лет',12=>'В Египет, но нас уже четверо'] as $at=>$replacement) {
        $invalid=$family;
        $invalid[$at][1]=$replacement;
        $run([...$invalid,['manager',$other]],'unverified');
    }
})();
// A counterproposal above a confirmed ceiling. Never transfer an earlier tariff to a new list.
$priorBatch=['manager',"🌴 Blue Island 3⭐\n📅 08.04 на 8 ночей\n🔥 196 700 ₽\nhttps://qui-quo.ru/TT00-TT11"];
$thread=[['customer','3 взрослых 6-14 апреля'],['customer','Бюджет 180–220'],$priorBatch,
    ['customer','Нравится первый вариант'],['manager','Там есть детская площадка.'],
    ['customer','Какие цены на 5 звёзд?'],['customer','Можно посмотреть ещё отели с бассейном?']];
$more="В бюджете до 220 000 рублей это все варианты. Если допускаете увеличение бюджета, предлагаю такие отели:\n\n"
    ."🌴 Garden Hotel 4 — 225 000 ₽\n🌴 Quiet Bay 5— 243 500 ₽\n\n📅 Вылет 09.04, 8 ночей.\n\n"
    ."Все варианты и подробности: https://qui-quo.ru/TT01-TT02";
$counter=[...$thread,['manager',$more]];
if ($run($counter,'compared','mismatch')!==['fit'=>'mismatch','offer_id'=>8,'status'=>'compared','fresh'=>false]) {
    throw new RuntimeException('alternative must have no price, urgency or booking evidence');
}
foreach ([
    ['225 000','220 000'],['225 000','215 000'],['5—','5— от'],['225 000 ₽','225 000 ₽ за двоих'],
    ['243 500 ₽','по запросу'],['до 220','до 205'],['09.04','10.05'],['09.04','31.04'],['09.04','09.12'],
    ['увеличение','снижение'],['рублей','евро'],['рублей','рублей на человека'],
    ['Garden Hotel','нет мест'],['Quiet Bay','Уточняем'],['🌴 Garden Hotel','Garden Hotel'],
] as [$needle,$replacement]) $run([...$thread,['manager',str_replace($needle,$replacement,$more)]],'no_options');
foreach (['Мы передумали','Сменились даты','Лимит повышаем','Теперь на одного','И за человека?','До 250 тысяч',
    'Готовы увеличить бюджет','Нам уже не нужно','Посмотрим на детей'] as $reply) {
    $run([...$thread,['customer',$reply],['manager',$more]],'no_options');
}
$run([...$counter,['customer','Берём!']],'no_options');
$run([['manager',$more]],'no_options');
$run([['customer','3 взрослых 6-14 апреля'],['customer','Бюджет 180–220'],['manager',$more]],'no_options');
foreach (['verified'=>false,'questionnaire_only'=>true] as $k=>$v) foreach (range(0,6) as $i) {
    $broken=$counter;
    $broken[$i][2]=[$k=>$v];
    $run($broken,'no_options');
}
echo "OK $n offer comparisons\n";
