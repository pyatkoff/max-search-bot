<?php
declare(strict_types=1);

/**
 * A prepared journal is a local copy of the validated reader result. The
 * original journal remains authoritative. Its existing lock is held by every
 * caller, and any change to the original invalidates the prepared result.
 */
function monitor_hook_journal_generation($stream, string $path): ?string
{
    if (!is_resource($stream) || !is_executable('/usr/bin/stat')) {
        return null;
    }
    clearstatcache(true, $path);
    $named = lstat($path);
    $opened = fstat($stream);
    if (!is_array($named) || !is_array($opened) || is_link($path)
        || $named['dev'] !== $opened['dev'] || $named['ino'] !== $opened['ino']) {
        return null;
    }
    // GNU stat includes sub-second mtime and ctime, unlike PHP fstat().
    $cmd = ['/usr/bin/stat', '-L', '--printf=%d:%i:%s:%y:%z', '--', $path];
    $proc = proc_open($cmd, [0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['file','/dev/null','a']],
        $pipes, null, ['LC_ALL'=>'C','TZ'=>'UTC']);
    if (!is_resource($proc)) {
        return null;
    }
    $generation = stream_get_contents($pipes[1], 256);
    fclose($pipes[1]);
    if (proc_close($proc) !== 0 || !is_string($generation) || strlen($generation) >= 256) {
        return null;
    }
    $prefix = $opened['dev'].':'.$opened['ino'].':'.$opened['size'].':';
    if (!str_starts_with($generation, $prefix)
        || preg_match('/\.\d{9} \+0000:[0-9 -]+:\d{2}:\d{2}\.\d{9} \+0000\z/D', $generation) !== 1) {
        return null;
    }
    return $generation;
}

function monitor_load_cursor($stream, string $path, string $bundleSha): ?array
{
    $generation = monitor_hook_journal_generation($stream, $path);
    if ($generation === null) {
        return null;
    }
    $cache = $path.'.prepared-v1.json';
    clearstatcache(true, $cache);
    if (!is_file($cache) || is_link($cache)) {
        return null;
    }
    $file = fopen($cache, 'rb');
    if (!is_resource($file)) {
        return null;
    }
    try {
        $opened = fstat($file);
        $named = lstat($cache);
        $journal = fstat($stream);
        if (!is_array($opened) || !is_array($named) || !is_array($journal)
            || $opened['ino'] !== $named['ino'] || $opened['dev'] !== $named['dev']
            || $opened['uid'] !== $journal['uid'] || ($opened['mode'] & 0777) !== 0600
            || $opened['size'] < 1 || $opened['size'] > 16000000) {
            return null;
        }
        try {
            $raw = stream_get_contents($file, 16000000);
            if (strlen($raw) !== $opened['size'] || substr($raw,64,1) !== "\n"
                || !hash_equals(hash('sha256',substr($raw,65)),substr($raw,0,64))) return null;
            $value = json_decode(substr($raw,65), true, 128, JSON_THROW_ON_ERROR);
        } catch (JsonException|TypeError) {
            return null;
        }
        $cursor = $value['cursor'] ?? null;
        if (($value['schema'] ?? null) !== 2 || ($value['php'] ?? null) !== PHP_VERSION_ID
            || ($value['bundle_sha256'] ?? null) !== $bundleSha
            || ($value['generation'] ?? null) !== $generation
            || !is_array($cursor) || array_keys($cursor) !== array_keys(monitor_history_cursor())
            || !is_int($cursor['bytes']) || $cursor['bytes'] < 0 || $cursor['bytes'] > $journal['size']
            || !is_int($cursor['lines']) || !is_int($cursor['trailingBlankLines'])
            || !is_array($cursor['attempted']) || !is_string($cursor['hash'])
            || monitor_hook_journal_generation($stream,$path) !== $generation) return null;
        // Only the engine's exact SHA-256 layout, no arbitrary objects or references.
        $encoded = base64_decode($cursor['hash'],true);
        if (!is_string($encoded) || strlen($encoded)>512 ||
            !preg_match('/\AO:11:"HashContext":5:\{i:0;s:6:"sha256";i:1;i:0;i:2;a:11:\{(?:i:[0-9];i:-?[0-9]{1,10};){10}i:10;s:64:".{64}";\}i:3;i:2;i:4;a:0:\{\}\}\z/sD',$encoded)) return null;
        try {
            $ctx = unserialize($encoded,['allowed_classes'=>[HashContext::class],'max_depth'=>3]);
            if (!$ctx instanceof HashContext || serialize($ctx)!==$encoded
                || hash_final(hash_copy($ctx))!==($value['pin']??null)) return null;
            $cursor['hash']=$ctx;
            return $cursor;
        } catch (Throwable) {
            return null;
        }
    } finally {
        fclose($file);
    }
}

