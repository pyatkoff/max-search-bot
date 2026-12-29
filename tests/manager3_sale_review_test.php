<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__.'/manager3_offer_gap_test.php';
require_once __DIR__.'/../services/Manager3IdeaReminders.php';

// The response is delivered. A review is an internal check, never a new customer turn.
$quote=['manager',$two];
$opening=[['customer','Тур на двоих в январе'],$quote];
$question=['customer','Отлично, как можно купить этот тур?'];
$payment=['manager','Для оформления вышлем договор и ссылку на оплату'];
$test=static function(array $turns,bool $expected,string $name,int $age=86400) use($read):void {
    $item=$read($turns,$age);
    if (!empty($item['checkout'])!==$expected || isset($item['sale_state'])) throw new RuntimeException($name);
    echo "PASS $name\n";
};
$test([...$opening,$question,$payment],true,'purchase question with a delivered reply');
$test([...$opening,$question,['customer','/start',['type'=>'start']],$payment],true,'restart metadata');
$test([...$opening,['customer','Второй вариант понравился. Как оплата, можно ли сделать бронь?'],
    ['manager','Аванс 20%, остаток перед вылетом']],true,'choice and booking terms');
$test([...$opening,$question,$payment,['customer','Завтра отправлю, фото подойдет?'],
    ['manager','Да'],['customer','А трансфер и страховка включены?'],['customer','/start trip'],
    ['manager','Да, включены']],true,'a restart does not cancel an ongoing checkout');
$test([...$opening,['customer','Как происходит оплата при раннем бронировании?'],$payment],false,'exploratory payment question');
$test([...$opening,$question,$payment],false,'barely answered',300);
$test([...$opening,$question,$payment],false,'expired purchase signal',2*86400);
$test([$question,$payment],false,'no confirmed future selection');
$test([...$opening,['customer',$question[1],['forwarded'=>true]],$payment],false,'forwarded interest');
$test([...$opening,['customer',$question[1],['is_hidden'=>true]],$payment],false,'hidden interest');
$test([...$opening,$question,$payment,['customer','За багаж доплат не будет?'],['manager','Он включен']],true,'fee clarification');
$test([...$opening,['customer','А если я хочу купить этот тур?'],$payment],false,'hypothetical');
foreach (['Мы передумали','Оплатили','Мы ещё думаем','Давайте другой отель','Всё, купили у других',
    'Вопрос закрыт','Не пишите мне','Спасибо, сами вернёмся'] as $reply) {
    $test([...$opening,$question,$payment,['customer',$reply],['manager','Хорошо']],false,'superseded '.$reply);
}
foreach (['Вариант не понравился. Как вернуть аванс?', 'Отель подходит ли для бронирования?',
    'Раньше мы выбрали этот тур. Как вернуть аванс?'] as $text) {
    $test([...$opening,['customer',$text],$payment],false,'no affirmative choice '.$text);
}
foreach (['Оплата прошла','Бронь подтверждена','Оплата поступила', 'Бронирование подтверждено',
    'Подскажите, что решили?','Нет мест'] as $response) {
    $test([...$opening,$question,['manager',$response]],false,'closed or followed up '.$response);
}
$test([...$opening,$question,['manager',$payment[1],[],0,'12']],false,'different owner');
