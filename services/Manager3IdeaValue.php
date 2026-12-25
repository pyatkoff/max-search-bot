<?php
declare(strict_types=1);

require_once __DIR__.'/ConversationRecordClock.php';
require_once __DIR__.'/InternalOwnerDialogueScope.php';
require_once __DIR__.'/ModeledConversionDealValue.php';
require_once __DIR__.'/ModeledConversionValueRegistry.php';
require_once __DIR__.'/ModeledConversionStream.php';
require_once __DIR__.'/SolAssessment.php';

/** Private ranking only. Never return the amounts or the underlying forecasts to the browser. */
final class Manager3IdeaValue
{
    /** @return array<int,int> Admitted conversation id => estimated commission in whole RUB. */
    public static function read(PDO $pdo, array $rows, array $inputs, int $now): array
    {
        if (!$rows || $pdo->inTransaction()) return [];
        $out = [];
        foreach (array_chunk($rows, 200) as $page) {
            $allowed = $messages = [];
            foreach ($page as $row) {
                $id = (int)$row['id'];
                if ($row['project_key'] !== 'anytour' || !in_array($row['channel'], ['max','telegram'], true)
                    || !in_array($row['lead_outcome'] ?? null, [null,'open'], true)
                    || !$row['latest_message_id'] || (isset($inputs[$id]) && !isset($inputs[$id]['input_id']))) continue;
                $allowed[$id] = $row;
                // Signals may admit a question immediately preceding a proven AI handoff.
                // Otherwise consider the actual tail only, never scan back for a priced turn.
                $messages[$id] = (int)($inputs[$id]['input_id'] ?? $row['latest_message_id']);
            }
            if (!$allowed) continue;
            try {
                $current = self::current($pdo, $allowed, $messages, $inputs, $now);
                $profiles = [];
                foreach ($current as $id=>$item) {
                    if ($item['excluded']) continue;
                    if ($item['profile_id'] !== null) {
                        $profiles[$id] = $item;
                        continue;
                    }
                    $value = self::fallback($inputs[$id] ?? []);
                    if ($value !== null) $out[$id] = $value;
                }
                if ($profiles) $out += self::saved($pdo, $profiles, $inputs, $now);
            } catch (PDOException $ignored) {
                // Incomplete or unavailable analytical storage is not a zero or an invitation
                // to substitute another forecast for a known profile.
            }
        }
        return $out;
    }

    private static function fallback(array $input): ?int
    {
        $sol = $input['sol'] ?? null;
        if (!is_array($sol) || !SolAssessment::valid($sol)) return null;
        return (int)round(ModeledConversionDealValue::UNKNOWN_BASE * $sol['purchase_30d_pct'] / 100);
    }

