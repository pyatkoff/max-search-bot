<?php
declare(strict_types=1);
require_once __DIR__.'/monitor-price-journal-delta-tail.php';

/**
 * The planner keeps its rb reader locked. The native publisher must already
 * own the original exclusive r+b handle. Discard all results if Finish fails.
 * A native confirmation by TV is NOT proof for a different publication.
 */
function tgHistoryOpen($journal): void { TelegramPriceHistory::open($journal); }
function tgHistory(array $spec): array { return TelegramPriceHistory::read($spec); }
function tgHistoryFinish(): void { TelegramPriceHistory::finish(); }

final class TelegramPriceHistory
{
    private const ROOT='/var/www/anytoour/data/channel-post-operations';
    private const PARENT=self::ROOT.'/monitor-price-after-collection-v1.jsonl';
    private const REVISIONS=self::ROOT.'/promoted-hotel-price-revisions-v1';
    private static ?self $current=null;
    private array $state,$entries,$parentPin,$dirPin,$seen=[];
    private string $digest;
    private string $mode='rb';

    private static function need(bool $ok,string $why): void
    {
        if (!$ok) throw new RuntimeException('tg_history_'.$why);
    }

    private static function pin(string $path,bool $directory=false): array
    {
        clearstatcache(true);
        self::need(realpath($path)===$path && !is_link($path) && is_readable($path),'path');
        $s=lstat($path);
        self::need(is_array($s) && ($directory
            ? (($s['mode'] & 0170077)===0040000 && is_executable($path))
            : (($s['mode'] & 0170000)===0100000 && $s['nlink']===1 && $s['size']>=3)), 'stat');
        return array_intersect_key($s,array_flip(['dev','ino','size','mtime','ctime','mode','nlink','uid','gid']));
    }

    private static function check($fp,string $path,array $pin,string $mode='rb'): void
    {
        self::need(is_resource($fp) && stream_get_meta_data($fp)['mode']===$mode
            && self::pin($path)===$pin,'changed');
        $actual=fstat($fp);
        self::need(is_array($actual) && array_intersect_key($actual,$pin)===$pin,'handle');
    }

    private function tail(): string
    {
        $fp=$this->journal;
        self::check($fp,self::PARENT,$this->parentPin,$this->mode);
        $pos=ftell($fp);
        self::need(is_int($pos),'position');
        try {
            $size=$this->parentPin['size'];
            $offset=max(0,$size-4194304);
            self::need(fseek($fp,$offset)===0,'seek');
            $bytes=stream_get_contents($fp,4194305);
            self::need(is_string($bytes) && strlen($bytes)===$size-$offset && str_ends_with($bytes,"\n"),'tail');
            $last=strrpos($bytes,"\n",-2);
            self::need(!$offset || $last!==false,'tail_long');
            self::check($fp,self::PARENT,$this->parentPin,$this->mode);
            return substr($bytes,$last===false ? 0 : $last+1);
        } finally {
            self::need(fseek($fp,$pos)===0,'restore');
        }
    }

    private function __construct(private $journal,?array $writerState=null,?array $readyReceipt=null)
    {
        self::need(PHP_SAPI==='cli' && PHP_INT_SIZE===8,'cli');
        $this->parentPin=self::pin(self::PARENT);
        if($writerState!==null)$this->mode='r+b';
        self::check($journal,self::PARENT,$this->parentPin,$this->mode);
        if($writerState===null)self::need(flock($journal,LOCK_SH|LOCK_NB),'busy');
        else $this->checkWriter();
        $tail=$this->tail();
        $this->digest=hash('sha256',$tail);
        $state=json_decode($tail,true,64,JSON_THROW_ON_ERROR);
        if(is_array($state)&&($state['schema']??null)===2){
            [$physical,$logical]=jdTail($journal,$this->parentPin['size']);
            self::need(hash_equals($this->digest,hash('sha256',$physical)),'delta_tail_changed');
            self::check($journal,self::PARENT,$this->parentPin,$this->mode);
            $state=json_decode($logical,true,64,JSON_THROW_ON_ERROR);
        }
        self::need($writerState===null || $state===$writerState,'state_changed');
        self::need(($state['schema']??null)===1 && array_key_exists('pending',$state)
            && $state['pending']===null && !isset($state['xml_pending']) && !isset($state['feed_batch']),'cycle');
        if($readyReceipt===null){
            $cycle=$state['nightly_cycle']??null;
            $at=$cycle['finished_at']??null;
            self::need(in_array($cycle['state']??null,['completed','budget_exhausted'],true)
                && is_string($at) && ($t=strtotime($at))!==false && gmdate('c',$t)===$at && $t<=time(),'cycle');
        }else{
            // Private copy guard only. No ordinary reader or native bootstrap uses this branch.
            self::need($writerState!==null&&price_ready_pass_matches($state,$readyReceipt,hash_file('sha256',__FILE__))
                &&$readyReceipt['admit_until']>time(),'ready_cycle');
        }
        foreach (['completed','telegram_pending','telegram_confirmed','holds'] as $name)
            self::need(is_array($state[$name]??null),'state');
        self::need(!array_key_exists('telegram_verify',$state)||is_array($state['telegram_verify']),'verify');
        $this->state=$state;
        $this->dirPin=self::pin(self::REVISIONS,true);
        $names=scandir(self::REVISIONS,SCANDIR_SORT_NONE);
        self::need(is_array($names) && self::pin(self::REVISIONS,true)===$this->dirPin,'directory');
        $this->entries=array_fill_keys($names,true);
    }

