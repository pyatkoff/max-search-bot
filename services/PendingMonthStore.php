<?php

require_once __DIR__ . '/AiRuntimeLogger.php';
require_once __DIR__ . '/DateValueContract.php';

class PendingMonthStore
{
    public static function filePath($chatId): string
    {
        $dir = __DIR__ . '/../ai_pending_month';
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        $safeChatId = preg_replace('/[^0-9\-]/', '', (string)$chatId);
        return $dir . '/' . $safeChatId . '.json';
    }

    private static function debug($chatId, string $action, array $extra = []): void
    {
        $payload = array_merge([
            'time' => date('d.m.Y H:i:s'),
            'chat' => (string)$chatId,
            'action' => $action,
        ], $extra);
        AiRuntimeLogger::debug(
            "PENDING_MONTH: ".json_encode($payload, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)."\n"
        );
    }

    public static function set($chatId, int $month, int $year, bool $requiresClarification = false, ?array $choice = null): void
    {
        if (($month < 1 || $month > 12 || $year < 2020)
            && !(($requiresClarification || self::hasPreview($choice)) && $month === 0 && $year === 0)) {
            self::debug($chatId, 'set_rejected', ['month'=>$month,'year'=>$year]);
            return;
        }
        $file = self::filePath($chatId);
        $data = ['month'=>$month,'year'=>$year];
        if ($requiresClarification) $data['requires_clarification'] = true;
        if ($choice !== null && ($requiresClarification || self::hasPreview($choice))) $data['departure_choice'] = $choice;
        $bytes = @file_put_contents(
            $file,
            json_encode($data, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
            LOCK_EX
        );
        self::debug($chatId, 'set', [
            'month'=>$month,
            'year'=>$year,
            'file'=>$file,
            'bytes'=>$bytes === false ? false : (int)$bytes,
            'exists'=>is_file($file),
        ]);
    }

    public static function get($chatId): array
    {
        $file = self::filePath($chatId);
        if (!is_file($file)) {
            self::debug($chatId, 'get_missing', ['file'=>$file]);
            return [];
        }
        $raw = (string)@file_get_contents($file);
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            self::debug($chatId, 'get_invalid', ['file'=>$file,'raw'=>$raw]);
            return [];
        }
        $month = (int)($data['month'] ?? 0);
        $year = (int)($data['year'] ?? 0);
        $requiresClarification = ($data['requires_clarification'] ?? false) === true;
        $choice = $data['departure_choice'] ?? null;
        $preview = self::hasPreview($choice);
        if (($month < 1 || $month > 12 || $year < 2020)
            && !(($requiresClarification || $preview) && $month === 0 && $year === 0)) {
            self::debug($chatId, 'get_rejected', ['file'=>$file,'month'=>$month,'year'=>$year]);
            return [];
        }
        self::debug($chatId, 'get', ['file'=>$file,'month'=>$month,'year'=>$year]);
        $pending = ['month'=>$month,'year'=>$year];
        if ($requiresClarification) $pending['requires_clarification'] = true;
        if (($requiresClarification || $preview) && is_array($choice)
            && in_array($choice['kind'] ?? '', ['undecided', 'window', 'either', 'trip'], true)
            && DateValueContract::fromStorageValue($choice['from'] ?? null) !== null
            && DateValueContract::fromStorageValue($choice['to'] ?? null) !== null) {
            $pending['departure_choice'] = $choice;
        }
        return $pending;
    }

    private static function hasPreview($choice): bool
    {
        return is_array($choice) && in_array($choice['kind'] ?? '', ['window','either'], true)
            && DateValueContract::fromStorageValue($choice['preview'] ?? null) !== null;
    }

    /** A later calendar edit must not inherit flexibility from a different search day. */
    public static function currentChoice($chatId, ?string $selected): ?array
    {
        $pending = self::get($chatId);
        $choice = $pending['departure_choice'] ?? null;
        if (!empty($pending['requires_clarification'])) return $choice;
        return $selected !== null && ($choice['preview'] ?? null) === $selected ? $choice : null;
    }

    public static function requiresClarification($chatId): bool
    {
        return !empty(self::get($chatId)['requires_clarification']);
    }

    /** Shared labels for a hard return with one or several outbound dates. */
    public static function tripLabels(array $choice): array
    {
        $from=$choice['from'];
        $other=DateValueContract::fromStorageValue($choice['outbound_end']??null);
        if ($other!==null) {
            $from=match ($choice['outbound_kind']??null) {
                'either'=>"$from или $other",
                'window'=>"в любой день с $from по $other",
                default=>$from,
            };
        }
        return [$from,(!empty($choice['return_by'])?'до ':'').$choice['to']];
    }

    public static function clear($chatId): void
    {
        $file = self::filePath($chatId);
        $existed = is_file($file);
        $deleted = $existed ? @unlink($file) : false;
        self::debug($chatId, 'clear', [
            'file'=>$file,
            'existed'=>$existed,
            'deleted'=>$deleted,
        ]);
    }
}
