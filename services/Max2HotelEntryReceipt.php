<?php
declare(strict_types=1);

/** A MAX hotel link identifies a post. The tag is only a candidate until
 * independently matched to the originating launch, time, actor and post. */
final class Max2HotelEntryReceipt
{
    /** Never pass the tagged form into the ordinary traffic, message or funnel stores. */
    public static function decode(array $update): ?array
    {
        if (ProjectConfig::projectId() !== 'anytour' || ($update['update_type'] ?? null) !== 'bot_started'
            || isset($update['message']) || isset($update['callback'])) return null;
        $payload = $update['payload'] ?? $update['start_payload'] ?? null;
        foreach (['payload', 'start_payload'] as $name) {
            if (array_key_exists($name, $update) && $update[$name] !== $payload) return null;
        }
        if (!is_string($payload) || !preg_match('/\Am2h_([A-Za-z0-9_-]{24})_([0-9a-f]{30})\z/D', $payload, $parts)) return null;
        $user = $update['user'] ?? null;
        if (!is_array($user) || !empty($user['is_bot'])) return null;
        $actor = $user['user_id'] ?? $user['id'] ?? null;
        foreach ([$actor, $user['id'] ?? $actor, $update['user_id'] ?? $actor] as $id) {
            if (!(is_int($id) || is_string($id)) || (string)$id !== (string)$actor
                || !preg_match('/\A[1-9][0-9]{0,18}\z/D', (string)$id) || (string)(int)$id !== (string)$id) return null;
        }
        $stamp = $update['timestamp'] ?? null;
        if (!(is_int($stamp) || is_string($stamp)) || !preg_match('/\A[1-9][0-9]{0,19}\z/D', (string)$stamp)) return null;
        return ['post'=>'p_'.$parts[1], 'actor'=>(string)$actor, 'digest'=>hash('sha256','anytour/max2/bind/v1|'.$parts[2])];
    }

    /** Called only after recordEntry has committed and the existing V2 hook has returned. */
    public static function observe(array $record, array $post, string $eventKey): void
    {
        if (($record['duplicate'] ?? null) !== false || ($post['project_key'] ?? null) !== 'anytour'
            || ($post['platform'] ?? null) !== 'max' || !ConversationDb::isConfigured()) return;
        require_once __DIR__.'/Max2CommonFrameV2.php';
        require_once __DIR__.'/Max2CommonEntryEvidenceV2.php';
        $request = Max2CommonFrameV2::currentRequest('bot_started');
        if (!$request || !Max2CommonFrameV2::sha($eventKey)
            || ChannelPostEntryService::eventKey('max', $request) !== $eventKey) return;
        $tag = self::decode($request);
        if (!$tag || $tag['post'] !== ($post['start_payload'] ?? null)) return;
        $id = (string)($record['entry_id'] ?? '');
        $pdo = ConversationDb::connection();
        if (!Max2CommonFrameV2::id($id) || $pdo->inTransaction()) return;
        $q = $pdo->prepare('SELECT /*+ MAX_EXECUTION_TIME(250) */ conversation_id FROM post_entries WHERE id=? LIMIT 1');
        $q->execute([$id]);
        $conversation = (string)$q->fetchColumn();
        $q->closeCursor();
        $map = dirname(__DIR__).'/resources/max2-common-v2/canonical-map-v1055.json';
        $e = (new Max2CommonEntryEvidenceV2($pdo, $map))->read($id, $conversation, $tag['actor'], $eventKey);
        if (!$e || $e['publication_id'] !== (string)($post['publication_id'] ?? '')
            || $e['version_id'] !== (string)($record['version_id'] ?? '')
            || $e['version_id'] !== (string)($post['version_id'] ?? '')) return;
        // A second claim cannot replace the original receipt, including its first observed time.
        // No upsert, fallback to a recent conversation, or retry on ambiguous write.
        $q = $pdo->prepare('INSERT INTO max2_hotel_entry_receipts_v1 (entry_id,conversation_id,tag_sha256,observed_at_unix) VALUES (?,?,?,?)');
        $q->execute([$id,$conversation,$tag['digest'],time()]);
    }
}
