<?php

require_once __DIR__ . '/RuntimeStorage.php';
require_once __DIR__ . '/MysqlDialogueStateRepository.php';
require_once __DIR__ . '/TripBudgetPolicy.php';
require_once __DIR__ . '/TripContextMetadataPolicy.php';

/**
 * Dialogue-state repository with a compatibility bridge from legacy Bitrix HL
 * storage to standalone MySQL storage.
 */
class ConversationStateRepository
{
    private static function dataClass($hlId)
    {
        \Bitrix\Main\Loader::includeModule('highloadblock');
        $hlblock = \Bitrix\Highloadblock\HighloadBlockTable::getById($hlId)->fetch();
        if (!$hlblock) {
            throw new \RuntimeException('Conversation HL block not found: ' . $hlId);
        }
        $entity = \Bitrix\Highloadblock\HighloadBlockTable::compileEntity($hlblock);
        return $entity->getDataClass();
    }

    public static function currentStatus($hlId, $chatId)
    {
        if (RuntimeStorage::usesMysql()) return MysqlDialogueStateRepository::currentStatus($chatId);
        $class = self::dataClass($hlId);
        $row = $class::getList([
            'order'=>['ID'=>'desc'],
            'limit'=>1,
            'select'=>['UF_STATUS'],
            'filter'=>['UF_CHAT_ID'=>$chatId],
        ])->fetch();
        return $row ? $row['UF_STATUS'] : false;
    }

    public static function addStatus($hlId, $chatId, $statusId, $messageId = false)
    {
        if (RuntimeStorage::usesMysql()) return MysqlDialogueStateRepository::addStatus($chatId, $statusId, $messageId);
        $class = self::dataClass($hlId);
        return $class::add([
            'UF_DATE'=>new \Bitrix\Main\Type\DateTime(),
            'UF_CHAT_ID'=>$chatId,
            'UF_STATUS'=>$statusId,
            'UF_MESSID'=>$messageId ? $messageId : '',
        ]);
    }

    public static function latestMessageRow($hlId, $chatId)
    {
        if (RuntimeStorage::usesMysql()) return MysqlDialogueStateRepository::latestMessageRow($chatId);
        $class = self::dataClass($hlId);
        $row = $class::getList([
            'order'=>['ID'=>'desc'],
            'limit'=>1,
            'select'=>['UF_MESSID','ID'],
            'filter'=>['UF_CHAT_ID'=>$chatId],
        ])->fetch();
        return $row ?: false;
    }

    public static function deleteRow($hlId, $rowId)
    {
        if (RuntimeStorage::usesMysql()) return MysqlDialogueStateRepository::deleteRow($rowId);
        $class = self::dataClass($hlId);
        return $class::delete($rowId);
    }

    public static function deleteAll($hlId, $chatId)
    {
        if (RuntimeStorage::usesMysql()) return MysqlDialogueStateRepository::deleteAll($chatId);
        $class = self::dataClass($hlId);
        $rows = $class::getList([
            'order'=>['ID'=>'desc'],
            'select'=>['ID'],
            'filter'=>['UF_CHAT_ID'=>$chatId],
        ]);
        while ($row = $rows->fetch()) {
            $class::delete($row['ID']);
        }
        return true;
    }

    public static function saveLastValue($hlId, $chatId, $statusId, $value, $startStatusId = 64)
    {
        if (RuntimeStorage::usesMysql()) return MysqlDialogueStateRepository::saveLastValue($chatId, $statusId, $value, $startStatusId);
        $class = self::dataClass($hlId);
        $row = $class::getList([
            'order'=>['ID'=>'desc'],
            'limit'=>1,
            'select'=>['ID'],
            'filter'=>['UF_CHAT_ID'=>$chatId,'UF_STATUS'=>$statusId],
        ])->fetch();
        if (!$row) return false;

        $startRow = $class::getList([
            'order'=>['ID'=>'desc'],
            'limit'=>1,
            'select'=>['ID'],
            'filter'=>['UF_CHAT_ID'=>$chatId,'UF_STATUS'=>$startStatusId],
        ])->fetch();
        if (!self::shouldReuseValueRow($row['ID'] ?? 0, $startRow['ID'] ?? 0)) return false;

        $class::update($row['ID'], ['UF_VALUE'=>$value]);
        return true;
    }

    public static function lastValue($hlId, $chatId, $statusId, $startStatusId = 64)
    {
        if (RuntimeStorage::usesMysql()) return MysqlDialogueStateRepository::lastValue($chatId, $statusId, $startStatusId);
        $class = self::dataClass($hlId);
        $row = $class::getList([
            'order'=>['ID'=>'desc'],
            'limit'=>1,
            'select'=>['ID','UF_VALUE'],
            'filter'=>['UF_CHAT_ID'=>$chatId,'UF_STATUS'=>$statusId],
        ])->fetch();
        if (!$row) return false;

        $startRow = $class::getList([
            'order'=>['ID'=>'desc'],
            'limit'=>1,
            'select'=>['ID'],
            'filter'=>['UF_CHAT_ID'=>$chatId,'UF_STATUS'=>$startStatusId],
        ])->fetch();
        if (!self::shouldReuseValueRow($row['ID'] ?? 0, $startRow['ID'] ?? 0)) return false;

        return $row['UF_VALUE'];
    }

