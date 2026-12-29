<?php
declare(strict_types=1);
const OAUTH = 'https://oauth.yandex.ru/token';
const DIRECT = 'https://api.direct.yandex.com/json/v5/clients';
function canonical(string $s): string {
    return strtolower(str_replace('.', '-', $s));
}
function b64u(string $x): string {
    return rtrim(strtr(base64_encode($x), '+/', '-_'), '=');
}
function service(string $url, string $body, array $headers): array {
    if (!in_array($url,[OAUTH,DIRECT],true)) fail('temporary',503);
    $c = curl_init($url);
    $received = '';
    curl_setopt_array($c, [
        CURLOPT_POST=>true, CURLOPT_POSTFIELDS=>$body,
        CURLOPT_HTTPHEADER=>array_merge(['Accept: application/json','Accept-Language: ru'],$headers),
        CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2,
        CURLOPT_CONNECTTIMEOUT=>6, CURLOPT_TIMEOUT=>18, CURLOPT_NOSIGNAL=>true,
        CURLOPT_WRITEFUNCTION=>static function($ch, string $buf) use (&$received): int {
            if (strlen($received)+strlen($buf)>524288) return 0;
            $received .= $buf;
            return strlen($buf);
        }
    ]);
    $ok = curl_exec($c);
    $http = curl_getinfo($c, CURLINFO_RESPONSE_CODE);
    curl_close($c);
    if (!$ok || $http>=500 || $http===429 || $http<200 || ($http>=300 && $http<400)) fail('temporary',503);
    $data = json_decode($received,true,32);
    if (!is_array($data)) fail('temporary',503);
    if ($http!==200 || isset($data['error'])) {
        if ($url===DIRECT) fail('direct_denied',403);
        if (in_array($data['error']??null,['invalid_grant','bad_verification_code','invalid_code'],true)) fail('invalid_code');
        fail('oauth_denied',403);
    }
    return $data;
}
function privateFile(string $path): string {
    if (is_link($path) || !is_file($path) || (fileperms($path) & 0777)!==0600
        || fileowner($path)!==fileowner(CONN) || filesize($path)>65536) fail('temporary',503);
    $data = file_get_contents($path);
    if (!is_string($data)) fail('temporary',503);
    return $data;
}
function loadRecord(string $path): array {
    return json_decode(privateFile($path),true,16,JSON_THROW_ON_ERROR);
}
function addProfile(string $file, array $profile): void {
    $payload = json_encode($profile,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES)."\n";
    $temp = STORAGE.'/.tmp-'.bin2hex(random_bytes(16));
    $f = fopen($temp,'xb');
    if (!$f) fail('temporary',503);
    try {
        $ok = fwrite($f,$payload)===strlen($payload) && fflush($f) && fsync($f);
        fclose($f);
        if (!$ok || !hash_equals($payload,privateFile($temp))) throw new RuntimeException();
        $published = link($temp,$file);
    } finally {
        if (is_resource($f)) fclose($f);
        unlink($temp);
    }
    if (!$published) fail('already_exists',409);
    if (!hash_equals($payload,privateFile($file))) fail('temporary',503);
}
function connected(array $p, array $cfg): never {
    if (($p['connection_id']??null)!==$cfg['id'] ||
        canonical($p['YANDEX_DIRECT_CLIENT_LOGIN']??'')!==canonical($cfg['login'])) fail('already_exists',409);
    if (is_file(CONN.'/pkce')) unlink(CONN.'/pkce');
    reply(['status'=>'connected','login'=>$p['YANDEX_DIRECT_CLIENT_LOGIN'],
           'read_only'=>$p['READ_ONLY'],'type'=>$p['Type']]);
}
$method = $_SERVER['REQUEST_METHOD'];
if ($method==='GET' || $method==='HEAD') {
    $n = base64_encode(random_bytes(24));
    header("Content-Security-Policy: default-src 'none'; script-src 'nonce-$n'; style-src 'nonce-$n'; connect-src 'self'; base-uri 'none'; object-src 'none'; frame-ancestors 'none'; form-action 'none'");
    header('Content-Type: text/html; charset=utf-8');
    if ($method==='GET') echo str_replace(['<style>','<script>'],['<style nonce="'.$n.'">','<script nonce="'.$n.'">'],privateFile(CONN.'/page.html'));
    exit;
}
if ($method!=='POST' || ($_SERVER['HTTP_ORIGIN']??'')!=='https://'.HOST
    || ($_SERVER['HTTP_X_DIRECT_CONNECT']??'')!=='1'
    || strtolower(trim(explode(';',$_SERVER['CONTENT_TYPE']??'')[0]))!=='application/json'
    || (int)($_SERVER['CONTENT_LENGTH']??0)>1536) fail('bad_request',403);
$raw = file_get_contents('php://input',false,null,0,1537);
if ($raw===false || strlen($raw)>1536) fail('bad_request');
$q = json_decode($raw,true,4);
if (!is_array($q) || !in_array($q['action']??null,['start','confirm'],true)) fail('bad_request');
$cfg = loadRecord(CONN.'/ticket.json');
if (!is_string($q['invite']??null) || !preg_match('/\A[A-Za-z0-9_-]{43}\z/D',$q['invite'])
    || !hash_equals($cfg['invite_hash'],hash('sha256',$q['invite']))) fail('invalid_invite',403);
