<?php
declare(strict_types=1);

/** Wire format for snapshots already admitted by the APP. No session or database access. */
final class Manager3ReadV1
{
    public const VERSION = '1';

    /** The v1 port can be older than this independently loaded HTTP handler. */
    public static function supportsIdeas(Manager3ReadPortV1 $app): bool
    {
        return method_exists($app, 'ideas') && is_callable([$app, 'ideas']);
    }

    /** A profile changes only representation, never authorization or the transcript identity. */
    public static function read(Manager3ReadPortV1 $app, string $csrf, string $binding,
        ?int $conversation, ?string $profile, string $previous, ?bool &$ghostOwner=null, bool $ideas=false): array
    {
        $ghostOwner=false;
        if (self::VERSION !== Manager3ReadPortV1::VERSION) throw new LogicException('manager3_contract');
        if ($ideas) {
            if ($conversation !== null || $profile !== null || !self::supportsIdeas($app)) {
                throw new Manager3ReadDenied('unavailable', 400);
            }
            return self::project('ideas', $app->ideas($csrf, $binding), $binding, '');
        }
        if ($conversation === null && $profile === null) {
            return self::project('inbox', $app->inbox($csrf, $binding), $binding, '');
        }
        if ($conversation === null || $conversation < 1 || !in_array($profile, ['full','conditional'], true)) {
            throw new UnexpectedValueException('manager3_profile');
        }
        $data = $app->conversation($csrf, $binding, $conversation);
        if (($data['conversation']['id'] ?? null) !== $conversation) {
            throw new UnexpectedValueException('manager3_conversation');
        }
        $projection=self::project('conversation', $data, $binding, $profile === 'conditional' ? $previous : '');
        // Authorization may change independently of the transcript and its digest.
        $ghostOwner=($data['_ghost_owner']??false)===true;
        return $projection;
    }

    /** Keep source order for existing hashes. An object in a scalar slot is not a v1 value. */
    private static function fields(array $row, array $required, array $optional = []): array
    {
        if (array_diff($required, array_keys($row))) throw new UnexpectedValueException('missing_manager3_field');
        $result = array_intersect_key($row, array_flip(array_merge($required, $optional)));
        foreach ($result as $value) {
            if ($value !== null && !is_scalar($value)) throw new UnexpectedValueException('invalid_manager3_field');
        }
        return $result;
    }

    private static function idea(mixed $value): array
    {
        if (!is_array($value)) throw new UnexpectedValueException('invalid_manager3_idea');
        $idea = self::fields($value, ['action','reason','ghost'], ['at','since','day','profit']);
        if (array_key_exists('profit', $idea) && $idea['profit'] !== true) {
            throw new UnexpectedValueException('invalid_manager3_idea_profit');
        }
        $tripReasons = match ($idea['action']) {
            'reprice' => ['near_departure','later_departure'],
            'ask_review' => ['returned'],
            'early_booking' => ['early_interest','past_early'],
            'new_year' => ['holiday_interest'],
            default => null,
        };
        $hasDay = array_key_exists('day', $idea);
        if ($tripReasons !== null) {
            $needsDay = in_array($idea['action'], ['reprice','ask_review'], true);
            if (!in_array($idea['reason'], $tripReasons, true) || $hasDay !== $needsDay
                || $idea['ghost'] !== false || array_key_exists('at', $idea) || array_key_exists('since', $idea)) {
                throw new UnexpectedValueException('invalid_manager3_idea');
            }
            // This is the trip's Moscow calendar day, independent of the UTC task clock.
            if ($hasDay && (!is_string($idea['day']) || !preg_match('/\A(\d{4})-(\d\d)-(\d\d)\z/', $idea['day'], $m)
                || !checkdate((int)$m[2], (int)$m[3], (int)$m[1]))) {
                throw new UnexpectedValueException('invalid_manager3_idea_day');
            }
            return $idea;
        }
        if ($hasDay || !in_array($idea['action'], ['reply','clarify','check_offer','prepare_selection','check_booking',
                'promise','task','assign','review'], true)
            || !in_array($idea['reason'], ['overdue','due','soon','planned','booking','urgent','waiting',
                'incoming','restricted','review','unassigned','new_request'], true)
            || !is_bool($idea['ghost'])) throw new UnexpectedValueException('invalid_manager3_idea');
        foreach (['at','since'] as $key) {
            if (!array_key_exists($key, $idea)) continue;
            if (!is_string($idea[$key])
                || !preg_match('/\A(\d{4})-(\d\d)-(\d\d)T(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\dZ\z/', $idea[$key], $m)
                || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
                throw new UnexpectedValueException('invalid_manager3_idea_time');
            }
        }
        return $idea;
    }

    private static function message(array $message): array
    {
        $row = self::fields($message, ['id','conversation_id','sender_type','created_at','text'], ['is_bot','event_type']);
        if (isset($message['service_action'])) {
            $row['service_action'] = self::fields($message['service_action'], ['type','label']);
        }
        if (isset($message['attachments'])) {
            $row['attachments'] = self::rows($message['attachments'], static fn($file) =>
                $file === true ? true : self::fields($file, ['type','index','revision']));
        }
        return $row;
    }

    private static function rows(array $rows, Closure $project): array
    {
        if (!array_is_list($rows)) throw new UnexpectedValueException('invalid_manager3_list');
        return array_map($project, $rows);
    }