    public static function upsertValue($hlId, $chatId, $statusId, $value, $startStatusId = 64)
    {
        if (RuntimeStorage::usesMysql()) return MysqlDialogueStateRepository::upsertValue($chatId, $statusId, $value, $startStatusId);
        $class = self::dataClass($hlId);
        $row = $class::getList([
            'order'=>['ID'=>'desc'],
            'limit'=>1,
            'select'=>['ID'],
            'filter'=>['UF_CHAT_ID'=>$chatId,'UF_STATUS'=>$statusId],
        ])->fetch();
        $startRow = $class::getList([
            'order'=>['ID'=>'desc'],
            'limit'=>1,
            'select'=>['ID'],
            'filter'=>['UF_CHAT_ID'=>$chatId,'UF_STATUS'=>$startStatusId],
        ])->fetch();

        if ($row && self::shouldReuseValueRow($row['ID'] ?? 0, $startRow['ID'] ?? 0)) {
            $class::update($row['ID'], ['UF_VALUE'=>$value]);
            return 'updated';
        }
        $class::add([
            'UF_DATE'=>new \Bitrix\Main\Type\DateTime(),
            'UF_CHAT_ID'=>$chatId,
            'UF_STATUS'=>$statusId,
            'UF_VALUE'=>$value,
            'UF_MESSID'=>'',
        ]);
        return 'inserted';
    }

    public static function shouldReuseValueRow($rowId, $startRowId): bool
    {
        $rowId = (int)$rowId;
        $startRowId = (int)$startRowId;
        return $rowId > 0 && ($startRowId <= 0 || $rowId > $startRowId);
    }

    public static function savedData($hlId, $chatId, $statusStart, $statusCheck, ?int $ageStatus = null)
    {
        if (RuntimeStorage::usesMysql()) return MysqlDialogueStateRepository::savedData($chatId, $statusStart, $statusCheck, $ageStatus);
        $class = self::dataClass($hlId);
        $rows = $class::getList([
            'order'=>['ID'=>'desc'],
            'filter'=>['UF_CHAT_ID'=>$chatId],
        ]);

        $list = [];
        while ($row = $rows->fetch()) $list[] = $row;
        return self::savedDataFromRows($list, $statusStart, $statusCheck);
    }

    /** Pure helper used by regression tests; rows must be newest first. */
    public static function savedDataFromRows(array $rows, $statusStart, $statusCheck, ?int $ageStatus = null)
    {
        $result = [];
        foreach ($rows as $row) {
            $status = $row['UF_STATUS'] ?? null;
            if ($status == $statusStart) {
                $context = TripContextMetadataPolicy::fromStartValue($row['UF_VALUE'] ?? null);
                if ($context !== null) {
                    if (!empty($context['budget']['max'])) $result['_budget'] = $context['budget'];
                    if (!empty($context['preferences'])) $result['_preferences'] = $context['preferences'];
                    if (!empty($context['negative_preferences'])) $result['_negative_preferences'] = $context['negative_preferences'];
                    if (isset($context['pending_party_total'])) $result['_pending_party_total'] = $context['pending_party_total'];
                }
                break;
            }
            // A new MySQL prompt has NULL. An explicitly cleared age is an
            // empty string and must not resurrect an earlier child's ages.
            if ($ageStatus !== null && (int)$status === $ageStatus && ($result[$status] ?? null) === '') continue;
            if ($status != $statusCheck
                && (!array_key_exists($status, $result) || $result[$status] === null || $result[$status] === '')) {
                $result[$status] = $row['UF_VALUE'] ?? null;
            }
        }
        return $result;
    }

    /** Only a source lifecycle owner may repair the known empty-first-AI origin. */
    public static function restoreSourceStartBoundary($chatId, int $startStatus, int $aiStatus, int $checkStatus, array $valueStatuses): bool
    {
        if (!RuntimeStorage::usesMysql()) return false;
        return MysqlDialogueStateRepository::restoreSourceStartBoundary($chatId, $startStatus, $aiStatus, $checkStatus, $valueStatuses);
    }

    /** Versioned metadata is attached to the existing start row, never a wizard status. */
    public static function contextMetadataSnapshot($chatId, int $startStatus = 64): array
    {
        if (!RuntimeStorage::usesMysql()) return [];
        $row = MysqlDialogueStateRepository::startValue($chatId, $startStatus);
        if (!$row) return [];
        $context = TripContextMetadataPolicy::fromStartValue($row['UF_VALUE'] ?? null);
        if ($context === null) return [];
        return ['start_id'=>(int)$row['ID'], 'raw'=>$row['UF_VALUE'] ?? null, 'context'=>$context];
    }

