<?php
declare(strict_types=1);

require_once __DIR__.'/ManagerDraftMaterialBudget.php';
require_once __DIR__.'/TouristVideoDecoder.php';
require_once __DIR__.'/TouristVideoHls.php';
require_once __DIR__.'/TouristVideoSites.php';

/** Anonymous HTTPS reads in the video worker. Never hand a remote URL to the decoder. */
final class TouristVideoLinks
{
    private const PAGE_BYTES = 2097152;
    private const MAX_REDIRECTS = 3;

    /**
     * @param list<string>|null $unconfirmedPosts Public posts without an explicit video hint.
     * @return list<string> Direct videos, recognized video pages and public post candidates.
     */
    public static function find(string $text, ?array &$unconfirmedPosts = null): array
    {
        preg_match_all('~(?<![\pL\pN:/])https://[^\s<>"\'«»“”]+~iu', mb_strcut($text,0,65536,'UTF-8'), $matches);
        $urls = $unconfirmedPosts = [];
        $caption=preg_replace('~https?://\S+~iu',' ',mb_strcut($text,0,65536,'UTF-8'))??'';
        $postVideo=preg_match('/\b(?:видео(?:ролик[аеу]?)?|ролик[аеу]?|клип[аеу]?|video)\b/iu',$caption);
        foreach ($matches[0] ?? [] as $match) {
            $url = rtrim(explode('#',$match,2)[0], '.,!?;:)]}');
            if(self::postHost(self::host($url))){
                $identity=TouristVideoSites::identity($url);
                if(!$identity)continue;
                // Public post only. Do not fetch a private invite, arbitrary bot deep link or tracking query.
                $url=$identity[0]==='telegram'?'https://t.me/'.$identity[1].'?embed=1&mode=tme':'https://max.ru/'.$identity[1];
                if (!$postVideo && !isset($urls[$url])) $unconfirmedPosts[] = $url;
                $urls[$url] = true;
                continue;
            }
            if (self::candidate($url)) $urls[$url] = true;
        }
        return array_keys($urls);
    }

    public static function fetch(string $url, int $maxBytes, float $deadline,
        ?callable $resolver = null, ?callable $transport = null): ?string
    {
        if (!self::candidate($url)) return null;
        return self::read($url,$maxBytes,$deadline,true,$resolver,$transport);
    }

    /** Opaque paths from a provider CDN. Do not follow links in any returned document. */
    public static function download(string $url, int $maxBytes, float $deadline,
        ?callable $resolver = null, ?callable $transport = null): ?string
    {
        return self::read($url,$maxBytes,$deadline,false,$resolver,$transport);
    }

    private static function candidate(string $url): bool
    {
        $host = self::host($url);
        if ($host === null) return false;
        if (self::postHost($host)) return TouristVideoSites::identity($url) !== null;
        $path = (string)parse_url($url, PHP_URL_PATH);
        return (bool)preg_match('~\.(?:mp4|mov|webm|m4v|mkv|m3u8)\z~iD',$path) || self::page($host,$url);
    }

    private static function postHost(?string $host): bool
    {
        return $host !== null && preg_match('/\A(?:(?:www|m)\.)?(?:t\.me|max\.ru)\z/D', $host) === 1;
    }

    private static function page(string $host, string $url): bool
    {
        $path = (string)parse_url($url,PHP_URL_PATH);
        return match (preg_replace('/^(?:www|m)\./','',$host)) {
            'vm.tiktok.com','vt.tiktok.com','fb.watch' => (bool)preg_match('~^/[\w-]+~',$path),
            'tiktok.com' => preg_match('~^/t/[\w-]+~',$path) || TouristVideoSites::identity($url) !== null,
            'youtube.com','youtube-nocookie.com','youtu.be','vk.com','vk.ru','vkvideo.ru','vkvideo.com',
            'rutube.ru','instagram.com','vimeo.com','player.vimeo.com','telesco.pe','t.me','max.ru','dzen.ru','ok.ru'
                => TouristVideoSites::identity($url) !== null,
            default => false,
        };
    }

    /** Reject IP literals, credentials and ambiguous authorities before resolution or cURL. */
    private static function host(string $url): ?string
    {
        if (strlen($url)>8192 || preg_match('/[\x00-\x20\x7f\\\\#]/',$url)
            || !preg_match('~\Ahttps://((?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63})(?::443)?(?=[/?]|\z)~i',$url,$m)
            || strlen($m[1])>253 || preg_match('/\.(?:local|localhost|internal|onion|test|invalid|arpa)\z/i',$m[1])) return null;
        return strtolower($m[1]);
    }

