<?php
declare(strict_types=1);

require_once __DIR__ . '/editor.php';

function originalFormUrls(array $snapshot): array
{
    $links = [];
    foreach ($snapshot['markup'] ?? [] as $node) {
        $url = $node['url'] ?? $node['href'] ?? '';
        if (is_string($url) && preg_match('~\Ahttps://anytour\.online/poisk-turov(?:-tg|-max)?/[a-z0-9]{6,24}/?\z~D', $url) === 1) {
            $links[] = $url;
        }
    }
    return array_values(array_unique($links));
}

try {
    $app = 'bdd5cb023bf0c6252bf40506ffbb8d62359c2d8f';
    maxEditInstalled($app);
    ob_start();
    try {
        require getcwd() . '/config.php';
        require_once getcwd() . '/services/ChannelPostRuntime.php';
        require_once getcwd() . '/services/ChannelPostEntryService.php';
    } finally {
        ob_end_clean();
    }
    $pdo = ConversationDb::connection();
    maxEditNeed($pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY') !== false
        && $pdo->beginTransaction(), 'read_only_snapshot_unavailable');
    $registry = new ChannelPostRegistryService($pdo);
    $rows = [];
    try {
        $targets = [
            [1111,2527,'AaHstcd-Byc','mid.ffffc1752b045fed01a24686c5cf3b0f','Club Marco Polo'],
            [135442,2445,'AaHsDAuUcc8','mid.ffffc1752b045fed01a217c9934956ba','SO/ Ras Al Khaimah'],
            [1428,2426,'AaHsCnKjHjI','mid.ffffc1752b045fed01a1c04060c20915','Swandor'],
            [496,59,'AaF1AfZ8WV0','mid.ffffc1752b045fed01a13f8dded1740d','Sunrise Remal Resort'],
        ];
        foreach ($targets as [$hotel,$sourceId,$slug,$targetMid,$name]) {
            $targetId=maxEditExistingPublication($pdo,$targetMid);
            $target=$registry->publication((int)$targetId);
            $small=$registry->publication($sourceId);
            $sourceMid=(string)($small['external_message_id']??'');
            maxEditNeed(($target['external_message_id']??'')===$targetMid
                && maxEditUrl($sourceMid,HOTEL_MAX)==='https://max.ru/channel_anytour/'.$slug
                && ($target['state']??'')==='sent' && ($small['state']??'')==='sent','registered_pair_changed');
            $old=maxEditRead($targetMid,MAIN_MAX);
            $original=maxEditRead($sourceMid,HOTEL_MAX);
            $targetButton=ChannelPostButtonTransport::buttonUrl($target);
            $sourceButton=ChannelPostButtonTransport::buttonUrl($small);
            $token=ChannelPostEntryService::resolve('max',$target['start_payload'],$registry);
            $rows[]=['hotel_id'=>$hotel,'name'=>$name,'target_url'=>maxEditUrl($targetMid,MAIN_MAX),
                'source_url'=>maxEditUrl($sourceMid,HOTEL_MAX),'target_version'=>(int)$target['version_id'],
                'source_version'=>(int)$small['version_id'],'hotel_in_target_title'=>mb_stripos((string)$old['snapshot']['text'],$name)!==false,
                'hotel_in_source_title'=>mb_stripos((string)$original['snapshot']['text'],$name)!==false,
                'target_exact_button'=>ChannelPostIncomingAdapter::containsOnlyButton($old['snapshot'],$targetButton,ChannelPostButtonTransport::buttonLabel($target)),
                'source_exact_button'=>ChannelPostIncomingAdapter::containsOnlyButton($original['snapshot'],$sourceButton,ChannelPostButtonTransport::buttonLabel($small)),
                'target_token_same_mid'=>($token['message_id']??'')===$targetMid,
                'target_token_hotel_id'=>(int)($token['snapshot']['metadata']['hotel_catalog_id']??0),
                'target_price_forms'=>originalFormUrls($old['snapshot']),'source_price_forms'=>originalFormUrls($original['snapshot'])];
        }
    } finally {
        $pdo->rollBack();
    }
    echo maxEditJson(['state'=>'diagnosed','application_sha'=>$app,'rows'=>$rows,'new_posts'=>0,'provider_writes'=>0,'db_writes'=>0]), "\n";
} catch (Throwable $e) {
    $reason=$e->getMessage();
    echo maxEditJson(['state'=>'held','reason'=>preg_match('/\A[a-z_]{1,90}\z/D',$reason) ? $reason : 'native_form_read_failed',
        'new_posts'=>0,'provider_writes'=>0,'db_writes'=>0]), "\n";
    exit(2);
}
