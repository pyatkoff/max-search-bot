<?php
declare(strict_types=1);

require_once __DIR__.'/DiagnosticLogger.php';

/** One sealed, short-lived analysis per immutable input. No video or model wire on disk. */
final class TouristVideoCache
{
    private const TTL = 21600;
    private const MAX = 49152;

    public static function enabled(): bool
    {
        return defined('ANYTOUR_VIDEO_ENABLED') && ANYTOUR_VIDEO_ENABLED===true
            && defined('OPENAI_API_KEY') && is_string(OPENAI_API_KEY) && trim(OPENAI_API_KEY)!==''
            && OPENAI_API_KEY!=='PASTE_OPENAI_API_KEY_HERE' && function_exists('sodium_crypto_secretbox');
    }

    private static function directory(bool $create): ?string
    {
        if(!self::enabled())return null;
        $log=DiagnosticLogger::filePath();
        if($log==='')return null;
        $path=dirname($log).'/video-v1';
        if($create&&!is_dir($path))@mkdir($path,0700);
        foreach([dirname($path),$path] as $dir){
            $s=@lstat($dir);
            if(!$s||($s['mode']&0170077)!==0040000
                ||(function_exists('posix_geteuid')&&$s['uid']!==posix_geteuid()))return null;
        }
        return $path;
    }

    private static function key(int $cid,int $mid): string
    {
        return hash_hmac('sha256',"anytour/video/v1/$cid/$mid",OPENAI_API_KEY,true);
    }

    private static function path(string $dir,int $cid,int $mid): string
    {
        return $dir.'/'.hash('sha256',self::key($cid,$mid)).'.box';
    }

    public static function exists(int $cid,int $mid): bool
    {
        $dir=self::directory(false);
        return $dir!==null && is_file(self::path($dir,$cid,$mid));
    }

    public static function read(int $cid,int $mid): ?array
    {
        $dir=self::directory(false);
        if($dir===null)return null;
        $path=self::path($dir,$cid,$mid);
        clearstatcache(true,$path);
        $stat=@lstat($path);
        if(!$stat||($stat['mode']&0170077)!==0100000||$stat['nlink']!==1
            ||$stat['size']<=40||$stat['size']>self::MAX||$stat['mtime']<time()-self::TTL)return null;
        $sealed=@file_get_contents($path,false,null,0,self::MAX+1);
        if(!$sealed||strlen($sealed)<40)return null;
        $plain=sodium_crypto_secretbox_open(substr($sealed,24),substr($sealed,0,24),self::key($cid,$mid));
        $state=$plain===false?null:json_decode($plain,true,12);
        return is_array($state)&&($state['at']??0)>=time()-self::TTL?$state:null;
    }

    /** Publish only complete entries. A duplicate webhook cannot replace an existing result. */
    public static function publish(int $cid,int $mid,array $state,bool $first=false): bool
    {
        $dir=self::directory(true);
        if($dir===null)return false;
        $path=self::path($dir,$cid,$mid);
        $nonce=random_bytes(24);
        $data=$nonce.sodium_crypto_secretbox(json_encode($state,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE
            |JSON_UNESCAPED_SLASHES),$nonce,self::key($cid,$mid));
        if(strlen($data)>self::MAX)return false;
        $tmp=$dir.'/'.bin2hex(random_bytes(16)).'.tmp';
        $mask=umask(0077);
        try{
            if(@file_put_contents($tmp,$data)!==strlen($data))return false;
            return $first?@link($tmp,$path):@rename($tmp,$path);
        }finally{
            @unlink($tmp);
            umask($mask);
        }
    }

    /** Process-local leases die with the worker, including timeout/kill. */
    public static function lease(string $name)
    {
        $dir=self::directory(false);
        if($dir===null||!preg_match('/\A(?:job|slot)\d{1,2}\z/D',$name))return null;
        $path=$dir.'/'.$name;
        $mask=umask(0077);
        try{$handle=is_link($path)?false:@fopen($path,'c+b');}finally{umask($mask);}
        if(!$handle)return null;
        $stat=fstat($handle);
        if(!$stat||($stat['mode']&0170077)!==0100000||$stat['nlink']!==1||!flock($handle,LOCK_EX|LOCK_NB)){
            fclose($handle);
            return null;
        }
        return $handle;
    }

    public static function prune(): void
    {
        $dir=self::directory(false);
        if(!$dir)return;
        $cutoff=time()-self::TTL;
        foreach(new DirectoryIterator($dir) as $file){
            if(preg_match('/\A(?:[a-f0-9]{64}\.box|[a-f0-9]{32}\.tmp)\z/D',$file->getFilename())
                && !$file->isLink() && $file->getMTime()<$cutoff)@unlink($file->getPathname());
        }
    }
}
