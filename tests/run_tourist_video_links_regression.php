<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit;
require_once __DIR__.'/../services/TouristVideoLinks.php';

function videoLinkCheck(bool $ok, string $test): void
{
    if (!$ok) throw new RuntimeException($test);
}

$direct = 'https://media.example.org/room.MP4?signature=abc%2F123';
$vk = 'https://vkvideo.ru/clip-12_34';
$pages = [$vk, 'https://vk.com/video-12_34', 'https://rutube.ru/video/abcd/',
    'https://youtu.be/synthetic01', 'https://www.youtube.com/shorts/synthetic01',
    'https://www.instagram.com/reel/xyz/', 'https://vm.tiktok.com/xyz/',
    'https://www.tiktok.com/@travel/video/1234', 'https://telesco.pe/demo_channel/1234'];
$links = TouristVideoLinks::find('Смотрите «'.$direct.'». ' . implode(' ', $pages).' '.$vk.'!');
videoLinkCheck($links === [$direct,...$pages], 'supported video pages and signed direct file, deduplicated');
$tgPost = 'https://t.me/demo_channel/1234?embed=1&mode=tme';
$maxPost = 'https://max.ru/demo_channel/AaE-mekYJW0';
$unconfirmed = [];
videoLinkCheck(TouristVideoLinks::find('https://t.me/demo_channel/1234',$unconfirmed) === [$tgPost]
    && $unconfirmed === [$tgPost], 'bare Telegram post is a candidate, not proof of video');
videoLinkCheck(TouristVideoLinks::find($maxPost,$unconfirmed) === [$maxPost]
    && $unconfirmed === [$maxPost], 'bare MAX post is a candidate, not proof of video');
videoLinkCheck(TouristVideoLinks::find('Вот видео https://t.me/demo_channel/1234?single '.$maxPost,$unconfirmed)
    === [$tgPost,$maxPost] && !$unconfirmed,'explicit public video posts');
videoLinkCheck(TouristVideoLinks::find("Смотрите https://t.me/s/Demo_Channel/1234?single\n".$direct."\n"
    .$maxPost.'?utm_source=video '.$tgPost,$unconfirmed) === [$tgPost,$direct,$maxPost]
    && $unconfirmed === [$tgPost,$maxPost], 'deduplicate, strip tracking, never use video keywords from URLs');
require_once __DIR__.'/../services/TouristVideoAttachment.php';
foreach (['telegram','max'] as $platform) {
    $tg = $platform === 'telegram';
    $entity = ['type'=>$tg?'text_link':'link','url'=>$tg?$maxPost:$tgPost];
    $message = $tg?['entities'=>[$entity]]:['body'=>['markup'=>[$entity]]];
    $hidden = TouristVideoAttachment::linkText(['platform'=>$platform,'text'=>'Посмотрите','raw'=>['message'=>$message]]);
    videoLinkCheck(TouristVideoLinks::find($hidden,$unconfirmed) === [$entity['url']]
        && $unconfirmed === [$entity['url']], 'hidden post URL without a video keyword in '.$platform);
}
videoLinkCheck(TouristVideoLinks::find('Вот ролик https://t.me/c/12345/1 https://t.me/+aaa https://max.ru/c/-1/AaE-mekYJW0')===[],'never private posts or invitations');
foreach (['https://t.me/joinchat/123456789','https://t.me/fixture_bot/1234','https://t.me/s/addstickers/12345',
    'https://t.me/demo_channel/1234?startapp=secret','https://t.me/demo_channel/1234?comment=56',
    'https://max.ru/join/AaE-mekYJW0','https://max.ru/fixture_bot/AaE-mekYJW0',
    'https://max.ru/demo_channel/AaE-mekYJW0?start=secret','https://max.ru/demo_channel/AaE-mekYJW0/other'] as $invalidPost) {
    videoLinkCheck(!TouristVideoLinks::find($invalidPost,$unconfirmed) && !$unconfirmed
        && !TouristVideoLinks::find('Вот видео '.$invalidPost), 'exclude service routes, threads, apps and bot deep links');
}
videoLinkCheck(TouristVideoLinks::find('https://travel.example.org/tours?v=room.mp4 https://vk.com/wall-1_2 '
    .'https://youtube.com/about https://t.me/album https://fakevk.com/video-1_2') === [], 'ordinary pages ignored');