    private static function current(PDO $pdo, array $allowed, array $messages, array $inputs, int $now): array
    {
        $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $cast = $mysql ? 'CHAR' : 'TEXT';
        $clock = ConversationRecordClock::sql('s.metadata_json', $mysql);
        $owner = InternalOwnerDialogueScope::conversationSql('c');
        $marks = implode(',', array_fill(0, count($allowed), '?'));
        // Select the latest version BEFORE checking validity. Never resurrect an older
        // trip when the new profile is denied, unpriced, corrupt or not yet processed.
        $latest = "(SELECT p.id FROM modeled_conversion_profile_versions p
            WHERE p.project_key='anytour' AND p.platform=c.channel
                AND p.customer_key=CAST(c.customer_id AS $cast) AND p.conversation_id=CAST(c.id AS $cast)
            ORDER BY p.id DESC LIMIT 1) AS profile_id,
            EXISTS (SELECT 1 FROM modeled_conversion_profile_sources x WHERE x.project_key='anytour'
                AND x.source_kind='message' AND x.source_id=s.id AND x.source_status<>'present') AS excluded";
        $sql = "SELECT c.id,c.channel,c.customer_id,c.customer_channel_id,c.manager_id,c.status,c.source_id,
                s.id input_id,$clock input_at,__PROFILE__,
                (SELECT t.id FROM messages t WHERE t.conversation_id=c.id ORDER BY t.id DESC LIMIT 1) latest_message_id
            FROM conversations c JOIN messages s ON s.conversation_id=c.id AND s.channel=c.channel
            WHERE c.id IN ($marks) AND s.id IN ($marks) AND c.project_key='anytour' AND c.is_test=0
                AND c.closed_at IS NULL AND (c.lead_outcome IS NULL OR c.lead_outcome='open') AND NOT $owner
                AND s.direction='inbound' AND s.sender_type='customer'
                AND NOT EXISTS (SELECT 1 FROM messages n WHERE n.conversation_id=c.id AND n.id>s.id AND n.direction='inbound')";
        $params = [...array_keys($allowed), ...array_values($messages)];
        try {
            $q = $pdo->prepare(str_replace('__PROFILE__', $latest, $sql));
            $q->execute($params);
        } catch (PDOException $e) {
            if (!(($e->getCode() === '42S02' || str_contains($e->getMessage(), 'no such table:'))
                && str_contains($e->getMessage(), 'modeled_conversion_profile_versions'))) throw $e;
            $q = $pdo->prepare(str_replace('__PROFILE__', 'NULL AS profile_id,0 AS excluded', $sql));
            $q->execute($params);
        }
        $current = [];
        while ($item = $q->fetch(PDO::FETCH_ASSOC)) {
            $id = (int)$item['id'];
            $row = $allowed[$id] ?? null;
            if (!$row || $messages[$id] !== (int)$item['input_id']) continue;
            foreach (['channel','customer_id','customer_channel_id','manager_id','status','source_id','latest_message_id'] as $field) {
                if ((string)$item[$field] !== (string)$row[$field]) continue 2;
            }
            $at = (int)$item['input_at'];
            if ($at > $now || $at <= $now - ModeledConversionSemanticPrediction::HORIZON_SECONDS
                || (isset($inputs[$id]) && ($inputs[$id]['input_at'] ?? null) !== $at)) continue;
            $current[$id] = $item;
        }
        return $current;
    }

    private static function saved(PDO $pdo, array $profiles, array $inputs, int $now): array
    {
        $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        if (!$mysql) new ModeledConversionStream($pdo); // Registers the SQLite equivalent of SHA2.
        $hash = ModeledConversionStream::payloadHashSql($mysql, 'message');
        $marks = implode(',', array_fill(0, count($profiles), '?'));
        $profile = "CASE WHEN LENGTH(p.profile_json)<=131072 AND JSON_VALID(p.profile_json) THEN p.profile_json ELSE '{}' END";
        $snapshot = "CASE WHEN JSON_VALID(j.snapshot_json) THEN j.snapshot_json ELSE '{}' END";
        $scalar = static function(string $doc, string $path) use ($mysql): string {
            $value = "JSON_EXTRACT($doc,'$.$path')";
            return $mysql ? "JSON_UNQUOTE($value)" : $value;
        };
        // The global journal cursor alone cannot prove this message was admitted.
        $evidence = "JSON_EXTRACT($profile,'$.profile.observation_input.evidence')";
        $admitted = $mysql
            ? "JSON_CONTAINS($evidence,JSON_OBJECT('id',CONCAT('message:journal:',j.id),'kind','customer_message'))"
            : "EXISTS (SELECT 1 FROM json_each($profile,'$.profile.observation_input.evidence') e
                WHERE CASE WHEN e.type='object' THEN json_extract(e.value,'$.id')='message:journal:'||j.id
                    AND json_extract(e.value,'$.kind')='customer_message' ELSE 0 END)";
        $q = $pdo->prepare("SELECT p.id,p.platform,p.customer_key,p.conversation_id,p.journal_cursor,p.observed_at_unix,
                s.id input_id,x.journal_id,j.observed_at_unix available_at,".$scalar($snapshot,'source_created_at_unix')." input_at,
                ".$scalar($profile,'profile.prediction_at')." predicted_at,
                JSON_EXTRACT($profile,'$.subject') subject_json,
                JSON_EXTRACT($profile,'$.semantic_prediction') semantic_json,
                JSON_EXTRACT($profile,'$.deal_value_prediction') money_json
            FROM modeled_conversion_profile_versions p
            JOIN messages s ON s.conversation_id=p.conversation_id AND s.channel=p.platform
            LEFT JOIN modeled_conversion_profile_sources x ON x.project_key=p.project_key
                AND x.source_kind='message' AND x.source_id=s.id
            LEFT JOIN modeled_conversion_stream_versions j ON j.id=x.journal_id AND j.project_key=x.project_key
                AND j.source_kind=x.source_kind AND j.source_id=x.source_id
            WHERE p.id IN ($marks) AND s.id IN ($marks) AND p.project_key='anytour'
                AND ".$scalar($profile,'access_status')."='allowed'
                AND (x.source_id IS NULL OR (x.source_status='present' AND x.platform=p.platform
                AND x.customer_key=p.customer_key AND x.conversation_id=p.conversation_id AND x.journal_id<=p.journal_cursor
                AND NOT EXISTS (SELECT 1 FROM modeled_conversion_stream_versions v WHERE v.project_key=j.project_key
                    AND v.source_kind=j.source_kind AND v.source_id=j.source_id AND v.version_no>j.version_no)
                AND ".$scalar($snapshot,'source_status')."='present' AND ".$scalar($snapshot,'payload_status')."='copied'
                AND ".$scalar($snapshot,'source_kind')."='message' AND ".$scalar($snapshot,'source_id')."=s.id
                AND ".$scalar($snapshot,'project_key')."=p.project_key AND ".$scalar($snapshot,'platform')."=p.platform
                AND ".$scalar($snapshot,'customer_key')."=p.customer_key AND ".$scalar($snapshot,'conversation_id')."=p.conversation_id
                AND ".$scalar($snapshot,'payload_sha256')."=$hash AND $admitted))");
        $q->execute([...array_column($profiles,'profile_id'), ...array_column($profiles,'input_id')]);
        $out = [];
        while ($row = $q->fetch(PDO::FETCH_ASSOC)) {
            $id = (int)$row['conversation_id'];
            $item = $profiles[$id] ?? null;
            if (!$item || (string)$item['profile_id'] !== (string)$row['id'] || (string)$item['input_id'] !== (string)$row['input_id']) continue;
            $subject = ['project_key'=>'anytour','platform'=>$item['channel'],'customer_key'=>(string)$item['customer_id'],
                'conversation_id'=>(string)$id];
            $packet = ['subject'=>json_decode((string)$row['subject_json'],true,16),'access_status'=>'allowed',
                'profile'=>['prediction_at'=>$row['predicted_at']],
                'semantic_prediction'=>json_decode((string)$row['semantic_json'],true,32),
                'deal_value_prediction'=>json_decode((string)$row['money_json'],true,32)];
            $checked = ModeledConversionValueRegistry::predictionFields($packet);
            $prediction = $checked['semantic_prediction']['value'];
            if ($checked['prediction_subject'] !== $subject || ($prediction['status'] ?? null) !== 'predicted'
                || $prediction['journal_cursor'] !== (string)$row['journal_cursor']
                || strtotime($prediction['profile_prediction_at']) !== (int)$row['observed_at_unix']
                || strtotime($prediction['frozen_at']) > $now) continue;
            if ($row['journal_id'] === null) {
                // A new question can reach Sol before the next analytical tick. Only
                // the fresh Sol input qualifies, never the older price or probability.
                if (strtotime($prediction['frozen_at']) < (int)$item['input_at']) {
                    $value = self::fallback($inputs[$id] ?? []);
                    if ($value !== null) $out[$id] = $value;
                }
                continue;
            }
            if ((int)$item['input_at'] !== (int)$row['input_at'] || (int)$row['available_at'] < (int)$item['input_at']
                || strtotime($prediction['input_cutoff_at']) < (int)$row['available_at']
                || strtotime($prediction['horizon_end_at']) <= $now) continue;
            $money = ModeledConversionDealValue::saved($packet);
            if (($money['status'] ?? null) === 'estimated' && !$money['payment_hold_observed']
                && is_int($money['value_rub'])) $out[$id] = $money['value_rub'];
        }
        return $out;
    }
}
