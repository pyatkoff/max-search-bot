<?php
declare(strict_types=1);

require_once __DIR__.'/ConversationRecordClock.php';
require_once __DIR__.'/InternalOwnerDialogueScope.php';
require_once __DIR__.'/ManagerSelectionOfferChoice.php';
require_once __DIR__.'/ManagerSentSelectionPage.php';

/** Read-only projection of an authorized observation made shortly after delivery. */
final class ManagerSentSelectionSnapshot
{
    public const MAX_AGE_SECONDS = 60;
    private const MAX_BYTES = 8192;

    /** Hash the recorded message, including its scope, sender and native receipt.
     * Raw wall time is bound as a string, never reinterpreted as a UTC instant.
     */
    public static function source(array $meta, array $payload): ?string
    {
        $message = (string)($meta['id'] ?? '');
        $conversation = (string)($meta['conversation_id'] ?? '');
        $customer = (string)($meta['customer_key'] ?? '');
        $platform = $meta['platform'] ?? null;
        $created = $meta['created_at'] ?? $meta['source_created_at'] ?? null;
        $recorded = $meta['created_at_unix'] ?? $meta['source_created_at_unix'] ?? null;
        $json = $payload['metadata_json'] ?? null;
        $text = $payload['text'] ?? null;
        if (!preg_match('/\A[1-9][0-9]{0,19}\z/D', $message)
            || !preg_match('/\A[1-9][0-9]{0,19}\z/D', $conversation)
            || !preg_match('/\A[1-9][0-9]{0,19}\z/D', $customer)
            || !in_array($platform, ['max','telegram'], true)
            || ($meta['project_key'] ?? 'anytour') !== 'anytour'
            || !is_string($created) || $created === ''
            || ($payload['direction'] ?? null) !== 'outbound' || ($payload['sender_type'] ?? null) !== 'manager'
            || !is_string($json) || strlen($json) > 65536
            || !is_string($text) || !ManagerSentSelectionPage::eligible($text)) return null;
        $time = ConversationRecordClock::read($json);
        $metadata = json_decode($json, true, 32);
        if ($time === null || (string)$time !== (string)$recorded
            || ($metadata['project_key'] ?? null) !== 'anytour'
            || (array_key_exists('type', $metadata) && $metadata['type'] !== 'message')
            || array_key_exists('tour_selection', $metadata)) return null;
        return hash('sha256', json_encode([$message, $conversation, $customer, $platform, $created, $time,
            (string)($payload['sender_id'] ?? ''), (string)($payload['external_message_id'] ?? ''), $text, $json], JSON_THROW_ON_ERROR));
    }

