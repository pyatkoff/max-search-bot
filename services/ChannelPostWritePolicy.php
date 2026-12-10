<?php
declare(strict_types=1);

/** Channel sends are disabled. Existing messages can be edited. */
final class ChannelPostWritePolicy
{
    public const NEW_POST_BLOCKED = true;

    public static function blockReason(string $platform, string $method, string $path): ?string
    {
        if (!self::NEW_POST_BLOCKED || $method !== 'POST') {
            return null;
        }
        if ($platform === 'telegram' && (str_starts_with($path, 'send')
            || str_starts_with($path, 'copy') || str_starts_with($path, 'forward'))) {
            return 'new_post_blocked';
        }
        if ($platform === 'max' && in_array($path, ['/messages', '/messages/'], true)) {
            return 'new_post_blocked';
        }
        return null;
    }
}
