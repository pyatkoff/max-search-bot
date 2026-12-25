<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/services/HotelQueueInventory.php';

function hotelInventoryChecks(): void
{
    $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $missing = HotelQueueInventory::read($db);
    hotelHealthCheck('missing schema never appears as empty queue',
        $missing['status']==='unavailable' && !$db->inTransaction());
    $db->exec("CREATE TABLE hotel_work_queues (project_key,accepted_batches)");
    foreach (['campaigns'=>'enabled,state,stage_cursor,new_accepted,reserved_calls,reserved_tokens,reserved_micros,plan_bytes',
        'candidates'=>'candidate_bytes','reviews'=>'approved','records'=>'record_bytes',
        'receipts'=>'id','outbox'=>'state,role','catalog_outbox'=>'state'] as $name=>$columns) {
        $db->exec("CREATE TABLE hotel_server_$name ($columns)");
    }
    $keys = ManagerHotelKnowledge::inventoryKeys();
    $empty = HotelQueueInventory::read($db);
    hotelHealthCheck('empty app queue is not proof of empty VPS',
        $empty['status']==='available' && $empty['active_bindings']>0
        && $empty['server']['candidates']===0 && $empty['unpublished_hotel_count']===null);
    $make = static fn($hotel,$question)=>['scope'=>['country'=>'EG','hotel'=>$hotel,
        'question'=>$question,'source'=>'private-source'],'answer'=>'private-answer'];
    $published = $make(reset($keys),'q');
    $fresh = $make('private-hotel','q');
    $db->prepare('INSERT INTO hotel_server_candidates VALUES (?)')->execute([json_encode([
        'records'=>[$published,$fresh,$make('private-hotel','q2')]],JSON_THROW_ON_ERROR)]);
    $db->prepare('INSERT INTO hotel_server_records VALUES (?)')->execute([json_encode($published)]);
    $db->prepare("INSERT INTO hotel_server_campaigns VALUES (1,'hold',5,4,9,90,900,?)")->execute([
        json_encode(['stages'=>array_fill(0,6,'private-stage'),'limits'=>[
            'deadline'=>1,'max_calls'=>12,'max_tokens'=>120,'max_micros'=>1200]])]);
    $db->exec("INSERT INTO hotel_server_outbox VALUES ('unknown','producer'),('pending','reviewer')");
    $db->exec("INSERT INTO hotel_server_catalog_outbox VALUES ('pending')");
    $db->exec('PRAGMA query_only=ON');
    $r = HotelQueueInventory::read($db);
    $s = $r['server'];
    hotelHealthCheck('counts scoped keys, not individual facts or approved hotels',
        $s['researched']['distinct_country_hotel_keys']===2 && $s['researched']['without_exact_research_key']===1
        && $s['accepted']['without_exact_research_key']===0 && $s['active']['state']==='hold');
    hotelHealthCheck('original reservations are not billed costs',
        $s['active']['plan']===['planned_stages'=>6,'original_deadline_passed'=>true,
            'unreserved_calls'=>3,'unreserved_tokens'=>30,'unreserved_micros'=>300]);
    hotelHealthCheck('unknown dispatch and pending projection kept distinct',
        $s['work_unknown']===1 && $s['review_pending']===1 && $s['projection_pending']===1);
    hotelHealthCheck('no private evidence leaves the inventory',
        !str_contains(json_encode($r),'private-') && !str_contains(json_encode($r),reset($keys)));
    $db->beginTransaction();
    hotelHealthCheck('existing transaction untouched',HotelQueueInventory::read($db)['status']==='unavailable' && $db->inTransaction());
    $db->rollBack();
    $db->exec('PRAGMA query_only=OFF');
    $db->exec("INSERT INTO hotel_server_candidates VALUES ('invalid')");
    hotelHealthCheck('corrupt candidate cannot produce an exact count',HotelQueueInventory::read($db)['status']==='unavailable');
    $db->exec('INSERT INTO hotel_server_candidates VALUES (zeroblob(8388609))');
    hotelHealthCheck('oversized ledger fails closed before payload read',
        HotelQueueInventory::read($db)['server']['researched']['status']==='limit_exceeded');
}
