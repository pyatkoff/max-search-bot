<?php
declare(strict_types=1);
require_once __DIR__.'/telegram-anytour.php';

/**
 * Exact XML destinations, after excluding alternative and original diagnostic rows.
 * Scope receipt 9e31e581684b618d9309a4da2cb68561590528651c3de87f58bdd320b5df4376.
 * The caller must enforce source revision, write rights, registry ownership,
 * journal provenance, active XML route, lock and claim checks before operations.
 * This module performs no DB, HTTP, provider or journal writes.
 */
final class TelegramCopyRoster
{
    public const DIGEST='7e71df459a0f768e40d765afa2307a51883b6120b84b8600b452c6267f8ccc1d';
    public const GROUPS=['moved'=>199,'legacy'=>6,'unavailable'=>6,'xml'=>7];

    public static function decode(string $raw): array
    {
        tg259Need(hash('sha256',$raw)===self::DIGEST,'copy_manifest');
        $rows=json_decode($raw,true,6,JSON_THROW_ON_ERROR);
        $seen=$mids=$pubs=$buttons=$photos=[];
        $counts=array_fill_keys(array_keys(self::GROUPS),0);
        foreach ($rows as $item) {
            [$tv,$mid,$group,$publication,$text,$button,$photo,$base,$markup]=$item;
            tg259Need(count($item)===9 && isset($counts[$group]) && is_int($tv) && $tv>0
                && is_int($mid) && $mid>0 && is_int($publication) && $publication>0
                && !isset($seen[$tv]) && !isset($mids[$mid]) && !isset($pubs[$publication])
                && !isset($buttons[$button]) && !isset($photos[$photo]),'copy_duplicate');
            $hold=match($group) {
                'unavailable','xml'=>$group,
                default=>$photo===null ? 'media' : null,
            };
            $url='https://t.me/anytour/'.$mid;
            $seen[$tv]=compact('tv','mid','group','url','publication','text','button','photo','base','markup','hold')
                +['cid'=>6,'version'=>null,'previous_price'=>$base!==null && $text!==$base];
            $mids[$mid]=$pubs[$publication]=true;
            if ($button!==null) $buttons[$button]=true;
            if ($photo!==null) $photos[$photo]=true;
            ++$counts[$group];
        }
        tg259Need($counts===self::GROUPS && count($photos)===211 && count($buttons)===212,'copy_count');
        return $seen;
    }

    public static function all(): array
    {
        static $rows=null;
        return $rows??=self::decode(file_get_contents(__DIR__.'/telegram-218.json'));
    }
}

function tg218Spec(array $spec): array
{
    $tv=$spec['tv']??null;
    $s=is_int($tv) ? (TelegramCopyRoster::all()[$tv]??null) : null;
    tg259Need($s!==null && $s['hold']===null,'copy_hold');
    foreach ($s as $key=>$v) tg259Need(array_key_exists($key,$spec) && $spec[$key]===$v,'copy_route');
    return $s;
}