    public static function open($journal): void
    {
        self::need(self::$current===null,'already_open');
        self::$current=new self($journal);
    }

    // A second read handle must be blocked by the caller's existing lock.
    // Reassert EX on the original descriptor only. Never downgrade or unlock it.
    private function checkWriter(): void
    {
        $probe=fopen(self::PARENT,'rb');
        self::need(is_resource($probe),'probe');
        try {
            self::check($probe,self::PARENT,$this->parentPin);
            self::need(!flock($probe,LOCK_SH|LOCK_NB,$blocked) && $blocked===1
                && flock($this->journal,LOCK_EX|LOCK_NB),'writer_lock');
        } finally { fclose($probe); }
    }

    public static function openWriter($journal,array $state): void
    {
        self::need(self::$current===null,'already_open');
        self::$current=new self($journal,$state);
    }

    // A later advert edit does not replace the per-publication legacy file.
    // Check that file against its original pinned caption, never as the new proof.
    public static function afterConfirmed(array $spec,int $publication,int $version,bool $copyJournal=false): array
    {
        $ctx=self::$current;
        self::need($ctx!==null && $ctx->mode==='r+b' && $publication>0 && $version>0,'writer');
        if(!empty($spec['previous_price'])){
            $prev=$ctx->revision($publication);
            $base=$prev['new_version']??null;
            if(!is_int($base) || $base<1 || $base>=$version)return self::held('prior_mismatch');
            $version=$base;
        }
        $spec['version']=$version;
        $spec['version_id']=$version;
        $spec['publication_id']=$publication;
        return $ctx->lookup($spec,$copyJournal);
    }

    private function revision(int $pub): ?array
    {
        $name=$pub.'.json';
        $path=self::REVISIONS.'/'.$name;
        clearstatcache(true);
        if (!isset($this->entries[$name])) {
            self::need(!is_link($path) && !file_exists($path) && self::pin(self::REVISIONS,true)===$this->dirPin,'appeared');
            $this->seen[$pub]=null;
            return null;
        }
        $pin=self::pin($path);
        self::need($pin['size']<=4096,'length');
        $fp=fopen($path,'rb');
        self::need(is_resource($fp),'open');
        try {
            self::need(flock($fp,LOCK_SH|LOCK_NB),'child_busy');
            self::check($fp,$path,$pin);
            $raw=stream_get_contents($fp,4097);
            self::need(is_string($raw) && strlen($raw)===$pin['size'],'short');
            self::check($fp,$path,$pin);
            $this->seen[$pub]=[$pin,hash('sha256',$raw)];
            $r=json_decode($raw,true,16,JSON_THROW_ON_ERROR);
            self::need(is_array($r),'record');
            return $r;
        } finally {
            fclose($fp);
        }
    }

    private static function held(string $reason): array
    {
        return ['status'=>'held','prior'=>null,'reason'=>$reason];
    }