// Stub the DNS and the wire only. Exercise the production cURL options, header and body callbacks.
$mp4 = "\x00\x00\x00\x18ftypisom".str_repeat("\x00", 32);
$webm = "\x1a\x45\xdf\xa3".str_repeat("\x00", 32);
$end = microtime(true) + 10;
$public = static fn(string $host): array => ['93.184.216.34'];
$requests = [];
$responses = [];
$send = static function (string $url, array $options) use (&$requests, &$responses): int {
    $requests[] = [$url,$options[CURLOPT_RESOLVE]];
    videoLinkCheck($options[CURLOPT_PROXY] === '' && $options[CURLOPT_FOLLOWLOCATION] === false
        && $options[CURLOPT_PROTOCOLS] === CURLPROTO_HTTPS && $options[CURLOPT_SSL_VERIFYPEER] === true
        && $options[CURLOPT_SSL_VERIFYHOST] === 2 && $options[CURLOPT_TIMEOUT_MS] > 0
        && $options[CURLOPT_TIMEOUT_MS] <= 10000, 'HTTPS only, no ambient proxy, no automatic redirects');
    videoLinkCheck(!isset($options[CURLOPT_COOKIE]) && !isset($options[CURLOPT_USERPWD]) &&
        !preg_grep('/cookie|authorization|referer/i',$options[CURLOPT_HTTPHEADER] ?? []), 'no forwarded credentials');
    if (!$responses) return 0;
    [$status,$headers,$body] = array_shift($responses);
    foreach (["HTTP/1.1 $status",...$headers,''] as $header) {
        $line = $header."\r\n";
        if ($options[CURLOPT_HEADERFUNCTION](null,$line) !== strlen($line)) return 0;
    }
    foreach (str_split($body, 20) as $chunk) {
        if ($options[CURLOPT_WRITEFUNCTION](null,$chunk) !== strlen($chunk)) return 0;
    }
    return $status;
};
$bad = ['http://cdn.example.org/x.mp4','file:///etc/passwd','https://foo@cdn.example.org/x.mp4',
    'https://127.0.0.1/x.mp4','https://2130706433/x.mp4','https://[::1]/x.mp4','https://host.local/x.mp4',
    'https://cdn.example.org:8080/x.mp4', 'https://cdn.example.org\@internal/x.mp4',
    "https://cdn.example.org/\nfoo.mp4", 'https://ex%61mple.org/x.mp4'];
foreach ($bad as $url) TouristVideoLinks::download($url,100,$end,$public,$send);
foreach (['127.0.0.1','169.254.169.254','10.1.1.1','100.100.100.200','192.0.2.1','198.18.1.1',
    '192.88.99.5','224.1.2.3','::1','::ffff:127.0.0.1','fc00::1','fe80::1','64:ff9b::a00:1','2002::1',
    '2001:db8::1','3fff::1','ff00::1'] as $ip) {
    TouristVideoLinks::fetch($direct,100,$end,static fn() => ['93.184.216.34',$ip],$send);
}
TouristVideoLinks::fetch($direct,100,$end,static fn() => [],$send);
TouristVideoLinks::fetch($direct,100,microtime(true)-1,$public,$send);
TouristVideoLinks::fetch('https://www.example.org/x.jpg',100,$end,$public,$send);
videoLinkCheck(!$requests, 'unsafe syntax, mixed DNS, expired deadline and ordinary links have no HTTP traffic');

foreach ([$tgPost,$maxPost] as $post) {
    $requests = [];
    $responses = [[200,['Content-Type: text/html'],'<p>Только текст</p><img src="/poster.jpg">']];
    videoLinkCheck(TouristVideoLinks::fetch($post,1024,$end,$public,$send) === null && count($requests) === 1,
        'public text or photo post never becomes video');
    $requests = [];
    $responses = [[200,['Content-Type: text/html'],'<video src="https://cdn.example.org/public.mp4"></video>'],[200,[],$mp4]];
    videoLinkCheck(TouristVideoLinks::fetch($post,1024,$end,$public,$send) === $mp4 && count($requests) === 2,
        'public post with a video follows its media URL');
}
$requests = [];
$responses = [[200,['Content-Type: application/octet-stream'],$mp4]];
videoLinkCheck(TouristVideoLinks::fetch($direct,strlen($mp4),$end,$public,$send) === $mp4
    && $requests === [[$direct,['media.example.org:443:93.184.216.34']]], 'direct file, pinned DNS');
