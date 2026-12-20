<?php
declare(strict_types=1);

require_once __DIR__.'/DiagnosticLogger.php';

/** Best-effort scheduling hint only. The worker must still authorize the current owner and job. */
final class ManagerGhostFocus
{
    private const WINDOW_MS=1800;
    private const REFRESH_MS=600;
    private const CABINETS=['manager2','manager3'];

    /** One slot per owner across both cabinets. Ignore watches delayed in the session or DB. */
    public static function observe(int $cid,int $manager,string $cabinet,?int $requestMs=null): void
    {
        if($cid<1||$manager<1||!in_array($cabinet,self::CABINETS,true))return;
        $now=(int)floor(microtime(true)*1000);
        $requestMs??=$now;
        if($requestMs>$now||$now-$requestMs>=self::WINDOW_MS)return;
        try{
            $handle=self::open($manager,true);
            if(!$handle)return;
            try{
                $prior=self::read($handle);
                if($prior&&$prior['at_ms']<=(int)floor(microtime(true)*1000)){
                    if($prior['at_ms']>$requestMs)return;
                    if($prior['cid']===$cid&&$prior['cabinet']===$cabinet&&$requestMs-$prior['at_ms']<self::REFRESH_MS)return;
                }
                $json=json_encode(['cid'=>$cid,'cabinet'=>$cabinet,'at_ms'=>$requestMs],JSON_THROW_ON_ERROR);
                if(!@rewind($handle)||!@ftruncate($handle,0))return;
                if(@fwrite($handle,$json)===strlen($json))@fflush($handle);
            }finally{fclose($handle);}
        }catch(Throwable $ignored){/* Focus storage must never interrupt a watch. */}
    }

    public static function cabinet(int $cid,int $manager,?int $nowMs=null): ?string
    {
        if($cid<1||$manager<1)return null;
        try{
            $handle=self::open($manager,false);
            if(!$handle)return null;
            try{$row=self::read($handle);}finally{fclose($handle);}
            if(!$row||$row['cid']!==$cid)return null;
            $age=($nowMs??(int)floor(microtime(true)*1000))-$row['at_ms'];
            return $age>=0&&$age<self::WINDOW_MS?$row['cabinet']:null;
        }catch(Throwable $ignored){return null;}
    }

    private static function read($handle): ?array
    {
        $raw=@stream_get_contents($handle,257);
        if(!$raw||strlen($raw)>256)return null;
        $row=json_decode($raw,true);
        if(!is_array($row)||!is_int($row['cid']??null)||$row['cid']<1
            ||!is_int($row['at_ms']??null)||$row['at_ms']<1
            ||!in_array($row['cabinet']??null,self::CABINETS,true))return null;
        return $row;
    }

    /** @return resource|false Locked until close. Never wait for another request. */
    private static function open(int $manager,bool $write)
    {
        $log=DiagnosticLogger::filePath();
        if($log==='')return false;
        $permissions=@fileperms(dirname($log));
        if($permissions===false||($permissions&0077)!==0)return false;
        $file=dirname($log).'/manager_ghost_focus_'.$manager.'.json';
        clearstatcache(true,$file);
        $stat=@lstat($file);
        if($stat===false&&!$write)return false;
        if($stat!==false&&($stat['mode']&0170000)!==0100000)return false;
        $mask=umask(0077);
        try{$handle=@fopen($file,$write?'c+b':'rb');}finally{umask($mask);}
        if(!$handle)return false;
        clearstatcache(true,$file);
        $named=@lstat($file);
        $opened=@fstat($handle);
        if(!$named||!$opened||($named['mode']&0170000)!==0100000||($opened['mode']&0077)!==0
            ||$opened['nlink']!==1||$named['dev']!==$opened['dev']||$named['ino']!==$opened['ino']
            ||!@flock($handle,($write?LOCK_EX:LOCK_SH)|LOCK_NB)){
            fclose($handle);
            return false;
        }
        return $handle;
    }
}
