<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }

require_once __DIR__.'/support/manager-promise-selection-fixture.php';
require_once __DIR__.'/../services/Manager3SentCard.php';

$count=0;
$check=static function(bool $ok,string $label) use (&$count): void {
    if (!$ok) throw new RuntimeException($label);
    ++$count;
};
$unknown=['state'=>'unknown','options'=>[]];
$read=static fn(PDO $db): array=>$db->query("SELECT m.*,c.external_chat_id,cc.external_user_id,c.customer_id,c.customer_channel_id
    FROM messages m JOIN conversations c ON c.id=m.conversation_id
    JOIN customer_channels cc ON cc.id=c.customer_channel_id
    WHERE m.sender_type='manager' ORDER BY m.id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$install=static function(PDO $db):void {
    $db->exec('ALTER TABLE conversations ADD COLUMN lead_outcome TEXT; ALTER TABLE conversations ADD COLUMN is_test INTEGER DEFAULT 0');
    $migration=file_get_contents(__DIR__.'/../migrations/133_manager3_sent_requests.sql');
    $db->exec(str_replace(['BIGINT UNSIGNED',' CHARACTER SET ascii COLLATE ascii_bin','    KEY sent_window (sent_at_unix),'],
        ['INTEGER','',''],explode(' ENGINE=',$migration)[0]));
};
foreach (['telegram','max'] as $channel) {
    // Real publication and renderer with an in-memory transport. The other
    // card in the same selection has no receipt at this point.
    $db=promiseSelectionFixture(null,$channel);
    $install($db);
    $state=['calls'=>[],'creates'=>0,'readback'=>true];
    $sent=promiseSelectionSend($db,0,$state);
    $check(!empty($sent['ok']) && $state['creates']===1,'native fixture');
    $row=$read($db);
    $meta=json_decode($row['metadata_json'],true,32,JSON_THROW_ON_ERROR);
    $offer=$meta['tour_offer_id'];
    $expected=['departure'=>strtotime('2027-06-05 00:00:00 Europe/Moscow'),'nights'=>7,
        'adults'=>2,'children'=>2,'city_key'=>Manager3OfferGap::cityKey('Москва'),'destination'=>'Турция','amount'=>240000];
    $verify=static function(array $result,int $amount=240000) use ($expected,$check):void {
        $expected['amount']=$amount;
        $actual=$result['options'][0]??[];
        ksort($actual);ksort($expected);
        $check($result['state']==='parsed' && count($result['options'])===1 && $actual===$expected,'one bound card, safe facts only');
    };
    $verify(Manager3SentCard::atSend($db,$row,$meta));
    $archived=static function(array $message) use ($db,$check):array {
        $pair=Manager3SentRequest::forMessage($db,1,(int)$message['id'],time());
        $check(($pair['kind']??null)==='card' && $pair['customer_message_id']===11,'archived under the pre-send customer frontier');
        return $pair['offer'];
    };
    // Telegram conversation 1 is the built-in owner preview. Its authenticated
    // mirrors can exercise the projection, but the recorder must exclude it.
    if ($channel==='max') $verify($archived($row));
    $db->beginTransaction();
    $db->exec("UPDATE manager_tour_selection_deliveries SET state='known' WHERE offer_id=$offer");
    $db->exec('PRAGMA query_only=ON');
    $verify(Manager3SentCard::atSend($db,$row,$meta));
    $db->exec('PRAGMA query_only=OFF');
    $check($db->inTransaction(),'archive leaves delivery transaction alone');
    $db->rollBack();
    foreach (['id'=>9999,'conversation_id'=>9999,'sender_id'=>'8','text'=>'changed','customer_id'=>8,'customer_channel_id'=>8,
        'external_message_id'=>'other','external_user_id'=>'other','external_chat_id'=>'other'] as $key=>$value) {
        $check(Manager3SentCard::atSend($db,[$key=>$value]+$row,$meta)===$unknown,'wrong mirror '.$key);
    }
    $check(Manager3SentCard::atSend($db,$row,['tour_offer_id'=>$offer+1]+$meta)===$unknown,'wrong card');
    foreach ([
        "UPDATE conversations SET manager_id=8",
        "UPDATE conversations SET is_test=1",
        "UPDATE conversations SET lead_outcome='won'",
        "UPDATE customer_channels SET external_user_id='other'",
        "UPDATE manager_tour_selection_publications SET draft_hash='other'",
        "UPDATE manager_tour_selection_cards SET card_index=9 WHERE offer_id=$offer",
        "UPDATE manager_tour_selection_deliveries SET state='unknown'",
        "UPDATE manager_tour_selection_deliveries SET offer_hash='other' WHERE offer_id=$offer",
        "UPDATE manager_tour_selection_deliveries SET receipt_json=json_set(receipt_json,'$.native.mid','other')",
        "UPDATE manager_tour_selection_deliveries SET receipt_json=json_set(receipt_json,'$.identity.chat','other')",
        "UPDATE manager_tour_selection_deliveries SET receipt_json=json_set(receipt_json,'$.actor',8)",
        "UPDATE manager_tour_selection_deliveries SET receipt_json=json_set(receipt_json,'$.native.rejected',1)",
        "UPDATE manager_tour_selection_deliveries SET receipt_json=json_set(receipt_json,'$.image_hashes[0]','short')",
        "UPDATE manager_tour_selection_deliveries SET receipt_json=json_set(receipt_json,'$._manager_reply_boundary.customer_message_id',0)",
        "UPDATE conversation_events SET payload_json='{}' WHERE id=$offer",
        "UPDATE conversation_events SET payload_json='{}' WHERE event_type='tour_offer_delivered'",
        "UPDATE messages SET sender_id='other' WHERE id=11",
        "UPDATE messages SET metadata_json=json_set(metadata_json,'$.attachments[0].url','other') WHERE id=".(int)$row['id'],
        "UPDATE messages SET text='changed' WHERE id=".(int)$row['id'],
        "UPDATE messages SET metadata_json=json_set(metadata_json,'$.is_deleted',1) WHERE id=".(int)$row['id'],
        "INSERT INTO messages(conversation_id,direction,sender_type,sender_id,channel,external_message_id,text,metadata_json)
            SELECT conversation_id,direction,sender_type,sender_id,channel,external_message_id,text,metadata_json
            FROM messages WHERE id=".(int)$row['id'],
        "INSERT INTO conversation_events(conversation_id,event_type,actor_type,payload_json,created_at)
            SELECT conversation_id,event_type,actor_type,payload_json,created_at FROM conversation_events WHERE event_type='tour_offer_delivered'",
    ] as $i=>$sql) {
        $db->exec('SAVEPOINT changed_card');
        $db->exec($sql);
        $changed=$read($db);
        $check(Manager3SentCard::atSend($db,$changed,json_decode($changed['metadata_json'],true))===$unknown,'changed evidence '.$i);
        $db->exec('ROLLBACK TO changed_card; RELEASE changed_card');
    }
    promiseSelectionSend($db,1,$state);
    $second=$read($db);
    $verify(Manager3SentCard::atSend($db,$second,json_decode($second['metadata_json'],true)),250000);
    $verify(Manager3SentCard::atSend($db,$row,$meta));
    if ($channel==='max') {
        $verify($archived($second),250000);
        $verify($archived($row));
    }
    $check((int)$db->query('SELECT COUNT(*) FROM manager3_sent_requests')->fetchColumn()===($channel==='max'?2:0),
        'one immutable pair per admitted send');
}
// An ordinary Telegram conversation, separated from the owner preview.
foreach ([['RUB','fixed'],['RUB','from'],['USD','fixed']] as [$currency,$qualifier]) {
    $db=deliveryDb();
    $install($db);
    $db->exec('UPDATE conversations SET id=51 WHERE id=1; UPDATE manager_conversation_reads SET conversation_id=51 WHERE conversation_id=1');
    $db->prepare("INSERT INTO messages(id,conversation_id,direction,sender_type,sender_id,channel,external_message_id,text,metadata_json)
        VALUES(11,51,'inbound','customer','101','telegram','guest','Нужен тур в Турцию на 7 ночей',?)")
        ->execute([json_encode(ConversationRecordClock::stamp(['type'=>'message'],time()-10))]);
    $draft=deliveryDraft();
    $draft['offers'][0]['price_qualifier']=$qualifier;
    $draft['offers'][0]['currency']=$currency;
    $draft['offers'][0]['destination']='Турция, Кемер';
    $state=['calls'=>[],'creates'=>0,'readback'=>true];
    $check(!empty(deliverySave($draft,0,51)['ok']),'save Telegram fixture');
    $pub=ManagerTourSelectionDeliveryService::prepare(7,51,1);
    $id=$db->query('SELECT publication_id FROM manager_tour_selection_publications')->fetchColumn();
    $sent=ManagerTourSelectionDeliveryService::send(7,51,$id,0,deliveryTransport($state),'deliveryImages');
    $check(!empty($pub['ok']) && !empty($sent['ok']) && $state['creates']===1,'one Telegram creation');
    $pair=Manager3SentRequest::forMessage($db,51,(int)$read($db)['id'],time());
    $option=$pair['offer']['options'][0]??[];
    $check(($pair['kind']??null)==='card' && $pair['customer_message_id']===11
        && ($pair['request']['terms']['min_nights']??null)===7 && ($option['quoted_resort']??null)==='кемер',
        'receipt-bound Telegram pair and canonical resort');
    $total=$currency==='RUB' && $qualifier==='fixed';
    $check($pair['offer']['state']===($total?'parsed':'incomplete')
        && ($option['amount']??null)===($total?240000:null)
        && ($option['display_rub']??null)===($qualifier==='from'?240000:null),'from and foreign prices never become RUB totals');
}
echo "OK $count native sent card checks\n";
