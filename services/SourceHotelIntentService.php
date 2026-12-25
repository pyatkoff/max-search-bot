<?php
declare(strict_types=1);

require_once __DIR__.'/ConversationDb.php';
require_once __DIR__.'/ProjectConfig.php';

/** A tourist's explicit hotel choice, separate from attribution and trip needs. */
final class SourceHotelIntentService
{
    private const KEY = 'hotel_request_intent';

    public static function begin(int $conversationId, array $post): array
    {
        try {
            $row = self::row($conversationId);
            if (!self::writable($row) || ($post['platform'] ?? '') !== $row['channel']
                || (int)($post['source_id'] ?? 0) !== (int)$row['source_id']
                || (int)($post['publication_id'] ?? 0) < 1 || (int)($post['version_id'] ?? 0) < 1
                || !is_string($post['hotel_name'] ?? null) || trim($post['hotel_name']) === '') return [];
            $previous = self::state($row, false);
            $stamp = $post['miniapp_started_at'] ?? null;
            $miniapp = $row['channel'] === 'max' && is_string($stamp) && preg_match('/\A[1-9][0-9]{0,19}\z/D',$stamp);
            $state = ['schema'=>1, 'conversation_id'=>$conversationId, 'platform'=>$row['channel'],
                'source_id'=>(int)$row['source_id'], 'publication_id'=>(int)$post['publication_id'],
                'version_id'=>(int)$post['version_id'], 'hotel_name'=>trim($post['hotel_name']),
                'choice'=>'pending', 'token'=>bin2hex(random_bytes(16)), 'prompted'=>false, 'needs_progressed'=>false];
            if ($miniapp) {
                $last = $previous['miniapp_started_at'] ?? '';
                if (is_string($last) && (strlen($stamp) < strlen($last)
                    || (strlen($stamp) === strlen($last) && strcmp($stamp, $last) <= 0))) return $previous;
                $state['miniapp_started_at'] = $stamp;
                return self::openEntry($row, $state, $previous);
            }
            if (($post['native_start'] ?? false) === true) return self::openEntry($row, $state, $previous);
            // Without a verified new start, a saved choice is not a request to reopen.
            if ($previous && ($previous['choice'] !== 'pending' || self::identity($previous) === self::identity($state))) return $previous;
            return self::save($row, $state) ? $state : [];
        } catch (Throwable $ignored) { return []; }
    }

    /** Cross-ledger order is defined by the event pointer, never by wall-clock seconds. */
    private const LATEST_ENTRY = " FROM conversation_events WHERE conversation_id=? AND event_type IN ('channel_post_entry','max2_catalog_entry') ORDER BY id DESC LIMIT 1";

    /** null means no catalog boundary. A damaged catalog receipt still blocks older posts. */
    private static function catalogReceipt(int $conversationId, ?string &$receiptJson = null): ?array
    {
        $q = ConversationDb::connection()->prepare("SELECT id,event_type,actor_type,payload_json".self::LATEST_ENTRY);
        $q->execute([$conversationId]);
        $event = $q->fetch();
        if (!$event || $event['event_type'] !== 'max2_catalog_entry') return null;
        $receiptJson = (string)$event['payload_json'];
        $payload = json_decode($receiptJson, true);
        if ($event['actor_type'] !== 'system' || !is_string($payload['catalog_entry_id'] ?? null)
            || !preg_match('/\A[1-9][0-9]{0,19}\z/D', $payload['catalog_entry_id'])
            || !is_string($payload['offer_id'] ?? null)) return [];
        require_once __DIR__.'/Max2HotelCatalog.php';
        $hotel = Max2HotelCatalog::row($payload['offer_id']);
        if (!$hotel) return [];
        return ['catalog_event_id'=>(string)$event['id'], 'catalog_entry_id'=>$payload['catalog_entry_id'],
            'offer_id'=>$payload['offer_id'], 'hotel_name'=>$hotel['name']];
    }

