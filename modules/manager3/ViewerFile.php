<?php
declare(strict_types=1);

/** Immutable per-viewer files on a private local filesystem. HTTP has a read-only mount. */
final class Manager3ViewerFile
{
    public const MAX_BODY = 12582912;
    public const MAX_HEADER = 65536;

    private static function check(bool $ok): void
    {
        if (!$ok) throw new RuntimeException('manager3_store_unavailable');
    }

    public static function scope(int $actor): string
    {
        return hash('sha256','manager3-view-v1|'.$actor);
    }

    public static function path(string $root, string $scope): string
    {
        clearstatcache(true);
        self::check(preg_match('/^[a-f0-9]{64}$/D',$scope) === 1 && is_dir($root)
            && realpath($root) === $root && (fileperms($root) & 07777) === 0700);
        return $root.'/'.$scope.'.view';
    }

    public static function open(string $path)
    {
        clearstatcache(true);
        $stat = @lstat($path);
        self::check($stat && ($stat['mode'] & 0177777) === 0100600 && $stat['nlink'] === 1
            && realpath($path) === $path && $stat['uid'] === fileowner(dirname($path)));
        $stream = @fopen($path,'rb');
        self::check(is_resource($stream));
        $after = fstat($stream);
        self::check($after && $after['dev'] === $stat['dev'] && $after['ino'] === $stat['ino']);
        return $stream;
    }

    /** One descriptor binds the access header to the payload through concurrent replacement. */
    public static function read(string $root, string $scope, bool $withBody): array
    {
        $path = self::path($root,$scope);
        self::check(@lstat($path.'.new') === false);
        $stream = self::open($path);
        try {
            $line = fgets($stream,self::MAX_HEADER+2);
            self::check(is_string($line) && strlen($line) > 66 && str_ends_with($line,"\n") && strlen($line) <= self::MAX_HEADER);
            $header = substr($line,65,-1);
            self::check($line[64] === ' ' && hash_equals(hash('sha256',$header),substr($line,0,64)));
            $state = json_decode($header,true,8,JSON_THROW_ON_ERROR);
            self::check($state['schema'] === 'anytour.manager3.viewer.v1' && self::scope($state['actor']) === $scope
                && is_int($state['sequence']) && is_int($state['generation']) && is_int($state['deadline'])
                && is_array($state['sessions']) && is_array($state['consumed']));
            if (!$withBody) return [$state,null];
            $body = stream_get_contents($stream,self::MAX_BODY+1);
            self::check(is_string($body) && strlen($body) <= self::MAX_BODY
                && hash_equals($state['digest'],hash('sha256',$body)));
            return [$state,$body];
        } finally {
            fclose($stream);
        }
    }
}
