<?php
declare(strict_types=1);
// Synthetic authority, confined to a temporary directory, with ephemeral keys.
if (PHP_SAPI !== 'cli' || ini_get('open_basedir') !== __DIR__) exit(1);
require __DIR__.'/Sync.php';
require __DIR__.'/http/bundle/Manager3ReadV1.php';
$path = __DIR__.'/http/private.sqlite';
umask(0077);
$fd = fopen($path,'x');
fclose($fd);
$feed = sodium_crypto_sign_keypair();
$login = sodium_crypto_sign_keypair();
$sync = new Manager3Sync($path,sodium_crypto_sign_publickey($feed),sodium_crypto_sign_publickey($login));
$sync->initialize();
$previous = [];
while (($command = fgets(STDIN)) !== false) {
    $request = json_decode($command, true, 10, JSON_THROW_ON_ERROR);
    $mode = $request['mode'];
    $actor = $request['actor'] ?? 7;
    $now = time();
    $isLogin = $mode === 'login';
    $item = ['id'=>9,'project_key'=>'anytour','channel'=>'max','display_name'=>'Synthetic'];
    $message = ['id'=>11,'conversation_id'=>9,'sender_type'=>'tourist','created_at'=>'2026-01-01 10:00:00',
        'text'=>'Synthetic','attachments'=>[['type'=>'file','index'=>0,'revision'=>str_repeat('b',64)]]];
    $inbox = ['ok'=>true,'viewer_id'=>$actor,'has_more'=>false,'conversations'=>[$item+[
        'last_preview_text'=>'Synthetic','priority_reason'=>null,'next_action'=>null]]];
    $detail = ['ok'=>true,'viewer_id'=>$actor,'conversation'=>$item,'current_source_id'=>null,
        'ghost_audit'=>null,'history'=>['mode'=>'tail','has_more'=>false],'messages'=>[$message]];
    $files = [base64_encode('Synthetic file')];
    $details = [$detail];
    $role = $request['role'] ?? 'manager';
    $deadline = $now + ($request['ttl'] ?? 60);
    switch ($mode) {
        case 'wrong-viewer': $details[0]['viewer_id']++; break;
        case 'foreign': $inbox['conversations'][0]['project_key'] = 'other'; break;
        case 'extra': $details[0]['messages'][0]['private'] = 'not exposed'; break;
        case 'broken-link': $details[0]['messages'][0]['conversation_id']++; break;
        case 'missing-file': $files = []; break;
        case 'duplicate':
            $details[0]['messages'][0]['attachments'][] = $message['attachments'][0];
            $files[] = $files[0];
            break;
        case 'empty': $inbox['conversations'] = $details = $files = []; break;
        case 'revoke':
            $role = 'revoked';
            $deadline = 0;
            $inbox = null;
            $details = $files = [];
            break;
        case 'logout':
            $sync->logout($request['token']);
            echo "ok\n";
            continue 2;
    }
    $data = ['schema'=>'anytour.manager3.'.($isLogin?'login':'view').'.v1',
        'actor'=>$actor,'generation'=>$request['generation'] ?? 1,'issued'=>$now-($request['age'] ?? 0)];
    $data += $isLogin ? ['nonce'=>bin2hex(random_bytes(32)),'expires'=>$now+300]
        : ['sequence'=>$request['seq'] ?? 1,'role'=>$role,'deadline'=>$deadline,
            'inbox'=>$inbox,'details'=>$details,'files'=>$files];
    $raw = json_encode($data,JSON_THROW_ON_ERROR);
    $key = $isLogin !== ($request['swap'] ?? false) ? $login : $feed;
    $signature = sodium_crypto_sign_detached($raw,sodium_crypto_sign_secretkey($key));
    if ($mode === 'tamper') $raw .= ' ';
    if ($request['repeat'] ?? false) [$raw,$signature] = $previous[$mode];
    else $previous[$mode] = [$raw,$signature];
    try {
        if ($isLogin) echo $sync->login($raw,$signature)."\n";
        else {
            $sync->apply($raw,$signature);
            echo "ok\n";
        }
    } catch (UnexpectedValueException $e) {
        echo "denied\n";
    } catch (PDOException $e) {
        if ($e->getCode() !== '23000') throw $e;
        echo "denied\n";
    }
}
