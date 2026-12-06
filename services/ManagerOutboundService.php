<?php
require_once __DIR__ . '/ManagerConversationService.php';
require_once __DIR__ . '/ManagerPushService.php';
require_once __DIR__ . '/ManagerSendGuardService.php';
require_once __DIR__ . '/AppleService39ReplyFence.php';
require_once __DIR__ . '/ManagerDeliveryStateService.php';
require_once __DIR__ . '/ConversationDb.php';
require_once __DIR__ . '/ConversationRecorder.php';
require_once __DIR__ . '/MetrikaConversionGoalService.php';
require_once __DIR__ . '/ProjectMaxMessengerFactory.php';
require_once __DIR__ . '/ManagerReplyQueueService.php';
require_once __DIR__ . '/ProjectTelegramMessengerFactory.php';
require_once __DIR__ . '/../integrations/WebsiteMessengerAdapter.php';

class ManagerOutboundService
{
    private static $lastFailure = null;

    public static function lastFailure(): ?array
    {
        return is_array(self::$lastFailure) ? self::$lastFailure : null;
    }

    public static function attachmentTypeForMime(string $mime): string
    {
        $mime=strtolower(trim($mime));
        if(strpos($mime,'image/')===0)return'image';
        if(strpos($mime,'video/')===0)return'video';
        if(strpos($mime,'audio/')===0)return'audio';
        return'file';
    }

    public static function sendAttempt(int $conversationId,int $managerId,string $operationId,string $text,?string $aiDraftId=null,?array $calculation=null): array
    {
        require_once __DIR__ . '/ManagerSendAttemptService.php';
        $result=ManagerSendAttemptService::execute($managerId,$conversationId,$operationId,$text,$aiDraftId,static function(string $expectedContext,?callable $accepted=null,?array $calculationIdentity=null) use($conversationId,$managerId,$text,$aiDraftId): array {
            $ok=self::send($conversationId,$managerId,$text,$aiDraftId,$expectedContext,$accepted,$calculationIdentity);
            return ['ok'=>$ok,'failure'=>self::lastFailure()];
        },$calculation);
        if(isset($result['failure']))$result['failure']['notice']=self::failureNotice($result['failure']);
        return $result;
    }

