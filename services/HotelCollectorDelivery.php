<?php
declare(strict_types=1);
require_once __DIR__.'/HotelCollectorStatus.php';
require_once __DIR__.'/HotelCollectorInput.php';

/** One approved desired snapshot, carried by the existing HOTEL cron. */
final class HotelCollectorDelivery
{
    private const LIMIT = 536870912;
    private const APP_ROOT = '/var/www/anytoour/data/www/app.anytoour.ru';
    private const BOOTSTRAP_RELEASE = ['version'=>219,'bytes'=>272707918,
        'sha256'=>'674e1282315a0592dc84436ff9841c1e564dbf7715488fe8d17d0324fa2c7fe7'];

    public function __construct(
        private string $directory,
        private Closure $current,
        private Closure $stage,
        private ?Closure $openSource = null,
    ) {}

    private static function directory(string $appRoot): ?string
    {
        if (realpath($appRoot)!==self::APP_ROOT) return null;
        $directory = dirname(self::APP_ROOT,2).'/private/hotel-collector-ssh';
        return is_dir($directory) && realpath($directory)===$directory
            && (fileperms($directory)&0777)===0700 ? $directory : null;
    }

    public static function onCron(string $appRoot): void
    {
        $directory = self::directory($appRoot);
        if ($directory===null) return;
        $delivery = new self($directory,
            static fn()=>HotelCollectorStatus::snapshot($appRoot),
            static fn(int $version,string $sha256,$source)=>HotelCollectorStatus::stage($appRoot,$version,$sha256,$source));
        $delivery->tick();
    }

    public static function submitSource(string $appRoot, array $fields): array
    {
        foreach (self::BOOTSTRAP_RELEASE as $key=>$expected) {
            if (($fields[$key]??null)!==$expected) return ['ok'=>false,'state'=>'release_not_authorized'];
        }
        $directory = self::directory($appRoot);
        return $directory===null ? ['ok'=>false,'state'=>'input_unavailable']
            : HotelCollectorInput::submit($directory,$fields,time());
    }

    public static function inputStatus(string $appRoot): ?array
    {
        $directory = self::directory($appRoot);
        return $directory===null ? null : HotelCollectorInput::status($directory,time());
    }

    public static function latest(string $appRoot): ?array
    {
        $directory = self::directory($appRoot);
        if ($directory===null) return null;
        $receipt = self::smallJson($directory.'/delivery-receipt.json');
        if ($receipt===null || !is_int($receipt['version']??null) || !self::digest($receipt['sha256']??null)
            || !is_string($receipt['checked_at']??null)
            || !preg_match('/\A[0-9T:+-]{10,40}\z/D',$receipt['checked_at'])
            || !in_array($receipt['state']??null,['waiting_for_vps','waiting_for_snapshot','awaiting_readback',
                'superseded','version_conflict','confirmed','invalid_snapshot'],true)) return null;
        return array_intersect_key($receipt,array_flip(['state','version','sha256','checked_at']));
    }