function monitor_save_cursor($stream,string $path,string $bundleSha,string $generation,array $cursor):string
{
    $pin=hash_final(hash_copy($cursor['hash']));
    $ctx=base64_encode(serialize($cursor['hash']));
    // Do not mutate a referenced field in the live reader.
    unset($cursor['hash']);
    $cursor=['hash'=>$ctx]+$cursor;
    $json=json_encode(['schema'=>2,'php'=>PHP_VERSION_ID,'bundle_sha256'=>$bundleSha,
        'generation'=>$generation,'pin'=>$pin,'cursor'=>$cursor],
        JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRESERVE_ZERO_FRACTION|JSON_THROW_ON_ERROR);
    $json=hash('sha256',$json)."\n".$json;
    if (strlen($json)>16000000) return 'unavailable';
    $temp=tempnam(dirname($path),'.price-history-');
    if ($temp===false || dirname($temp)!==dirname($path)) {
        if (is_string($temp)) unlink($temp);
        return 'unavailable';
    }
    try {
        if (!chmod($temp,0600) || file_put_contents($temp,$json)!==strlen($json)
            || monitor_hook_journal_generation($stream,$path)!==$generation) return 'changed';
        return rename($temp,$path.'.prepared-v1.json')?'prepared':'unavailable';
    } finally {
        if (is_file($temp)) unlink($temp);
    }
}

function monitor_hook_prepared_history($stream,string $path,string $bundleSha,?array &$cursor=null):?array
{
    $cursor=monitor_load_cursor($stream,$path,$bundleSha);
    return $cursor!==null && $cursor['bytes']===fstat($stream)['size'] ? monitor_history_result($cursor) : null;
}

function monitor_hook_prepare_history($stream,string $path,string $bundleSha,?int $stop=null,?string $installed=null):string
{
    // Reserve 20 seconds for checkpoint serialization, fs operations and process shutdown.
    $stop??=hrtime(true)+80000000000;
    $generation=monitor_hook_journal_generation($stream,$path);
    if ($generation===null) return 'unavailable';
    if (monitor_hook_prepared_history($stream,$path,$bundleSha,$cursor)!==null) return 'current';
    // Only the existing preparer can transfer a *complete* cursor. A partial
    // checkpoint of this version always resumes here under the same lock.
    if ($cursor===null && $installed!==null) {
        $cursor=monitor_hook_previous_cursor($stream,$path,$bundleSha,$installed);
    }
    if ($cursor===null || $cursor['bytes']<fstat($stream)['size']) {
        $cursor??=monitor_history_cursor();
        if($cursor['bytes']===0)rotationScan($stream,$cursor,$path);
        monitor_history_scan($stream,$cursor,$stop);
    }
    $status=monitor_save_cursor($stream,$path,$bundleSha,$generation,$cursor);
    if ($status!=='prepared') return $status;
    if ($cursor['bytes']<fstat($stream)['size']) return 'partial';
    return monitor_hook_prepared_history($stream,$path,$bundleSha)===monitor_history_result($cursor)
        && monitor_hook_journal_generation($stream,$path)===$generation ? 'prepared' : 'changed';
}

/** The audited live XML prefix includes the complete history validator,
 * replay policy, TV1582 checks and cursor codec. The reviewed READY-mode
 * transition alters only the live renderer tuple and its embedded contract.
 * Any other prefix must rebuild. No reader accepts an old SHA directly. */
