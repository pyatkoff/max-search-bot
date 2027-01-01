<?php
declare(strict_types=1);

/**
 * In-memory Search source for the private MAX2 comparison. CLI only.
 * Pipe the return value straight to the feature tokenizer. Never persist or log it.
 * Only 'binding' proves a saved tracker-to-inquiry link. Actor overlap alone does not.
 */
final class SearchRead
{
    private const ROOT = '/var/www/anytoour/data/www/app.anytoour.ru';
    private const HISTORY = 2592000;
    private const GOALS = ['payment_self_report','manager_payment_ack','payment_cancellation',
        'booking_cancellation','refund_report','purchased_elsewhere'];

    public static function collect(int $from,int $until,string $salt):array
    {
        if (PHP_SAPI!=='cli') throw new RuntimeException('SHADOW_CLI_REQUIRED');
        $root=self::ROOT;
        require_once $root.'/config.php';
        foreach (['ProjectAccessService','InternalOwnerDialogueScope','ConversationRecordClock',
                  'ManagerAiTextRedactor','ArchiveResearchSemanticExtractor'] as $name)
            require_once $root.'/services/'.$name.'.php';
        if (ProjectConfig::projectId()!=='anytour'||!defined('METRIKA_COUNTER_ID')
            ||(string)METRIKA_COUNTER_ID!=='98615635') throw new RuntimeException('SEARCH_PROJECT');
        ProjectAccessService::initializeReadOnly();
        $reader=$root.'/services/ManagerSentSelectionSnapshot.php';
        if (is_file($reader)&&!is_link($reader)) require_once $reader;
        return self::read(ConversationDb::connection(),$from,$until,$salt);
    }

    private static function query(PDO $pdo,string $sql,array $args): PDOStatement
    {
        $q=$pdo->prepare('SELECT /*+ MAX_EXECUTION_TIME(2000) */ '.$sql);
        $q->execute($args);
        return $q;
    }

