<?php
declare(strict_types=1);
require_once __DIR__.'/DiagnosticLogger.php';

/**
 * Host-local wakeup only. A matching signal can never authorize a read.
 * The owner and host leases expire on close, including a disconnected FPM worker.
 */
final class ManagerGhostSignal
{
    private const SLOTS=3;
    private const OWNER_BUCKETS=64;
    private const TOPIC_BYTES=32;
    private const WINDOW_NS=700000000;
    private const TICK_US=15000;
    // Reserve delivery time before five seconds if the publisher cannot
    // reach this host. Only the hold spanning this one instant may check.
    private const CHECK_AT_MS=4740;
    private const FINAL_READ_US=40000;

    private function __construct(private $owner,private $slot,private int $deadline){}

    public function __destruct()
    {
        try{@ftruncate($this->slot,0);}
        catch(Throwable $ignored){/* A subsequent lease always resets its marker. */}
        finally{fclose($this->slot);fclose($this->owner);}
    }

    /** Subscribe before the first DB check. Bucket collisions simply use ordinary polling. */
    public static function listen(int $cid,int $manager): ?self
    {
        if($cid<1||$manager<1||session_status()===PHP_SESSION_ACTIVE)return null;
        try{
            $dir=self::directory();
            if($dir===null)return null;
            $owner=self::open($dir.'owner_'.($manager%self::OWNER_BUCKETS),true);
            if(!$owner)return null;
            for($i=0;$i<self::SLOTS;++$i){
                $slot=self::open($dir.'slot_'.$i,true);
                if(!$slot)continue;
                if(!@ftruncate($slot,0)||@fwrite($slot,self::topic($cid))!==self::TOPIC_BYTES||!@fflush($slot))return null;
                return new self($owner,$slot,hrtime(true)+self::WINDOW_NS);
            }
        }catch(Throwable $ignored){/* A failed lease must not affect the short read. */}
        return null;
    }

    /** Called only after commit. Mark a fixed byte without waiting on the reader's lease. */
    public static function notify(int $cid): void
    {
        if($cid<1)return;
        try{
            $dir=self::directory();
            if($dir===null)return;
            $topic=self::topic($cid);
            for($i=0;$i<self::SLOTS;++$i){
                $slot=self::open($dir.'slot_'.$i,false);
                if(!$slot)continue;
                try{
                    if(@fread($slot,self::TOPIC_BYTES)===$topic&&@fseek($slot,self::TOPIC_BYTES)===0)@fwrite($slot,'!');
                }finally{fclose($slot);}
            }
        }catch(Throwable $ignored){/* A missing wakeup is covered by the final DB check. */}
    }

    /** True only after sleeping. A signal in the subscription race gets an immediate recheck. */
    public function wait(?int $receivedMs=null,?Closure $stillPending=null): bool
    {
        $slept=false;
        try{
            $check=null;
            $end=$this->deadline;
            if($receivedMs!==null&&$stillPending!==null){
                $until=$receivedMs+self::CHECK_AT_MS-(int)floor(microtime(true)*1000);
                // A notification can be lost between the one indexed probe and
                // the authorized final read. Leave 160 ms for the browser.
                $untilFinal=$until+100;
                if($untilFinal>0)$end=min($end,hrtime(true)+$untilFinal*1000000);
                if($until>0&&$until<=intdiv(self::WINDOW_NS,1000000)){
                    $target=hrtime(true)+$until*1000000;
                    if($target+self::FINAL_READ_US*1000<$end)$check=$target;
                }
            }
            while(!connection_aborted()&&session_status()!==PHP_SESSION_ACTIVE){
                $now=hrtime(true);
                $remaining=intdiv($end-$now,1000);
                if($remaining<=0||(@fstat($this->slot)['size']??null)!==self::TOPIC_BYTES)break;
                if($check!==null){
                    if($now>=$check){
                        $check=null;
                        if($remaining>self::FINAL_READ_US&&!$stillPending())break;
                        continue;
                    }
                    $remaining=min($remaining,max(1,intdiv($check-$now,1000)));
                }
                usleep(min(self::TICK_US,$remaining));
                $slept=true;
            }
        }catch(Throwable $ignored){/* Always recheck authorized state on a storage failure. */}
        return $slept;
    }

    private static function topic(int $cid): string
    {
        return hash('sha256','manager_ghost_signal_v1:'.$cid,true);
    }

    private static function directory(): ?string
    {
        $log=DiagnosticLogger::filePath();
        if($log==='')return null;
        $dir=dirname($log);
        clearstatcache(true,$dir);
        $stat=@lstat($dir);
        if(!$stat||($stat['mode']&0170077)!==0040000
            ||(function_exists('posix_geteuid')&&$stat['uid']!==posix_geteuid()))return null;
        return $dir.'/manager_ghost_signal_';
    }

    /** @return resource|false Only single-link private regular files. Never create on notify. */
    private static function open(string $path,bool $lease)
    {
        clearstatcache(true,$path);
        $stat=@lstat($path);
        if($stat===false&&!$lease)return false;
        if($stat!==false&&($stat['mode']&0170000)!==0100000)return false;
        $mask=umask(0077);
        try{$handle=@fopen($path,$lease?'c+b':'r+b');}finally{umask($mask);}
        if(!$handle)return false;
        clearstatcache(true,$path);
        $named=@lstat($path);
        $opened=@fstat($handle);
        if(!$named||!$opened||($named['mode']&0170000)!==0100000||($opened['mode']&0077)!==0
            ||$opened['nlink']!==1||$named['dev']!==$opened['dev']||$named['ino']!==$opened['ino']
            ||($lease&&!@flock($handle,LOCK_EX|LOCK_NB))){
            fclose($handle);
            return false;
        }
        return $handle;
    }
}
