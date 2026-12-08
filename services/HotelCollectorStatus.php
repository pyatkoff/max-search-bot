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
        if (realpath($appRoot)!==self::APP_ROOT || !function_exists('proc_open')) return $unavailable;
        $private = dirname($appRoot, 2).'/private';
        $identity = $private.'/hotel-collector-ssh/id_ed25519';
        $hostPin = $private.'/manager-qwen-shadow/bridge_known_hosts';
        foreach ([$identity,$hostPin] as $file) {
            if (realpath($file)!==$file || !is_file($file) || !is_readable($file)
                || (fileperms($file)&0777)!==0600) return $unavailable;
        }

        $bytes = self::query($identity,$hostPin,'status');
        $status = $bytes===null ? null : json_decode($bytes,true,8);
        if (!is_array($status) || ($status['service']??null)!=='anytour-hotel-collector'
            || !is_int($status['version']??null) || $status['version']<1
            || !is_string($status['sha256']??null) || !preg_match('/\A[0-9a-f]{64}\z/D',$status['sha256']))
            return $unavailable;

        $logs = self::query($identity,$hostPin,'logs');
        $result = ['state'=>'reachable','checked_at'=>gmdate(DATE_ATOM),
            'snapshot_version'=>$status['version'],'snapshot_sha256'=>$status['sha256']];
        if ($logs===null) return $result;
        foreach (explode("\n",$logs) as $line) {
            $row = json_decode($line,true,8);
            if (!is_array($row) || ($row['snapshot_version']??null)!==$status['version']
                || !is_string($row['finished_at']??null)) continue;
            $finished = strtotime($row['finished_at']);
            if ($finished===false || $finished>time()) continue;
            if (($row['stage']??null)==='public_dossier_scheduled_field_review'
                && in_array($row['status']??null,['prepared','unchanged'],true)) {
                $result['last_prepared_at'] = gmdate(DATE_ATOM,$finished);
                $result['preparation_fresh'] = time()-$finished<=900;
            }
        }
        return $result;
    }

    private static function query(string $identity,string $hostPin,string $operation): ?string
    {
        $process = @proc_open(['/usr/bin/timeout','--kill-after=1s','4s','/usr/bin/ssh',
            '-F','/dev/null','-nT','-p','22','-i',$identity,
            '-o','BatchMode=yes','-o','IdentitiesOnly=yes','-o','IdentityAgent=none',
            '-o','CertificateFile=/dev/null','-o','StrictHostKeyChecking=yes',
            '-o','HostKeyAlgorithms=ssh-ed25519','-o','UpdateHostKeys=no',
            '-o','GlobalKnownHostsFile=/dev/null','-o','UserKnownHostsFile='.$hostPin,
            '-o','ClearAllForwardings=yes','-o','ConnectTimeout=2','--',self::VPS,$operation],
            [0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['file','/dev/null','w']],$pipes);
        if (!is_resource($process)) return null;
        $bytes = stream_get_contents($pipes[1],self::LIMIT+1);
        fclose($pipes[1]);
        $exit = proc_close($process);
        return $exit===0 && is_string($bytes) && strlen($bytes)<=self::LIMIT ? $bytes : null;
    }
}
