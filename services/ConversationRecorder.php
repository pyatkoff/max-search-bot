<?php
require_once __DIR__ . '/ConversationDb.php';
require_once __DIR__ . '/ConversationRecordClock.php';
require_once __DIR__ . '/ProjectConfig.php';
require_once __DIR__ . '/RoutingAccessService.php';

/**
 * Best-effort mirror of live dialogues into the dedicated conversation DB.
 * Any recorder failure is swallowed so it can never block the production bot.
 */
class ConversationRecorder
{
    // Request-local provenance, never recovered from the mutable last dialogue.
    private static ?array $wizardInput = null;
    private static array $wizardReceipts = [];
    private static string $wizardReceiptReason = 'input_unavailable';
    private static ?array $solInput = null;
    private static ?array $solDuplicate = null;

    public static function inbound(array $incoming): bool
    {
        self::$solInput = self::$solDuplicate = null;
        $conversationId = null;
        $duplicate = null;
        return self::recordInbound($incoming, ProjectConfig::projectId(), true, $conversationId, $duplicate);
    }

    /** Explicit server-owned scope; callers must check persistence before acknowledging. */
    public static function inboundForProject(string $projectKey, array $incoming, ?int &$conversationId = null, ?bool &$duplicate = null): bool
    {
        self::$solInput = self::$solDuplicate = null;
        $conversationId = null;
        $duplicate = false;
        if (!preg_match('/\A[a-z0-9][a-z0-9_-]{0,63}\z/D', $projectKey)) return false;
        return self::recordInbound($incoming, $projectKey, false, $conversationId, $duplicate);
    }

    /** MAX starts can return before the common dispatcher; record geography without a second start event. */
    public static function captureEntryRegion(array $incoming): bool
    {
        require_once __DIR__ . '/ConversationEntryRegionService.php';
        if (ConversationEntryRegionService::candidate($incoming) === null) return true;
        try {
            if (!ConversationDb::isConfigured()) return false;
            $user = (array)($incoming['user'] ?? []);
            $platform = strtolower(trim((string)($incoming['platform'] ?? '')));
            $externalUserId = trim((string)($user['external_user_id'] ?? ''));
            $chatId = trim((string)($user['chat_id'] ?? ''));
            if ($externalUserId === '' || $chatId === '') return false;
            $project = ProjectConfig::projectId();
            $sourceKey = trim((string)($incoming['source_key'] ?? ProjectConfig::get('routing.source_key',$platform.':default')));
            $id = self::ensureConversation($platform,$externalUserId,$chatId,$user,$sourceKey,$project,true,true);
            return $id > 0 && ConversationEntryRegionService::record($id,$project,$incoming,ConversationDb::connection());
        } catch (Throwable $e) { self::logFailure('entry_region',$e); return false; }
    }

