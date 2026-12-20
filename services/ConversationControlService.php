<?php
require_once __DIR__ . '/ConversationDb.php';
require_once __DIR__ . '/ConversationRecordClock.php';
require_once __DIR__ . '/ProjectConfig.php';
require_once __DIR__ . '/ManagerPushService.php';
require_once __DIR__ . '/MetrikaConversionGoalService.php';

class ConversationControlService
{
    public static function statusByChat(string $platform, $chatId): ?array
    {
        return self::statusForProject(ProjectConfig::projectId(), $platform, $chatId);
    }

    /** Scope comes from a trusted registered connection, never from event data. */
    public static function statusForProject(string $projectKey, string $platform, $chatId): ?array
    {
        if (!ConversationDb::isConfigured()) return null;
        $q = ConversationDb::connection()->prepare('SELECT id,status,manager_id,project_key,source_id,channel FROM conversations WHERE project_key=? AND channel=? AND external_chat_id=? AND status<>? ORDER BY id DESC LIMIT 1');
        $q->execute([$projectKey, strtolower(trim($platform)), (string)$chatId, 'closed']);
        $row = $q->fetch();
        return $row ?: null;
    }

    public static function shouldRouteToAi(string $platform, $chatId): bool
    {
        $row = self::statusByChat($platform, $chatId);
        if (!$row) return true;
        return !in_array((string)$row['status'], ['waiting_manager','manager'], true);
    }

    public static function markWaitingByChat(string $platform, $chatId, array $payload = [], ?bool &$created = null): bool
    {
        return self::markWaiting(ProjectConfig::projectId(), $platform, $chatId, $payload, $created, true, true);
    }

    /** Same queue transition, without attaching another company's legacy goals. */
    public static function markWaitingForProject(string $projectKey, string $platform, $chatId, array $payload = [], ?bool &$created = null, bool $notify = true): bool
    {
        return self::markWaiting($projectKey, $platform, $chatId, $payload, $created, false, $notify);
    }

    private static function markWaiting(string $projectKey, string $platform, $chatId, array $payload, ?bool &$created, bool $legacyGoals, bool $notify): bool
    {
        $created = false;
        $row = self::statusForProject($projectKey, $platform, $chatId);
        if (!$row) return false;
        if (in_array((string)$row['status'], ['waiting_manager','manager'], true)) {
            if ($legacyGoals) MetrikaConversionGoalService::managerRequest((int)$row['id']);
            return true;
        }
        if ((string)$row['status'] !== 'ai' || !empty($row['manager_id'])) return false;
        $pdo = ConversationDb::connection();
        $ownTransaction = !$pdo->inTransaction();
        if ($ownTransaction) $pdo->beginTransaction();
        try {
            // Do not steal ownership if a manager took/closed the conversation meanwhile.
            $q = $pdo->prepare("UPDATE conversations SET status=? WHERE id=? AND status='ai' AND manager_id IS NULL");
            $q->execute(['waiting_manager',(int)$row['id']]);
            if ($q->rowCount() !== 1) {
                if ($ownTransaction) $pdo->rollBack();
                $current = self::statusForProject($projectKey, $platform, $chatId);
                return $current && in_array((string)$current['status'], ['waiting_manager','manager'], true);
            }
            if ($legacyGoals && $projectKey === 'anytour' && in_array($platform,['max','telegram'],true)
                && is_callable(['ConversationRecorder','currentInputId'])) {
                $boundary = ConversationRecorder::currentInputId((int)$row['id']);
                if ($boundary !== null) $payload['trip_after_message_id'] = $boundary;
            }
            self::event((int)$row['id'], 'waiting_manager', 'customer', null, $payload);
            if ($ownTransaction) $pdo->commit();
            elseif ($legacyGoals) MetrikaConversionGoalService::managerRequest((int)$row['id']);
        } catch (Throwable $e) {
            if ($ownTransaction && $pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        // Only the successful transition owns its initial acknowledgement.
        // Reentries and a lost concurrent UPDATE retain queue success, not send ownership.
        $created = true;
        // The worker must see both the waiting state and its event before any
        // push or customer transport. Never dispatch for an outer transaction.
        if ($ownTransaction && $legacyGoals && $projectKey==='anytour' && ($payload['source']??null)==='manager_dispatch'
            && class_exists(ManagerAutomaticDraftDispatch::class,false)) {
            ManagerAutomaticDraftDispatch::handoffCommitted((int)$row['id'],$platform);
        }
        // No API call here: owned transactions capture after commit. An outer
        // transaction captured locally above, so a late commit cannot fall
        // behind the event cursor; its outbox and marker roll back together.
        if($ownTransaction && $legacyGoals)MetrikaConversionGoalService::managerRequest((int)$row['id']);
        try {
            if ($notify) ManagerPushService::notifyConversation((int)$row['id'], 'Новая заявка ждёт менеджера');
        } catch (Throwable $ignored) {
            // Notification transport cannot roll back the durable queue and event.
        }
        return true;
    }

    public static function resumeAiByChat(string $platform, $chatId, string $reason = 'customer_cancelled_handoff'): bool
    {
        $row = self::statusByChat($platform, $chatId);
        if (!$row || (string)$row['status'] !== 'waiting_manager') return false;
        $change=ConversationDb::connection()->prepare("UPDATE conversations SET status='ai' WHERE id=? AND status='waiting_manager' AND manager_id IS NULL");
        $change->execute([(int)$row['id']]);
        if ($change->rowCount() !== 1) return false;
        self::event((int)$row['id'], 'ai_resumed', 'customer', null, ['reason'=>$reason]);
        return true;
    }

    public static function event(int $conversationId, string $type, string $actorType, $actorId = null, array $payload = []): void
    {
        $json = json_encode(ConversationRecordClock::stamp($payload), JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        ConversationDb::connection()->prepare('INSERT INTO conversation_events (conversation_id,event_type,actor_type,actor_id,payload_json) VALUES (?,?,?,?,?)')
            ->execute([$conversationId,$type,$actorType,$actorId !== null ? (string)$actorId : null,$json]);
    }
}

