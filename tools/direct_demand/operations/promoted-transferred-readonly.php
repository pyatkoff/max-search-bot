<?php
declare(strict_types=1);
function inspect_transferred_captions(string $planRaw):void {
    $app='/var/www/anytoour/data/www/app.anytoour.ru';
    if (PHP_SAPI!=='cli'||realpath($app)!==$app) throw new RuntimeException('unexpected_app');
    $plan=json_decode($planRaw,true,32,JSON_THROW_ON_ERROR);
    if (($plan['target_hotels']??0)!==204||!is_array($plan['plans']??null)
        ||hash_file('sha256',$app.'/feed/hotel-posts-all.xml')!==$plan['feed_sha256']) {
        throw new RuntimeException('read_only_plan_preimage_changed');
    }
    ob_start();
    try {
        require $app.'/config.php';
        require_once $app.'/services/ChannelPostRuntime.php';
        require_once $app.'/services/ChannelPostAdminService.php';
        require_once $app.'/services/PromotedHotelPriceWriter.php';
    } finally {ob_end_clean();}
    $db=ConversationDb::connection();
    $registry=new ChannelPostRegistryService($db);
    $counts=[]; $sample=[];
    $db->exec('START TRANSACTION READ ONLY');
    try {
        foreach ($plan['plans'] as $entry) {
            $id=$entry['telegram_publication_id'];
            $post=$registry->publication($id);
            $result='ready_caption';
            try {
                if (($post['state']??null)!=='sent'||($post['platform']??null)!=='telegram'
                    ||(string)($post['channel_id']??'')!=='-1001845835645'
                    ||($post['snapshot']['post_url']??null)!==$entry['telegram_url']
                    ||(int)($post['snapshot']['metadata']['hotel_catalog_id']??0)!==$entry['hotel_id']) {
                    throw new RuntimeException('native_identity_changed');
                }
                if (ChannelPostButtonTransport::buttonUrl($post)===''||ChannelPostButtonTransport::buttonLabel($post)==='') {
                    throw new RuntimeException('canonical_button_missing');
                }
                $old=$post['snapshot']['text'];
                $new=PromotedHotelPriceWriter::revision($old,$entry['price_block'],true);
                if ($new===$old) $result='already_current';
            } catch (Throwable $e) {
                $result=preg_match('/\A[a-z0-9_]{1,100}\z/D',$e->getMessage())===1?$e->getMessage():'native_caption_guard';
            }
            $counts[$result]=($counts[$result]??0)+1;
            if ($result!=='ready_caption'&&$result!=='already_current') $sample[]=['tvid'=>$entry['hotel_id'],'reason'=>$result];
        }
    } finally {$db->exec('ROLLBACK');}
    echo json_encode(['status'=>'read_only','feed_sha256'=>$plan['feed_sha256'],'targets'=>$plan['target_hotels'],
        'fresh_price_blocks'=>count($plan['plans']),'caption_structure'=>$counts,'caption_holds'=>$sample,
        'provider_writes'=>0,'feeds_written'=>0,'route_writes'=>0],JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
}