    private static function recordInbound(array $incoming, string $projectKey, bool $legacy, ?int &$conversationId, ?bool &$duplicate): bool
    {
        $conversationId = null;
        $duplicate = false;
        self::$wizardInput = null;
        self::$wizardReceipts = [];
        self::$wizardReceiptReason = 'input_unavailable';
        try {
            if (!ConversationDb::isConfigured()) return false;
            $user = (array)($incoming['user'] ?? []);
            $platform = strtolower(trim((string)($incoming['platform'] ?? '')));
            $externalUserId = trim((string)($user['external_user_id'] ?? ''));
            $chatId = trim((string)($user['chat_id'] ?? ''));
            if ($platform === '' || $externalUserId === '' || $chatId === '') return false;
            $sourceKey=trim((string)($incoming['source_key']??($legacy ? ProjectConfig::get('routing.source_key',$platform.':default') : $platform.':default')));

            $conversationId = self::ensureConversation($platform, $externalUserId, $chatId, $user, $sourceKey, $projectKey, $legacy);
            if (!$conversationId) return false;

            $type = (string)($incoming['type'] ?? 'message');
            if ($platform === 'max' && $type === 'bot_started') {
                self::recordEntryRegion($conversationId,$projectKey,$incoming);
                $payload = ['source_key'=>$sourceKey];
                if (!$legacy) {
                    foreach (['delivery_key','bot_key','repair_context'] as $key) {
                        if (isset($incoming[$key])) $payload[$key] = $incoming[$key];
                    }
                    // An Apple MAX start retains only a finite provenance class. Never
                    // persist the raw native start parameter, which may contain opaque data.
                    if ($projectKey === 'appleservice39'
                        && in_array($incoming['repair_start_class'] ?? null,
                            ['recognized','empty','unrecognized_apple','other'], true)) {
                        $payload['repair_start_class'] = $incoming['repair_start_class'];
                    }
                }
                return self::eventForConversation($conversationId, 'bot_started', $payload, 'system');
            }
            $attachments = array_values(array_filter((array)($incoming['attachments'] ?? []), 'is_array'));
            $text = $type === 'contact'
                ? (string)($incoming['contact_phone'] ?? '')
                : ($type === 'callback' ? (string)($incoming['callback_data'] ?? '') : (string)($incoming['text'] ?? ''));
            if ($type === 'message' && trim($text) === '' && $attachments) $text = self::attachmentPreview($attachments);
            $messageId = trim((string)($incoming['message_id'] ?? ''));
            if ($messageId === '' && $type === 'callback') $messageId = trim((string)($incoming['callback_id'] ?? ''));

            $pdo = ConversationDb::connection();
            if ($messageId !== '') {
                $check = $pdo->prepare('SELECT id FROM messages WHERE conversation_id=? AND direction=? AND external_message_id=? LIMIT 1');
                $check->execute([$conversationId, 'inbound', $messageId]);
                if ($check->fetchColumn()) {
                    $duplicate = true;
                    self::$wizardReceiptReason = 'duplicate_input';
                    if ($legacy && $projectKey==='anytour' && in_array($platform,['max','telegram'],true) && $type==='message') {
                        self::$solDuplicate = [$chatId,$messageId];
                    }
                    return true;
                }
            }
            self::recordEntryRegion($conversationId,$projectKey,$incoming);

            $metadata = ['type'=>$type, 'username'=>(string)($user['username'] ?? ''), 'source_key'=>$sourceKey];
            if (!$legacy) {
                foreach (['delivery_key','bot_key'] as $key) {
                    if (isset($incoming[$key])) $metadata[$key] = $incoming[$key];
                }
            }
            if ($attachments) $metadata['attachments'] = $attachments;
            $linked=(array)($incoming['linked_message']??[]);
            if(in_array((string)($linked['type']??''),['reply','forward'],true)) $metadata['linked_message']=$linked;
            $native=$incoming['raw']['message']??[];
            $bot=$projectKey==='anytour'&&(($user['is_bot']??false)===true
                ||($native['from']['is_bot']??false)===true||($native['sender']['is_bot']??false)===true);
            if($bot)$metadata['is_bot']=true;
            $automatic = $projectKey==='anytour' && in_array($platform,['max','telegram'],true)
                && !$bot && in_array($type,['message','contact'],true) && trim($text)!=='' && !$pdo->inTransaction();
            if($automatic){
                try {
                    require_once __DIR__.'/ManagerAutomaticDraftDispatch.php';
                    $lane=$pdo->prepare("SELECT status,manager_id FROM conversations WHERE id=? AND is_test=0");
                    $lane->execute([$conversationId]);$routing=$lane->fetch(PDO::FETCH_ASSOC);$lane->closeCursor();
                    $automatic=$routing!==false && in_array($routing['status'],['ai','waiting_manager','manager'],true);
                    if($automatic){
                        $metadata['_ghost_quiet_ms']=ManagerAutomaticDraftDispatch::INBOUND_QUIET_MS;
                        if($routing['status']==='ai' && $routing['manager_id']===null && !preg_match('~^/start(?:@\w+)?(?:\s|$)~iu',trim($text)))
                            $metadata['_ghost_before_handoff']=true;
                    }
                } catch (Throwable $ignored) {
                    $automatic = false;
                    self::logFailure('ghost_routing',new RuntimeException('automatic_routing_unavailable'));
                }
            }
            $recordedMs=(int)(microtime(true)*1000);
            $receivedMs=(int)(($_SERVER['REQUEST_TIME_FLOAT']??0)*1000);
            $meta = self::json($automatic && $receivedMs>0
                ? ManagerAutomaticDraftDispatch::stampWebhookMessage($metadata,$recordedMs,$receivedMs)
                : ConversationRecordClock::stamp($metadata,intdiv($recordedMs,1000)));
            $stmt = $pdo->prepare('INSERT INTO messages (conversation_id,direction,sender_type,sender_id,channel,external_message_id,text,metadata_json) VALUES (?,?,?,?,?,?,?,?)');
            $stmt->execute([$conversationId,'inbound','customer',$externalUserId,$platform,$messageId !== '' ? $messageId : null,$text,$meta]);
            $savedMs = $automatic ? (int)(microtime(true)*1000) : null;
            $inputId = (string)$pdo->lastInsertId();
            // The input is already committed. Remember it for the webhook's finalizer
            // before a separate conversation timestamp update can fail.
            if($automatic && ctype_digit($inputId) && (int)$inputId>0){
                try {
                    ManagerAutomaticDraftDispatch::rememberInbound($conversationId,(int)$inputId,$savedMs,$routing['status'],
                        $routing['manager_id']===null?null:(int)$routing['manager_id'],!empty($metadata['_ghost_before_handoff'])&&$receivedMs>0);
                    require_once __DIR__.'/ManagerGhostSignal.php';
                    ManagerGhostSignal::notify($conversationId);
                } catch (Throwable $ignored) {
                    self::logFailure('ghost_dispatch',new RuntimeException('automatic_dispatch_unavailable'));
                }
            }
            self::touch($conversationId);
            if ($legacy && $projectKey === 'anytour' && in_array($platform, ['max','telegram'], true)
                && in_array($type, ['message','callback'], true) && $text !== ''
                && ($linked['type'] ?? '') !== 'forward' && ctype_digit($inputId) && (int)$inputId > 0) {
                self::$wizardInput = ['conversation_id'=>$conversationId, 'chat_id'=>$chatId, 'channel'=>$platform,
                    'input_message_id'=>$inputId, 'input_kind'=>$type, 'input_text_sha256'=>hash('sha256',$text)];
                self::$wizardReceiptReason = 'ready';
                // Reuse the server's pre-handoff routing check, never a draft,
                // customer metadata, an attachment preview or a forwarded text.
                if ($type==='message' && $messageId!=='' && !empty($metadata['_ghost_before_handoff'])
                    && trim((string)($incoming['text']??''))!=='' && !str_starts_with(ltrim($text),'/')) {
                    self::$solInput = ['conversation_id'=>$conversationId, 'chat_id'=>$chatId,
                        'input_message_id'=>$inputId, 'channel'=>$platform, 'text'=>trim($text)];
                }
            }
            return true;
        } catch (Throwable $e) {
            self::logFailure('inbound', $e);
            return false;
        }
    }

    /** A native request boundary. Never guess from the mutable latest row. */
    public static function currentInputId(int $conversationId): ?int
    {
        return (self::$wizardInput['conversation_id'] ?? null) === $conversationId
            ? (int)self::$wizardInput['input_message_id'] : null;
    }

