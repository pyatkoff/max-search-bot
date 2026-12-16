<?php
declare(strict_types=1);

/**
 * APP owns session start, identity, CSRF, current membership and final ACL.
 * One port per request. No caller-supplied actor, role, SQL or provider.
 * A successful read is already revalidated. Do no more I/O before responding.
 */
interface Manager3ReadPortV1
{
    public const VERSION = '1';

    /** @return array{ok:true,actorId:int,csrf:string,binding:string} */
    public function session(): array;
    public function inbox(string $csrf, string $binding): array;
    public function conversation(string $csrf, string $binding, int $id): array;
    /** The receiver owns and must close the authorized stream. */
    public function attachment(string $csrf, string $binding, int $id, int $message, int $index, string $revision): array;
}

final class Manager3ReadDenied extends RuntimeException {}
