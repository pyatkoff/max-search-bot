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

    public static function inbound(array $incoming): bool
    {
        $conversationId = null;
        $duplicate = null;
        return self::recordInbound($incoming, ProjectConfig::projectId(), true, $conversationId, $duplicate);
    }

    /** Explicit server-owned scope; callers must check persistence before acknowledging. */
    public static function inboundForProject(string $projectKey, array $incoming, ?int &$conversationId = null, ?bool &$duplicate = null): bool
    {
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
            self::touch($conversationId);
            if ($legacy && $projectKey === 'anytour' && in_array($platform, ['max','telegram'], true)
                && in_array($type, ['message','callback'], true) && $text !== ''
                && ($linked['type'] ?? '') !== 'forward' && ctype_digit($inputId) && (int)$inputId > 0) {
                self::$wizardInput = ['conversation_id'=>$conversationId, 'chat_id'=>$chatId,
                    'input_message_id'=>$inputId, 'input_kind'=>$type, 'input_text_sha256'=>hash('sha256',$text)];
                self::$wizardReceiptReason = 'ready';
            }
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

    public static function outbound(string $platform, $chatId, string $text, string $senderType = 'ai', array $metadata = []): bool
    {
        try {
            if (!ConversationDb::isConfigured()) return false;
            $platform = strtolower(trim($platform));
            $chatId = trim((string)$chatId);
            if ($platform === '' || $chatId === '') return false;
            $conversationId = self::findConversationByChat($platform, $chatId);
            if (!$conversationId) return false;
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
            $stmt->execute([$conversationId,'outbound',$senderType,$senderId,$platform,$externalMessageId !== '' ? $externalMessageId : null,$text,self::json(ConversationRecordClock::stamp($metadata))]);
            // Capture this exact INSERT before optional owners can change lastInsertId.
            $insertedMessageId = (int)$pdo->lastInsertId();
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
                self::warmAfterSend($conversationId);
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

    private static function warmAfterSend(int $conversationId): void
    {
        static $scheduled=[];
        if(isset($scheduled[$conversationId]))return;
        $scheduled[$conversationId]=true;
        register_shutdown_function(static function()use($conversationId):void{
            try {
                if(ProjectConfig::projectId()!=='anytour')return;
                require_once __DIR__.'/ManagerGhostWarmup.php';
                ManagerGhostWarmup::refresh(ConversationDb::connection(),$conversationId);
            } catch(Throwable $ignored){/* The tick catches up after the send transaction. */}
        });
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
