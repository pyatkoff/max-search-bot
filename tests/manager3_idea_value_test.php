<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__.'/../services/Manager3IdeaValue.php';
require_once __DIR__.'/../services/Manager3IdeaInterest.php';
require_once __DIR__.'/../services/Manager3IdeaFeed.php';
require_once __DIR__.'/../services/Manager3IdeaOutreach.php';
require_once __DIR__.'/../services/ArchiveResearchSemanticExtractor.php';

final class IdeaValueDb extends PDO
{
    public int $calls = 0;
    public function prepare(string $query, array $options=[]): PDOStatement|false
    {
        ++$this->calls;
        return parent::prepare($query,$options);
    }
}

function valueCheck(bool $ok, string $reason): void
{
    if (!$ok) throw new RuntimeException($reason);
}

// Optional native plan check on the isolated prepared-reply test server. Temporary tables only.
if (($argv[1] ?? '') === '--mysql-scopes') {
    $dsn = (string)getenv('PREPARED_REPLY_MYSQL_DSN');
    valueCheck((bool)preg_match('~\Amysql:host=127\.0\.0\.1;port=3306;dbname=maxbot_prepared_test(?:_deferral)?;charset=utf8mb4\z~D',$dsn),
        'isolated local MySQL test database required');
    $db = new PDO($dsn,getenv('PREPARED_REPLY_MYSQL_USER'),getenv('PREPARED_REPLY_MYSQL_PASS'),
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
    $ddl = file_get_contents(__DIR__.'/../migrations/066_modeled_conversion_profiles.sql');
    $db->exec(str_replace('CREATE TABLE IF NOT EXISTS','CREATE TEMPORARY TABLE',$ddl));
    $db->exec("CREATE TEMPORARY TABLE conversations(id BIGINT UNSIGNED PRIMARY KEY,customer_id BIGINT UNSIGNED NOT NULL,
        channel VARCHAR(32) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        INSERT INTO conversations WITH RECURSIVE seq(n) AS (SELECT 1 UNION ALL SELECT n+1 FROM seq WHERE n<1000)
            SELECT n,n+1000,IF(n%2,'telegram','max') FROM seq;
        INSERT INTO modeled_conversion_profile_versions
            (id,project_key,platform,customer_key,conversation_id,journal_cursor,observed_at_unix,input_sha256,profile_json)
            SELECT id,'anytour',channel,customer_id,id,id,100,REPEAT('a',64),'{}' FROM conversations;
        INSERT INTO modeled_conversion_profile_sources
            SELECT 'anytour','message',id,channel,customer_id,id,id,IF(id%7,'present','scope_excluded') FROM conversations");
    [$latest,$denied] = Manager3IdeaValue::profileScopeSql(true);
    $sql = "SELECT c.id,$latest AS profile_id,$denied AS excluded FROM conversations c WHERE c.id<=200";
    $plan = array_column($db->query("EXPLAIN $sql")->fetchAll(PDO::FETCH_ASSOC),null,'table');
    foreach (['pv','ps'] as $alias) {
        // All four leading columns of the scope index must be equality lookups.
        valueCheck(substr_count($plan[$alias]['ref'] ?? '',',')>=3, 'missing full profile scope index for '.$alias);
    }
    valueCheck($plan['pv']['key']==='ix_profile_scope_time', 'latest profile uses scope before descending version id');
    $batch = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    valueCheck(count($batch)===200,'native scope batch');
    foreach ($batch as $row) {
        valueCheck($row['id']===$row['profile_id'] && $row['excluded']===(int)($row['id']%7===0),
            'native scope and denial match the same conversation');
    }
    echo "PASS Manager3 MySQL profile scope indexes\n";
    exit;
}

$pdo = new IdeaValueDb('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$pdo->exec("CREATE TABLE conversations(id INTEGER PRIMARY KEY,project_key TEXT,channel TEXT,status TEXT,
        manager_id INTEGER,is_test INTEGER DEFAULT 0,closed_at TEXT,source_id INTEGER,customer_id INTEGER,
        customer_channel_id INTEGER,lead_outcome TEXT,lead_stage_key TEXT);
    CREATE TABLE messages(id INTEGER PRIMARY KEY,conversation_id INTEGER,direction TEXT,sender_type TEXT,
        text TEXT,channel TEXT,metadata_json TEXT);
    CREATE INDEX by_conversation ON messages(conversation_id,id)");
$now = 1800000000;
$at = $now - 240;
$question = 'Подберите тур в Турцию на 7 ночей. Бюджет 300000 рублей на всех.';
$metadata = json_encode(ConversationRecordClock::stamp([], $at));
$rows = $inputs = [];
foreach (range(10,109) as $id) {
    $channel = $id % 2 ? 'max' : 'telegram';
    $pdo->exec("INSERT INTO conversations VALUES($id,'anytour','$channel','manager',7,0,NULL,1,$id,$id,'open','new')");
    $pdo->prepare("INSERT INTO messages VALUES(?,?,'inbound','customer',?,?,?)")->execute([$id*10,$id,$question,$channel,$metadata]);
    $rows[$id] = $pdo->query("SELECT * FROM conversations WHERE id=$id")->fetch(PDO::FETCH_ASSOC) + ['latest_message_id'=>$id*10];
    $inputs[$id] = ['input_id'=>$id*10,'input_at'=>$at,
        'sol'=>['purchase_30d_pct'=>83,'priority'=>'normal','reason_code'=>'specific']];
}
$read = static function(array $page, array $signals, int $clock=1800000000) use ($pdo): array {
    $pdo->calls = 0;
    $pdo->exec('PRAGMA query_only=ON');
    try { return Manager3IdeaValue::read($pdo,$page,$signals,$clock); }
    finally { $pdo->exec('PRAGMA query_only=OFF'); }
};
$forecast = static function(array $page, array $signals=[], int $clock=1800000000) use ($pdo): array {
    $pdo->calls = 0;
    $pdo->exec('PRAGMA query_only=ON');
    try { return Manager3IdeaValue::forecasts($pdo,$page,$signals,$clock); }
    finally { $pdo->exec('PRAGMA query_only=OFF'); }
};
$priors = (new ReflectionClass(ModeledConversionSemanticPrediction::class))->getConstant('PRIORS');
$expected = static fn(float $p,string $source='baseline',int $base=10000):array =>
    ['value_rub'=>(int)round($p*$base),'probability'=>$p,'base_rub'=>$base,'source'=>$source]+($source==='saved'?['horizon_unix'=>$now+2592000]:[]);
$neutral = $expected($priors['substantive_dialogue']);
$one = [$rows[10]];
valueCheck($read($one,$inputs)===[10=>8300], 'only admitted current Sol without analytics');
valueCheck($read($one,[])===[], 'unknown probability stays absent');
valueCheck($forecast($one)===[10=>$neutral] && $forecast($one,$inputs)===[10=>$expected(0.83,'sol')],
    'missing profile storage keeps a separate general baseline and the current Sol signal');
$pdo->exec("CREATE TABLE modeled_conversion_profile_versions(id INTEGER PRIMARY KEY,project_key TEXT,platform TEXT,
        customer_key TEXT,conversation_id TEXT,journal_cursor INTEGER,observed_at_unix INTEGER,profile_json TEXT);
    CREATE TABLE modeled_conversion_profile_sources(project_key TEXT,source_kind TEXT,source_id INTEGER,
        platform TEXT,customer_key TEXT,conversation_id TEXT,journal_id INTEGER,source_status TEXT);
    CREATE TABLE modeled_conversion_stream_versions(id INTEGER PRIMARY KEY,project_key TEXT,source_kind TEXT,
        source_id INTEGER,version_no INTEGER,observed_at_unix INTEGER,snapshot_json TEXT)");

// Freeze the real semantic and monetary decisions over the synthetic native input.
$freeze = gmdate('Y-m-d\TH:i:s\Z',$now);
foreach ([10=>300000,11=>2000000,12=>null] as $id=>$price) {
    $subject = ['project_key'=>'anytour','platform'=>$rows[$id]['channel'],'customer_key'=>(string)$id,'conversation_id'=>(string)$id];
    $journal = $id+20;
    $ref = 'journal:'.$journal;
    $model = new ModeledConversionSemanticPrediction($subject,$freeze,$freeze,$freeze,'100','100',null,true);
    $semantic = ArchiveResearchSemanticExtractor::step(['source_ref'=>$ref,'created_at'=>$at,'read_status'=>'available',
        'text'=>$question,'role'=>'customer','direction'=>'inbound','role_verified'=>true,'text_minimized'=>true,
        'forwarded'=>false,'media'=>[],'media_contents_read'=>false,'selection_links_unread'=>false,'links_redacted'=>false],
        ArchiveResearchSemanticExtractor::initialState());
    $model->observeMessage('customer',$question,$ref,$at,$at+1,1,$semantic);
    $reference = ['source'=>'message','id'=>$ref,'at'=>gmdate('Y-m-d\TH:i:s\Z',$at),'available_at'=>gmdate('Y-m-d\TH:i:s\Z',$at+1)];
    $evidence = ['id'=>'message:'.$ref,'subject'=>$subject,'kind'=>'customer_message','references'=>[$reference],
        'at'=>$reference['at'],'available_at'=>$reference['available_at']];
    $packet = ['access_status'=>'allowed','subject'=>$subject,'profile'=>['prediction_at'=>$freeze,
        'observation_input'=>['evidence'=>[$evidence]]],
        'semantic_prediction'=>$model->finish(['early_forecast'=>['status'=>'early_assessment']])];
    if ($price !== null) $packet['profile']['fields']['budget'] = ['status'=>'known','usable_at_prediction'=>true,
        'available_at'=>$freeze,'references'=>[$reference],'value'=>['minimum'=>$price,'maximum'=>$price,'currency'=>'RUB','unit'=>'party_total']];
    $payload = ['direction'=>'inbound','sender_type'=>'customer','text'=>$question,'metadata_json'=>$metadata];
    $snapshot = $subject + ['source_kind'=>'message','source_id'=>$id*10,'source_status'=>'present','payload_status'=>'copied',
        'source_created_at_unix'=>$at,'source_timestamp_basis'=>'canonical_recording_unix_v1','payload'=>$payload,
        'payload_sha256'=>hash('sha256',json_encode(array_values($payload), JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES))];
    $case = ['subject'=>$subject,'rows'=>[['journal_id'=>(string)$journal,'source_kind'=>'message','source_id'=>$id*10,
        'source_version_no'=>1,'observed_at_unix'=>$at+1,'snapshot'=>$snapshot]]];
    $packet['deal_value_prediction'] = ModeledConversionDealValue::freeze($packet,$case);
    $pdo->prepare("INSERT INTO modeled_conversion_profile_versions VALUES(?,?,?,?,?,100,?,?)")
        ->execute([$id,...array_values($subject),$now,json_encode($packet)]);
    $pdo->prepare("INSERT INTO modeled_conversion_profile_sources VALUES('anytour','message',?,?,?, ?,?,'present')")
        ->execute([$id*10,$subject['platform'],$id,$id,$journal]);
    $pdo->prepare("INSERT INTO modeled_conversion_stream_versions VALUES(?,'anytour','message',?,1,?,?)")
        ->execute([$journal,$id*10,$at+1,json_encode($snapshot)]);
}
valueCheck($read($one,[])===[10=>1750], 'a real current V3 forecast works even without a Sol assessment');
$count = $pdo->calls;
$all = $read($rows,$inputs);
valueCheck(count($all)===100 && $pdo->calls===$count && $count<=3 && count(array_filter($all,'is_int'))===100,
    'bounded batched scalar reads without a public profile');
valueCheck($all[10]===1750 && $all[11]===8333 && $all[12]===833 && $all[13]===8300,
    'stored percentage, cap and provisional price take precedence over Sol');
$current = $forecast($rows,$inputs);
valueCheck($pdo->calls===$count+1 && count($current)===100
    && $current[10]===($expected(0.083333,'saved',21000)+['priced'=>true])
    && $current[11]===($expected(0.083333,'saved',100000)+['priced'=>true])
    && $current[12]===$expected(0.083333,'saved') && $current[13]===$expected(0.83,'sol'),
    'one batched offer scan and all saved estimates expose their original horizon');
valueCheck($forecast($one,$inputs,$now+2592000)===[10=>$neutral] && $forecast($one,$inputs,$now-1)===[10=>$neutral],
    'future and expired profiles cannot price a new opportunity');
valueCheck($read($one,$inputs,$now+2592000)===[] && $read($one,$inputs,$now-1)===[], 'expired and future estimates rejected');
$bad = $inputs;
$bad[13]['sol']['purchase_30d_pct'] = 101;
$bad[14]['input_id'] = 130;
$bad[15]['input_at']++;
$bad[16]['sol']['purchase_30d_pct'] = 0;
$checked = $read($rows,$bad);
valueCheck(!isset($checked[13]) && !isset($checked[14]) && !isset($checked[15]) && $checked[16]===0,
    'invalid or foreign assessment rejected and genuine zero preserved');
$checked = $forecast($rows,$bad);
valueCheck($checked[13]===$neutral && $checked[14]===$neutral && $checked[15]===$neutral && $checked[16]===$expected(0.0,'sol'),
    'zero from Sol and missing or stale input are distinguishable');

$request = ['id'=>130,'at'=>$at,'interest'=>'request'];
$requestEstimate = $expected($priors['concrete_request']) + ['contextual'=>true];
$hasRequest = [13=>['evidence'=>$request]];
valueCheck($forecast([$rows[13]],$hasRequest)===[13=>$requestEstimate],
    'a current parameterized request refines the default prior without impersonating Sol');
valueCheck($forecast([$rows[13]],$hasRequest,$at+7*86400)===[13=>$expected(0.025)+['aged'=>true]],
    'a week-old request is capped by age, not counted as a content uplift');
valueCheck($forecast([$rows[13]],$hasRequest,$at-1)===[13=>$neutral]
    && $forecast([$rows[13]],[13=>['evidence'=>array_replace($request,['at'=>$at-1])]])===[13=>$neutral]
    && $forecast([$rows[13]],[13=>['evidence'=>array_replace($request,['id'=>140])]])===[13=>$neutral],
    'future, mismatched and foreign evidence is not admissible');
valueCheck($forecast([$rows[13]],[13=>$inputs[13]+$hasRequest[13]])===[13=>$expected(0.83,'sol')]
    && $forecast($one,[10=>['evidence'=>array_replace($request,['id'=>100])]])===[10=>$current[10]],
    'private hints cannot displace admitted Sol or saved estimates');

$pdo->exec('SAVEPOINT interest');
$changeText = $pdo->prepare('UPDATE messages SET text=? WHERE id=130');
$forTurn = static function(string $text) use($pdo,$changeText): array {
    $changeText->execute([$text]);
    $actual = $pdo->query('SELECT id input_id,text input_text,metadata_json input_meta FROM messages WHERE id=130')->fetch(PDO::FETCH_ASSOC);
    return [13=>['evidence'=>Manager3IdeaInterest::evidence($actual)]];
};
foreach ([
    'Добрый день! Ознакомилась. Думаем.'=>['pause',0.025],
    'Да, очень дорогие варианты'=>['price',0.025],
    'Дорого, можно что-то дешевле?'=>['request',$priors['concrete_request']],
    'Пришлите туры в Египет на 9 ночей'=>['request',$priors['concrete_request']],
    'Можно оплатить картой?'=>['offer',$priors['exact_offer_discussion']],
    'Подскажите, как происходит бронирование тура?'=>['offer',$priors['exact_offer_discussion']],
    'А как бронирование тура происходит?'=>['offer',$priors['exact_offer_discussion']],
    'Расскажите подробнее об этом варианте?'=>['offer',$priors['exact_offer_discussion']],
    'Можно подробнее по этому предложению?'=>['offer',$priors['exact_offer_discussion']],
    'Можно ли добавить ребёнка пяти лет?'=>['offer',$priors['exact_offer_discussion']],
    'Можно подобрать тур на двоих?'=>['request',$priors['concrete_request']],
    'Можно к вам за подбором тура?'=>['request',$priors['concrete_request']],
    'Не нужно добавлять ребёнка'=>[null,0.05],
    'Не нужно подробнее по этому предложению'=>[null,0.05],
    '👌'=>['courtesy',0.05],
    '👌🏽'=>['courtesy',0.05],
    '👌 Как оплатить?'=>['offer',$priors['exact_offer_discussion']],
    'Забронируйте этот тур'=>['booking',$priors['general_purchase_intent']],
    'Спасибо, уже не актуально.'=>['decline',0.005],
    '?'=>['ping',0.05],
    'Спасибо!'=>['courtesy',0.05],
    'Если мы поедем в Египет на 8 ночей, как оплатить?'=>[null,0.05],
    '«Забронируйте» — это пример'=>[null,0.05],
    '24–25 декабря'=>[null,0.05],
] as $text=>[$kind,$p]) {
    $turn = $forTurn($text);
    $bound=match ($text) {
        'Подскажите, как происходит бронирование тура?', 'А как бронирование тура происходит?'=>['booking_question'=>true],
        '24–25 декабря'=>['trip'=>['from'=>strtotime('2027-12-24 00:00:00 Europe/Moscow'),
            'until'=>strtotime('2027-12-25 00:00:00 Europe/Moscow')],'end'=>strtotime('2027-12-26 00:00:00 Europe/Moscow')],
        'Пришлите туры в Египет на 9 ночей'=>['trip'=>['min_nights'=>9,'max_nights'=>9,'destination'=>'Египет']],
        default=>[],
    };
    valueCheck($turn[13]['evidence']===['id'=>130,'at'=>$at,'interest'=>$kind]+$bound,
        'only bounded evidence leaves the text reader');
    valueCheck($forecast([$rows[13]],$turn)===[13=>$expected($p)+($p===0.05?[]:['contextual'=>true])],
        'context refines baseline for '.($kind ?? 'no signal'));
}
foreach ([['is_deleted'=>true],['is_bot'=>true],['forwarded'=>true],['type'=>'callback'],['linked_message'=>['type'=>'forward']]] as $meta) {
    valueCheck(Manager3IdeaInterest::classify('Забронируйте тур',$meta)===null, 'indirect instructions ignored');
}
valueCheck(Manager3IdeaInterest::classify('Подберите тур'.str_repeat(' ',256).'не нужно',[])===null
    && Manager3IdeaInterest::evidence(['input_id'=>130,'input_text'=>'Подберите тур','input_meta'=>'{}'])===null,
    'a clipped reversal or missing receipt cannot grant positive interest');
$photo=['attachments'=>[['type'=>'image']]];
valueCheck(Manager3IdeaInterest::classify('Можно подробнее по этому предложению?', $photo)==='offer'
    && Manager3IdeaInterest::classify('Можно подробнее по этому предложению?', $photo+['forwarded'=>true])===null
    && Manager3IdeaInterest::classify('Бронируйте', $photo)===null,
    'an explicit question in a caption can identify interest, never booking or forwarded intent');
$pdo->exec("UPDATE conversations SET lead_stage_key='booking' WHERE id=13");
$booking = $forTurn('Да, бронируем');
valueCheck($forecast([$rows[13]],$booking,$at+86399)===[13=>$expected($priors['general_purchase_intent'])]
    && $forecast([$rows[13]],$booking,$at+86400)===[13=>$expected($priors['concrete_request'])+['aged'=>true]],
    'a booking stage has a bounded lifetime even with no later activity');
$pause = $forTurn('Подумаем');
valueCheck($forecast([$rows[13]],$pause)===[13=>$expected(0.025)+['contextual'=>true]],
    'an explicit pause supersedes the booking stage');
$paused=[13=>$inputs[13]+$pause[13]];
valueCheck($forecast([$rows[13]],$paused)===[13=>$expected(0.025,'sol')]
    && $read([$rows[13]],$paused)===[13=>8300],
    'a current pause caps the live estimate without overwriting the original assessment');
$objection=$forTurn('Да, очень дорогие варианты');
$objectionValue=$forecast([$rows[13]],[13=>$inputs[13]+$objection[13]]);
$lower=$forTurn('Дорого, можно что-то дешевле?');
$active=[13=>$inputs[13]+$lower[13]];
valueCheck($forecast([$rows[13]],$active)===[13=>$expected(0.83,'sol')]
    && $objectionValue===[13=>$expected(0.025,'sol')],
    'a fresh request for cheaper options remains distinct from an objection alone');
$older=$forecast([$rows[13]],$active,$at+4*86400)[13];
valueCheck($older['value_rub']<8300 && $older['value_rub']>0
    && $forecast([$rows[13]],$active,$at+6*86400)[13]['value_rub']<$older['value_rub']
    && $forecast([$rows[13]],$active,$at+86400)[13]===$expected(0.83,'sol'),
    'an unanswered assessment ages after a day without a stage change');
$frozen=[10=>$inputs[10]+['evidence'=>['id'=>100,'at'=>$at,'interest'=>'request']]];
$laterSaved=$forecast($one,$frozen,$at+6*86400)[10];
valueCheck($laterSaved['value_rub']>0 && $laterSaved['value_rub']<$current[10]['value_rub']
    && $laterSaved['horizon_unix']===$current[10]['horizon_unix'] && $read($one,$frozen,$at+6*86400)===[10=>1750],
    'time changes the active projection of a verified frozen forecast, never the source or its horizon');
$pdo->exec("UPDATE conversations SET lead_stage_key='new' WHERE id=13");
$turn = $forTurn($question);
$answeredRow = [array_replace($rows[13],['latest_message_id'=>131])];
$pdo->exec("INSERT INTO messages VALUES(131,13,'outbound','manager','Отправил варианты','max','{}')");
valueCheck($forecast($answeredRow,$turn)===[13=>$requestEstimate] && $pdo->calls===2,
    'an answered request plus one independent historical selection scan');
$estimatePackage=static fn(array $package)=>Manager3IdeaValue::forecasts($pdo,$answeredRow,$turn,$now+86400,
    $settled,[13=>$package+['id'=>131,'at'=>$now,'rub'=>210000]]);
valueCheck($estimatePackage([])===[13=>$expected($priors['concrete_request'],'baseline',14700)+['contextual'=>true,'priced'=>true]]
    && $estimatePackage(['rub'=>3000000])===[13=>$expected($priors['concrete_request'],'baseline',100000)+['contextual'=>true,'priced'=>true]],
    'a current package review uses 7 percent of the party amount and the shared cap');
foreach ([['id'=>130],['at'=>$at-1],['at'=>$now+1],['rub'=>0]] as $changed) {
    valueCheck($estimatePackage($changed)===[13=>$requestEstimate], 'another send or invalid package cannot change a baseline');
}
$pdo->exec("INSERT INTO modeled_conversion_profile_sources VALUES('anytour','message',131,'max','13','13',31,'removed')");
valueCheck($estimatePackage([])===[13=>$requestEstimate], 'a removed outbound source cannot price a review');
$pdo->exec("DELETE FROM modeled_conversion_profile_sources WHERE source_id=131");
$pdo->exec("UPDATE messages SET sender_type='ai' WHERE id=131");
valueCheck($forecast($answeredRow,$turn)===[13=>$neutral], 'unverified handoff grants no older evidence');
$pdo->exec("UPDATE messages SET sender_type='customer',direction='inbound',text='Другая поездка' WHERE id=131");
valueCheck($forecast($answeredRow,$turn)===[13=>$neutral], 'a later customer turn invalidates the remembered request');
$pdo->exec("INSERT INTO messages VALUES(101,10,'outbound','manager','Выслали','telegram','{}')");
$after = [array_replace($rows[10],['latest_message_id'=>101])];
valueCheck($forecast($after,[10=>['evidence'=>array_replace($request,['id'=>100])]])===[10=>$neutral],
    'a prior saved price cannot be activated by baseline evidence after a reply');
$offerAt=$now+60;
$reviewAt=$offerAt+86400;
$departure=strtotime(gmdate('Y-m-d',$reviewAt+6*86400).' 00:00:00 Europe/Moscow');
$delivered=['id'=>101,'at'=>$offerAt,'rub'=>180000,
    'options'=>[['departure'=>$departure,'amount'=>180000,'nights'=>7]]];
$signal=['evidence'=>['id'=>100,'at'=>$at,'interest'=>'request','trip'=>['min_nights'=>7,'max_nights'=>7]]];
$review=static function(array $offer) use($pdo,$after,$signal,$reviewAt): array {
    return Manager3IdeaValue::forecasts($pdo,$after,[10=>$signal],$reviewAt,$settled,[10=>$offer])[10];
};
$exact=$review($delivered);
$short=$far=$delivered;
$short['options'][0]['nights']=5;
$far['options'][0]['departure']+=140*86400;
valueCheck(($exact['base_rub']??0)===12600 && !empty($exact['priced']) && ($exact['fit']??null)==='match'
    && $exact['value_rub']>$review($short)['value_rub'] && $exact['value_rub']>$review($far)['value_rub'],
    'profiled customer: use the current delivered package and distinguish duration and departure');
$two=$short;
$two['options'][]=['departure'=>$departure,'amount'=>210000,'nights'=>7];
valueCheck($review($two)['base_rub']===14700, 'choose price, nights and departure together for the best fitting package');
$pdo->exec('SAVEPOINT tested_receipt');
$dispatch=['direction'=>'outbound','sender_type'=>'manager','text'=>'Выслали','metadata_json'=>'{}'];
$deliveredSnapshot=['source_id'=>'101','source_kind'=>'message','project_key'=>'anytour','platform'=>'telegram',
    'customer_key'=>'10','conversation_id'=>'10','source_status'=>'present','payload_status'=>'copied',
    'source_created_at_unix'=>$offerAt,'payload_sha256'=>hash('sha256',json_encode(array_values($dispatch),JSON_UNESCAPED_UNICODE))];
$pdo->exec("INSERT INTO modeled_conversion_profile_sources VALUES('anytour','message',101,'telegram','10','10',88,'present')");
valueCheck($review($delivered)===$neutral,'missing journal cannot price a tracked review');
$pdo->prepare("INSERT INTO modeled_conversion_stream_versions VALUES(88,'anytour','message',101,1,?,?)")
    ->execute([$offerAt+1,json_encode($deliveredSnapshot)]);
valueCheck($review($delivered)===$exact,'verified outbound evidence preserves a current opportunity');
// A date can match while the amount belongs to a different party.
$pdo->exec('SAVEPOINT party_answers');
$journalAnswers=static function(array $series) use($pdo,$at): array {
    $profile=json_decode($pdo->query("SELECT profile_json FROM modeled_conversion_profile_versions WHERE id=10")->fetchColumn(),true);
    foreach ($series as $mid=>$text) {
        $customer=$mid%2===0;
        $stamp=$at-100+$mid;
        $turnMeta=json_encode(ConversationRecordClock::stamp(['type'=>'message'],$stamp));
        $msg=[$customer?'inbound':'outbound',$customer?'customer':'ai',$text,$turnMeta];
        $pdo->prepare("REPLACE INTO messages VALUES(?,10,?,?,?,'telegram',?)")->execute([$mid,...$msg]);
        $copy=['project_key'=>'anytour','platform'=>'telegram','customer_key'=>'10','conversation_id'=>'10',
            'source_id'=>$mid,'source_kind'=>'message','source_status'=>'present','payload_status'=>'copied',
            'source_created_at_unix'=>$stamp,'payload_sha256'=>hash('sha256',json_encode($msg,JSON_UNESCAPED_UNICODE))];
        $jid=$mid-70;
        if ($mid!==100) {
            $pdo->prepare("INSERT INTO modeled_conversion_profile_sources VALUES('anytour','message',?,'telegram','10','10',?,'present')")
                ->execute([$mid,$jid]);
            if ($customer) $profile['profile']['observation_input']['evidence'][]=['kind'=>'customer_message','id'=>'message:journal:'.$jid];
        }
        $pdo->prepare("REPLACE INTO modeled_conversion_stream_versions VALUES(?,'anytour','message',?,1,?,?)")
            ->execute([$jid,$mid,$stamp+1,json_encode($copy)]);
    }
    $pdo->prepare("UPDATE modeled_conversion_profile_versions SET profile_json=? WHERE id=10")->execute([json_encode($profile)]);
    return Manager3IdeaInterest::evidence(['input_id'=>100,'input_meta'=>$turnMeta,'input_text'=>$text]);
};
// Current prices can be accepted before the historical offer reader runs.
// Match the requested resort on the same option as the total, never on a hotel name.
(static function()use($pdo,$journalAnswers,$after,$offerAt,$reviewAt,$delivered):void {
    $q=ModeledConversionQuestionnaireContext::QUESTIONS;
    $evaluate=static function(string $where,string $date,string $body,int|array $missing=0)use($pdo,$journalAnswers,$after,$offerAt,$reviewAt,$delivered,$q):array {
        $pdo->exec('SAVEPOINT resort_test');
        $a=$journalAnswers(array_combine(range(89,100),[$q['date'],$date,$q['city'],'Казань',$q['country'],$where,
            $q['adults'],'3',$q['children'],'Нет',$q['nights'],'7']));
        if (is_array($missing)) {
            $pdo->prepare("UPDATE modeled_conversion_stream_versions SET version_no=2 WHERE source_id IN (?,?)")
                ->execute($missing);
        } elseif ($missing && $missing%2) {
            $pdo->prepare("UPDATE modeled_conversion_stream_versions SET version_no=2 WHERE source_id=?")->execute([$missing]);
        } elseif ($missing) {
            // The row is still present in the journal. This profile cannot use its answer.
            $doc=json_decode($pdo->query("SELECT profile_json FROM modeled_conversion_profile_versions WHERE id=10")->fetchColumn(),true);
            $refs=&$doc['profile']['observation_input']['evidence'];
            $refs=array_values(array_filter($refs,static fn($ref)=>$ref['id']!=='message:journal:'.($missing-70)));
            $pdo->prepare("UPDATE modeled_conversion_profile_versions SET profile_json=? WHERE id=10")->execute([json_encode($doc)]);
        }
        $options=Manager3IdeaOutreach::comparisonOptions($body,$offerAt);
        foreach ($options as &$o) unset($o['origin']);
        unset($o);
        $offer=['options'=>$options,'rub'=>min(array_column($options,'amount'))]+$delivered;
        $g=[];
        $result=Manager3IdeaValue::forecasts($pdo,$after,[10=>['evidence'=>$a]],$reviewAt,$settled,[10=>$offer],$g,true)[10];
        $pdo->exec('ROLLBACK TO resort_test; RELEASE resort_test');
        return $result;
    };
    $other="✈️ из Казани → Египет, Шарм-эль-Шейх\n📅 03.04 на 🌙 7 ночей\n🌴 Palm Beach 4*\n🛌 Standard, 3 взрослых\n🍽 AI\n🔥 210 000 RUB";
    $target=str_replace(['Шарм-эль-Шейх','210 000'],['Хургада','240 000'],$other);
    $vague=str_replace([', Шарм-эль-Шейх','Palm Beach'],['','Хургада Beach'],$other);
    foreach (['Кроме Хургады','Египет, Хургада или Шарм','Хургада Beach','Хургада или другой курорт'] as $ambiguous) {
        valueCheck(Manager3TripFit::resort($ambiguous,'Египет')===null,'only a single explicit place can veto a different resort');
    }
    foreach (['Начало апреля','3 апреля'] as $date) {
        foreach (['Египет, Хургада','Хургада, Египет','В Хургаду','Хургада!'] as $name) {
            $qualified=$evaluate($name,$date,$other);
            valueCheck(($qualified['fit']??'')==='mismatch' && empty($qualified['priced']),'a qualified resort still identifies one place');
        }
        foreach ([93,94,95,96,97,98,[93,94],[95,96],[97,98]] as $lost) {
            foreach ([$other,$target] as $quote) {
                $cut=$evaluate('Хургада',$date,$quote,$lost);
                valueCheck(empty($cut['priced']) && !isset($cut['days'])
                    && ($cut['fit']??'')!=='match','later nights alone cannot recover a missing route or party answer');
            }
        }
        $wrongParty=$evaluate('Хургада',$date,str_replace('3 взрослых','2 взрослых',$target),94);
        valueCheck(($wrongParty['fit']??null)==='mismatch' && empty($wrongParty['priced']),
            'a missing destination cannot erase a verified party conflict');
        $wrong=$evaluate('Хургада',$date,$other."\n".$other);
        valueCheck(($wrong['fit']??'')==='mismatch' && empty($wrong['priced']),'a country alone cannot validate a different resort');
        if ($date==='Начало апреля') valueCheck(!isset($wrong['days']),'a rejected resort supplies no departure countdown');
        $unknown=$evaluate('Хургада',$date,$vague);
        valueCheck(($unknown['fit']??'')!=='match' && empty($unknown['priced']),'a hotel name cannot establish a resort or its price');
        $hotel=str_replace('Шарм-эль-Шейх','отель Хургада Beach',$other);
        $uncertain=$evaluate('Хургада',$date,$hotel);
        valueCheck(($uncertain['fit']??'')!=='match' && empty($uncertain['priced']),'a hotel in the route header is not a resort');
        foreach ([$target,$other."\n".$target,$target."\n".$other,$hotel."\n".$target] as $body) {
            $right=$evaluate('Хургада',$date,$body);
            valueCheck(($right['fit']??'')==='match' && $right['base_rub']===16800 && !empty($right['priced']),
                'a mixed selection uses the matching resort total regardless of order');
        }
        $broad=$evaluate('Египет',$date,$other."\n".$target);
        valueCheck(($broad['fit']??'')==='match' && $broad['base_rub']===14700,'an open destination can use either resort');
    }
})();
// The final customer turn must be adjacent to its own question.
$series=[93=>'Сколько будет взрослых туристов?',94=>'4',95=>'Будут дети? Если да — сколько?',96=>'Нет',
    97=>'На сколько ночей планируете поездку?',98=>'6-7',
    99=>'Какая ориентировочная дата вылета?',100=>gmdate('d.m.Y',$departure+10800)];
$lastAnswer=$journalAnswers($series);
$family=$delivered;
$family['options'][0]['adults']=2;
$checkParty=static fn(array $offer)=>Manager3IdeaValue::forecasts($pdo,$after,[10=>['evidence'=>$lastAnswer]],
    $reviewAt,$settled,[10=>$offer])[10];
$wrongSize=$checkParty($family);
valueCheck(($wrongSize['fit']??null)==='mismatch' && !isset($wrongSize['priced']) && $wrongSize['base_rub']===10000,
    'a quotation for two cannot match a verified four-adult questionnaire even on the right day');
$family['options'][]=array_replace($family['options'][0],['adults'=>4,'amount'=>280000]);
valueCheck($checkParty($family)['base_rub']===19600 && $checkParty($family)['fit']==='match',
    'price the verified four-person option with its own date and nights');
foreach (["UPDATE messages SET text='3' WHERE id=94","UPDATE messages SET text='Сколько ночей?' WHERE id=93",
    "UPDATE modeled_conversion_profile_sources SET source_status='removed' WHERE source_id=94",
    "UPDATE modeled_conversion_stream_versions SET version_no=2 WHERE source_id=95",
    "UPDATE modeled_conversion_profile_sources SET customer_key='17' WHERE source_id=94"] as $change) {
    $pdo->exec('SAVEPOINT no_mix');
    $pdo->exec($change);
    valueCheck($checkParty($family)['base_rub']!==19600,'never use an unverified earlier answer');
    $pdo->exec('ROLLBACK TO no_mix; RELEASE no_mix');
}
$pdo->exec('ROLLBACK TO party_answers; RELEASE party_answers');

// Exercise the direct pricing path before the history comparison. The
// later answers would also fit the old date if the period prompt were lost.
$left=gmdate('d.m.Y',$departure+10800);
$right=gmdate('d.m.Y',$departure+5*86400+10800);
$correctedForm=[87=>'Когда планируете отдых? Можно указать примерные даты.',88=>"$left-$right",
    89=>"Что означают эти даты?\n«Даты поездки» — нужно вылететь $left и вернуться $right.\n"
        ."«Любой вылет» — можно вылететь в любой день с $left по $right.\nНапишите подходящий вариант или «Позвать менеджера».",
    90=>gmdate('d.m.y',$departure-86400+10800),91=>'Из какого города планируете вылет?',92=>'Казань',
    93=>'Куда хотите поехать?',94=>'Египет',95=>'Сколько будет взрослых туристов?',96=>'2',
    97=>'Будут дети? Если да — сколько?',98=>'Нет',99=>'На сколько ночей планируете поездку?',100=>'6'];
$correctedQuote=$delivered;
$correctedQuote['options'][0]=['nights'=>6,'city_key'=>Manager3OfferGap::cityKey('Казань'),
    'destination'=>'Египет','adults'=>2,'children'=>0]+$delivered['options'][0];
foreach ([false,true] as $withChild) {
    $pdo->exec('SAVEPOINT corrected_form');
    $form=$correctedForm;
    if ($withChild) array_splice($form,-3,1,['1','Сколько лет детям?','1 год 11 месяцев']);
    $answer=$journalAnswers(array_combine(range(101-count($form),100),$form));
    $compareCorrected=static fn(array $offer)=>Manager3IdeaValue::forecasts($pdo,$after,[10=>['evidence'=>$answer]],
        $reviewAt,$settled,[10=>$offer])[10]['fit']??null;
    $sameDay=$correctedQuote;
    $sameDay['options'][0]['departure']-=86400;
    valueCheck($compareCorrected($correctedQuote)===($withChild?'mismatch':'partial')
        && $compareCorrected($sameDay)===($withChild?'mismatch':'match'),
        'verified corrected day and explicit child count survive later hotel-night answers');
    foreach (($withChild?[87,88,97,98]:[88,89,90]) as $missing) {
        $pdo->exec("SAVEPOINT missing_answer; UPDATE modeled_conversion_profile_sources SET source_status='removed' WHERE source_id=$missing");
        valueCheck($compareCorrected($sameDay)!=='match' && $compareCorrected($correctedQuote)!=='match',
            'losing a clarification cannot confirm a quote from later answers alone');
        $pdo->exec('ROLLBACK TO missing_answer; RELEASE missing_answer');
    }
    $pdo->exec('ROLLBACK TO corrected_form; RELEASE corrected_form');
}

// Keep the live bot wording local to the private forecast. Verify every
// intervening message before a prior date can affect an option.
$pairs=new ReflectionMethod(Manager3TripAnswers::class,'pairs');
$answersFor=static function(string $ages) use($pairs,$at):array {
    $sequence=['Какая ориентировочная дата вылета?',gmdate('d.m.Y',$at+864000),
        'Из какого города вам удобно вылететь?','Москва','Сколько будет взрослых туристов?','2',
        'Будут дети? Если да — сколько?','2','Сколько лет детям?',$ages,
        'Сколько ночей вы хотите провести в отеле? Ночи в дороге не учитывайте.','7'];
    $list=$refs=[];
    foreach ($sequence as $i=>$text) {
        $list[]=['at'=>$at-60+$i,'journal_id'=>$i+1,'body'=>$text,'meta'=>'{}',
            'sender_type'=>$i%2?'customer':'ai','direction'=>$i%2?'inbound':'outbound'];
        if ($i%2) $refs['message:journal:'.($i+1)]=true;
    }
    return $pairs->invoke(null,array_reverse($list),$refs);
};
$verifiedFamily=$answersFor('5 и 9 лет');
valueCheck(isset($verifiedFamily['from']) && $verifiedFamily['adults']===2 && $verifiedFamily['children']===2
    && $verifiedFamily['min_nights']===7 && !isset($verifiedFamily['ages'])
    && !isset($answersFor('9')['from']) && !isset($answersFor('19, 3')['adults']),
    'a child count must agree with the age answer before using earlier family and date criteria');
foreach (['А на шри Ланку в теже даты','В Египет на те же даты','А можно на эти же числа?'] as $referential) {
    $hint=Manager3IdeaInterest::evidence(['input_id'=>100,'input_meta'=>$metadata,'input_text'=>$referential]);
    valueCheck(!empty($hint['trip']['unresolved']),'same-date reference is not proof of the new date');
    $ambiguous=Manager3IdeaValue::forecasts($pdo,$after,[10=>['evidence'=>$hint]],$reviewAt,$settled,[10=>$delivered])[10];
    valueCheck($ambiguous['fit']==='unknown' && $ambiguous['probability']<0.084,
        'no date fit or urgency uplift from an unresolved time reference');
}
foreach ([
    "UPDATE messages SET text='Цена изменилась' WHERE id=101",
    "UPDATE modeled_conversion_profile_sources SET customer_key='010' WHERE source_id=101",
    "UPDATE modeled_conversion_stream_versions SET snapshot_json=json_set(snapshot_json,'$.source_status','removed') WHERE id=88",
    "INSERT INTO modeled_conversion_stream_versions SELECT 101,project_key,source_kind,source_id,2,observed_at_unix,snapshot_json
        FROM modeled_conversion_stream_versions WHERE id=88"
] as $changed) {
    $pdo->exec("SAVEPOINT change_offer; $changed");
    valueCheck($review($delivered)===$neutral,'changed or superseded offer rejected');
    $pdo->exec('ROLLBACK TO change_offer; RELEASE change_offer');
}
$pdo->exec('ROLLBACK TO tested_receipt; RELEASE tested_receipt');
$pdo->exec("UPDATE modeled_conversion_profile_versions SET profile_json=json_set(profile_json,'$.access_status','denied') WHERE id=10");
valueCheck($review($delivered)===$neutral,'a delivered option cannot bypass a denied profile');
$pdo->exec('ROLLBACK TO interest; RELEASE interest');

// A numeric answer immediately before the confirmed handoff is a live request,
// even on the second day. A bare number or a different handoff is not.
$pdo->exec('SAVEPOINT pending_form');
$tail=$journalAnswers([89=>"Здравствуйте! 👋\nКогда планируете отдых? Можно указать примерные даты.",
    90=>gmdate('d.m.Y',$at+2*86400+10800),91=>'Из какого города планируете вылет?',92=>'Сочи',
    93=>'Куда хотите поехать?',94=>'Египет',95=>'Сколько будет взрослых туристов?',96=>'2',
    97=>'Будут дети? Если да — сколько?',98=>'Нет',99=>'На сколько ночей планируете поездку?',100=>'7']);
$pdo->exec("ALTER TABLE messages ADD COLUMN sender_id TEXT");
$ack=ConversationRecordClock::stamp(['ghost_handoff_ack_for'=>100,'has_buttons'=>true], $at+2);
$pdo->prepare("INSERT INTO messages VALUES(101,10,'outbound','ai','Запрос передан менеджеру','telegram',?,NULL)")
    ->execute([json_encode($ack)]);
$signals=Manager3IdeaSignals::read($pdo,7,$after);
$signals[10]['evidence']=$tail;
$later=$at+39*3600;
$pendingValue=$forecast($after,$signals,$later)[10];
valueCheck(!empty($pendingValue['confirmed_request']) && $pendingValue['source']==='saved'
    && $pendingValue['base_rub']===21000 && $pendingValue['days']===0 && $pendingValue['value_rub']>1750,
    'a current verified questionnaire keeps the saved amount and uses the actual departure date');
$work=['task_id'=>null,'needed'=>true,'restricted'=>false,'promise'=>false,'since'=>$at+1,'due'=>null];
$ranked=static fn(array $i,array $v)=>Manager3IdeaFeed::rank($after[0]+['first_reply'=>true],$work,$i,
    $later,$v['value_rub'],$v['source']==='baseline',!empty($v['confirmed_request']),$v['deadline_days'] ?? null);
$candidate=$ranked($signals[10],$pendingValue);
valueCheck($candidate['sort'][0]===3 && !empty($candidate['idea']['departure_soon']) && $candidate['idea']['action']==='prepare_selection'
    && $candidate['turn']===100 && !isset($candidate['idea']['confirmed_request']),
    'a short final answer ranks like a direct request ahead of a routine offer review');
valueCheck($ranked(['next_action'=>'no_contact']+$signals[10],$pendingValue)['idea_next']==='review'
    && !$forecast($after,[10=>['next_action'=>'no_contact']+$signals[10]],$later),
    'verified questionnaire cannot override contact review');
valueCheck(!isset($forecast($after,$signals,$at+63*3600)[10]['confirmed_request'])
    && !isset($forecast($after,[10=>['evidence'=>$tail]],$later)[10]['confirmed_request']),
    'neither expired dates nor an unbound handoff promote old answers');
$pdo->exec('SAVEPOINT low_context');
$sparse=json_decode($pdo->query("SELECT profile_json FROM modeled_conversion_profile_versions WHERE id=10")->fetchColumn(),true);
$formModel=new ModeledConversionSemanticPrediction($sparse['subject'],$freeze,$freeze,$freeze,'100','100',null,true);
$sparse['semantic_prediction']=$formModel->finish([]);
$sparse['deal_value_prediction']=ModeledConversionDealValue::freeze($sparse,['rows'=>[]]);
$pdo->prepare("UPDATE modeled_conversion_profile_versions SET profile_json=? WHERE id=10")->execute([json_encode($sparse)]);
$provisional=$forecast($after,$signals,$later)[10];
valueCheck(!empty($provisional['confirmed_request']) && $provisional['source']==='baseline'
    && $provisional['base_rub']===10000 && !isset($provisional['priced']) && $provisional['days']===0,
    'insufficient prediction context keeps a questionnaire provisional and unpriced');
$formModel->knownOperationalOutcome('journal:40',$at+10,$at+11,1);
$sparse['semantic_prediction']=$formModel->finish([]);
$sparse['deal_value_prediction']=ModeledConversionDealValue::freeze($sparse,['rows'=>[]]);
$pdo->prepare("UPDATE modeled_conversion_profile_versions SET profile_json=? WHERE id=10")->execute([json_encode($sparse)]);
valueCheck($forecast($after,$signals,$later)===[],'a confirmed questionnaire cannot override a known sale');
$pdo->exec('ROLLBACK TO low_context; RELEASE low_context');
$pdo->exec("SAVEPOINT tracked_ack;
    INSERT INTO modeled_conversion_profile_sources VALUES('anytour','message',101,'telegram','10','10',88,'present')");
valueCheck(!isset($forecast($after,$signals,$later)[10]['confirmed_request']),'a partially journalled handoff is not a receipt');
$ackSnapshot=array_replace($deliveredSnapshot,['source_created_at_unix'=>$at+2,
    'payload_sha256'=>hash('sha256',json_encode(['outbound','ai','Запрос передан менеджеру',json_encode($ack)],JSON_UNESCAPED_UNICODE))]);
$pdo->prepare("INSERT INTO modeled_conversion_stream_versions VALUES(88,'anytour','message',101,1,?,?)")
    ->execute([$at+3,json_encode($ackSnapshot)]);
valueCheck($forecast($after,$signals,$later)[10]===$pendingValue,'a current journalled handoff preserves priority');
$pdo->exec("UPDATE modeled_conversion_profile_sources SET source_status='removed' WHERE source_id=101");
valueCheck(!isset($forecast($after,$signals,$later)[10]['confirmed_request']),'a withdrawn handoff cannot grant priority');
$pdo->exec('ROLLBACK TO tracked_ack; RELEASE tracked_ack');
foreach (["UPDATE messages SET text='другой вопрос' WHERE id=93",
    "UPDATE messages SET metadata_json=json_remove(metadata_json,'$.ghost_handoff_ack_for') WHERE id=101",
    "UPDATE modeled_conversion_profile_sources SET source_status='scope_excluded' WHERE source_id=94",
    "UPDATE modeled_conversion_profile_versions SET profile_json=json_set(profile_json,'$.access_status','denied')",
    "UPDATE modeled_conversion_profile_sources SET customer_key='17' WHERE source_id=96"] as $change) {
    $pdo->exec("SAVEPOINT detached; $change");
    $ordinary=$forecast($after,$signals,$later)[10];
    valueCheck(!isset($ordinary['confirmed_request']) && $ranked($signals[10],$ordinary)['sort'][0]===9,
        'denied, edited and unrelated answers cannot qualify the last number');
    $pdo->exec('ROLLBACK TO detached; RELEASE detached');
}
// No native fallback while a profile or even one journal reference exists.
$pdo->exec("SAVEPOINT native_form;
    DELETE FROM modeled_conversion_profile_versions WHERE conversation_id='10';
    DELETE FROM modeled_conversion_profile_sources WHERE conversation_id='10';
    DELETE FROM modeled_conversion_stream_versions WHERE source_id BETWEEN 89 AND 101");
$untracked=$forecast($after,$signals,$later)[10];
$nativeCalls=$pdo->calls;
valueCheck(!empty($untracked['confirmed_request']) && !empty($untracked['contextual'])
    && $untracked['source']==='baseline' && $untracked['base_rub']===10000 && !isset($untracked['priced'])
    && $untracked['days']===0 && $ranked($signals[10],$untracked)['sort'][0]===3,
    'a current unprofiled handoff can use only a complete form and its departure, never a price');
$pdo->exec('SAVEPOINT resort_timing');
foreach (['Нячанг','ФУКУОК','Хайнань','Нячанг или Бали','из Нячанга','не Хайнань','Город'] as $name) {
    $pdo->prepare('UPDATE messages SET text=? WHERE id=94')->execute([$name]);
    $currentForm=$forecast($after,$signals,$later)[10];
    valueCheck(in_array($name,['Нячанг','ФУКУОК','Хайнань'],true)
        ? $currentForm===$untracked : !isset($currentForm['confirmed_request']),
        'only an exact known resort can complete the unanswered form');
}
$pdo->exec("UPDATE messages SET text='Нячанг' WHERE id=94; UPDATE messages SET text='Не знаю' WHERE id=92");
valueCheck(!isset($forecast($after,$signals,$later)[10]['confirmed_request']),
    'a resort cannot supply a missing departure city');
$pdo->exec('ROLLBACK TO resort_timing; RELEASE resort_timing');
// A family can complete timing and party after answering the first date
// prompt with an unrelated place. That place cannot establish a destination.
$pdo->exec('SAVEPOINT family_timing; DELETE FROM messages WHERE conversation_id=10 AND id<=100');
$future=(new DateTimeImmutable('@'.$at))->setTimezone(new DateTimeZone('Europe/Moscow'))->setTime(0,0)->modify('+17 days');
$months=explode(' ','января февраля марта апреля мая июня июля августа сентября октября ноября декабря');
$literal=$future->format('j').$months[(int)$future->format('n')-1];
$sequence=[85=>'Когда планируете отдых? Можно указать примерные даты.',86=>'Хургада',
    87=>'Из какого города планируете вылет?',88=>'Казань',89=>'Сколько будет взрослых туристов?',90=>'1',
    91=>'Будут дети? Если да — сколько?',92=>'Да',93=>'Будут дети? Если да — сколько?',94=>'2ребёнка',
    95=>'Сколько лет детям?',96=>'4года 9лет',97=>'На сколько ночей планируете поездку?',98=>'8',
    99=>'Какая ориентировочная дата вылета?',100=>$literal];
$familyRows=[];
foreach ($sequence as $id=>$text) {
    $customer=$id%2===0;
    $message=[$customer?'inbound':'outbound',$customer?'customer':'ai',$text,
        json_encode(ConversationRecordClock::stamp(['type'=>'message'],$at-100+$id))];
    $pdo->prepare("INSERT INTO messages VALUES(?,10,?,?,?,'telegram',?,NULL)")->execute([$id,...$message]);
    $familyRows[$id]=array_combine(['direction','sender_type','body','meta'],$message);
}
$bound=Manager3IdeaSignals::read($pdo,7,$after);
$bound[10]['evidence']=Manager3IdeaInterest::evidence(['input_id'=>100,'input_meta'=>$familyRows[100]['meta'],'input_text'=>$literal]);
$value=$forecast($after,$bound,$now)[10];
$sort=Manager3IdeaFeed::rank($after[0]+['first_reply'=>true],$work,$bound[10],$now,$value['value_rub'],true,
    !empty($value['confirmed_request']),$value['deadline_days'] ?? null)['sort'];
valueCheck(!empty($value['confirmed_request']) && $value['days']===17 && $value['value_rub']>$neutral['value_rub']
    && $value['base_rub']===10000 && !isset($value['priced']) && !isset($value['fit']) && !isset($value['deadline_days'])
    && $sort[0]===5 && $sort[1]===0 && $sort[2]===-$value['value_rub'],
    'a current family handoff competes on timing without inventing a quote, destination or booking');
$timing=static function(array $changes) use($familyRows,$at):array {
    $list=$familyRows;
    foreach ($changes as $id=>$body) {
        if ($body===null) unset($list[$id]);
        else $list[$id]['body']=$body;
    }
    return Manager3TripAnswers::nativeDates(array_reverse($list),$at);
};
$justDates=['from'=>$future->getTimestamp(),'until'=>$future->getTimestamp()];
valueCheck($timing([91=>null,92=>null,94=>'1 ребёнок',96=>'6 лет',100=>preg_replace('/(\d+)/','$1 ',$literal)])===$justDates
    && $timing([94=>'3 ребенка',96=>'1 год, 7 лет и 12 лет'])===$justDates,
    'ordinary family answers with or without a repeated count return only the departure');
foreach ([[88=>'не знаю'],[89=>'Сколько ночей?'],[92=>'Нет'],[94=>'3'],[96=>'4 9'],[96=>'18 лет, 4 года'],
    [97=>'Сколько лет детям?'],[98=>'не знаю'],[100=>'31февраля'],[100=>$literal.' или позже']] as $change) {
    valueCheck(!$timing($change),'family timing requires an unbroken, unambiguous series');
}
$pdo->exec('ROLLBACK TO family_timing; RELEASE family_timing');
foreach ([[3,34],[1,4]] as [$begin,$end]) {
    $pdo->exec('SAVEPOINT flexible_range');
    $range=gmdate('d.m.Y',$at+$begin*86400+10800).' – '.gmdate('d.m.Y',$at+$end*86400+10800);
    $pdo->prepare("UPDATE messages SET text=? WHERE id=90")->execute([$range]);
    $flexible=$forecast($after,$signals,$later)[10];
    valueCheck(!empty($flexible['confirmed_request']) && !isset($flexible['deadline_days'])
        && $ranked($signals[10],$flexible)['sort'][0]===5 && $ranked($signals[10],$flexible)['sort'][1]===0,
        'a wide or already open date window on a complete form is not an imminent departure');
    $pdo->exec('ROLLBACK TO flexible_range; RELEASE flexible_range');
}
foreach (["UPDATE messages SET metadata_json=json_remove(metadata_json,'$.ghost_handoff_ack_for') WHERE id=101",
    "UPDATE messages SET metadata_json=json_set(metadata_json,'$.ghost_handoff_ack_for',98) WHERE id=101",
    "UPDATE messages SET metadata_json=json_set(metadata_json,'$.is_hidden',1) WHERE id=96",
    "UPDATE messages SET metadata_json=json_set(metadata_json,'$.is_spam',1) WHERE id=92",
    "UPDATE messages SET text='Не пишите мне' WHERE id=92",
    "UPDATE messages SET metadata_json=json_set(metadata_json,'$.edited_at',1) WHERE id=93",
    "UPDATE messages SET metadata_json='{}' WHERE id=94",
    "UPDATE messages SET channel='max' WHERE id=94",
    "UPDATE messages SET sender_type='manager' WHERE id=97",
    "UPDATE conversations SET manager_id=8 WHERE id=10",
    "UPDATE conversations SET closed_at='2026-01-01' WHERE id=10",
    "INSERT INTO modeled_conversion_profile_sources VALUES('anytour','event',777,'telegram','10','10',777,'present')",
    "INSERT INTO modeled_conversion_profile_sources VALUES('anytour','message',94,'telegram','12','12',777,'removed')",
    "INSERT INTO modeled_conversion_stream_versions VALUES(777,'anytour','message',94,1,1,'{}')",
    "DROP TABLE modeled_conversion_stream_versions"] as $change) {
    $pdo->exec("SAVEPOINT broken_form; $change");
    valueCheck(!isset($forecast($after,$signals,$later)[10]['confirmed_request']),
        'never bridge a broken native form, missing receipt, wrong actor or incomplete journal');
    $pdo->exec('ROLLBACK TO broken_form; RELEASE broken_form');
}
// One full page of otherwise independent handoffs must cost the same number
// of read statements as one, with no cross-conversation references.
$batchRows=$after;
$batchSignals=$signals;
foreach (range(201,399) as $cid) {
    $offset=100*$cid;
    $pdo->exec("INSERT INTO conversations VALUES($cid,'anytour','telegram','manager',7,0,NULL,1,$cid,$cid,'open','new');
        INSERT INTO messages SELECT id+$offset,$cid,direction,sender_type,text,channel,
            CASE WHEN id=101 THEN json_set(metadata_json,'$.ghost_handoff_ack_for',100+$offset) ELSE metadata_json END,
            sender_id FROM messages WHERE conversation_id=10");
    $batchRows[]=array_replace($after[0],['id'=>$cid,'customer_id'=>$cid,'customer_channel_id'=>$cid,'latest_message_id'=>101+$offset]);
    $batchSignals[$cid]=$signals[10];
    $batchSignals[$cid]['input_id']=$batchSignals[$cid]['evidence']['id']=100+$offset;
}
$batchResult=$forecast($batchRows,$batchSignals,$later);
valueCheck(count(array_filter($batchResult,static fn($v)=>$v===$untracked))===200
    && $nativeCalls===3 && $pdo->calls===$nativeCalls,'native questionnaire and offer scans are batched, never one query per chat');
$pdo->exec('ROLLBACK TO native_form; RELEASE native_form');
$pdo->exec('ROLLBACK TO pending_form; RELEASE pending_form');

// Reproduce the gap outside the review window. Same current question, different
// response times. No review, no new permission and no reuse of the frozen price.
$pdo->exec('SAVEPOINT recent_dialogue');
$pdo->exec("ALTER TABLE messages ADD COLUMN sender_id TEXT;
    ALTER TABLE messages ADD COLUMN external_message_id TEXT;
    CREATE TABLE conversation_events(conversation_id INTEGER,event_type TEXT)");
$answerAt=$at+600;
$send=$pdo->prepare("INSERT INTO messages VALUES(101,10,'outbound','manager','Отвечаю','telegram',?,'7','sent101')");
$send->execute([json_encode(ConversationRecordClock::stamp([], $answerAt))]);
$recentInputs=[10=>['evidence'=>['id'=>100,'at'=>$at,'interest'=>'request','trip'=>['min_nights'=>7,'max_nights'=>7]]]];
$answered=static fn(int $t)=>$forecast($after,$recentInputs,$t)[10];
$compareSilence=static function(int $nights,int $days) use($pdo,$after,$recentInputs,$answerAt):float {
    $depart=(new DateTimeImmutable('@'.$answerAt))->setTimezone(new DateTimeZone('Europe/Moscow'))->setTime(0,0)->modify('+26 days');
    $package=['id'=>101,'at'=>$answerAt,'rub'=>200000,'options'=>[
        ['amount'=>200000,'departure'=>$depart->getTimestamp(),'nights'=>$nights]]];
    $projection=Manager3IdeaValue::forecasts($pdo,$after,$recentInputs,$answerAt+$days*86400,$done,[10=>$package])[10];
    $p=$projection['probability'];
    return $p/(1-$p);
};
valueCheck($compareSilence(7,4)/$compareSilence(7,0)>$compareSilence(5,4)/$compareSilence(5,0)+0.05,
    'silence after an exact selection retains more of its initial odds than after a conflicting delivery');
$recent=$answered($at+9*86400);
valueCheck($recent['source']==='baseline' && !empty($recent['contextual']) && $recent['base_rub']===10000
    && $recent['value_rub']>0 && $recent['value_rub']<250 && $read($after,[],$at+9*86400)===[],
    'a nine-day answered request has its own projection without reusing the old saved amount');
valueCheck(!empty($answered($at+14*86400)['contextual']) && $answered($answerAt+14*86400+1)===$neutral,
    'the fourteen-day activity boundary includes the last full second');
$pdo->prepare("UPDATE messages SET metadata_json=? WHERE id=101")->execute([json_encode(ConversationRecordClock::stamp([], $at+2*86400))]);
valueCheck($answered($at+9*86400)['value_rub']!==$recent['value_rub'],
    'changing the actual response interval changes the projection even at equal input age');
$pdo->prepare("UPDATE messages SET metadata_json=? WHERE id=101")->execute([json_encode(ConversationRecordClock::stamp([], $at-1))]);
valueCheck($answered($at+9*86400)===$neutral,'a reversed answer does not create an individual signal');
$pdo->prepare("UPDATE messages SET metadata_json=? WHERE id=101")->execute([json_encode(ConversationRecordClock::stamp([], $answerAt))]);
$pdo->exec("UPDATE messages SET sender_id='8' WHERE id=101");
valueCheck($answered($at+9*86400)===$neutral,'a different manager cannot supply a reply interval');
$pdo->exec("UPDATE messages SET sender_id='7' WHERE id=101");
$pdo->exec("SAVEPOINT handoff_tail");
$pdo->exec("UPDATE messages SET sender_type='ai' WHERE id=101");
$handoff=$answered($at+9*86400);
valueCheck(!empty($handoff['behavioural']) && $handoff['base_rub']===10000 && !isset($handoff['priced'])
    && $handoff['value_rub']>0 && $handoff['value_rub']<250,
    'a generic AI tail counts only participation without borrowing the earlier frozen amount');
$earlierBudget=$recentInputs;
$earlierBudget[10]['evidence']['trip']['budget']=900000;
valueCheck($forecast($after,$earlierBudget,$at+3600)[10]['base_rub']===10000,
    'an unrelated AI message cannot revive the price of an earlier request');
$interaction=new ReflectionMethod(Manager3IdeaValue::class,'interaction');
$justDate=$interaction->invoke(null,['input_at'=>$at,'activity'=>['at'=>$at,'role'=>'customer','button'=>false],
    'fresh'=>true,'context'=>['age'=>240,'interest'=>null,'trip'=>['from'=>$departure,'until'=>$departure]]],$now,[],1);
valueCheck($justDate['value_rub']<500 && !empty($justDate['behavioural']) && !isset($justDate['days']),
    'a bare date cannot acquire booking urgency or the request prior');
$pdo->exec("UPDATE messages SET sender_type='system' WHERE id=101");
$notice=$answered($at+9*86400);
valueCheck(!empty($notice['behavioural']) && $notice['value_rub']<$handoff['value_rub']
    && $answered($answerAt+14*86400+1)===$neutral,
    'a system notice cannot imply intent or extend the activity window');
$pdo->exec("SAVEPOINT pending_notice;
    ALTER TABLE conversation_events ADD COLUMN id INTEGER;
    ALTER TABLE conversation_events ADD COLUMN payload_json TEXT;
    UPDATE messages SET sender_id=NULL,text='Обращение принято' WHERE id=101");
$noticeEvidence=Manager3IdeaInterest::evidence($pdo->query("SELECT id input_id,text input_text,metadata_json input_meta
    FROM messages WHERE id=100")->fetch(PDO::FETCH_ASSOC));
$noticeQueue=[10=>['needed'=>true,'restricted'=>false,'since'=>$at,'evidence'=>$noticeEvidence]];
$noticeSignal=Manager3IdeaSignals::actionable($pdo,null,$after,'admin',$noticeQueue);
$interruptedSignal=Manager3IdeaSignals::interrupted($pdo,$after);
valueCheck($noticeSignal===[10=>$interruptedSignal[10]+['evidence'=>$noticeEvidence]]
    && $noticeSignal[10]['input_at']===$at && !isset($noticeSignal[10]['input_id']) && !isset($noticeSignal[10]['idea_preview'])
    && $read($after,$noticeSignal)===[], 'an interrupted question has no current input for a saved price or a draft');
$pendingNotice=static fn(array $change=[])=>$forecast($after,[10=>$change+$noticeSignal[10]],$at+9*86400)[10];
valueCheck($pendingNotice()===$notice && $notice['base_rub']===10000 && !isset($notice['priced']) && !isset($notice['days']),
    'pending and resolved questions before a system notice retain the same verified participation only');
$noticeCard=$ranked($noticeSignal[10],$pendingNotice());
valueCheck($noticeCard['turn']===null && !$noticeCard['idea']['ghost'] && $noticeCard['idea']['action']==='review'
    && !$forecast($after,[10=>['next_action'=>'no_contact']+$noticeSignal[10]],$answerAt),
    'a system notification grants no draft, reply shortcut or contact permission');
foreach ([['input_at'=>$at-1],['input_id'=>110],['idea_preview'=>'x'],['sol'=>[]],['evidence'=>['id'=>90,'at'=>$at]],
    ['evidence'=>['id'=>100,'at'=>$at-1]]] as $change) {
    valueCheck($pendingNotice($change)===$neutral,'a pending notice must match the exact unanswered question');
}
valueCheck($forecast($after,$noticeSignal,$at+14*86400+1)[10]===$neutral && $forecast($after,[10=>[]],$answerAt)[10]===$neutral,
    'a system notice cannot extend a pending turn or promote a bare handoff');
foreach (["UPDATE messages SET text='replaced' WHERE id=100","UPDATE messages SET direction='inbound' WHERE id=101",
    "UPDATE messages SET channel='max' WHERE id=101",
    "UPDATE messages SET metadata_json=json_set(metadata_json,'$.is_spam',1) WHERE id=101",
    "UPDATE messages SET metadata_json=json_set(metadata_json,'$.is_forwarded',1) WHERE id=101",
    "UPDATE modeled_conversion_profile_sources SET source_status='removed' WHERE source_id=100",
    "UPDATE modeled_conversion_profile_versions SET profile_json=json_set(profile_json,'$.access_status','denied') WHERE id=10",
    "UPDATE modeled_conversion_profile_versions SET profile_json=json_set(profile_json,'$.profile.observation_input.evidence',json('[]')) WHERE id=10"
] as $change) {
    $pdo->exec('SAVEPOINT altered_notice; '.$change);
    valueCheck($pendingNotice()===$neutral,'no participation after an invalid notice or withdrawn observation');
    $pdo->exec('ROLLBACK TO altered_notice; RELEASE altered_notice');
}
foreach (['is_spam','forwarded','is_hidden'] as $flag) {
    $pdo->exec('SAVEPOINT invalid_source');
    $badInput=json_encode(ConversationRecordClock::stamp([$flag=>true],$at));
    $badHash=hash('sha256',json_encode(['inbound','customer',$question,$badInput],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
    $pdo->prepare("UPDATE messages SET metadata_json=? WHERE id=100")->execute([$badInput]);
    $pdo->exec("UPDATE modeled_conversion_stream_versions SET snapshot_json=json_set(snapshot_json,
        '$.payload_sha256','$badHash') WHERE id=30");
    valueCheck($pendingNotice()===$neutral,'a journalled but ineligible message cannot establish participation');
    $pdo->exec('ROLLBACK TO invalid_source; RELEASE invalid_source');
}
$pdo->exec('ROLLBACK TO pending_notice; RELEASE pending_notice');
$pdo->prepare("UPDATE messages SET metadata_json=? WHERE id=101")->execute([json_encode(ConversationRecordClock::stamp([], $at+8*86400))]);
valueCheck($answered($at+9*86400)===$notice,'a later service notification cannot reset the last customer action');
$pdo->exec("UPDATE modeled_conversion_profile_sources SET source_status='removed' WHERE source_id=100");
valueCheck($answered($at+9*86400)===$neutral,'a notice cannot resurrect a removed customer action');
$pdo->exec("ROLLBACK TO handoff_tail; RELEASE handoff_tail");
$pdo->exec("SAVEPOINT action");
$actionMeta=json_encode(ConversationRecordClock::stamp(['type'=>'callback'],$at));
$pdo->prepare("UPDATE messages SET metadata_json=? WHERE id=100")->execute([$actionMeta]);
$pdo->exec("UPDATE modeled_conversion_profile_versions SET profile_json=json_set(profile_json,
    '$.profile.observation_input.evidence',json('[]')) WHERE id=10");
$actionHash=hash('sha256',json_encode(['inbound','customer',$question,$actionMeta],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
$pdo->exec("UPDATE modeled_conversion_stream_versions SET snapshot_json=json_set(snapshot_json,
    '$.payload_sha256','$actionHash') WHERE id=30");
$button=static fn()=>$forecast($after,[],$at+9*86400)[10];
valueCheck($button()===$neutral,'a callback needs a complete receipt journal');
$pdo->exec('SAVEPOINT customer_action; DELETE FROM messages WHERE id=101');
$actionOnly=$forecast($one,[],$at+9*86400)[10];
valueCheck(!empty($actionOnly['behavioural']) && $actionOnly['value_rub']>0 && $actionOnly['value_rub']<250
    && !isset($actionOnly['priced']) && $actionOnly['base_rub']===10000,
    'a customer button without a manager response uses only the verified action');
$pdo->exec("UPDATE messages SET text='changed' WHERE id=100");
valueCheck($forecast($one,[],$at+9*86400)[10]===$neutral,'an altered button cannot count as customer activity');
$pdo->exec('ROLLBACK TO customer_action; RELEASE customer_action');
$replyHash=hash('sha256',json_encode(['outbound','manager','Отвечаю',json_encode(ConversationRecordClock::stamp([],$answerAt))],
    JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
$receipt=array_replace($deliveredSnapshot,['payload_sha256'=>$replyHash,'source_created_at_unix'=>$answerAt]);
$pdo->exec("INSERT INTO modeled_conversion_profile_sources VALUES('anytour','message',101,'telegram','10','10',88,'present')");
$pdo->prepare("INSERT INTO modeled_conversion_stream_versions VALUES(88,'anytour','message',101,1,?,?)")
    ->execute([$answerAt+1,json_encode($receipt)]);
$observed=$button();
valueCheck(!empty($observed['behavioural']) && $observed['base_rub']===10000 && !isset($observed['priced']),
    'a verified callback exchange contributes behaviour only, never the older price');
$pdo->exec('SAVEPOINT uncertain_author');
$botMeta=json_encode(ConversationRecordClock::stamp(['type'=>'callback','is_bot'=>true],$at));
$pdo->prepare("UPDATE messages SET metadata_json=? WHERE id=100")->execute([$botMeta]);
$botHash=hash('sha256',json_encode(['inbound','customer',$question,$botMeta],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
$pdo->exec("UPDATE modeled_conversion_stream_versions SET snapshot_json=json_set(snapshot_json,
    '$.payload_sha256','$botHash') WHERE id=30");
$quiet=$button();
valueCheck(!empty($quiet['history_only']) && $quiet['value_rub']>0 && $quiet['value_rub']<$observed['value_rub']
    && $quiet['base_rub']===10000 && !isset($quiet['priced']) && !isset($quiet['days']),
    'a bot-labelled control earns no intent, a proven send with no subsequent response discounts the baseline');
$pdo->exec("UPDATE messages SET external_message_id='' WHERE id=101");
valueCheck($button()===$neutral,'a missing receipt cannot establish silence after delivery');
$pdo->exec('DELETE FROM messages WHERE id=101');
$controlOnly=static fn()=>$forecast($one,[],$at+9*86400)[10];
valueCheck($controlOnly()===$neutral,'a bot-labelled control on its own is never customer evidence');
$earlier=json_encode(ConversationRecordClock::stamp([],$at-120));
$pdo->prepare("INSERT INTO messages VALUES(90,10,'inbound','customer','Тур','telegram',?,'10','customer90')")->execute([$earlier]);
$priorHash=hash('sha256',json_encode(['inbound','customer','Тур',$earlier],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
$priorSnapshot=array_replace($deliveredSnapshot,['source_id'=>'90','source_created_at_unix'=>$at-120,'payload_sha256'=>$priorHash]);
$pdo->exec("INSERT INTO modeled_conversion_profile_sources VALUES('anytour','message',90,'telegram','10','10',28,'present')");
$pdo->prepare("INSERT INTO modeled_conversion_stream_versions VALUES(28,'anytour','message',90,1,?,?)")
    ->execute([$at-119,json_encode($priorSnapshot)]);
valueCheck($controlOnly()===$neutral,'an earlier message outside the admitted evidence cannot be counted');
$pdo->exec("UPDATE modeled_conversion_profile_versions SET profile_json=json_set(profile_json,
    '$.profile.observation_input.evidence',json_array(json_object('kind','customer_message','id','message:journal:28'))) WHERE id=10");
$knownParticipation=$controlOnly();
valueCheck(!empty($knownParticipation['history_only']) && $knownParticipation['value_rub']>0
    && $knownParticipation['value_rub']<500 && !isset($knownParticipation['priced']),
    'only independently verified recent participation counts across a navigation barrier');
$pdo->exec("SAVEPOINT interrupted_turn");
$notice=$at+600;
$pdo->prepare("INSERT INTO messages VALUES(102,10,'outbound','system','Обращение принято','telegram',?,NULL,'notice')")
    ->execute([json_encode(ConversationRecordClock::stamp([],$notice))]);
$pdo->exec("INSERT INTO modeled_conversion_profile_sources VALUES('anytour','message',102,'telegram','10','10',89,'present')");
$withNotice=[array_replace($rows[10],['latest_message_id'=>102])];
$interrupted=static fn(int $id,int $t)=>$forecast($withNotice,[10=>['input_at'=>$t,
    'evidence'=>['id'=>$id,'at'=>$t,'interest'=>'booking','trip'=>['budget'=>800000]]]],$at+9*86400)[10];
valueCheck($interrupted(90,$at-120)===$knownParticipation,
    'a system notice after navigation retains only independent participation without restarting its clock');
valueCheck($interrupted(91,$at-120)===$neutral && $interrupted(90,$at-121)===$neutral
    && $forecast($withNotice,[10=>[]],$at+9*86400)[10]===$neutral,
    'an interrupted turn needs the exact earlier question and a bare handoff carries no prior signal');
$pdo->exec("ROLLBACK TO interrupted_turn; RELEASE interrupted_turn");
$pdo->exec("UPDATE messages SET text='changed' WHERE id=90");
valueCheck($controlOnly()===$neutral,'an invalidated prior message cannot influence participation');
$pdo->exec('ROLLBACK TO uncertain_author; RELEASE uncertain_author');
$pdo->exec("UPDATE modeled_conversion_profile_sources SET source_status='removed' WHERE source_id=101");
valueCheck($button()===$neutral,'a withdrawn reply invalidates the interval');
$pdo->exec('ROLLBACK TO action; RELEASE action');
$pdo->exec("UPDATE modeled_conversion_profile_versions SET profile_json=json_set(profile_json,'$.access_status','denied') WHERE id=10");
valueCheck($answered($at+9*86400)===$neutral,'answered dialogues cannot bypass a denied profile');
$pdo->exec('ROLLBACK TO recent_dialogue; RELEASE recent_dialogue');

$pdo->exec('SAVEPOINT sold');
$model->knownOperationalOutcome('journal:40',$at+10,$at+11,1);
$packet['semantic_prediction'] = $model->finish(['early_forecast'=>['status'=>'early_assessment']]);
$packet['deal_value_prediction'] = ModeledConversionDealValue::freeze($packet,$case);
$pdo->prepare('UPDATE modeled_conversion_profile_versions SET profile_json=? WHERE id=12')->execute([json_encode($packet)]);
valueCheck($forecast([$rows[12]],$inputs)===[], 'an observed sale cannot become a baseline opportunity');
$settled = [999=>true];
$batch = Manager3IdeaValue::forecasts($pdo,[$rows[12],$rows[13],$rows[14],$rows[15]],
    [13=>['restricted'=>true],14=>['support'=>true],15=>$bad[15]],$now,$settled);
valueCheck($settled===[12=>true] && $batch===[15=>$neutral],
    'settled counts only confirmed outcomes, never missing, stale or restricted opportunities');
Manager3IdeaValue::forecasts($pdo,[],[],$now,$settled);
valueCheck($settled===[], 'an empty next page cannot carry previous outcomes forward');
$pdo->exec('ROLLBACK TO sold; RELEASE sold');

$pdo->exec('SAVEPOINT next_turn');
$pdo->prepare("INSERT INTO messages VALUES(101,10,'inbound','customer','Другой запрос','telegram',?)")
    ->execute([json_encode(ConversationRecordClock::stamp([], $now+1))]);
$fresh = [array_replace($one[0],['latest_message_id'=>101])];
$signals = [10=>array_replace($inputs[10],['input_id'=>101,'input_at'=>$now+1])];
valueCheck($read($fresh,[],$now+2)===[], 'previous trip does not price a new unprocessed message');
valueCheck($read($fresh,$signals,$now+2)===[10=>8300], 'new independent Sol assessment survives normal processing lag');
valueCheck($forecast($fresh,[],$now+2)===[10=>$neutral] && $forecast($fresh,$signals,$now+2)===[10=>$expected(0.83,'sol')],
    'coverage during lag never borrows the previous price');
$pdo->exec("UPDATE modeled_conversion_profile_versions SET profile_json=json_set(profile_json,'$.access_status','denied') WHERE id=10");
valueCheck($read($fresh,$signals,$now+2)===[], 'denied profile forbids even a fallback during lag');
$signals[10]['ready_to_book'] = true;
valueCheck($forecast($fresh,$signals,$now+2)===[10=>$neutral], 'denial leaves no individual uplift');
$pdo->exec('ROLLBACK TO next_turn; RELEASE next_turn');

$pdo->exec("INSERT INTO modeled_conversion_profile_sources VALUES('anytour','message',130,'max','13','13',31,'scope_excluded')");
valueCheck($read([$rows[13]],$inputs)===[], 'an excluded input cannot use the missing-profile fallback');
valueCheck($forecast([$rows[13]],$inputs)===[13=>$neutral], 'an excluded input cannot contribute individual evidence');
valueCheck($forecast([$rows[13]],$hasRequest)===[13=>$neutral], 'denied input cannot contribute contextual evidence');
$pdo->exec("UPDATE modeled_conversion_profile_sources SET source_id=129 WHERE source_id=130;
            UPDATE conversations SET lead_stage_key='booking' WHERE id=13");
valueCheck($forecast([$rows[13]],$inputs)===[13=>$neutral], 'denial in the same scope also blocks stage uplift and Sol');

foreach ([
    "UPDATE messages SET text='edited' WHERE id=100",
    "INSERT INTO messages SELECT 101,10,direction,sender_type,'next question',channel,metadata_json FROM messages WHERE id=100",
    "UPDATE conversations SET customer_id=11 WHERE id=10",
    "UPDATE conversations SET project_key='other' WHERE id=10",
    "UPDATE conversations SET lead_outcome='won' WHERE id=10",
    "UPDATE modeled_conversion_profile_sources SET source_status='scope_excluded' WHERE source_id=100",
    "UPDATE modeled_conversion_profile_sources SET journal_id=31 WHERE source_id=100",
    "UPDATE modeled_conversion_profile_sources SET customer_key='11' WHERE source_id=100",
    "UPDATE modeled_conversion_stream_versions SET snapshot_json=json_set(snapshot_json,'$.customer_key','11') WHERE id=30",
    "UPDATE modeled_conversion_stream_versions SET snapshot_json=json_set(snapshot_json,'$.source_id',110) WHERE id=30",
    "UPDATE modeled_conversion_profile_versions SET journal_cursor=29 WHERE id=10",
    "INSERT INTO modeled_conversion_stream_versions SELECT 200,project_key,source_kind,source_id,2,observed_at_unix,snapshot_json
        FROM modeled_conversion_stream_versions WHERE id=30",
    "INSERT INTO modeled_conversion_profile_versions SELECT 200,project_key,platform,customer_key,conversation_id,101,observed_at_unix,'{}'
        FROM modeled_conversion_profile_versions WHERE id=10",
    "UPDATE modeled_conversion_profile_versions SET profile_json='malformed' WHERE id=10",
    "UPDATE modeled_conversion_profile_versions SET profile_json=(SELECT profile_json FROM modeled_conversion_profile_versions WHERE id=11) WHERE id=10",
    "UPDATE modeled_conversion_profile_versions SET profile_json=json_set(profile_json,'$.access_status','denied') WHERE id=10",
    "UPDATE modeled_conversion_profile_versions SET profile_json=json_set(profile_json,'$.semantic_prediction.estimated_probability',0.9) WHERE id=10",
    "UPDATE modeled_conversion_profile_versions SET profile_json=json_set(profile_json,'$.deal_value_prediction.value_rub',99999) WHERE id=10",
    "UPDATE modeled_conversion_profile_versions SET profile_json=json_remove(profile_json,'$.profile.observation_input.evidence') WHERE id=10",
] as $change) {
    $pdo->exec('SAVEPOINT changed');
    $pdo->exec($change);
    valueCheck($read($one,$inputs)===[], 'no stale, foreign or inaccessible forecast: '.$change);
    $result = $forecast($one,$inputs);
    valueCheck(!$result || $result===[10=>$neutral], 'no personalized fallback for invalid evidence: '.$change);
    $pdo->exec('ROLLBACK TO changed; RELEASE changed');
}

// The native feed can include an outgoing handoff, an unanswered website
// question or a lead with no inbound message yet. All remain commercial.
$pdo->exec("UPDATE conversations SET channel='website' WHERE id=14;
    UPDATE messages SET channel='website' WHERE conversation_id=14;
    UPDATE conversations SET lead_stage_key='selecting' WHERE id=15;
    UPDATE conversations SET lead_stage_key='offer_sent' WHERE id=16;
    UPDATE conversations SET lead_stage_key='booking' WHERE id=17;
    UPDATE conversations SET status='waiting_manager',manager_id=NULL WHERE id=18;
    INSERT INTO messages VALUES(181,18,'outbound','ai','Передаю специалисту','telegram','{}');
    DELETE FROM messages WHERE conversation_id=19;
    UPDATE conversations SET lead_stage_key='won' WHERE id=20;
    UPDATE conversations SET lead_stage_key='lost' WHERE id=21;
    UPDATE conversations SET lead_stage_key='support' WHERE id=22;
    UPDATE conversations SET lead_outcome='won' WHERE id=23;
    UPDATE conversations SET closed_at='2026-01-01' WHERE id=24;
    UPDATE conversations SET is_test=1 WHERE id=25;
    UPDATE conversations SET project_key='other' WHERE id=26");
$scope = $pdo->query("SELECT c.*,(SELECT MAX(m.id) FROM messages m WHERE m.conversation_id=c.id) latest_message_id
    FROM conversations c WHERE c.id BETWEEN 14 AND 32 ORDER BY c.id")->fetchAll(PDO::FETCH_ASSOC);
$pending = [14=>$inputs[14],27=>['support'=>true],28=>['restricted'=>true],
    29=>['sol'=>['reason_code'=>'support']]+$inputs[29],30=>['ready_to_book'=>true]+$inputs[30],
    31=>['ready_to_book'=>true,'input_at'=>$at,'input_id'=>310],32=>['since'=>$now-300]];
$covered = $forecast($scope,$pending);
ksort($covered);
valueCheck(array_keys($covered)===[14,15,16,17,18,19,30,31,32], 'only open eligible commercial conversations');
valueCheck($covered[14]===$neutral && $covered[18]===$neutral && $covered[19]===$neutral && $covered[32]===$neutral,
    'web, handoff, missing input and a wait without an assessment retain the ordinary baseline');
valueCheck($covered[15]===$expected($priors['concrete_request']) && $covered[16]===$covered[15]
    && $covered[17]===$expected($priors['general_purchase_intent']) && $covered[31]===$covered[17]
    && $covered[30]===$expected(0.83,'sol'), 'stage priors are conservative and never override an admitted assessment');
valueCheck($forecast([$scope[4]],[18=>$inputs[18]])===[18=>$expected(0.83,'sol')],
    'a proven handoff keeps the assessment on the actual latest inbound input');
foreach (['modeled_conversion_profile_versions','modeled_conversion_profile_sources'] as $table) {
    $pdo->exec("SAVEPOINT partial; DROP TABLE $table");
    valueCheck($forecast($one,$inputs)===[10=>$neutral] && $read($one,$inputs)===[],
        'partial deployment cannot bypass the other source of access restrictions');
    $pdo->exec('ROLLBACK TO partial; RELEASE partial');
}
// Empty semantic evidence and no admitted observation turns. The source index
// must still bind every original question, answer and server receipt separately.
$pdo->exec('SAVEPOINT source_form');
$tail=$journalAnswers([88=>'/start',89=>"Здравствуйте! 👋\r\nКогда планируете отдых? Можно указать примерные даты.",
    90=>gmdate('d.m.Y',$at+5*86400+10800),91=>'Из какого города планируете вылет?',92=>'Сочи',
    93=>"🌍 <b>Куда хотите поехать?</b>\n\nШаг 2 из 7 · Выберите популярное направление или введите своё.",94=>'Египет',
    95=>'Сколько будет взрослых туристов?',96=>'2',97=>'Будут дети? Если да — сколько?',98=>'Нет',
    99=>'<b>На сколько ночей планируете поездку?</b>',100=>'7']);
$pdo->exec("ALTER TABLE messages ADD COLUMN sender_id TEXT;
    ALTER TABLE messages ADD COLUMN created_at TEXT;
    CREATE TABLE conversation_events(id INTEGER PRIMARY KEY,conversation_id INTEGER,event_type TEXT,
        actor_type TEXT,payload_json TEXT,created_at TEXT);
    INSERT INTO modeled_conversion_profile_sources VALUES('anytour','message',101,'telegram','10','10',88,'present')");
$pdo->prepare("INSERT INTO messages VALUES(101,10,'outbound','ai','👩‍💼 <b>Запрос передан менеджеру</b>','telegram',?,NULL,NULL)")
    ->execute([json_encode($ack)]);
$pdo->prepare("INSERT INTO conversation_events VALUES(1,10,'waiting_manager','customer',?,NULL)")
    ->execute([json_encode(ConversationRecordClock::stamp(['source'=>'manager_dispatch','trip_after_message_id'=>100],$at+1))]);
$profileAt=$at+4*3600;
$laterFreeze=gmdate('Y-m-d\TH:i:s\Z',$profileAt);
$subject=['project_key'=>'anytour','platform'=>'telegram','customer_key'=>'10','conversation_id'=>'10'];
$sparse=['subject'=>$subject,'access_status'=>'allowed','profile'=>['prediction_at'=>$laterFreeze,
    'observation_input'=>['evidence'=>[],'subject'=>$subject,'prediction_at'=>$laterFreeze]]];
$sparse['semantic_prediction']=(new ModeledConversionSemanticPrediction($subject,$laterFreeze,$laterFreeze,
    $laterFreeze,'100','100',null,true))->finish([]);
$sparse['deal_value_prediction']=ModeledConversionDealValue::freeze($sparse,['rows'=>[]]);
foreach ($pdo->query("SELECT id,direction,sender_type,text,metadata_json FROM messages WHERE conversation_id=10 ORDER BY id")
    ->fetchAll(PDO::FETCH_ASSOC) as $msg) {
    $mid=$msg['id'];
    unset($msg['id']);
    $jid=$mid===101 ? 88 : $mid-70;
    $stamp=ConversationRecordClock::read($msg['metadata_json']);
    $digest=hash('sha256',json_encode(array_values($msg),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
    ksort($msg);
    $doc=$subject+['source_kind'=>'message','source_id'=>(string)$mid,'source_status'=>'present','payload_status'=>'copied',
        'source_timestamp_basis'=>'canonical_recording_unix_v1','source_created_at_unix'=>$stamp,'payload_sha256'=>$digest,'payload'=>$msg];
    ksort($doc);
    $sparse['source_references'][]=['source_kind'=>'message','source_id'=>(string)$mid,'source_version_no'=>1,
        'journal_id'=>(string)$jid,'progress_journal_id'=>(string)$jid,'source_status'=>'present',
        'observed_at'=>gmdate('Y-m-d\TH:i:s\Z',$stamp+1),'snapshot_sha256'=>hash('sha256',json_encode($doc,JSON_UNESCAPED_SLASHES))];
    $pdo->prepare("REPLACE INTO modeled_conversion_stream_versions VALUES(?,'anytour','message',?,1,?,?)")
        ->execute([$jid,$mid,$stamp+1,json_encode($doc)]);
}
$pdo->prepare("UPDATE modeled_conversion_profile_versions SET profile_json=?,observed_at_unix=? WHERE id=10")
    ->execute([json_encode($sparse),$profileAt]);
$needed=ManagerReplyQueueService::neededSql('c',false);
$queued=static fn()=>(bool)$pdo->query("SELECT $needed FROM conversations c WHERE c.id=10")->fetchColumn();
$pdo->exec("UPDATE conversations SET status='waiting_manager',manager_id=NULL WHERE id=10");
$waiting=[array_replace($after[0],['status'=>'waiting_manager','manager_id'=>null])];
$waitingSignal=Manager3IdeaSignals::read($pdo,7,$waiting,'admin');
$waitingSignal[10]['evidence']=$tail;
$waitingValue=$forecast($waiting,$waitingSignal,$later)[10];
valueCheck($queued() && !empty($waitingValue['confirmed_request']) && $waitingValue['source']==='baseline'
    && $waitingValue['days']===3 && !isset($waitingValue['priced']) && $waitingValue['base_rub']===10000,
    'only a fully journalled unpriced questionnaire can qualify when the semantic observation is empty');
$pdo->exec("UPDATE conversations SET status='manager',manager_id=7 WHERE id=10;
    INSERT INTO conversation_events VALUES(2,10,'manager_assigned','manager','{}',NULL)");
$live=Manager3IdeaSignals::read($pdo,8,$after,'admin');
$live[10]['evidence']=$tail;
$assigned=$forecast($after,$live,$later)[10];
valueCheck($queued() && $assigned===$waitingValue && $ranked($live[10],$assigned)['sort'][0]===3,
    'assignment and a later profile refresh do not answer or erase the current request');
foreach (["UPDATE messages SET text='другой вопрос' WHERE id=99",
    "UPDATE modeled_conversion_profile_sources SET source_status='scope_excluded' WHERE source_id=94",
    "UPDATE modeled_conversion_profile_sources SET source_status='removed' WHERE source_id=101",
    "UPDATE modeled_conversion_stream_versions SET version_no=2 WHERE source_id=94",
    "UPDATE modeled_conversion_stream_versions SET observed_at_unix=observed_at_unix+60 WHERE source_id=94",
    "UPDATE modeled_conversion_stream_versions SET snapshot_json=json_set(snapshot_json,'$.payload.text','Исправлено') WHERE source_id=94",
    "UPDATE modeled_conversion_profile_versions SET profile_json=json_set(profile_json,'$.access_status','denied')",
    "UPDATE modeled_conversion_profile_versions SET profile_json=json_remove(profile_json,'$.profile.observation_input.evidence')",
    "UPDATE modeled_conversion_profile_versions SET profile_json=json_remove(profile_json,'$.source_references[7]')",
    "UPDATE modeled_conversion_profile_versions SET profile_json=json_set(profile_json,'$.source_references[2].source_id','99')",
    "UPDATE modeled_conversion_profile_versions SET profile_json=json_set(profile_json,'$.source_references[13].snapshot_sha256','bad')",
    "UPDATE modeled_conversion_profile_versions SET profile_json=json_set(profile_json,'$.profile.observation_input.evidence',
        json_array(json_object('kind','customer_message','id','message:journal:24')))"] as $change) {
    $pdo->exec("SAVEPOINT detached_source; $change");
    valueCheck($forecast($after,$live,$later)===[10=>$neutral],'unverified or partial sources cannot grant form evidence');
    $pdo->exec('ROLLBACK TO detached_source; RELEASE detached_source');
}
$pdo->exec('SAVEPOINT dispatch_without_token');
$proof=$ack;
unset($proof['ghost_handoff_ack_for']);
$receipt=ManagerRequestService::outsideHoursMessageText();
$pdo->prepare("UPDATE messages SET text=?,metadata_json=? WHERE id=101")->execute([$receipt,json_encode($proof)]);
$doc['payload']['text']=$receipt;
$doc['payload']['metadata_json']=json_encode($proof);
$doc['payload_sha256']=hash('sha256',json_encode(['outbound','ai',$receipt,json_encode($proof)],
    JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
$sparse['source_references'][13]['snapshot_sha256']=hash('sha256',json_encode($doc,JSON_UNESCAPED_SLASHES));
$pdo->prepare("UPDATE modeled_conversion_profile_versions SET profile_json=? WHERE id=10")->execute([json_encode($sparse)]);
$pdo->prepare("UPDATE modeled_conversion_stream_versions SET snapshot_json=? WHERE id=88")->execute([json_encode($doc)]);
$dispatch=static function()use($pdo,$after,$work,$tail):array {
    $current=[10=>$work+['evidence'=>$tail]];
    return Manager3IdeaSignals::actionable($pdo,8,$after,'admin',$current);
};
$fromEvent=$dispatch();
$checked=$forecast($after,$fromEvent,$later)[10];
$candidate=$ranked($fromEvent[10],$checked);
valueCheck(($fromEvent[10]['form_dispatch'] ?? null)===['id'=>100,'at'=>$at+2] && $checked===$assigned
    && $candidate['turn']===null && empty($candidate['idea']['ghost']) && $candidate['idea']['action']==='prepare_selection',
    'a current queue dispatch binds the complete form without granting draft, Sol or deferral access');
$completed=ManagerRequestService::outsideHoursMessageText(true);
foreach ([[$completed,true],[strip_tags($completed),false],[$completed.'!',false]] as [$body,$matches]) {
    $pdo->prepare("UPDATE messages SET text=? WHERE id=101")->execute([$body]);
    valueCheck(isset($dispatch()[10]['form_dispatch'])===$matches,'only an exact completed intake acknowledgement supports the dispatch');
}
$pdo->prepare("UPDATE messages SET text=? WHERE id=101")->execute([$receipt]);
foreach (["UPDATE messages SET metadata_json=json_set(metadata_json,'$.ghost_handoff_ack_for',98) WHERE id=101",
    "UPDATE messages SET metadata_json=json_set(metadata_json,'$.ghost_handoff_ack_for',NULL) WHERE id=101",
    "UPDATE messages SET text='Запрос передан менеджеру' WHERE id=101",
    "UPDATE messages SET sender_id='8' WHERE id=101",
    "UPDATE conversation_events SET actor_type='manager' WHERE id=1",
    "UPDATE conversation_events SET payload_json=json_set(payload_json,'$.trip_after_message_id',98) WHERE id=1",
    "INSERT INTO conversation_events VALUES(3,10,'ai_resumed','customer','{}',NULL)",
    "INSERT INTO conversation_events VALUES(3,10,'conversation_reopened','customer','{}',NULL)"] as $change) {
    $pdo->exec("SAVEPOINT invalid_dispatch; $change");
    valueCheck(!isset($dispatch()[10]['form_dispatch']),'no text-only, conflicting or stale dispatch');
    $pdo->exec('ROLLBACK TO invalid_dispatch; RELEASE invalid_dispatch');
}
$pdo->exec('ROLLBACK TO dispatch_without_token; RELEASE dispatch_without_token');
// An internal review of an actual reply needs both original source records.
// The city comparison also needs every answer in the same complete form.
$pdo->exec("SAVEPOINT sparse_reply;
    ALTER TABLE messages ADD COLUMN external_message_id TEXT;
    UPDATE messages SET sender_type='manager',sender_id='7',external_message_id='sent101' WHERE id=101");
$meta=json_encode(ConversationRecordClock::stamp([], $at+2));
$text='Проверенная подборка';
$pdo->prepare("UPDATE messages SET text=?,metadata_json=? WHERE id=101")->execute([$text,$meta]);
$doc['payload']=array_replace($doc['payload'],['sender_type'=>'manager','text'=>$text,'metadata_json'=>$meta]);
$doc['payload_sha256']=hash('sha256',json_encode(['outbound','manager',$text,$meta],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
$sparse['source_references'][13]['snapshot_sha256']=hash('sha256',json_encode($doc,JSON_UNESCAPED_SLASHES));
$pdo->prepare("UPDATE modeled_conversion_profile_versions SET profile_json=? WHERE id=10")->execute([json_encode($sparse)]);
$pdo->prepare("UPDATE modeled_conversion_stream_versions SET snapshot_json=? WHERE id=88")->execute([json_encode($doc)]);
$gap=static function(?string $city=null,string $check='origin')use($pdo,$after,$tail,$at):array {
    $package=['id'=>101,'at'=>$at+2,'sales_check'=>$check,'estimate_only'=>true];
    if ($city!==null) $package['form_city']=Manager3OfferGap::cityKey($city);
    return Manager3IdeaValue::forecasts($pdo,$after,[10=>['evidence'=>$tail]],$at+18000,$done,[10=>$package])[10];
};
valueCheck(($gap()['sales_check'] ?? null)==='origin' && !isset($gap()['priced']) && $gap()['base_rub']===10000
    && ($gap('Сочи')['sales_check'] ?? null)==='origin' && !isset($gap('Казань')['sales_check'])
    && !isset($gap('Сочи')['form_match']),'bind an unpriced sales check to the current source pair and exact form city');
valueCheck(($gap('Сочи')['fit'] ?? null)==='mismatch' && ($gap(null,'party')['fit'] ?? null)==='mismatch'
    && !isset($gap(null,'checkout')['fit']) && !isset($gap('Казань')['fit']),
    'count only proven city or group mismatches, never an unverified suggestion or checkout');
$dateGap=$gap(null,'date');
valueCheck(($dateGap['fit'] ?? null)==='mismatch' && ($dateGap['sales_check'] ?? null)==='date'
    && !isset($dateGap['priced']) && $dateGap['base_rub']===10000,
    'a proved departure discrepancy marks the selection without borrowing a price');

// A correctly delivered package needs the same journal guarantees as an
// internal mismatch check, even when the semantic extractor had no turns.
$pdo->exec('SAVEPOINT sparse_quote');
$quotedDate=gmdate('d.m.Y',$at+5*86400+10800);
$quoted=static function(string $city) use($pdo,$sparse,$doc,$meta,$quotedDate,$at):array {
    $body="✈️ из $city → Египет, Хургада\n📅 $quotedDate на 🌙 7 ночей\n🌴 Test Bay 4*\n🛌 standard, 2 взрослых\n🍽 AI\n🔥 175 000 RUB";
    $pdo->prepare("UPDATE messages SET text=? WHERE id=101")->execute([$body]);
    $doc['payload']['text']=$body;
    $doc['payload_sha256']=hash('sha256',json_encode(['outbound','manager',$body,$meta],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
    $sparse['source_references'][13]['snapshot_sha256']=hash('sha256',json_encode($doc,JSON_UNESCAPED_SLASHES));
    $pdo->prepare("UPDATE modeled_conversion_profile_versions SET profile_json=? WHERE id=10")->execute([json_encode($sparse)]);
    $pdo->prepare("UPDATE modeled_conversion_stream_versions SET snapshot_json=? WHERE id=88")->execute([json_encode($doc)]);
    $options=(new ReflectionMethod(Manager3IdeaOutreach::class,'options'))->invoke(null,$body,$at+2,$at+18000);
    foreach ($options as &$option) unset($option['origin']);
    return ['at'=>$at+2,'id'=>101,'rub'=>175000,'options'=>$options,'estimate_only'=>false];
};
$sparseQuote=static function(array $package,int $age=18000) use($pdo,$after,$tail,$at):array {
    return Manager3IdeaValue::forecasts($pdo,$after,[10=>['evidence'=>$tail]],$at+$age,$done,[10=>$package])[10];
};
$requestedOffer=$quoted('Сочи');
$matched=$sparseQuote($requestedOffer);
valueCheck(($matched['fit'] ?? null)==='match' && $matched['base_rub']===12250 && !empty($matched['priced'])
    && !empty($matched['contextual']) && $matched['days']===5 && $matched['source']==='baseline'
    && !isset($matched['sales_check']) && !isset($matched['city_key']),
    'a current verified full questionnaire and an exact delivery can refine a private sparse estimate');
$quiet=['needed'=>false,'restricted'=>false,'task_id'=>null,'evidence'=>$tail];
$potentialPackage=$requestedOffer+['potential'=>true];
$early=$potentialPackage['at']+6*3600;
$earlyForecast=$sparseQuote($potentialPackage,$early-$at);
$review=static function(int $time,array $changes=[],array $package=[],array $work=[],array $row=[],bool $settled=false)
    use ($earlyForecast,$potentialPackage,$quiet,$after):?array {
    return Manager3IdeaReminders::potential($row+$after[0],$work+$quiet,$changes+$earlyForecast,
        $package+$potentialPackage,$settled,$time);
};
$privateCheck=$review($early);
valueCheck($privateCheck===['idea'=>['action'=>'check_offer','reason'=>'review','ghost'=>false,
    'offer_at'=>gmdate('Y-m-d\TH:i:s\Z',$potentialPackage['at'])],'idea_next'=>'review','turn'=>null,'due'=>null,
    'task_id'=>null,'sort'=>[8,-$potentialPackage['at'],10]],'only a private review of the verified matched delivery, no price or reply');
valueCheck(!$review($early-1) && !$review($early,['days'=>8]) && !$review($early,['days'=>0])
    && !$review($early,['value_rub'=>Manager3IdeaValue::general()['value_rub']])
    && !$review($early,[],[],[],[],true),'a quiet review needs urgency, meaningful expected profit and no settlement');
foreach (['partial','unknown','mismatch'] as $fit) valueCheck(!$review($early,['fit'=>$fit]),'no potential on '.$fit);
foreach (['historical_fit','aged','behavioural','history_only','offer_date_changed','sales_check'] as $key) {
    valueCheck(!$review($early,[$key=>true]),'no potential from '.$key);
}
foreach ([['potential'=>false],['estimate_only'=>true],['id'=>99],['options'=>[]],['options'=>[['departure'=>$early]]]] as $change) {
    valueCheck(!$review($early,[],$change),'no review for a detached or forecast-only package');
}
foreach ([['restricted'=>true],['needed'=>true],['task_id'=>123],['new_handoff'=>true],
    ['evidence'=>['interest'=>'pause']+$tail],['evidence'=>['interest'=>'price']+$tail]] as $change) {
    valueCheck(!$review($early,[],[],$change),'no review can override a pause or another obligation');
}
valueCheck(!$review($early,[],[],[],['lead_outcome'=>'won']) && !$review($early,[],[],[],['lead_stage_key'=>'booking']),
    'no expansion to a sale or a booking');
$detached=$requestedOffer;
$detached['options'][0]['amount']=400000;
valueCheck($sparseQuote($detached)===$neutral && $sparseQuote($requestedOffer,6*86400)===$neutral,
    'a different amount or past departure cannot reuse a verified receipt');
foreach (["UPDATE messages SET external_message_id='' WHERE id=101",
    "UPDATE messages SET sender_id='8' WHERE id=101",
    "UPDATE modeled_conversion_profile_versions SET profile_json=json_set(profile_json,'$.access_status','denied')",
    "UPDATE modeled_conversion_profile_versions SET profile_json=json_remove(profile_json,'$.source_references[7]')",
    "UPDATE modeled_conversion_profile_versions SET profile_json=json_remove(profile_json,'$.source_references[13]')",
    "UPDATE modeled_conversion_stream_versions SET snapshot_json=json_set(snapshot_json,'$.payload.text','changed') WHERE source_id=101",
    "UPDATE modeled_conversion_stream_versions SET version_no=2 WHERE source_id=91",
    "UPDATE modeled_conversion_profile_sources SET source_status='removed' WHERE source_id=92",
    "UPDATE modeled_conversion_profile_sources SET source_status='removed' WHERE source_id=101"] as $change) {
    $pdo->exec("SAVEPOINT detached_quote; $change");
    valueCheck($sparseQuote($requestedOffer)===$neutral,'a disconnected question, reply or source cannot grant an estimate');
    $pdo->exec('ROLLBACK TO detached_quote; RELEASE detached_quote');
}
$awayPackage=$quoted('Москвы');
$away=$sparseQuote($awayPackage,90000);
valueCheck(($away['fit'] ?? null)==='mismatch' && !isset($away['priced']) && $away['base_rub']===10000
    && !isset($away['sales_check']), 'a wrong origin stays mismatched outside the reminder interval');
$observed=$sparse;
foreach (range(90,100,2) as $answerId) {
    $observed['profile']['observation_input']['evidence'][]=['kind'=>'customer_message','id'=>'message:journal:'.($answerId-70)];
}
$pdo->prepare("UPDATE modeled_conversion_profile_versions SET profile_json=? WHERE id=10")->execute([json_encode($observed)]);
$ordinary=$sparseQuote($awayPackage,90000);
valueCheck(($ordinary['fit'] ?? null)==='mismatch' && !isset($ordinary['priced']),
    'a profile with admitted observations also uses the exact departure city');
$uncertain=$sparseQuote($quoted('Неведомого'));
valueCheck(($uncertain['fit'] ?? null)!=='match' && !isset($uncertain['priced']), 'an unknown departure city cannot price a match');
$pdo->exec('ROLLBACK TO sparse_quote; RELEASE sparse_quote');
foreach (["UPDATE messages SET external_message_id='' WHERE id=101",
    "UPDATE messages SET sender_id='8' WHERE id=101",
    "UPDATE modeled_conversion_profile_versions SET profile_json=json_set(profile_json,'$.access_status','denied')",
    "UPDATE modeled_conversion_profile_versions SET profile_json=json_remove(profile_json,'$.source_references[12]')",
    "UPDATE modeled_conversion_profile_versions SET profile_json=json_remove(profile_json,'$.source_references[13]')",
    "UPDATE modeled_conversion_stream_versions SET snapshot_json=json_set(snapshot_json,'$.payload.text','changed') WHERE source_id=101",
    "UPDATE modeled_conversion_stream_versions SET version_no=2 WHERE source_id=100",
    "UPDATE modeled_conversion_profile_sources SET source_status='removed' WHERE source_id=101"] as $change) {
    $pdo->exec("SAVEPOINT invalid_pair; $change");
    valueCheck(!isset($gap()['sales_check']) && !isset($gap('Сочи')['sales_check'])
        && !isset($gap(null,'date')['sales_check']),'never reuse a denied or detached reply');
    $pdo->exec('ROLLBACK TO invalid_pair; RELEASE invalid_pair');
}
$pdo->exec("UPDATE modeled_conversion_profile_sources SET source_status='removed' WHERE source_id=92");
valueCheck(!isset($gap('Сочи')['sales_check']),'a removed answer cannot establish a departure city');
$pdo->exec('ROLLBACK TO sparse_reply; RELEASE sparse_reply');
$pdo->exec("INSERT INTO conversation_events VALUES(3,10,'manager_reply_queue','manager',
    '{\"current\":{\"through_message_id\":100,\"through_request_event_id\":1}}',NULL)");
valueCheck(!$queued(),'an explicit manual resolution still ends the pending turn');
$pdo->exec('ROLLBACK TO source_form; RELEASE source_form');
// A lifecycle event can clear the semantic context while the observation
// still contains every customer message. Exercise both real MAX queue proofs.
$resortSequence=[89=>"Здравствуйте! 👋\nКогда планируете отдых? Можно указать примерные даты.",
    90=>$future->format('d.m.'),91=>'Из какого города планируете вылет?',92=>'Казань',
    93=>'Куда хотите поехать?',94=>'Нячанг',95=>'Сколько будет взрослых туристов?',96=>'2',
    97=>'Будут дети? Если да — сколько?',98=>'Нет',99=>'На сколько ночей планируете поездку?',100=>'9'];
$left=$future->format('d.m.Y');
$right=$future->modify('+7 days')->format('d.m.Y');
$periodSequence=[87=>$resortSequence[89],88=>substr($left,0,5).'-'.substr($right,0,5),
    89=>"Что означают эти даты?\n«Даты поездки» — нужно вылететь $left и вернуться $right.\n"
        ."«Любой вылет» — можно вылететь в любой день с $left по $right.\nНапишите подходящий вариант или «Позвать менеджера».",
    90=>'Даты поездки',94=>'Египет',99=>'Сколько ночей вы хотите провести в отеле? Ночи в дороге не учитывайте.',100=>'5-7']+$resortSequence;
ksort($periodSequence);
$aiTrip=[97=>"Опишите поездку одним сообщением или несколькими.\n\nНапример: «Хотим из Москвы в Турцию в конце сентября, 2 взрослых и ребёнок 6 лет, 9–11 ночей, отель от 4★, всё включено».\n\nЯ уточню только то, чего не хватает.",
    98=>"Казань Египет Хургада $left на 8 дней 3 взрослых без детей завтраки 4 звезды",
    99=>'Вы указали срок поездки в днях. Сколько ночей нужно в отеле? Напишите, например, «6 ночей».',100=>'8 ночей'];
foreach ([[true,$sequence],[false,$sequence],[true,$resortSequence],[false,$resortSequence],
    [true,$periodSequence],[false,$periodSequence],[true,$aiTrip],[false,$aiTrip]] as [$token,$form]) {
    $pdo->exec('SAVEPOINT observed_family');
    $familyTail=$journalAnswers($form);
    $pdo->exec("ALTER TABLE messages ADD COLUMN sender_id TEXT;
        ALTER TABLE messages ADD COLUMN created_at TEXT;
        CREATE TABLE conversation_events(id INTEGER PRIMARY KEY,conversation_id INTEGER,event_type TEXT,
            actor_type TEXT,payload_json TEXT,created_at TEXT);
        INSERT INTO modeled_conversion_profile_sources VALUES('anytour','message',101,'max','10','10',88,'present');
        UPDATE conversations SET channel='max',status='waiting_manager',manager_id=NULL WHERE id=10;
        UPDATE messages SET channel='max' WHERE conversation_id=10;
        UPDATE modeled_conversion_profile_sources SET platform='max' WHERE conversation_id=10;
        UPDATE modeled_conversion_stream_versions SET snapshot_json=json_set(snapshot_json,'$.platform','max')
            WHERE source_id BETWEEN 85 AND 100");
    $pdo->prepare("INSERT INTO conversation_events VALUES(1,10,'waiting_manager','customer',?,NULL)")
        ->execute([json_encode(ConversationRecordClock::stamp(['source'=>'manager_dispatch','trip_after_message_id'=>100],$at+1))]);
    $receipt=ManagerRequestService::outsideHoursMessageText();
    $proof=json_encode($token ? $ack : array_diff_key($ack,['ghost_handoff_ack_for'=>true]));
    $pdo->prepare("INSERT INTO messages VALUES(101,10,'outbound','ai',?,'max',?,NULL,NULL)")->execute([$receipt,$proof]);
    $subject=['project_key'=>'anytour','platform'=>'max','customer_key'=>'10','conversation_id'=>'10'];
    $copy=$subject+['source_kind'=>'message','source_id'=>'101','source_status'=>'present','payload_status'=>'copied',
        'source_created_at_unix'=>$at+2,'payload_sha256'=>hash('sha256',json_encode(['outbound','ai',$receipt,$proof],
            JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES))];
    $pdo->prepare("INSERT INTO modeled_conversion_stream_versions VALUES(88,'anytour','message',101,1,?,?)")
        ->execute([$at+3,json_encode($copy)]);
    $evidence=[];
    foreach (range(array_key_first($form)+1,100,2) as $answerId) {
        $evidence[]=['kind'=>'customer_message','id'=>'message:journal:'.($answerId-70),'subject'=>$subject];
    }
    $observed=['access_status'=>'allowed','subject'=>$subject,'profile'=>['prediction_at'=>$freeze,
        'observation_input'=>['subject'=>$subject,'prediction_at'=>$freeze,'evidence'=>$evidence]]];
    $observed['semantic_prediction']=(new ModeledConversionSemanticPrediction($subject,$freeze,$freeze,$freeze,
        '100','100',null,true))->finish([]);
    $observed['deal_value_prediction']=ModeledConversionDealValue::freeze($observed,['rows'=>[]]);
    $pdo->prepare("UPDATE modeled_conversion_profile_versions SET platform='max',profile_json=? WHERE id=10")
        ->execute([json_encode($observed)]);
    $familyPage=[array_replace($waiting[0],['channel'=>'max'])];
    if ($form===$resortSequence) {
        $pdo->exec("UPDATE conversations SET status='manager',manager_id=7 WHERE id=10;
            INSERT INTO conversation_events VALUES(2,10,'manager_assigned','manager','{}',NULL)");
        $familyPage=[array_replace($after[0],['channel'=>'max'])];
        valueCheck($queued(),'an assigned resort request still needs the first reply');
    }
    $familyForecast=static function()use($pdo,$familyPage,$work,$familyTail,$forecast,$now):array {
        $workItems=[10=>$work+['evidence'=>$familyTail]];
        $signals=Manager3IdeaSignals::actionable($pdo,8,$familyPage,'admin',$workItems);
        return $forecast($familyPage,$signals,$now+60)[10] ?? [];
    };
    $value=$familyForecast();
    valueCheck(!empty($value['confirmed_request']) && $value['days']===17 && $value['value_rub']>$neutral['value_rub']
        && $value['source']==='baseline' && $value['base_rub']===10000 && !isset($value['priced']) && !isset($value['fit']),
        'a journalled questionnaire retains the exact departure after a semantic barrier '.($token?'with Ghost':'with queue proof'));
    $evidenceIndex=$form===$aiTrip?0:4;
    foreach (["UPDATE modeled_conversion_profile_versions SET profile_json=json_remove(profile_json,'$.profile.observation_input.evidence[$evidenceIndex]')",
        "UPDATE modeled_conversion_profile_sources SET source_status='removed' WHERE source_id=101",
        "UPDATE modeled_conversion_stream_versions SET observed_at_unix=$now+1 WHERE source_id=101",
        "UPDATE modeled_conversion_stream_versions SET version_no=2 WHERE source_id=101",
        "UPDATE modeled_conversion_stream_versions SET version_no=2 WHERE source_id=".($form===$aiTrip ? 99 : 96),
        "UPDATE messages SET text='другой город' WHERE id=".($form===$aiTrip ? 98 : ($form===$resortSequence ? 92 : 88))] as $change) {
        $pdo->exec("SAVEPOINT broken_family; $change");
        valueCheck(!isset($familyForecast()['confirmed_request']),'an unverified answer or handoff cannot confirm family timing');
        $pdo->exec('ROLLBACK TO broken_family; RELEASE broken_family');
    }
    $pdo->exec('ROLLBACK TO observed_family; RELEASE observed_family');
}
// A prompted clarification is part of the same handoff, never a second
// free-standing departure date. Use future synthetic dates across New Year.
$winter=strtotime('2031-12-29 12:00 UTC');
$rangeForm=[
    "Здравствуйте! 👋\nКогда планируете отдых? Можно указать примерные даты.",'04.01-11.01',
    "Что означают эти даты?\n«Даты поездки» — нужно вылететь 04.01.2032 и вернуться 11.01.2032.\n"
    ."«Любой вылет» — можно вылететь в любой день с 04.01.2032 по 11.01.2032.\nНапишите подходящий вариант или «Позвать менеджера».",
    'Даты поездки','Из какого города планируете вылет?','Казань','Куда хотите поехать?','Египет',
    'Сколько будет взрослых туристов?','2','Будут дети? Если да — сколько?','Нет',
    'Сколько ночей вы хотите провести в отеле? Ночи в дороге не учитывайте.','5-7'];
$parseRange=static function(array $turns,?int $edited=null) use($winter):array {
    $rows=[];
    foreach ($turns as $i=>$text) {
        $rows[]=['sender_type'=>$i%2?'customer':'ai','direction'=>$i%2?'inbound':'outbound','body'=>$text,
            'meta'=>json_encode(ConversationRecordClock::stamp($edited===$i?['edited_at'=>1]:[],$winter+$i))];
    }
    return Manager3TripAnswers::nativeDates(array_reverse($rows),$winter+count($rows)-1);
};
$d1=strtotime('2032-01-04 00:00 Europe/Moscow');
valueCheck($parseRange($rangeForm)===['from'=>$d1,'until'=>$d1],
    'fixed trip dates in a confirmed questionnaire do not turn the return into a possible departure');
valueCheck($parseRange(array_replace($rangeForm,[3=>'Любой вылет']))===['from'=>$d1,'until'=>$d1+7*86400],
    'an explicit flexible departure keeps its window');
$correctedRange=array_replace($rangeForm,[3=>'03.01.32']);
valueCheck($parseRange($correctedRange)===['from'=>$d1-86400,'until'=>$d1-86400]
    && !$parseRange($correctedRange,3) && !$parseRange(array_replace($correctedRange,[1=>'05.01-11.01'])),
    'a replacement day must follow its own verified range even across New Year');
foreach ([[1=>'03.01-11.01'],[3=>'Не знаю'],[2=>'Даты?'],[13=>'9'],[0=>'Привет'],[7=>'Не знаю']] as $invalid) {
    valueCheck(!$parseRange(array_replace($rangeForm,$invalid)),'broken, inconsistent or impossible periods are not verified departures');
}
valueCheck(!$parseRange($rangeForm,3),'edited period selection cannot supply timing');
$short=array_values($aiTrip);
$short[1]='Казань египет Хургада 4 января на 8 дней 3 взрослых без детей завтраки 4 звезды';
valueCheck($parseRange($short)===['from'=>$d1,'until'=>$d1]
    && $parseRange(array_replace($short,[3=>'7 ночей']))===['from'=>$d1,'until'=>$d1],
    'only the customer departure survives a precise hotel-night clarification after a complete AI request');
foreach (['Вылет 04.01.2032, из Москвы в Турцию, 2 взрослых и 1 ребёнок, на 8 дней',
    'Хотим в Египет с 4 января на 8 дней, двое взрослых',
    'Вьетнам Дананг 4 января на 8 дней 3 взрослых',
    'Подберите тур из Казани в ОАЭ, 3 взрослых + 2 детей, на 8 дней, с 04.01, всё включено',
    '1 взрослый, Индия 4 января 2032 на 8 дней отель 4*'] as $literal) {
    valueCheck($parseRange(array_replace($short,[1=>$literal]))===['from'=>$d1,'until'=>$d1],
        'the same trip fields can be reordered without inferring an unmentioned child count');
}
foreach ([[0=>'Напишите о поездке'],[1=>'4 января на 8 дней 3 взрослых без детей'],
    [1=>'Казань Египет 4 января на 8 дней'],[1=>'Казань Египет или Турция 4 января на 8 дней 3 взрослых без детей'],
    [1=>'Казань Египет 4 января 2031 на 8 дней 3 взрослых без детей'],[1=>$short[1].', но пока подумаем'],
    [1=>'Египет обратно 4 января на 8 дней 3 взрослых'],[1=>'Египет если 4 января на 8 дней 3 взрослых'],
    [1=>'Не Турция 4 января на 8 дней 3 взрослых'],[1=>'Кроме Турции 4 января на 8 дней 3 взрослых'],
    [1=>'Египет Турция 4 января на 8 дней 3 взрослых'],[1=>'Египет Дананг 4 января на 8 дней 3 взрослых'],
    [1=>'Египет с 4 января на 8 дней 2 взрослых и 1 ребёнок, без детей'],
    [1=>'Египет 4 января на 8 дней 2 взрослых 3 взрослых'],[1=>'Египет с 4 января на 8 дней 2 взрослых до 10 января'],
    [2=>'Сколько ночей?'],[3=>'15 ночей'],[3=>'7'],[3=>'7 дней'],[3=>'7 ночей, передумали']] as $bad) {
    valueCheck(!$parseRange(array_replace($short,$bad)),'a loose, ambiguous or incomplete AI exchange cannot establish timing');
}
foreach (range(0,3) as $edited) valueCheck(!$parseRange($short,$edited),'all four original turns must be intact');
$quoteIntent=Manager3IdeaInterest::evidence(['input_id'=>20,'input_meta'=>json_encode(ConversationRecordClock::stamp([],$winter)),
    'input_text'=>'Цена 180тыс на двоих']);
valueCheck($quoteIntent['interest']==='request' && !isset($quoteIntent['trip']['budget']),
    'a price for an explicit party is a request without assuming the currency or pricing the whole party');
foreach (['Цена','180тыс','Цена уже изменилась','Если цена 180тыс на двоих','Цена 180тыс на двоих, не надо','Не подходит цена 180 тыс на двоих'] as $weak) {
    valueCheck(Manager3IdeaInterest::classify($weak,[])!=='request','weak fragments and objections never become new quote requests');
}
require __DIR__.'/support/manager3-trip-intake.php';
echo "PASS Manager3 private idea value\n";