$responses = [[200,['Content-Type: video/webm'],$webm]];
videoLinkCheck(TouristVideoLinks::download('https://cdn.example.org/opaque',100,$end,
    static fn() => ['2606:4700:4700::1111'],$send) === $webm &&
    end($requests)[1] === ['cdn.example.org:443:[2606:4700:4700::1111]'], 'pinned IPv6 and opaque CDN path');
foreach ([[200,[],$mp4.'x'],[206,[],$mp4],[200,['Content-Type: video/mp4'],'M3U8'],[403,[],$mp4],
    [200,['X-Too-Big: '.str_repeat('a',65536)],$mp4],[200,['Content-Type: text/html'],'<h1>video</h1>']] as $response) {
    $responses = [$response];
    videoLinkCheck(TouristVideoLinks::fetch($direct,strlen($mp4),$end,$public,$send) === null,
        'excess data, partial transfers, forged media, oversized headers and HTTP errors rejected');
}
foreach ([
    ['<meta content="https://cdn.example.org/file?a=1&amp;b=2" property="og:video:secure_url">','https://cdn.example.org/file?a=1&b=2'],
    ['<video><source src="//cdn.example.org/file.webm"></video>','https://cdn.example.org/file.webm'],
    ['<video src="/one.mp4"></video>','https://vkvideo.ru/one.mp4'],
    ['<meta name="twitter:player:stream" content="clip.mp4">','https://vkvideo.ru/clip.mp4'],
] as [$markup,$expected]) {
    $responses = [[302,['Location: /video-12_34'],''],[200,['Content-Type: text/html; charset=UTF-8'],$markup],
        [200,['Content-Type: video/mp4'],$mp4]];
    videoLinkCheck(TouristVideoLinks::fetch($vk,1024,$end,$public,$send) === $mp4
        && end($requests)[0] === $expected, 'video metadata extracted after relative redirect');
}
$responses = [[200,['Content-Type: text/html'],'<meta property="og:video" content="https://private.example.org/x.mp4">']];
$requests = [];
$mixed = static fn(string $host) => $host === 'vkvideo.ru' ? ['93.184.216.34'] : ['10.0.0.1'];
TouristVideoLinks::fetch($vk,1024,$end,$mixed,$send);
videoLinkCheck(count($requests) === 1,'metadata targets must pass DNS policy');
$requests = [];
$responses = [[200,['Content-Type: text/html'],'<video src="/one.mp4"></video><video src="/two.mp4"></video>']];
TouristVideoLinks::fetch($vk,1024,$end,$public,$send);
videoLinkCheck(count($requests) === 1,'ambiguous collection cannot identify a video');
$requests = [];
$responses = [[200,['Content-Type: text/html'],'<div class="pre-roll"><video src="/other.mp4"></video></div>']];
TouristVideoLinks::fetch($vk,1024,$end,$public,$send);
videoLinkCheck(count($requests) === 1,'pre-roll is not the requested video');
$requests = [];
$responses = [[302,['Location: http://cdn.example.org/file.mp4'],'']];
TouristVideoLinks::fetch($vk,1024,$end,$public,$send);
videoLinkCheck(count($requests) === 1,'redirect cannot downgrade HTTPS');
$requests = [];
$responses = [[200,['Content-Type: text/html'],'<meta property="og:video" content="/one.mp4">']];
TouristVideoLinks::download($vk,1024,$end,$public,$send);
videoLinkCheck(count($requests) === 1,'CDN attachment cannot trigger HTML parsing');
$requests = [];
$player = ['params'=>[['oid'=>-12,'vid'=>34,'url360'=>'https://test.vkuservideo.net/v.mp4']]];
$markup = '<meta property="og:video" content="/unrelated.mp4"><script type="application/json">'
    .json_encode($player,JSON_THROW_ON_ERROR).'</script>';
$responses = [[200,['Content-Type: text/html'],$markup],[200,['Content-Type: video/mp4'],$mp4]];
videoLinkCheck(TouristVideoLinks::fetch($vk,1024,$end,$public,$send) === $mp4 &&
    end($requests)[0] === 'https://test.vkuservideo.net/v.mp4', 'player by exact ID wins before generic metadata');
