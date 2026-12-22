<?php
declare(strict_types=1);
require_once __DIR__.'/Manager3ReadAccess.php';
require_once __DIR__.'/TourBookingService.php';

/** Staff-confirmed bookings only. The agreed terms describe a plan, never payment or an actual arrival. */
final class Manager3IdeaBookings
{
    private const UNCERTAIN = ['active'=>true,'return_day'=>null,'early_day'=>null,'confirmed'=>false];

    /** Caller admits the rows first and rechecks access after ranking. */
    public static function read(PDO $pdo, int $actor, array $rows, int $now): array
    {
        if ($actor < 1) return [];
        $allowed = [];
        foreach ($rows as $row) {
            if ((int)$row['manager_id'] === $actor && $row['status'] === 'manager' && $row['project_key'] === 'anytour') {
                $allowed[(int)$row['id']] = $row;
            }
        }
        $out = [];
        $open = Manager3ReadAccess::openPredicate($pdo);
        $zone = new DateTimeZone('Europe/Moscow');
        $today = (new DateTimeImmutable('@'.$now))->setTimezone($zone)->format('Y-m-d');
        foreach (array_chunk($allowed, 200, true) as $page) {
            $marks = implode(',', array_fill(0, count($page), '?'));
            // Read a complete bounded history or withhold all dates. A truncated
            // history could omit a cancellation or a second outstanding trip.
            $binary = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'BINARY' : 'BLOB';
            $query = $pdo->prepare("SELECT c.id,c.customer_id,c.customer_channel_id,c.channel,c.external_chat_id,
                    c.source_id,e.actor_type,e.payload_json
                FROM conversations c JOIN (
                    SELECT conversation_id,COUNT(*) AS entries,SUM(LENGTH(CAST(payload_json AS $binary))) AS size_total
                    FROM conversation_events WHERE conversation_id IN ($marks) AND event_type='tour_booking_record'
                    GROUP BY conversation_id
                ) b ON b.conversation_id=c.id
                LEFT JOIN conversation_events e ON b.entries<=16 AND b.size_total<=65536
                    AND e.conversation_id=c.id AND e.event_type='tour_booking_record'
                WHERE $open AND c.manager_id=? AND c.status='manager' ORDER BY c.id,e.id DESC");
            $query->execute([...array_keys($page),$actor]);
            $heads = [];
            while ($row = $query->fetch(PDO::FETCH_ASSOC)) {
                $id = (int)$row['id'];
                if (isset($out[$id])) continue;
                foreach (['customer_id','customer_channel_id','channel','source_id'] as $key) {
                    if ((string)$page[$id][$key] !== (string)$row[$key]) {
                        $out[$id] = self::UNCERTAIN;
                        continue 2;
                    }
                }
                $record = json_decode($row['payload_json'] ?? '', true, 32);
                $source = $record['source_key'] ?? null;
                if (!is_string($source) || !preg_match('/\A(native|web|search):[1-9][0-9]*\z/D', $source)) {
                    $out[$id] = self::UNCERTAIN;
                    continue;
                }
                if (isset($heads[$id][$source])) continue;
                $binding = ['project_key'=>'anytour','customer_id'=>(int)$row['customer_id'],
                    'channel'=>$row['channel'],'external_chat_id'=>(string)$row['external_chat_id']];
                if ($row['actor_type'] !== 'manager' || ($record['binding'] ?? null) !== $binding
                    || $binding['external_chat_id'] === '' || !($fields = self::fields($record, $now))) {
                    $out[$id] = self::UNCERTAIN;
                    continue;
                }
                $heads[$id][$source] = $fields;
            }
            foreach ($heads as $id=>$records) $out[$id] ??= self::summarize($records, $zone, $today);
        }
        return $out;
    }

    private static function fields(array $record, int $now): ?array
    {
        $source = $record['source'] ?? [];
        $kind = $source['kind'] ?? '';
        $id = $source['id'] ?? null;
        if (($record['schema'] ?? null) !== 1 || !is_int($record['revision'] ?? null) || $record['revision'] < 1
            || !is_int($record['actor_id'] ?? null) || $record['actor_id'] < 1
            || !is_string($kind) || !is_int($id) || $record['source_key'] !== $kind.':'.$id
            || ($source['choice'][$kind === 'native' ? 'offer_id' : 'inquiry_id'] ?? null) !== $id) return null;
        $fields = TourBookingService::normalize($record['fields'] ?? null);
        if (!$fields || ($fields['state'] === 'cancelled' && $fields['cancellation_reason'] === '')) return null;
        if ($fields['state'] !== 'confirmed') return $fields;
        if (($source['demo'] ?? null) !== false || !empty($source['choice']['snapshot']['is_demo'])
            || !$fields['available'] || !$fields['customer_agreed']) return null;
        foreach (['amount','currency','checked_at','verification_source','terms','agreement_evidence',
            'operator','booking_reference','confirmed_at'] as $key) {
            if ($fields[$key] === '') return null;
        }
        return strtotime($fields['confirmed_at']) <= $now && strtotime($fields['checked_at']) <= $now ? $fields : null;
    }

    private static function summarize(array $records, DateTimeZone $zone, string $today): array
    {
        $state = ['active'=>false,'return_day'=>null,'early_day'=>null,'confirmed'=>false];
        $latest = '';
        foreach ($records as $fields) {
            // Staff may still be checking a customer choice. Hold promotions
            // throughout that work without treating it as a confirmed booking.
            if (in_array($fields['state'], ['checking','ready'], true)) $state['active'] = true;
            if ($fields['state'] !== 'confirmed') continue;
            $state['confirmed'] = true;
            $confirmed = (new DateTimeImmutable($fields['confirmed_at']))->setTimezone($zone)->format('Y-m-d');
            [$day,$early] = self::terms($fields['terms']);
            if ($day !== null && $day < $confirmed) $day = null;
            if ($day === null || $day >= $today) $state['active'] = true;
            if ($fields['confirmed_at'] > $latest) {
                $latest = $fields['confirmed_at'];
                $state['return_day'] = $day;
            }
            if ($early && $confirmed > $state['early_day']) $state['early_day'] = $confirmed;
        }
        return $state;
    }

    /** Admit only complete, unambiguous fields. No inference from nights, a quoted itinerary or a sale date. */
    private static function terms(string $terms): array
    {
        $day = null;
        $early = false;
        $returns = $tariffs = 0;
        foreach (preg_split('/[\r\n;]+/u', $terms) as $line) {
            $line = trim($line, " \t.");
            if (preg_match('/\b(?:ранн\p{L}*\s+бронир\p{L}*|рб)\b/iu', $line)) {
                ++$tariffs;
                $early = preg_match('/\A(?:раннее бронирование|тариф\s*:\s*(?:раннее бронирование|рб)|(?:раннее бронирование|рб)\s*:?\s+подтверждено)\z/iu', $line) === 1;
            }
            if (!preg_match('/\bвозвращ\p{L}*/iu', $line)) continue;
            ++$returns;
            if (!preg_match('/\A(?:дата возвращения|возвращение)(?:\s*:\s*|\s+)(\d{2}\.\d{2}\.\d{4}|\d{4}-\d{2}-\d{2})\z/iu', $line, $m)) continue;
            $parts = str_contains($m[1], '.') ? array_reverse(explode('.', $m[1])) : explode('-', $m[1]);
            if (checkdate((int)$parts[1], (int)$parts[2], (int)$parts[0])) $day = implode('-', $parts);
        }
        return [$returns === 1 ? $day : null, $tariffs === 1 && $early];
    }
}
