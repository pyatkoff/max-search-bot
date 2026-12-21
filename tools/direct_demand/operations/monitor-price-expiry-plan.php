<?php
declare(strict_types=1);
require_once __DIR__.'/monitor-price-hook-contract.php';

/** Only the existing mapped MAX ctx1 destinations are in the PRICE roster. */
function monitor_price_max_expiry_route(array $binding):array {
    $tv=$binding['tourvisor_hotel_id']??null;
    monitor_price_require(is_int($tv)&&$tv>0&&is_array($binding['offer_ids']??null)
        &&is_array($binding['destinations']??null),'expiry_binding_invalid');
    $id='max_'.$tv;
    $url=$binding['destinations']['max']??null;
    $prefix='https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_';
    monitor_price_require(($binding['offer_ids']['max']??null)===$id&&is_string($url)
        &&strlen($url)<=384&&str_starts_with($url,$prefix),'expiry_binding_invalid');
    $tag=substr($url,strlen($prefix));
    $raw=base64_decode(strtr($tag,'-_','+/'),true);
    monitor_price_require(is_string($raw)&&rtrim(strtr(base64_encode($raw),'+/','-_'),'=')===$tag
        &&preg_match('/\A\{"post_id":"h1_[a-f0-9]{32}","offer_id":"'.$id.'"\}\z/D',$raw)===1,'expiry_context_invalid');
    return [$id,$url];
}

/** Parse one whole canonical offer, rejecting ambiguous XML even when its visible fields look valid. */
function monitor_price_max_expiry_fields(string $xml,string $id,string $url):array {
    $open='<offer id="'.$id.'">';
    $cdata='<url><![CDATA['.$url.']]></url>';
    monitor_price_require(strlen($xml)<=32768&&str_starts_with($xml,$open)&&str_ends_with($xml,'</offer>')
        &&!str_contains($xml,"\r")&&!str_contains($xml,"\0")&&!str_contains($xml,'<?')
        &&preg_match('~<(?!/?[a-zA-Z0-9_]+>)~',str_replace($cdata,'',substr($xml,strlen($open))))===0,
        'expiry_offer_invalid');
    $dom=new DOMDocument();
    monitor_price_require(@$dom->loadXML($xml,LIBXML_NONET)&&$dom->documentElement?->tagName==='offer','expiry_xml_invalid');
    $fields=[];
    foreach($dom->documentElement->childNodes as $node){
        if($node->nodeType===XML_TEXT_NODE&&trim($node->textContent)==='')continue;
        monitor_price_require($node instanceof DOMElement&&!$node->hasAttributes()&&$node->namespaceURI===null
            &&!isset($fields[$node->tagName])&&$node->childNodes->length===1
            &&$node->firstChild instanceof DOMText&&trim($node->textContent)!=='','expiry_field_invalid');
        $fields[$node->tagName]=$node->textContent;
    }
    $tags=array_keys($fields);
    $picture=isset($fields['picture'])?['picture']:[];
    $tail=['categoryId',...$picture,'name'];
    $labels=['custom_label_0','custom_label_1'];
    monitor_price_require(in_array($tags,[
        ['url','price','currencyId','description',...$tail,...$labels],
        ['url','description',...$tail,...$labels],
        ['url',...$tail,'description',...$labels],
    ],true)&&$fields['categoryId']==='1'&&$fields['custom_label_0']==='max','expiry_fields_changed');
    monitor_price_require($fields['url']===$url&&
        (str_contains($xml,'<url>'.$url.'</url>')||str_contains($xml,$cdata)),'expiry_destination_changed');
    return $fields;
}

/**
 * Pure plan. The caller verifies the exact roster, unique IDs in both full feeds,
 * original digests, permissions and fresh replacements before considering removal.
 * A null result keeps the bytes. A malformed or ambiguous input raises an error.
 */
