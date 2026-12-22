<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit;
require_once dirname(__DIR__).'/services/TouristVideoSites.php';

// Synthetic player responses only. This parser has no transport or JavaScript runtime.
function checkSite(string $case, string $page, string $html, ?string $expected): void
{
    if (TouristVideoSites::extract($page, $html, 1048576) !== $expected) {
        throw new RuntimeException("Video page regression: $case");
    }
}
function playerScript(array $data, string $prefix = '', string $suffix = ''): string
{
    return '<script type="application/json">'.$prefix.json_encode($data, JSON_THROW_ON_ERROR).$suffix.'</script>';
}

$short = 'https://www.youtube.com/shorts/synthetic01';
$youtube = 'https://test.googlevideo.com/videoplayback?x=1&y=2';
$format = ['mimeType'=>'video/mp4; codecs="avc1.42001E, mp4a.40.2"', 'url'=>$youtube];
$player = ['playabilityStatus'=>['status'=>'OK'], 'videoDetails'=>['videoId'=>'synthetic01'], 'streamingData'=>[
    'formats'=>[
        ['url'=>'https://test.googlevideo.com/too-big', 'contentLength'=>'1048577'] + $format,
        ['url'=>'https://test.googlevideo.com/silent', 'mimeType'=>'video/webm; codecs="vp9"'],
        ['url'=>'https://test.googlevideo.com/cipher', 'signatureCipher'=>'opaque'] + $format,
        $format
    ],
    'adaptiveFormats'=>[$format]
]];
$html = playerScript($player, 'var ytInitialPlayerResponse = ', '; var after = {};');
checkSite('Shorts chooses muxed below budget', $short, $html, $youtube);
checkSite('watch ID', 'https://youtube.com/watch?v=synthetic01&t=2', $html, $youtube);
checkSite('embedded YouTube', 'https://www.youtube-nocookie.com/embed/synthetic01', $html, $youtube);
checkSite('related player not requested', 'https://youtu.be/synthetic02', $html, null);
checkSite('spoof host', 'https://youtube.com.example/shorts/synthetic01', $html, null);
checkSite('oversize page', $short, str_repeat(' ', 2097153).$html, null);
$player['playabilityStatus']['status'] = 'LOGIN_REQUIRED';
checkSite('private player', $short, playerScript($player), null);
unset($player['playabilityStatus'], $player['streamingData']['formats']);
checkSite('DASH tracks alone do not count as a video', $short, playerScript($player), null);

$vk = 'https://test.vkuservideo.net/v.mp4';
$player = ['params'=>[['oid'=>-42,'vid'=>19,'url360'=>$vk, 'url720'=>'https://test.vkuservideo.net/large.mp4']]];
$html = playerScript($player, 'window.playerParams = ', ';');
checkSite('VK Clip', 'https://vk.com/clip-42_19', $html, $vk);
checkSite('VK embedded', 'https://vk.com/video_ext.php?id=19&oid=-42', $html, $vk);
checkSite('VK embedded wrong owner', 'https://vk.com/video_ext.php?id=19&oid=42', $html, null);
checkSite('VK Video z parameter', 'https://vkvideo.ru/?z=video-42_19%2Fmore', $html, $vk);
checkSite('VK wrong owner', 'https://vkvideo.ru/video42_19', $html, null);

$tiktok = 'https://test.tiktokcdn.com/video/?a=b';
$page = 'https://www.tiktok.com/@demo/video/123456789';
$item = ['id'=>'123456789','video'=>['playAddr'=>$tiktok]];
checkSite('TikTok hydration', $page, playerScript(['__DEFAULT_SCOPE__'=>['webapp.video-detail'=>[
    'itemInfo'=>['itemStruct'=>$item]]]]), $tiktok);
checkSite('TikTok wrong target after redirect', $page.'0', playerScript($item), null);

$instagram = 'https://test.cdninstagram.com/clip.mp4';
$page = 'https://www.instagram.com/reel/demo01/';
$media = ['shortcode'=>'demo01', 'video_url'=>$instagram];
checkSite('Reel', $page, playerScript(['data'=>['xdt_shortcode_media'=>$media]]), $instagram);
checkSite('Reel versions', $page, playerScript(['code'=>'demo01', 'video_versions'=>[['url'=>$instagram]]]), $instagram);
foreach (['http://test.cdninstagram.com/v.mp4','https://test.cdninstagram.com.invalid/v.mp4',
    'https://test.cdninstagram.com:9000/v.mp4', 'https://example@test.cdninstagram.com/v.mp4',
    'https://localhost/v.mp4', 'https://test.cdninstagram.com/x.m4s?x=1','https://test.cdninstagram.com/x.mpd'] as $url) {
    checkSite('reject unsafe or split source', $page, playerScript(['video_url'=>$url] + $media), null);
}
checkSite('no matching script', $page, json_encode($media), null);
checkSite('no script execution', $page, '<script>evil('.json_encode($media).')</script>', null);
checkSite('malformed field types', $page, playerScript(['shortcode'=>['demo01'], 'video_url'=>[]]), null);

$id = str_repeat('a',32);
$page = 'https://rutube.ru/video/'.$id.'/';
$rutube = 'https://test.rtbcdn.ru/clip.mp4';
checkSite('Rutube structured progressive', $page, playerScript(['@type'=>'VideoObject','url'=>$page,
    'contentUrl'=>$rutube]), $rutube);
checkSite('Rutube unbound pre-roll', $page, playerScript(['@type'=>'VideoObject','contentUrl'=>$rutube]), null);
checkSite('Rutube playlist only', $page, playerScript(['video_id'=>$id,'video_balancer'=>[
    'm3u8'=>'https://test.rtbcdn.ru/master.m3u8']]), 'https://test.rtbcdn.ru/master.m3u8');

echo "PASS tourist video player extraction\n";