    public static function catalogReturnClock(int $conversationId, string $entryId, string $offer): ?int
    {
        $receipt = self::catalogReceipt($conversationId, $receiptJson);
        if (!$receipt || $receipt['catalog_entry_id'] !== $entryId || $receipt['offer_id'] !== $offer) return null;
        require_once __DIR__.'/ConversationRecordClock.php';
        return ConversationRecordClock::read($receiptJson);
    }

    public static function blocksPost(int $conversationId): bool
    {
        return self::catalogReceipt($conversationId) !== null;
    }

    /** Catalog starts are recorded before qualification. Never borrow a post or a client-supplied title. */
    public static function beginCatalog(int $conversationId, array $incoming): array
    {
        $row = self::row($conversationId);
        if (!self::writable($row) || $row['channel'] !== 'max' || ($incoming['platform'] ?? '') !== 'max'
            || ($incoming['type'] ?? '') !== 'bot_started' || ($incoming['entry_kind'] ?? '') !== 'hotel_catalog'
            || isset($incoming['source_post_context'])) return [];
        $receipt = self::catalogReceipt($conversationId);
        if (!$receipt || $receipt['catalog_entry_id'] !== ($incoming['catalog_entry_id'] ?? null)
            || $receipt['offer_id'] !== ($incoming['catalog_offer_id'] ?? null)) return [];
        $q = ConversationDb::connection()->prepare("SELECT e.id,e.offer_id,e.external_user_id FROM max2_catalog_entries e
            JOIN conversations c ON c.id=e.conversation_id AND c.customer_channel_id=e.customer_channel_id
            JOIN customer_channels u ON u.id=c.customer_channel_id AND u.customer_id=c.customer_id
              AND u.project_key=c.project_key AND u.channel=c.channel AND u.external_user_id=e.external_user_id
            JOIN post_channels pc ON pc.source_id=c.source_id AND pc.platform='max' AND pc.is_enabled=1
              AND pc.channel_id='-80492244209683' AND pc.bot_key='id9704048781_1_bot'
            WHERE e.conversation_id=? AND c.source_id=? ORDER BY e.id DESC LIMIT 1");
        $q->execute([$conversationId, (int)$row['source_id']]);
        $entry = $q->fetch();
        if (!$entry || (string)$entry['id'] !== $receipt['catalog_entry_id'] || $entry['offer_id'] !== $receipt['offer_id']
            || $entry['external_user_id'] !== (string)($incoming['user']['external_user_id'] ?? '')) return [];
        $previous = self::state($row, false);
        $sameReceipt = ($previous['catalog_event_id'] ?? null) === $receipt['catalog_event_id'];
        $stamp = (string)($incoming['raw']['timestamp'] ?? '');
        $repeat = !empty($incoming['catalog_repeat']);
        if ($repeat) {
            // Same paid click, still the current dialogue and offer. MAX
            // timestamps are milliseconds. Respect the MiniApp's 900 ms tap guard.
            if (!$sameReceipt || $previous['source_id'] !== (int)$row['source_id']
                || !preg_match('/\A[1-9][0-9]{12}\z/D',$stamp)
                || !isset($previous['catalog_started_at'])
                || (int)$stamp - (int)$previous['catalog_started_at'] < 900) return [];
        } elseif ($sameReceipt) return self::state($row);
        $state = $receipt + ['schema'=>2, 'conversation_id'=>$conversationId, 'platform'=>'max',
            'source_id'=>(int)$row['source_id'], 'choice'=>'pending', 'token'=>bin2hex(random_bytes(16)),
            'prompted'=>false, 'needs_progressed'=>false];
        if (preg_match('/\A[1-9][0-9]{12}\z/D',$stamp)) $state['catalog_started_at'] = $stamp;
        $opened = self::openEntry($row, $state, $previous);
        if ($opened && $repeat) $opened['catalog_repeat'] = true;
        return $opened;
    }

    private static function identity(array $state): string
    {
        return $state['schema'] === 2 ? 'catalog:'.$state['offer_id'] : 'post:'.$state['publication_id'].':'.$state['version_id'];
    }

    /** A new native start owns a new keyboard. The return flag is request-local, never replayable. */
    private static function openEntry(array $row, array $state, array $previous): array
    {
        $returning = $previous && $previous['source_id'] === $state['source_id'];
        if ($returning) {
            // Preserve explicit needs in their canonical store. A different hotel needs its own
            // consent and may never inherit the old hotel's completed qualification.
            $identity = self::identity($state);
            if (self::identity($previous) === $identity) {
                $state['choice'] = $previous['choice'];
                $state['needs_progressed'] = !empty($previous['needs_progressed']);
            }
            // Remember at most one explicit choice while another card is undecided. Only
            // the exact re-opened card can recover it, never its old keyboard or receipt.
            $prior = $previous['choice'] === 'pending' ? ($previous['prior_selection'] ?? null)
                : ['identity'=>self::identity($previous), 'choice'=>$previous['choice']];
            if ($state['choice'] === 'pending' && is_string($prior['identity'] ?? null)
                && in_array($prior['choice'] ?? null, ['same','other'], true)) {
                if ($prior['identity'] === $identity) $state['choice'] = $prior['choice'];
                else $state['prior_selection'] = $prior;
            }
            if ($state['choice'] !== 'pending') $state['prompted'] = true;
            if (isset($previous['input_message_id'])) $state['input_message_id'] = $previous['input_message_id'];
            if (isset($previous['miniapp_started_at'])) $state['miniapp_started_at'] ??= $previous['miniapp_started_at'];
        }
        return self::save($row, $state) ? $state + ['entry_return'=>$returning] : [];
    }

    public static function current(int $conversationId): array
    {
        try { return self::state(self::row($conversationId)); }
        catch (Throwable $ignored) { return []; }
    }

    public static function prompted(int $conversationId, string $token): void
    {
        try {
            // A MAX post receipt follows its greeting. The exact fresh token owns this acknowledgement.
            $row = self::row($conversationId); $state = self::state($row, false);
            if (!$state || $state['choice'] !== 'pending' || !hash_equals($state['token'], $token)
                || $state['prompted']) return;
            $state['prompted'] = true;
            self::save($row, $state);
        } catch (Throwable $ignored) {}
    }

    public static function callback(string $payload): ?array
    {
        if (preg_match('/\Ahotel_intent_(same|other):([a-f0-9]{32})\z/D', $payload, $m) !== 1) return null;
        return ['choice'=>$m[1], 'token'=>$m[2]];
    }

    /** Bind both buttons to this hotel, conversation and unresolved date pair. */
    public static function periodKey(array $intent, array $period): string
    {
        if (($period['kind'] ?? '') !== 'undecided' || ($intent['choice'] ?? 'pending') === 'pending') return '';
        require_once __DIR__.'/NativeDateService.php';
        if (!NativeDateService::isTodayOrFuture($period['from']) || !NativeDateService::isTodayOrFuture($period['to'])) return '';
        return substr(hash('sha256', $intent['token'].'|'.$period['from'].'|'.$period['to']), 0, 32);
    }

    public static function buttons(array $state): array
    {
        if (($state['choice'] ?? '') !== 'pending'
            || preg_match('/\A[a-f0-9]{32}\z/D', (string)($state['token'] ?? '')) !== 1) return [];
        return [[['text'=>'В этот отель', 'callback_data'=>'hotel_intent_same:'.$state['token']]],
            [['text'=>'Подобрать другой', 'callback_data'=>'hotel_intent_other:'.$state['token']]]];
    }

    /** A later click on the same keyboard may decline the initially selected hotel once. */
    public static function choose(int $conversationId, array $callback, string $inputId = ''): array
    {
        try {
            $row = self::row($conversationId); $state = self::state($row);
            if (!$state || !self::writable($row)
                || (int)$row['source_id'] !== $state['source_id']
                || !in_array($callback['choice'] ?? '', ['same','other'], true)
                || !is_string($callback['token'] ?? null) || !hash_equals($state['token'], $callback['token'])) return [];
            $change = $state['choice'] === 'same' && $callback['choice'] === 'other';
            if ($state['choice'] !== 'pending' && !$change) return [];
            if ($change && ($inputId === '' || substr($inputId, 0, 180) === ($state['input_id'] ?? ''))) return [];
            $selected = self::apply($row, $state, $callback['choice'], $inputId, true);
            if ($selected && $change) $selected['changed_hotel'] = true;
            return $selected;
        } catch (Throwable $ignored) { return []; }
    }

    /** Explicit words are accepted without a click. Other text stays with the need collector. */
    public static function fromText(int $conversationId, string $text, string $inputId = ''): array
    {
        try {
            $row = self::row($conversationId); $state = self::state($row);
            if (!$state || !self::writable($row)) return [];
            $choice = self::interpret($text, $state['hotel_name'], $state['choice'] === 'pending');
            if ($choice === null || $choice === $state['choice'] || $inputId === '') return [];
            // Recorder deduplication must not let an older text delivery undo a newer choice.
            $q = ConversationDb::connection()->prepare("SELECT id,text,metadata_json FROM messages WHERE conversation_id=? AND direction='inbound' AND sender_type='customer' AND external_message_id=? ORDER BY id DESC LIMIT 2");
            $q->execute([$conversationId, $inputId]); $rows = $q->fetchAll();
            if (count($rows) !== 1 || $rows[0]['text'] !== $text) return [];
            $input = $rows[0]; $meta = json_decode((string)$input['metadata_json'], true);
            if (!is_array($meta) || ($meta['type'] ?? '') !== 'message' || ($meta['linked_message']['type'] ?? '') === 'forward'
                || (int)$input['id'] <= (int)($state['input_message_id'] ?? 0)) return [];
            $q = ConversationDb::connection()->prepare("SELECT MAX(id) FROM messages WHERE conversation_id=? AND direction='inbound' AND sender_type='customer'");
            $q->execute([$conversationId]);
            if ((int)$q->fetchColumn() !== (int)$input['id']) return [];
            $state['input_message_id'] = (int)$input['id'];
            return self::apply($row, $state, $choice, $inputId);
        } catch (Throwable $ignored) { return []; }
    }

    public static function interpret(string $text, string $hotelName, bool $pending): ?string
    {
        $text = trim($text);
        if ($text === '' || strlen($text) > 12000) return null;
        if (preg_match('/(*UCP)\b(?:друг(?:ой|ие)\s+(?:отел[ьи]|вариант[ы]?)\s+(?:(?:мне|нам)\s+)?не\s+(?:нуж|интерес|рассматрива|хоч)|не\s+(?:нужен|нужны|хочу|хотим|интересует|интересуют|рассматриваю|рассматриваем)\s+друг)/iu', $text) === 1) return null;
        if ($pending && preg_match('/\Aнет(?:\s*[,!.;]|\s*$)/iu', $text) === 1) return 'other';
        if (preg_match('/(*UCP)\b(?:не\s+(?:в\s+)?этот\s+отель|друг(?:ой|ие)\s+(?:отел[ьи]|вариант[ы]?)|по\s+(?:моим|своим|нашим)\s+пожеланиям|под\s+(?:мой|свой|наш)\s+запрос)\b/iu', $text) === 1) {
            return 'other';
        }
        if (preg_match('/(*UCP)\bэтот\s+отель\s+(?:мне\s+|нам\s+)?не\s+(?:подходит|подойд[её]т|нужен|интересует)/iu', $text) === 1) return 'other';
        if (preg_match('/(*UCP)\bне\s+|\?|\b(?:если|возможно|может)\b/iu', $text) === 1) return null;
        if (preg_match('/(*UCP)\A(?:да\s*[,!.]?\s*)?(?:в\s+)?этот\s+отель(?:\s*[,!.;]|\s+(?:на|для|из|с)\s+|\s*$)/iu', $text) === 1) return 'same';
        if (preg_match('/(*UCP)\A(?:да\s*[,!.]?\s*)?(?:хочу|хотим|нужен|интересует|рассчитайте|подберите)\s+(?:тур\s+)?(?:в\s+)?этот\s+отель\b/iu', $text) === 1) return 'same';
        if ($pending && preg_match('/\A(?:да|ага|конечно)(?:\s*[,!.;]|\s*$)/iu', $text) === 1) return 'same';
        if ($hotelName !== '' && preg_match('/(*UCP)\b(?:хочу|хотим|нужен|интересует|рассчитайте|подберите)\s+(?:тур\s+)?(?:в\s+)?'.preg_quote($hotelName, '/').'\b/iu', $text) === 1) return 'same';
        if (preg_match('/\A(?:хочу|хотим|нужен|интересует|рассчитайте|подберите)\s+(?:тур\s+)?(?:в\s+)?[A-Za-z][A-Za-z0-9 &\x27.-]{2,}/iu', $text) === 1) return 'other';
        return null;
    }

    public static function choiceOnly(string $text): bool
    {
        return preg_match('/\A\s*(?:да|нет|ага|конечно|(?:да\s*[,!]?[ ]*)?(?:(?:хочу|хотим)\s+)?(?:в\s+)?этот\s+отель|(?:подберите|подобрать|нужен)\s+другой(?:\s+отель)?|(?:под\s+)?(?:мой|свой|наш)\s+запрос)\s*[.!]?\s*\z/iu', $text) === 1;
    }

    /** A successful canonical need application belongs to this entry, not an older complete trip. */
    public static function needsProgressed(int $conversationId): void
    {
        try {
            $row = self::row($conversationId); $state = self::state($row);
            if (!$state || !empty($state['needs_progressed'])) return;
            $state['needs_progressed'] = true;
            self::save($row, $state);
        } catch (Throwable $ignored) {}
    }

    /** Safe read model for an already-authorized manager/AI context; no callback token. */
    public static function projection(int $conversationId): array
    {
        $state = self::current($conversationId);
        if (!$state) return [];
        if ($state['schema'] === 2) {
            return ['status'=>['same'=>'catalog_hotel','other'=>'custom_request','pending'=>'unconfirmed'][$state['choice']],
                'entry_kind'=>'hotel_catalog','offer_id'=>$state['offer_id'],
                'source_hotel_name'=>$state['hotel_name'],'label'=>self::label($state)];
        }
        return ['status'=>['same'=>'post_hotel','other'=>'custom_request','pending'=>'unconfirmed'][$state['choice']],
            'source_hotel_name'=>$state['hotel_name'], 'publication_id'=>$state['publication_id'],
            'version_id'=>$state['version_id'], 'label'=>self::label($state)];
    }

    private static function label(array $state): string
    {
        if ($state['choice'] === 'same') return 'Хочет тур в '.$state['hotel_name'];
        if ($state['choice'] === 'other') return 'Нужен подбор по пожеланиям';
        return 'Выбор отеля пока не подтверждён';
    }

    public static function clearForStart(string $platform, $chatId): void
    {
        if (ProjectConfig::projectId() !== 'anytour' || !in_array($platform, ['max','telegram'], true)) return;
        try {
            $q = ConversationDb::connection()->prepare("SELECT id FROM conversations WHERE project_key='anytour' AND channel=? AND external_chat_id=? AND status='ai' ORDER BY id DESC LIMIT 1");
            $q->execute([$platform, (string)$chatId]); $id = (int)$q->fetchColumn();
            if ($id > 0) { $row = self::row($id); if (self::state($row, false)) self::save($row, null); }
        } catch (Throwable $ignored) {}
    }

    private static function apply(array $row, array $state, string $choice, string $inputId, bool $button = false): array
    {
        $state['choice'] = $choice;
        unset($state['prior_selection']);
        // Only a first "same" click leaves its sibling "other" button usable.
        // Text answers and "other" close the entire keyboard, including replays.
        if (!$button || $choice !== 'same') $state['token'] = bin2hex(random_bytes(16));
        $state['input_id'] = substr($inputId, 0, 180);
        return self::save($row, $state, $button) ? $state : [];
    }

    private static function row(int $id): array
    {
        if ($id < 1 || !ConversationDb::isConfigured()) return [];
        $q = ConversationDb::connection()->prepare('SELECT id,project_key,channel,status,manager_id,source_id,metadata_json FROM conversations WHERE id=? LIMIT 1');
        $q->execute([$id]); $row = $q->fetch();
        return is_array($row) && $row['project_key'] === 'anytour'
            && in_array($row['channel'], ['max','telegram'], true) ? $row : [];
    }

    private static function state(array $row, bool $current = true): array
    {
        if (!$row) return [];
        $metadata = json_decode((string)($row['metadata_json'] ?? ''), true);
        $s = is_array($metadata) ? ($metadata[self::KEY] ?? null) : null;
        if (!is_array($s) || !in_array($s['schema'] ?? null, [1,2], true) || ($s['conversation_id'] ?? null) !== (int)$row['id']
            || ($s['platform'] ?? null) !== $row['channel'] || !is_string($s['hotel_name'] ?? null)
            || trim($s['hotel_name']) === '' || strlen($s['hotel_name']) > 720
            || !in_array($s['choice'] ?? null, ['pending','same','other'], true)
            || !is_string($s['token'] ?? null) || preg_match('/\A[a-f0-9]{32}\z/D', $s['token']) !== 1
            || !is_bool($s['prompted'] ?? null)) return [];
        if (!is_int($s['source_id'] ?? null) || $s['source_id'] < 1) return [];
        if ($s['schema'] === 2) {
            if ($row['channel'] !== 'max' || $s['source_id'] !== (int)$row['source_id']) return [];
            if ($current) {
                $receipt = self::catalogReceipt((int)$row['id']);
                if (!$receipt) return [];
                foreach ($receipt as $key=>$value) if (($s[$key] ?? null) !== $value) return [];
            }
        } else {
            foreach (['publication_id','version_id'] as $key) if (!is_int($s[$key] ?? null) || $s[$key] < 1) return [];
            if ($current && $row['channel'] === 'max' && self::blocksPost((int)$row['id'])) return [];
        }
        return $s;
    }

    private static function writable(array $row): bool
    {
        return ProjectConfig::projectId() === 'anytour' && $row && ($row['project_key'] ?? '') === 'anytour' && ($row['status'] ?? '') === 'ai'
            && (int)($row['manager_id'] ?? 0) === 0;
    }

    /** Preserve unrelated metadata and refuse a concurrent claim, source change or write. */
    private static function save(array $row, ?array $state, bool $button = false): bool
    {
        if (!self::writable($row)) return false;
        $raw = (string)($row['metadata_json'] ?? '');
        $metadata = $raw === '' ? [] : json_decode($raw, true);
        if (!is_array($metadata) || ($metadata !== [] && array_is_list($metadata))) return false;
        if ($state === null) unset($metadata[self::KEY]); else $metadata[self::KEY] = $state;
        $json = json_encode((object)$metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $sql = "UPDATE conversations SET metadata_json=? WHERE id=? AND project_key='anytour' AND channel=? AND source_id=? AND status='ai' AND (manager_id IS NULL OR manager_id=0) AND COALESCE(metadata_json,'')=?";
        $params = [$json, (int)$row['id'], $row['channel'], (int)$row['source_id'], $raw];
        if (($state['schema'] ?? null) === 2) {
            $sql .= ' AND (SELECT id'.self::LATEST_ENTRY.')=?';
            array_push($params, (int)$row['id'], $state['catalog_event_id']);
        } elseif ($state && $row['channel'] === 'max' && isset($state['input_id'])) {
            $sql .= " AND COALESCE((SELECT event_type".self::LATEST_ENTRY."),'') <> 'max2_catalog_entry'";
            $params[] = (int)$row['id'];
        }
        if ($button && $state['schema'] === 1) {
            // A new entry can leave an earlier explicit choice in place. Its
            // old keyboard must not act on the newly opened publication.
            $sql .= ' AND (SELECT publication_id=? AND version_id=? FROM post_entries WHERE conversation_id=? ORDER BY id DESC LIMIT 1)';
            array_push($params, $state['publication_id'], $state['version_id'], (int)$row['id']);
        }
        $q = ConversationDb::connection()->prepare($sql);
        $q->execute($params);
        return $q->rowCount() === 1;
    }
}
