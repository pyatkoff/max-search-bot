<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__.'/../services/Manager3IdeaBookings.php';

function assertBooking(bool $ok, string $test): void
{
    if (!$ok) throw new RuntimeException($test);
}

$db = new class('sqlite::memory:') extends PDO {
    public int $calls = 0;
    public function prepare(string $query, array $options=[]): PDOStatement|false
    {
        ++$this->calls;
        return parent::prepare($query,$options);
    }
};
$db->exec("CREATE TABLE conversations(id INTEGER PRIMARY KEY,project_key TEXT,customer_id INTEGER,channel TEXT,
    external_chat_id TEXT,status TEXT,customer_channel_id INTEGER,manager_id INTEGER,source_id INTEGER,closed_at TEXT,is_test INTEGER);
    CREATE TABLE conversation_events(id INTEGER PRIMARY KEY,conversation_id INTEGER,event_type TEXT,actor_type TEXT,payload_json TEXT);
    INSERT INTO conversations VALUES (1,'anytour',8,'max','-600','manager',11,7,NULL,NULL,0),
        (2,'anytour',9,'max','-601','manager',12,7,NULL,NULL,0),
        (3,'anytour',8,'max','-600','manager',11,9,NULL,NULL,0)");
$rows=$db->query('SELECT id,project_key,customer_id,channel,status,customer_channel_id,manager_id,source_id FROM conversations')
    ->fetchAll(PDO::FETCH_ASSOC);
$base=['schema'=>1,'source_key'=>'web:5',
    'binding'=>['project_key'=>'anytour','customer_id'=>8,'channel'=>'max','external_chat_id'=>'-600'],
    'source'=>['kind'=>'web','id'=>5,'demo'=>false,'choice'=>['inquiry_id'=>5,
        'public_offer'=>['date_from'=>'2025-01-03','nights'=>7]]],
    'revision'=>1,'actor_id'=>7,'fields'=>['state'=>'confirmed','amount'=>'120000','currency'=>'RUB',
        'available'=>true,'checked_at'=>'2025-01-01T10:00:00Z','verification_source'=>'operator',
        'terms'=>"Раннее бронирование\nВозвращение 15.01.2025",'customer_agreed'=>true,
        'agreement_evidence'=>'yes','operator'=>'operator','booking_reference'=>'PRIVATE','confirmed_at'=>'2025-01-01T22:00:00Z']];
$insert=$db->prepare("INSERT INTO conversation_events VALUES(NULL,?,'tour_booking_record',?,?)");
$append=static fn(array $p,int $id=1,string $actor='manager') => $insert->execute([$id,$actor,json_encode($p,JSON_THROW_ON_ERROR)]);
$read=static function(string $date='2025-01-16T00:00:00Z') use ($db,$rows): array {
    $db->exec('PRAGMA query_only=ON');
    $count=$db->calls;
    $map=Manager3IdeaBookings::read($db,7,$rows,strtotime($date));
    $db->exec('PRAGMA query_only=OFF');
    assertBooking($db->calls===$count+1 && !isset($map[3]),'one scoped read');
    return $map[1] ?? [];
};
$unknown=['active'=>true,'return_day'=>null,'early_day'=>null,'confirmed'=>false];
$append($base,3);
assertBooking($read()===[], 'no inferred purchase for missing booking');
$checking=$base;
$checking['fields']=['state'=>'checking','available'=>false,'customer_agreed'=>false];
$append($checking);
assertBooking($read()===$unknown, 'in-progress verification pauses promotional contact');
$db->exec('DELETE FROM conversation_events WHERE conversation_id=1');
$append($base);
assertBooking($read()===['active'=>false,'return_day'=>'2025-01-15','early_day'=>'2025-01-02','confirmed'=>true],
    'explicit terms and Moscow confirmation date only');
assertBooking($read('2025-01-15T20:59:59Z')['active'] && !$read('2025-01-15T21:00:00Z')['active'], 'whole return day in Moscow');
$later=$base;
$later['source_key']='web:6';
$later['source']['id']=$later['source']['choice']['inquiry_id']=6;
$later['fields']['confirmed_at']='2025-01-04T20:00:00Z';
$later['fields']['terms']="Тур 15.01.2025 на 7 ночей\nРаннее бронирование недоступно";
$append($later);
assertBooking($read()===['active'=>true,'return_day'=>null,'early_day'=>'2025-01-02','confirmed'=>true],
    'separate active bookings never borrow the earlier return or infer it from nights');
