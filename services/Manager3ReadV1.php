<?php
declare(strict_types=1);

/** Wire format for snapshots already admitted by the APP. No session or database access. */
final class Manager3ReadV1
{
    public const VERSION = '1';

    /** @return array{array, ?string} JSON body and optional transcript digest */
    public static function project(string $action, array $snapshot, string $binding, string $previous): array
    {
        $fields = match ($action) {
            'inbox' => ['ok', 'viewer_id', 'has_more', 'conversations'],
            'conversation' => ['ok', 'viewer_id', 'conversation', 'current_source_id', 'ghost_audit',
                'history', 'messages'],
        };
        // Additional APP envelope fields must not change the v1 response or its digest.
        $data = array_intersect_key($snapshot, array_flip($fields));
        if (count($data) !== count($fields) || $data['ok'] !== true) {
            throw new UnexpectedValueException('incomplete_manager3_snapshot');
        }
        if ($action === 'inbox') return [$data, null];

        // Preserve the digest of already open v1 tabs. Ghost may change independently.
        $transcript = $data;
        unset($transcript['ghost_audit'], $transcript['current_source_id']);
        $digest = hash('sha256', json_encode([$binding, $transcript],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        if (hash_equals($digest, $previous)) {
            $data = ['ok'=>true, 'viewer_id'=>$data['viewer_id'], 'same_transcript'=>true,
                'current_source_id'=>$data['current_source_id'], 'ghost_audit'=>$data['ghost_audit']];
        }
        return [$data, $digest];
    }
}
