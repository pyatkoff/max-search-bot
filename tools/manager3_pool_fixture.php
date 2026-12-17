<?php
declare(strict_types=1);
// Ephemeral fixture in the private test directory. No APP files, keys or users.
if (PHP_SAPI !== 'cli' || ini_get('open_basedir') !== __DIR__
    || !extension_loaded('sodium') || ini_get('allow_url_fopen')) exit(1);
umask(0077);
require __DIR__.'/Sync.php';
require __DIR__.'/reader/bundle/Manager3ReadV1.php';
$feed = sodium_crypto_sign_keypair();
$identity = sodium_crypto_sign_keypair();
$store = new Manager3Sync(__DIR__.'/reader/state',sodium_crypto_sign_publickey($feed),
    sodium_crypto_sign_publickey($identity));
$store->enroll(7);
function signedFixture(array $data,string $key): array
{
    $wire = json_encode($data,JSON_THROW_ON_ERROR);
    return [$wire,sodium_crypto_sign_detached($wire,sodium_crypto_sign_secretkey($key))];
}
$now = time();
$prefix = ['actor'=>7,'generation'=>1,'issued'=>$now];
$item = ['id'=>9,'project_key'=>'anytour','channel'=>'max','display_name'=>'Synthetic'];
$inbox = ['ok'=>true,'viewer_id'=>7,'has_more'=>false,'conversations'=>[$item+[
    'last_preview_text'=>'Synthetic','priority_reason'=>null,'next_action'=>null]]];
$detail = ['ok'=>true,'viewer_id'=>7,'conversation'=>$item,'current_source_id'=>null,
    'ghost_audit'=>null,'history'=>['mode'=>'tail','has_more'=>false],'messages'=>[]];
$view = ['schema'=>'anytour.manager3.view.v1']+$prefix;
$store->apply(...signedFixture($view+['sequence'=>1,'role'=>'manager','deadline'=>$now+30,
    'inbox'=>$inbox,'details'=>[$detail],'files'=>[]],$feed));
$login = ['schema'=>'anytour.manager3.login.v1']+$prefix+['nonce'=>bin2hex(random_bytes(32)),'expires'=>$now+30];
echo $store->login(...signedFixture($login,$identity))."\n";
if (fgets(STDIN,12) !== "revoke\n") exit(1);
$store->apply(...signedFixture($view+['sequence'=>2,'role'=>'revoked','deadline'=>0,
    'inbox'=>null,'details'=>[],'files'=>[]],$feed));
echo "revoked\n";