$cancelled=$later;
$cancelled['revision']=2;
$cancelled['fields']['state']='cancelled';
$cancelled['fields']['cancellation_reason']='test';
$append($cancelled);
assertBooking(!$read()['active'] && $read()['return_day']==='2025-01-15','cancellation applies to its exact source');
$cancelled['source_key']='web:5';
$cancelled['source']=$base['source'];
$append($cancelled);
assertBooking($read()===['active'=>false,'return_day'=>null,'early_day'=>null,'confirmed'=>false], 'all cancelled');

foreach (["Не РБ\nВозвращение 31.02.2025", "РБ?\nВозвращение 14.01", "Раннее бронирование отменено\nВозвращение 15.01.2025 или 16.01.2025",
    "Раннее бронирование\nБез РБ\nВозвращение 14.01.2025\nВозвращение 16.01.2025",
    "Возвращение 01.01.2025", "Дата выезда 14.01.2025"] as $terms) {
    $db->exec('DELETE FROM conversation_events');
    $row=$base;
    $row['fields']['terms']=$terms;
    $append($row);
    assertBooking($read()===['active'=>true,'return_day'=>null,'early_day'=>null,'confirmed'=>true], 'ambiguous terms');
}
foreach ([['fields'=>['state'=>'ready']],['source'=>['demo'=>true]],['fields'=>['customer_agreed'=>false]],
    ['fields'=>['booking_reference'=>'']],['fields'=>['state'=>'other']],['binding'=>['external_chat_id'=>'new']],
    ['source'=>['choice'=>['inquiry_id'=>6]]],['schema'=>2]] as $override) {
    $db->exec('DELETE FROM conversation_events');
    $append($base);
    $append(array_replace_recursive($base,['revision'=>2],$override));
    assertBooking($read()===$unknown,'invalid latest evidence cannot revive an earlier booking');
}
$db->exec('DELETE FROM conversation_events');
$append($base,1,'customer');
assertBooking($read()===$unknown, 'untrusted actor');
$db->exec('DELETE FROM conversation_events');
$append($base);
$db->exec("UPDATE conversations SET external_chat_id='-700' WHERE id=1");
assertBooking($read()===$unknown, 'recipient changed');
$db->exec("UPDATE conversations SET external_chat_id='-600' WHERE id=1");
for ($i=2;$i<=20;$i++) $append(['revision'=>$i]+$base);
assertBooking($read()===$unknown, 'oversize booking history is withheld');
$db->exec('DELETE FROM conversation_events');
$row=$base;
$row['padding']=str_repeat('A',65537);
$append($row);
assertBooking($read()===$unknown, 'oversize payload is withheld');

// Use the real writer against this in-memory database to guard the record shape.
$db->exec("DELETE FROM conversation_events;
    ALTER TABLE conversation_events ADD COLUMN actor_id TEXT;
    ALTER TABLE conversation_events ADD COLUMN created_at TEXT;
    CREATE TABLE managers(id INTEGER PRIMARY KEY,is_active INTEGER);
    INSERT INTO managers VALUES(7,1);
    INSERT INTO conversation_events VALUES(5,1,'tour_web_inquiry','customer',
        '{\"schema\":1,\"public_offer\":{\"date_from\":\"2025-01-03\",\"nights\":7},\"link_version\":1,\"variant\":2}',
        '8','2025-01-01 09:00:00')");
$command=['source_kind'=>'web','source_id'=>5,'operation_id'=>str_repeat('a',32),'revision'=>0,'fields'=>$base['fields']];
$command['fields']['terms']="Тариф: РБ; Дата возвращения: 2025-01-15";
$written=TourBookingService::save($db,7,1,$command,static fn()=>true);
assertBooking($written['ok'] && $read()===['active'=>false,'return_day'=>'2025-01-15','early_day'=>'2025-01-02',
    'confirmed'=>true], 'real booking record round trip');
$command['revision']=1;
$command['operation_id']=str_repeat('b',32);
$command['fields']['state']='cancelled';
$command['fields']['cancellation_reason']='test';
$written=TourBookingService::save($db,7,1,$command,static fn()=>true);
assertBooking($written['ok'] && !$read()['confirmed'] && !$read()['active'], 'real cancellation round trip');
echo "PASS Manager3 scoped bookings, confirmation, cancellation and dated terms\n";
