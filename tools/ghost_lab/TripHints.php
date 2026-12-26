<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit;

/** Private, offline replay of already authorized and redacted Ghost context. No profile writes. */
final class GhostLabTripHints
{
    private const STOP = ['status'=>'rebase', 'cursor'=>null, 'window'=>[], 'proposals'=>[], 'review'=>[]];
    private ?array $state = null;

    /** One instance per authorized replay. After a scope change only an independently checked new replay may start. */
    public function advance(array $context): array
    {
        if (($this->state['status'] ?? null) === 'rebase') return self::STOP;
        $review = $this->state['review'] ?? [];
        $pending = $review['pending'] ?? $this->state['proposals'] ?? [];
        unset($review['pending'], $review['duration_condition']);
        $step = self::evaluate($context, $this->state['cursor'] ?? null, $pending, $review);
        // A redelivery emits no delta and cannot clear earlier candidates or unresolved conditions.
        if ($step['status'] !== 'unchanged') {
            $this->state = array_intersect_key($step, array_flip(['status','cursor','proposals','review']));
        }
        return $step;
    }

    /**
     * First call considers only the focal message. A cursor binds a replay to the same
     * manager profile and immutable message prefix. Never send this local cursor to an LLM.
     * On rebase, recheck trip membership and the complete source before starting again.
     */
    public static function inspect(array $context, ?array $previous = null): array
    {
        return self::evaluate($context, $previous, [], []);
    }

