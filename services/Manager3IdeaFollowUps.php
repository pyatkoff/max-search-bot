<?php
declare(strict_types=1);

require_once __DIR__.'/Manager3ReadAccess.php';
require_once __DIR__.'/ManagerRequestProfileService.php';
require_once __DIR__.'/ManagerPromiseCalculationService.php';

/** Read-only follow-up evidence. No deadline, contact permission or live price is inferred here. */
final class Manager3IdeaFollowUps
{
    /** Caller admits the manager's open conversations and excludes tasks, restrictions and unanswered turns.
     * @return array<int,array{departure:string,last_touch:int}>
     */
    public static function read(PDO $pdo, int $actor, array $rows, int $now): array
    {
        if ($actor < 1 || $pdo->inTransaction()) return [];
        $rows = array_filter($rows, static fn(array $r) => (int)$r['manager_id'] === $actor
            && $r['status'] === 'manager' && in_array($r['lead_stage_key'], ['waiting_customer','follow_up','offer_sent'], true));
        $today = (new DateTimeImmutable('@'.$now))->setTimezone(new DateTimeZone('Europe/Moscow'))->format('Y-m-d');
        $out = [];
        foreach (array_chunk($rows, 200) as $page) {
            $allowed = array_column($page, null, 'id');
            try {
                $out += self::batch($pdo, $actor, $allowed, $now, $today);
            } catch (PDOException $ignored) {
                // Optional evidence must not hide operational replies or tasks.
            }
        }
        return $out;
    }

