<?php
declare(strict_types=1);
require_once __DIR__.'/telegram-roster.php';
require_once __DIR__.'/monitor-price-telegram-ads19.php';

/**
 * An old receipt may belong to a different post of the same hotel. Keep
 * provider history separate from the destination in both Telegram feeds.
 */
function telegramDestination(int $tv,string $source,string $destination,string $combined):string
{
    if($destination!==$combined)throw new RuntimeException('telegram_xml_disagree');
    $routes=TelegramPriceRoster::all();
    if(in_array($tv,TelegramPriceRoster::CONFLICTS,true))return 'wrong_id';
    if(isset($routes[$tv])){
        if($source!=='' || $destination!==$routes[$tv]['url'])throw new RuntimeException('telegram_new_scope_route');
        return 'preview';
    }
    static $evidence=null;
    if($evidence===null){
        $raw=file_get_contents(__DIR__.'/monitor-price-hotel-xml-evidence.json');
        if(hash('sha256',$raw)!=='93502a6b6e95d318737e5b06e5defc1bcfab173ae2fef34c621a8d3fcf77f305')
            throw new RuntimeException('telegram_evidence');
        $evidence=array_column(json_decode($raw,true,32,JSON_THROW_ON_ERROR)['rows'],null,'tvid');
    }
    if(isset($evidence[$tv])){
        $e=$evidence[$tv];
        if($e['price_write_authorized']!==false || $e['source_url']!==$source || $e['url']!==$destination)
            throw new RuntimeException('telegram_destination_only');
        return 'xml_only';
    }
    $redirect=monitor_hook_telegram_redirect($tv);
    $transfer=monitor_hook_transferred_telegram_target($tv);
    if($redirect!==null && $source!==$destination){
        if($redirect!==[$source,$destination])throw new RuntimeException('telegram_redirect');
        return $transfer!==null?'transferred':'legacy';
    }
    if($transfer!==null || $destination!==$source || !preg_match('~^https://t\.me/any_toour/[1-9][0-9]*$~D',$source))
        throw new RuntimeException('telegram_unexpected_destination');
    return 'original';
}

/** This cannot turn a read or a receipt for a different URL into confirmation. */
function telegramReceiptMatchesDestination(string $scope,string $destination,string $receiptUrl):bool
{
    return $scope==='original' && hash_equals($destination,$receiptUrl);
}