function monitor_hook_previous_cursor($stream,string $path,string $bundleSha,string $installed):?array
{
    if (realpath($installed)!==$installed || !is_file($installed)) return null;
    $source=file_get_contents($installed,false,null,0,2000001);
    if (!is_string($source) || strlen($source)>2000000 || hash('sha256',$source)!==$bundleSha) return null;
    // Exact audited reader-prefix successors only. The owner exclusion adds the
    // renderer hash/policy, not a journal parser, receipt validator or replay rule.
    $offset=strpos($source,'function monitor_hook_prepare_history(');
    if ($offset===958581 && hash('sha256',substr($source,0,$offset))==='9815b0799b1e4890ec7dc8563440d0f2baeff1e14b9f839c58a270ca65825407') {
        $previous='262ff7bb335dfda6c11d97798c071e87cd64e5667252094bd99c48348c01142e';
    } elseif ($offset===962473 && hash('sha256',substr($source,0,$offset))==='524d0300ba22c958348b933791c3c44514f7b9417e2ff58a585ae009294bdcdb') {
        $previous='5fb0e2006aace883125f23b53592cab6a0375a60acf9fff33db325c1e852c778';
    } elseif ($offset===963091 && hash('sha256',substr($source,0,$offset))==='06d33a1f17203416a0ebde844b5ba84274bda03c64fe9efe3bf17dbed9d0e8ac') {
        // Read-only verifier batches only; identical journal reader prefix and format.
        $previous='b9433412a6e8f73e068837cdce9993fad9e1831181be4356ea2767e20ebda837';
    } elseif ($offset===968153 && hash('sha256',substr($source,0,$offset))==='a43e517b40b638038020324f4fa77d4da27af73701c62d527894d4cb53391324') {
        // Reviewed reader-first successor. Schema-1 rows retain their original
        // decoder, physical offsets and hash; only new schema-2 deltas add decoding.
        $previous='f7d511dc9a049c78e162dd02454a123a991265c37b80a12a45e9f9e16ab6e2ff';
    } elseif ($offset===970393 && hash('sha256',substr($source,0,$offset))==='e033c2c0ba6d556626fd195be9a6a58816e5727ab6233d60cce2e3921d5130f6') {
        // Telegram copy eligibility only. The reader and replay rules are unchanged.
        $previous='c43d0a0e842fc69f63393cbcc6fa8943e08477abf4a8999e6c7f81b6d280c2b0';
    } elseif ($offset===971583 && hash('sha256',substr($source,0,$offset))==='81ddc0db104f1914d847f1d7761dbc25be0b3ba4e69670a9372d005f8cae8a71') {
        // Filter five misdirected Telegram offers only. Journal format and replay are unchanged.
        $previous='1595166c9ed5816bedf7f9add0fdaeb8ad2053fa37105ec2fa8abf7d8125b28a';
    } elseif ($offset===996919 && hash('sha256',substr($source,0,$offset))==='6606566cd5c1044270fabc78ab83ed8ea821bb8f6081372c08a53815532c6f37') {
        // Exact same reader prefix: two refusal classifications and one
        // registered native receipt change only Telegram delivery below it.
        $previous='4b25e632686613092d537538d0821c7aab97bdaf2119f0cb8c79ba210f15184e';
    } elseif ($offset===1001933 && hash('sha256',substr($source,0,$offset))==='17b8d9e74a4a39c4c44925db2078c0e3215ef7827915295300cfd3466edba4f1') {
        // Same exact owner-exclusion reader prefix; decision-order changes only Telegram delivery below it.
        $previous='37368747aa1a79e20d25038a71d89493ba605bcce9a33833ac7c54af26f7d9d0';
    } elseif ($offset===1002568 && hash('sha256',substr($source,0,$offset))==='7a1375c9e0ed7797c9475823fff3d7ab68c1f37e1f2858f9fb46316501b8445d') {
        // Renderer-only transition. All journal records and pending edits are retained.
        $previous='53a2130629b1d58b3ecf7d942e326ae23980dfb95951f6f31d47d93d4d2c3447';
    } elseif ($offset===1040607 && hash('sha256',substr($source,0,$offset))==='b007e46bc67dece2ddc4f44e5e2ae2ad8f7bcedc20a6c391f0ba5b061d5dade8') {
        // Same typed reader and immutable history. Only the additional Telegram editor changes.
        $previous='1de48697914d5856bccba2ff965d294127c16994c5f13079d7f4791d4b2b0dfb';
    } elseif ($offset===1043965 && hash('sha256',substr($source,0,$offset))==='8c396286a6f2cd8a1e9c4309f7c6e71bec49e7399021454db3d94e67580a1dbe') {
        // MAX170 renderer compatibility. The history reader and replay policy are unchanged.
        $previous='22d2a8488456003e2912b912e7bf93ac23f74c72e26bcb99e19d9019e199943b';
    } elseif ($offset===1044931 && hash('sha256',substr($source,0,$offset))==='c125322d9fc113c749047affce973f090c015bae9ef25a25de4d036b289994ec') {
        // Price-only advertising changes no journal format, decoder or replay rule.
        $previous='6aeb7df81b3e66d79e635c13580f03fcb579d6beded0213ff8f0be24fd5952be';
    } elseif ($offset===1046711 && hash('sha256',substr($source,0,$offset))==='8b03b661d5b793fa9c2eab6876a70b84f6b2a01f476ff94e313c2cfb8854674c') {
        // The owner archive leaves journal encoding, proof and replay unchanged.
        $previous='3fb0bc81c98723c18eab340e686755355262517415d60b69e552c9530acfdb66';
    } else return null;
    if ($bundleSha===$previous) return null;
    $history=monitor_hook_prepared_history($stream,$path,$previous,$prior);
    if ($history===null || $history['pin']['lines']<1 || $history['trailing_blank_lines']!==0) return null;
    return $prior;
}