    /** A correction belongs to this exact start and cannot erase a concurrent metadata update. */
    public static function changePartyTotal($chatId, int $startStatus, ?int $expected, ?int $total, ?callable $confirm = null): bool
    {
        $snapshot = self::contextMetadataSnapshot($chatId, $startStatus);
        if (!$snapshot || ($snapshot['context']['pending_party_total'] ?? null) !== $expected) return false;
        $context = $snapshot['context'];
        if ($total === null) unset($context['pending_party_total']);
        else $context['pending_party_total'] = $total;
        $raw = TripContextMetadataPolicy::toStartValue($context);
        if ($raw === (string)$snapshot['raw']) return true;
        // A failed or partial need write must keep the previous composition
        // suspended. No I/O outside the state repository during confirmation.
        $pdo = RuntimeStorage::connection();
        if ($pdo->inTransaction()) return false;
        $pdo->beginTransaction();
        try {
            if (!MysqlDialogueStateRepository::compareStartValue($chatId, $startStatus, $snapshot['start_id'], $snapshot['raw'], $raw)
                || ($confirm && !$confirm())) return false;
            return $pdo->commit();
        } finally {
            if ($pdo->inTransaction()) $pdo->rollBack();
        }
    }

    /** Optional budget is attached to the existing start, not a wizard status. */
    public static function budgetSnapshot($chatId, int $startStatus = 64): array
    {
        $snapshot = self::contextMetadataSnapshot($chatId, $startStatus);
        if (!$snapshot) return [];
        return ['start_id'=>$snapshot['start_id'], 'raw'=>$snapshot['raw'], 'budget'=>$snapshot['context']['budget']]
            + array_intersect_key($snapshot['context'], ['pending_budget'=>true]);
    }

    public static function preferenceSnapshot($chatId, int $startStatus = 64): array
    {
        $snapshot = self::contextMetadataSnapshot($chatId, $startStatus);
        if (!$snapshot) return [];
        return [
            'start_id'=>$snapshot['start_id'],
            'raw'=>$snapshot['raw'],
            'preferences'=>$snapshot['context']['preferences'],
            'negative_preferences'=>$snapshot['context']['negative_preferences'],
        ];
    }

    public static function applyBudget($chatId, array $update, int $startStatus = 64): bool
    {
        if (!RuntimeStorage::usesMysql() || !is_array($update['snapshot'] ?? null)
            || !is_array($update['changes'] ?? null)) return false;
        $snapshot = $update['snapshot'];
        $changes = $update['changes'];
        $current = self::budgetSnapshot($chatId, $startStatus);
        if (!$current || $current !== $snapshot || $changes === []) return false;
        $metadata = TripContextMetadataPolicy::fromStartValue($current['raw']);
        if ($metadata === null) return false;
        if (array_keys($changes) === ['budget.pending']) {
            if ($changes['budget.pending'] === null) unset($metadata['pending_budget']);
            else $metadata['pending_budget'] = $changes['budget.pending'];
        } else {
            if (array_diff(array_keys($changes), ['budget.max','budget.currency','budget.basis']) !== []) return false;
            foreach ($changes as $key=>$v) {
                if ($key === 'budget.max' && $v !== null && TripBudgetPolicy::amount($v) === null) return false;
                if ($key === 'budget.currency' && TripBudgetPolicy::currency($v) === null) return false;
                if ($key === 'budget.basis' && !in_array($v, ['total','per_person'], true)) return false;
            }
            if (!array_key_exists('budget.max', $changes) && empty($current['budget']['max'])) return false;
            $metadata['budget'] = TripBudgetPolicy::apply($metadata['budget'], $changes);
            unset($metadata['pending_budget']);
        }
        try {
            $raw = TripContextMetadataPolicy::toStartValue($metadata);
        } catch (InvalidArgumentException $e) { return false; }
        if ($raw === (string)($current['raw'] ?? '')) return true;
        return MysqlDialogueStateRepository::compareStartValue($chatId, $startStatus, $current['start_id'], $current['raw'], $raw);
    }

    public static function applyPreferences($chatId, array $update, int $startStatus = 64): bool
    {
        if (!RuntimeStorage::usesMysql() || !is_array($update['snapshot'] ?? null)
            || !is_array($update['changes'] ?? null)) return false;
        $snapshot = $update['snapshot'];
        $changes = $update['changes'];
        $current = self::preferenceSnapshot($chatId, $startStatus);
        if (!$current || $current !== $snapshot || $changes === []
            || array_diff(array_keys($changes), ['preferences','negative_preferences','preferences_remove','negative_preferences_remove']) !== []) return false;
        $metadata = TripContextMetadataPolicy::fromStartValue($current['raw']);
        if ($metadata === null) return false;
        $next = TripContextMetadataPolicy::applyPreferences($metadata, $changes);
        if ($next === null) return false;
        $raw = TripContextMetadataPolicy::toStartValue($next);
        if ($raw === (string)($current['raw'] ?? '')) return true;
        return MysqlDialogueStateRepository::compareStartValue($chatId, $startStatus, $current['start_id'], $current['raw'], $raw);
    }

}
