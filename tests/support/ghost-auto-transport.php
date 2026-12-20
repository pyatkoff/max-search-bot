<?php
declare(strict_types=1);

// No application credentials or endpoint override. The child supplies a loopback-only handle.
(static function(): void {
    if(!function_exists('curl_init')){
        echo "SKIP  Ghost transport loopback requires ext-curl\n";
        return;
    }
    $probe=<<<'PHP'
    require $argv[1];
    $case=$argv[3];
    $body=str_repeat('a',$case==='large'?1_048_577:64);
    $handle=curl_init('http://127.0.0.1:'.(int)$argv[2].'/test');
    $headers=['Content-Type: application/json','X-Synthetic: yes'];
    curl_setopt_array($handle,[CURLOPT_PROXY=>'',CURLOPT_PROTOCOLS=>CURLPROTO_HTTP,
        CURLOPT_HTTP_VERSION=>CURL_HTTP_VERSION_1_1,CURLOPT_POSTFIELDS=>$body,
        CURLOPT_HTTPHEADER=>$headers,CURLOPT_TIMEOUT_MS=>$case==='timeout'?300:3000,
        CURLOPT_RETURNTRANSFER=>false]);
    $received='';
    curl_setopt($handle,CURLOPT_WRITEFUNCTION,static function($h,$chunk)use(&$received){
        $received.=$chunk;return strlen($chunk);
    });
    stream_set_blocking(STDIN,false);
    $cancel=static function()use($case):bool{
        // Count distinct idle polls only after the server has the entire POST.
        static $posted=false,$ticks=0,$next=0;
        if($case!=='cancel')return false;
        $posted=$posted||fgets(STDIN)!==false;
        if(!$posted||hrtime(true)<$next)return false;
        $next=hrtime(true)+150_000_000;
        return ++$ticks>=4;
    };
    $error=(new ReflectionMethod(ManagerDraftClient::class,'automaticTransfer'))
        ->invoke(null,$handle,$cancel,$headers,strlen($body));
    echo json_encode([$error,curl_getinfo($handle,CURLINFO_HTTP_CODE),$received],JSON_THROW_ON_ERROR);
    PHP;
    $cases=['large'=>[0,200,'ok'],'error'=>[0,503,'busy'],'timeout'=>[CURLE_OPERATION_TIMEDOUT,0,''],
        'legacy'=>[0,200,'ok']];
    if(function_exists('curl_multi_init'))$cases['cancel']=[CURLE_ABORTED_BY_CALLBACK,0,''];
    foreach($cases as $case=>$expected){
        $listener=stream_socket_server('tcp://127.0.0.1:0');
        $port=explode(':',stream_socket_get_name($listener,false))[1];
        $cmd=$case==='legacy'?[PHP_BINARY,'-d','disable_functions=curl_multi_init']:[PHP_BINARY];
        $child=proc_open([...$cmd,'-r',$probe,'--',dirname(__DIR__,2).'/ai/ManagerDraftClient.php',$port,$case],
            [['pipe','r'],['pipe','w'],['pipe','w']],$pipes);
        $socket=stream_socket_accept($listener,6);
        if(!$socket)throw new RuntimeException('Ghost transport fixture did not connect');
        stream_set_timeout($socket,5);
        $head='';
        while(($line=fgets($socket))!==false&&$line!=="\r\n")$head.=$line;
        $size=$case==='large'?1_048_577:64;
        $body=stream_get_contents($socket,$size);
        if($case==='cancel')fwrite($pipes[0],"new\n");
        if($expected[1]!==0){
            $code=$expected[1];$len=strlen($expected[2]);
            fwrite($socket,"HTTP/1.1 $code Test\r\nContent-Length: $len\r\nConnection: close\r\n\r\n".$expected[2]);
        }
        $out=stream_get_contents($pipes[1]);
        $errors=stream_get_contents($pipes[2]);
        foreach($pipes as $pipe)fclose($pipe);
        $exit=proc_close($child);
        $pending=[$listener];$write=$except=null;
        $single=stream_select($pending,$write,$except,0,0)===0;
        fclose($socket);fclose($listener);
        draftCheck('Ghost sends one complete loopback POST and preserves the result: '.$case,
            $single&&str_starts_with($head,'POST /test HTTP/1.1')&&stripos($head,'X-Synthetic: yes')!==false
            &&stripos($head,'Expect:')===false&&$body===str_repeat('a',$size)
            &&$exit===0&&$errors===''&&json_decode($out,true)===$expected);
    }
})();
