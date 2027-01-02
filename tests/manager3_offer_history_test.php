<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require_once __DIR__.'/../services/Manager3OfferHistory.php';

final class OfferHistoryDb extends PDO
{
    public int $calls=0;
    public function prepare(string $query,array $options=[]): PDOStatement|false
    {
        ++$this->calls;
        return parent::prepare($query,$options);
    }
}
$db=new OfferHistoryDb('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec("CREATE TABLE conversations(id INTEGER PRIMARY KEY,project_key TEXT,channel TEXT,status TEXT,
    manager_id INTEGER,is_test INTEGER DEFAULT 0,closed_at TEXT,source_id INTEGER,customer_id INTEGER,
    customer_channel_id INTEGER,lead_outcome TEXT,external_chat_id TEXT);
    CREATE TABLE messages(id INTEGER PRIMARY KEY,conversation_id INTEGER,direction TEXT,sender_type TEXT,
    text TEXT,channel TEXT,metadata_json TEXT,sender_id TEXT,external_message_id TEXT);
    CREATE INDEX idx_messages_conversation ON messages(conversation_id,id);
    CREATE TABLE customer_channels(id INTEGER PRIMARY KEY,customer_id INTEGER,channel TEXT,project_key TEXT,
        external_user_id TEXT,external_chat_id TEXT);
    CREATE TABLE conversation_events(id INTEGER PRIMARY KEY,conversation_id INTEGER,event_type TEXT,payload_json TEXT);
    CREATE INDEX by_conversation ON conversation_events(conversation_id,event_type);
    CREATE TABLE modeled_conversion_profile_versions(id INTEGER PRIMARY KEY,project_key TEXT,platform TEXT,
        customer_key TEXT,conversation_id TEXT,journal_cursor INTEGER,observed_at_unix INTEGER,profile_json TEXT);
    CREATE INDEX ix_profile_scope_time ON modeled_conversion_profile_versions(project_key,platform,customer_key,conversation_id,id);
    CREATE TABLE modeled_conversion_profile_sources(project_key TEXT,source_kind TEXT,source_id INTEGER,
        platform TEXT,customer_key TEXT,conversation_id TEXT,journal_id INTEGER,source_status TEXT,PRIMARY KEY(project_key,source_kind,source_id));
    CREATE INDEX ix_profile_scope ON modeled_conversion_profile_sources(project_key,platform,customer_key,conversation_id,journal_id);
    CREATE TABLE modeled_conversion_stream_versions(id INTEGER PRIMARY KEY,project_key TEXT,source_kind TEXT,
        source_id INTEGER,version_no INTEGER,observed_at_unix INTEGER,snapshot_json TEXT,UNIQUE(project_key,source_kind,source_id,version_no))");