    public static function send(int $conversationId, int $managerId, string $text, ?string $aiDraftId = null, ?string $attemptContext = null, ?callable $accepted = null, ?array $calculationIdentity = null): bool
    {
        self::$lastFailure = null;
        $text = trim($text); if ($text === '') return false;
        $c = ManagerConversationService::visibleConversation($conversationId,$managerId);
        if (!$c || (string)$c['status'] !== 'manager' || (int)$c['manager_id'] !== $managerId) {
            if($attemptContext!==null)self::$lastFailure=['category'=>'attempt_context_changed'];
            return false;
        }
        $chatId = $c['external_chat_id']; $channel = strtolower((string)$c['channel']);
        $projectKey = (string)$c['project_key'];

        if ($channel === 'max' && $attemptContext === null) {
            $suspended=self::unresolvedSuspendedFailure($conversationId,(string)$c['project_key']);
            if ($suspended) { self::$lastFailure=$suspended; return false; }
        }

        $repairPdo=AppleService39ReplyFence::applies($c)?ConversationDb::connection():null;
        if($repairPdo!==null&&!AppleService39ReplyFence::acquire($repairPdo,$conversationId))return self::repairGuardUnavailable();
        $locked=false;
        try {
            $locked=ManagerSendGuardService::acquire($conversationId,$managerId);
            if($repairPdo!==null){
                $fresh=ManagerConversationService::visibleConversation($conversationId,$managerId);
                if(!$fresh||!AppleService39ReplyFence::applies($fresh)||$fresh['status']!=='manager'
                    ||(int)$fresh['manager_id']!==$managerId||$fresh['channel']!==$c['channel']
                    ||(string)$fresh['external_chat_id']!==(string)$chatId)return self::repairGuardUnavailable();
                $c=$fresh;
            }
            if($attemptContext!==null){
                // The reservation is durable and any advisory-lock wait is over.
                // Bind the actual row used by the adapter, not another pre-read.
                $c=ManagerConversationService::visibleConversation($conversationId,$managerId);
                if(!$c||!ManagerSendAttemptService::dispatchAllowed($c,$managerId,$attemptContext)){
                    self::$lastFailure=['category'=>'attempt_context_changed'];return false;
                }
                $chatId=$c['external_chat_id'];$channel=strtolower((string)$c['channel']);$projectKey=(string)$c['project_key'];
                if($channel==='max'){$suspended=self::unresolvedSuspendedFailure($conversationId,$projectKey);if($suspended){self::$lastFailure=$suspended;return false;}}
            }
            if($locked && ManagerSendGuardService::isImmediateDuplicate($conversationId,$text)){
                ConversationControlService::event($conversationId,'manager_message_suppressed_duplicate','manager',$managerId,['channel'=>$channel,'project_key'=>(string)$c['project_key']]);
                return true;
            }

            if ($channel === 'max') $adapter = ProjectMaxMessengerFactory::forConversation($c,'manager');
            elseif ($channel === 'telegram') $adapter = ProjectTelegramMessengerFactory::forConversation($c,'manager');
            elseif ($channel === 'website') $adapter = new WebsiteMessengerAdapter('manager', false);
            else return false;
            if (!$adapter) return self::connectionNotConfigured($channel,$projectKey);

            if($accepted!==null&&!self::calculationDispatchIdentity($c,$calculationIdentity))return false;
            $replyBoundary=ManagerReplyQueueService::captureSendBoundary($conversationId);
            $storedText = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            if(AppleService39ReplyFence::applies($c)
                &&($repairPdo===null||!AppleService39ReplyFence::markManagerDispatch($repairPdo,$conversationId,$managerId,'text')))
                return self::repairGuardUnavailable();
            $ok = $adapter->send($chatId, $storedText);
            if ($ok) {
                $metadata=['project_key'=>$projectKey,ManagerReplyQueueService::SEND_BOUNDARY=>$replyBoundary];
                if ($aiDraftId !== null) {
                    require_once __DIR__ . '/ManagerAiDraftFeedbackService.php';
                    $feedback=ManagerAiDraftFeedbackService::forMessage($conversationId,$managerId,$projectKey,$aiDraftId,$text);
                    if ($feedback !== null) $metadata['ai_draft']=$feedback;
                }
                // Provenance is atomic with the canonical message INSERT.
                // Suppressed duplicates and failed deliveries never reach it.
                $nativeId=in_array($channel,['max','telegram'],true)?$adapter->lastExternalMessageId():'';
                if($accepted!==null&&$nativeId!==''){
                    try{$accepted(['channel'=>$channel,'native_mid'=>$nativeId,'identity'=>$calculationIdentity,
                        'text'=>$storedText,'metadata'=>$metadata,'initial_ai_text'=>isset($metadata['ai_draft'])?$text:null]);}
                    finally{
                        // The ordinary actual-send side effect is independent
                        // of local completion storage and never runs in recovery.
                        if($projectKey===ProjectConfig::projectId())MetrikaConversionGoalService::managerReply($conversationId);
                    }
                    return true;
                }else{
                    ConversationRecorder::outboundForConversation($conversationId,$channel,$storedText,'manager',(string)$managerId,$metadata,$nativeId,isset($metadata['ai_draft'])?$text:null);
                    ConversationControlService::event($conversationId,'manager_message','manager',$managerId,['channel'=>$channel,'project_key'=>(string)$c['project_key']]);
                }
                if ($projectKey === ProjectConfig::projectId()) MetrikaConversionGoalService::managerReply($conversationId);
                return true;
            }
            return self::recordFailure($conversationId,$managerId,$channel,(string)$c['project_key'],[],$adapter);
        } finally {
            if($locked) ManagerSendGuardService::release($conversationId,$managerId);
            if($repairPdo!==null)AppleService39ReplyFence::release($repairPdo,$conversationId);
        }
    }