function monitor_price_max_expiry_plan(array $binding,string $max,string $all,int $now,string $template):?array {
    monitor_price_require($now>=946684800&&$now<253402300800&&$max===$all
        &&$template!==''&&strlen($template)<=8192&&preg_match('//u',$template)===1
        &&!str_contains($template,"\0"),'expiry_input_invalid');
    [$id,$url]=monitor_price_max_expiry_route($binding);
    $fields=monitor_price_max_expiry_fields($max,$id,$url);
    $caption=$fields['description'];
    $residue='~💰|₽|Цена найдена мониторингом|Вылет из Москвы|Стоимость и наличие могут измениться~iu';
    if(!isset($fields['price'])){
        monitor_price_require(preg_match($residue,$caption)===0,'expiry_orphan_caption');
        return null;
    }
    $amount=$fields['price'];
    monitor_price_require($fields['currencyId']==='RUB'&&preg_match('/\A[1-9][0-9]{0,8}(?:\.[0-9]{1,2})?\z/D',$amount)===1
        &&monitor_price_amount($amount)===$amount&&substr_count($caption,'💰')===1
        &&substr_count($caption,'Вылет')===1&&substr_count($caption,'Цена найдена мониторингом')===1,'expiry_price_invalid');
    $pattern='~\n\n💰 От [0-9 ,]+ ₽ за двоих\n✈️ Вылет из Москвы (\d{2}\.\d{2}\.\d{4}) · ([5-9]|1[0-4]) ночей'
        .'\n👥 2 взрослых\n🛏 ([^\r\n]+)\n🍽 ([^\r\n]+)\nЦена найдена мониторингом (\d{2}\.\d{2}\.\d{4}, \d{2}:\d{2}) МСК\.'
        .' Стоимость и наличие могут измениться\.(?=\n\n)~u';
    monitor_price_require(preg_match($pattern,$caption,$m)===1&&trim($m[3])!=='','expiry_caption_invalid');
    $tz=new DateTimeZone('Europe/Moscow');
    $departure=DateTimeImmutable::createFromFormat('!d.m.Y',$m[1],$tz);
    $seen=DateTimeImmutable::createFromFormat('!d.m.Y, H:i',$m[5],$tz);
    monitor_price_require($departure&&$departure->format('d.m.Y')===$m[1]&&$seen&&$seen->format('d.m.Y, H:i')===$m[5]
        &&$seen->getTimestamp()<=$now&&$seen<$departure,'expiry_clock_invalid');
    $meal=array_search($m[4],monitor_price_meals(),true);
    monitor_price_require($meal!==false,'expiry_meal_invalid');
    $price=['tourvisor_hotel_id'=>$binding['tourvisor_hotel_id'],'price'=>(float)$amount,'observed_at'=>$seen->format('c'),
        'offer'=>['price'=>(float)$amount,'departureDate'=>$departure->format('Y-m-d'),'nights'=>(int)$m[2],'roomType'=>$m[3],'mealId'=>$meal]];
    try{$expected=monitor_hook_draft($template,$price);}
    catch(RuntimeException $e){throw new RuntimeException('expiry_template_invalid');}
    monitor_price_require($expected===$caption,'expiry_template_changed');

    // The source is second-precision. The printed minute alone never proves expiry before second 59.
    $past=$departure->getTimestamp()<=$now;
    if(!$past&&$now-$seen->getTimestamp()<36*3600+59)return null;
    $text=str_replace($m[0],'',$caption);
    monitor_price_require(trim($text)!==''&&preg_match($residue,$text)===0,'expiry_residue');

    // Match the exact representation written by monitor_price_render_offers. Do not reserialize XML.
    $desc=static fn(string $s):string=>'<description>'.htmlspecialchars($s,ENT_XML1|ENT_QUOTES,'UTF-8').'</description>';
    $indent="\n        ";
    $before='<price>'.$amount.'</price>'.$indent.'<currencyId>RUB</currencyId>'.$indent.$desc($caption);
    $after=str_replace($before,$desc($text),$max,$count);
    monitor_price_require($count===1,'expiry_encoded_fields');
    unset($fields['price'],$fields['currencyId']);
    $fields['description']=$text;
    monitor_price_require(monitor_price_max_expiry_fields($after,$id,$url)===$fields,'expiry_readback_failed');
    return ['before_sha256'=>hash('sha256',$max),'reason'=>$past?'departed_or_today':'older_36h','after'=>$after];
}
