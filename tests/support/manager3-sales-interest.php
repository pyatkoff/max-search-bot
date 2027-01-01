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

    // The customer's own direct question owns the interest. A shared offer
    // can limit its lifetime, never supply a quote or a requested departure.
    $day=86400;
    $seed(939,'working',4,'Интересует отдых на море');
    $copy="Тур на 2 взрослых с вылетом из Омска:\n31.12, 8+1 ночей\n";
    $offer=$copy.str_replace('2 взрослых','3 взрослых',$copy);
    $at=$later-30;
    $pdo->mutate("INSERT INTO messages VALUES
        (93902,939,'inbound','customer',".$pdo->quote($offer).",'".$utc($at)."','telegram',"
            .$pdo->quote($stamp($at,['forwarded'=>true])).",'guest939','shared'),
        (93903,939,'inbound','customer','Как оформить этот тур?','".$utc($later)."','telegram',"
            .$pdo->quote($stamp($later)).",'guest939','question')");
    $view=static fn(int $time,int $actor=1)=>array_column(Manager3IdeaFeed::page($pdo,$actor,
        $actor===1?'manager':'admin',$utc($time)),null,'id')[939]??[];
    foreach ([$now-1,$now,$later+7*$day-1] as $i=>$time) {
        $card=$view($time);
        $team=$view($time,2);
        preparedReplyCheck("Only the actual unanswered question survives the three-day cutoff in both queues $i",
            ($card['idea_lane']??null)==='both' && $card['idea']['action']==='check_offer' && $card['turn']===93903
            && $card['idea_next']==='reply' && !isset($card['idea']['departure_soon']) && $card['sort'][1]===5
            && $card['sort']===$team['sort'] && $card['idea_lane']===$team['idea_lane']);
    }
    $week=$later+7*$day;
    $expires=strtotime('2026-12-30 21:00:00 UTC');
    foreach ([$week,$expires-1] as $time) {
        $card=$view($time);
        preparedReplyCheck('Only an internal check survives a week with an unexpired shared option',
            ($card['idea_lane']??null)==='sale' && $card['idea_next']==='review' && $card['turn']===null
            && $card['idea']===['action'=>'check_booking','reason'=>'review','ghost'=>false,'sales_check'=>'checkout']
            && $card['sort']===$view($time,2)['sort'] && !isset($card['review_key']));
    }
    preparedReplyCheck('The date expires at Moscow midnight without dropping the pending turn',
        !empty($view($expires)['idea']['unanswered']));
    $pdo->mutate("DELETE FROM messages WHERE id IN (93900,93901);
        INSERT INTO conversation_events(id,conversation_id,event_type,actor_type,payload_json,created_at)
            VALUES(4940,939,'waiting_manager','customer',".$pdo->quote($stamp($at-15)).",'".$utc($at-15)."');
        UPDATE conversations SET status='waiting_manager',manager_id=NULL WHERE id=939");
    $waiting=$view($now);
    preparedReplyCheck('A current unanswered question before assignment retains assignment only, in both queues',
        ($waiting['idea_lane']??null)==='both' && $waiting['idea_next']==='assign' && $waiting['idea']['action']==='assign'
        && !$waiting['idea']['ghost'] && $waiting['sort']===$view($now,2)['sort'] && $view($week)['idea_next']==='review');
    $pdo->mutate("UPDATE conversations SET status='manager',manager_id=1 WHERE id=939");
    preparedReplyCheck('Assignment keeps the original unaddressed question after the shared itinerary',
        $view($now)['idea_next']==='reply' && $view($now)['turn']===93903);
    $pdo->mutate("UPDATE messages SET metadata_json=".$pdo->quote($stamp($later,['linked_message'=>['type'=>'reply']]))."
        WHERE id=93903");
    preparedReplyCheck('The direct question can reply to a shared message without borrowing the quoted content',
        ($view($now)['idea_lane']??null)==='both' && $view($week)['idea_next']==='review');
    $pdo->mutate("UPDATE messages SET metadata_json=".$pdo->quote($stamp($later))." WHERE id=93903");
    $pdo->mutate("UPDATE messages SET text=REPLACE(text,'31.12','18.12') WHERE id=93902");
    preparedReplyCheck('An expired option cannot extend an old question',!empty($view($now)['idea']['unanswered']));
    $pdo->mutate("UPDATE messages SET text='Подборка' WHERE id=93902");
    preparedReplyCheck('No open-ended follow-up from an undated shared message',!empty($view($week)['idea']['unanswered']));
    $pdo->mutate("UPDATE messages SET text=".$pdo->quote($copy.str_replace('31.12','29.12',$copy))." WHERE id=93902");
    preparedReplyCheck('A choice between two dates supplies no single deadline',!empty($view($week)['idea']['unanswered']));
    $pdo->mutate("UPDATE messages SET text=".$pdo->quote($offer)." WHERE id=93902;
        INSERT INTO manager_send_attempts(conversation_id,state) VALUES(939,'pending')");
    preparedReplyCheck('An uncertain answer blocks both extensions',
        !empty($view($now)['idea']['backlog']) && !empty($view($week)['idea']['backlog']));
    $pdo->mutate("DELETE FROM manager_send_attempts WHERE conversation_id=939;
        INSERT INTO conversation_events(id,conversation_id,event_type,actor_type,payload_json)
            VALUES(4939,939,'conversation_reopened','manager',".$pdo->quote($stamp($later+30)).")");
    preparedReplyCheck('A new session cannot inherit the earlier booking question',
        !isset($view($now)['idea_lane']) && !isset($view($week)['idea_lane']));
    $pdo->mutate("UPDATE conversation_events SET payload_json=".$pdo->quote($stamp($later-1))." WHERE id=4939");
    preparedReplyCheck('A shared itinerary from before a restart cannot extend the new question beyond a week',
        ($view($now)['idea_lane']??null)==='both' && !isset($view($week)['idea_lane']));
    $pdo->mutate("DELETE FROM conversation_events WHERE id=4939;
        UPDATE messages SET metadata_json=".$pdo->quote($stamp($later,['forwarded'=>true]))." WHERE id=93903");
    preparedReplyCheck('A forwarded question itself cannot qualify for either extension',
        !isset($view($now)['idea_lane']) && !isset($view($week)['idea_lane']));
    $pdo->mutate("UPDATE messages SET metadata_json=".$pdo->quote($stamp($later))." WHERE id=93903");
    foreach (['Пока подумаем','Тур уже не актуален','Как проверить бронь?'] as $text) {
        $pdo->mutate("UPDATE messages SET text=".$pdo->quote($text)." WHERE id=93903");
        preparedReplyCheck('A pause, decline or status question cannot keep the earlier turn active',
            !isset($view($now)['idea_lane']) && !isset($view($week)['idea_lane']));
    }
    $pdo->mutate("UPDATE messages SET text='Как оформить этот тур?' WHERE id=93903;
        UPDATE conversations SET lead_outcome='won' WHERE id=939");
    preparedReplyCheck('A resolved sale cannot renew the booking question',
        !isset($view($now)['idea_lane']) && !isset($view($week)['idea_lane']));
    $pdo->mutate("UPDATE conversations SET lead_outcome=NULL WHERE id=939;
        INSERT INTO messages VALUES(93904,939,'outbound','manager','Отправил инструкции.',
        '".$utc($later+20)."','telegram',".$pdo->quote($stamp($later+20)).",'1','reply')");
    preparedReplyCheck('A manager reply ends the unanswered question in both periods',
        !isset($view($now)['idea_lane']) && !isset($view($week)['idea_lane']));
    $pdo->mutate("UPDATE conversations SET status='closed',closed_at='2026-12-20 10:00:00' WHERE id=939");
})();

// An unanswered request for the hotel links belongs to this delivery only.
// A flight footer and the offered amount cannot establish request fit or price.
(static function()use($pdo,$seed,$stamp,$utc,$now):void {
    $day=86400;
    $sent=$now-10*$day;
    $asked=$sent+5400;
    $package="✈️ Москва → Египет\n📅 09.02 на 🌙 7 ночей\n🌴 Synthetic Sands 4*\n🛌 standard, 2 взрослых\n🍽 AI\n🔥 243 000 RUB";
    $body=$package."\n".str_replace('Synthetic Sands','Synthetic Waves',$package)
        ."\nРейсы: туда 09.02 в 10:00, обратно 16.02 в 15:00";
    $seed(949,'offer_sent',10,'Подберите тур в Египет с 8 по 14 февраля на двоих из Москвы',null,$body);
    $ask='Добрый день! Ссылки на эти отэли можно, пожалуйста';
    $pdo->mutate("INSERT INTO messages VALUES(94902,949,'inbound','customer',".$pdo->quote($ask).",
        '".$utc($asked)."','telegram',".$pdo->quote($stamp($asked)).",'guest949','hotel-question')");
    $read=static fn(int $at,int $who=1)=>array_column(Manager3IdeaFeed::page($pdo,$who,
        $who===1?'manager':'admin',$utc($at)),null,'id')[949]??[];
    $week=$asked+7*$day;
    $end=$asked+14*$day;
    foreach ([299,300,3*$day,7*$day-1] as $age) {
        $card=$read($asked+$age);
        preparedReplyCheck("Only a real waiting link request supplies an urgent shortcut, age $age",
            ($card['idea_lane']??null)===($age<300?'sale':'both') && $card['idea_next']==='reply'
            && $card['turn']===94902 && $card['idea']['since']===gmdate('Y-m-d\TH:i:s\Z',$asked)
            && !isset($card['idea']['departure_soon']) && $card['sort']===$read($asked+$age,2)['sort']);
    }
    foreach ([$week,$now,$end-1] as $at) {
        $card=$read($at);
        preparedReplyCheck('At one week only a private offer check remains for the same forecast in both roles',
            ($card['idea_lane']??null)==='sale' && $card['idea_next']==='review' && $card['turn']===null
            && $card['idea']===['action'=>'check_offer','reason'=>'review','ghost'=>false]
            && $card['sort']===$read($at,2)['sort'] && !isset($card['review_key']) && !isset($card['urgent_sort']));
    }
    $value=null;
    $collect=static function($rows,$work,$inputs,$values,$settled,$entries,$gaps,$unsupported,$calibration)use(&$value):void {
        if (isset($values[949])) $value=Manager3ForecastCalibration::value($values[949],$calibration);
    };
    Manager3IdeaFeed::page($pdo,2,'admin',$utc($now),1,$page,$collect);
    preparedReplyCheck('The quote supplies no price or inferred decision to the common order',
        $value!==null && $read($now)['sort']===[-$value,8,-$asked,949]);
    preparedReplyCheck('The exact fourteen-day boundary leaves the turn in review',
        !empty($read($end)['idea']['unanswered']));
    $changed=static fn(string $text,int $mid=94902)=>$pdo->mutate("UPDATE messages SET text=".$pdo->quote($text)." WHERE id=$mid");
    $changed('Пришлите, пожалуйста, ссылки на отели из подборки.');
    preparedReplyCheck('A normal direct request also keeps its own private check',($read($now)['idea_lane']??null)==='sale');
    foreach (['Ссылки на отели не нужны','Можно ссылки на отели, если решим?', 'Спасибо, пока подумаем',
        'Не пишите больше','Пришлите ссылки на отели. Уже купили.','Как получить ссылку на оплату?'] as $i=>$text) {
        $changed($text);
        preparedReplyCheck("No active hotel check for a negative, uncertain, settled or unrelated turn $i",
            !isset($read($now)['idea_lane']));
    }
    $changed($ask);
    $changed(str_replace('09.02','22.12',$body),94901);
    $departure=strtotime('2026-12-21 21:00:00 UTC');
    preparedReplyCheck('A flight footer cannot extend an expired package beyond Moscow midnight',
        ($read($departure-1)['idea_lane']??null)==='sale' && !empty($read($departure)['idea']['unanswered']));
    $changed($body,94901);
    foreach (["external_message_id=''","sender_id='2'","metadata_json='{}'"] as $i=>$bad) {
        $pdo->mutate("UPDATE messages SET $bad WHERE id=94901");
        preparedReplyCheck("No check without the current owner's verified delivery $i",!isset($read($now)['idea_lane']));
        $pdo->mutate("UPDATE messages SET sender_id='1',external_message_id='out949',metadata_json="
            .$pdo->quote($stamp($sent))." WHERE id=94901");
    }
    $pdo->mutate("UPDATE conversations SET manager_id=2 WHERE id=949");
    preparedReplyCheck('Reassignment prevents carrying the old selection into a different scope',
        !$read($now) && !isset($read($now,2)['idea_lane']));
    $pdo->mutate("UPDATE conversations SET manager_id=1 WHERE id=949;
        INSERT INTO conversation_events(id,conversation_id,event_type,actor_type,payload_json)
            VALUES(4949,949,'conversation_reopened','manager',".$pdo->quote($stamp($sent+30)).")");
    preparedReplyCheck('A session boundary separates a selection from a later request',!isset($read($now)['idea_lane']));
    $pdo->mutate("UPDATE conversation_events SET event_type='manager_reassigned' WHERE id=4949");
    preparedReplyCheck('A reassignment still separates the turns after the owner has changed back',
        !isset($read($now)['idea_lane']));
    $pdo->mutate("DELETE FROM conversation_events WHERE id=4949;
        UPDATE messages SET sender_id='other' WHERE id=94902");
    preparedReplyCheck('A different sender cannot borrow the itinerary',!isset($read($now)['idea_lane']));
    $pdo->mutate("UPDATE messages SET sender_id='guest949',metadata_json="
        .$pdo->quote($stamp($asked,['forwarded'=>true]))." WHERE id=94902");
    preparedReplyCheck('Forwarded words cannot start this check',!isset($read($now)['idea_lane']));
    $pdo->mutate("UPDATE messages SET metadata_json=".$pdo->quote($stamp($asked))." WHERE id=94902;
        INSERT INTO manager_send_attempts(conversation_id,state) VALUES(949,'pending')");
    preparedReplyCheck('A pending answer blocks a second check',!isset($read($now)['idea_lane']));
    $pdo->mutate("DELETE FROM manager_send_attempts WHERE conversation_id=949;
        INSERT INTO conversation_events(id,conversation_id,event_type,actor_type,actor_id,payload_json)
            VALUES(4954,949,'manager_reply_queue','manager',1,".$pdo->quote($stamp($asked+5,
                ['current'=>['through_request_event_id'=>0,'through_message_id'=>94902]])).")");
    preparedReplyCheck('Manual queue clearance removes the outstanding request',!isset($read($now)['idea_lane']));
    $pdo->mutate("DELETE FROM conversation_events WHERE id=4954");
    preparedReplyCheck('The unresolved original turn remains admissible before a genuine answer',
        ($read($now)['idea_lane']??null)==='sale');
    $pdo->mutate("INSERT INTO messages VALUES(94903,949,'outbound','manager','Отель https://example.invalid/sands',
        '".$utc($asked+15)."','telegram',".$pdo->quote($stamp($asked+15)).",'1','hotel-answer')");
    preparedReplyCheck('A delivered answer removes the outstanding request',!isset($read($now)['idea_lane']));
    $pdo->mutate("UPDATE conversations SET status='closed',closed_at='2026-12-20 10:00:00' WHERE id=949");
})();