if (time()>=$cfg['expires']) fail('expired',410);
if (!preg_match('/\A[a-zA-Z0-9.-]{3,48}\z/D',$cfg['login'])) fail('temporary',503);
$locked = fopen(CONN.'/attempts','r+b');
if (!$locked || !flock($locked,LOCK_EX|LOCK_NB)) fail('busy',409);
$file = STORAGE.'/'.canonical($cfg['login']).'.json';
if (file_exists($file) || is_link($file)) connected(loadRecord($file),$cfg);
$key = privateFile(CONN.'/pkce');
if (strlen($key)!==64) fail('temporary',503);
$state = b64u(hash_hmac('sha256','state',$key,true));
if ($q['action']==='start') {
    $url = 'https://oauth.yandex.ru/authorize?'.http_build_query([
        'response_type'=>'code','client_id'=>$cfg['client_id'],'login_hint'=>$cfg['login'],
        'scope'=>'direct:api','force_confirm'=>'yes','redirect_uri'=>'https://oauth.yandex.ru/verification_code',
        'code_challenge'=>b64u(hash('sha256',$key,true)),'code_challenge_method'=>'S256','state'=>$state
    ],'','&',PHP_QUERY_RFC3986);
    reply(['status'=>'ready','login'=>$cfg['login'],'url'=>$url,'state'=>$state]);
}
if (!is_string($q['state']??null) || !hash_equals($state,$q['state'])) fail('bad_request',403);
$code = $q['code']??null;
if (!is_string($code) || !preg_match('/\A[A-Za-z0-9_-]{6,32}\z/D',$code)) fail('invalid_code');
$attempts = stream_get_contents($locked);
if (!is_string($attempts) || strlen($attempts)>=12*65) fail('expired',410);
$tag = hash_hmac('sha256','attempt:'.$code,$key)."\n";
if (str_contains($attempts,$tag)) fail('invalid_code');
if (fwrite($locked,$tag)!==strlen($tag) || !fflush($locked) || !fsync($locked)) fail('temporary',503);
$oauth = service(OAUTH,http_build_query([
    'grant_type'=>'authorization_code','code'=>$code,'client_id'=>$cfg['client_id'],'code_verifier'=>$key
],'','&',PHP_QUERY_RFC3986),['Content-Type: application/x-www-form-urlencoded']);
$token = $oauth['access_token']??null;
if (!is_string($token) || !preg_match('/\A[!-~]{1,8192}\z/D',$token) ||
    strtolower($oauth['token_type']??'')!=='bearer' ||
    !is_int($oauth['expires_in']??null) || $oauth['expires_in']<1) fail('oauth_denied',403);
$payload = json_encode(['method'=>'get','params'=>['FieldNames'=>[
    'ClientId','Login','Type','Archived','Grants','Representatives'
]]],JSON_THROW_ON_ERROR);
$answer = service(DIRECT,$payload,['Content-Type: application/json; charset=utf-8','Authorization: Bearer '.$token]);
$rows = $answer['result']['Clients']??null;
if (!is_array($rows) || count($rows)!==1 || !isset($rows[0]['Login'])) fail('direct_denied',403);
$row = $rows[0];
if (canonical($row['Login'])!==canonical($cfg['login'])) fail('account_mismatch',403);
if (!is_int($row['ClientId']??null) || $row['ClientId']<=0 || !in_array($row['Type']??null,['AGENCY','CLIENT','SUBCLIENT'],true)
    || ($row['Archived']??'NO')==='YES') fail('direct_denied',403);
$role = null;
foreach ($row['Representatives']??[] as $r) {
    if (canonical($r['Login'])===canonical($cfg['login'])) $role=$r['Role']??null;
}
$grant = null;
foreach ($row['Grants']??[] as $g) if (($g['Privilege']??null)==='EDIT_CAMPAIGNS') $grant=$g['Value']??null;
$profile = [
    'connection_id'=>$cfg['id'], 'YANDEX_CLIENT_ID'=>$cfg['client_id'],
    'YANDEX_OAUTH_TOKEN'=>$token, 'YANDEX_DIRECT_CLIENT_LOGIN'=>$row['Login'],
    'Type'=>$row['Type'],'ClientId'=>$row['ClientId'], 'profile_mode'=>'campaign_management',
    'READ_ONLY'=>($role==='READONLY' || ($row['Type']==='SUBCLIENT' && $grant==='NO')),
    'user_role'=>$role,'advertiser_edit_grant'=>$grant,'expires_at'=>time()+$oauth['expires_in']
];
if (isset($oauth['refresh_token']) && is_string($oauth['refresh_token']) && $oauth['refresh_token']!=='')
    $profile['refresh_token']=$oauth['refresh_token'];
addProfile($file,$profile);
connected(loadRecord($file),$cfg);