    public function tick(): void
    {
        $manifest = $this->directory.'/approved-release.json';
        if (!is_file($manifest) && !is_file($this->directory.'/pending-source.json')) return;
        $lockPath = $this->directory.'/delivery.lock';
        if (is_link($lockPath)) return;
        $mask = umask(0077);
        try {$lock = @fopen($lockPath,'c');} finally {umask($mask);}
        if (!is_resource($lock)) return;
        try {
            if (!flock($lock,LOCK_EX|LOCK_NB)) return;
            if (HotelCollectorInput::prepare($this->directory,time(),$this->openSource)) return;
            $release = self::smallJson($manifest);
            if (!self::validRelease($release)) return;
            $version = $release['version'];
            $sha256 = $release['sha256'];
            $previous = self::smallJson($this->directory.'/delivery-receipt.json');
            if ($previous!==null && ($previous['version']??0)>$version) return;
            $same = ($previous['version']??null)===$version;
            if ($same && ($previous['sha256']??null)!==$sha256) return;
            if ($same && in_array($previous['state']??null,['confirmed','superseded','version_conflict'],true)) return;

            $remote = ($this->current)();
            $remoteState = self::remoteState($remote,$version,$sha256);
            if ($remoteState!==null) {
                if (!($same && ($previous['state']??null)==='awaiting_readback' && $remoteState==='waiting_for_vps'))
                    $this->record($release,$remoteState);
                return;
            }
            // An unacknowledged transfer is reconciled by its exact active VPS pin.
            if ($same && ($previous['state']??null)==='awaiting_readback') return;

            $path = $this->directory.'/v'.$version.'-'.$sha256.'.json';
            if (!is_file($path)) {$this->record($release,'waiting_for_snapshot');return;}
            $source = self::openPrivate($path);
            if (!is_resource($source)) {$this->record($release,'invalid_snapshot');return;}
            try {
                if ((fstat($source)['size']??null)!==$release['bytes']) {
                    $this->record($release,'invalid_snapshot');return;
                }
                $hash = hash_init('sha256');
                if (hash_update_stream($hash,$source,$release['bytes']+1)!==$release['bytes']
                    || !hash_equals($sha256,hash_final($hash)) || !rewind($source)) {
                    $this->record($release,'invalid_snapshot');return;
                }
                // Refuse to send after the producer replaced the release being verified.
                if (self::smallJson($manifest)!==$release) return;
                $this->record($release,'awaiting_readback');
                ($this->stage)($version,$sha256,$source);
            } finally {fclose($source);}
            $observed = self::remoteState(($this->current)(),$version,$sha256);
            if (in_array($observed,['confirmed','superseded','version_conflict'],true)) $this->record($release,$observed);
        } finally {fclose($lock);}
    }

    private static function remoteState(?array $current,int $version,string $sha256): ?string
    {
        if (!is_int($current['version']??null) || !self::digest($current['sha256']??null)) return 'waiting_for_vps';
        if ($current['version']>$version) return 'superseded';
        if ($current['version']<$version) return null;
        return hash_equals($sha256,$current['sha256']) ? 'confirmed' : 'version_conflict';
    }

    private static function validRelease(?array $release): bool
    {
        if ($release===null || count($release)!==4 || ($release['schema']??null)!=='hotel-collector-release-v1') return false;
        return is_int($release['version']??null) && $release['version']>=1 && $release['version']<=999999999
            && is_int($release['bytes']??null) && $release['bytes']>=1 && $release['bytes']<=self::LIMIT
            && self::digest($release['sha256']??null);
    }

    private static function digest(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[0-9a-f]{64}\z/D',$value)===1;
    }

    private static function openPrivate(string $path)
    {
        clearstatcache(true,$path);
        $before = @lstat($path);
        if ($before===false || ($before['mode']&0177777)!==0100600) return null;
        $handle = @fopen($path,'rb');
        if (!is_resource($handle)) return null;
        $after = fstat($handle);
        if ($after===false || $after['ino']!==$before['ino'] || $after['dev']!==$before['dev']) {
            fclose($handle);return null;
        }
        return $handle;
    }

    private static function smallJson(string $path): ?array
    {
        $handle = self::openPrivate($path);
        if (!is_resource($handle)) return null;
        try {$body = stream_get_contents($handle,4097);} finally {fclose($handle);}
        if (!is_string($body) || strlen($body)>4096) return null;
        $value = json_decode($body,true,8);
        return is_array($value) ? $value : null;
    }

    private function record(array $release,string $state): void
    {
        $path = tempnam($this->directory,'delivery-');
        if ($path===false || dirname($path)!==$this->directory) throw new RuntimeException('collector_receipt_unavailable');
        try {
            $body = json_encode(['state'=>$state,'checked_at'=>gmdate(DATE_ATOM),
                'version'=>$release['version'],'sha256'=>$release['sha256']],JSON_THROW_ON_ERROR)."\n";
            $handle = fopen($path,'wb');
            if ($handle===false) throw new RuntimeException('collector_receipt_unavailable');
            try {
                if (!chmod($path,0600) || fwrite($handle,$body)!==strlen($body)
                    || !fflush($handle) || (function_exists('fsync')&&!fsync($handle)))
                    throw new RuntimeException('collector_receipt_unavailable');
            } finally {fclose($handle);}
            if (!rename($path,$this->directory.'/delivery-receipt.json')) throw new RuntimeException('collector_receipt_unavailable');
        } finally {
            if (is_file($path)) unlink($path);
        }
    }
}
