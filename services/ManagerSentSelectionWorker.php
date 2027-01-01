<?php
declare(strict_types=1);

require_once __DIR__.'/ManagerSentSelectionDispatch.php';
require_once __DIR__.'/ManagerSentSelectionSnapshot.php';
require_once __DIR__.'/ManagerDraftMaterialBudget.php';
require_once __DIR__.'/ManagerConversationAccessPolicy.php';
require_once __DIR__.'/InternalOwnerDialogueScope.php';

/** CLI only. Never sends a message or selects a historical backlog. */
final class ManagerSentSelectionWorker
{
    /** A single, fresh manager delivery. The optional transport is for fixture tests. */
    public static function observe(PDO $pdo, int $id, string $binding, ?callable $transport = null, ?int &$reason = null): bool
    {
        $reason = 10;
        if (PHP_SAPI !== 'cli' || $pdo->inTransaction() || $id <= 0
            || !preg_match('/\A[a-f0-9]{64}\z/D', $binding)) return false;
        $started = false;
        $lock = null;
        try {
            if (ProjectConfig::projectId() !== 'anytour' || $pdo !== ConversationDb::connection()) return false;
            ProjectAccessService::initializeReadOnly();
            $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
            // Limit parallel page reads without holding SQL transactions or delivery locks.
            // Queue briefly on the same slot in the detached worker. Recheck
            // duplicates, freshness and permissions after obtaining it.
            $reason = 11;
            if ($mysql) {
                $slot = 'sent_selection:'.substr(hash('sha256', (string)$pdo->query('SELECT DATABASE()')->fetchColumn()),0,24).':'.($id % 4);
                $q = $pdo->prepare('SELECT GET_LOCK(?,1)');
                $q->execute([$slot]);
                if ((string)$q->fetchColumn() !== '1') return false;
                $q->closeCursor();
                $lock = $slot;
            }
            $reason = 12;
            $q = $pdo->prepare('SELECT 1 FROM manager_sent_selection_snapshots WHERE message_id=?');
            $q->execute([$id]);
            if ($q->fetchColumn()) { $reason = 14; return false; }
            $q->closeCursor();
            $reason = 13;
            $before = self::admit($pdo, $id, $binding, false);
            if ($before === null || $pdo->inTransaction()) return false;
            $snapshot = ManagerSentSelectionPage::capture(
                (int)$before['conversation_id'], $id, $before['text'], $transport, new ManagerDraftMaterialBudget(1500), $reason
            );
            if ($snapshot === null) return false;
            $reason = 30;
            if ($pdo->inTransaction()) return false;
            if ($mysql) $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            $pdo->beginTransaction();
            $started = true;
            // Match the native delivery lock order: actor, conversation, then source.
            if ($mysql) {
                $q = $pdo->prepare('SELECT id FROM managers WHERE id=? AND is_active=1 FOR UPDATE');
                $q->execute([$before['manager_id']]);
                if (!$q->fetchColumn()) return false;
                $q->closeCursor();
                $q = $pdo->prepare('SELECT id FROM conversations WHERE id=? FOR UPDATE');
                $q->execute([$before['conversation_id']]);
                if (!$q->fetchColumn()) return false;
                $q->closeCursor();
            }
            $reason = 31;
            $after = self::admit($pdo, $id, $binding, true);
            if ($after === null || $before !== $after) return false;
            $reason = 32;
            if (!ManagerSentSelectionSnapshot::insert($pdo, $after, $after, $snapshot)) return false;
            $reason = 33;
            if (!$pdo->commit()) return false;
            $started = false;
            $reason = 0;
            return true;
        } catch (Throwable $ignored) {
            return false;
        } finally {
            if ($started && $pdo->inTransaction()) $pdo->rollBack();
            if ($lock !== null) {
                try { $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]); } catch (Throwable $ignored) {}
            }
        }
    }

    /** The second call pins the message, recipient and visibility policy until the insert commits. */
    private static function admit(PDO $pdo, int $id, string $binding, bool $lock): ?array
    {
        $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $binary = $mysql ? 'BINARY' : 'BLOB';
        $suffix = $lock && $mysql ? ' FOR UPDATE' : '';
        $q = $pdo->prepare("SELECT m.id,m.conversation_id,m.direction,m.sender_type,m.sender_id,m.channel AS platform,
                m.external_message_id,m.text,m.metadata_json,m.created_at,c.customer_id AS customer_key,
                c.customer_channel_id,c.project_key,c.source_id,c.channel,c.status,c.manager_id,c.started_at,c.last_message_at
            FROM messages m JOIN conversations c ON c.id=m.conversation_id
            JOIN customer_channels cc ON cc.id=c.customer_channel_id AND cc.customer_id=c.customer_id
              AND cc.project_key=c.project_key AND cc.channel=c.channel
            WHERE m.id=? AND c.is_test=0 AND c.project_key='anytour' AND c.channel IN ('max','telegram')
              AND m.channel=c.channel AND m.direction='outbound' AND m.sender_type='manager'
              AND LENGTH(CAST(m.text AS $binary))<=32768 AND LENGTH(CAST(m.metadata_json AS $binary))<=65536
              AND NOT ".InternalOwnerDialogueScope::conversationSql('c').$suffix);
        $q->execute([$id]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        $q->closeCursor();
        if (!$row || $row['project_key'] !== 'anytour' || $row['status'] !== 'manager'
            || $row['channel'] !== $row['platform'] || (string)$row['manager_id'] !== (string)$row['sender_id']) return null;
        $manager = (int)$row['manager_id'];
        $expected = ManagerSentSelectionDispatch::binding($id, (int)$row['conversation_id'], $row['platform'],
            (string)$row['sender_id'], (string)$row['external_message_id'], $row['text'], $row['metadata_json']);
        if ($expected === null || !hash_equals($expected, $binding)) return null;
        $row['created_at_unix'] = ConversationRecordClock::read($row['metadata_json']);
        if (ManagerSentSelectionSnapshot::source($row, $row) === null) return null;
        $time = $row['created_at_unix'];
        $now = time();
        if ($time > $now || $now - $time > ManagerSentSelectionSnapshot::MAX_AGE_SECONDS) return null;

        // A recovered calculation can be mirrored much later than native acceptance.
        $metadata = json_decode($row['metadata_json'], true, 32, JSON_THROW_ON_ERROR);
        if (array_key_exists('_manager_calculation', $metadata)) {
            $operation = $metadata['_manager_calculation']['operation_id'] ?? null;
            if (!is_string($operation) || $operation === '') return null;
            $q = $pdo->prepare('SELECT accepted_at FROM manager_promise_calculation_deliveries
                WHERE manager_id=? AND operation_id=? AND conversation_id=? AND message_id=?'.$suffix);
            $q->execute([$manager,$operation,$row['conversation_id'],$id]);
            $at = $q->fetchColumn();
            $q->closeCursor();
            $accepted = is_string($at) ? strtotime($at.' UTC') : false;
            if ($accepted === false || gmdate('Y-m-d H:i:s', $accepted) !== $at || $accepted > $time
                || $now - $accepted > ManagerSentSelectionSnapshot::MAX_AGE_SECONDS) return null;
        }
        // The visibility policy expects a conversation ID, not the message ID.
        $scope = ['id'=>$row['conversation_id']] + $row;
        if ($lock && !RoutingAccessService::lockConversationVisibilityInputs($manager, $scope)) return null;
        if (!ManagerConversationAccessPolicy::canView($manager, $scope, $lock)) return null;
        // A concurrent reply may advance display recency without changing the source.
        unset($row['last_message_at']);
        return $row;
    }
}