/** Preserve native mention entities. Telegram renders them like text_link in /s/. */
function tg218Baseline(array $s, array $seen, array $markup, bool $first): void
{
    $public=tg279Canonical($seen['caption_entities']);
    $pin=$public===[] ? null : hash('sha256',json_encode($public,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
    tg259Need(($seen['buttons'][0]['text']??null)==='✈️ Рассчитать на мои даты'
        && (!$first || hash('sha256',$seen['caption'])===$s['text'])
        && hash('sha256',$seen['photo'])===$s['photo'] && hash('sha256',$seen['buttons'][0]['url'])===$s['button']
        && $pin===$s['markup'] && count($public)===count($markup),'copy_baseline');
    foreach ($markup as $i=>$entity) {
        if (($entity['type']??null)!=='mention') continue;
        $publicEntity=$public[$i];
        $name='@AnyTour_MSK';
        tg259Need(($publicEntity['type']??null)==='text_link' && ($publicEntity['url']??null)==='https://t.me/AnyTour_MSK'
            && $publicEntity['length']===strlen($name)
            && substr(mb_convert_encoding($seen['caption'],'UTF-16LE','UTF-8'),2*$publicEntity['offset'],2*strlen($name))
                ===mb_convert_encoding($name,'UTF-16LE','UTF-8'),'copy_mention');
        $public[$i]['type']='mention';
        unset($public[$i]['url']);
    }
    tg259Need(tg279Canonical($markup)===$public,'copy_markup');
}

/** Match the stable ID of the largest native image selected by the registry adapter.
 * A matching thumbnail among unrelated photos is insufficient. */
function tg218NativePhoto(array $msg, string $media): void
{
    $photos=$msg['photo']??null;
    tg259Need(is_array($photos) && array_is_list($photos) && $photos!==[]
        && empty($msg['media_group_id']) && empty($msg['has_media_spoiler']) && empty($msg['show_caption_above_media'])
        && !isset($msg['text']) && ($msg['entities']??[])===[]
        && is_array($msg['reply_markup']??null) && array_keys($msg['reply_markup'])===['inline_keyboard'],'copy_native');
    foreach (['video','animation','audio','voice','video_note','document','sticker','contact','location','venue',
        'poll','dice','paid_media'] as $field) tg259Need(!array_key_exists($field,$msg),'copy_media');
    $largest=null;
    $max=0;
    foreach ($photos as $item) {
        tg259Need(is_string($item['file_unique_id']??null) && $item['file_unique_id']!==''
            && is_string($item['file_id']??null) && $item['file_id']!==''
            && is_int($item['width']??null) && $item['width']>0
            && is_int($item['height']??null) && $item['height']>0,'copy_size');
        $area=$item['width']*$item['height'];
        if ($area>$max) {
            $largest=$item['file_unique_id'];
            $max=$area;
        }
    }
    tg259Need($largest===$media,'copy_photo');
}

function tg218Provider(array $msg, array $row, string $media): void
{
    tg218NativePhoto($msg,$media);
    $snapshot=json_decode($row['snapshot_json'],true,64,JSON_THROW_ON_ERROR);
    $raw=$snapshot['raw_body']??[];
    tg259Need(($raw['edit_date']??null)===$msg['edit_date'] && is_array($raw['photo']??null),'copy_response');
    if(isset($row['observed_event'])){
        $metadata=$snapshot['metadata']??[];
        tg259Need(tg259NativeEvent($row,$metadata) && $row['observed_event']===$metadata['source_event_id'],'copy_event');
        tg218NativePhoto($raw,$media);
        // Bot-scoped file handles differ. Retain the complete stable photo metadata.
        foreach($raw['photo'] as $k=>$size)unset($raw['photo'][$k]['file_id']);
        foreach($msg['photo'] as $k=>$size)unset($msg['photo'][$k]['file_id']);
    }
    tg259Need(tg279Canonical($raw['photo'])===tg279Canonical($msg['photo']),'copy_response');
}

/** A verified pre-migration journal can only attest its exact pinned original version. */
function tg218Promoted(array $s, array $prior, int $version): void
{
    $fields=['state','platform','hotel','url','version','at','next_hash','new_version'];
    tg259Need($s['previous_price'] && count($prior)===count($fields) && !array_diff($fields,array_keys($prior))
        && $prior['hotel']===$s['tv'] && $prior['next_hash']===$s['text']
        && is_int($prior['version']) && $prior['version']>0 && $prior['version']<$version,'copy_journal');
}

function tg218Public(string $html, array $spec): array
{
    return tgAnyTourPublic($html,$spec,true);
}

function tg218Current(array $spec, array $row, ?array $prior=null): array
{
    return tgAnyTourCurrent($spec,$row,$prior,true);
}

function tg218Plan(array $spec, array $row, array $offer, ?array $prior=null): array
{
    return tgAnyTourPlan($spec,$row,$offer,$prior,true);
}

function tg218Confirm(array $spec, array $plan, array $response, array $row): array
{
    return tgAnyTourConfirm($spec,$plan,$response,$row,true);
}
