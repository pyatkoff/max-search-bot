<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;

require_once __DIR__.'/../integrations/MaxIncomingAdapter.php';
require_once __DIR__.'/../integrations/TelegramIncomingAdapter.php';

$checks = 0;
function nativeVideoCheck(bool $ok, string $label): void
{
    global $checks;
    if (!$ok) throw new RuntimeException($label);
    ++$checks;
}
$forward = ['text'=>'Описание экскурсии', 'markup'=>[['type'=>'link', 'url'=>'https://example.test/clip.mp4']],
    'attachments'=>[['type'=>'video', 'payload'=>['token'=>'test.video']]]];
$max = ['update_type'=>'message_created', 'message'=>['sender'=>['user_id'=>7], 'body'=>['mid'=>'mid.demo', 'text'=>'Есть похожее?'],
    'link'=>['type'=>'forward', 'message'=>$forward]]];
$incoming = MaxIncomingAdapter::fromUpdate($max);
nativeVideoCheck(($incoming['linked_message']['text'] ?? '') === $forward['text'], 'MAX forward caption survives normalization');
$document = ['message'=>['message_id'=>7,'from'=>['id'=>5], 'caption'=>'Отель',
    'document'=>['file_id'=>'test_tg_doc','mime_type'=>'video/mp4','file_size'=>64,'file_name'=>'Тур'],
    'caption_entities'=>[['type'=>'text_link','url'=>'https://example.test/tg.mp4']]]];
$telegram = TelegramIncomingAdapter::fromUpdate($document);
nativeVideoCheck(($telegram['attachments'][0]['mime_type'] ?? '') === 'video/mp4', 'Telegram document video MIME survives normalization');

require_once __DIR__.'/../services/TouristVideoAttachment.php';

$native = TouristVideoAttachment::find($incoming);
nativeVideoCheck(count($native)===1 && $native[0]['token']==='test.video', 'MAX forward token');
nativeVideoCheck(str_contains(TouristVideoAttachment::linkText($incoming), 'https://example.test/clip.mp4'), 'MAX forwarded markup');
nativeVideoCheck(str_contains(TouristVideoAttachment::linkText($telegram), 'https://example.test/tg.mp4'), 'Telegram caption link');
nativeVideoCheck(str_contains(TouristVideoAttachment::linkText(['platform'=>'telegram','video_links'=>['https://example.test/saved.mp4']]), 'https://example.test/saved.mp4'), 'Saved video links');
$max['message']['link']['type']='reply';
$reply = MaxIncomingAdapter::fromUpdate($max);
nativeVideoCheck(!TouristVideoAttachment::find($reply) && !str_contains(TouristVideoAttachment::linkText($reply),'clip.mp4'), 'MAX quoted video is not a new video');
$max['message']['body']['attachments']=$forward['attachments'];
nativeVideoCheck(count(TouristVideoAttachment::find(MaxIncomingAdapter::fromUpdate($max)))===1, 'MAX reply with own video');
$max['message']['body']['attachments']=[['type'=>'file','name'=>'tour.mov','mime_type'=>'video/quicktime','payload'=>['token'=>'test.doc']]];
$maxDoc=TouristVideoAttachment::find(MaxIncomingAdapter::fromUpdate($max));
nativeVideoCheck(count($maxDoc)===1, 'MAX attached document');
$tg=TouristVideoAttachment::find($telegram);
nativeVideoCheck(count($tg)===1 && $tg[0]['telegram_file_id']==='test_tg_doc', 'Telegram native document');
foreach (['video','video_note','animation'] as $type) {
    $msg=['message'=>['message_id'=>8,'from'=>['id'=>1],$type=>['file_id'=>'test_tg_file'],'forward_origin'=>['type'=>'user']]];
    if ($type==='animation') $msg['message']['document']=['file_id'=>'test_tg_doc'];
    $files=TouristVideoAttachment::find(TelegramIncomingAdapter::fromUpdate($msg));
    nativeVideoCheck(count($files)===1 && $files[0]['telegram_file_id']==='test_tg_file', 'Telegram '.$type);
}
$sticker=TelegramIncomingAdapter::fromUpdate(['message'=>['from'=>['id'=>3],'sticker'=>['file_id'=>'sticker','is_video'=>true]]]);
nativeVideoCheck(!TouristVideoAttachment::find($sticker), 'Do not interpret stickers as tourist videos');
nativeVideoCheck(!TouristVideoAttachment::find(['type'=>'callback']+$incoming), 'No callback processing');
nativeVideoCheck(!TouristVideoAttachment::find(['platform'=>'telegram']+$incoming), 'No cross-channel references');
nativeVideoCheck(!TouristVideoAttachment::find(['platform'=>'max','attachments'=>[['provider'=>'max','type'=>'file','name'=>'doc.mp4','mime_type'=>'application/pdf','token'=>'a']]]), 'PDF is not a video');
nativeVideoCheck(!TouristVideoAttachment::find(['project_key'=>'other']+$incoming), 'No adjacent project');

