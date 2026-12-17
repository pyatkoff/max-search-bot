<?php
declare(strict_types=1);

/** Private per-viewer projections. One connection and one operation per HTTP request. */
final class Manager3ReadStore implements Manager3ReadPortV1
{
    private bool $used = false;
    private readonly PDO $db;

    public function __construct(string $path, private readonly string $token)
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $token)) self::deny(401);
        if (!is_file($path) || realpath($path) !== $path || stat($path)['nlink'] !== 1
            || (fileperms($path) & 0077) || (fileperms(dirname($path)) & 0077)) self::deny(503);
        $this->db = new PDO('sqlite:'.$path, null, null, [
            PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY,
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 1,
        ]);
        $this->db->exec('PRAGMA trusted_schema = OFF; PRAGMA query_only = ON');
    }

    private static function deny(int $status = 403): never
    {
        throw new Manager3ReadDenied('unavailable', $status);
    }

    private function one(string $sql, array $params): array
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($params);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        $statement->closeCursor();
        if (!$row) self::deny();
        return $row;
    }

    private function current(): array
    {
        if ($this->db->inTransaction()) self::deny(503);
        $user = $this->one("SELECT v.actor, v.generation, v.sequence, v.role, v.deadline, s.expires
            FROM sessions s JOIN viewers v ON s.actor=v.actor AND s.generation=v.generation
            WHERE s.handle=? AND v.role IN ('manager','admin')", [hash('sha256', $this->token)]);
        if (min($user['deadline'], $user['expires']) <= time()) self::deny();
        return $user;
    }

    private function proof(array $user): array
    {
        $key = $user['actor'].'|'.$user['generation'].'|'.$user['role'];
        return ['ok'=>true, 'actorId'=>$user['actor'],
            'csrf'=>hash_hmac('sha256','manager3-csrf-v1|'.$key,$this->token),
            'binding'=>hash_hmac('sha256','manager3-session-v1|'.$key,$this->token)];
    }

    private function begin(?string $csrf = null, ?string $binding = null): array
    {
        if ($this->used) self::deny(503);
        $this->used = true;
        $user = $this->current();
        $proof = $this->proof($user);
        if ($csrf !== null && (!hash_equals($proof['csrf'], $csrf)
            || !hash_equals($proof['binding'], $binding))) self::deny();
        return $user;
    }

    private function finish(array $user): void
    {
        // Fresh, autocommitted query after the last potentially blocking read.
        // Replacement, expiry, logout and revocation also invalidate in-flight results.
        if ($user !== $this->current()) self::deny();
    }

    public function session(): array
    {
        $user = $this->begin();
        $proof = $this->proof($user);
        $this->finish($user);
        return $proof;
    }

    private function snapshot(array $user, int $id): array
    {
        $row = $this->one('SELECT body FROM snapshots WHERE actor=? AND sequence=? AND conversation=?',
            [$user['actor'], $user['sequence'], $id]);
        $data = json_decode($row['body'], true, 32, JSON_THROW_ON_ERROR);
        if ($data['viewer_id'] !== $user['actor'] || ($id && $data['conversation']['id'] !== $id)) self::deny();
        if (isset($data['ghost_audit']) && $data['ghost_audit']['expires_at'] <= gmdate('Y-m-d H:i:s')) {
            $data['ghost_audit'] = $data['current_source_id'] = null;
        }
        $this->finish($user);
        return $data;
    }

    public function inbox(string $csrf, string $binding): array
    {
        return $this->snapshot($this->begin($csrf,$binding), 0);
    }

    public function conversation(string $csrf, string $binding, int $id): array
    {
        if ($id < 1) self::deny();
        return $this->snapshot($this->begin($csrf,$binding), $id);
    }

    public function attachment(string $csrf,string $binding,int $id,int $message,int $index,string $revision): array
    {
        $user = $this->begin($csrf,$binding);
        $row = $this->one('SELECT bytes FROM media WHERE actor=? AND sequence=? AND conversation=?
            AND message=? AND position=? AND revision=?', [$user['actor'],$user['sequence'],$id,$message,$index,$revision]);
        $size = strlen($row['bytes']);
        if (!$size || $size > 50*1024*1024) self::deny(413);
        $stream = fopen('php://memory','w+b');
        try {
            if (fwrite($stream,$row['bytes']) !== $size || !rewind($stream)) self::deny(503);
            $this->finish($user);
            return ['mime'=>'application/octet-stream','size'=>$size,'stream'=>$stream];
        } catch (Throwable $e) {
            fclose($stream);
            throw $e;
        }
    }
}
