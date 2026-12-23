<?php
declare(strict_types=1);
require_once __DIR__.'/ChannelPostApiTransport.php';
require_once __DIR__.'/../config/TelegramPriceCaption.php';

final class TelegramPriceCaptionTransport
{
    /** Rights reads plus the caption and reply markup for one approved PRICE caption. */
    public static function publisherPriceCaptionRequest(#[\SensitiveParameter] string $token, string $method,
        string $path, array $query, ?array $body): array
    {
        if (in_array($path, ['getMe', 'getChat', 'getChatMember'], true)) {
            return ChannelPostApiTransport::publisherButtonRequest($token, $method, $path, $query, $body);
        }
        if ($path !== 'editMessageCaption' || $method !== 'POST' || $query !== [] || !is_array($body)
            || !preg_match('/\A[1-9][0-9]{4,18}:[A-Za-z0-9_-]{20,200}\z/D', $token)
            || !TelegramPriceCaption::allows($body)) {
            return ['http'=>0, 'data'=>null, 'transport_error'=>true];
        }
        $failed = ['http'=>0, 'data'=>null, 'transport_error'=>true];
        if (!extension_loaded('curl') || !ChannelPostApiTransport::NEW_POST_BLOCKED
            || ChannelPostApiTransport::channelWriteBlockReason('telegram', $method, $path) !== null) return $failed;
        $encoded = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded) || strlen($encoded)>1048576) return $failed;
        $url = 'https://api.telegram.org/bot' . $token . '/editMessageCaption';
        $headers = ['Accept: application/json', 'Content-Type: application/json'];
        $tls = [CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2];
        try {
            $raw = ''; $ch = curl_init($url);
            $options = $tls + [
                CURLOPT_RETURNTRANSFER => false, CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_TIMEOUT => 6,
                CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers,
                CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$raw): int {
                    if (strlen($raw) + strlen($chunk) > 2097152) return 0;
                    $raw .= $chunk; return strlen($chunk);
                },
            ];
            $options[CURLOPT_POSTFIELDS] = $encoded;
            if (!$ch || !curl_setopt_array($ch, $options)) return $failed;
            $ok = curl_exec($ch);
            $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $errno = curl_errno($ch);
            if ($errno !== 0 || $ok === false) return $failed;
            $decoded = json_decode($raw, true, 64);
            return ['http'=>$http, 'data'=>is_array($decoded) ? $decoded : null, 'transport_error'=>false];
        } catch (Throwable) {
            return $failed;
        }
    }
}
