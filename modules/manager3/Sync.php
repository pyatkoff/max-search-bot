<?php
declare(strict_types=1);

/**
 * Private CLI consumer. Two independent issuers sign complete per-viewer
 * projections (or tombstones) and short lived, one-use login assertions.
 * Never install this writer in the HTTP pool.
 */
final class Manager3Sync
{
    private readonly PDO $db;

    private static function check(bool $valid): void
    {
        if (!$valid) throw new UnexpectedValueException('manager3_sync_denied');
    }

    public function __construct(string $path, private readonly string $feedKey, private readonly string $loginKey)
    {
        self::check(PHP_SAPI === 'cli' && $feedKey !== $loginKey
            && strlen($feedKey) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            && strlen($loginKey) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES);
        // Provision an empty private file explicitly. Never silently recreate
        // a missing database and lose its revocation watermarks.
        self::check(is_file($path) && realpath($path) === $path && stat($path)['nlink'] === 1
            && (fileperms($path) & 0077) === 0 && (fileperms(dirname($path)) & 0077) === 0);
        $this->db = new PDO('sqlite:'.$path, null, null, [
            PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READWRITE,
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 2,
        ]);
        $this->db->exec('PRAGMA trusted_schema = OFF; PRAGMA secure_delete = ON; PRAGMA synchronous = FULL');
    }

    public function initialize(): void
    {
        $this->atomic(function() {
            $this->db->exec('CREATE TABLE viewers(actor INTEGER PRIMARY KEY,sequence INTEGER NOT NULL,
                generation INTEGER NOT NULL,role TEXT NOT NULL,deadline INTEGER NOT NULL);
                CREATE TABLE sessions(handle TEXT PRIMARY KEY,actor INTEGER NOT NULL,
                    generation INTEGER NOT NULL,expires INTEGER NOT NULL);
                CREATE TABLE consumed(nonce TEXT PRIMARY KEY,expires INTEGER NOT NULL);
                CREATE TABLE snapshots(actor INTEGER,sequence INTEGER,conversation INTEGER,body TEXT NOT NULL,
                    PRIMARY KEY(actor,conversation));
                CREATE TABLE media(actor INTEGER,sequence INTEGER,conversation INTEGER,message INTEGER,
                    position INTEGER,revision TEXT NOT NULL,bytes BLOB NOT NULL,
                    PRIMARY KEY(actor,conversation,message,position));');
        });
    }

    private function atomic(Closure $work): mixed
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $result = $work();
            $this->db->exec('COMMIT');
            return $result;
        } catch (Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    private function run(string $sql, array $params): PDOStatement
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($params);
        return $statement;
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

    /** Validate all cross-links before locking the private database. */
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
                    $files[] = [$id,$mid,$index,$revision,$bytes];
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
        if ($revoke) {
            self::check([$data['deadline'],$data['inbox'],$data['details'],$data['files']] === [0,null,[],[]]);
            $bodies = $files = [];
        } else {
            self::check(in_array($data['role'],['manager','admin'],true) && self::id($data['deadline'])
                && $data['deadline'] <= $data['issued'] + 60 && $data['deadline'] > time());
            [$bodies,$files] = self::projection($data);
        }
        $this->atomic(function() use ($data,$bodies,$files,$revoke) {
            ['actor'=>$id,'generation'=>$generation,'sequence'=>$seq,'role'=>$role,'deadline'=>$deadline] = $data;
            $old = $this->run('SELECT * FROM viewers WHERE actor=?',[$id])->fetch(PDO::FETCH_ASSOC);
            if ($old) {
                self::check($old['sequence'] < $seq && $old['generation'] <= $generation);
                if ($old['role'] !== $role || $old['deadline'] <= time()) {
                    self::check($revoke || $old['generation'] < $generation);
                }
            }
            if ($revoke || !$old || $old['generation'] !== $generation) {
                $this->run('DELETE FROM sessions WHERE actor=?',[$id]);
            }
            $this->run('DELETE FROM snapshots WHERE actor=?',[$id]);
            $this->run('DELETE FROM media WHERE actor=?',[$id]);
            foreach ($bodies as $cid => $body) {
                $this->run('INSERT INTO snapshots VALUES (?,?,?,?)',[$id,$seq,$cid,$body]);
            }
            foreach ($files as $file) {
                $this->run('INSERT INTO media VALUES (?,?,?,?,?,?,CAST(? AS BLOB))',[$id,$seq,...$file]);
            }
            self::check($revoke || $deadline > time());
            $this->run('INSERT OR REPLACE INTO viewers VALUES (?,?,?,?,?)',[$id,$seq,$generation,$role,$deadline]);
        });
    }

    public function login(string $raw, string $signature): string
    {
        $data = self::verify($raw,$signature,$this->loginKey,'login');
        self::check(array_keys($data) === ['schema','actor','generation','issued','nonce','expires']
            && is_string($data['nonce']) && preg_match('/^[a-f0-9]{64}$/D',$data['nonce']) === 1
            && self::id($data['expires']) && $data['expires'] <= $data['issued'] + 3600);
        return $this->atomic(function() use ($data) {
            $now = time();
            $user = $this->run('SELECT * FROM viewers WHERE actor=?',[$data['actor']])->fetch(PDO::FETCH_ASSOC);
            self::check($data['issued'] + 30 > $now && $data['expires'] > $now && $user
                && $user['generation'] === $data['generation'] && $user['deadline'] > $now);
            $this->run('DELETE FROM consumed WHERE expires<=?',[$now]);
            $this->run('DELETE FROM sessions WHERE expires<=?',[$now]);
            $this->run('INSERT INTO consumed VALUES (?,?)',[$data['nonce'],$data['issued']+30]);
            $token = bin2hex(random_bytes(32));
            $this->run('INSERT INTO sessions VALUES (?,?,?,?)',
                [hash('sha256',$token),$user['actor'],$user['generation'],$data['expires']]);
            return $token;
        });
    }

    public function logout(string $token): void
    {
        $this->run('DELETE FROM sessions WHERE handle=?',[hash('sha256',$token)]);
    }
}
