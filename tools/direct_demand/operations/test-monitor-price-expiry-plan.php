<?php
declare(strict_types=1);
require_once __DIR__.'/monitor-price-expiry-plan.php';

// No feeds, runtime connections, local files, supplier or advertising calls.
(function():void{
    $count=0;
    $check=static function(bool $ok,string $label)use(&$count):void{
        if(!$ok)throw new RuntimeException('check failed '.$label);
        ++$count;
    };
    $id='max_99999991';
    $prefix='https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_';
    $tag=static fn(string $json):string=>rtrim(strtr(base64_encode($json),'+/','-_'),'=');
    $raw='{"post_id":"h1_'.str_repeat('a',32).'","offer_id":"'.$id.'"}';
    $url=$prefix.$tag($raw);
    $binding=['tourvisor_hotel_id'=>99999991,'offer_ids'=>['max'=>$id],'destinations'=>['max'=>$url]];
    $title="✈️ Туры в Test & More\n📍 Город, страна.\n\n• Свой пляж.";
    $cta='Узнать стоимость тура';
    $template=$title."\n• All Inclusive.\n\n💰 [Минимальная актуальная цена тура — подтвердить перед выпуском]"
        ."\n[Город вылета · даты · ночи · состав туристов · номер · питание · время проверки]\n\n".$cta;
    $body="💰 От 123 456 ₽ за двоих\n✈️ Вылет из Москвы 31.12.2026 · 5 ночей\n👥 2 взрослых\n🛏 A & B\n🍽 Завтраки"
        ."\nЦена найдена мониторингом 21.12.2026, 12:05 МСК. Стоимость и наличие могут измениться.";
    $desc=static fn(string $text):string=>'<description>'.htmlspecialchars($text,ENT_XML1|ENT_QUOTES,'UTF-8').'</description>';
    $indent="\n        ";
    $open='<offer id="'.$id.'">'.$indent.'<url>'.$url.'</url>'.$indent;
    $photo='<picture>https://example.test/fixture.png</picture>';
    $rest=$indent.'<categoryId>1</categoryId>'.$indent.$photo.$indent.'<name>Туры в Test &amp; More</name>'.$indent
        .'<custom_label_0>max</custom_label_0>'.$indent.'<custom_label_1>Город</custom_label_1>'."\n      </offer>";
    $source=$open.'<price>123456</price>'.$indent.'<currencyId>RUB</currencyId>'.$indent.$desc($title."\n\n".$body."\n\n".$cta).$rest;
    $expected=$open.$desc($title."\n\n".$cta).$rest;
    $epoch=static fn(string $s):int=>(new DateTimeImmutable($s,new DateTimeZone('Europe/Moscow')))->getTimestamp();
    $at=$epoch('2026-12-23 00:05:59');
    $plan=static fn(string $xml,int $now):?array=>monitor_price_max_expiry_plan($binding,$xml,$xml,$now,$template);
    $fails=static function(string $label,string $xml,?string $other=null,?array $b=null,?string $tpl=null,?int $when=null)
        use($binding,$at,$template,$check):void{
        try{monitor_price_max_expiry_plan($b??$binding,$xml,$other??$xml,$when??$at,$tpl??$template);}
        catch(RuntimeException $e){$check(str_starts_with($e->getMessage(),'expiry_'),$label);return;}
        throw new RuntimeException('unexpected acceptance '.$label);
    };
    $check($plan($source,$at-59)===null&&$plan($source,$at-1)===null,'minute precision prevents early expiry');
    $check($plan($source,$at)===['before_sha256'=>hash('sha256',$source),'reason'=>'older_36h','after'=>$expected],
        'old price removes only canonical bytes');
    $check($plan($expected,$at)===null&&$plan($expected,$at+8640000)===null,'idempotent');
    $variant=static function(string $old,string $new)use($source):string{
        $xml=str_replace($old,$new,$source,$n);
        if($n!==1)throw new RuntimeException('bad fixture '.$old);
        return $xml;
    };
    $tomorrow=$variant('31.12.2026','22.12.2026');
    $midnight=$epoch('2026-12-22 00:00:00');
    $check($plan($tomorrow,$midnight-1)===null,'tomorrow is still valid');
    $check($plan($tomorrow,$midnight)['reason']==='departed_or_today','Moscow midnight boundary');
    $check($plan($tomorrow,$at)['reason']==='departed_or_today','departure in past');
    $check($plan($variant('21.12.2026, 12:05','22.12.2026, 12:05'),$at)===null,'a fresh replacement is retained');
    $cdata=static fn(string $s):string=>str_replace($url,'<![CDATA['.$url.']]>',$s);
    $check($plan($cdata($source),$at)['after']===$cdata($expected),'exact CDATA URL retained');
    $without=static fn(string $s):string=>str_replace($photo,'',$s);
    $check($plan($without($source),$at)['after']===$without($expected),'optional picture absent');
    $check($plan(str_replace(['123456','123 456'],['123456.5','123 456,5'],$source),$at)['after']===$expected,'decimal amount');
    $check($plan($variant('5 ночей','14 ночей'),$at)['after']===$expected,'maximum nights');
    $check($plan($variant('31.12.2026','29.02.2028'),$at)['after']===$expected,'valid leap day');
    $fails('future observation',$source,when:$epoch('2026-12-21 12:04:59'));
    $fails('invalid evaluation clock',$source,when:0);
    $fails('price discrepancy between feeds',$source,$variant('<price>123456','<price>123457'));
    $fails('equivalent but different bytes',$source,$cdata($source));
    $fails('missing paired block',$source,'');
    $fails('wrong template',$source,tpl:str_replace('Test','Other',$template));
    $fails('missing slot',$source,tpl:$title);
    $fails('wrong allowed target',$source,b:array_replace($binding,['tourvisor_hotel_id'=>99999992]));
    $fails('non-integer target',$source,b:array_replace($binding,['tourvisor_hotel_id'=>'99999991']));
    $fails('missing offer key',$source,b:array_diff_key($binding,['offer_ids'=>true]));
    $fails('wrong offer key',$source,b:array_replace($binding,['offer_ids'=>['max'=>'max_99999992']]));
    $fails('missing destination',$source,b:array_diff_key($binding,['destinations'=>true]));
    $fails('wrong expected URL',$source,b:array_replace($binding,['destinations'=>['max'=>$url.'x']]));
    foreach([
        'wrong offer context'=>$prefix.$tag(str_replace($id,'max_99999992',$raw)),
        'duplicate JSON key'=>$prefix.$tag(str_replace('{"post_id"','{"offer_id":"max_0","post_id"',$raw)),
        'wrong post shape'=>$prefix.$tag(str_replace('h1_','p1_',$raw)),
        'extra padding'=>$url.'=','incomplete tracking'=>str_replace('{yclid}','',$url),
        'different bot'=>str_replace('id9704048781','id1',$url),
        'fragment'=>$url.'#x',
    ]as$case=>$replacement)$fails($case,$variant($url,$replacement),b:array_replace($binding,['destinations'=>['max'=>$replacement]]));
    foreach([
        'wrong XML ID'=>['id="'.$id.'"','id="max_99999992"'],
        'different URL'=>[$url,$url.'x'],
        'wrong amount'=>['123 456','123 457'],
        'wrong amount spacing'=>['123 456','12 34 56'],
        'zero amount'=>['<price>123456','<price>0'],
        'scientific amount'=>['<price>123456','<price>1e5'],
        'wrong currency'=>['>RUB<','>EUR<'],
        'wrong city'=>['из Москвы','из города'],
        'wrong party'=>['2 взрослых','3 взрослых'],
        'wrong meal'=>['Завтраки','Неизвестно'],
        'missing room'=>['A &amp; B',' '],
        'wrong duration'=>['5 ночей','15 ночей'],
        'duration mismatch'=>['5 ночей','5 ночи'],
        'bad departure'=>['31.12.2026','31.11.2026'],
        'bad leap day'=>['31.12.2026','29.02.2027'],
        'bad hour'=>['12:05','24:05'],
        'bad minute'=>['12:05','12:60'],
        'bad day'=>['21.12.2026','32.12.2026'],
        'bad timezone'=>['МСК.','UTC.'],
        'observed after departure'=>['31.12.2026','21.12.2026'],
        'duplicated block'=>['💰','💰 💰'],
        'duplicated date'=>['Цена найдена','Цена найдена мониторингом Цена найдена'],
        'duplicated field'=>['<price>','<price>123456</price><price>'],
        'orphan currency'=>['<price>123456</price>',''],
        'orphan price'=>['<currencyId>RUB</currencyId>',''],
        'orphan caption'=>['<price>123456</price>'.$indent.'<currencyId>RUB</currencyId>',''],
        'missing description'=>['<description>',''],
        'wrong channel'=>['>max<','>telegram<'],
        'missing name'=>['<name>Туры в Test &amp; More</name>',''],
        'extra fields'=>['</offer>','<oldprice>500</oldprice></offer>'],
        'nested markup'=>['A &amp; B','<b>A &amp; B</b>'],
        'namespace'=>['<price>','<price xmlns:t="urn:x">'],
        'bad encoding'=>['Test &amp; More</name>',"Test \xff</name>"],
        'alternate encoded field'=>['A &amp; B','A &#38; B'],
        'new attribute'=>['<price>','<price available="1">'],
        'CDATA caption'=>['A &amp; B','<![CDATA[A & B]]>'],
        'comment'=>['</name>','</name><!--ok-->'],
        'processing instruction'=>['</name>','</name><?x note?>'],
        'doctype'=>['<url>','<!DOCTYPE internal><url>'],
        'oversized'=>['A &amp; B',str_repeat('x',33000)],
    ]as$case=>[$old,$new])$fails($case,$variant($old,$new));
    $fails('duplicate offers',$source.$source);
    $fails('price remains outside block',str_replace('Test &amp; More','Test &amp; More 50 ₽',$source),
        tpl:str_replace('Test & More','Test & More 50 ₽',$template));
    echo 'PASS MAX expiry plan '.$count.PHP_EOL;
})();
