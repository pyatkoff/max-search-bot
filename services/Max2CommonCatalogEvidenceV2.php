<?php
declare(strict_types=1);
require_once __DIR__.'/Max2CommonFrameV2.php';
require_once __DIR__.'/Max2ValueLookupProtocolV2.php';

/** Read only the independent authenticated catalog journal, never a placeholder post. */
final class Max2CommonCatalogEvidenceV2
{
    /** No filtering by hotel or tag: a second, organic or incomplete entry must not disappear. */
    public static function read(PDO $db, string $conversation, string $actor, string $channel, int $from, int $until): array
    {
        $q=$db->prepare('SELECT /*+ MAX_EXECUTION_TIME(250) */ id,conversation_id,customer_channel_id,external_user_id,'
            .'offer_id,click_digest,entry_key,created_at FROM max2_catalog_entries '
            .'WHERE conversation_id=? AND created_at>=? AND created_at<=? ORDER BY created_at,id LIMIT 2');
        $q->execute([$conversation,gmdate('Y-m-d H:i:s',$from),gmdate('Y-m-d H:i:s',$until)]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC); $q->closeCursor();
        if (!$rows) return [];
        $held=['count'=>count($rows),'entry'=>null];
        if (count($rows)!==1) return $held;
        $r=$rows[0];
        $dt=DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',(string)$r['created_at'],new DateTimeZone('UTC'));
        if (!$dt || $dt->format('Y-m-d H:i:s')!==$r['created_at'] || $dt->getTimestamp()<$from || $dt->getTimestamp()>$until
            || (string)$r['conversation_id']!==$conversation || $r['external_user_id']!==$actor
            || (string)$r['customer_channel_id']!==$channel || !Max2CommonFrameV2::id((string)$r['id'])
            || !Max2ValueLookupProtocolV2::catalogOffer($r['offer_id'])
            || !Max2ValueLookupProtocolV2::hash($r['entry_key']) || !Max2ValueLookupProtocolV2::hash($r['click_digest'])) return $held;
        return ['count'=>1,'entry'=>['entry_kind'=>'hotel_catalog','catalog_entry_id'=>(string)$r['id'],
            'catalog_entry_key'=>$r['entry_key'],'catalog_created_at'=>$dt->getTimestamp(),
            'click_digest'=>$r['click_digest'],'offer_id'=>$r['offer_id']]];
    }

    /** Verify the frozen scope again. A new start after the observed message is not its source. */
    public static function matches(PDO $db, array $entry, array $subject, string $actor, string $channel,
        int $from, int $observed, int $inquiry): bool
    {
        $conversation=$subject['conversation_id'];
        $fresh=self::read($db,$conversation,$actor,$channel,$from,$observed);
        if (!isset($fresh['entry']) || !is_int($entry['catalog_created_at']??null)
            || $entry['catalog_created_at']>$inquiry
            || Max2CommonFrameV2::canonical($entry)!==Max2CommonFrameV2::canonical($fresh['entry'])) return false;
        $q=$db->prepare('SELECT /*+ MAX_EXECUTION_TIME(250) */ id FROM post_entries '
            .'WHERE conversation_id=? AND created_at>=? AND created_at<=? LIMIT 1');
        $q->execute([$conversation,gmdate('Y-m-d H:i:s',$from),gmdate('Y-m-d H:i:s',$observed)]);
        $found=$q->fetchColumn(); $q->closeCursor();
        return $found===false;
    }
}