/** Lifetime is one native CLI invocation, strictly inside the journal's exclusive lock. */
final class MonitorJournalWriter
{
    private static ?self $active=null;
    private bool $dirty=false;
    // New codec is off by default. Only the exact READY CLI may enable it.
    private bool $compact=false;
    private int $deltaCount=15;
    private int $deltaBytes=0;

    private function __construct(private $stream,private string $path,private string $bundle,
        private string $generation,private array $cursor) {}

    public static function read($stream,string $path,string $bundle,array &$out):array
    {
        self::$active=null;
        $generation=monitor_hook_journal_generation($stream,$path);
        $prepared=hook_measure($out,'journal_prepared_read',static function()use($stream,$path,$bundle,&$cursor){
            return monitor_hook_prepared_history($stream,$path,$bundle,$cursor);
        });
        $out['journal_preparation']=$prepared===null?'miss':'hit';
        $out['journal_resume_bytes']=$cursor['bytes']??0;
        monitor_price_require($prepared!==null && $generation!==null,'hook_journal_preparation_required');
        monitor_price_require(monitor_hook_journal_generation($stream,$path)===$generation
            && $cursor['bytes']===fstat($stream)['size'],'hook_journal_changed_stop');
        self::$active=new self($stream,$path,$bundle,$generation,$cursor);
        return $prepared;
    }

    public static function enableCompact($stream):void
    {
        $writer=self::$active;
        monitor_price_require($writer!==null && $writer->stream===$stream
            && ($writer->cursor['last']['schema']??null)===1
            && $writer->cursor['tv1582']===null,'hook_delta_not_admitted');
        $writer->compact=true;
    }

    /** Full anchor first, after max 15 deltas or 4 MiB; same fsync per append. */
    public static function physicalLine($stream,string $raw):string
    {
        $writer=self::$active;
        if($writer===null||$writer->stream!==$stream||!$writer->compact
            ||$writer->deltaCount>=15||$writer->deltaBytes>=4194304)return $raw;
        try{
            $compact=jdEncode(jdRaw($writer->cursor['last']),$raw);
            return $writer->deltaBytes+strlen($compact)<=4194304?$compact:$raw;
        }catch(Throwable){return $raw;}
    }

    public static function beforeAppend($stream):void
    {
        $writer=self::$active;
        if ($writer!==null && $writer->stream===$stream) {
            monitor_price_require(monitor_hook_journal_generation($stream,$writer->path)===$writer->generation,
                'hook_journal_changed_stop');
        }
    }

    /** Called only after a successful durable append. A cache failure must never retry that write. */
    public static function appended($stream,string $raw):void
    {
        $writer=self::$active;
        if ($writer===null || $writer->stream!==$stream) return;
        self::$active=null;
        try {
            if ($writer->cursor['bytes']+strlen($raw)!==fstat($stream)['size']) return;
            monitor_history_accept($writer->cursor,$raw);
            if(str_starts_with($raw,'{"schema":2,"kind":"delta",')){
                ++$writer->deltaCount;$writer->deltaBytes+=strlen($raw);
            }else{$writer->deltaCount=0;$writer->deltaBytes=0;}
            $writer->dirty=true;
            $writer->generation=monitor_hook_journal_generation($stream,$writer->path)??'';
            if ($writer->generation!=='') self::$active=$writer;
        } catch (Throwable) {
            // Only the preparer may rebuild a missing checkpoint.
        }
    }

    public static function finish($stream):void
    {
        $writer=self::$active;
        if($writer!==null && $writer->dirty && $writer->stream===$stream && $writer->compact && $writer->deltaCount>0){
            // Preserve a full terminal anchor for old read-only tail consumers.
            // No retry on failure; the last durable logical evidence remains intact.
            $writer->compact=false;
            hook_append($stream,$writer->cursor['last']);
            $writer=self::$active;
        }
        self::$active=null;
        if ($writer===null || !$writer->dirty || $writer->stream!==$stream) return;
        try {
            monitor_save_cursor($stream,$writer->path,$writer->bundle,$writer->generation,$writer->cursor);
        } catch (Throwable) {
            // A missing generation is always a cache miss.
        }
    }
}

