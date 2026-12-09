<?php
declare(strict_types=1);

/** Read the hotel VPS via its dedicated forced-command identity. */
final class HotelCollectorStatus
{
    private const APP_ROOT = '/var/www/anytoour/data/www/app.anytoour.ru';
    private const VPS = 'codex@45.67.128.147';
    private const LIMIT = 16384;

    public static function read(string $appRoot): array
    {
        $unavailable = ['state'=>'unavailable','checked_at'=>gmdate(DATE_ATOM)];
        $connection = self::connection($appRoot);
        if ($connection===null) return $unavailable;
        $status = self::remoteSnapshot($connection);
        if ($status===null) return $unavailable;
        $logs = self::query($connection,'logs');
        $result = ['state'=>'reachable','checked_at'=>gmdate(DATE_ATOM),
            'snapshot_version'=>$status['version'],'snapshot_sha256'=>$status['sha256']];
        $observations = self::summarizeLogs($logs, $status['version'], time());
        $result['observations'] = $observations;
        if ($observations['scheduled_preparation'] !== null) {
            $result['last_prepared_at'] = $observations['scheduled_preparation']['finished_at'];
            $result['preparation_fresh'] = $observations['scheduled_preparation']['age_seconds'] <= 900;
        }
        return $result;
    }

    private static function summarizeLogs(?string $logs, int $version, int $now): array
    {
        $observations = [
            'log_state' => $logs === null ? 'unavailable' : 'read',
            'latest_tick' => null,
            'scheduled_preparation' => null,
            'source_collection' => null,
        ];
        if ($logs === null) return $observations;

        foreach (explode("\n", $logs) as $line) {
            $row = json_decode($line, true, 8);
            if (!is_array($row) || ($row['snapshot_version'] ?? null) !== $version
                || !is_string($row['finished_at'] ?? null)) continue;
            $finished = strtotime($row['finished_at'], $now);
            if ($finished === false || $finished > $now) continue;
            $status = $row['status'] ?? null;
            if (!in_array($status, ['prepared', 'already_prepared', 'unchanged', 'idle', 'skipped', 'failed', 'ok'], true)) continue;
            $tick = [
                'finished_at' => gmdate(DATE_ATOM, $finished),
                'status' => $status,
                'age_seconds' => $now - $finished,
            ];
            $stage = $row['stage'] ?? null;
            if ($tick['age_seconds'] <= ($observations['latest_tick']['age_seconds'] ?? PHP_INT_MAX)) {
                $observations['latest_tick'] = $tick;
            }
            if ($stage === 'public_dossier_scheduled_field_review' && in_array($status, ['prepared', 'unchanged'], true)
                && $tick['age_seconds'] <= ($observations['scheduled_preparation']['age_seconds'] ?? PHP_INT_MAX)) {
                $observations['scheduled_preparation'] = $tick;
            }
            if ($stage === 'public_dossier_sources'
                && $tick['age_seconds'] <= ($observations['source_collection']['age_seconds'] ?? PHP_INT_MAX)) {
                $observations['source_collection'] = $tick;
            }
        }
        return $observations;
    }

    public static function snapshot(string $appRoot): ?array
    {
        $connection = self::connection($appRoot);
        return $connection===null ? null : self::remoteSnapshot($connection);
    }

    /** Called only by the existing APP cron, with a verified local release stream. */
    public static function stage(string $appRoot,int $version,string $sha256,$source): bool
    {
        if (PHP_SAPI!=='cli' || $version<1 || $version>999999999
            || !preg_match('/\A[0-9a-f]{64}\z/D',$sha256) || !is_resource($source)) return false;
        $connection = self::connection($appRoot);
        return $connection!==null
            && self::query($connection,'apply-snapshot '.$version.' '.$sha256,$source)!==null;
    }

    private static function connection(string $appRoot): ?array
    {
        if (realpath($appRoot)!==self::APP_ROOT || !function_exists('proc_open')) return null;
        $private = dirname(self::APP_ROOT,2).'/private';
        $identity = $private.'/hotel-collector-ssh/id_ed25519';
        $hostPin = $private.'/manager-qwen-shadow/bridge_known_hosts';
        foreach ([$identity,$hostPin] as $file) {
            if (realpath($file)!==$file || !is_file($file) || !is_readable($file)
                || (fileperms($file)&0777)!==0600) return null;
        }
        return [$identity,$hostPin];
    }

    private static function remoteSnapshot(array $connection): ?array
    {
        $bytes = self::query($connection,'status');
        $status = $bytes===null ? null : json_decode($bytes,true,8);
        if (!is_array($status) || ($status['service']??null)!=='anytour-hotel-collector'
            || !is_int($status['version']??null) || $status['version']<1
            || !is_string($status['sha256']??null)
            || !preg_match('/\A[0-9a-f]{64}\z/D',$status['sha256'])) return null;
        return ['version'=>$status['version'],'sha256'=>$status['sha256']];
    }

    private static function query(array $connection,string $operation,$source=null): ?string
    {
        [$identity,$hostPin] = $connection;
        $process = @proc_open(['/usr/bin/timeout','--kill-after=1s',$source===null?'4s':'42s','/usr/bin/ssh',
            '-F','/dev/null',$source===null?'-nT':'-T','-p','22','-i',$identity,
            '-o','BatchMode=yes','-o','IdentitiesOnly=yes','-o','IdentityAgent=none',
            '-o','CertificateFile=/dev/null','-o','StrictHostKeyChecking=yes',
            '-o','HostKeyAlgorithms=ssh-ed25519','-o','UpdateHostKeys=no',
            '-o','GlobalKnownHostsFile=/dev/null','-o','UserKnownHostsFile='.$hostPin,
            '-o','ClearAllForwardings=yes','-o','ConnectTimeout=2','--',self::VPS,$operation],
            [0=>$source??['file','/dev/null','r'],1=>['pipe','w'],2=>['file','/dev/null','w']],$pipes);
        if (!is_resource($process)) return null;
        $bytes = stream_get_contents($pipes[1],self::LIMIT+1);
        fclose($pipes[1]);
        $exit = proc_close($process);
        return $exit===0 && is_string($bytes) && strlen($bytes)<=self::LIMIT ? $bytes : null;
    }
}
