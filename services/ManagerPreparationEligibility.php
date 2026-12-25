<?php

declare(strict_types=1);
require_once __DIR__.'/ManagerPreparationPolicy.php';
require_once __DIR__.'/ConversationRecordClock.php';

/** Automatic preparation policy only. Manual AI retains its canonical scope. */
final class ManagerPreparationEligibility
{
    public const WINDOW_SECONDS = 72 * 3600;

    public static function customerSql(string $alias, string $driver): string
    {
        $json="CASE WHEN JSON_VALID({$alias}.metadata_json) THEN {$alias}.metadata_json ELSE '{}' END";
        $type=$driver==='mysql'?"JSON_UNQUOTE(JSON_EXTRACT({$json},'$.type'))":"JSON_EXTRACT({$json},'$.type')";
        $bot=$driver==='mysql'?"JSON_UNQUOTE(JSON_EXTRACT({$json},'$.is_bot')) = 'true'":"JSON_TYPE({$json},'$.is_bot') = 'true'";
        // No text-presence test: voice, photos and files remain real input.
        return "{$alias}.direction='inbound' AND {$alias}.sender_type='customer' AND NOT COALESCE(($bot),0)
            AND COALESCE({$type},'message') NOT IN ('callback','start','bot_started','spam')";
    }

    public static function latestSql(string $conversation, string $driver): string
    {
        return '(SELECT MAX(input_candidate.id) FROM messages input_candidate WHERE input_candidate.conversation_id='.$conversation.' AND '.self::customerSql('input_candidate',$driver).')';
    }

    /** Two UTC parameters: earliest source message, capture time. */
    public static function sql(string $conversation, string $driver): string
    {
        return 'EXISTS (SELECT 1 FROM messages fresh_input WHERE fresh_input.id='.self::latestSql($conversation,$driver)
            .' AND '.self::currentSql('fresh_input',$conversation,$driver).')';
    }

    /** Reuse an already-joined latest input instead of resolving it twice. */
    public static function currentSql(string $message,string $conversation,string $driver): string
    {
        $mysql=$driver==='mysql';
        // Qualify the column for the joined reads while keeping the shared clock validator intact.
        $clock=str_replace('metadata_json',$message.'.metadata_json',ConversationRecordClock::sql('metadata_json',$mysql));
        $utc=$mysql
            ? "DATE_ADD(CAST('1970-01-01 00:00:00' AS DATETIME), INTERVAL ($clock) SECOND)"
            : "datetime($clock,'unixepoch')";
        // New rows carry an explicit clock. Keep the existing predicate for legacy rows.
        return "COALESCE($utc,{$message}.created_at) BETWEEN ? AND ? AND ".self::unansweredSql($message,$conversation);
    }

    private static function unansweredSql(string $message,string $conversation): string
    {
        return "{$message}.id>COALESCE((SELECT MAX(human_reply.id) FROM messages human_reply WHERE human_reply.conversation_id={$conversation} AND human_reply.direction='outbound' AND human_reply.sender_type='manager'),0)";
    }

    public static function window(?string $now=null): array
    {
        $now=$now??gmdate('Y-m-d H:i:s');
        $date=DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$now,new DateTimeZone('UTC'));
        if(!$date||$date->format('Y-m-d H:i:s')!==$now)throw new RuntimeException('invalid_preparation_time');
        return [gmdate('Y-m-d H:i:s',$date->getTimestamp()-self::WINDOW_SECONDS),$now];
    }

    /** One source row, not a full conversation/photo/knowledge snapshot. */
    public static function input(PDO $pdo,int $cid,?string $now=null): ?string
    {
        return self::source($pdo,$cid,$now)['revision'] ?? null;
    }

    /** Source identity is distinct from the last transcript event. */
    public static function source(PDO $pdo,int $cid,?string $now=null): ?array
    {
        return self::latestInput($pdo,$cid,self::window($now));
    }

    /** A saved Ghost is bound to the unanswered input. The collection window only limits new work. */
    public static function ghostSource(PDO $pdo,int $cid): ?array
    {
        return self::latestInput($pdo,$cid,null);
    }

    private static function latestInput(PDO $pdo,int $cid,?array $window): ?array
    {
        $driver=(string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $condition=$window===null
            ? self::unansweredSql('mi','mi.conversation_id')
            : self::currentSql('mi','mi.conversation_id',$driver);
        $q=$pdo->prepare('SELECT mi.id,mi.text,mi.created_at,mi.channel,mi.metadata_json FROM messages mi WHERE mi.conversation_id=? AND mi.id='
            .self::latestSql('mi.conversation_id',$driver).' AND '.$condition);
        $q->execute(array_merge([$cid],$window??[]));
        $row=$q->fetch(PDO::FETCH_ASSOC);
        if(!$row)return null;
        return ['id'=>(int)$row['id'],'recorded_at'=>ConversationRecordClock::read($row['metadata_json']),
            'revision'=>self::inputRevision($row)];
    }

    /** Preserve the exact field order and bytes for both single and batched reads. */
    public static function inputRevision(array $row): string
    {
        $input=['id'=>(int)$row['id'],'text'=>$row['text'],'created_at'=>$row['created_at'],
            'channel'=>$row['channel'],'metadata_json'=>$row['metadata_json']];
        return hash('sha256',json_encode(['prepared_customer_input_v1',$input],JSON_THROW_ON_ERROR));
    }

    /** Completed input stays handled after TTL or reference/instruction changes. */
    public static function handled(PDO $pdo,int $cid,int $actor,string $project,string $input,bool $pending=false): ?string
    {
        $policy=ManagerPreparationPolicy::effective($pdo,$actor,$cid,$project);
        if(!$policy['allowed'])return null;
        $q=$pdo->prepare("SELECT job_id,status,proposal_json,proposal_sha256 FROM manager_prepared_replies WHERE conversation_id=? AND manager_id=? AND project_key=? AND purpose='background' AND customer_input_revision=? AND (status='ready'"
            .($pending?" OR (status='pending' AND expires_at>?)":'').') AND (preparation_policy_revision=? OR (preparation_policy_revision IS NULL AND ? IS NULL)) ORDER BY created_at DESC,job_id DESC LIMIT 1');
        $args=[$cid,$actor,$project,$input];if($pending)$args[]=gmdate('Y-m-d H:i:s');
        array_push($args,$policy['binding'],$policy['binding']);
        $q->execute($args);$row=$q->fetch(PDO::FETCH_ASSOC);if(!$row)return null;
        if($row['status']==='ready'&&(!is_string($row['proposal_json'])||!is_string($row['proposal_sha256'])
            ||!hash_equals($row['proposal_sha256'],hash('sha256',$row['proposal_json']))))return null;
        return $row['job_id'];
    }
}
