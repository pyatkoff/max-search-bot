<?php
declare(strict_types=1);
require_once __DIR__.'/ViewerFile.php';

/**
 * Private CLI consumer. Two independent issuers sign complete per-viewer
 * projections (or tombstones) and short lived, one-use login assertions.
 * Never install this writer in the HTTP pool.
 */
final class Manager3Sync
{
    private static function check(bool $valid): void
    {
        if (!$valid) throw new UnexpectedValueException('manager3_sync_denied');
    }

    public function __construct(private readonly string $root, private readonly string $feedKey,
        private readonly string $loginKey, private readonly ?array $pilot = null)
    {
        self::check(PHP_SAPI === 'cli' && (umask() & 0077) === 0077 && $feedKey !== $loginKey
            && strlen($feedKey) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            && strlen($loginKey) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES);
    }

    /** Provision explicitly once. Never auto-create a missing watermark on receipt of a message. */
    public function enroll(int $actor): void
    {
        self::check(self::id($actor));
        $scope = Manager3ViewerFile::scope($actor);
        $path = Manager3ViewerFile::path($this->root,$scope);
        $lock = @fopen($path.'.lock','xb');
        self::check(is_resource($lock));
        try {
            self::check(flock($lock,LOCK_EX) && @lstat($path) === false);
            self::write($path,['schema'=>'anytour.manager3.viewer.v1','actor'=>$actor,'generation'=>0,
                'sequence'=>0,'role'=>'revoked','deadline'=>0,'sessions'=>[],'consumed'=>[]],'[]');
        } finally {
            fclose($lock);
        }
    }

    private static function write(string $path, array $state, string $body): void
    {
        $state['digest'] = hash('sha256',$body);
        $header = json_encode($state,JSON_THROW_ON_ERROR);
        $line = hash('sha256',$header).' '.$header."\n";
        self::check(strlen($line) <= Manager3ViewerFile::MAX_HEADER && strlen($body) <= Manager3ViewerFile::MAX_BODY);
        $temporary = $path.'.new';
        $stream = @fopen($temporary,'xb');
        self::check(is_resource($stream));
        $moved = false;
        try {
            self::check(fwrite($stream,$line) === strlen($line) && fwrite($stream,$body) === strlen($body)
                && fsync($stream) && rename($temporary,$path));
            $moved = true;
            $directory = fopen(dirname($path),'rb');
            try {
                self::check(fsync($directory));
            } finally {
                fclose($directory);
            }
        } finally {
            fclose($stream);
            if (!$moved) unlink($temporary);
        }
    }

    /** Local retention timer, independent of both issuers and APP. */
    public static function expire(string $root, int $actor, int $until): void
    {
        self::check(PHP_SAPI === 'cli' && (umask() & 0077) === 0077 && self::id($actor) && self::id($until));
        $scope = Manager3ViewerFile::scope($actor);
        $path = Manager3ViewerFile::path($root,$scope);
        $lock = Manager3ViewerFile::open($path.'.lock');
        try {
            self::check(flock($lock,LOCK_EX | LOCK_NB));
            [$state] = Manager3ViewerFile::read($root,$scope,false);
            if ($state['role'] === 'revoked' || min($until,$state['deadline']) > time()) return;
            // Keep the sequence and generation so stale updates cannot restore access.
            $state['role'] = 'revoked';
            $state['deadline'] = 0;
            $state['sessions'] = $state['consumed'] = [];
            self::write($path,$state,'[[],[]]');
        } finally {
            fclose($lock);
        }
    }

    private function atomic(string $scope, Closure $work): mixed
    {
        $path = Manager3ViewerFile::path($this->root,$scope);
        $lock = Manager3ViewerFile::open($path.'.lock');
        try {
            self::check(flock($lock,LOCK_EX | LOCK_NB));
            [$state,$body] = Manager3ViewerFile::read($this->root,$scope,true);
            $now = time();
            foreach (['sessions','consumed'] as $key) {
                $state[$key] = array_filter($state[$key],static fn($until)=>is_int($until) && $until > $now);
            }
            $result = $work($state,$body);
            self::write($path,$state,$body);
            return $result;
        } finally {
            fclose($lock);
        }
    }

    private static function id(mixed $id): bool
    {
        return is_int($id) && $id > 0 && $id <= 9007199254740991;
    }

    private static function verify(string $raw, string $signature, string $key, string $type): array
    {
        self::check(strlen($raw) <= ($type === 'login' ? 2048 : 8388608)
            && strlen($signature) === SODIUM_CRYPTO_SIGN_BYTES
            && sodium_crypto_sign_verify_detached($signature, $raw, $key));
        $data = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        // One unambiguous representation. Reject duplicate keys and coercion.
        self::check(is_array($data) && json_encode($data, JSON_THROW_ON_ERROR) === $raw
            && ($data['schema'] ?? null) === 'anytour.manager3.'.$type.'.v1'
            && self::id($data['actor'] ?? null) && self::id($data['generation'] ?? null)
            && self::id($data['issued'] ?? null) && $data['issued'] <= time());
        return $data;
    }

    private static function project(string $action, array $data, int $actor): string
    {
        [$safe] = Manager3ReadV1::project($action, $data, str_repeat('0',64), '');
        self::check($safe === $data && $data['viewer_id'] === $actor);
        return json_encode($safe, JSON_THROW_ON_ERROR);
    }

