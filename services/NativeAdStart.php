<?php
declare(strict_types=1);

require_once __DIR__.'/InteractionGuard.php';
require_once __DIR__.'/ChannelPostEntryService.php';

/** The native start orders visits. A reusable post token or paid click does not. */
final class NativeAdStart
{
    private const ORDER = 'native_ad_start_order';

    /** Run before attribution, keyboard replacement or dispatch, including on Telegram. */
    public static function visit(string $platform, int $chatId, array $update, ?array $post, callable $handle): bool
    {
        $message = $update['message'] ?? [];
        if ($platform === 'telegram') {
            if (($message['chat']['type'] ?? 'private') !== 'private' || $chatId <= 0
                || (string)($message['chat']['id'] ?? '') !== (string)$chatId
                || !empty($message['from']['is_bot']) || !isset($message['text'])
                || isset($message['forward_origin']) || isset($message['forward_date']) || isset($message['sender_chat'])) return true;
            // Legacy envelopes can still start a dialogue, but cannot prove a private return.
            if (!isset($message['chat']['type'])) return $handle(false, 0);
            // message_id is ordered within this chat even after a long break in bot updates.
            $stamp = $message['message_id'] ?? null;
        } else {
            $user = $update['user'] ?? null;
            if (($update['update_type'] ?? '') !== 'bot_started' || !is_array($user) || !empty($user['is_bot'])
                || array_intersect(['message','callback','sender','recipient'], array_keys($update))
                || (isset($update['payload'], $update['start_payload']) && $update['payload'] !== $update['start_payload'])) return true;
            $actor = $user['user_id'] ?? $user['id'] ?? null;
            foreach ([$actor, $user['id'] ?? $actor, $update['user_id'] ?? $actor] as $id) {
                if (!self::valid($id) || (string)$id !== (string)-$chatId) return true;
            }
            $stamp = $update['timestamp'] ?? null;
        }
        $eventKey = ChannelPostEntryService::eventKey($platform, $update);
        if (!self::valid($stamp) || $eventKey === '') return $handle(false, 0);

        return self::synchronized($chatId, static function () use (
            $platform, $chatId, $stamp, $eventKey, $post, $handle
        ): bool {
            $before = ChannelPostEntryService::conversation($platform, $chatId);
            $id = (int)($before['id'] ?? 0);
            if ($id) {
                // Older deployments have receipts but no saved native order.
                if ($post) {
                    $q = ConversationDb::connection()->prepare('SELECT 1 FROM post_entries WHERE conversation_id=? AND entry_key=?');
                    $q->execute([$id, hash('sha256', $platform.'|'.$post['bot_key'].'|'.$eventKey)]);
                    if ($q->fetchColumn()) return true;
                }
                if (!self::advance($id, $platform, (string)$stamp)) return true;
            }
            $owner = $before && self::owned($before) ? $id : 0;
            $handled = $handle(true, $owner);
            if (!$id) {
                $created = ChannelPostEntryService::conversation($platform, $chatId);
                if ($created) self::advance((int)$created['id'], $platform, (string)$stamp);
            }
            return $handled;
        });
    }

    public static function synchronized(int $chatId, callable $handle): bool
    {
        return InteractionGuard::synchronized($chatId, 'native_ad_start', $handle);
    }

    private static function valid($stamp): bool
    {
        return (is_int($stamp) || is_string($stamp)) && preg_match('/\A[1-9][0-9]{0,19}\z/D', (string)$stamp) === 1;
    }

    /** Compare and swap only the visit order, retaining the trip, hotel and unrelated metadata. */
    public static function advance(int $id, string $platform, string $stamp, ?int $repeatRecordedAt = null): bool
    {
        if (!self::valid($stamp) || ProjectConfig::projectId() !== 'anytour') return false;
        $pdo = ConversationDb::connection();
        $where = " WHERE id=? AND project_key='anytour' AND channel=? AND status <> 'closed'";
        $q = $pdo->prepare("SELECT COALESCE(metadata_json,'') FROM conversations".$where);
        $q->execute([$id, $platform]);
        $raw = $q->fetchColumn();
        if (!is_string($raw)) return false;
        $meta = $raw === '' ? new stdClass() : json_decode($raw);
        if ($meta === []) $meta = new stdClass();
        if (!is_object($meta)) return false;
        $intent = $meta->hotel_request_intent ?? null;
        $last = $meta->{self::ORDER} ?? ($platform === 'max'
            ? ($intent->catalog_started_at ?? $intent->miniapp_started_at ?? '') : '');
        // Pre-upgrade assigned catalog chats have only the recording clock, precise
        // to the second. Use its upper bound once, never a timezone-less date.
        if ($last === '' && $repeatRecordedAt !== null) $last = (string)($repeatRecordedAt * 1000 + 999);
        if ($last !== '') {
            if (!self::valid($last)) return false;
            $last = (string)$last;
            if (strlen($stamp) < strlen($last) || (strlen($stamp) === strlen($last) && strcmp($stamp, $last) <= 0)) return false;
        }
        if ($repeatRecordedAt !== null && (strlen($stamp) !== 13 || strlen($last) !== 13 || (int)$stamp - (int)$last < 900)) return false;
        $meta->{self::ORDER} = $stamp;
        $json = json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $q = $pdo->prepare('UPDATE conversations SET metadata_json=?'.$where." AND COALESCE(metadata_json,'')=?");
        $q->execute([$json, $id, $platform, $raw]);
        return $q->rowCount() === 1;
    }

    private static function owned(array $row): bool
    {
        return (int)($row['manager_id'] ?? 0) > 0 || in_array($row['status'], ['manager', 'waiting_manager'], true);
    }

    /** A service notice, never a new handoff, AI turn, or delivery promise. */
    public static function acknowledge(int $id, string $platform, int $chatId, MessengerInterface $messenger): void
    {
        if (ProjectConfig::projectId() !== 'anytour'
            || !(($platform === 'max' && $messenger instanceof MaxMessengerAdapter)
                || ($platform === 'telegram' && $messenger instanceof TelegramMessengerAdapter))) return;
        $q = ConversationDb::connection()->prepare("SELECT c.*,u.external_user_id AS actor FROM conversations c
            LEFT JOIN customer_channels u ON u.id=c.customer_channel_id AND u.customer_id=c.customer_id
                AND u.project_key=c.project_key AND u.channel=c.channel AND u.external_chat_id=c.external_chat_id
            WHERE c.project_key='anytour' AND c.channel=? AND c.external_chat_id=? AND c.status<>'closed' LIMIT 2");
        $q->execute([$platform, (string)$chatId]);
        $rows = $q->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) !== 1 || (int)$rows[0]['id'] !== $id || (string)$rows[0]['actor'] !== (string)abs($chatId)
            || !empty($rows[0]['is_test']) || !self::owned($rows[0])) return;
        $messenger->sendSystem($chatId, 'Ваше обращение уже у нас. Напишите здесь, что хотите уточнить у менеджера по этому предложению.');
    }
}