    public static function sendMediaAttempt(int $conversationId,int $managerId,string $operationId,string $filePath,string $fileName,string $mimeType,string $caption='',?array $calculation=null): array
    {
        require_once __DIR__.'/ManagerSendAttemptService.php';
        require_once __DIR__.'/ManagerMediaCache.php';
        $fileName=preg_replace('/[\x00-\x1F\x7F]+/u','',trim(basename($fileName)))?:'attachment';
        if(is_file($filePath)&&class_exists('finfo')){$detected=(new finfo(FILEINFO_MIME_TYPE))->file($filePath);if(is_string($detected)&&$detected!=='')$mimeType=$detected;}
        $result=ManagerSendAttemptService::executeMedia($managerId,$conversationId,$operationId,$filePath,$fileName,$mimeType,$caption,static function(string $expectedContext,?callable $accepted=null,?array $calculationIdentity=null) use($conversationId,$managerId,$filePath,$fileName,$mimeType,$caption): array {
            $preview=ManagerMediaCache::store($conversationId,$managerId,$filePath,$fileName,$mimeType);
            $ok=self::sendMedia($conversationId,$managerId,$filePath,$fileName,$mimeType,$caption,(string)($preview['url']??''),$expectedContext,$accepted,$calculationIdentity);
            $failure=self::lastFailure();
            if(!$ok&&is_array($preview)&&ManagerSendAttemptService::isDefiniteMediaFailure($failure))ManagerMediaCache::remove((string)$preview['id']);
            return ['ok'=>$ok,'failure'=>$failure];
        },$calculation);
        if(isset($result['failure']))$result['error_message']=self::failureNotice($result['failure']);
        return $result;
    }