    private static function evaluate(array $context, ?array $previous, array $proposals, array $review): array
    {
        $p = $context['request_profile'] ?? null;
        $messages = $context['messages'] ?? null;
        $cid = $context['conversation_id'] ?? null;
        $boundary = $p['boundary_message_id'] ?? null;
        if (!is_int($cid) || $cid < 1 || !is_int($boundary) || $boundary < 1
            || !is_int($p['version'] ?? null) || $p['version'] < 1 || !is_array($p['fields'] ?? null)
            || !is_string($p['trip_id'] ?? null) || !preg_match('/^[a-f0-9]{32}$/D', $p['trip_id'])
            || !is_string($p['profile_sha256'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $p['profile_sha256'])
            || !in_array($p['status'] ?? null, ['fresh','needs_review'], true) || !empty($p['changed_sources'])
            || ($context['history_incomplete'] ?? null) !== false || !empty($context['media_unread'])
            || !empty($context['selections_link_unread']) || !is_array($messages) || !array_is_list($messages)
            || count($messages) > 120 || ($context['ghost_trip_state']['boundary_message_id'] ?? $boundary) !== $boundary
        ) return self::STOP;

        $scope = [$cid, $p['trip_id'], $p['version'], $boundary, $p['profile_sha256'], $p['fields']];
        $digest = hash('sha256', serialize($scope));
        $rows = [];
        $last = 0;
        $start = null;
        foreach ($messages as $row) {
            $id = $row['id'] ?? null;
            if (!is_int($id) || $id <= $last) return self::STOP;
            $last = $id;
            if ($id < $boundary) continue;
            $text = $row['text'] ?? null;
            $sender = $row['sender_type'] ?? null;
            if ((!$rows && $id !== $boundary) || !in_array($sender, ['customer','manager','ai','system'], true)
                || ($row['event_type'] ?? null) !== 'message' || !is_string($text) || trim($text) === ''
                || !empty($row['text_truncated']) || !empty($row['media_unread']) || !empty($row['links_redacted'])
                || !empty($row['selections_link_unread']) || preg_match('~^\s*/start(?:\s|@|$)~iu', $text) !== 0
            ) return self::STOP;
            $rows[] = ['id'=>$id, 'sender_type'=>$sender, 'text'=>$text];
            $digest = hash('sha256', $digest . serialize(end($rows)));
            if (($previous['id'] ?? null) === $id && ($previous['digest'] ?? null) === $digest) {
                $start = count($rows);
            }
        }
        if (!$rows || ($context['as_of_message_id'] ?? null) !== $last || end($rows)['sender_type'] !== 'customer'
            || ($previous !== null && $start === null)) return self::STOP;
        $start ??= count($rows) - 1;
        $cursor = ['id'=>$last, 'digest'=>$digest];
        if ($start === count($rows)) return ['status'=>'unchanged', 'cursor'=>$cursor] + self::STOP;
        $window = array_slice($rows, max(0, $start - 5));
        foreach (array_slice($rows, $start) as $row) {
            if ($row['sender_type'] !== 'customer') continue;
            $hint = self::literal(trim($row['text']));
            if (!$hint) {
                $review['unresolved'][] = $row['id'];
                continue;
            }
            [$key, $status] = $hint;
            $entry = ['status'=>$status, 'source_message_id'=>$row['id'], 'quote'=>trim($row['text'])];
            if (array_key_exists($key, $p['fields']) || isset($proposals[$key]) || isset($review[$key])) {
                $review[$key] ??= ['previous'=>$p['fields'][$key]['value'] ?? null,
                    'previous_source_message_id'=>$p['fields'][$key]['citation']['message_id'] ?? null,
                    'candidates'=>isset($proposals[$key]) ? [$proposals[$key]] : []];
                $review[$key]['candidates'][] = $entry;
                unset($proposals[$key]);
            } else {
                $proposals[$key] = $entry;
            }
        }
        // A later correction or condition can qualify even an earlier, out-of-window suggestion.
        if (!$review && self::durationConflict($proposals, $p['fields'])) {
            $review['duration_condition'] = true;
        }
        if ($review) {
            $review['pending'] = $proposals;
            $proposals = [];
        }
        $status = $review ? 'review' : 'proposed';
        return compact('status', 'cursor', 'window', 'proposals', 'review');
    }

    /** A budget conditional on duration cannot be transferred to different or ambiguous nights. */
    private static function durationConflict(array $proposals, array $fields): bool
    {
        $duration = $proposals['nights']['quote'] ?? $fields['nights']['value'] ?? null;
        if ($duration === null || (!isset($proposals['budget']) && !isset($proposals['nights']))) return false;
        $nights = is_string($duration) ? self::literal(trim($duration)) : null;
        foreach ([$proposals['budget']['quote'] ?? null, $fields['budget']['value'] ?? null,
            $fields['budget']['citation']['quote'] ?? null, $fields['budget']['note'] ?? null] as $text) {
            if (!is_string($text) || !preg_match('~\b(?:если|ночь|ночи|ночей)\b~iu', $text)) continue;
            $condition = self::literal(trim($text));
            if (($condition[1] ?? null) !== 'conditional' || ($nights[0] ?? null) !== 'nights'
                || $condition[2] !== $nights[2]) return true;
        }
        return false;
    }

    /** Keep the complete literal, including the unit, limit and any condition. No inferred dates or totals. */
    private static function literal(string $text): ?array
    {
        $nights = '([1-9]|[12][0-9]|30)\s+ноч(?:ь|и|ей)';
        if (preg_match('~\A(?:на\s+)?'.$nights.'[.!]?\z~iu', $text, $m)) return ['nights','tentative',(int)$m[1]];
        $amount = '(?:[1-9][0-9]{1,2}\s*(?:тыс\.?|тысяч)|[1-9][0-9]{1,2}\s?[0-9]{3})';
        $budget = 'бюджет\s*:?\s*(?:до\s+)?'.$amount.'(?:\s*(?:₽|руб\.?|рублей))?(?:\s+(?:на человека|за двоих))?';
        if (preg_match('~\A'.$budget.'[.!]?\z~iu', $text)) return ['budget','tentative'];
        if (preg_match('~\A(?:'.$budget.'|можно до\s+'.$amount.'),?\s+(?:но\s+)?(?:только\s+)?если на\s+'
            .$nights.'[.!]?\z~iu', $text, $m)) return ['budget','conditional',(int)$m[1]];
        return null;
    }
}