    public static function solDuplicate($chatId, string $externalId): bool
    {
        return self::$solDuplicate === [(string)$chatId,trim($externalId)];
    }

    /** Attribution can change after inbound. Freeze the source once before the model call. */
    public static function solInputId($chatId): ?string
    {
        if ((self::$solInput['chat_id'] ?? null) !== (string)$chatId || ProjectConfig::projectId()!=='anytour') return null;
        if (!array_key_exists('snapshot',self::$solInput)) {
            self::$solInput['snapshot'] = null;
            try {
                $q = ConversationDb::connection()->prepare("SELECT c.source_id,
                    COALESCE((SELECT MAX(e.id) FROM conversation_events e WHERE e.conversation_id=c.id),0) AS event_id
                    FROM conversations c WHERE c.id=? AND c.status='ai' AND c.manager_id IS NULL AND c.is_test=0");
                $q->execute([self::$solInput['conversation_id']]);
                self::$solInput['snapshot'] = $q->fetch(PDO::FETCH_ASSOC) ?: null;
            } catch (Throwable $ignored) {}
        }
        // Keep this turn marked even if its owner changed or the snapshot failed.
        // The guard must discard that result instead of sending a legacy reply.
        return self::$solInput['input_message_id'];
    }

    /** A local parser may finish the write before Sol gets the turn.
     * Consume this request's input once, including on timeout. Never re-read
     * the last message (which could already belong to a newer request). */
    public static function takeSolText($chatId, string $inputId): ?string
    {
        if (self::solInputId($chatId) !== $inputId) return null;
        $text = self::$solInput['text'] ?? null;
        unset(self::$solInput['text']);
        return $text;
    }

    /** Bind authorship to the exact rendered text, including technical UI copy. */
    public static function expectSolReply($chatId, string $inputId, string $text, string $kind): void
    {
        if (self::solInputId($chatId) !== $inputId) return;
        self::$solInput['delivery'] = [
            'version'=>1,'kind'=>$kind,'text_sha256'=>hash('sha256',$text),'input'=>$inputId,
            'boundary'=>self::managerOfferBoundary((int)self::$solInput['conversation_id']),
            'source'=>self::$solInput['snapshot']['source_id'] ?? null,
        ];
    }

    /** Outside a post, use only the directly preceding verified exchanges.
     * Stop on a gap, restart, source change, handoff, control or private data. */
    public static function solHistory($chatId, string $inputId): array
    {
        try {
            $boundary = self::solBoundary($chatId,$inputId);
            if (!$boundary) return [];
            $pdo = ConversationDb::connection();
            $q = $pdo->prepare("SELECT m.metadata_json".$boundary[0]);
            $q->execute($boundary[1]);
            $json = $q->fetchColumn();
            $now = ConversationRecordClock::read($json);
            $meta = json_decode((string)$json,true);
            if (!$now || !empty($meta['attachments']) || !empty($meta['linked_message'])) return [];
            $id = (int)self::$solInput['conversation_id'];
            $entry = self::managerOfferBoundary($id);
            if ($entry === null) return [];
            $q = $pdo->prepare('SELECT id,channel,direction,sender_type,text,metadata_json FROM messages
                WHERE conversation_id=? AND id<? ORDER BY id DESC LIMIT 4');
            $q->execute([$id,$inputId]);
            $messages = [];
            $previous = $now;
            $expected = null;
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $at = ConversationRecordClock::read($row['metadata_json']);
                $data = json_decode((string)$row['metadata_json'],true);
                $text = trim((string)$row['text']);
                if (!$at || $at > $previous || $now-$at > 1800 || $row['channel'] !== self::$solInput['channel']
                    || !empty($data['attachments']) || !empty($data['linked_message']) || !empty($data['has_buttons'])
                    || $text === '' || strlen($text)>1200 || preg_match('~^/|@|https?:|www\.|(?:\d\D{0,2}){9}~iu',$text)) break;
                if ($expected === null) {
                    $r = $data['sol_delivery'] ?? null;
                    if ($row['direction'] !== 'outbound' || $row['sender_type'] !== 'ai'
                        || ($r['version'] ?? null) !== 1 || ($r['boundary'] ?? null) !== $entry
                        || ($r['source'] ?? null) !== self::$solInput['snapshot']['source_id']
                        || !is_string($r['input'] ?? null) || ($r['text_sha256'] ?? null) !== hash('sha256',$row['text'])) break;
                    $expected = $r['input'];
                    $assistant = $text;
                } else {
                    if ($row['direction'] !== 'inbound' || $row['sender_type'] !== 'customer'
                        || (string)$row['id'] !== $expected || ($data['type'] ?? '') !== 'message'
                        || empty($data['_ghost_before_handoff'])) break;
                    $messages[] = ['role'=>'assistant','text'=>$assistant];
                    $messages[] = ['role'=>'customer','text'=>$text];
                    $expected = null;
                }
                $previous = $at;
            }
            return $messages && self::solTurnCurrent($chatId,$inputId)
                ? ['messages'=>array_reverse($messages),'complete_history'=>false] : [];
        } catch (Throwable $ignored) {
            return [];
        }
    }

    /** Shared live boundary for both the answer and the conditional shadow INSERT. */
    private static function solBoundary($chatId, string $inputId): ?array
    {
        $input = self::$solInput;
        if (!isset($input['snapshot']) || $input['input_message_id']!==$inputId
            || $input['chat_id']!==(string)$chatId || ProjectConfig::projectId()!=='anytour') return null;
        $snapshot = $input['snapshot'];
        return [" FROM messages m JOIN conversations c ON c.id=m.conversation_id
            WHERE m.id=? AND m.direction='inbound' AND m.sender_type='customer' AND m.channel=c.channel
                AND c.id=? AND c.project_key='anytour' AND c.channel=? AND c.external_chat_id=?
                AND c.status='ai' AND c.manager_id IS NULL AND c.is_test=0
                AND (c.source_id=? OR (c.source_id IS NULL AND ? IS NULL))
                AND NOT EXISTS (SELECT 1 FROM messages n WHERE n.conversation_id=c.id AND n.id>m.id)
                AND NOT EXISTS (SELECT 1 FROM conversation_events e WHERE e.conversation_id=c.id AND e.id>?
                    AND e.event_type IN ('bot_started','channel_post_entry','max2_catalog_entry','waiting_manager'))",
            [$inputId,$input['conversation_id'],$input['channel'],$input['chat_id'],
                $snapshot['source_id'],$snapshot['source_id'],$snapshot['event_id']]];
    }

    /** A silent MAX restart creates an event but no intervening message.
     * Event IDs distinguish two entries recorded in the same second. */
    private static function managerOfferBoundary(int $conversationId): ?int
    {
        try {
            $q = ConversationDb::connection()->prepare("SELECT COALESCE(MAX(id),0) FROM conversation_events
                WHERE conversation_id=? AND event_type IN ('bot_started','channel_post_entry','max2_catalog_entry','waiting_manager')");
            $q->execute([$conversationId]);
            $id = $q->fetchColumn();
            return $id === false ? null : (int)$id;
        } catch (Throwable $ignored) {
            return null;
        }
    }

    /** An elliptical reply can refer only to the immediately preceding native prompt. */
    public static function precedingManagerOffer($chatId, string $inputId, string $externalId): ?array
    {
        return self::precedingNativePrompt($chatId, $inputId, $externalId, 'manager_offer_boundary');
    }

    /** Mark only this turn's question. A failed transport must not create a pending answer. */
    public static function expectDestinationQuestion($chatId, string $inputId, string $question): void
    {
        if (self::solInputId($chatId) !== $inputId) return;
        self::$solInput['destination_question'] = [
            'text'=>$question,
            'boundary'=>self::managerOfferBoundary((int)self::$solInput['conversation_id']),
        ];
    }

    public static function followsDestinationQuestion($chatId, string $inputId, string $externalId, array $questions): bool
    {
        return self::precedingNativePrompt($chatId, $inputId, $externalId, 'destination_list_boundary', $questions) !== null;
    }

    private static function precedingNativePrompt($chatId, string $inputId, string $externalId, string $key, ?array $questions = null): ?array
    {
        try {
            $boundary = self::solBoundary($chatId, $inputId);
            if (!$boundary || $externalId === '') return null;
            // Select the predecessor before checking its author. Never skip over
            // another customer message or a human reply to find an older offer.
            $q = ConversationDb::connection()->prepare("SELECT turn.input_meta, p.conversation_id, p.metadata_json, p.text
                FROM (SELECT m.metadata_json AS input_meta, c.channel, c.id AS conversation_id,
                    (SELECT MAX(prev.id) FROM messages prev WHERE prev.conversation_id=c.id AND prev.id<m.id) AS prior_id"
                    .$boundary[0]." AND m.external_message_id=?) turn
                JOIN messages p ON p.id=turn.prior_id AND p.conversation_id=turn.conversation_id
                WHERE p.direction='outbound' AND p.channel=turn.channel AND p.sender_type='ai'");
            $q->execute([...$boundary[1], $externalId]);
            $row = $q->fetch(PDO::FETCH_ASSOC);
            if (!$row) return null;
            $input = json_decode((string)$row['input_meta'], true);
            if (($input['type'] ?? '') !== 'message' || !empty($input['attachments']) || !empty($input['linked_message'])) return null;
            $at = ConversationRecordClock::read($row['input_meta']);
            $prior = ConversationRecordClock::read($row['metadata_json']);
            if ($at === null || $prior === null || $prior > $at || $at - $prior > 1800) return null;
            $meta = json_decode($row['metadata_json'],true);
            if (($questions !== null && !in_array($row['text'], $questions, true)) || !isset($meta[$key])
                || $meta[$key] !== self::managerOfferBoundary((int)$row['conversation_id'])) return null;
            return ['period_button_hash'=>$meta['period_button_hash'] ?? null];
        } catch (Throwable $ignored) {
            return null;
        }
    }

    /** Only an adjacent prompt → customer answer → current customer supplement. */
    public static function precedingSourceAnswer($chatId, string $inputId, string $question): ?string
    {
        try {
            $boundary = self::solBoundary($chatId, $inputId);
            if (!$boundary || $question === '') return null;
            // Read both predecessors before testing the roles. Never jump over a
            // correction, callback, outbound message or restart to find an answer.
            $q = ConversationDb::connection()->prepare("SELECT p.text,p.direction,p.sender_type,p.sender_id,p.channel,
                    p.conversation_id,p.external_message_id,p.metadata_json,t.sender_id AS customer,t.channel AS platform,
                    t.input_meta
                FROM (SELECT m.id,m.conversation_id,m.channel,m.sender_id,m.metadata_json AS input_meta"
                    .$boundary[0].") t
                JOIN messages p ON p.conversation_id=t.conversation_id AND p.id<t.id
                ORDER BY p.id DESC LIMIT 2");
            $q->execute($boundary[1]);
            $rows = $q->fetchAll(PDO::FETCH_ASSOC);
            if (count($rows) !== 2) return null;
            [$answer, $prompt] = $rows;
            if ($answer['direction'] !== 'inbound' || $answer['sender_type'] !== 'customer'
                || $answer['channel'] !== $answer['platform'] || $prompt['channel'] !== $answer['platform']
                || !$answer['customer'] || $answer['sender_id'] !== $answer['customer'] || !$answer['external_message_id']
                || $prompt['direction'] !== 'outbound' || $prompt['sender_type'] !== 'ai'
                || !str_ends_with((string)$prompt['text'], $question)) return null;
            foreach ([$answer['input_meta'], $answer['metadata_json']] as $raw) {
                $meta = json_decode($raw, true);
                if (($meta['type'] ?? '') !== 'message' || !empty($meta['is_bot'])
                    || !empty($meta['attachments']) || !empty($meta['linked_message'])) return null;
            }
            $start = ConversationRecordClock::read($prompt['metadata_json']);
            $prior = ConversationRecordClock::read($answer['metadata_json']);
            $at = ConversationRecordClock::read($answer['input_meta']);
            if ($start === null || $prior === null || $at === null || $start > $prior
                || $prior > $at || $at - $start > 1800) return null;
            $offer = json_decode($prompt['metadata_json'], true);
            if (!is_int($offer['manager_offer_boundary'] ?? null)
                || !self::sourcePromptCurrent((int)$answer['conversation_id'], $offer['manager_offer_boundary'])) return null;
            return (string)$answer['text'];
        } catch (Throwable $ignored) {
            return null;
        }
    }

    /** Both native adapters commit a post entry just after its greeting. Only
     * that one matching publication is allowed between the prompt and reply. */
    private static function sourcePromptCurrent(int $conversationId, int $after): bool
    {
        $q = ConversationDb::connection()->prepare("SELECT e.event_type,e.payload_json,
                (SELECT s.payload_json FROM conversation_events s WHERE s.conversation_id=e.conversation_id
                  AND s.event_type='source_handling_choice' AND s.id>? AND s.id<e.id ORDER BY s.id DESC LIMIT 1) AS choice_json
            FROM conversation_events e WHERE e.conversation_id=? AND e.id>?
                AND e.event_type IN ('bot_started','channel_post_entry','max2_catalog_entry','waiting_manager')
            ORDER BY e.id LIMIT 2");
        $q->execute([$after,$conversationId,$after]);
        $events = $q->fetchAll(PDO::FETCH_ASSOC);
        if (!$events) return true;
        if (count($events) !== 1 || $events[0]['event_type'] !== 'channel_post_entry') return false;
        $entry = json_decode($events[0]['payload_json'], true);
        $choice = json_decode((string)$events[0]['choice_json'], true);
        return ($choice['prompted'] ?? null) === true && !empty($entry['publication_id'])
            && ($choice['publication_id'] ?? null) === $entry['publication_id'];
    }

    public static function solTurnCurrent($chatId, string $inputId): bool
    {
        try {
            $boundary = self::solBoundary($chatId,$inputId);
            if (!$boundary) return false;
            $q = ConversationDb::connection()->prepare('SELECT 1'.$boundary[0]);
            $q->execute($boundary[1]);
            return (bool)$q->fetchColumn();
        } catch (Throwable $ignored) {
            return false;
        }
    }

    /** One immutable result per input. The private shadow never emits conversation events. */
    public static function solPrediction($chatId, array $assessment, string $inputId): bool
    {
        try {
            require_once __DIR__.'/SolAssessment.php';
            $boundary = self::solBoundary($chatId,$inputId);
            if (!$boundary || !SolAssessment::valid($assessment)) return false;
            $pdo = ConversationDb::connection();
            if ($pdo->inTransaction()) return false;
            $q = $pdo->prepare("INSERT INTO sol_dialogue_assessments
                (input_message_id,conversation_id,recorded_at_unix,version,purchase_30d_pct,priority,reason_code)
                SELECT m.id,c.id,?,?,?,?,?".$boundary[0]);
            $q->execute([time(),SolAssessment::VERSION,$assessment['purchase_30d_pct'],
                $assessment['priority'],$assessment['reason_code'],...$boundary[1]]);
            return $q->rowCount()===1;
        } catch (Throwable $ignored) {
            // Missing migration, duplicate or storage failure must never block a response.
            return false;
        }
    }

    /** Observe only a successful deterministic application of this request's input. */
    public static function wizardValueApplied($chatId, string $field, string $value): bool
    {
        try {
            $input = self::$wizardInput;
            if (!$input) return false;
            if (ProjectConfig::projectId() !== 'anytour') {
                self::$wizardReceiptReason = 'project_mismatch';
                return false;
            }
            if ($input['chat_id'] !== (string)$chatId) {
                self::$wizardReceiptReason = 'chat_mismatch';
                return false;
            }
            if (!in_array($field, ['city','country','adults','children','child_ages','stars','meal','nights','date'], true)) {
                self::$wizardReceiptReason = 'unsupported_field';
                return false;
            }
            if ($value === '' || strlen($value) > 160) {
                self::$wizardReceiptReason = 'invalid_value';
                return false;
            }
            $key = $field . ':' . $value;
            if (isset(self::$wizardReceipts[$key])) {
                self::$wizardReceiptReason = 'already_recorded';
                return true;
            }
            $payload = ['version'=>1, 'origin'=>'existing_wizard_step_application',
                'input_message_id'=>$input['input_message_id'], 'input_kind'=>$input['input_kind'],
                'input_text_sha256'=>$input['input_text_sha256'], 'field'=>$field, 'storage_value'=>$value];
            $stmt = ConversationDb::connection()->prepare('INSERT INTO conversation_events (conversation_id,event_type,actor_type,payload_json) VALUES (?,?,?,?)');
            $stmt->execute([$input['conversation_id'],'wizard_value_applied','system',self::json(ConversationRecordClock::stamp($payload))]);
            self::$wizardReceipts[$key] = true;
            if ($field==='country') {
                self::$wizardInput['country'] = [$value,$input['input_kind']==='callback'?'wizard_button':'wizard_text'];
            }
            self::$wizardReceiptReason = 'recorded';
            return true;
        } catch (Throwable $ignored) {
            // Provenance failure must not change the applied value or leak its content.
            self::$wizardReceiptReason = 'write_failed';
            return false;
        }
    }

    /** Fixed non-sensitive reason for the last request-local receipt decision. */
    public static function wizardReceiptReason(): string
    {
        return self::$wizardReceiptReason;
    }

    /** Request-local only. Resolution can be local or model-assisted. */
    public static function observeCountryParameter($chatId, int $country): void
    {
        if ((self::$wizardInput['input_kind']??null)==='message' && self::$wizardInput['chat_id']===(string)$chatId && $country>0) {
            self::$wizardInput['country'] = [(string)$country,'parsed_parameter'];
        }
    }

    public static function outbound(string $platform, $chatId, string $text, string $senderType = 'ai', array $metadata = []): bool
    {
        try {
            if (!ConversationDb::isConfigured()) return false;
            $platform = strtolower(trim($platform));
            $chatId = trim((string)$chatId);
            if ($platform === '' || $chatId === '') return false;
            $conversationId = self::findConversationByChat($platform, $chatId);
            if (!$conversationId) return false;
            // Mirror only offers actually sent by the native bot. A subsequent
            // restart or handoff invalidates them even without a new message.
            $button = ($metadata['manager_offer_button'] ?? false) === true;
            unset($metadata['manager_offer_button'], $metadata['manager_offer_boundary'], $metadata['destination_list_boundary']);
            unset($metadata['sol_delivery']);
            if ($senderType === 'ai' && isset(self::$solInput['delivery'])
                && self::$solInput['conversation_id'] === $conversationId && self::$solInput['channel'] === $platform) {
                $delivery = self::$solInput['delivery'];
                unset(self::$solInput['delivery']);
                if ($delivery['text_sha256'] === hash('sha256',$text)) $metadata['sol_delivery'] = $delivery;
            }
            $expected = self::$solInput['destination_question'] ?? null;
            if (isset($expected['boundary']) && $senderType === 'ai' && $expected['text'] === $text
                && self::$solInput['conversation_id'] === $conversationId && self::$solInput['channel'] === $platform) {
                $metadata['destination_list_boundary'] = $expected['boundary'];
                unset(self::$solInput['destination_question']);
            }
            if ($senderType === 'ai' && ProjectConfig::projectId() === 'anytour'
                && in_array($platform, ['max','telegram'], true)
                && (str_contains($text, '«Позвать менеджера»')
                    || (!empty($metadata['has_buttons']) && ($button || isset($metadata['period_button_hash']))))) {
                $metadata['manager_offer_boundary'] = self::managerOfferBoundary($conversationId);
            }
            $country = $metadata['_review_summary_country']??null;
            unset($metadata['_review_summary_country']);
            $input = self::$wizardInput;
            if ($senderType!=='ai' || ProjectConfig::projectId()!=='anytour' || !in_array($platform,['max','telegram'],true)) {
                unset($metadata['quality_reply']);
            } elseif (isset($metadata['trip_summary'],$input['country'])
                && $input['conversation_id']===$conversationId && $input['chat_id']===$chatId && $input['channel']===$platform
                && (is_int($country)||is_string($country)) && (string)$country===$input['country'][0]) {
                require_once __DIR__.'/NativeReviewEvidence.php';
                $metadata+=NativeReviewEvidence::tripSummary($text,$input['country'][1]);
            }
            return self::outboundForConversation($conversationId,$platform,$text,$senderType,null,$metadata);
        } catch (Throwable $e) {
            self::logFailure('outbound', $e);
            return false;
        }
    }

    /** Mirror an outbound message when the owning conversation is already known. */
    public static function outboundForConversation(int $conversationId, string $platform, string $text, string $senderType = 'ai', $senderId = null, array $metadata = [], string $externalMessageId = '', ?string $initialAiText = null, ?int &$insertedMessageId = null): bool
    {
        $insertedMessageId = null;
        try {
            if (!ConversationDb::isConfigured() || $conversationId <= 0) return false;
            $platform = strtolower(trim($platform));
            if ($platform === '') return false;
            // A newly mirrored manager send without its pre-transport snapshot
            // must not masquerade as a historical reply covering every lower ID.
            // Never capture here: a new inbound may already have arrived.
            if($senderType==='manager'&&!array_key_exists('_manager_reply_boundary',$metadata))$metadata['_manager_reply_boundary']=['version'=>0,'customer_message_id'=>0,'request_event_id'=>0];
            $ghostFence=$metadata['_manager_ghost_send_fence']??null;
            $ack=$metadata['_ghost_handoff_token']??null;
            unset($metadata['_manager_ghost_send_fence'],$metadata['_ghost_handoff_token'],$metadata['ghost_handoff_ack_for'],$metadata['ghost_bot_reply_for']);
            if($senderType==='ai' && $senderId===null && $ack===null && class_exists(ManagerAutomaticDraftDispatch::class,false)){
                $input=ManagerAutomaticDraftDispatch::botInput($conversationId);
                if($input!==null)$metadata['ghost_bot_reply_for']=$input;
            }
            if ($senderType==='ai' && $senderId===null && ($metadata['has_buttons']??false)===true
                && is_object($ack) && class_exists(ManagerAutomaticDraftDispatch::class,false)) {
                $input=ManagerAutomaticDraftDispatch::consumeHandoff($conversationId,$platform,$ack);
                if ($input!==null) $metadata['ghost_handoff_ack_for']=$input;
            }
            $pdo = ConversationDb::connection();
            $stmt = $pdo->prepare('INSERT INTO messages (conversation_id,direction,sender_type,sender_id,channel,external_message_id,text,metadata_json) VALUES (?,?,?,?,?,?,?,?)');
            $storedMetadata = self::json(ConversationRecordClock::stamp($metadata));
            $stmt->execute([$conversationId,'outbound',$senderType,$senderId,$platform,$externalMessageId !== '' ? $externalMessageId : null,$text,$storedMetadata]);
            // Capture this exact INSERT before optional owners can change lastInsertId.
            $insertedMessageId = (int)$pdo->lastInsertId();
            if ($senderType==='manager' && ($metadata['project_key']??null)==='anytour'
                && in_array($platform,['max','telegram'],true) && stripos($text,'qui-quo.ru')!==false && $storedMetadata!==null) {
                try {
                    require_once __DIR__.'/ManagerSentSelectionDispatch.php';
                    ManagerSentSelectionDispatch::defer($pdo,$insertedMessageId,$conversationId,$platform,(string)$senderId,$externalMessageId,$text,$storedMetadata);
                } catch (Throwable $ignored) { /* Observations cannot block or repeat delivery. */ }
            }
            if ($senderType==='manager' && ($metadata['project_key']??null)==='anytour'
                && in_array($platform,['max','telegram'],true) && $storedMetadata!==null) {
                $inDelivery=$pdo->inTransaction();
                try {
                    require_once __DIR__.'/Manager3SentRequest.php';
                    Manager3SentRequest::record($pdo,$insertedMessageId,$conversationId,$text,$storedMetadata);
                } catch (Throwable $ignored) {
                    self::logFailure('sent_request',new RuntimeException('sent_request_unavailable'));
                    if ($inDelivery) {
                        $mirror=$pdo->prepare('SELECT 1 FROM messages WHERE id=? AND conversation_id=?');
                        $mirror->execute([$insertedMessageId,$conversationId]);
                        if (!$mirror->fetchColumn()) return false;
                    }
                }
                // A database rollback of the caller's entire transaction must
                // never let its remaining receipt updates run in autocommit.
                if ($inDelivery && !$pdo->inTransaction()) return false;
            }
            if($initialAiText!==null){
                // Capture this INSERT's ID before optional storage or touch can
                // change lastInsertId or fail. Never retry successful transport.
                $messageId=$insertedMessageId;
                try{
                    require_once __DIR__.'/ManagerAiSentTextService.php';
                    ManagerAiSentTextService::record($pdo,$messageId,$conversationId,$senderType,$senderId,$text,$metadata,$initialAiText);
                }catch(Throwable $ignored){/* Optional provenance only. */}
            }
            $tourist=$metadata['_manager_reply_boundary']['customer_message_id']??null;
            if($senderType==='manager'&&($metadata['project_key']??null)==='anytour'&&is_int($ghostFence)&&$ghostFence>0&&is_int($tourist)){
                try{
                    require_once __DIR__.'/ManagerGhostAuditService.php';
                    ManagerGhostAuditService::record($pdo,$insertedMessageId,$conversationId,(int)$senderId,$tourist,
                        $ghostFence,html_entity_decode($text,ENT_QUOTES|ENT_HTML5,'UTF-8'));
                }catch(Throwable $ignored){/* Optional redacted audit cannot fail a delivered reply. */}
            }
            self::touch($conversationId);
            if(PHP_SAPI!=='cli'&&in_array($senderType,['manager','ai'],true)&&in_array($platform,['max','telegram'],true)
                &&($metadata['project_key']??'anytour')==='anytour'){
                try {
                    require_once __DIR__.'/ManagerGhostWarmup.php';
                    ManagerGhostWarmup::afterResponse($conversationId);
                }catch(Throwable $ignored){/* Optional warmup cannot fail a delivered reply. */}
            }
            return true;
        } catch (Throwable $e) {
            self::logFailure('outbound_for_conversation', $e);
            return false;
        }
    }

    public static function eventByChat(string $platform, $chatId, string $eventType, array $payload = [], string $actorType = 'system'): bool
    {
        try {
            if (!ConversationDb::isConfigured()) return false;
            $conversationId = self::findConversationByChat(strtolower(trim($platform)), trim((string)$chatId));
            if (!$conversationId) return false;
            return self::eventForConversation($conversationId, $eventType, $payload, $actorType);
        } catch (Throwable $e) {
            self::logFailure('event', $e);
            return false;
        }
    }

    /** The caller has already resolved and authorized the exact conversation. */
    public static function eventForConversation(int $conversationId, string $eventType, array $payload = [], string $actorType = 'system'): bool
    {
        try {
            if (!ConversationDb::isConfigured() || $conversationId <= 0) return false;
            $pdo = ConversationDb::connection();
            $stmt = $pdo->prepare('INSERT INTO conversation_events (conversation_id,event_type,actor_type,payload_json) VALUES (?,?,?,?)');
            $stmt->execute([$conversationId,$eventType,$actorType,self::json(ConversationRecordClock::stamp($payload))]);
            return true;
        } catch (Throwable $e) {
            self::logFailure('event', $e);
            return false;
        }
    }

    public static function attachmentPreview(array $attachments): string
    {
        $labels = ['image'=>'Фото','video'=>'Видео','audio'=>'Аудио','file'=>'Файл'];
        $names = [];
        foreach ($attachments as $attachment) {
            if (!is_array($attachment)) continue;
            $type = strtolower((string)($attachment['type'] ?? 'file'));
            $names[] = $labels[$type] ?? 'Вложение';
        }
        $names = array_values(array_unique($names));
        return $names ? '📎 ' . implode(', ', $names) : '📎 Вложение';
    }

    private static function ensureConversation(string $platform, string $externalUserId, string $chatId, array $user, string $sourceKey, string $project, bool $legacy, bool $preserveSource = false): int
    {
        $pdo = ConversationDb::connection();
        if ($legacy) {
            $sourceId=$preserveSource ? 0 : RoutingAccessService::sourceId($project,$sourceKey,$platform);
        } else {
            // Registered connections may only use an existing active source.
            // No global-project bootstrap or implicit source creation here.
            $source = $pdo->prepare('SELECT s.id FROM conversation_sources s JOIN projects p ON p.id=s.project_id WHERE p.project_key=? AND p.is_active=1 AND s.source_key=? AND s.channel=? AND s.is_active=1');
            $source->execute([$project,$sourceKey,$platform]);
            $sourceId = (int)$source->fetchColumn();
            if ($sourceId <= 0) return 0;
        }

        $stmt = $pdo->prepare('SELECT cc.id AS channel_id, cc.customer_id FROM customer_channels cc WHERE cc.project_key=? AND cc.channel=? AND cc.external_user_id=? LIMIT 1');
        $stmt->execute([$project,$platform,$externalUserId]);
        $row = $stmt->fetch();

        $displayName = trim((string)($user['first_name'] ?? '') . ' ' . (string)($user['last_name'] ?? ''));
        if (!$row) {
            $ownTransaction = !$pdo->inTransaction();
            if ($ownTransaction) $pdo->beginTransaction();
            try {
                $q = $pdo->prepare('INSERT INTO customers (display_name) VALUES (?)');
                $q->execute([$displayName !== '' ? $displayName : null]);
                $customerId = (int)$pdo->lastInsertId();
                $q = $pdo->prepare('INSERT INTO customer_channels (customer_id,project_key,channel,external_user_id,external_chat_id,username,metadata_json) VALUES (?,?,?,?,?,?,?)');
                $q->execute([$customerId,$project,$platform,$externalUserId,$chatId,(string)($user['username'] ?? ''),self::json(['first_name'=>$user['first_name'] ?? '', 'last_name'=>$user['last_name'] ?? ''])]);
                $channelId = (int)$pdo->lastInsertId();
                if ($ownTransaction) $pdo->commit();
            } catch (Throwable $e) {
                if ($ownTransaction && $pdo->inTransaction()) $pdo->rollBack();
                throw $e;
            }
        } else {
            $channelId = (int)$row['channel_id'];
            $customerId = (int)$row['customer_id'];
            $q = $pdo->prepare('UPDATE customer_channels SET external_chat_id=?, username=? WHERE id=?');
            $q->execute([$chatId,(string)($user['username'] ?? ''),$channelId]);
            if ($displayName !== '') {
                $q = $pdo->prepare('UPDATE customers SET display_name=? WHERE id=? AND (display_name IS NULL OR display_name="")');
                $q->execute([$displayName,$customerId]);
            }
        }

        $q = $pdo->prepare('SELECT id,source_id FROM conversations WHERE customer_channel_id=? AND status<>? ORDER BY id DESC LIMIT 1');
        $q->execute([$channelId,'closed']);
        $existing=$q->fetch();
        if ($existing) {
            $id=(int)$existing['id'];
            if(!$preserveSource&&empty($existing['source_id'])&&$sourceId>0)$pdo->prepare('UPDATE conversations SET source_id=? WHERE id=?')->execute([$sourceId,$id]);
            return $id;
        }

        $q = $pdo->prepare('INSERT INTO conversations (customer_id,customer_channel_id,project_key,source_id,channel,external_chat_id,status,last_message_at,metadata_json) VALUES (?,?,?,?,?,?,?,NOW(),?)');
        $q->execute([$customerId,$channelId,$project,$sourceId>0?$sourceId:null,$platform,$chatId,'ai',self::json(ConversationRecordClock::stamp([]))]);
        return (int)$pdo->lastInsertId();
    }

    private static function findConversationByChat(string $platform, string $chatId): int
    {
        if ($platform === '' || $chatId === '') return 0;
        $pdo = ConversationDb::connection();
        $q = $pdo->prepare('SELECT id FROM conversations WHERE project_key=? AND channel=? AND external_chat_id=? AND status<>? ORDER BY id DESC LIMIT 1');
        $q->execute([ProjectConfig::projectId(),$platform,$chatId,'closed']);
        return (int)$q->fetchColumn();
    }

    private static function recordEntryRegion(int $conversationId, string $projectKey, array $incoming): void
    {
        require_once __DIR__ . '/ConversationEntryRegionService.php';
        if (!ConversationEntryRegionService::record($conversationId,$projectKey,$incoming,ConversationDb::connection())) {
            self::logFailure('entry_region',new RuntimeException('entry_region_not_recorded'));
        }
    }

    private static function touch(int $conversationId): void
    {
        $q = ConversationDb::connection()->prepare('UPDATE conversations SET last_message_at=NOW() WHERE id=?');
        $q->execute([$conversationId]);
    }

    private static function json(array $value): ?string
    {
        if (!$value) return null;
        $json = json_encode($value, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        return $json === false ? null : $json;
    }

    private static function logFailure(string $stage, Throwable $e): void
    {
        if (class_exists('DiagnosticLogger')) {
            try { DiagnosticLogger::log('conversation_mirror','failure',['stage'=>$stage,'error'=>$e->getMessage()],null,'error'); } catch (Throwable $ignored) {}
        }
    }
}