    private static function publicIp(string $ip): bool
    {
        if (!filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_GLOBAL_RANGE)) return false;
        // Also exclude multicast, deprecated relays, embedded IPv4 and new documentation ranges.
        if (!str_contains($ip,':')) return (int)$ip < 224 && !str_starts_with($ip,'192.88.99.');
        $hex = bin2hex(inet_pton($ip));
        return in_array($hex[0],['2','3'],true) && !str_starts_with($hex,'2002') && !str_starts_with($hex,'3fff0');
    }

    private static function read(string $url, int $maxBytes, float $deadline, bool $pageAllowed,
        ?callable $resolver, ?callable $transport): ?string
    {
        if (PHP_SAPI !== 'cli' || $maxBytes <= 0 || !is_finite($deadline)) return null;
        $redirects = 0;
        $requested = null;
        $seen = [];
        $allowHls = $pageAllowed;
        $playlist = $variant = false;
        $segments = [];
        $media = '';
        $remaining = 16777216;
        while (!isset($seen[$url])) {
            $seen[$url] = true;
            $host = self::host($url);
            $ms = (int)(($deadline-microtime(true))*1000);
            if ($host === null || $ms < 1 || $remaining<=0 || strlen($media)>=$maxBytes) return null;
            // Bind once, including when a short URL first resolves to a clip. Check every hop before I/O.
            $post = $allowHls && self::postHost($host);
            if ($pageAllowed || $requested !== null || $post) {
                $identity = TouristVideoSites::identity($url);
                if ($post && $identity === null) return null;
                if ($identity !== null && $requested !== null && $identity !== $requested) return null;
                $requested ??= $identity;
            }
            $ips = $resolver ? $resolver($host) : (new ManagerDraftMaterialBudget(min(1500,$ms)))->resolve($host,DNS_A | DNS_AAAA);
            if (!is_array($ips) || !$ips || count($ips)>16) return null;
            foreach ($ips as $ip) if (!is_string($ip) || !self::publicIp($ip)) return null;
            $page = $pageAllowed && self::page($host,$url);
            if ($allowHls && !$segments && preg_match('~\.m3u8\z~iD',(string)parse_url($url,PHP_URL_PATH))) $playlist = true;
            $limit = min($remaining,$playlist ? TouristVideoHls::MANIFEST_BYTES : $maxBytes-strlen($media));
            $response = self::request($url,$host,reset($ips),$limit,$page,$deadline,$transport);
            if (!$response || microtime(true) >= $deadline) return null;
            [$status,$type,$location,$body] = $response;
            unset($response);
            $remaining -= strlen($body);
            if (in_array($status,[301,302,303,307,308],true)) {
                if (++$redirects>self::MAX_REDIRECTS || !$location) return null;
                $url = self::absolute($url,$location);
                continue;
            }
            if ($status !== 200 || $body === '' || $remaining < 0) return null;
            if ($segments) {
                if (!TouristVideoHls::whole($body)) return null;
                $media .= $body;
                unset($body);
                array_shift($segments);
                if (!$segments) return microtime(true) < $deadline ? $media : null;
                $url = $segments[0];
                continue;
            }
            if ($playlist || ($allowHls && in_array($type,['application/vnd.apple.mpegurl','application/x-mpegurl'],true))) {
                $manifest = TouristVideoHls::parse($body);
                if (!$manifest || ($variant && is_string($manifest))) return null;
                $pageAllowed = false;
                if (is_string($manifest)) {
                    $playlist = $variant = true;
                    $url = self::absolute($url,$manifest);
                } else {
                    $playlist = false;
                    $segments = array_map(static fn($part)=>self::absolute($url,$part),$manifest);
                    $url = $segments[0];
                }
                continue;
            }
            if (!str_starts_with($type,'text/') && strlen($body) <= $maxBytes
                && TouristVideoDecoder::container($body) !== null) return $body;
            if (!$page || $type !== 'text/html' || strlen($body)>self::PAGE_BYTES) return null;
            if ($requested !== null && $identity !== $requested) return null;
            $src = self::pageSource($url,$body,$maxBytes,$requested);
            if (!$src) return null;
            $pageAllowed = false;
            $url = self::absolute($url,$src);
            unset($body);
        }
        return null;
    }

    private static function absolute(string $base, string $src): string
    {
        $src = trim(explode('#',$src,2)[0]);
        if (preg_match('~^[\w+.-]+:~',$src)) return $src;
        if (str_starts_with($src,'//')) return 'https:'.$src;
        $origin = 'https://'.self::host($base);
        if (str_starts_with($src,'/')) return $origin.$src;
        $path = (string)parse_url($base,PHP_URL_PATH);
        if (str_starts_with($src,'?')) return $origin.$path.$src;
        return $origin.substr($path,0,(int)strrpos($path,'/')+1).$src;
    }

    private static function pageSource(string $url, string $html, int $maxBytes, ?array $requested): ?string
    {
        if (!class_exists(DOMDocument::class) || substr_count($html,'<') > 20000) return null;
        $dom = new DOMDocument();
        if (!@$dom->loadHTML($html,LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT)) return null;
        $candidates = [];
        foreach ($dom->getElementsByTagName('link') as $tag) {
            if ($requested !== null && preg_match('/(?:^|\s)canonical(?:\s|$)/i', $tag->getAttribute('rel'))
                && TouristVideoSites::identity(self::absolute($url,$tag->getAttribute('href'))) !== $requested) return null;
        }
        foreach ($dom->getElementsByTagName('meta') as $tag) {
            $property = strtolower($tag->getAttribute('property') ?: $tag->getAttribute('name'));
            if ($requested !== null && $property === 'og:url'
                && TouristVideoSites::identity(self::absolute($url,$tag->getAttribute('content'))) !== $requested) return null;
            if (in_array($property,['og:video:secure_url','og:video:url','og:video','twitter:player:stream'],true)) {
                $candidates[$property] ??= $tag->getAttribute('content');
            }
        }
        $conflict = false;
        $source = TouristVideoSites::extract($url,$html,$maxBytes,$conflict);
        if ($conflict || $source !== null) return $source;
        foreach (['og:video:secure_url','twitter:player:stream','og:video:url','og:video'] as $name)
            if (!empty($candidates[$name])) return $candidates[$name];
        $videos = $dom->getElementsByTagName('video');
        if ($videos->length !== 1) return null;
        $tag = $videos->item(0);
        $src = $tag->getAttribute('src') ?: $tag->getElementsByTagName('source')->item(0)?->getAttribute('src');
        if (!$src) return null;
        $labels = $src;
        for ($node = $tag; $node instanceof DOMElement; $node = $node->parentNode) {
            $labels .= ' '.$node->getAttribute('class').' '.$node->getAttribute('id');
        }
        return preg_match('~(?:^|[\W_])(?:ads?|advertisement|pre[-_]?roll|sponsored)(?:$|[\W_])~i',$labels) ? null : $src;
    }

    private static function request(string $url, string $host, string $ip, int $limit, bool $page, float $deadline,
        ?callable $transport): ?array
    {
        $ms = (int)(($deadline-microtime(true))*1000);
        if ($ms < 1 || !function_exists('curl_init')) return null;
        $body = $type = '';
        $location = null;
        $headers = 0;
        $options = [
            CURLOPT_HTTPGET=>true, CURLOPT_PROXY=>'', CURLOPT_FOLLOWLOCATION=>false, CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_RESOLVE=>[$host.':443:'.(str_contains($ip,':') ? '['.$ip.']' : $ip)],
            CURLOPT_CONNECTTIMEOUT_MS=>min(2000,$ms), CURLOPT_TIMEOUT_MS=>$ms, CURLOPT_NOSIGNAL=>true,
            CURLOPT_MAXFILESIZE=>$page ? max($limit,self::PAGE_BYTES) : $limit, CURLOPT_USERAGENT=>'AnyTour-Video/1.0',
            CURLOPT_HEADERFUNCTION=>static function ($handle,string $line) use (&$headers,&$type,&$location): int {
                if (($headers += strlen($line))>32768) return 0;
                if (stripos($line,'HTTP/') === 0) { $location = null; $type = ''; }
                if (stripos($line,'Content-Type:') === 0) $type = strtolower(trim(explode(';',substr($line,13),2)[0]));
                if (stripos($line,'Location:') === 0) {
                    if ($location !== null) return 0;
                    $location = trim(substr($line,9));
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION=>static function ($handle,string $chunk) use (&$body,$limit,$page,&$type,&$location): int {
                $cap = $page && $type === 'text/html' ? self::PAGE_BYTES : $limit;
                if (in_array($type,['application/vnd.apple.mpegurl','application/x-mpegurl'],true))
                    $cap = min(TouristVideoHls::MANIFEST_BYTES,$cap);
                if ($location !== null) $cap = min(65536,$cap);
                if (strlen($body)+strlen($chunk)>$cap) return 0;
                $body .= $chunk;
                return strlen($chunk);
            },
        ];
        if ($transport) $status = $transport($url,$options);
        else {
            $ch = curl_init($url);
            if (!$ch) return null;
            try {
                if (!curl_setopt_array($ch,$options) || curl_exec($ch) === false) return null;
                $status = curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
            } finally {curl_close($ch);}
        }
        return [$status,$type,$location,$body];
    }
}