    /** Validate all cross-links before locking the private file. */
    private static function projection(array $data): array
    {
        $actor = $data['actor'];
        $inbox = $data['inbox'];
        $bodies = [0 => self::project('inbox', $inbox, $actor)];
        self::check(count($inbox['conversations']) <= 100 && array_is_list($data['details'])
            && count($data['details']) === count($inbox['conversations']) && array_is_list($data['files']));
        $files = [];
        foreach ($inbox['conversations'] as $i => $item) {
            $id = $item['id'];
            self::check(self::id($id) && !isset($bodies[$id]) && $item['project_key'] === 'anytour'
                && in_array($item['channel'], ['telegram','max','website'], true));
            $detail = $data['details'][$i];
            $bodies[$id] = self::project('conversation', $detail, $actor);
            foreach ($detail['conversation'] as $field => $value) self::check($item[$field] === $value);
            self::check(count($detail['messages']) <= 200);
            if ($detail['ghost_audit'] !== null) {
                $expiry = $detail['ghost_audit']['expires_at'];
                self::check(is_string($expiry) && preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/D',$expiry) === 1);
            }
            $seen = [];
            foreach ($detail['messages'] as $message) {
                $mid = $message['id'];
                self::check(self::id($mid) && !isset($seen[$mid]));
                $seen[$mid] = true;
                foreach ($message['attachments'] ?? [] as $file) {
                    if ($file === true) continue;
                    $index = $file['index'];
                    $revision = $file['revision'];
                    self::check(is_int($index) && $index >= 0 && $index <= 20 && is_string($revision)
                        && preg_match('/^[0-9a-f]{64}$/D',$revision) === 1);
                    $encoded = $data['files'][count($files)] ?? null;
                    $bytes = is_string($encoded) ? base64_decode($encoded,true) : false;
                    self::check(is_string($bytes) && $bytes !== '' && base64_encode($bytes) === $encoded);
                    $key = "$id/$mid/$index";
                    self::check(!isset($files[$key]));
                    $files[$key] = [$revision,$encoded];
                }
            }
        }
        self::check(count($files) === count($data['files']));
        return [$bodies,$files];
    }

    public function apply(string $raw, string $signature): void
    {
        $data = self::verify($raw,$signature,$this->feedKey,'view');
        self::check(array_keys($data) === ['schema','actor','generation','issued','sequence','role','deadline',
            'inbox','details','files'] && self::id($data['sequence']));
        $revoke = $data['role'] === 'revoked';
        if ($this->pilot !== null) {
            self::check($data['actor'] === $this->pilot['actor']
                && ($revoke || ($data['role'] === $this->pilot['role'] && $data['deadline'] <= $this->pilot['until'])));
        }
        if ($revoke) {
            self::check([$data['deadline'],$data['inbox'],$data['details'],$data['files']] === [0,null,[],[]]);
            $bodies = $files = [];
        } else {
            self::check(in_array($data['role'],['manager','admin'],true) && self::id($data['deadline'])
                && $data['deadline'] <= $data['issued'] + 60 && $data['deadline'] > time());
            [$bodies,$files] = self::projection($data);
        }
        $this->atomic(Manager3ViewerFile::scope($data['actor']),
            function(array &$state, string &$body) use ($data,$bodies,$files,$revoke) {
                self::check($state['sequence'] < $data['sequence'] && $state['generation'] <= $data['generation']);
                if ($state['role'] !== $data['role'] || $state['deadline'] <= time()) {
                    self::check($revoke || $state['generation'] < $data['generation']);
                }
                if ($revoke || $state['generation'] !== $data['generation']) $state['sessions'] = [];
                if ($revoke) $state['consumed'] = [];
                foreach (['sequence','generation','role','deadline'] as $key) $state[$key] = $data[$key];
                $body = json_encode([$bodies,$files],JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
                self::check($revoke || $state['deadline'] > time());
            });
    }

    public function login(string $raw, string $signature): string
    {
        $data = self::verify($raw,$signature,$this->loginKey,'login');
        self::check(array_keys($data) === ['schema','actor','generation','issued','nonce','expires']
            && is_string($data['nonce']) && preg_match('/^[a-f0-9]{64}$/D',$data['nonce']) === 1
            && self::id($data['expires']) && $data['expires'] <= $data['issued'] + 3600);
        self::check($this->pilot === null || $data['actor'] === $this->pilot['actor']);
        $scope = Manager3ViewerFile::scope($data['actor']);
        return $this->atomic($scope,function(array &$state) use ($data,$scope) {
            $now = time();
            if ($this->pilot !== null) {
                self::check($state['actor'] === $this->pilot['actor'] && $state['role'] === $this->pilot['role']
                    && $state['deadline'] <= $this->pilot['until'] && $now < $this->pilot['until']);
            }
            self::check($data['issued'] + 30 > $now && $data['expires'] > $now
                && $state['generation'] === $data['generation'] && $state['deadline'] > $now
                && in_array($state['role'],['manager','admin'],true)
                && !isset($state['consumed'][$data['nonce']])
                && count($state['consumed']) < 128 && count($state['sessions']) < 64);
            $state['consumed'][$data['nonce']] = $data['issued']+30;
            $token = $scope.bin2hex(random_bytes(32));
            $state['sessions'][hash('sha256',$token)] = $data['expires'];
            return $token;
        });
    }

    public function logout(string $token): void
    {
        self::check(preg_match('/^[a-f0-9]{128}$/D',$token) === 1);
        self::check($this->pilot === null || substr($token,0,64) === Manager3ViewerFile::scope($this->pilot['actor']));
        $this->atomic(substr($token,0,64),function(array &$state) use ($token) {
            unset($state['sessions'][hash('sha256',$token)]);
        });
    }
}
