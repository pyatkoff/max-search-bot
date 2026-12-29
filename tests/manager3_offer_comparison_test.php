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
echo "OK $n offer comparisons\n";