    private static function inboxEntry(array $row): array
    {
        $entry = self::fields($row,
            ['id','project_key','channel','display_name','last_preview_text','priority_reason','next_action'],
            ['recorded_at','message_day','task_due_at','fresh_question','fresh_deadline','latest_message_id','portrait']);
        // Old snapshots have no preference fields. Never project a partial decision.
        $version = $row['defer_version'] ?? null;
        $until = $row['defer_until'] ?? null;
        $now = $row['defer_now'] ?? null;
        if ($entry['priority_reason'] === 'recent' && $entry['next_action'] === 'reply'
            && is_int($entry['latest_message_id'] ?? null) && $entry['latest_message_id'] > 0
            && is_string($version) && preg_match('/\A[0-9a-f]{64}\z/', $version)
            && is_int($now) && $now > 0 && is_int($until)
            && ($until === 0 || ($until > $now && $until <= $now + 900))) {
            $entry += ['defer_version'=>$version, 'defer_until'=>$until, 'defer_now'=>$now];
        }
        return $entry;
    }

    /** The APP owns suggestion selection. Check only the returned snapshot's internal links. */
    private static function checkConversation(array $data): void
    {
        $id = $data['conversation']['id'];
        $latest = null;
        foreach ($data['messages'] as $message) {
            if ($message['conversation_id'] !== $id) {
                throw new UnexpectedValueException('inconsistent_manager3_snapshot');
            }
            $latest = $message['id'];
        }
        $source = $data['current_source_id'];
        $ghost = $data['ghost_audit'];
        if ($ghost === null && $source === null) return;
        if ($ghost === null || $ghost['state'] !== 'ready'
            || $ghost['viewer_id'] !== $data['viewer_id'] || $ghost['conversation_id'] !== $id
            || $source === null || $source < 1 || $ghost['last_tourist_message_id'] !== $source
            || !is_int($latest) || $latest < 1 || $ghost['latest_message_id'] !== $latest) {
            throw new UnexpectedValueException('inconsistent_manager3_snapshot');
        }
    }

    /** @return array{array, ?string} JSON body and optional transcript digest */
    public static function project(string $action, array $snapshot, string $binding, string $previous): array
    {
        $fields = match ($action) {
            'inbox', 'ideas' => ['ok', 'viewer_id', 'has_more', 'conversations'],
            'conversation' => ['ok', 'viewer_id', 'conversation', 'current_source_id', 'ghost_audit',
                'history', 'messages'],
        };
        // Additional APP envelope fields must not change the v1 response or its digest.
        $data = array_intersect_key($snapshot, array_flip($fields));
        if (count($data) !== count($fields) || $data['ok'] !== true) {
            throw new UnexpectedValueException('incomplete_manager3_snapshot');
        }
        if (!is_int($data['viewer_id']) || $data['viewer_id'] < 1) {
            throw new UnexpectedValueException('inconsistent_manager3_snapshot');
        }
        if ($action === 'inbox' || $action === 'ideas') {
            if (!is_bool($data['has_more']) || count($data['conversations']) > ($action === 'ideas' ? 200 : 100)) {
                throw new UnexpectedValueException('invalid_manager3_page');
            }
            $data['conversations'] = self::rows($data['conversations'], static function(array $row) use ($action) {
                $entry = self::inboxEntry($row);
                if ($action === 'ideas') {
                    $idea = self::idea($row['idea'] ?? null);
                    if ($idea['reason'] === 'urgent' || isset($idea['at'])
                        || in_array($idea['action'], ['promise','task','assign','review'], true)) {
                        unset($entry['defer_version'], $entry['defer_now'], $entry['defer_until']);
                    }
                    $entry['idea'] = $idea;
                }
                return $entry;
            });
            if ($action === 'ideas') {
                $held = count(array_filter(array_column($data['conversations'], 'defer_until')));
                if ($held > 100 || count($data['conversations']) - $held > 100) {
                    throw new UnexpectedValueException('invalid_manager3_page');
                }
            }
            return [$data, null];
        }
        $data['conversation'] = self::fields($data['conversation'], ['id','project_key','channel','display_name']);
        $data['history'] = self::fields($data['history'], ['mode','has_more']);
        $data['messages'] = self::rows($data['messages'], self::message(...));
        if ($data['current_source_id'] !== null && !is_int($data['current_source_id'])) {
            throw new UnexpectedValueException('invalid_manager3_source');
        }
        if ($data['ghost_audit'] !== null) {
            $data['ghost_audit'] = self::fields($data['ghost_audit'], ['viewer_id','conversation_id','state',
                'draft','expires_at','latest_message_id','last_tourist_message_id'], ['ghost_id']);
            if (array_key_exists('ghost_id', $data['ghost_audit'])
                && (!is_string($data['ghost_audit']['ghost_id']) || !preg_match('/\A[a-f0-9]{64}\z/', $data['ghost_audit']['ghost_id']))) {
                throw new UnexpectedValueException('invalid_manager3_ghost_id');
            }
        }

        self::checkConversation($data);
        // Optional MAX system events participate in the digest, never the message ID sequence.
        if ($data['conversation']['channel'] === 'max' && !empty($snapshot['catalog_entries'])) {
            $data['catalog_entries'] = self::rows($snapshot['catalog_entries'], static function (array $row) use ($data) {
                if (($row['conversation_id'] ?? null) !== $data['conversation']['id']) {
                    throw new UnexpectedValueException('inconsistent_manager3_snapshot');
                }
                return self::fields($row, ['conversation_id','tvid','name','created_at']);
            });
        }

        // Preserve the digest of already open v1 tabs. Ghost may change independently.
        $transcript = $data;
        unset($transcript['ghost_audit'], $transcript['current_source_id']);
        $digest = hash('sha256', json_encode([$binding, $transcript],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        if (hash_equals($digest, $previous)) {
            $data = ['ok'=>true, 'viewer_id'=>$data['viewer_id'], 'same_transcript'=>true,
                'current_source_id'=>$data['current_source_id'], 'ghost_audit'=>$data['ghost_audit']];
        }
        return [$data, $digest];
    }
}