$short = 'https://www.youtube.com/shorts/synthetic01';
foreach ([
    [$short,'<link rel="canonical" href="https://youtu.be/synthetic02">'],
    [$short,'<meta property="og:url" content="/watch?v=synthetic02">'],
    [$short,'<script>var ytInitialPlayerResponse = {"videoDetails":{"videoId":"synthetic02"}};</script>'],
    [$short,'<script>window["ytInitialPlayerResponse"] = {"videoDetails":{"videoId":"synthetic02"}};start();</script>'],
    [$vk,'<script>window.playerParams = {"params":[{"oid":-13,"vid":34}]};</script>'],
    [$vk,'<link href="https://vk.com/video-12_35" rel="canonical">'.$markup],
    ['https://vimeo.com/12345','<link rel="canonical" href="https://vimeo.com/54321">'],
    ['https://www.instagram.com/reel/demo01/','<script>{"data":{"xdt_shortcode_media":{"shortcode":"demo02"}}}</script>'],
    ['https://www.tiktok.com/@demo/video/123456789','<script>{"itemStruct":{"id":"123456788"}}</script>'],
    ['https://rutube.ru/video/abcdef/','<script>{"video_id":"abcdef1","video_balancer":{}}</script>'],
] as [$requested, $conflict]) {
    $requests = [];
    $responses = [[200,['Content-Type: text/html'],$conflict.'<video src="/other.mp4"></video>'],[200,[],$mp4]];
    videoLinkCheck(TouristVideoLinks::fetch($requested,1024,$end,$public,$send) === null && count($requests) === 1,
        'conflicting page or main player identity blocks unrelated video');
}
foreach ([[$short,'https://youtu.be/synthetic02'],[$short,$vk],[$vk,'/video-12_35'],
    [$tgPost,'/joinchat/123456789'],[$maxPost,'/join/AaE-mekYJW0'],[$tgPost,'/demo_channel/1235'],
    [$maxPost,'/demo_channel/AaE-mekYJW0?startapp=secret']] as [$requested,$other]) {
    $requests = [];
    $responses = [[302,['Location: '.$other],''],[200,[],$mp4]];
    videoLinkCheck(TouristVideoLinks::fetch($requested,1024,$end,$public,$send) === null && count($requests) === 1,
        'redirect cannot silently change the requested clip');
}
$requests = [];
$responses = [[302,['Location: https://youtube.com/watch?v=synthetic01'],''],[200,['Content-Type: text/html'],
    '<link rel="canonical" href="/watch?v=synthetic01"><meta property="og:url" content="https://youtu.be/synthetic01">'
    .'<script>var ytInitialPlayerResponse = {"videoDetails":{"videoId":"synthetic01"}};</script>'
    .'<video src="https://test.googlevideo.com/movie.mp4"></video>'],[200,[],$mp4]];
videoLinkCheck(TouristVideoLinks::fetch($short,1024,$end,$public,$send) === $mp4 && count($requests) === 3,
    'matching aliases and metadata remain usable');
$requests = [];
$responses = [[302,['Location: https://www.tiktok.com/@demo/video/123456789'],''],
    [302,['Location: /@demo/video/123456780'],''],[200,[],$mp4]];
videoLinkCheck(TouristVideoLinks::fetch('https://vm.tiktok.com/test/',1024,$end,$public,$send) === null
    && count($requests) === 2, 'short URL pins the first resolved identity');
$requests = [];
$responses = [[200,['Content-Type: text/html'],'<meta property="og:video" content="https://youtu.be/synthetic02">'],
    [200,[],$mp4]];
videoLinkCheck(TouristVideoLinks::fetch($short,1024,$end,$public,$send) === null && count($requests) === 1,
    'a video page selected as a source also has to match');
$responses = [[302,['Location: /next'],'']];
$requests = [];
$dnsCalls = 0;
$rebound = static function () use (&$dnsCalls): array {return ++$dnsCalls === 1 ? ['93.184.216.34'] : ['127.0.0.1'];};
TouristVideoLinks::fetch($vk,1024,$end,$rebound,$send);
videoLinkCheck(count($requests) === 1 && $dnsCalls === 2,'revalidate even same-origin redirect DNS');
$requests = [];
$responses = array_fill(0,12,[302,['Location: '.$direct],'']);
TouristVideoLinks::fetch($direct,1024,$end,$public,$send);
videoLinkCheck(count($requests) <= 5, 'bounded redirect chain');

$hls = 'https://media.example.org/hotel/index.m3u8?token=test';
videoLinkCheck(TouristVideoLinks::find('Ролик '.$hls) === [$hls], 'HLS link recognized');
$master = "#EXTM3U\n#EXT-X-STREAM-INF:BANDWIDTH=2000000\nlarge.m3u8\n"
    ."#EXT-X-STREAM-INF:BANDWIDTH=32000,CODECS=\"mp4a.40.2\"\naudio.m3u8\n"
    ."#EXT-X-STREAM-INF:BANDWIDTH=500000,CODECS=\"avc1.42E01E,mp4a.40.2\"\nsmall.m3u8\n";