define('TELEGRAM_BOT_TOKEN','dummy:test-only');
ProjectConfig::resetForTests(['id'=>'anytour']);
$video = hex2bin('000000206674797069736f6d0000020069736f6d69736f32617663316d703431').str_repeat("\0",32);
$downloads=[];
$fake=[
    'telegram'=>static function (string $url, ?array $payload, int $limit) use ($video,&$downloads) {
        $downloads[] = $payload===null?'file':'info';
        $stream=fopen('php://temp','w+b');
        fwrite($stream,$payload===null ? $video : json_encode(['ok'=>true,'result'=>['file_path'=>'videos/clip.mp4']]));
        rewind($stream);
        return $stream;
    },
    'video'=>static fn(string $token)=>['thumbnail'=>['url'=>'https://example.test/poster.jpg'],
        'urls'=>['mp4_720'=>'https://cdn.mycdn.me/large.mp4','mp4_480'=>'https://cdn.mycdn.me/normal.mp4','hls'=>'https://example.test/live.m3u8']],
    'message'=>static fn(string $mid)=>['body'=>['mid'=>$mid, 'attachments'=>[
        ['type'=>'file','payload'=>['token'=>'unrelated','url'=>'https://cdn.mycdn.me/bad.mp4']],
        ['type'=>'file','payload'=>['token'=>'test.doc','url'=>'https://cdn.mycdn.me/doc.mov']],
    ]]],
    'download'=>static function (string $url, int $limit, float $deadline) use (&$downloads,$video) {
        $downloads[]=$url;
        return $video;
    },
];
$until = microtime(true)+5;
nativeVideoCheck(TouristVideoAttachment::fetch($tg[0],64,$until,$fake)===$video && $downloads===['info','file'], 'Telegram uses getFile then bounded media open');
$downloads=[];
nativeVideoCheck(TouristVideoAttachment::fetch($native[0],64,$until,$fake)===$video && $downloads===['https://cdn.mycdn.me/normal.mp4'], 'MAX token resolves an MP4 only');
$downloads=[];
nativeVideoCheck(TouristVideoAttachment::fetch($maxDoc[0],64,$until,$fake)===$video && $downloads===['https://cdn.mycdn.me/doc.mov'], 'MAX file refresh binds token');
$downloads=[];
nativeVideoCheck(TouristVideoAttachment::fetch($tg[0],63,$until,$fake)===null && !$downloads, 'Known oversize before transport');
nativeVideoCheck(TouristVideoAttachment::fetch($native[0],63,$until,$fake)===null, 'Provider bytes bounded even when size unknown');
$downloads=[];
nativeVideoCheck(TouristVideoAttachment::fetch($native[0],64,microtime(true)-1,$fake)===null && !$downloads, 'Expired deadline');
nativeVideoCheck(TouristVideoAttachment::fetch(['provider'=>'max','type'=>'video','url'=>'https://example.test/bad.mp4'],64,$until,$fake)===null && !$downloads, 'No arbitrary direct host');
nativeVideoCheck(TouristVideoAttachment::fetch(['provider'=>'max','type'=>'video','token'=>'..'],64,$until,$fake)===null && !$downloads, 'No provider path traversal');
nativeVideoCheck(TouristVideoAttachment::fetch(['provider'=>'max','type'=>'video','url'=>'https://mycdn.me.example.org/clip.mp4'],64,$until,$fake)===null && !$downloads, 'No lookalike domains');
nativeVideoCheck(TouristVideoAttachment::fetch($maxDoc[0],64,$until,['message'=>static fn()=>['body'=>['mid'=>'wrong','attachments'=>[
    ['type'=>'file','payload'=>['token'=>'test.doc','url'=>'https://cdn.mycdn.me/doc.mov']],
]]]]+$fake)===null && !$downloads, 'No cross-message recovery');
nativeVideoCheck(TouristVideoAttachment::fetch($native[0],64,$until,['download'=>static fn()=>'<html>access denied</html>']+$fake)===null, 'No nonvideo fallback');
ProjectConfig::resetForTests(['id'=>'other']);
nativeVideoCheck(TouristVideoAttachment::fetch($tg[0],64,$until,$fake)===null && !$downloads, 'No adjacent project transport');
echo "PASS $checks native video checks\n";