    public static function sendMedia(int $conversationId,int $managerId,string $filePath,string $fileName,string $mimeType,string $caption='',string $previewUrl='',?string $attemptContext=null,?callable $accepted=null,?array $calculationIdentity=null): bool
    {
        self::$lastFailure=null;
        if(!is_file($filePath))return self::mediaNotDispatched('file_unavailable');
        $c=ManagerConversationService::visibleConversation($conversationId,$managerId);if(!$c)return self::mediaNotDispatched('context_changed');
        if((string)$c['status']!=='manager'||(int)$c['manager_id']!==$managerId)return self::mediaNotDispatched('context_changed');
        if($attemptContext!==null&&!ManagerSendAttemptService::dispatchAllowed($c,$managerId,$attemptContext,'media'))return self::mediaNotDispatched('context_changed');
        $channel=strtolower((string)$c['channel']);
        $projectKey=(string)$c['project_key'];
        if($channel!=='max'&&$channel!=='telegram'){
            self::$lastFailure=['category'=>'unsupported','http_code'=>0,'message'=>'Медиа для этого канала пока не поддерживается','channel'=>$channel,'project_key'=>(string)$c['project_key']];
            return false;
        }
        $repairPdo=AppleService39ReplyFence::applies($c)?ConversationDb::connection():null;
        if($repairPdo!==null&&!AppleService39ReplyFence::acquire($repairPdo,$conversationId))return self::repairGuardUnavailable();
        try {
        if($repairPdo!==null){
            $fresh=ManagerConversationService::visibleConversation($conversationId,$managerId);
            if(!$fresh||!AppleService39ReplyFence::applies($fresh)||$fresh['status']!=='manager'
                ||(int)$fresh['manager_id']!==$managerId||$fresh['channel']!==$c['channel']
                ||(string)$fresh['external_chat_id']!==(string)$c['external_chat_id']
                ||($attemptContext!==null&&!ManagerSendAttemptService::dispatchAllowed($fresh,$managerId,$attemptContext,'media')))
                return self::repairGuardUnavailable();
            $c=$fresh;
        }
        if($channel==='max'){
            $suspended=self::unresolvedSuspendedFailure($conversationId,(string)$c['project_key']);
            if($suspended){self::$lastFailure=$suspended;return false;}
        }
        $type=self::attachmentTypeForMime($mimeType);
        $adapter=$channel==='max'?ProjectMaxMessengerFactory::forConversation($c,'manager'):ProjectTelegramMessengerFactory::forConversation($c,'manager');
        if(!$adapter)return self::connectionNotConfigured($channel,$projectKey);
        if($accepted!==null&&!self::calculationDispatchIdentity($c,$calculationIdentity))return false;
        $safeCaption=trim($caption)!==''?htmlspecialchars(trim($caption),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'):'';
        $replyBoundary=ManagerReplyQueueService::captureSendBoundary($conversationId);
        if(AppleService39ReplyFence::applies($c)
            &&($repairPdo===null||!AppleService39ReplyFence::markManagerDispatch($repairPdo,$conversationId,$managerId,'media')))
            return self::repairGuardUnavailable();
        $ok=$adapter->sendMedia($c['external_chat_id'],$type,$filePath,$fileName,$mimeType,$safeCaption,$previewUrl);
        if($ok){
            $preview=$safeCaption!==''?$safeCaption:ConversationRecorder::attachmentPreview([['type'=>$type]]);
            $attachment=['type'=>$type,'name'=>$fileName,'mime_type'=>$mimeType];
            if(trim($previewUrl)!=='')$attachment['url']=trim($previewUrl);
            $metadata=['project_key'=>$projectKey,'attachments'=>[$attachment],ManagerReplyQueueService::SEND_BOUNDARY=>$replyBoundary];$nativeId=in_array($channel,['max','telegram'],true)?$adapter->lastExternalMessageId():'';
            if($accepted!==null&&$nativeId!==''){
                try{$accepted(['channel'=>$channel,'native_mid'=>$nativeId,'identity'=>$calculationIdentity,
                    'text'=>$preview,'metadata'=>$metadata,'initial_ai_text'=>null]);}
                finally{if($projectKey===ProjectConfig::projectId())MetrikaConversionGoalService::managerReply($conversationId);}
                return true;
            }else{
                ConversationRecorder::outboundForConversation($conversationId,$channel,$preview,'manager',(string)$managerId,$metadata,$nativeId);
                ConversationControlService::event($conversationId,'manager_message','manager',$managerId,['channel'=>$channel,'project_key'=>$projectKey,'media_type'=>$type]);
            }
            if($projectKey===ProjectConfig::projectId())MetrikaConversionGoalService::managerReply($conversationId);
            return true;
        }
        return self::recordFailure($conversationId,$managerId,$channel,(string)$c['project_key'],['media_type'=>$type],$adapter);
        } finally {
            if($repairPdo!==null)AppleService39ReplyFence::release($repairPdo,$conversationId);
        }
    }

    private static function repairGuardUnavailable(): bool
    {
        self::$lastFailure=['category'=>'reply_guard_unavailable','http_code'=>0];
        return false;
    }

    private static function mediaNotDispatched(string $reason): bool
    {
        // These returns precede adapter dispatch; expose no conversation or file data.
        self::$lastFailure=['category'=>'not_dispatched','reason'=>$reason,'http_code'=>0];
        return false;
    }

    private static function calculationDispatchIdentity(array $conversation,?array $expected): bool
    {
        try{$same=$expected!==null&&ManagerPromiseCalculationService::senderIdentity($conversation)===$expected;}
        catch(Throwable $e){$same=false;}
        if(!$same)self::$lastFailure=['category'=>'attempt_context_changed','http_code'=>0];
        return $same;
    }

    private static function connectionNotConfigured(string $channel,string $projectKey): bool
    {
        // Missing credentials must never fall back to another project's bot.
        self::$lastFailure=['category'=>'connection_unavailable','http_code'=>0,'channel'=>$channel,'project_key'=>$projectKey];
        return false;
    }

    private static function recordFailure(int $conversationId,int $managerId,string $channel,string $projectKey,array $extra=[],?object $adapter=null): bool
    {
        $failure=['category'=>'unknown','http_code'=>0,'message'=>'Сообщение не доставлено'];
        if($channel==='max' && class_exists('MaxTransport')){
            $transportFailure=MaxTransport::lastError();
            if(is_array($transportFailure))$failure=array_merge($failure,$transportFailure);
        } elseif($channel==='telegram' && $adapter!==null && method_exists($adapter,'lastFailure')) {
            $transportFailure=$adapter->lastFailure();
            if(is_array($transportFailure))$failure=array_merge($failure,$transportFailure);
        }
        $failure=array_merge($failure,$extra,['channel'=>$channel,'project_key'=>$projectKey]);
        self::$lastFailure=$failure;
        ConversationControlService::event($conversationId,'manager_message_failed','manager',$managerId,$failure);
        ManagerPushService::notifyConversation($conversationId,self::failureNotice($failure));
        return false;
    }

    private static function unresolvedSuspendedFailure(int $conversationId,string $projectKey): ?array
    {
        try {
            $pdo=ConversationDb::connection();
            $q=$pdo->prepare("SELECT id,created_at,payload_json FROM conversation_events WHERE conversation_id=? AND event_type='manager_message_failed' ORDER BY id DESC LIMIT 20");
            $q->execute([$conversationId]);$suspendedAt=null;$suspendedId=0;
            foreach($q->fetchAll() as $row){$payload=json_decode((string)($row['payload_json']??''),true);if(is_array($payload)&&(string)($payload['category']??'')==='suspended'){$suspendedAt=(string)($row['created_at']??'');$suspendedId=(int)$row['id'];break;}}
            if(!$suspendedAt)return null;
            $q=$pdo->prepare("SELECT created_at FROM messages WHERE conversation_id=? AND direction='inbound' AND sender_type='customer' AND created_at>? ORDER BY id DESC LIMIT 1");$q->execute([$conversationId,$suspendedAt]);if($q->fetchColumn())return null;
            $restarted=ManagerDeliveryStateService::maxRestartsAfter([$conversationId=>$suspendedId]);
            if(!empty($restarted[$conversationId]))return null;
            return ['category'=>'suspended','http_code'=>403,'message'=>'Диалог MAX приостановлен: пользователь остановил или заблокировал бота. Повторная отправка доступна после нового сообщения или запуска бота пользователем.','channel'=>'max','project_key'=>$projectKey,'suppressed_retry'=>true];
        } catch(Throwable $e) { return null; }
    }

    public static function failureNotice(array $failure): string
    {
        switch((string)($failure['category']??'unknown')){
            case 'reply_guard_unavailable': return 'Сообщение не отправлено: диалог занят другой отправкой или контроль отправки недоступен. Проверьте диалог перед новой попыткой.';
            case 'connection_unavailable': return 'Сообщение не отправлено: подключение бота этого проекта недоступно.';
            case 'provider_rejected': return 'Сообщение не отправлено: Telegram отклонил запрос. Проверьте текст и подключение бота перед новой отправкой.';
            case 'not_dispatched': return ($failure['reason']??'')==='file_unavailable'
                ? 'Отправка файла не началась: не удалось прочитать вложение.'
                : 'Отправка файла не началась: диалог изменился или недоступен. Проверьте диалог перед новой отправкой.';
            case 'suspended': return '🔴 Сообщение не доставлено: пользователь остановил или заблокировал бота MAX. Написать снова можно только после запуска/разблокировки бота пользователем.';
            case 'blocked': return '🔴 Сообщение не доставлено: пользователь заблокировал бота';
            case 'unavailable': return '🔴 Сообщение не доставлено: пользователь недоступен в MAX';
            case 'temporary': return '⚠️ Сообщение не доставлено: временная ошибка, попробуйте ещё раз';
            case 'unsupported': return '⚠️ Отправка медиа для этого канала пока не поддерживается';
            default: return '⚠️ Сообщение не доставлено';
        }
    }
}