/** Called only under the journal lock, before the first physical line.
 * A rotation marker is never a substitute for either the sealed replay
 * index or the full original anchor. No seed is required for legacy files.
 */
function rotationScan($stream,array &$cursor,string $journal,?string $staged=null):void {
    $why='hook_journal_rotation_invalid';
    monitor_price_require(($cursor['bytes']??null)===0&&($cursor['lines']??null)===0
        &&$cursor['last']===null&&$cursor['attempted']===[]&&rewind($stream),$why);
    $line=fgets($stream,513);
    if(!is_string($line)||!str_starts_with($line,'{"schema":2,"kind":"rotation"')){
        monitor_price_require(rewind($stream),$why);
        return;
    }
    monitor_price_require(preg_match('/\A\{"schema":2,"kind":"rotation","archive":"([a-f0-9]{64})","seed_sha256":"([a-f0-9]{64})"\}\n\z/D',$line,$m)===1,$why);
    $root=$journal.'.archives';
    $epoch=$root.'/epoch-'.$m[1];
    $path=$epoch.'/seed.json';
    clearstatcache(true);
    $s=fstat($stream);
    monitor_price_require($staged===null||$staged===$epoch.'/next',$why);
    $active=$staged??$journal;
    $j=@lstat($active);
    monitor_price_require(is_array($s)&&is_array($j)&&realpath($active)===$active
        &&$s['ino']===$j['ino']&&$s['dev']===$j['dev']&&$s['nlink']===1,$why);
    foreach([$root,$epoch,$path] as $p){
        $n=@lstat($p);
        monitor_price_require(is_array($n)&&realpath($p)===$p&&$n['uid']===$s['uid']
            &&$n['mode']===($p===$path?0100600:0040700),$why);
    }
    monitor_price_require($n['nlink']===1&&$n['size']>0&&$n['size']<=16000000,$why);
    $fp=@fopen($path,'rb');
    monitor_price_require(is_resource($fp),$why);
    try{
        $opened=fstat($fp);
        monitor_price_require($opened['ino']===$n['ino']&&$opened['dev']===$n['dev'],$why);
        $raw=stream_get_contents($fp,16000001);
    }finally{fclose($fp);}
    monitor_price_require(is_string($raw)&&strlen($raw)===$n['size']&&hash('sha256',$raw)===$m[2],$why);
    $seed=json_decode($raw,true,128,JSON_THROW_ON_ERROR);
    monitor_price_require(is_array($seed)&&array_keys($seed)===['archive','bytes','lines','attempted',
        'tv1582ClosedCycle','tv1582Hold','anchor_sha256']&&jdRaw($seed)===$raw&&$seed['archive']===$m[1]
        &&is_int($seed['bytes'])&&is_int($seed['lines'])&&$seed['lines']>0&&$seed['bytes']>=$seed['lines']
        &&is_array($seed['attempted'])&&($seed['tv1582ClosedCycle']===null||is_array($seed['tv1582ClosedCycle']))
        &&($seed['tv1582Hold']===null||is_array($seed['tv1582Hold'])),$why);
    foreach($seed['attempted'] as $run=>$value){
        monitor_price_require($value===true&&is_string($run)
            &&preg_match('/\Arun:(?:[1-9][0-9]{0,19}|native-top500:[a-f0-9]{64})\z/D',$run)===1,$why);
    }
    $anchor=fgets($stream,5000001);
    monitor_price_require(is_string($anchor)&&hash('sha256',$anchor)===$seed['anchor_sha256'],$why);
    $fresh=monitor_history_cursor();
    foreach(['attempted','tv1582ClosedCycle','tv1582Hold'] as $field)$fresh[$field]=$seed[$field];
    hash_update($fresh['hash'],$line);$fresh['bytes']=strlen($line);$fresh['lines']=1;
    monitor_history_accept($fresh,$anchor);
    monitor_price_require(($fresh['last']['schema']??null)===1&&jdRaw($fresh['last'])===$anchor
        &&$fresh['attempted']===$seed['attempted']&&$fresh['trailingBlankLines']===0
        &&$fresh['bytes']===ftell($stream),$why);
    $cursor=$fresh;
}

function monitor_read_rotatable_history($stream,string $path):array {
    $cursor=monitor_history_cursor();
    rotationScan($stream,$cursor,$path);
    monitor_history_scan($stream,$cursor);
    return monitor_history_result($cursor);
}