    private function lookup(array $s,bool $copyJournal=false): array
    {
        $tv=$s['tv']??null;
        $mid=$s['mid']??null;
        $pub=$s['publication_id']??$s['publication']??null;
        $ver=$s['version_id']??$s['version']??null;
        $channel=match($s['cid']??null){6=>'anytour',10=>'any_toour',default=>null};
        if (!is_int($tv) || $tv<1 || !is_int($mid) || $mid<1 || !is_int($pub) || $pub<1
            || !is_int($ver) || $ver<1 || $channel===null || ($s['url']??null)!=='https://t.me/'.$channel.'/'.$mid
            || ($s['publication']??$pub)!==$pub || ($s['version']??$ver)!==$ver)
            return self::held('history_binding');
        if (isset($s['hold'])) return self::held('roster_hold');
        foreach (['telegram_pending','telegram_verify','holds'] as $field) {
            if (!array_key_exists($tv,$this->state[$field]??[])) continue;
            // Under the exclusive writer lock inspect the copy's own revision even
            // when the original is held. This is not a release of the original.
            if ($field==='holds' && $copyJournal && $this->mode==='r+b' && isset($s['previous_price'])
                && ($this->state['holds'][$tv]['reason']??null)==='unconfirmed_provider_attempt_unchanged') {
                $copy=TelegramCopyRoster::all()[$tv]??null;
                if ($copy && !isset($copy['hold']) && $copy['publication']===$pub && $copy['mid']===$mid
                    && $copy['url']===$s['url'] && $copy['text']===$s['text']
                    && $copy['previous_price']===$s['previous_price']) continue;
            }
            return self::held('native_'.$field);
        }
        if (array_key_exists('tv'.$tv.'_hold',$this->state)) return self::held('native_hold');
        // Original Telegram confirmations and completed pairs bind to the original post.
        // Never translate them into a prior for a moved destination or a new roster.
        if (!isset($s['previous_price']) && (array_key_exists($tv,$this->state['telegram_confirmed'])
            || array_key_exists($tv,$this->state['completed']))) return self::held('native_history_unexpected');
        return $this->prior($s,$pub,$tv,$ver);
    }

    /** Explain a hold independently of the ad copy journal. Always retain the
     * hold and never expose the prior proof in this diagnostic result. */
    public static function explain(array $s,Closure $classify):array
    {
        $ctx=self::$current;
        $result=self::read($s);
        self::need($ctx!==null && ($result['status']??null)==='held'
            && in_array($result['reason'],['native_telegram_pending','native_telegram_verify','native_holds'],true),
            'diagnostic_scope');
        $tv=$s['tv']; $pub=$s['publication_id']; $ver=$s['version_id'];
        $original=$result['reason'];
        if($original==='native_holds'){
            $original=$classify($s,$ctx->state['holds'][$tv]);
            self::need(in_array($original,['max_refused','max_rechecked','original_other','original_unresolved'],true),'classification');
        }
        $r=$ctx->prior($s,$pub,$tv,$ver);
        return ['status'=>'held','origin'=>$original,'destination'=>$r['reason']??$r['status']];
    }

    private function prior(array $s,int $pub,int $tv,int $ver):array
    {
        $r=$this->revision($pub);
        if ($r===null) return !empty($s['previous_price']) ? self::held('prior_missing') : ['status'=>'clear','prior'=>null];
        if (($r['state']??null)==='started') return self::held('prior_unknown');
        if (($r['state']??null)==='provider_verified') return self::held('prior_public_pending');
        $keys=['state','platform','hotel','url','version','at','next_hash','new_version'];
        if (count($r)!==count($keys) || array_diff($keys,array_keys($r))
            || $r['state']!=='verified' || $r['platform']!=='telegram' || $r['hotel']!==$tv || $r['url']!==$s['url']
            || $r['new_version']!==$ver || !is_int($r['version']) || $r['version']<1 || $r['version']>=$ver
            || !is_int($r['at']) || $r['at']<1 || intdiv($r['at'],1000)>time()
            || ($s['previous_price']??null)!==true || !is_string($r['next_hash'])
            || !preg_match('/\A[a-f0-9]{64}\z/D',$r['next_hash']) || ($s['text']??null)!==$r['next_hash'])
            return self::held('prior_mismatch');
        return ['status'=>'verified','prior'=>$r];
    }