    /**
     * Caller must already be authorized for the exact conversation.
     * Reads the original manager message and its own snapshot only.
     * No dispatch, provider I/O, model writes, reconstruction or fallback to a live URL.
     */
    public static function forMessage(PDO $pdo, int $conversationId, int $messageId, string $storedText,
        int $sentUnix, int $cutoffUnix): ?array
    {
        if ($conversationId < 1 || $messageId < 1 || $sentUnix > $cutoffUnix
            || !ManagerSentSelectionPage::eligible($storedText)) return null;
        try {
            $binary = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'BINARY' : 'BLOB';
            $q = $pdo->prepare("SELECT m.id,m.conversation_id,m.channel AS platform,m.created_at,
                m.direction,m.sender_type,m.sender_id,m.external_message_id,m.text,m.metadata_json,
                c.customer_id AS customer_key,c.project_key,ss.source_sha256,ss.observed_at_unix,ss.snapshot_sha256,
                SUBSTR(CAST(ss.snapshot_json AS $binary),1,8193) AS body
                FROM messages m JOIN conversations c ON c.id=m.conversation_id
                JOIN manager_sent_selection_snapshots ss ON ss.message_id=m.id
                JOIN customer_channels cc ON cc.id=c.customer_channel_id AND cc.customer_id=c.customer_id
                    AND cc.project_key=c.project_key AND cc.channel=c.channel
                WHERE m.id=? AND c.id=? AND c.is_test=0 AND c.project_key='anytour'
                  AND c.channel IN ('max','telegram') AND m.channel=c.channel
                  AND m.direction='outbound' AND m.sender_type='manager'
                  AND LENGTH(CAST(m.text AS $binary))<=32768 AND LENGTH(CAST(m.metadata_json AS $binary))<=65536
                  AND NOT ".InternalOwnerDialogueScope::conversationSql('c'));
            $q->execute([$messageId,$conversationId]);
            $row = $q->fetch(PDO::FETCH_ASSOC);
            $q->closeCursor();
            if (!$row || $row['text'] !== $storedText || $row['project_key'] !== 'anytour'
                || ConversationRecordClock::read($row['metadata_json']) !== $sentUnix) return null;
            $row['created_at_unix'] = $sentUnix;
            $source = self::source($row,$row);
            if ($source === null || !hash_equals($source, $row['source_sha256']) || strlen($row['body']) > self::MAX_BYTES
                || !hash_equals($row['snapshot_sha256'], self::digest($source, $row['body']))) return null;
            $observed = (int)$row['observed_at_unix'];
            if ($observed < $sentUnix || $observed > $cutoffUnix || $observed - $sentUnix > self::MAX_AGE_SECONDS) return null;
            $snapshot = json_decode($row['body'], true, 16, JSON_THROW_ON_ERROR);
            if (($snapshot['observed_at_unix'] ?? null) !== $observed
                || !ManagerSentSelectionPage::valid($snapshot)) return null;
            return $snapshot;
        } catch (Throwable $ignored) {
            return null;
        }
    }

    /** Retain all variants or none. Never skew the median towards better-documented offers. */
    public static function comparableTotals(array $snapshot): array
    {
        if (!ManagerSentSelectionPage::valid($snapshot)) return [];
        $out = [];
        foreach ($snapshot['offers'] as $offer) {
            if ($offer['amount'] === null || $offer['departure'] === null || $offer['adults'] === null
                || $offer['children'] === null) return [];
            $terms = [mb_strtolower($offer['departure']),$offer['adults'],$offer['children']];
            $expected ??= $terms;
            if ($expected !== $terms) return [];
            $out[] = $offer['amount'];
        }
        return $out;
    }

    /** The caller links an admitted incoming reply to the last manager selection in the same trip. */
    public static function chosenTotal(array $snapshot, string $customerReply, int $replyUnix): ?int
    {
        if (!ManagerSentSelectionPage::valid($snapshot) || $replyUnix < $snapshot['observed_at_unix']
            || strlen($customerReply) > 2400 || preg_match('//u',$customerReply) !== 1
            || preg_match('~[?？»«"]|(?<!\pL)(?:или|и|не|ни|если|но|ли|пока|подумаю|возможно|наверное)(?!\pL)~iu',$customerReply)
            || !preg_match('~(?<!\pL)(?:выбрали|выбрал[а]?|выбираю|подходит|остановились\s+на|бер[её]м|бронируйте|бронируем|давайте\s+оформим)(?!\pL)~iu',$customerReply)) return null;
        $index = ManagerSelectionOfferChoice::index($customerReply,$snapshot['offers'],$snapshot['ordinal_safe'],false);
        return $index === null ? null : $snapshot['offers'][$index]['amount'];
    }

    /** Pure parse of an already authorized manager message. Do not retain or export the raw text. */
    public static function textPackages(string $text): array
    {
        if (strlen($text) > 32768 || preg_match('//u',$text) !== 1) return [];
        $selection = $links = false;
        $safe = ManagerAiTextRedactor::redact(html_entity_decode($text, ENT_QUOTES|ENT_HTML5, 'UTF-8'),$selection,$links);
        return ManagerSelectionOfferChoice::packages($safe,$selection);
    }

    /** The worker already revalidated and locked the exact source after its read. */
    public static function insert(PDO $pdo, array $meta, array $payload, array $snapshot): bool
    {
        $source = self::source($meta, $payload);
        if (!$pdo->inTransaction() || $source === null || !ManagerSentSelectionPage::valid($snapshot)) return false;
        $sent = ConversationRecordClock::read($payload['metadata_json']);
        $observed = $snapshot['observed_at_unix'];
        $now = time();
        if ($observed < $sent || $observed > $now || $now - $sent > self::MAX_AGE_SECONDS) return false;
        $json = json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (strlen($json) > self::MAX_BYTES) return false;
        $q = $pdo->prepare('INSERT INTO manager_sent_selection_snapshots
            (message_id,source_sha256,observed_at_unix,snapshot_json,snapshot_sha256) VALUES (?,?,?,?,?)');
        $q->execute([$meta['id'], $source, $observed, $json, self::digest($source, $json)]);
        return $q->rowCount() === 1;
    }

    private static function digest(string $source, string $json): string
    {
        return hash('sha256', "manager_sent_selection_v1\0".$source."\0".$json);
    }
}
