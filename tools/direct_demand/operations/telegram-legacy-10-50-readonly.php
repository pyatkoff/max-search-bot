<?php
declare(strict_types=1);

const APP = '/var/www/anytoour/data/www/app.anytoour.ru';
const OPS = '/var/www/anytoour/data/channel-post-operations';
const APP_HEAD = '6c43bb2e7074f44433a9fa2b31d9a0e58ced3f54';
ini_set('display_errors','0');
ini_set('log_errors','0');

function need(bool $ok, string $reason): void
{
    if (!$ok) throw new RuntimeException($reason);
}

function acquire(string $path, int $mode)
{
    need(realpath($path)===$path && is_file($path) && !is_link($path),'expected_lock_file_missing');
    $f=fopen($path,'rb');
    need(is_resource($f) && flock($f,$mode | LOCK_NB),'price_or_content_busy');
    $onDisk=stat($path); $open=fstat($f);
    need($onDisk['dev']===$open['dev'] && $onDisk['ino']===$open['ino'],'lock_identity_changed');
    return $f;
}

function appCheck(): void
{
    need(getcwd()===APP && realpath(APP)===APP && PHP_SAPI==='cli','app_root_changed');
    $head=trim((string)shell_exec('GIT_OPTIONAL_LOCKS=0 git -c core.fsmonitor=false rev-parse HEAD'));
    $dirty=trim((string)shell_exec('GIT_OPTIONAL_LOCKS=0 git -c core.fsmonitor=false status --porcelain --untracked-files=no'));
    need($head===APP_HEAD && $dirty==='','app_checkout_changed');
}

function getPublic(string $url, int $max = 4000000): string
{
    return PromotedHotelPriceWriter::publicBytes($url,$max);
}

function legacyDiagnose(string $bytes): void
{
    $report=['state'=>'read_only','provider_writes'=>0,'xml_writes'=>0,'rows'=>[]];
    $editor=null;
    try {
        need(hash_equals('904634fd5f2f3f7279a738c279b7819b2c9206cbb7870708c181afbf11c71459',hash('sha256',$bytes)),'original_input_digest_changed');
        $input=json_decode($bytes,true,32,JSON_THROW_ON_ERROR);
        appCheck();
        $editor=acquire(OPS.'/monitor-price-after-collection-v1.jsonl',LOCK_SH);
        foreach (['telegram','max','all'] as $key) {
            $path=APP.'/feed/hotel-posts-'.$key.'.xml';
            need(realpath($path)===$path && hash_file('sha256',$path)===$input['expected_xml_sha256'][$key],
                'feed_preimage_changed_after_failure');
        }
        ob_start();
        try {
            require APP.'/config.php';
            require_once APP.'/services/ChannelPostRuntime.php';
            require_once APP.'/services/ChannelPostRegistryService.php';
            require_once APP.'/services/ChannelPostButtonTransport.php';
            require_once APP.'/services/PromotedHotelPriceWriter.php';
        } finally {ob_end_clean();}
        $pdo=ConversationDb::connection();
        $registry=new ChannelPostRegistryService($pdo);
        $stmt=$pdo->prepare('SELECT id FROM post_publications WHERE post_channel_id=10 AND external_message_id=?');
        foreach ($input['rows'] as $row) {
            $source=$row['telegram'];
            $mid=$source['mid'];
            $out=['tvid'=>$row['tvid'],'mid'=>$mid];
            try {
                need(is_string($mid)&&preg_match('/\A[1-9][0-9]*\z/D',$mid)===1
                    && $source['url']==='https://t.me/any_toour/'.$mid,'telegram_scope_changed');
                $stmt->execute([$mid]);
                $ids=$stmt->fetchAll(PDO::FETCH_COLUMN);
                $stmt->closeCursor();
                need(count($ids)===1,'registry_publication_not_unique');
                $p=$registry->publication((int)$ids[0]);
                need(is_array($p) && ($p['snapshot']['post_url']??'')===$source['url'],'registry_publication_current_state_changed');
                $out['registry_single_photo']=count(array_filter($p['snapshot']['attachments']??[],static fn($a)=>
                    is_array($a)&&($a['type']??'')==='image'&&!empty($a['file_unique_id'])))===1;
                $out['registry_album']=!empty($p['snapshot']['media_group_id']);
                $button=ChannelPostButtonTransport::buttonUrl($p);
                $resolved=$registry->resolveToken('anytour','telegram',$p['bot_key'],$p['start_payload']);
                $out['registry_exact_context']=($resolved['publication_id']??0)===$p['publication_id']
                    && ($resolved['version_id']??0)===$p['version_id'];
                $html=getPublic($source['url'].'?embed=1&mode=tme',1000000);
                $out['public_sha256']=hash('sha256',$html);
                $doc=new DOMDocument();
                need(@$doc->loadHTML('<?xml encoding="UTF-8">'.$html,LIBXML_NONET),'telegram_public_html_invalid');
                $xp=new DOMXPath($doc);
                $node=$xp->query('//*[@data-post="any_toour/'.$mid.'"]');
                need($node->length===1,'telegram_public_mid_unconfirmed');
                $images=$xp->query('.//*[contains(concat(" ",normalize-space(@class)," ")," tgme_widget_message_photo_wrap ")]',$node->item(0));
                $buttons=$xp->query('.//a[contains(concat(" ",normalize-space(@class)," ")," tgme_widget_message_inline_button ")]',$node->item(0));
                $out['public_photo_count']=$images->length;
                $out['public_button_count']=$buttons->length;
                $out['public_button_equals_registry']=$buttons->length===1&&$buttons->item(0)->getAttribute('href')===$button;
                $out['public_button_host_matches']=$buttons->length===1&&parse_url($buttons->item(0)->getAttribute('href'),PHP_URL_HOST)==='t.me';
                $out['passes_original_telegram_predicate']=$images->length===1&&$buttons->length===1&&$out['public_button_equals_registry'];
            } catch (Throwable $e) {
                $out['error']=$e instanceof RuntimeException&&preg_match('/\A[a-z_]{1,80}\z/D',$e->getMessage())===1?$e->getMessage():'read_failed';
            }
            $report['rows'][]=$out;
        }
    } catch (Throwable $e) {
        $report['state']='stopped_read_only';
        $report['reason']=$e instanceof RuntimeException&&preg_match('/\A[a-z_]{1,80}\z/D',$e->getMessage())===1?$e->getMessage():'read_failed';
    } finally {
        if (is_resource($editor)) fclose($editor);
    }
    echo json_encode($report,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES),"\n";
    if ($report['state']!=='read_only') exit(2);
}