$part = "#EXTINF:3.000000,\n";
$vod = "#EXTM3U\n#EXT-X-VERSION:3\n#EXT-X-PLAYLIST-TYPE:VOD\n#EXT-X-TARGETDURATION:3\n#EXT-X-MEDIA-SEQUENCE:0\n"
    .$part."a.ts\n".$part."b.ts\n#EXT-X-ENDLIST\n";
$ts = str_repeat("\x47\x40\x00\x10".str_repeat("\x00",184),3);
$tail = substr($ts,0,-1)."\x01";
$requests = [];
$responses = [[200,['Content-Type: text/html'],'<video src="'.$hls.'"></video>'],[200,[],$master],
    [302,['Location: https://cdn.example.org/hls/final.m3u8'],''],[200,[],$vod],[200,[],$ts],[200,[],$tail]];
videoLinkCheck(TouristVideoLinks::fetch($vk,4096,$end,$public,$send) === $ts.$tail
    && $requests[2][0] === 'https://media.example.org/hotel/small.m3u8'
    && $requests[4][0] === 'https://cdn.example.org/hls/a.ts'
    && $requests[5][1] === ['cdn.example.org:443:93.184.216.34'], 'page, master, relative segments after redirect, ordered TS');
foreach (['KEY:METHOD=AES-128,URI="/key"','SESSION-KEY:METHOD=SAMPLE-AES','BYTERANGE:300@0',
    'MEDIA:TYPE=AUDIO,URI="track"','MAP:URI="init.mp4"','DISCONTINUITY','PLAYLIST-TYPE:EVENT'] as $tag) {
    $requests = [];
    $responses = [[200,[],str_replace('#EXT-X-VERSION:3','#EXT-X-'.$tag,$vod)]];
    videoLinkCheck(TouristVideoLinks::fetch($hls,4096,$end,$public,$send) === null && count($requests) === 1,
        'unsupported HLS tags never cause a follow-up');
}
foreach ([str_replace('#EXT-X-ENDLIST','',$vod),str_replace('3.000000','90.000001',$vod),
    str_replace('BANDWIDTH=500000','BANDWIDTH=500000,AUDIO="audio"',$master),
    "#EXTM3U\n".str_repeat($part."a.ts\n",13)."#EXT-X-ENDLIST\n"] as $invalid) {
    $requests = [];
    $responses = [[200,[],$invalid]];
    videoLinkCheck(TouristVideoLinks::fetch($hls,4096,$end,$public,$send) === null && count($requests) === 1,
        'incomplete, excessive or split HLS rejected before fetching any segment');
}
foreach ([$ts.'x',substr_replace($ts,"\x90",3,1),$mp4,$vod] as $broken) {
    $responses = [[200,[],$vod],[200,[],$ts],[200,[],$broken]];
    videoLinkCheck(TouristVideoLinks::fetch($hls,4096,$end,$public,$send) === null, 'never emit partial TS');
}
$responses = [[200,[],$vod],[200,[],$ts],[200,[],$tail]];
videoLinkCheck(TouristVideoLinks::fetch($hls,strlen($ts.$tail)-1,$end,$public,$send) === null, 'aggregate TS limit');
$requests = [];
$dnsCalls = 0;
$responses = [[200,[],$vod],[200,[],$ts]];
videoLinkCheck(TouristVideoLinks::fetch($hls,4096,$end,$rebound,$send) === null && count($requests) === 1
    && $dnsCalls === 2, 'HLS segment requires independent public DNS');
$requests = [];
$responses = [[200,[],$master],[200,[],$master]];
videoLinkCheck(TouristVideoLinks::fetch($hls,4096,$end,$public,$send) === null && count($requests) === 2,
    'master cannot recurse');
$requests = [];
$responses = [[200,[],$vod],[200,[],$ts],[200,[],$tail]];
$caps = [];
$meter = static function(string $url, array $opts) use ($send,&$caps): int {
    $caps[] = $opts[CURLOPT_MAXFILESIZE];
    return $send($url,$opts);
};
videoLinkCheck(TouristVideoLinks::fetch($hls,16777216,$end,$public,$meter) === $ts.$tail
    && $caps === [65536,16777216-strlen($vod),16777216-strlen($vod.$ts)], 'wire budget counts playlists and previous segments');
echo "Tourist video links regression passed\n";
