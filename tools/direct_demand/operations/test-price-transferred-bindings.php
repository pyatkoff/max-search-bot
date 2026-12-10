<?php
declare(strict_types=1);

require_once __DIR__.'/monitor-price-contract.php';
require_once __DIR__.'/monitor-price-telegram-ads19.php';

function check_transfer_test(bool $condition, string $reason): void {
    if (!$condition) throw new RuntimeException($reason);
}

$manifest=json_decode(file_get_contents(__DIR__.'/monitor-price-transferred-204-bindings.json'),true,32,JSON_THROW_ON_ERROR);
check_transfer_test(count($manifest['rows'])===204,'expected_204_bindings');
$publications=[]; $mids=[];
foreach ($manifest['rows'] as $entry) {
    $tv=$entry['tvid']; $old=$entry['old_url']; $new=$entry['target_url']; $id=$entry['publication_id']; $mid=$entry['mid'];
    check_transfer_test(!isset($publications[$id]) && !isset($mids[$mid]),'duplicate_target');
    $publications[$id]=true; $mids[$mid]=true;
    $target=monitor_hook_transferred_telegram_target($tv);
    check_transfer_test($target===[$old,$new,$id,$mid],'manifest_and_registry_disagree');
    $post=['state'=>'sent','publication_id'=>$id,'project_key'=>'anytour','platform'=>'telegram',
        'channel_id'=>'-1001845835645','external_message_id'=>(string)$mid,
        'snapshot'=>['post_url'=>$new,'metadata'=>['hotel_catalog_id'=>$tv]]];
    monitor_hook_check_transferred_telegram_target($post,$tv,$target);
    $row=['tourvisor_hotel_id'=>$tv,'posts'=>['telegram'=>$old],
        'feed_binding'=>['offer_ids'=>['telegram'=>'tg_'.$tv],'posts'=>['telegram'=>$old],'destinations'=>['telegram'=>$old]]];
    $updated=monitor_hook_select_telegram_redirect($row,$new,$new);
    check_transfer_test($updated['posts']===$row['posts'] && $updated['feed_binding']['destinations']['telegram']===$new,'wrong_new_binding');
    check_transfer_test(monitor_hook_receipt_feed_binding_matches($row['feed_binding'],$updated),'original_receipt_lost');
    if ($legacy=monitor_hook_legacy_telegram_redirect($tv)) {
        $historical=$row['feed_binding']; $historical['destinations']['telegram']=$legacy[1];
        check_transfer_test(monitor_hook_receipt_feed_binding_matches($historical,$updated),'legacy_receipt_lost');
        $historical['offer_ids']['telegram']='tg_999999999';
        check_transfer_test(!monitor_hook_receipt_feed_binding_matches($historical,$updated),'legacy_receipt_other_hotel_admitted');
    }
    try {
        $post['snapshot']['metadata']['hotel_catalog_id']=$tv+1;
        monitor_hook_check_transferred_telegram_target($post,$tv,$target);
        throw new LogicException('wrong_hotel_admitted');
    } catch (RuntimeException $error) {
        check_transfer_test($error->getMessage()==='hook_transferred_telegram_publication_changed','wrong_target_guard');
    }
}
echo "204 confirmed PRICE destination bindings and historical receipt guards OK\n";