$now=strtotime('2026-12-24 09:00:00 UTC');
$stamp=static fn(int $at,array $more=[]):string=>json_encode(ConversationRecordClock::stamp($more,$at));
$message=$db->prepare("INSERT INTO messages VALUES(?,?,?,?,?,'telegram',?,?,?)");
$body="✈️ из Казани → Египет, Хургада\n📅 12.01 на 🌙 7+1 ночей\n🌴 Palm Beach 4*\n🛌 Standard, 2 взрослых\n🍽 AI\n🔥 210 000 RUB";
$ask='Нужен тур в Египет из Казани с 12 января на 7 ночей';
$current=[];
foreach (range(10,209) as $id) {
    $db->exec("INSERT INTO conversations VALUES($id,'anytour','telegram','manager',7,0,NULL,1,$id,$id,'open','room$id');
        INSERT INTO customer_channels VALUES($id,$id,'telegram','anytour','user$id','room$id')");
    $message->execute([$id*10-2,$id,'inbound','customer',$ask,$stamp($now-1800),'user'.$id,'received'.$id]);
    $message->execute([$id*10-1,$id,'outbound','manager',$body,$stamp($now-1500,['_manager_reply_boundary'=>[
        'version'=>1,'customer_message_id'=>$id*10-2,'request_event_id'=>0]]),'7','sent'.$id]);
    $message->execute([$id*10,$id,'inbound','customer','Какая предоплата?',$stamp($now-1200),'user'.$id,'again'.$id]);
    $current[$id]=['id'=>$id,'channel'=>'telegram','customer_id'=>$id,'customer_channel_id'=>$id,
        'status'=>'manager','manager_id'=>7,'source_id'=>1,'profile_id'=>null,'excluded'=>false,'latest_message_id'=>$id*10];
}
$check=static function(bool $ok,string $why): void { if (!$ok) throw new RuntimeException($why); };
$read=static function(array $batch,?int $cutoff=null) use ($db,$now): array {
    $db->calls=0;
    $db->exec('PRAGMA query_only=ON');
    try { return Manager3OfferHistory::read($db,$batch,$cutoff ?? $now); }
    finally { $db->exec('PRAGMA query_only=OFF'); }
};
$all=$read($current);
$check(count($all)===200 && $db->calls<=18,'bounded full page');
foreach ($all as $id=>$row) {
    $check($row['status']==='compared' && $row['fit']==='match' && $row['fresh'] &&
        $row['latest_id']===$id*10 && $row['offer_id']===$id*10-1,'request, offer and customer follow-up');
    $check(!array_diff_key($row,array_flip(['status','fit','fresh','days','offer_id','latest_id'])),'private projection');
}
// Reproduce a question AFTER a delivery, with no reminder or package supplied
// by the caller. The private observer and the ranking must agree.
$db->exec("ALTER TABLE conversations ADD COLUMN lead_stage_key TEXT DEFAULT 'new'");
$project=static function(array $signal) use ($db,$now,$current):array {
    $r=$current[10]+['project_key'=>'anytour','lead_outcome'=>'open'];
    $db->exec('PRAGMA query_only=ON');
    try { return Manager3IdeaValue::forecasts($db,[$r],[10=>$signal],$now)[10] ?? []; }
    finally { $db->exec('PRAGMA query_only=OFF'); }
};
// Direct packages must resolve the same verified alternatives as history.
// A sole destination veto cannot supersede a pair of different ceilings.
require_once __DIR__.'/../services/Manager3IdeaOutreach.php';
require_once __DIR__.'/../services/Manager3IdeaInterest.php';
(static function()use($db,$current,$message,$stamp,$now,$body):void {
    foreach(['valid','change','voice','rejected','stale','wrong','resort','other','reversed','interrupted'] as $label) {
        $db->exec('SAVEPOINT alt; DELETE FROM messages WHERE id=100');
        $r=array_replace($current[10],['latest_message_id'=>99,'project_key'=>'anytour','lead_outcome'=>'open']);
        $x=match($label){'wrong'=>'Турция до 140','resort'=>'Хургада до 140','reversed'=>'Вьетнам до 160',default=>'На Египет бюджет до 130'};
        $y=match($label){'change'=>'Теперь во Вьетнам','other'=>'Вьетнам','reversed'=>'На Египет бюджет до 130',default=>'Вьетнам до 160'};
        $more=match($label){'voice'=>['attachments'=>[['type'=>'voice']]],'rejected'=>['is_deleted'=>true],default=>[]};
        $message->execute([97,10,'inbound','customer',$x,$stamp($now-($label==='stale'?2250:1810),$more),'user10','terms10']);
        if ($label==='interrupted') $db->prepare("UPDATE messages SET sender_type='manager',direction='outbound' WHERE id=97")->execute();
        $db->prepare('UPDATE messages SET text=? WHERE id=98')->execute([$y]);
        $row=['input_id'=>98,'input_meta'=>$stamp($now-1800),'input_text'=>$y];
        $a=Manager3IdeaInterest::evidence($row);
        $options=Manager3IdeaOutreach::comparisonOptions($body,$now-1500);
        foreach ($options as &$o) unset($o['origin']);unset($o);
        $p=['options'=>$options,'rub'=>210000,'at'=>$now-1500,'id'=>99];
        $g=[];
        $f=Manager3IdeaValue::forecasts($db,[$r],[10=>['evidence'=>$a]],$now+86400,$settled,[10=>$p],$g,true)[10];
        $direct=Manager3IdeaValue::forecasts($db,[$r],[10=>['evidence'=>$a]],$now+86400,$settled,[10=>$p])[10];
        if (($f['fit']??null)!==($direct['fit']??null) || $f['value_rub']!==$direct['value_rub']
            || !empty($direct['priced'])) throw new RuntimeException("direct and audited quote disagree: $label");
        if (in_array($label,['valid','reversed'],true)) {
            if (isset($f['fit']) || !empty($f['priced']) || ($f['offer_status']??null)!=='no_request')
                throw new RuntimeException("a bound alternative cannot establish a price or a veto: $label");
        } elseif (($f['fit']??null)!=='mismatch' || !empty($f['priced'])) {
            throw new RuntimeException("unrelated inputs cannot erase a country conflict: $label");
        }
        $db->exec('ROLLBACK TO alt; RELEASE alt');
    }
})();
$question=['input_id'=>100,'input_at'=>$now-1200,'evidence'=>['id'=>100,'at'=>$now-1200,'interest'=>'offer']];
$matched=$project($question);
$check(($matched['fit'] ?? null)==='match' && $matched['base_rub']===10000
    && !isset($matched['priced']) && !isset($matched['offer_id']),'follow-up uses fit without borrowing price or id');
$db->exec("SAVEPOINT total_limit; UPDATE messages SET text='До 190 000 ₽ за весь тур' WHERE id=98");
$message->execute([97,10,'inbound','customer',$ask,$stamp($now-1810),'user10','terms10']);
$over=$read([10=>$current[10]])[10];
$costly=$project($question);
$check($over['status']==='compared' && $over['fresh'] && $over['fit']==='partial' && !isset($over['days'])
    && $costly['fit']==='partial' && $costly['value_rub']<$matched['value_rub']
    && $costly['base_rub']===$matched['base_rub'] && !isset($costly['priced']),
    'a verified total ceiling changes the comparison without borrowing the incompatible price');
$db->exec('ROLLBACK TO total_limit; RELEASE total_limit');
$db->exec("UPDATE messages SET text=REPLACE(text,'12.01','27.01') WHERE id=99");
$missed=$project($question);
$check(($missed['fit'] ?? null)==='partial' && $missed['value_rub']<$matched['value_rub'],
    'a different date reduces fit even if country and nights match');
$db->exec("UPDATE messages SET text=REPLACE(text,'из Казани','из Москвы') WHERE id=99");
$away=$project($question);
$check(($away['fit'] ?? null)==='mismatch' && $away['value_rub']<$missed['value_rub'],
    'a conflicting departure city reduces the same forecast before pagination');
// A verified origin conflict must survive uncertainty about a child's tariff.
(static function() use ($db,$now,$message,$current,$stamp,$check):void {
    require_once __DIR__.'/../services/Manager3IdeaFeed.php';
    require_once __DIR__.'/../services/Manager3IdeaOutreach.php';
    $db->exec('SAVEPOINT family_price; DELETE FROM messages WHERE conversation_id=10');
    $sent=$now-3*86400;
    $at=$sent-1000;
    $i=80;
    foreach (['date'=>'25.12.2026','city'=>'Н.новгород','country'=>'Дубай','adults'=>'2 взрослых 2 ребенка 11лет7 лет','nights'=>'6_7'] as $field=>$answer) {
        $message->execute([++$i,10,'outbound','ai',ModeledConversionQuestionnaireContext::QUESTIONS[$field],$stamp(++$at),null,null]);
        $message->execute([++$i,10,'inbound','customer',$answer,$stamp(++$at),'user10','got'.$i]);
    }
    $foreign="✈️ из Москвы → ОАЭ, Дубай\n📅 25.12 на 🌙 6 ночей\n🌴 Palm Beach 4*\n🛌 Standard, 2 взрослых 2 ребенка (возраст 11, 7)\n🍽 AI\n🔥 940 000 RUB";
    $message->execute([100,10,'outbound','manager',$foreign,$stamp($sent,['_manager_reply_boundary'=>[
        'version'=>1,'customer_message_id'=>$i,'request_event_id'=>0]]),'7','sent100']);
    $options=(new ReflectionMethod(Manager3IdeaOutreach::class,'options'))->invoke(null,$foreign,$sent,$now);
    $r=$current[10]+['project_key'=>'anytour','lead_outcome'=>'open'];
    $signal=['evidence'=>['id'=>$i,'at'=>$at,'interest'=>null]];
    $contact=['last_touch'=>$sent,'package_rub'=>940000,'selection_sent'=>true,'options'=>$options];
    $packages=[];
    $delivery=(new ReflectionMethod(Manager3IdeaReminders::class,'delivery'))->invokeArgs(null,[$r,$contact,$now,&$packages]);
    $bad=Manager3IdeaValue::forecasts($db,[$r],[10=>$signal],$now,$done,$packages,$holes,true)[10];
    $key=(new ReflectionMethod(Manager3IdeaFeed::class,'salesKey'))->invoke(null,10,null,$delivery,$signal,$bad,
        $bad['value_rub'],$packages[10],$now,null);
    $check($bad['fit']==='mismatch' && $bad['historical_fit'] && $bad['offer_window_conflict']
        && $bad['base_rub']===10000 && !isset($bad['priced']) && !isset($bad['days']) && !isset($bad['deadline_days'])
        && $bad['value_rub']>0 && $bad['value_rub']<700 && $key[0]===-$bad['value_rub'] && $key[1]===8
        && $delivery['turn']===null && !$delivery['idea']['ghost'] && $delivery['idea_next']==='review',
        'incomplete child tariff cannot restore the price or urgency of an incompatible route');
    $db->exec('ROLLBACK TO family_price; RELEASE family_price');
})();
// A late, short answer can hide the customer's last possible departure
// when removing an incompatible quote. Never transfer its date or price.
(static function() use ($db,$now,$message,$current,$stamp,$check):void {
    $midnight=strtotime('2026-12-25 00:00:00 Europe/Moscow');
    $r=$current[10]+['project_key'=>'anytour','lead_outcome'=>'open','lead_stage_key'=>'working'];
    $run=static function(string $date,int $readAt,string $offered='25.12',bool $missing=false,int $age=3,
        ?string $family=null,?string $ack=null)
        use ($db,$message,$r,$stamp,$now):array {
        $db->exec('SAVEPOINT short_form; DELETE FROM messages WHERE conversation_id=10');
        $sent=($family===null ? $now : strtotime('2027-01-02 09:00:00 UTC'))-$age*86400;
        $at=$sent-1000;
        $i=80;
        $answers=$family===null
            ? ['date'=>$date,'city'=>'Казань','country'=>'Египет','adults'=>'2','children'=>'Нет','nights'=>'6_7']
            : ['date'=>$date,'city'=>'казань','country'=>'Шарджа','adults'=>'2 взрослых 2 ребёнка 14лет8лет','nights'=>'8_9'];
        foreach ($answers as $field=>$answer) {
            $prompt=ModeledConversionQuestionnaireContext::QUESTIONS[$field];
            $message->execute([++$i,10,'outbound','ai',$prompt,$stamp(++$at),null,null]);
            $message->execute([++$i,10,'inbound','customer',$answer,$stamp(++$at),'user10','got'.$i]);
        }
        $offer="✈️ из Москвы → Египет, Хургада\n📅 $offered на 🌙 6 ночей\n🌴 Palm Beach 4*\n🛌 Standard, 2 взрослых\n🍽 AI\n🔥 170 000 RUB";
        if ($family!==null) {
            $message->execute([95,10,'outbound','ai',$ack??ManagerRequestService::onlineMessageText(true),$stamp($at+1),null,null]);
            $first="✈️ из Москвы → ОАЭ, Шарджа\n📅 04.01 на 🌙 8 ночей\n🌴 Oasis Four 4*\n🛌 Twin, 3 взрослых 1 ребёнок (возраст 8)\n🍽 AI\n🔥 360 000 RUB";
            $next=str_replace(['Four','360'],['Green','385'],$first);
            $last=str_replace(['Four','360','04.01','из Москвы'],['Blue','405',$offered,$family],$first);
            $offer="$first\n\n$next\n\n$last";
        }
        $meta=$stamp($sent,['_manager_reply_boundary'=>['version'=>1,'customer_message_id'=>$i,'request_event_id'=>0]]);
        $message->execute([100,10,'outbound','manager',$offer,$meta,'7',$missing?'':'sent100']);
        $options=(new ReflectionMethod(Manager3IdeaOutreach::class,'options'))->invoke(null,$offer,$sent,$readAt);
        $input=['evidence'=>Manager3IdeaInterest::evidence(['input_id'=>$i,'input_text'=>$answer,'input_meta'=>$stamp($at)])];
        $work=$input+['needed'=>false,'restricted'=>false,'task_id'=>null];
        $package=['id'=>100,'at'=>$sent,'rub'=>$family===null ? 170000 : 360000,'potential'=>true,'inspection'=>true,'estimate_only'=>false,'options'=>$options];
        $v=Manager3IdeaValue::forecasts($db,[$r],[10=>$input],$readAt,$done,[10=>$package])[10];
        $review=Manager3IdeaReminders::potential($r,$work,$v,$package,false,$readAt);
        $reason=Manager3IdeaReminders::reviewReason($r,['offer_at'=>gmdate('Y-m-d\TH:i:s\Z',$sent)],$work,$v,$package,$readAt);
        $db->exec('ROLLBACK TO short_form; RELEASE short_form');
        return [$reason,Manager3SalesCoverage::attention($work,$input,$v,[],$readAt),$v,$review];
    };
    [$why,$audit,$v,$review]=$run('25.12.2026',$now);
    [$distant,,$later]=$run('30.12.2026',$now);
    $check($why==='mismatch_soon' && $audit==='soon' && ($review['idea_next']??null)==='review'
        && $review['turn']===null && !$review['idea']['ghost'] && $v['probability']===$later['probability'] && $v['value_rub']===$later['value_rub']
        && !isset($v['priced']) && !isset($v['days']) && !isset($v['deadline_days']),
        'the complete current form preserves a private check without repricing a different city');
    $check($run('25.12.2026',$midnight-1,'28.12')[0]==='mismatch_soon'
        && $run('25.12.2026',$midnight,'28.12')[0]!=='mismatch_soon'
        && $run('25.12.2026',$now,'25.12',true)[0]!=='mismatch_soon'
        && $distant!=='mismatch_soon'
        && $run('25.12.2026-30.12.2026',$now)[0]!=='mismatch_soon'
        && $run('25.12.2026-27.12.2026',$now)[0]==='mismatch_soon',
        'only the last future day of a verified request counts, never the nearby substitute');
    [$quiet,$attention,$old,$review]=$run('25.12.2026',$now,age:10);
    $check($quiet==='mismatch_soon' && $attention==='soon' && ($review['idea_next']??null)==='review'
        && $old['value_rub']<$v['value_rub'] && !$run('25.12.2026',$now,age:14)[3]
        && !$run('30.12.2026',$now,age:10)[3], 'old delivery remains discounted, bound to its request and original lifetime');
    $newYear=strtotime('2027-01-02 09:00:00 UTC');
    $start=strtotime('2027-01-04 00:00:00 Europe/Moscow');
    $family=static fn(string $date='4.01.2027',?int $at=null,string $last='04.01',string $city='из Москвы',
        bool $missing=false,int $age=4,?string $ack=null)=>$run($date,$at??$newYear,$last,$missing,$age,$city,$ack);
    [$why,$audit,$v,$review]=$family();
    [$later,,$reference]=$family('8.01.2027');
    $check($why==='mismatch_soon' && $audit==='soon' && ($review['idea_next']??null)==='review'
        && $review['turn']===null && !$review['idea']['ghost'] && $v['historical_fit'] && $v['offer_window_conflict']
        && $v['probability']===$reference['probability'] && $v['value_rub']===$reference['value_rub']
        && $v['base_rub']===10000 && !isset($v['priced']) && !isset($v['days']) && !isset($v['deadline_days']),
        'an uncertain family tariff cannot hide the independently verified wrong city or change the forecast');
    $check($later!=='mismatch_soon' && $family(age:9)[0]==='mismatch_soon' && $family(age:14)[0]!=='mismatch_soon'
        && $family(at:$start-1)[0]==='mismatch_soon' && $family(at:$start)[0]!=='mismatch_soon'
        && $family('4.01.2027-5.01.2027')[0]!=='mismatch_soon' && $family(last:'06.01')[0]!=='mismatch_soon'
        && $family(ack:'Нужны дополнительные сведения')[0]!=='mismatch_soon'
        && $family(city:'из Казани')[0]!=='mismatch_soon' && $family(missing:true)[0]!=='mismatch_soon',
        'require one explicit future date, complete current delivery and the same conflicting city throughout');
})();
$check(!$project(['restricted'=>true]) && !$project(['support'=>true])
    && !isset($project([])['fit']),'no carry-over across restrictions or new handoff');
$db->exec("UPDATE messages SET text=REPLACE(REPLACE(text,'27.01','12.01'),'из Москвы','из Казани') WHERE id=99");
$one=static fn(array $extra=[])=>$read([10=>$extra+$current[10]])[10] ?? [];
$check(!$one(['excluded'=>true]) && !$one(['latest_message_id'=>99]) && !$one(['customer_id'=>11]),'stale or forbidden scope');
$check($one(['receipt_failed'=>true])['status']==='unverified' && $one(['new_handoff'=>true])['status']==='changed','non-transferable offer');
$db->exec("SAVEPOINT old_clock; UPDATE messages SET metadata_json='{}' WHERE id=99");
$gaps=[];
$audit=Manager3IdeaValue::forecasts($db,[$current[10]+['project_key'=>'anytour','lead_outcome'=>'open']],
    [10=>$question],$now,$settled,[],$gaps);
$check(($audit[10]['offer_gap'] ?? null)==='clock' && $audit[10]['offer_status']==='unverified'
    && !isset($audit[10]['fit']) && !isset($project($question)['offer_gap']),'missing send clock is visible only to the inventory');
$db->exec("ROLLBACK TO old_clock; RELEASE old_clock");
$mutate=static function(string $sql,string $status='') use ($db,$one,$check): void {
    $db->exec('SAVEPOINT mutation');
    $db->exec($sql);
    $row=$one();
    $check(($row['status'] ?? '')===$status && empty($row['fresh']) && !isset($row['fit']),'unsafe projection for '.$sql);
    $db->exec('ROLLBACK TO mutation; RELEASE mutation');
};
foreach ([
    "UPDATE conversations SET lead_outcome='won' WHERE id=10",
    "UPDATE conversations SET is_test=1 WHERE id=10",
    "INSERT INTO conversation_events VALUES(1,10,'tour_booking_record','{}')",
    "INSERT INTO modeled_conversion_profile_sources VALUES('anytour','message',99,'telegram','10','10',99,'scope_excluded')",
    "UPDATE messages SET text='Пришлю подборку позже' WHERE id=99",
] as $sql) $mutate($sql);
foreach ([
    "UPDATE messages SET sender_id='8' WHERE id=99",
    "UPDATE messages SET external_message_id=NULL WHERE id=99",
    "UPDATE messages SET sender_id='user11' WHERE id=98",
    "UPDATE messages SET metadata_json='{}' WHERE id=99",
    "UPDATE messages SET metadata_json=json_set(metadata_json,'$.forwarded',1) WHERE id=100",
    "UPDATE messages SET metadata_json=json_set(metadata_json,'$._manager_reply_boundary.customer_message_id',97) WHERE id=99",
    "UPDATE messages SET metadata_json=json_set(metadata_json,'$._recorded_clock.unix',2000000000) WHERE id=100",
] as $sql) $mutate($sql,'unverified');
$mutate("UPDATE messages SET text='Теперь в Турцию' WHERE id=100",'changed');
$db->exec("SAVEPOINT dates;UPDATE messages SET text='Египет с 14 февраля 2 взрослых и ребенок' WHERE id=100");
$change=['input_id'=>100,'input_at'=>$now-1200,'evidence'=>Manager3IdeaInterest::evidence([
    'input_id'=>100,'input_text'=>'Египет с 14 февраля 2 взрослых и ребенок','input_meta'=>$stamp($now-1200)])];
$later=$project($change);
$check(!empty($later['offer_date_changed']) && $later['base_rub']===10000
    && !isset($later['priced']) && !isset($later['fit']) && !isset($later['offer_status']),
    'a verified change reaches live ranking without the old amount, fit or audit data');
$db->exec("UPDATE messages SET text=REPLACE(text,'12.01','14.02') WHERE id=99");
$check(!isset($project($change)['offer_date_changed']),'a compatible date cannot create a recalculation');
$db->exec("UPDATE messages SET external_message_id=NULL,text=REPLACE(text,'14.02','12.01') WHERE id=99");
$check(!isset($project($change)['offer_date_changed']),'an unconfirmed send cannot create a recalculation');
$db->exec('ROLLBACK TO dates; RELEASE dates');
$db->exec("SAVEPOINT prior;UPDATE messages SET text='Теперь в Турцию' WHERE id=100");
$check($one()['sent_fit']==='match' && !isset($project($question)['fit']),
    'changed conditions preserve original comparison only for the audit');
$db->exec("UPDATE messages SET external_message_id=NULL WHERE id=99");
$check(!isset($one()['sent_fit']),'no replay of an unconfirmed send');
$db->exec('ROLLBACK TO prior; RELEASE prior');
$mutate("UPDATE messages SET text='Ссылка на подборку туров https://example.invalid/t' WHERE id=99",'no_options');
$mutate("UPDATE messages SET text='Новая подборка' WHERE id=99;
    UPDATE messages SET metadata_json=json_set(metadata_json,'$.tour_selection','aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa') WHERE id=99",'no_options');
$mutate("UPDATE customer_channels SET external_chat_id='room11' WHERE id=10");
$mutate("INSERT INTO conversation_events VALUES(1,10,'conversation_reopened','{}')",'unverified');
$mutate("INSERT INTO conversation_events VALUES(1,10,'conversation_reopened','".$stamp($now-1400)."')",'unverified');
$mutate("INSERT INTO conversation_events VALUES(21,10,'waiting_manager','".$stamp($now-1400)."')",'changed');
$mutate("UPDATE messages SET metadata_json=json_set(metadata_json,'$._manager_reply_boundary.request_event_id',8)
    WHERE id=99",'unverified');
$db->exec("SAVEPOINT handoff;
    INSERT INTO conversation_events VALUES(21,10,'waiting_manager','".$stamp($now-1799)."');
    UPDATE messages SET metadata_json=json_set(metadata_json,'$._manager_reply_boundary.request_event_id',21) WHERE id=99");
$check($one()===$all[10],'manager handoff does not erase the customer request');
$db->exec('ROLLBACK TO handoff; RELEASE handoff');
$db->exec('SAVEPOINT older');
foreach (range(2100,2169) as $mid) {
    $message->execute([$mid,10,'inbound','customer','Спасибо',$stamp($now-300),'user10','received'.$mid]);
    if ($mid===2118) $check($one(['latest_message_id'=>$mid])['status']==='compared','not just the last 12 rows');
}
$old=$one(['latest_message_id'=>2169]);
$check($old['status']==='unverified' && $old['offer_id']===99 && !$old['fresh'],'selection beyond bounded history still counted');
$message->execute([2170,10,'outbound','manager','Подборка https://example.invalid/', $stamp($now-200),'7','send2170']);
$last=$one(['latest_message_id'=>2170]);
$check($last['status']==='no_options' && $last['offer_id']===2170,'never revive earlier options');
$db->exec('ROLLBACK TO older; RELEASE older');

// A bare Qui-Quo link has no itinerary of its own. Replay a local observation
// at a fixed clock, without fetching the page or invoking the capture worker.
require_once __DIR__.'/../services/ManagerSentSelectionSnapshot.php';
$db->exec("SAVEPOINT qui;
    ALTER TABLE messages ADD COLUMN created_at TEXT;
    CREATE TABLE manager_sent_selection_snapshots(message_id INTEGER PRIMARY KEY,source_sha256 TEXT,
        observed_at_unix INTEGER,snapshot_json TEXT,snapshot_sha256 TEXT);
    UPDATE messages SET text='Нужен тур из Казани с 12 января на 7 ночей' WHERE id=98;
    DELETE FROM messages WHERE id=100");
$url='https://qui-quo.ru/AB12-CD34';
$sent=$now-1500;
$observed=$sent+12;
$db->prepare('UPDATE messages SET text=?,created_at=?,metadata_json=? WHERE id=99')->execute([
    $url,gmdate('Y-m-d H:i:s',$sent),$stamp($sent,['project_key'=>'anytour','type'=>'message',
        '_manager_reply_boundary'=>['version'=>1,'customer_message_id'=>98,'request_event_id'=>0]])]);
$msg=$db->query('SELECT *,channel AS platform,10 AS customer_key FROM messages WHERE id=99')->fetch(PDO::FETCH_ASSOC);
$source=ManagerSentSelectionSnapshot::source($msg+['created_at_unix'=>$sent],$msg);
$snapshot=['version'=>1,'observed_at_unix'=>$observed,'ordinal_safe'=>true,'offers'=>[[
    'hotel'=>'Synthetic Hotel 5★','amount'=>210000,'display_rub'=>210000,'departure'=>'Казань',
    'date_from'=>'2027-01-12','nights'=>7,'adults'=>2,'children'=>0,'room'=>'Standard','meal'=>'AI']]];
$json=json_encode($snapshot,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
$db->prepare('INSERT INTO manager_sent_selection_snapshots VALUES(99,?,?,?,?)')->execute([
    $source,$observed,$json,hash('sha256',"manager_sent_selection_v1\0".$source."\0".$json)]);
$check(ManagerSentSelectionSnapshot::forMessage($db,10,99,$url,$sent,$observed)===$snapshot,'valid frozen Qui-Quo snapshot');
$asOf=static fn(int $at)=>$read([10=>['latest_message_id'=>99]+$current[10]],$at)[10] ?? [];
$link=$asOf($observed);
$check(($link['fit'] ?? null)==='match' && $link['offer_id']===99 && $link['fresh'],'bare link uses confirmed trip facts');
$check(!array_diff_key($link,$all[10]),'no page contents in the fit projection');
$noFit=static fn(array $r)=>($r['offer_id'] ?? null)===99 && !isset($r['fit']) && !isset($r['sent_fit']) && empty($r['fresh']);
$db->exec('SAVEPOINT shifted; DELETE FROM manager_sent_selection_snapshots');
$db->prepare("UPDATE messages SET text=? WHERE id=99")->execute([
    $url."\nНа 12 января вылетов нет. Предлагаю вылет 13 января на 7 ночей."]);
$evidence=[];
$changed=Manager3OfferHistory::read($db,[10=>['latest_message_id'=>99]+$current[10]],$now,false,$evidence)[10];
$check(($changed['status'] ?? '')==='compared' && ($changed['fit'] ?? '')==='mismatch'
    && !$changed['fresh'] && ($evidence[10] ?? '')==='calendar' && !array_diff_key($changed,$all[10]),
    'missing snapshot still permits a private calendar conflict check, never a live price');
$db->exec("UPDATE messages SET text='/start' WHERE id=98");
$check($noFit($asOf($now)),'the manager cannot supply the customer side of the date comparison');
$db->exec('ROLLBACK TO shifted; RELEASE shifted');
$check($noFit($asOf($observed-1)),'future observations cannot explain past forecasts');
$db->exec('SAVEPOINT reply');
$db->prepare("INSERT INTO messages(id,conversation_id,direction,sender_type,text,channel,metadata_json,sender_id,external_message_id)
    VALUES(100,10,'inbound','customer','Какая предоплата?','telegram',?,'user10','again10')")->execute([$stamp($observed+1)]);
$check(($one()['fit'] ?? null)==='match','question following the observation preserves fit');
$db->prepare('UPDATE messages SET metadata_json=? WHERE id=100')->execute([$stamp($observed-1)]);
$check($noFit($one()),'a page seen after the customer reply cannot establish even historical fit');
$db->exec('ROLLBACK TO reply; RELEASE reply');
$db->exec("UPDATE messages SET text='https://qui-quo.ru/AB12-CD35' WHERE id=99");
$check($noFit($asOf($now)),'snapshot cannot transfer to another link');
$db->exec("UPDATE messages SET text='$url' WHERE id=99;
    UPDATE manager_sent_selection_snapshots SET snapshot_json=json_set(snapshot_json,'$.offers[0].nights',8)");
$check($noFit($asOf($now)),'tampered observation cannot influence fit');
$db->exec('ROLLBACK TO qui; RELEASE qui');

// The native message, the profile source and the captured version must agree.
$subject=['project_key'=>'anytour','platform'=>'telegram','customer_key'=>'10','conversation_id'=>'10'];
$freeze=gmdate('Y-m-d\TH:i:s\Z',$now);
$packet=['subject'=>$subject,'access_status'=>'allowed','profile'=>['prediction_at'=>$freeze,
    'observation_input'=>['evidence'=>[],'subject'=>$subject,'prediction_at'=>$freeze]]];
$packet['semantic_prediction']=(new ModeledConversionSemanticPrediction($subject,$freeze,$freeze,$freeze,
    '100','100',null,true))->finish([]);
$packet['deal_value_prediction']=ModeledConversionDealValue::freeze($packet,['rows'=>[]]);
foreach ($db->query("SELECT id,direction,sender_type,text,metadata_json FROM messages WHERE conversation_id=10 ORDER BY id")
    ->fetchAll(PDO::FETCH_ASSOC) as $msg) {
    $mid=$msg['id'];
    unset($msg['id']);
    $at=ConversationRecordClock::read($msg['metadata_json']);
    $hash=hash('sha256',json_encode(array_values($msg),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
    ksort($msg);
    $doc=$subject+['source_kind'=>'message','source_id'=>(string)$mid,'source_status'=>'present','payload_status'=>'copied',
        'source_timestamp_basis'=>'canonical_recording_unix_v1','source_created_at_unix'=>$at,'payload_sha256'=>$hash,'payload'=>$msg];
    ksort($doc);
    $packet['source_references'][]=['source_kind'=>'message','source_id'=>(string)$mid,'source_version_no'=>1,
        'journal_id'=>(string)$mid,'progress_journal_id'=>(string)$mid,'source_status'=>'present',
        'observed_at'=>gmdate('Y-m-d\TH:i:s\Z',$at+1),'snapshot_sha256'=>hash('sha256',json_encode($doc,JSON_UNESCAPED_SLASHES))];
    if ($msg['sender_type']==='customer') {
        $packet['profile']['observation_input']['evidence'][]=['kind'=>'customer_message','id'=>'message:journal:'.$mid];
    }
    $db->prepare("INSERT INTO modeled_conversion_stream_versions VALUES(?,'anytour','message',?,1,?,?)")
        ->execute([$mid,$mid,$at+1,json_encode($doc)]);
    $db->exec("INSERT INTO modeled_conversion_profile_sources VALUES('anytour','message',$mid,'telegram','10','10',$mid,'present')");
}
$db->prepare("INSERT INTO modeled_conversion_profile_versions VALUES(1,'anytour','telegram','10','10',100,?,?)")
    ->execute([$now,json_encode($packet)]);
$check(!$one(),'native snapshot superseded by a profile');
$profile=static fn()=>$one(['profile_id'=>1]);
$check($profile()===$all[10],'matching customer, send and follow-up are admissible');
$db->exec("SAVEPOINT incomplete;
    UPDATE modeled_conversion_profile_versions SET profile_json=json_remove(profile_json,'$.source_references')");
$check(($profile()['status'] ?? '')==='unverified','admitted marker survives an incomplete journal');
$db->exec("UPDATE customer_channels SET external_chat_id='room11' WHERE id=10");
$check(!$profile(),'marker is private to the original recipient');
$db->exec("UPDATE customer_channels SET external_chat_id='room10' WHERE id=10");
$db->exec("UPDATE modeled_conversion_profile_versions SET profile_json=json_set(profile_json,'$.access_status','denied')");
$check(!$profile(),'access revoked, no marker');
$db->exec('ROLLBACK TO incomplete; RELEASE incomplete');
foreach ([
    "UPDATE modeled_conversion_profile_versions SET profile_json=json_set(profile_json,'$.access_status','denied')",
    "UPDATE modeled_conversion_profile_sources SET source_status='scope_excluded' WHERE source_id=98",
    "UPDATE modeled_conversion_profile_versions SET profile_json=json_remove(profile_json,'$.profile.observation_input.evidence[0]')",
    "UPDATE modeled_conversion_stream_versions SET snapshot_json='{}' WHERE id=100",
    "UPDATE messages SET text='Изменено' WHERE id=98",
    "UPDATE messages SET text=replace(text,'210 000','110 000') WHERE id=99",
    "INSERT INTO modeled_conversion_stream_versions VALUES(101,'anytour','message',99,2,1,'{}')",
] as $sql) {
    $db->exec('SAVEPOINT invalid');
    $db->exec($sql);
    $result=$profile();
    $check(!isset($result['fit']) && empty($result['fresh']),'invalid journal accepted for '.$sql);
    $db->exec('ROLLBACK TO invalid; RELEASE invalid');
}

// Two individual gallery messages are a single, ordered publication. The
// renderer supplies the actual receipt text, without a textual package.
require_once __DIR__.'/../services/TourOfferCardRenderer.php';
$db->exec("CREATE TABLE manager_tour_selection_publications(publication_id TEXT PRIMARY KEY,conversation_id INTEGER,
    draft_version INTEGER,draft_hash TEXT,binding_json TEXT,selection_json TEXT);
    CREATE TABLE manager_tour_selection_cards(publication_id TEXT,card_index INTEGER,offer_id INTEGER,callback_data TEXT,
        PRIMARY KEY(publication_id,card_index));
    CREATE TABLE manager_tour_selection_deliveries(offer_id INTEGER PRIMARY KEY,conversation_id INTEGER,offer_hash TEXT,
        callback_data TEXT,state TEXT,receipt_json TEXT);
    UPDATE conversations SET external_chat_id='7111' WHERE id=11;
    UPDATE customer_channels SET external_user_id='7111',external_chat_id='7111' WHERE id=11;
    UPDATE messages SET sender_id='7111' WHERE id=108;
    DELETE FROM messages WHERE id IN (109,110)");
$encode=static fn(array $doc)=>json_encode($doc,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
$binding=['project_key'=>'anytour','channel'=>'telegram','external_chat_id'=>'7111','external_user_id'=>'7111'];
$publication=str_repeat('b',32);
$group=['title'=>'Проверка','intro'=>'','offers'=>[]];
$frontier=['version'=>1,'customer_message_id'=>108,'request_event_id'=>0];
foreach ([0,1] as $i) {
    $snapshot=TourChoiceService::normalize(['hotel'=>'Beach & Sea '.($i+1),'departure'=>'Казань',
        'room'=>'Standard','meal'=>'AI','date_from'=>'2027-01-'.($i?12:14),'date_to'=>'2027-01-'.($i?19:21),
        'date_to_basis'=>'lodging_estimate','nights'=>7,'adults'=>2,'child_ages'=>[],
        'amount'=>$i?'220000':'195000','currency'=>'RUB','price_basis'=>'party','is_demo'=>false]);
    $presentation=['destination'=>'Египет, Хургада','inclusions'=>[],'layout'=>'gallery-v1',
        'room_illustrative'=>true,'photos'=>[['role'=>'cover','url'=>'https://example.com/image.jpg']]];
    $group['offers'][]=['draft_offer_id'=>str_repeat((string)$i,32),'snapshot'=>$snapshot,'presentation'=>$presentation];
    $oid=4000+$i;
    $token=str_repeat((string)$i,24);
    $callback='tour_like_'.$oid.'_'.$token;
    $card=TourOfferCardRenderer::render($snapshot,$presentation,$callback);
    $prepared=['schema'=>1,'snapshot'=>$snapshot,'binding'=>$binding,'token_hash'=>hash('sha256',$token)];
    $delivered=['offer_id'=>$oid,'native_mid'=>(string)(40+$i),'native_chat_id'=>'7111'];
    $db->prepare("INSERT INTO conversation_events VALUES(?,11,'tour_offer_prepared',?),(?,11,'tour_offer_delivered',?)")
        ->execute([$oid,$encode($prepared),$oid+2,$encode($delivered)]);
    $receipt=['actor'=>7,'identity'=>['user'=>'7111','chat'=>'7111'],'native'=>['mid'=>$delivered['native_mid']],
        'image_hashes'=>[str_repeat('c',64)],'_manager_reply_boundary'=>$frontier];
    $db->prepare('INSERT INTO manager_tour_selection_cards VALUES(?,?,?,?)')->execute([$publication,$i,$oid,$callback]);
    $db->prepare("INSERT INTO manager_tour_selection_deliveries VALUES(?,11,?,?,'delivered',?)")
        ->execute([$oid,hash('sha256',$encode(compact('binding','snapshot','presentation'))),$callback,$encode($receipt)]);
    $meta=['project_key'=>'anytour','tour_selection'=>$publication,'tour_offer_id'=>$oid,'_manager_reply_boundary'=>$frontier];
    $message->execute([109+$i,11,'outbound','manager',htmlspecialchars($card['plain_text'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'),
        $stamp($now-400+$i,$meta),'7',$delivered['native_mid']]);
}
$db->prepare('INSERT INTO manager_tour_selection_publications VALUES(?,11,1,?,?,?)')
    ->execute([$publication,hash('sha256',$encode($binding).$encode($group)),$encode($binding),$encode($group)]);
$cards=static fn(int $tail=110)=>$read([11=>['latest_message_id'=>$tail]+$current[11]])[11];
$check(($cards()['fit'] ?? null)==='match','verified selection uses complete second card');
$message->execute([111,11,'inbound','customer','Нам подходит первый вариант',$stamp($now-100),'7111','reply']);
$check(($cards(111)['fit'] ?? null)==='partial','explicit preference overrides the second offer');
// MySQL normalizes JSON object order during extraction. Compare typed keys
// and values, not their serialization order.
$db->exec("UPDATE manager_tour_selection_deliveries SET receipt_json=json_set(receipt_json,'$._manager_reply_boundary',
    json_object('request_event_id',0,'version',1,'customer_message_id',108))");
$check(($cards(111)['fit'] ?? null)==='partial','normalized JSON key order');
foreach ([
    "UPDATE manager_tour_selection_deliveries SET state='known' WHERE offer_id=4000",
    "UPDATE manager_tour_selection_deliveries SET receipt_json=json_set(receipt_json,'$.identity.user','77')",
    "UPDATE manager_tour_selection_deliveries SET receipt_json=json_set(receipt_json,'$._manager_reply_boundary.request_event_id','0')",
    "UPDATE manager_tour_selection_deliveries SET receipt_json=json_set(receipt_json,'$._manager_reply_boundary.customer_message_id',107)",
    "UPDATE manager_tour_selection_deliveries SET offer_hash='other' WHERE offer_id=4000",
    "UPDATE manager_tour_selection_publications SET draft_hash='other'",
    "UPDATE manager_tour_selection_cards SET callback_data='other' WHERE card_index=0",
    "UPDATE messages SET text='другой вариант' WHERE id=109",
    "UPDATE messages SET metadata_json=json_set(metadata_json,'$.tour_selection','aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa') WHERE id=109",
    "UPDATE conversation_events SET payload_json=json_set(payload_json,'$.schema',2) WHERE id=4001",
    "INSERT INTO conversation_events SELECT 4010,conversation_id,event_type,payload_json FROM conversation_events WHERE id=4003",
    "DELETE FROM conversation_events WHERE id=4002",
] as $sql) {
    $db->exec('SAVEPOINT bad_card');
    $db->exec($sql);
    $bad=$cards(111);
    $check($bad['status']==='unverified' && !$bad['fresh'] && !isset($bad['fit']),'incomplete or conflicting card '.$sql);
    $db->exec('ROLLBACK TO bad_card; RELEASE bad_card');
}

// Verify the actual publication writer and both native receipt shapes
// against the reader. This fixture uses SQLite and an injected in-memory
// transport. No credentials, uploads or provider calls are involved.
require_once __DIR__.'/support/manager-promise-selection-fixture.php';
foreach (['telegram','max'] as $channel) {
    $pdo=promiseSelectionFixture(null,$channel);
    $state=['calls'=>[],'creates'=>0,'readback'=>true];
    $sent=promiseSelectionComplete($pdo,$state);
    $check(!empty($sent['ok']) && $state['creates']===2,'two native mirrors in '.$channel);
    $pdo->exec('ALTER TABLE conversations ADD COLUMN lead_outcome TEXT; ALTER TABLE conversations ADD COLUMN is_test INTEGER DEFAULT 0');
    $pdo->exec('PRAGMA query_only=ON');
    $mirrors=[];
    foreach ($pdo->query("SELECT id,text,metadata_json FROM messages WHERE sender_type='manager' ORDER BY id") as $m) {
        $meta=json_decode($m['metadata_json'],true);
        if (empty($meta['tour_offer_id'])) continue;
        $mirrors[]=['mid'=>$m['id'],'offer'=>$meta['tour_offer_id'],'body'=>$m['text'],'meta'=>$m['metadata_json'],
            'boundary'=>$meta['_manager_reply_boundary']];
    }
    $c=$pdo->query('SELECT * FROM conversations WHERE id=1')->fetch(PDO::FETCH_ASSOC);
    $check(count($mirrors)===2,'fixture publication cardinality in '.$channel);
    $g=['publication'=>promiseSelectionIds($pdo)['publication_id'],'cards'=>$mirrors,'latest'=>$mirrors[1]['mid'],
        'customer'=>$c['customer_id'],'recipient'=>$c['customer_channel_id'],'manager'=>7,'channel'=>$channel];
    $facts=Manager3PublishedOffers::read($pdo,[1=>$g]);
    $check(count($facts[1] ?? [])===2 && $facts[1][1]['amount']===250000,'canonical frozen offers in '.$channel);
}
echo "Manager3 offer history OK\n";
