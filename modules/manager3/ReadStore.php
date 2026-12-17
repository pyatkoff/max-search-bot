<?php
declare(strict_types=1);
require_once __DIR__.'/ViewerFile.php';

/** Private per-viewer projections. One connection and one operation per HTTP request. */
final class Manager3ReadStore implements Manager3ReadPortV1
{
    private bool $used = false;
    private array $bodies = [];
    private array $files = [];

    public function __construct(private readonly string $root, private readonly string $token)
    {
        if (!preg_match('/^[a-f0-9]{128}$/D', $token)) self::deny(401);
    }

    private static function deny(int $status = 403): never
    {
        throw new Manager3ReadDenied('unavailable', $status);
    }

    private function current(bool $withBody = false): array
    {
        [$state,$body] = Manager3ViewerFile::read($this->root,substr($this->token,0,64),$withBody);
        $expires = $state['sessions'][hash('sha256',$this->token)] ?? null;
        if (!is_int($expires) || !in_array($state['role'],['manager','admin'],true)
            || min($state['deadline'],$expires) <= time()) self::deny();
        if ($withBody) [$this->bodies,$this->files] = json_decode($body,true,8,JSON_THROW_ON_ERROR);
        unset($state['sessions'],$state['consumed']);
        return $state + ['expires'=>$expires];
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
        $user = $this->current($csrf !== null);
        $proof = $this->proof($user);
        if ($csrf !== null && (!hash_equals($proof['csrf'], $csrf)
            || !hash_equals($proof['binding'], $binding))) self::deny();
        return $user;
    }

    private function finish(array $user): void
    {
        // Reopen the current access header after the last potentially blocking read.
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
        if (!isset($this->bodies[$id])) self::deny();
        $data = json_decode($this->bodies[$id], true, 32, JSON_THROW_ON_ERROR);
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
        $file = $this->files["$id/$message/$index"] ?? null;
        if (!$file || !hash_equals($file[0],$revision)) self::deny();
        $bytes = base64_decode($file[1],true);
        if ($bytes === false) self::deny(503);
        $size = strlen($bytes);
        if (!$size || $size > 50*1024*1024) self::deny(413);
        $stream = fopen('php://memory','w+b');
        try {
            if (fwrite($stream,$bytes) !== $size || !rewind($stream)) self::deny(503);
            $this->finish($user);
            return ['mime'=>'application/octet-stream','size'=>$size,'stream'=>$stream];
        } catch (Throwable $e) {
            fclose($stream);
            throw $e;
        }
    }
}
