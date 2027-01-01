<?php
declare(strict_types=1);
// The customer asks how to proceed, but has not agreed to book.
(static function()use($pdo,$seed,$testCards,$stamp,$utc,$now,$later,$selection) {
    foreach ([931,932,933,934,935] as $cid) {
        $intent=$cid===934?'Пока просто думаем.':'Если решим забронировать, вам сюда писать?';
        $seed($cid,'offer_sent',3,$intent,null,'Да.');
        foreach ([
            5=>[true,$selection],
            4=>[false,'Уточните, перелёт прямой?'],
            3=>[true,'Прямой.'],
            2=>[false,$cid===935?'Спасибо, уже купили':'До какого времени действует эта цена?'],
            1=>[true,'Точно не могу сказать.'],
        ] as $n=>[$sent,$text]) {
            $at=$later-120-120*$n;
            $type=$sent?"'outbound','manager'":"'inbound','customer'";
            $sender=$sent?(($cid===932 && $n===3)?'2':'1'):'guest'.$cid;
            $receipt=$cid===933 && $n===5?'':'receipt'.$cid.$n;
            $pdo->mutate("INSERT INTO messages VALUES(".($cid*100-$n).",$cid,$type,".$pdo->quote($text).",
                '".$utc($at)."','telegram',".$pdo->quote($stamp($at)).",'$sender','$receipt')");
        }
    }
    $link="Перейдите по ссылке, чтобы рассмотреть варианты Вашего отдыха: https://example.invalid/itinerary";
    $seed(936,'working',10,'Хочу во Вьетнам, один, с 29 декабря, на 7-10 дней, завтрак.',null,$link);
    $seed(937,'working',10,'Хочу во Вьетнам из Москвы с 29 декабря, на 7 ночей.',null,'Спасибо. https://example.invalid/');
    $seed(938,'working',10,'Хочу во Вьетнам из Москвы с 29 мая, на 7 ночей.',null,$link);
    $cards=$testCards($now);
    $team=array_column(Manager3IdeaFeed::page($pdo,2,'admin',$utc($now)),null,'id');
    foreach ([931=>'terms',936=>'opportunity'] as $id=>$kind) {
        preparedReplyCheck('Review verified purchase interest without promoting it to an order '.$id,
            ($cards[$id]['idea']['sales_check']??null)===$kind && $cards[$id]['turn']===null
            && $cards[$id]['idea']['action']==='check_offer' && !$cards[$id]['idea']['ghost']
            && $cards[$id]['sort']===$team[$id]['sort'] && $cards[$id]['idea_lane']==='sale');
    }
    foreach ([932,933,934,935,937,938] as $id)
        preparedReplyCheck('No promotion after a conflict or incomplete proof '.$id,
            !isset($cards[$id]['idea']['sales_check']) && !isset($team[$id]['idea']['sales_check']));
    $pdo->mutate("UPDATE conversations SET status='closed',closed_at='2026-12-20 10:00:00' WHERE id BETWEEN 931 AND 938");
})();
