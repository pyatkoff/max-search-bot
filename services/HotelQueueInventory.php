<?php
declare(strict_types=1);

require_once __DIR__.'/HotelWorkHealth.php';
require_once __DIR__.'/HotelServerInputs.php';
require_once __DIR__.'/ManagerHotelKnowledge.php';

/** Read-only APP counters. Research keys are not canonical hotel IDs. */
final class HotelQueueInventory
{
    private const LIMIT = 4096;
    private const BYTE_LIMIT = 8388608;

    public static function read(PDO $db): array
    {
        $keys = ManagerHotelKnowledge::inventoryKeys();
        $tick = HotelWorkHealth::snapshot();
        $base = [
            'observed_at'=>gmdate(DATE_ATOM),
            'active_bindings'=>$keys === null ? null : count($keys),
            'app_tick'=>array_intersect_key($tick,array_flip(['available','stale','state','stage','age_seconds','trigger'])),
            'unpublished_hotel_count'=>null,
            'scope'=>'app_only_no_vps_or_legacy_identity_crosswalk',
        ];
        if ($db->inTransaction()) return $base+['status'=>'unavailable'];
        $started = false;
        try {
            $started = $db->beginTransaction();
            if (!$started) return $base+['status'=>'unavailable'];
            $counts = [
                'legacy_accepted_batches'=>"SELECT COALESCE(SUM(accepted_batches),0) FROM hotel_work_queues WHERE project_key='anytour'",
                'enabled'=>"SELECT COUNT(*) FROM hotel_server_campaigns WHERE enabled=1",
                'on_hold'=>"SELECT COUNT(*) FROM hotel_server_campaigns WHERE enabled=1 AND state='hold'",
                'complete'=>"SELECT COUNT(*) FROM hotel_server_campaigns WHERE enabled=1 AND state='complete'",
                'candidates'=>"SELECT COUNT(*) FROM hotel_server_candidates",
                'reviews'=>"SELECT COUNT(*) FROM hotel_server_reviews",
                'rejected_reviews'=>"SELECT COUNT(*) FROM hotel_server_reviews WHERE approved=0",
                'accepted_stages'=>"SELECT COUNT(*) FROM hotel_server_receipts",
                'accepted_records'=>"SELECT COUNT(*) FROM hotel_server_records",
                'work_pending'=>"SELECT COUNT(*) FROM hotel_server_outbox WHERE state='pending'",
                'work_unknown'=>"SELECT COUNT(*) FROM hotel_server_outbox WHERE state='unknown'",
                'review_pending'=>"SELECT COUNT(*) FROM hotel_server_outbox WHERE state='pending' AND role='reviewer'",
                'projection_pending'=>"SELECT COUNT(*) FROM hotel_server_catalog_outbox WHERE state='pending'",
                'projection_confirmed'=>"SELECT COUNT(*) FROM hotel_server_catalog_outbox WHERE state='done'",
            ];
            $report = [];
            foreach ($counts as $label=>$sql) {
                $n = $db->query($sql)->fetchColumn();
                if (!is_numeric($n)) throw new RuntimeException();
                $report[$label] = (int)$n;
            }
            if ($report['enabled']===1) {
                $active = $db->query('SELECT state,stage_cursor,new_accepted,reserved_calls,reserved_tokens,reserved_micros,CASE WHEN LENGTH(plan_bytes)<=1048576 THEN plan_bytes END AS bounded_plan FROM hotel_server_campaigns WHERE enabled=1')->fetch(PDO::FETCH_ASSOC);
                if (!$active) throw new RuntimeException();
                $report['active'] = [
                    'state'=>in_array($active['state'],['ready','candidate','reviewed','hold','complete','disabled','unknown'],true) ? $active['state'] : 'other',
                    'cursor'=>(int)$active['stage_cursor'],'accepted_stages'=>(int)$active['new_accepted'],
                    'reserved_calls'=>(int)$active['reserved_calls'],
                    'plan'=>self::planSummary($active),
                ];
            }
            $report['accepted'] = self::compare($db,'hotel_server_records','record_bytes',$keys);
            $report['researched'] = self::compare($db,'hotel_server_candidates','candidate_bytes',$keys);
            return $base+['status'=>'available','server'=>$report];
        } catch (Throwable $ignored) {
            return $base+['status'=>'unavailable'];
        } finally {
            if ($started && $db->inTransaction()) $db->rollBack();
        }
    }

    /** The original plan does not override a narrower continuation or runtime policy. */
    private static function planSummary(array $row): ?array
    {
        $plan = json_decode((string)$row['bounded_plan'], true, 64);
        if (!is_array($plan['stages']??null) || !array_is_list($plan['stages'])) return null;
        $limits = $plan['limits']??null;
        if (!is_int($limits['deadline']??null)) return null;
        $result = ['planned_stages'=>count($plan['stages']), 'original_deadline_passed'=>time()>=$limits['deadline']];
        foreach (['calls','tokens','micros'] as $unit) {
            $max = $limits['max_'.$unit]??null;
            if (!is_int($max) || $max<0) return null;
            $result['unreserved_'.$unit] = $max-(int)$row['reserved_'.$unit];
        }
        return $result;
    }

    private static function compare(PDO $db,string $table,string $field,?array $published): array
    {
        // Only fixed private call sites supply table and field. Never read unbounded blobs.
        $size = $db->query("SELECT COUNT(*),COALESCE(SUM(LENGTH($field)),0) FROM $table")->fetch(PDO::FETCH_NUM);
        if (!$size || $size[0]>self::LIMIT || $size[1]>self::BYTE_LIMIT) return ['status'=>'limit_exceeded'];
        $st = $db->query("SELECT $field FROM $table LIMIT ".(self::LIMIT+1));
        $unique = [];
        $seen = 0;
        while ($row = $st->fetch(PDO::FETCH_NUM)) {
            if (++$seen>self::LIMIT) return ['status'=>'limit_exceeded'];
            $doc = json_decode($row[0],true,32,JSON_THROW_ON_ERROR);
            $records = $field==='record_bytes' ? [$doc] : ($doc['records']??null);
            if (!is_array($records) || !$records || !array_is_list($records)) throw new RuntimeException();
            foreach ($records as $record) {
                $scope = $record['scope']??[];
                HotelServerInputs::key($scope);
                $unique[$scope['country']."\0".$scope['hotel']] = $scope['hotel'];
            }
        }
        if ($seen!==(int)$size[0]) throw new RuntimeException();
        $index = $published === null ? null : array_fill_keys($published,true);
        $absent = $index === null ? null : count(array_filter($unique,static fn($key)=>!isset($index[$key])));
        return ['status'=>'available','distinct_country_hotel_keys'=>count($unique),'without_exact_research_key'=>$absent];
    }
}