    private static function batch(PDO $pdo, int $actor, array $allowed, int $now, string $today): array
    {
        $slots = implode(',', array_fill(0, count($allowed), '?'));
        $open = Manager3ReadAccess::openPredicate($pdo);
        // Select the latest version, inbound and transcript tail BEFORE testing eligibility.
        // Never fall back to a former trip, an earlier quoted date or an older manager touch.
        $q = $pdo->prepare("SELECT c.id cid,c.manager_id,c.status,c.channel,c.project_key,c.source_id,c.customer_id,
                c.customer_channel_id,c.lead_stage_key,c.lead_outcome,
                p.version,p.trip_id,p.boundary_message_id,p.context_sha256,p.profile_sha256,p.profile_json,p.created_at saved,
                s.id,s.sender_type,s.direction,s.created_at,s.text,s.metadata_json metadata,
                t.id latest_message_id,t.sender_id,t.external_message_id,t.metadata_json receipt,t.text body
            FROM conversations c
            JOIN manager_request_profiles p ON p.conversation_id=c.id AND p.version=(
                SELECT x.version FROM manager_request_profiles x WHERE x.conversation_id=c.id ORDER BY x.version DESC LIMIT 1)
            JOIN messages b ON b.id=p.boundary_message_id AND b.conversation_id=c.id AND b.channel=c.channel
            JOIN messages s ON s.id=(SELECT i.id FROM messages i WHERE i.conversation_id=c.id
                AND i.direction='inbound' ORDER BY i.id DESC LIMIT 1)
            JOIN messages t ON t.id=(SELECT m.id FROM messages m WHERE m.conversation_id=c.id ORDER BY m.id DESC LIMIT 1)
            WHERE c.id IN ($slots) AND $open AND c.manager_id=? AND p.manager_id=c.manager_id
                AND c.lead_stage_key IN ('waiting_customer','follow_up','offer_sent') AND (c.lead_outcome IS NULL OR c.lead_outcome='open')
                AND s.id>=b.id AND s.channel=c.channel AND s.sender_type='customer'
                AND t.channel=c.channel AND t.direction='outbound' AND t.sender_type='manager' AND t.external_message_id<>''
                AND LENGTH(p.profile_json)<=32768 AND LENGTH(s.text)<=256 AND LENGTH(s.metadata_json)<=8192
                AND LENGTH(t.metadata_json)<=16384 AND LENGTH(t.text) BETWEEN 1 AND 65536");
        $q->execute([...array_keys($allowed), $actor]);
        $out = $pending = $thinking = [];
        while ($row = $q->fetch(PDO::FETCH_ASSOC)) {
            $cid = (int)$row['cid'];
            foreach (['manager_id','status','channel','project_key','source_id','customer_id','customer_channel_id','lead_stage_key','latest_message_id'] as $field) {
                if ((string)$allowed[$cid][$field] !== (string)$row[$field]) continue 2;
            }
            if ((string)$row['sender_id'] !== (string)$actor || !in_array($row['lead_outcome'], [null,'open'], true)
                || trim($row['body']) === '' || trim($row['external_message_id']) === '') continue;
            $input = ConversationRecordClock::read($row['metadata']);
            $touch = ConversationRecordClock::read($row['receipt']);
            $saved = self::utc($row['saved']);
            if ($input === null || $touch === null || $saved === null || $input > $touch || $saved > $touch || $touch > $now) continue;
            $meta = json_decode($row['receipt'], true, 32);
            $frontier = $meta[ManagerReplyQueueService::SEND_BOUNDARY] ?? null;
            if (($frontier['version'] ?? null) !== 1 || ($frontier['customer_message_id'] ?? null) !== (int)$row['id']
                || !empty($meta['is_deleted']) || isset($meta['edited_at']) || ($meta['project_key'] ?? 'anytour') !== 'anytour') continue;
            $card = $meta['tour_selection'] ?? null;
            $calc = $meta[ManagerPromiseCalculationService::MESSAGE_META] ?? null;
            $plain = $card === null && $calc === null && !isset($meta['tour_offer_id']);
            if ($plain && $row['lead_stage_key'] === 'offer_sent') continue;
            if (!self::customerText($row['metadata'])) continue;
            if ($plain && preg_match('/\A\s*(?:подумаю|(?:спасибо[\s,]+)?подумаем|мы\s+ещ[её]\s+думаем)[\s.!…]*\z/iu', $row['text'])) {
                $thinking[$cid] = compact('saved','touch','input') + ['reply_id'=>(int)$row['id']]
                    + array_intersect_key($row, array_flip(['version','trip_id','boundary_message_id','profile_sha256','profile_json','context_sha256']));
                continue;
            }
            if ($input > $saved) continue;
            $date = self::departure($row);
            if ($date === null || $date < $today) continue;
            $signal = ['departure'=>$date,'last_touch'=>$touch];
            if ($plain) {
                $out[$cid] = $signal;
                continue;
            }
            // A card or calculation is not transferable between requests, even in waiting_customer.
            if (($card !== null) === ($calc !== null)) continue;
            $key = $card ?? ($calc['intent_id'] ?? null);
            if (!self::hex($key, 32)) continue;
            $kind = $card === null ? 'calculation' : 'selection';
            $pending[$kind][$cid] = compact('signal','key','calc') + [
                'trip'=>$row['trip_id'],'version'=>(int)$row['version'],'hash'=>$row['profile_sha256'],
                'offer'=>$meta['tour_offer_id'] ?? null,'message'=>(int)$row['latest_message_id'],
                'native'=>$row['external_message_id'],'digest'=>$card !== null ? hash('sha256',$row['body']) : self::calculationHash($row),
            ];
        }
        if ($thinking) $out += self::beforeThinking($pdo, $actor, $thinking, $today);
        foreach ($pending as $kind=>$candidates) {
            try {
                $out += self::confirmed($pdo, $actor, $kind, $candidates, $now);
            } catch (PDOException $ignored) {
                // Missing intent storage cannot turn an ordinary stage into proof of delivery.
            }
        }
        return $out;
    }

    private static function customerText(string $json): bool
    {
        $meta = json_decode($json, true, 32);
        return is_array($meta) && ($meta['type'] ?? 'message') === 'message' && empty($meta['is_deleted'])
            && empty($meta['is_bot']) && empty($meta['forwarded']) && empty($meta['forward_origin'])
            && empty($meta['linked_message']) && empty($meta['attachments']) && !isset($meta['edited_at']);
    }

    /** One explicit "thinking" reply may follow the quoted date. Never skip a second
     *  turn, an attachment, a changed request or an intervening service input. */
    private static function beforeThinking(PDO $pdo, int $actor, array $thinking, string $today): array
    {
        $slots = implode(',', array_fill(0, count($thinking), '?'));
        $open = Manager3ReadAccess::openPredicate($pdo);
        $q = $pdo->prepare("SELECT c.id cid,t.id reply_id,m.id,m.sender_type,m.direction,m.created_at,m.text,m.metadata_json metadata
            FROM conversations c JOIN messages t ON t.conversation_id=c.id AND t.id IN ($slots)
            JOIN messages m ON m.id=(SELECT x.id FROM messages x WHERE x.conversation_id=c.id
                AND x.direction='inbound' AND x.id<t.id ORDER BY x.id DESC LIMIT 1)
            WHERE c.id IN ($slots) AND c.manager_id=? AND $open AND c.lead_stage_key IN ('waiting_customer','follow_up')
                AND m.channel=c.channel AND m.sender_type='customer' AND LENGTH(m.text)<=256 AND LENGTH(m.metadata_json)<=8192");
        $q->execute([...array_column($thinking,'reply_id'), ...array_keys($thinking), $actor]);
        $out = [];
        while ($row = $q->fetch(PDO::FETCH_ASSOC)) {
            $cid = (int)$row['cid'];
            $context = $thinking[$cid];
            $source = ConversationRecordClock::read($row['metadata']);
            if ((int)$row['reply_id'] !== $context['reply_id'] || (int)$row['id'] < (int)$context['boundary_message_id']
                || $source === null || $source > min($context['input'], $context['saved']) || !self::customerText($row['metadata'])) continue;
            $date = self::departure($row + $context);
            if ($date !== null && $date >= $today) $out[$cid] = ['departure'=>$date,'last_touch'=>$context['touch']];
        }
        return $out;
    }

    /** Only a single full calendar date quoted from an unchanged customer turn.
     *  Old wizard values, a draft's dates and a manager's interpretation are not customer evidence. */
    private static function departure(array $r): ?string
    {
        if ((int)$r['version'] < 1 || !self::hex($r['trip_id'],32) || !self::hex($r['context_sha256'],64)
            || strlen($r['profile_json']) > ManagerRequestProfile::MAX_BYTES
            || hash('sha256',$r['profile_json']) !== $r['profile_sha256']) return null;
        $profile = json_decode($r['profile_json'], true, 64);
        $field = $profile['fields']['dates'] ?? null;
        $citation = $field['citation'] ?? null;
        if (($field['kind'] ?? null) !== 'customer_statement' || ($citation['message_id'] ?? null) !== (int)$r['id']
            || !ManagerRequestProfile::validateStored($profile)) return null;
        $source = ManagerRequestProfileService::messageSource($r);
        if (!$source['customer_statement_eligible'] || $source['sha256'] !== $citation['sha256']
            || !str_contains($source['text'], $citation['quote'])) return null;
        $date = trim($field['value']);
        // A date-only quote extracted from "return on ..." is not a departure.
        if (!preg_match('/\A\s*(?:(?:дата\s+вылета|вылет(?:аем)?|летим|хотим\s+(?:вылететь|улететь))\s*[:—-]?\s*)?'
            .preg_quote($date,'/').'[\s.!…]*\z/iu', $source['text'])) return null;
        if (preg_match('/\A(\d{2})\.(\d{2})\.(\d{4})\z/D', $date, $m)) $date = "$m[3]-$m[2]-$m[1]";
        return preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/D', $date, $m)
            && checkdate((int)$m[2], (int)$m[3], (int)$m[1]) ? $date : null;
    }

    private static function confirmed(PDO $pdo, int $actor, string $kind, array $candidates, int $now): array
    {
        $slots = implode(',', array_fill(0, count($candidates), '?'));
        $card = $kind === 'selection';
        $ref = $card ? 'publication_id' : 'intent_id';
        $publication = $card ? 'publication_sha256' : 'NULL';
        $q = $pdo->prepare("SELECT conversation_id,trip_id,profile_version,profile_sha256,$ref ref,
                $publication publication_hash,task_revision,manifest_sha256,completed_at,evidence_json
            FROM manager_promise_".$kind."_intents WHERE conversation_id IN ($slots)
                AND $ref IN ($slots) AND created_by_manager_id=? AND state='completed'
                AND cancelled_at IS NULL AND reason IS NULL AND LENGTH(evidence_json)<=65536");
        $q->execute([...array_keys($candidates), ...array_column($candidates,'key'), $actor]);
        $out = [];
        while ($row = $q->fetch(PDO::FETCH_ASSOC)) {
            $cid = (int)$row['conversation_id'];
            $c = $candidates[$cid];
            $completed = self::utc($row['completed_at']);
            if ($c['key'] !== $row['ref'] || $c['trip'] !== $row['trip_id'] || $c['version'] !== (int)$row['profile_version']
                || $c['hash'] !== $row['profile_sha256'] || $completed === null || $completed < $c['signal']['last_touch']
                || $completed > $now || !self::hex($row['manifest_sha256'],64)) continue;
            $proof = json_decode($row['evidence_json'],true,32);
            $items = $proof[$card ? 'cards' : 'parts'] ?? null;
            if (($proof['version'] ?? null) !== 1 || ($proof['actor'] ?? null) !== $actor
                || ($proof['task_outcome'] ?? null) !== 'applied' || ($proof['task_revision'] ?? null) !== (int)$row['task_revision']+1
                || ($proof['manifest_sha256'] ?? null) !== $row['manifest_sha256'] || !is_array($items) || !array_is_list($items)) continue;
            foreach ($items as $index=>$part) {
                if (($part['index'] ?? null) !== $index || ($part['native_mid'] ?? null) !== $c['native']) continue;
                if ($card) {
                    if (($proof['publication_id'] ?? null) !== $c['key'] || !self::hex($row['publication_hash'],64)
                        || ($proof['publication_sha256'] ?? null) !== $row['publication_hash']
                        || !is_int($c['offer']) || $c['offer'] <= 0 || ($part['offer_id'] ?? null) !== $c['offer']
                        || ($part['transcript_message_id'] ?? null) !== $c['message'] || ($part['transcript_sha256'] ?? null) !== $c['digest']) continue;
                } else {
                    if (($c['calc']['version'] ?? null) !== 1 || ($c['calc']['part_index'] ?? null) !== $index
                        || ($part['manager_id'] ?? null) !== $actor || ($part['message_id'] ?? null) !== $c['message']
                        || ($part['message_sha256'] ?? null) !== $c['digest'] || !self::hex($part['operation_id'] ?? null,32)
                        || ($c['calc']['operation_id'] ?? null) !== $part['operation_id'] || !self::hex($part['content_sha256'] ?? null,64)
                        || ($c['calc']['content_sha256'] ?? null) !== $part['content_sha256']) continue;
                }
                $out[$cid] = $c['signal'];
                break;
            }
        }
        return $out;
    }

    /** Same field order and bytes as ManagerPromiseCalculationService::message(). */
    private static function calculationHash(array $r): string
    {
        $message = ['id'=>(int)$r['latest_message_id'],'conversation_id'=>(int)$r['cid'],'direction'=>'outbound',
            'sender_type'=>'manager','sender_id'=>$r['sender_id'],'channel'=>$r['channel'],'external_message_id'=>$r['external_message_id'],
            'text'=>$r['body'],'metadata_json'=>$r['receipt']];
        return hash('sha256',json_encode($message,ManagerRequestProfile::FLAGS|JSON_UNESCAPED_LINE_TERMINATORS));
    }

    private static function utc(?string $value): ?int
    {
        $time = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value ?? '', new DateTimeZone('UTC'));
        return $time && $time->format('Y-m-d H:i:s') === $value ? $time->getTimestamp() : null;
    }

    private static function hex(mixed $value, int $length): bool
    {
        return is_string($value) && strlen($value) === $length && preg_match('/\A[a-f0-9]+\z/D',$value) === 1;
    }
}