    public static function read(PDO $pdo,int $from,int $until,string $salt):array
    {
        if (strlen($salt)!==32||$from<946684800||$until<=$from||$until-$from>63*86400
            ||$until>time()+60||$pdo->inTransaction()) throw new RuntimeException('SEARCH_INPUT');
        $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
        if ($mysql) {
            $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
        } elseif ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite') {
            $pdo->exec('PRAGMA query_only=ON');
        } else throw new RuntimeException('SEARCH_DRIVER');
        $pdo->beginTransaction();
        try {
            [$rows,$d]=self::snapshot($pdo,$mysql,$from-self::HISTORY,$until,$salt);
        } finally {
            if (!$pdo->inTransaction()||!$pdo->rollBack()) throw new RuntimeException('SEARCH_ROLLBACK');
        }
        $d['read_only_transaction_rolled_back']=true;
        foreach ($rows as &$row) {
            usort($row['messages'],static fn($a,$b)=>$a['at']<=>$b['at']);
            $row['outcomes']=self::outcomes($row['messages'],$until);
            $d['outcomes']+=count($row['outcomes']);
            if ($row['binding']!==null) ++$d['bindings'];
            if (!$row['complete']) ++$d['incomplete_dialogues'];
        }
        unset($row);
        $d['dialogues']=count($rows);
        return ['rows'=>array_values($rows),'diagnostics'=>$d];
    }

    private static function receipts(PDO $pdo,array $ids,array &$rows,int $lower,int $until,string $salt,int $start): void
    {
        $slots=implode(',',array_fill(0,count($ids),'?'));
        $q=self::query($pdo,"p.id,p.conversation_id,p.publication_id,p.availability_reason
            FROM post_entries p WHERE p.conversation_id IN ($slots) ORDER BY p.conversation_id,p.id LIMIT 5001",$ids);
        $n=0;$posts=[];
        while ($r=$q->fetch(PDO::FETCH_ASSOC)) {
            if (++$n>5000||hrtime(true)-$start>25000000000) throw new RuntimeException('SEARCH_ENTRY_LIMIT');
            $id=(string)$r['conversation_id'];
            ++$rows[$id]['post_count'];
            if ($r['availability_reason']!=='' || !preg_match('/\A[1-9][0-9]{0,19}\z/D',(string)$r['publication_id'])) continue;
            $posts[$id]['max2-entry:'.$r['id']]=(string)$r['publication_id'];
        }
        $q->closeCursor();
        $q=self::query($pdo,"conversation_id,actor_id,payload_json FROM conversation_events
            WHERE conversation_id IN ($slots) AND event_type='max2_hotel_entry_observed' AND actor_type='system'
            ORDER BY conversation_id,id LIMIT 5001",$ids);
        $n=0;
        while ($r=$q->fetch(PDO::FETCH_ASSOC)) {
            if (++$n>5000||hrtime(true)-$start>25000000000) throw new RuntimeException('SEARCH_RECEIPT_LIMIT');
            $id=(string)$r['conversation_id'];
            $post=$posts[$id][$r['actor_id']]??null;
            if ($post===null||!is_string($r['payload_json'])||strlen($r['payload_json'])>512) continue;
            $e=json_decode($r['payload_json'],true,8);
            $at=ConversationRecordClock::read($r['payload_json']);
            if (!$at||$at<$lower||$at>=$until||($e['version']??0)!==1||!is_string($e['tag_sha256']??null)
                ||!preg_match('/\A[a-f0-9]{64}\z/D',$e['tag_sha256'])) continue;
            $rows[$id]['hotel_receipts'][]=['link_v1'=>hash_hmac('sha256','hotel_link:'.$e['tag_sha256'],$salt),
                'post'=>$post,'at'=>$at];
        }
        $q->closeCursor();
        // Join two receipts by their stored subscription event. No actor-only fallback.
        $q=self::query($pdo,"r.conversation_id,r.actor_id,r.payload_json,s.id AS sub_id,s.actor_id AS sub_actor,s.payload_json AS sub_payload
            FROM conversation_events r INNER JOIN conversation_events s
            ON s.conversation_id=r.conversation_id AND s.event_type='channel_subscription_observed' AND s.actor_type='system'
            WHERE r.conversation_id IN ($slots) AND r.event_type='channel_retention_30m_observed' AND r.actor_type='system'
            ORDER BY r.conversation_id,r.id,s.id LIMIT 2001",$ids);
        $n=0;
        while ($r=$q->fetch(PDO::FETCH_ASSOC)) {
            if (++$n>2000||hrtime(true)-$start>25000000000) throw new RuntimeException('SEARCH_MEMBERSHIP_LIMIT');
            if (!preg_match('/\Amax-retention:([1-9][0-9]{0,19}):retained:([1-9][0-9]{0,19})\z/D',(string)$r['actor_id'],$m)
                || $r['sub_actor']!=='max-membership:'.$m[1]) continue;
            $id=(string)$r['conversation_id'];
            $e=json_decode((string)$r['payload_json'],true,16);
            $s=json_decode((string)$r['sub_payload'],true,16);
            $rSeen=ConversationRecordClock::read($r['payload_json']);
            $sSeen=ConversationRecordClock::read($r['sub_payload']);
            if (!$rSeen||!$sSeen||max($rSeen,$sSeen)>=$until||($e['state']??null)!=='retained'
                ||($s['state']??null)!=='subscribed'||($e['minimum_age_seconds']??0)!==1800
                ||($e['subscription_event_id']??null)!==(string)$r['sub_id']) continue;
            foreach ([$s,$e] as $v) {
                if (($v['version']??0)!==1||($v['source']??null)!=='max_membership_history'
                    ||($v['origin']??null)!=='existing_membership_producer'
                    ||($v['identity_scope']??null)!=='same_chat_and_source'||!is_int($v['occurred_at_unix']??null)) continue 2;
            }
            $sub=$s['occurred_at_unix'];$check=$e['occurred_at_unix'];
            if ($sub<$lower||$sub>$sSeen||$check>$rSeen||$check<$sub+1800) continue;
            $rows[$id]['retention_receipts'][]=['member'=>hash_hmac('sha256','member:'.$m[1],$salt),
                'check'=>hash_hmac('sha256','retention:'.$m[2],$salt),'sub_at'=>$sub,'at'=>$check,'seen'=>max($sSeen,$rSeen)];
        }
        $q->closeCursor();
    }


    /**
     * Search cannot know the MAX2 ClientID/YCLID. Limit price reads to complete
     * inquiry prefixes that can still qualify at the local last-touch join.
     * A window is a coverage marker only, never a tracker binding or a payment.
     * Originals in $lookups stay in memory and die with this transaction.
     */
    private static function priceEvidence(PDO $pdo,int $id,array &$row,array $lookups,int $from,int $until,int $start,array &$d):void
    {
        if (!$row['complete'] || !$row['messages']) return;
        $messages=$row['messages'];
        $times=array_column($messages,'at');
        asort($times,SORT_NUMERIC);
        $origin=$previous=null;
        $windows=[];
        foreach ($times as $idx=>$time) {
            // Same ordinary-message clock and 30-day silence as pair._episodes.
            if ($previous===null || $time-$previous>=self::HISTORY) $origin=$time;
            $previous=$time;
            if ($origin>$from && $time<=$origin+48*3600 && $messages[$idx]['role']==='customer')
                $windows[$origin]=true;
        }
        if (!$windows) return;
        ++$d['eligible_dialogues'];
        $seq=0;
        foreach ($windows as $origin=>$_) {
            ++$d['eligible_windows'];
            self::priceWindow($pdo,$id,$row,$lookups,$times,$origin,$until,$start,$d,$seq);
            $row['price_windows'][]=$origin;
        }
    }

    /** First unmet prerequisite in a saved, non-comparable list. */
    private static function orderChecks(array $events, array $checks): array
    {
        $bySeq=[];
        foreach ($checks as $check) {
            if (isset($bySeq[$check[0]])) throw new RuntimeException('Duplicate check');
            $bySeq[$check[0]]=$check;
        }
        $out=[];
        foreach ($events as $event) {
            if ($event['kind']!=='selection') continue;
            $seq=$event['seq'];
            if (!isset($bySeq[$seq])) throw new RuntimeException('Missing check');
            $out[]=$bySeq[$seq];
            unset($bySeq[$seq]);
        }
        if ($bySeq) throw new RuntimeException('Unmatched checks');
        return $out;
    }

    private static function incompleteReason(array $offers):int
    {
        $cities=[]; $parties=[];
        foreach ($offers as $offer) {
            if (!isset($offer['amount'])) return 11;
            if (isset($offer['adults'],$offer['children'])) $parties[]=[$offer['adults'],$offer['children']];
            if (isset($offer['departure'])) $cities[]=mb_strtolower($offer['departure']);
        }
        if (count($parties)!==count($offers)) return 12;
        if (count($cities)!==count($offers)) return 13;
        foreach ($parties as $party) if ($party!==$parties[0]) return 14;
        if (count(array_unique($cities))>1) return 15;
        return 16;
    }

    private static function priceWindow(PDO $pdo,int $id,array &$row,array $lookups,array $times,
        int $origin,int $until,int $start,array &$d,int &$seq):void
    {
        $messages=$row['messages'];
        $end=min($until,$origin+48*3600+1);
        // A revised link is at most a reset at revision time. Its text must
        // never invalidate a quote that was active before that revision.
        $sameSecond=[];
        $known=[];
        foreach ($times as $idx=>$s) {
            if ($s<$origin || $s>=$end) continue;
            $when=max($s,$messages[$idx]['edited_at']??0);
            if ($when>=$end) continue;
            $known[$idx]=$when;
            if (isset($lookups[$idx])) $sameSecond[$when]=1+($sameSecond[$when]??0);
        }
        asort($known,SORT_NUMERIC);
        $active=null;
        foreach ($known as $idx=>$at) {
            $m=$messages[$idx];
            $edit=$m['edited_at'];
            if (hrtime(true)-$start>25000000000) throw new RuntimeException('SEARCH_READ_LIMIT');
            if ($m['role']==='manager') {
                if (isset($lookups[$idx])) {
                    // A fresh link supersedes the old one even on a failed capture.
                    // Never load a URL or treat today's page as a historical price.
                    ++$seq;
                    ++$d['links'];
                    $active=null;
                    $sent=$at;
                    $check=10; // Fallback for an older installed reader.
                    $bare=0;
                    $snapshot=null;
                    $totals=[];
                    if ($edit===null && $sameSecond[$sent]===1 && $d['reader_available']) {
                        if (++$d['lookups']>2000) throw new RuntimeException('SEARCH_REPLY_PRICE_LIMIT');
                        [$mid,$stored]=$lookups[$idx];
                        $snapshot=ManagerSentSelectionSnapshot::forMessage($pdo,$id,$mid,$stored,$sent,$end-1);
                        if ($snapshot===null) {
                            // Classify only an already admitted selection, inside the same read-only
                            // snapshot. Return no additional message, URL, time, price or identifier.
                            try {
                                if (!ManagerSentSelectionPage::eligible($stored)) {
                                    $check=3;
                                } else {
                                    $probe=self::query($pdo,"ss.observed_at_unix
                                        FROM manager_sent_selection_snapshots ss
                                        JOIN messages m ON m.id=ss.message_id
                                        JOIN conversations c ON c.id=m.conversation_id
                                        WHERE m.id=? AND c.id=? AND c.project_key='anytour' AND c.is_test=0
                                        AND c.channel IN ('max','telegram') AND m.channel=c.channel
                                        AND m.direction='outbound' AND m.sender_type='manager'
                                        AND NOT ".InternalOwnerDialogueScope::conversationSql('c')." LIMIT 1",[$mid,$id]);
                                    $seen=$probe->fetchColumn();
                                    $probe->closeCursor();
                                    if ($seen===false) $check=4;
                                    elseif (is_numeric($seen) && ((int)$seen<$sent || (int)$seen>=$end || (int)$seen-$sent>60)) $check=7;
                                }
                            } catch (Throwable $unavailable) {
                                $check=9;
                            }
                        }
                    }
                    $observed=$snapshot['observed_at_unix']??null;
                    if ($observed===null || !is_int($observed) || $observed<$sent
                        || $observed-$sent>60 || $observed>=$end) {
                        ++$d['missing'];
                        if ($edit!==null || $sameSecond[$sent]!==1) ++$d['ambiguous_or_edited'];
                        elseif (!$d['reader_available']) ++$d['reader_unavailable'];
                        else ++$d['no_valid_snapshot'];
                        if ($edit!==null || $sameSecond[$sent]!==1) $check=1;
                        elseif (!$d['reader_available']) $check=2;
                        elseif (!is_int($check) || $check<3 || $check>10) $check=10;
                        $observed=$sent;
                    } else {
                        ++$d['snapshots'];
                        $totals=ManagerSentSelectionSnapshot::comparableTotals($snapshot);
                        $valid=$totals && array_is_list($totals) && count($totals)<=12
                            && count($totals)===count($snapshot['offers']);
                        foreach ($totals as $k=>$price) {
                            if (!is_int($price) || $price<10000 || $price>10000000
                                || ($snapshot['offers'][$k]['amount']??null)!==$price) $valid=false;
                        }
                        if (!$valid) {
                            ++$d['not_comparable'];
                            $totals=[];
                            $check=self::incompleteReason($snapshot['offers']);
                            foreach ($snapshot['offers'] as $o) {
                                if (is_int($o['display_rub']??null) && !isset($o['amount'])) { ++$d['display_only']; ++$bare; }
                            }
                        } else {
                            $check=0;
                            ++$d['priced'];
                            $active=$snapshot;
                        }
                    }
                    // Diagnostic sidecar only. No forecast, timestamp or price changes.
                    $row['selection_checks'][]=[$seq,$check,$bare];
                    $row['price_events'][]=['kind'=>'selection','at'=>$observed,'seq'=>$seq,'prices'=>$totals,'sent'=>$sent];
                }
                // Omit edited texts: at most the current revision is present.
                if ($edit===null && $d['text_reader_available'] && preg_match('~₽|руб|RUB|р\.~iu',$m['text'])) {
                    // The parser redacts its input. Passing an already redacted
                    // link loses the flag needed to verify the details footer.
                    $items=ManagerSentSelectionSnapshot::textPackages($lookups[$idx][1]??$m['text']);
                    if (!$items) continue;
                    if (!isset($lookups[$idx])) $active=null;
                    if (count($items)>12) continue;
                    $offers=[];
                    foreach ($items as $o) {
                        $price=$o['amount']??null;
                        if (!is_int($price)||$price<30000||$price>3000000) continue 2;
                        $offers[]=[$price,2];
                    }
                    $row['quotes'][]=[$at,$offers];
                    ++$d['text_quotes'];
                }
                continue;
            }
            if ($active===null || $edit!==null || isset($sameSecond[$at])
                || $at<=$observed || $at-$sent>86400) continue;
            $value=ManagerSentSelectionSnapshot::chosenTotal($active,$m['text'],$at);
            if ($value!==null && in_array($value,$totals,true)) {
                $row['price_events'][]=['kind'=>'choice','at'=>$at,'seq'=>$seq,'price'=>$value,'sent'=>$sent];
                ++$d['choices'];
            }
        }
        usort($row['price_events'],static fn($a,$b)=>[$a['at'],$a['seq']]<=>[$b['at'],$b['seq']]);
        if (isset($row['selection_checks'])) {
            $row['selection_checks']=self::orderChecks($row['price_events'],$row['selection_checks']);
        }
    }

    private static function snapshot(PDO $pdo,bool $mysql,int $lower,int $until,string $salt):array
    {
        $start=hrtime(true);
        $d=['scanned_messages'=>0,'message_count'=>0,'bad_scope'=>0,'unavailable'=>0,
            'incomplete_dialogues'=>0,'bindings'=>0,'outcomes'=>0,
            'outcome_rule_revision'=>ArchiveResearchSemanticExtractor::RULE_REVISION];
        $d['pricing']=['reader_available'=>class_exists('ManagerSentSelectionSnapshot',false)
            && is_callable(['ManagerSentSelectionSnapshot','forMessage'])
            && is_callable(['ManagerSentSelectionSnapshot','chosenTotal'])
            && is_callable(['ManagerSentSelectionSnapshot','comparableTotals'])
            && is_callable(['ManagerSentSelectionSnapshot','textPackages']),
            'selection_check_version'=>1,'scope_version'=>2,'eligible_windows'=>0,'ambiguous_or_edited'=>0,
            'reader_unavailable'=>0,'no_valid_snapshot'=>0,
            'eligible_dialogues'=>0,'links'=>0,'lookups'=>0,'missing'=>0,'snapshots'=>0,
            'priced'=>0,'not_comparable'=>0,'display_only'=>0,'choices'=>0,'text_quotes'=>0];
        $d['pricing']['text_reader_available']=$d['pricing']['reader_available'];
        if ($d['pricing']['reader_available']) {
            // Deploying the PHP reader alone is insufficient. Verify SELECT
            // access and the exact migration columns without reading any row.
            try {
                self::query($pdo,'message_id,source_sha256,observed_at_unix,snapshot_json,snapshot_sha256 '
                    .'FROM manager_sent_selection_snapshots WHERE 1=0 LIMIT 0',[])->closeCursor();
            } catch (PDOException $missing) {
                $d['pricing']['reader_available']=false;
            }
        }
        // Bare DATETIMEs only restrict the indexed candidate scan with a 24h safety margin.
        // Eligibility and model timing use the stored server-recording Unix timestamp.
        $dt=$mysql?'FROM_UNIXTIME(?)':"datetime(?,'unixepoch')";
        $len=$mysql?'OCTET_LENGTH':'LENGTH';
        $roles="((m.direction='inbound' AND m.sender_type='customer') OR (m.direction='outbound' AND m.sender_type='manager'))";
        $q=self::query($pdo,"DISTINCT c.id,c.customer_id,cc.external_user_id,c.external_chat_id,cc.external_chat_id AS channel_chat
            FROM messages m JOIN conversations c ON c.id=m.conversation_id AND c.channel=m.channel
            JOIN customer_channels cc ON cc.id=c.customer_channel_id AND cc.customer_id=c.customer_id
              AND cc.channel=c.channel AND cc.project_key=c.project_key
            WHERE m.created_at >= $dt AND m.created_at < $dt AND c.project_key='anytour'
              AND c.channel='max' AND c.is_test=0 AND $roles AND NOT ".InternalOwnerDialogueScope::conversationSql('c')
            .' ORDER BY c.id LIMIT 12001',[$lower-86400,$until+86400]);
        $rows=[];$scope=[];
        while ($r=$q->fetch(PDO::FETCH_ASSOC)) {
            if (count($scope)>=12000) throw new RuntimeException('SEARCH_SCOPE_LIMIT');
            $actor=(string)$r['external_user_id'];$id=(string)$r['id'];
            if (preg_match('/\A[1-9][0-9]{0,19}\z/D',$actor)!==1) {++$d['bad_scope'];continue;}
            $safe=$r['external_chat_id']==='-'.$actor&&$r['channel_chat']==='-'.$actor;
            if (!$safe) ++$d['bad_scope'];
            $rows[$id]=['actor'=>hash_hmac('sha256','actor:'.$actor,$salt),
                'dialogue'=>hash_hmac('sha256','dialogue:'.$id,$salt),'complete'=>$safe,
                'earlier'=>false,'earlier_customer_messages'=>0,'binding'=>null,'hotel_receipts'=>[],'post_count'=>0,'retention_receipts'=>[],'messages'=>[],
                'price_windows'=>[],'price_events'=>[],'quotes'=>[]];
            if ($safe) $scope[$id]=[$actor,(string)$r['customer_id']];
        }
        $q->closeCursor();
        $bytes=0;
        foreach (array_chunk(array_map('strval',array_keys($scope)),48) as $ids) {
            $slots=implode(',',array_fill(0,count($ids),'?'));
            self::receipts($pdo,$ids,$rows,$lower,$until,$salt,$start);
            $b=self::query($pdo,"conversation_id,customer_key,tracker_record_id,inquiry_native_message_id,
                inquiry_recorded_at_unix,created_at_unix,initial_common_kopeks FROM max2_common_value_accounts_v2
                WHERE counter_id=98615635 AND goal_id=687941321 AND target='anytour_modeled_value_v2_max2'
                  AND project_key='anytour' AND platform='max' AND binding_kind='UNIQUE_OBSERVED_MAX2'
                  AND conversation_id IN ($slots) AND created_at_unix<?", [...$ids,$until]);
            $bindings=[];
            while ($r=$b->fetch(PDO::FETCH_ASSOC)) {
                $id=(string)$r['conversation_id'];
                if (!isset($scope[$id])||isset($bindings[$id])||(string)$r['customer_key']!==$scope[$id][1]
                    ||!preg_match('/\A[1-9][0-9]{0,19}\z/D',(string)$r['tracker_record_id'])
                    ||(int)$r['created_at_unix']<(int)$r['inquiry_recorded_at_unix']) throw new RuntimeException('SEARCH_BINDING');
                if ((int)$r['inquiry_recorded_at_unix']>=$lower) $bindings[$id]=$r;
            }
            $b->closeCursor();
            $q=self::query($pdo,"m.id,m.conversation_id,m.sender_type,m.sender_id,
                CASE WHEN m.created_at < $dt THEN 1 ELSE 0 END AS old_row,
                CASE WHEN $len(m.metadata_json)<=131072 THEN m.metadata_json END AS meta,
                CASE WHEN m.created_at < $dt THEN SUBSTR(m.text,1,32) WHEN $len(m.text)<=32768 THEN m.text END AS body,
                CASE WHEN $len(m.text)>32768 THEN 1 ELSE 0 END AS oversized
                FROM messages m WHERE m.conversation_id IN ($slots) AND m.channel='max' AND $roles
                 AND m.created_at < $dt ORDER BY m.id LIMIT 20001",[$lower-86400,$lower-86400,...$ids,$until+86400]);
            $page=0;$lookups=[];
            while ($m=$q->fetch(PDO::FETCH_ASSOC)) {
                if (++$page>20000||++$d['scanned_messages']>150000||hrtime(true)-$start>25000000000)
                    throw new RuntimeException('SEARCH_READ_LIMIT');
                $id=(string)$m['conversation_id'];$role=$m['sender_type'];
                $json=(string)$m['meta'];$md=json_decode($json,true,32);
                if (is_array($md)&&(($md['type']??'message')!=='message'||!empty($md['is_bot'])
                    ||($md['linked_message']['type']??'')==='forward'||!empty($md['deleted']))) continue;
                $text=trim((string)$m['body']);
                if (preg_match('~^/(start|menu|help|cancel|stop|restart|search|begin|back|hotel|bot)\b~i',$text)) continue;
                $t=ConversationRecordClock::read($json);
                if ($t!==null&&$t>=$until) continue;
                if (($t!==null&&$t<$lower)||($t===null&&(int)$m['old_row']===1)) {
                    $rows[$id]['earlier']=true;
                    if ($role==='customer') ++$rows[$id]['earlier_customer_messages'];
                    continue;
                }
                if ($t===null||(int)$m['old_row']===1||(int)$m['oversized']===1||!preg_match('//u',$text)
                    ||($role==='customer'&&(string)$m['sender_id']!==$scope[$id][0])) {
                    $rows[$id]['complete']=false;++$d['unavailable'];continue;
                }
                $edit=null;
                if (isset($md['edited_at'])) {
                    $s=(string)$md['edited_at'];
                    $dtEdit=DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$s,new DateTimeZone('UTC'));
                    if (!$dtEdit||$dtEdit->format('Y-m-d H:i:s')!==$s||$dtEdit->getTimestamp()<$t) {
                        $rows[$id]['complete']=false;++$d['unavailable'];continue;
                    }
                    $edit=$dtEdit->getTimestamp();
                    if ($edit>=$until) $text='';
                }
                if ($role==='manager') $text=html_entity_decode($text,ENT_QUOTES|ENT_HTML5,'UTF-8');
                $selection=$links=false;
                $text=ManagerAiTextRedactor::redact($text,$selection,$links);
                if ($role==='manager' && $selection && $t>$lower+self::HISTORY) {
                    // Bound original text is needed only for validating the saved observation.
                    // It may never enter the returned row, token, or any error message.
                    $lookups[$id][count($rows[$id]['messages'])]=[(int)$m['id'],$m['body']];
                    $bytes+=strlen($m['body']);
                }
                $bytes+=strlen($text);
                if ($bytes>33554432) throw new RuntimeException('SEARCH_SIZE_LIMIT');
                $rows[$id]['messages'][]=['at'=>$t,'role'=>$role,'text'=>$text,
                    'media'=>!empty($md['attachments']),'edited_at'=>$edit];
                ++$d['message_count'];
                if (isset($bindings[$id])&&(string)$m['id']===(string)$bindings[$id]['inquiry_native_message_id']) {
                    $r=$bindings[$id];
                    if ($role!=='customer'||$t!==(int)$r['inquiry_recorded_at_unix']) continue;
                    $rows[$id]['binding']=['entry'=>hash_hmac('sha256','entry:'.$r['tracker_record_id'],$salt),
                        'inquiry_at'=>$t,'bound_at'=>(int)$r['created_at_unix'],'reserve_kopeks'=>(int)$r['initial_common_kopeks']];
                    unset($bindings[$id]);
                }
            }
            $q->closeCursor();
            foreach ($bindings as $id=>$unused) {$rows[$id]['complete']=false;++$d['unavailable'];}
            foreach ($ids as $id) {
                self::priceEvidence($pdo,(int)$id,$rows[$id],$lookups[$id]??[],$lower+self::HISTORY,$until,$start,$d['pricing']);
            }
            unset($lookups);
        }
        return [$rows,$d];
    }

    private static function outcomes(array $messages,int $until):array
    {
        // Only the edited version survives in Search. It becomes evidence when that version was available.
        foreach ($messages as &$m) $m['known']=max($m['at'],$m['edited_at']??0);
        unset($m);
        usort($messages,static fn($a,$b)=>$a['known']<=>$b['known']);
        $out=[];$state=ArchiveResearchSemanticExtractor::initialState();$prev=0;
        foreach ($messages as $j=>$m) {
            $at=$m['known'];
            if ($at>=$until) continue;
            if ($at-$prev>=self::HISTORY) $state=ArchiveResearchSemanticExtractor::initialState();
            $prev=$at;
            $result=ArchiveResearchSemanticExtractor::step([
                'source_ref'=>'journal:'.($j+1),'created_at'=>$at,'read_status'=>'available','text'=>$m['text'],
                'role'=>$m['role'],'direction'=>$m['role']==='customer'?'inbound':'outbound',
                'role_verified'=>true,'text_minimized'=>true,'forwarded'=>false,
                'media'=>$m['media']?[1]:[],'media_contents_read'=>false
            ],$state);
            if ($result['status']!=='scanned') throw new RuntimeException('SEARCH_OUTCOME');
            $state=$result['state'];
            foreach ($result['events'] as $e) if (in_array($e['goal'],self::GOALS,true)&&in_array($e['product'],['tour','unknown'],true))
                $out[]=['at'=>$at,'kind'=>$e['goal'],'reason'=>$e['rule']];
        }
        return $out;
    }
}



/**
 * Numeric message features for the frozen AnyTour v2 and v4 comparison.
 * Call on already-filtered, ordinary messages of one inquiry in chronological order.
 * No I/O. Only bounded numeric indicators are returned, never customer text.
 */
final class ShadowTokens
{
    // ECMAScript WhiteSpace + LineTerminator, including BOM and excluding U+0085.
    private const WS = '\x09-\x0d\x20\x{00a0}\x{1680}\x{2000}-\x{200a}\x{2028}\x{2029}\x{202f}\x{205f}\x{3000}\x{feff}';
    private const CORE = [
        0 => '~бюджет|до [0-9]{2,}|тыс|₽|рубл|[0-9]{2,3} *[трк](?:[^A-Za-z0-9_]|$)|[0-9]{2,3}[ .]?[0-9]{3}(?![0-9])~uD' /* money */,
        1 => '~январ|феврал|март|апрел|ма[йяе]|ию[нл]|август|сентябр|октябр|ноябр|декабр|[0-9]{1,2}[./-][0-9]{1,2}|с [0-9]+ (по|до) [0-9]|завтра|через [0-9]~uD' /* dates */,
        2 => '~ноч|дней|недел|дня|суток|день~uD' /* duration */,
        3 => '~взр|чел|вдво|втро|ребен|ребен|дет[иье]|доч|сын|семь[яе]|на двоих|на троих|двое|два плюс|[0-9] *\+ *[0-9]~uD' /* party */,
        4 => '~отел|hotel|resort|пляж|бассейн|звезд|зв( |$)|все включ|линия|аквапарк|deluxe|питан|номер|[3-5][\x09-\x0d\x20\x{00a0}\x{1680}\x{2000}-\x{200a}\x{2028}\x{2029}\x{202f}\x{205f}\x{3000}\x{feff}]*\*~uD' /* hotel */,
        5 => '~турци|турц|егип|оаэ|эмират|дуба|ан[тт]ал|кемер|белек|алан[ьи]|сиде|тайланд|таиланд|пхукет|вьетнам|нячанг|мальдив|кита[йяе]|шарм|хургад|сочи|абхази|крым|греци|шри[^\x0a\x0d\x{2028}\x{2029}]ланк|грузии|куб[ау]|индоне|бали~uD' /* destination */,
        6 => '~вылет|перелет|из москв|из спб|аэропорт|рейс|багаж|лететь|вылета|трансфер|авиа~uD' /* flight */,
        7 => '~сколько|стои[тм]|цен[ауые]|почем|доплат|подешев|дорог[оави]|скидк~uD' /* cost */,
        8 => '~подберите|рассчитать|расчет|рассчита|посчита|подбор|вариант|подыска|предлож|посмотрите|подобрать~uD' /* search */,
        9 => '~брон|заброни|брониров|оформ[ляи]|договор|заключ|заберем|берем|беру|готов[ыа]? (купить|брать|оплатить)|как купить|ф[ие]ксир~uD' /* booking */,
        10 => '~опла[тч]|предоплат|рассроч|депозит|аванс|реквизит|перев[ое]д|по сбп|платеж|платить|плачу~uD' /* payment */,
        11 => '~загран|паспорт|документ|свидетельство|данные|срок действия~uD' /* documents */,
        12 => '~наличи|актуальн|есть места|остал[ио]|сейчас|срочн|сегодня|ближайш|горящ~uD' /* urgency */,
        13 => '~устраива|подходит|подойдет|понравил|нравит|выбра|давайте|соглас[не]|останавлива|интересу[ею]т|хочу|хотим~uD' /* selection */,
        14 => '~подум|посмотрим|обсуди|посовет|позже|пока |дорого|не подходит|сравн|друг[оаи]|откаж|отмена|передумал|не актуальн|неактуальн~uD' /* doubt */,
        15 => '~спасиб|благодар|понял|понятно|хорошо~uD' /* acknowledgement */,
        16 => '~позвон|звон[ои]|связа|свяж|созвон|телефон|ватсап|ва[цт]ап|whats|вацап|офис~uD' /* contact */,
        17 => '~подборк|qui-quo|хотлайн|ссылка на подборку|[1-9][0-9]{2}[ .]?[0-9]{3}(?![0-9])|[0-9]{2,3} *тыс~uD' /* offer */,
        18 => '~оплатил|оплачен|оплатила|внес[л ]|перевел|отправил[аи]? (вам )?(чек|деньги)|получил[аи]? оплат|деньги пришли|оплату получил|чек получил|оплата прошла|зачислен|подтвержден|ваучер~uD' /* possible payment */,
        19 => '~подтвер[жд]|заявк|билет|туроператор|страховк|виз[ауые]|выписк|прилет|регистраци|путевк~uD' /* service */,
        20 => '~\?|подскаж|можно ли|возможно ли|как (быть|можно)~uD' /* question */,
        21 => '~привет|добры[йе]|здравств|здравствуй|доброго|доброе~uD' /* hello */,
        22 => '~ссылка|https?:|www\.|телеграм|канал|реклам|пост[ау]? |объявлен~uD' /* link */,
        23 => '~вчера|в прошл|снова|вы нам|у вас уже|мы с вами|обращал|повторно|опять|помните|спасибо за отдых|ранее|уже куп|забронировал|состоял|[пс]летал~uD' /* prior reference */
    ];

    // Port of review() and more() from intent.js. Indices here refer to regexes,
    // not output bits. The office subtype does not change the procedure flag.
    private const RULES = [
        0 => '~(?:^|[^0-9])(?:[0-9]{1,2} [0-9]{3} [0-9]{3}|[0-9]{2,3} [0-9]{3}|[0-9]{5,8}) *(?:rub(?![A-Za-z0-9_])|руб(?:\.|л| |$)|₽)~uD' /* price */,
        1 => '~обман|развод|в рекламе|на сайте.{0,60}цен|не ?выгодно|не укладыва|дороговато|слишком дорого~uD' /* friction */,
        2 => '~(?:не будем|не хочу|передумал|не готов|не надо|не нужно|отмен|уже (?:куп|заброни|оплат)|не (?:оформ|брони|заброни)|неактуальн|не актуальн|отказ|не интерес|ошибоч|возврат|мошен|обман|в другом агентстве)~uD' /* stop */,
        3 => '~(?:^| )(?:подума|думаю|посоветую|обсудим|только прицен|пока смотр)~uD' /* pause */,
        4 => '~в принципе|на будущее|с какого месяца|когда откроют|ранн.{0,7} бронирован|рассрочк|ранее бронир|уже оформ|отзыв|где в отеле~uD' /* informational */,
        5 => '~(?:до какого|до какой|на сколько|сколько времени|в течение|как долго).{0,55}(?:цен|стоимост)|(?:цен|стоимост).{0,55}(?:действител|сохранит|как долго|до какого|актуальн)~uD' /* expiry */,
        6 => '~скидк|можно ли дешевле|окончательная цена|в целом цена хорош~uD' /* terms */,
        7 => '~(?:к кому|кому|как|где|хочу|куда|давайте|готов.{0,5}|можем|будем).{0,36}(?:оформ|заброни|бронирова(?:ть|тьс)|заключ.{0,10}договор|внести.{0,12}предоплат)|(?:берем|забираем|бронируем)(?: |[.!]|$)~uD' /* procedure */,
        8 => '~услови[яйе].{0,20}(?:бронирован|оплат)|какая предоплат|как оплатить|размер предоплат|когда (?:нужно |можно )?оплатить|как внести аванс~uD' /* prepayment */,
        9 => '~что (?:теперь |дальше )?от (?:нас|меня) (?:нужн|требу)|какие документ.{0,24}(?:нужн|присл|отправ)|куда (?:присл|отправ).{0,12}(?:паспорт|данн|документ)~uD' /* next step */,
        10 => '~(?:где|адрес|приехать|подъехать).{0,20}офис.{0,45}(?:доку|оформ|договор)|(?:доку|оформ).{0,45}офис~uD' /* office */,
        12 => '~подборк|qui-quo|ссылка на подборку|тур[ыа]? по ссылке|посмотр.{0,12}вариант.{0,15}ссылк|[1-9][0-9]{1,2} ?[0-9]{3} *(?:р\.|тыс)|[0-9]{2,3} *тыс~uD' /* offer */,
        13 => '~не подходит|выше бюджет|дорого|дороже|за такие деньги|не потян|не устраива|не вписыва~uD' /* mismatch */,
        14 => '~скидк|окончательн.{0,12}стоимост|доплат.{0,12}номер~uD' /* negotiate */,
        15 => '~(?:цен|сумм|стоимост|бюджет).{0,16}(?:хорош|устраива|подход|отличн|нормальн|соглас|приемлем)|(?:устраива|нормальн|подходит|приемлем|хорош|согласн).{0,18}(?:цен|стоимост|сумм)|в бюджет (?:уклад|впис)~uD' /* accept */,
        16 => '~не (устра|подход|впис|уклад|соглас)|дорого~uD' /* reject */,
        17 => '~заинтересовал|понравил|выбр[ауы]|останови.{0,7} на |склоня|решили.{0,18}(этот|перв|втор|послед|вариант)|(?:давайте|хотим|нравится|интересует|рассмотрим|берем) (?:этот|эту|вот|перв|втор|трет|послед)|нравится (?:этот|отель)|остаемся на~uD' /* choice */,
        18 => '~не (заинтерес|понрав|нравит|выбр)|не (?:решили|определились)~uD' /* not chosen */,
        19 => '~пересчит|рассчит|посчит|посмотрит|другие даты|на те ?же|подешевле|дешевле|а если|а на |а с |аналогич|есть еще|еще вариант|а этот|а вот|а есть|а сколько|подберите~uD' /* reprice */,
        20 => '~багаж|пересадк|трансфер|входит|доплат|корпус|номер|категори|страховк|располож|вид на|во сколько|вылет.{0,10}(врем|час)|наличи|фото|остались места|включено|рейс~uD' /* details */,
        21 => '~нет (?:вариант|вылет|билет|туров|предлож|прямых|мест)|(?:вылет|прямых|вариант|билет|туров|предлож|мест|рейс).{0,22} нет(?: |[,.!]|$)|распродан|к сожалению.{0,40}не (?:смож|мож|предостав)|не предоставляем|в бюджет не|в ваш бюджет.{0,20}ничего|нет наличия~uD' /* obstacle */,
        22 => '~не будем|передумал|не готов|не актуальн|неактуальн|не интерес|отказ|не надо|уже куп|отмен|уже заброни|обман|развод|мошен|в другом агентстве|не планир~uD' /* explicit stop */,
        23 => '~(?:давайте|хотим|готов[ыа]?|хочу|можем|пора|будем|нужно|надо|решили|планируем|прошу).{0,14}(?:заброн|купить|оформ|оплат|бронир)|(?:^| )(бер[еу]м|бронируем|беру|оформляем)(?:[.! ,]|$)|забронируйте|оформите|закрепите|зафиксируй|куда (?:отправ|присл|перевод)|жду (?:договор|ссылку на опла)~uD' /* direct */,
        24 => '~не (?:готов|будем|хот|планир|надо|бер|нужно)|ранн.{0,7} бронир|в принципе|на будущее|как (?:оплат|заброни|оформ)~uD' /* not direct */,
        25 => '~паспорт.{0,26}(?:отправ|пришл|высл|присл|скин|нуж|надо|прилож)|(?:пришл|присл|отправ|скин|высл|фото|скан).{0,32}(?:документ|паспорт|данны)|вышл.{0,14}(?:договор|оплат)|договор.{0,16}оплат|ссылк.{0,12}оплат|счет на оплат|оплат.{0,15}ссылк~uD' /* documents */,
        26 => '~оплатил|оплачено|предоплату внес|перевел|отправил[аи]? (?:чек|деньги)|получил[аи]? оплат|деньги пришли|чек получил|оплата прошла|зачислен|ваучер|после оплат[ы]|благодар.{0,15}отдых|наши билеты|когда вылет у нас|вышлите билет|бронь подтвержден~uD' /* possible completion */,
        27 => '~^(?:все |большое |огромное |пока )?(?:спасибо|благодарю|хорошо|понятно|окей|понял[аи]?|ок)(?: большое| вам| огромное| за (?:ответ|информацию))?[.! ,🙏👍😊]*$~uD' /* close */,
        28 => '~в офис|где офис|прие[хд]|позвон|созвон|свяжит|свяжем|мой номер|телефон|напишите.{0,18}(?:ватсап|вацап|вотсап|whats)|по какому номеру~uD' /* contact */,
        29 => '~ранн.{0,7} бронирован|рассрочк|только прицен|цену узнать|пока смотр|пока (?:просто |только )?интерес|в принципе~uD' /* inquiry */,
        30 => '~не.{0,14}оплат|не.{0,15}прошла|не.{0,20}пришли|не могу оплат~uD' /* failure */,
        31 => '~оторв|не отвеч|жду ответ|где (?:ответ|информ)|ку-ку|есть кто|ау[!?]~uD' /* followup */,
        32 => '~(?:из|с) (?:другого|другой)|вместо|туда же|такой же|на эту дату|эти же|в этот же|на эти же|на тех же|этот отель|по этому отелю~uD' /* same option */,
        33 => '~(?:^| )(?:не|не нужно|не надо|нельзя|не хочу|не будем|не следует) (?:присыла|пришл|отправ|оформ|брони|скид|пересыл|высыла|сбрасыв|плат|оплат|заброни)|не зна(?:ю|ем)|не определил|пока не решил|пока не готов|еще не решил|не увере|не хочу|передумал|не актуальн|неактуальн|не собира|не готов|не буду|не планир|не стан|пока рано~uD' /* decline guard */,
        34 => '~какие документ.{0,30}(?:для (?:въезда|выезда|поездки|отдыха|перелета|визы|пересечения)|в аэропорт)|можно ли (?:будет )?(?:вообще |в принципе )?бронировать|будем ли бронировать|отмен.{0,20}брон|не прошла оплат|если бы|в случае отмен~uD' /* information guard */,
        35 => '~(?:^| )недорого~uD' /* low cost */,
        36 => '~не подходит|выше бюджет|дороже|не устраива|не вписыва|обман|развод|дороговато|слишком дорого~uD' /* negative context */
    ];

    private const MASKS = [
        '~(?:(?<=[A-Za-z0-9_])(?![A-Za-z0-9_])|(?<![A-Za-z0-9_])(?=[A-Za-z0-9_]))[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}(?![A-Za-z0-9_])~uD',
        '~(?<![0-9])[+]?([78])['.self::WS.'(-]*[0-9]{3}['.self::WS.')-]*[0-9]{3}['.self::WS.'-]*[0-9]{2}['.self::WS.'-]*[0-9]{2}(?![0-9])~uD',
        '~(?<![0-9])[0-9]{2} *[0-9]{2} *[0-9]{6}(?![0-9])~uD',
    ];

    private static function matches(string $pattern, string $value): bool
    {
        $ok = preg_match($pattern, $value);
        if ($ok === false) {
            throw new RuntimeException('Shadow message pattern failed');
        }
        return $ok === 1;
    }

    private static function replace($pattern, string $replacement, string $value): string
    {
        $output = preg_replace($pattern, $replacement, $value);
        if (!is_string($output)) {
            throw new RuntimeException('Shadow text normalization failed');
        }
        return $output;
    }

    private static function trimText(string $s): string
    {
        return self::replace('~^['.self::WS.']+|['.self::WS.']+$~uD', '', $s);
    }

    private static function lower(string $s): string
    {
        if (function_exists('mb_strtolower')) {
            return str_replace('ё', 'е', mb_strtolower($s, 'UTF-8'));
        }
        // Only ASCII and Russian letters are used in these rules. Dotted I
        // expands in JS, which also affects the digit and length features.
        static $map = null;
        if ($map === null) {
            $map = array_combine(
                preg_split('//u', 'ABCDEFGHIJKLMNOPQRSTUVWXYZАБВГДЕЁЖЗИЙКЛМНОПРСТУФХЦЧШЩЪЫЬЭЮЯёK', -1, PREG_SPLIT_NO_EMPTY),
                preg_split('//u', 'abcdefghijklmnopqrstuvwxyzабвгдеежзийклмнопрстуфхцчшщъыьэюяеk', -1, PREG_SPLIT_NO_EMPTY)
            );
            $map['İ'] = "i\u{0307}";
        }
        return strtr($s, $map);
    }

    private static function utf16Length(string $s): int
    {
        // JavaScript String.length counts surrogate pairs as two units.
        $chars = preg_match_all('~.~us', $s);
        $pairs = preg_match_all('~[\x{10000}-\x{10ffff}]~u', $s);
        if ($chars === false || $pairs === false) {
            throw new RuntimeException('Invalid shadow UTF-8 input');
        }
        return min(4096, $chars + $pairs);
    }

    private static function intent(string $s, int $role): int
    {
        $test = static function (int $id) use ($s): bool {
            return self::matches(self::RULES[$id], $s);
        };
        $customer = $role === 1;
        $stop = $customer && $test(2);
        $concrete = $customer && !$stop && !$test(4);
        $bits = [
            0 => !$customer && $test(0),
            1 => $test(12),
            2 => $concrete && ($test(7) || $test(8) || $test(9) || $test(10)),
            3 => $stop || ($customer && $test(3)),
            4 => ($customer && $test(1)) || $test(13),
            5 => $concrete && $test(5),
            6 => ($concrete && $test(6)) || $test(14),
            7 => $test(15) && !$test(16),
            8 => $test(17) && !$test(18),
            9 => $test(19),
            10 => $test(20),
            11 => $test(21),
            12 => $test(22),
            13 => $test(23) && !$test(24),
            14 => $test(25),
            15 => $test(26),
            16 => $test(27),
            17 => $test(28),
            18 => $test(29),
            19 => $test(30),
            20 => $test(31),
            21 => $test(32),
        ];
        if ($customer && ($bits[2] || $bits[13] || $bits[14])) {
            $declined = $test(33);
            if ($declined || $test(34)) {
                $bits[2] = $bits[13] = $bits[14] = false;
                $bits[3] = $bits[3] || $declined;
            }
        }
        if ($customer && $bits[4] && $test(35) && !$test(36)) {
            $bits[4] = false;
        }
        $out = 0;
        foreach ($bits as $position => $on) {
            if ($on) {
                $out |= 1 << $position;
            }
        }
        return $out;
    }

    public static function convert(array $messages): array
    {
        $result = [];
        $last = 0;
        foreach ($messages as $m) {
            $time = $m['at'] ?? null;
            $role = $m['role'] ?? null;
            $text = $m['text'] ?? null;
            $edited = $m['edited_at'] ?? null;
            if (!is_int($time) || $time < $last || $time > 9007199254740991 ||
                !in_array($role, ['customer', 'manager'], true) || !is_string($text) ||
                ($edited !== null && (!is_int($edited) || $edited < $time || $edited > 9007199254740991))) {
                throw new InvalidArgumentException('Malformed shadow message or clock');
            }
            $last = $time;
            $who = $role === 'customer' ? 1 : 2;
            $version = $edited !== null && $edited > $time ? $edited : 0;
            $media = !empty($m['media']) ? 1 : 0;
            if (self::matches('~^/(start|menu|help|cancel|stop|restart|search|begin|back|hotel|bot)\b~i', $text)) {
                throw new InvalidArgumentException('Expected ordinary messages only');
            }
            $plain = self::trimText($text);
            if ($plain === '') {
                $result[] = [$time, $who, 0, 0, 0, $media, $version, 0];
                continue;
            }
            $lower = self::lower($plain);
            $compact = self::replace('~['.self::WS.']+~u', ' ', $lower);
            $clean = self::replace(self::MASKS, '_', $lower);
            $bits = 0;
            foreach (self::CORE as $position => $pattern) {
                if (self::matches($pattern, $clean)) {
                    $bits |= 1 << $position;
                }
            }
            $digits = preg_match_all('~[0-9]+~', $clean);
            if ($digits === false) {
                throw new RuntimeException('Shadow digit counting failed');
            }
            $result[] = [$time, $who, self::utf16Length($clean), min(12, $digits),
                         $bits, $media, $version, self::intent($compact, $who)];
        }
        return $result;
    }
}

/* Each independent snapshot is sealed in memory. Only the envelope reaches CI. */
function sealObservation(array $object,string $scope,string $public):string
{
    $bytes=gzencode(json_encode($object,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES),4);
    if($bytes===false||strlen($bytes)>33554432) throw new RuntimeException('SHADOW_SIZE');
    $key=random_bytes(32); $iv=random_bytes(12);
    $cipher=openssl_encrypt($bytes,'aes-256-gcm',$key,OPENSSL_RAW_DATA,$iv,$tag,$scope,16);
    if($cipher===false||!openssl_public_encrypt($key,$wrapped,$public,OPENSSL_PKCS1_OAEP_PADDING)) throw new RuntimeException('SHADOW_SEAL');
    return json_encode(['context'=>$scope,'key'=>base64_encode($wrapped),'iv'=>base64_encode($iv),
        'data'=>base64_encode($cipher.$tag)],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
}
function observeOnce():string
{
    $scope='__LINKED_CONTEXT__';
    $public=base64_decode('LS0tLS1CRUdJTiBQVUJMSUMgS0VZLS0tLS0KTUlJQm9qQU5CZ2txaGtpRzl3MEJBUUVGQUFPQ0FZOEFNSUlCaWdLQ0FZRUFuV0ZDL3cya2RyenBTcWI2aGs1dwpoKzZxSE1XVU1FK0Z6RXlBeG5ta1ErR2YvaFNWZE12TWZrMXBKeEx6VkZMcWNzMlE0Ri9la0dZcjNQRjFIMDZmCi9WSzlRRzRqMUFQQ1kvYkk5VlhUaHIyc2NibXM0eE9xWmlYQmxmL1pIbGh1VjNlZGt3YWJHK3BPMDhtZmU1engKc1l3cmVpUUxhdmZJaVd5MTdGWjFuRzFRR2tCU04yTjFRS2p6QWpybStnMThsaWgxdVpvUU1DR0E4TGN5NnAyMQpTZmM5d2xYMDRubThDZnA3dko3OU1KbzdjWjE0V1FQT0E1M2pNR0V5dnZiaktrTVU4b0x3WFQvbTVYbEVuVE5QCkdJY25QZ1JkdlJLY2QxOWl4UU1xd0VYZmw2OGRNR0VyQmhLMjNjUEpRWmx1N1dzWUk3bHBPTW1ENjNTaURnSkIKR0RrYzFjLzgxOVRpQ1lFNndGeWdIcUQzQ21YOTBqQkV3QWZndG1zVXpRRE43ajlaNkx1NmRVMmNBNlBoT3VKRgpkeU4wNG5mc2hCekJ3b3BnVnZxZzIxb21kWGRsVWRSbmtveUFjZmJwcExLeU9mamdUSjRWTHFJRDRSaHlKQjltCkN6M2JEN3YxNDFLV25NcDY1M1g4aTVJaXRNYVgzMDFGazAreEdJTTZJdnJGQWdNQkFBRT0KLS0tLS1FTkQgUFVCTElDIEtFWS0tLS0tCg==',true);
    $source='search';
    $until=intdiv(time(),60)*60;
    $from=max(1796936400,$until-36*86400);
    // Public, study-specific domain separation inside the encrypted transport.
    // After decryption the consumer derives independent local private aliases.
    $domain=hash('sha256','AnyTour MAX2 paired observations v1'.$public,true);
    $payload=['v'=>1,'source'=>$source,'from'=>$from,'until'=>$until,'ok'=>false];
    try {
        if(PHP_SAPI!=='cli'||$from>=$until) throw new RuntimeException('SHADOW_CLOCK');
        $result=SearchRead::collect($from,$until,$domain);
$filtered=[];
foreach($result['rows'] as $r) {
    $messages=$r['messages'];
    unset($r['messages']);
    if(!$r['binding'] && (!$messages || end($messages)['at']<$from)) continue;
    $r['tokens']=ShadowTokens::convert($messages);
    foreach($r['tokens'] as $token) {
        if(count($token)!==8||count(array_filter($token,'is_int'))!==8) throw new RuntimeException('SHADOW_TOKEN');
    }
    $filtered[]=$r;
}
$result['rows']=$filtered;
$result['diagnostics']['in_window']=count($filtered);
if(preg_match('/"(?:messages|text|metadata_json|external_user_id|customer_id|conversation_id|sender_id|raw|body|message_id|source_sha256|snapshot_sha256|snapshot_json|display_rub|offers|url)"\s*:/',json_encode($result,JSON_THROW_ON_ERROR))) throw new RuntimeException('SHADOW_PRIVATE_FIELD');

        if(($result['diagnostics']['read_only_transaction_rolled_back']??false)!==true) throw new RuntimeException('SHADOW_READ_ONLY_REQUIRED');
        $payload['result']=$result;
        $payload['ok']=true;
    } catch(Throwable $e) {
        $reason=$e->getMessage();
        $payload['reason']=preg_match('/\A(?:MAX2|SEARCH|SHADOW|SETTINGS|SOURCE)_[A-Z0-9_]{1,60}\z/D',$reason)?$reason:'SHADOW_INPUT_FAILED';
        if($e instanceof PDOException) $payload['sqlstate']=substr((string)$e->getCode(),0,5);
        $payload['position']=basename($e->getFile()).'/'.$e->getLine();
        $payload['errorType']=get_class($e);
    }
    return sealObservation($payload,$scope,$public);
}
ini_set('display_errors','0');ini_set('log_errors','0');error_reporting(0);
ob_start();
try { $sealed=observeOnce(); } catch(Throwable $ignored){$sealed='';}
while(ob_get_level()>0) ob_end_clean();
if(!$sealed) exit(8);
echo $sealed;