    /** Only return the verified prior for the exact already-admitted copy.
     * This read-only gate grants no edit; plan and pre-intent check the public
     * version and current selection. The original native hold is untouched. */
    private static function readyDecisionPrior(array $state,array $s,array $prior,array $price):bool
    {
        $tv=$s['tv'];$receipt=$state['ready_cycle']['receipt']??null;$start=isset($receipt['started_at'])?strtotime($receipt['started_at']):false;
        return is_array($receipt) && price_ready_pass_matches($state,$receipt)
            && !isset($state['telegram_ads']['pending'][$tv]) && !isset($state['telegram_ads']['held'][$tv])
            && !isset($state['telegram_withdrawal'][$tv]) && is_int($start)
            && is_int($prior['at']??null) && $start>intdiv($prior['at'],1000)
            && intdiv($prior['at'],1000)>=tg279Epoch($prior['observed_at'])
            && price_ready_pass_sha($prior['terms_sha256']??null)
            && ($state['telegram_ads']['confirmed'][$tv]??null)===$prior
            && $receipt['admit_until']>time() && tg279Epoch($price['observed_at'])<=tg279Epoch($prior['observed_at'])
            && tg279Epoch($price['observed_at'])>time()-129600;
    }

    /** The normal history reader stays closed on every partial operation.
     * Read only this separate publication under the original exclusive lock.
     * A confirmed successor must still have its own unchanged legacy baseline. */
    public static function partialCopyPrior($lock,array $state,array $s,array $proof,array $price,array $row):?array
    {
        self::need(isset($proof['copy_binding'])&&TelegramDeliveryRoutes::maxOnlyMatches($s,$state,$proof,$price),'copy_proof');
        self::need(self::$current===null,'already_open');
        self::$current=new self($lock,$state,$state['ready_cycle']['receipt']);
        try{
            $tv=$s['tv'];$ads=$state['telegram_ads'];$pub=$s['publication'];$ver=(int)$row['version_id'];
            self::need($pub===(int)$row['publication_id']&&$ver>0,'copy_identity');
            TelegramPricePreview::verifyPins($ads['baseline']);
            $confirmed=$ads['confirmed'][$tv]??null;
            if(array_key_exists($tv,$ads['confirmed']??[])){
                self::need(is_array($confirmed)&&($confirmed['tv']??null)===$tv&&($confirmed['mid']??null)===$s['mid']
                    &&($confirmed['publication_id']??null)===$pub&&($confirmed['new_version']??null)===$ver
                    &&($confirmed['state']??null)==='verified'&&($confirmed['url']??null)===$s['url']
                    &&($confirmed['platform']??null)==='telegram'&&price_ready_pass_sha($confirmed['record_id']??null)
                    &&$confirmed['record_id']!==$price['record_id']
                    && (tg279Epoch($confirmed['observed_at'])<tg279Epoch($price['observed_at'])
                        || self::readyDecisionPrior($state,$s,$confirmed,$price)),'copy_receipt');
                if($s['previous_price']){
                    $base=self::$current->revision($pub)['new_version']??null;
                    self::need(is_int($base)&&$base>0&&$base<$ver,'copy_revision');$ver=$base;
                }
            }else TelegramPricePreview::historyKey($s,$row,$ads['baseline']);
            $history=self::$current->prior($s,$pub,$tv,$ver);
            self::need($history['status']===($s['previous_price']?'verified':'clear')
                &&(!array_key_exists($tv,$ads['previous']??[])
                    || ($history['prior']!==null&&$ads['previous'][$tv]===$history['prior'])),'copy_prior');
            return $confirmed??$history['prior'];
        }finally{self::finish();}
    }

    public static function read(array $spec,bool $copyJournal=false): array
    {
        $ctx=self::$current;
        if ($ctx===null || !is_resource($ctx->journal)) return self::held('history_closed');
        try { return $ctx->lookup($spec,$copyJournal); }
        catch (Throwable) { return self::held('history_unreadable'); }
    }

    public static function finish(): void
    {
        $ctx=self::$current;
        self::$current=null;
        self::need($ctx!==null,'closed');
        if($ctx->mode==='r+b')$ctx->checkWriter();
        $seen=$ctx->seen;
        foreach ($seen as $pub=>$proof) {
            if ($proof===null) {
                $path=self::REVISIONS.'/'.$pub.'.json';
                clearstatcache(true);
                self::need(!is_link($path) && !file_exists($path),'appeared');
            } else {
                $ctx->revision($pub);
                self::need($ctx->seen[$pub]===$proof,'child_changed');
            }
        }
        self::need(self::pin(self::REVISIONS,true)===$ctx->dirPin
            && hash('sha256',$ctx->tail())===$ctx->digest,'changed');
    }
}
