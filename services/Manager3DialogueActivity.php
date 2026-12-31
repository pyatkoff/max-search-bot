<?php
declare(strict_types=1);

require_once __DIR__.'/Manager3IdeaInterest.php';
require_once __DIR__.'/CallbackGeneration.php';

/**
 * Last resort for an already admitted general forecast. This projection
 * uses verified participation and delivery only. Silence never provides
 * trip details, prices, contact permission, or an actionable sales signal.
 */
final class Manager3DialogueActivity
{
    /** @return array<int,array> Replacements only, keyed by conversation. */
    public static function refine(PDO $pdo,array $current,array $inputs,array $out,int $now): array
    {
        if (!$current || count($current)>200 || $pdo->inTransaction()) return [];
        $general=Manager3IdeaValue::general();
        $allowed=[];
        foreach ($current as $id=>$item) {
            $prior=$out[$id] ?? null;
            if (!$prior || $prior['source']!=='baseline' || $prior['base_rub']!==$general['base_rub']
                || array_diff_key($prior,$general+['aged'=>true]) || $item['excluded'] || !empty($item['receipt_failed'])
                || !$item['latest_message_id'] || $item['channel']!==$item['last_channel']
                || !in_array($item['channel'],['telegram','max'],true) || !array_key_exists('inbound_id',$item)
                || (string)$item['inbound_id']!==(string)$item['input_id']) continue;
            if (array_key_exists($id,$inputs) && (!is_array($inputs[$id]) || !self::bind($item,$inputs[$id]))) continue;
            $allowed[$id]=$item;
        }
        if (!$allowed) return [];
        try {
            $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
            $scopes=self::scopes($pdo,$allowed,$mysql,$now);
            if (!$scopes) return [];
            $results=[];
            foreach (self::recent($pdo,$scopes,$mysql) as $id=>$rows) {
                $estimate=self::estimate($scopes[$id],$rows,$general,$now);
                if ($estimate && $estimate['probability']<$out[$id]['probability']) $results[$id]=$estimate;
            }
            return $results;
        } catch (PDOException $unavailable) {
            return [];
        }
    }

    /** A pending input must point to a real turn. An earlier evidence ID
     * must be the nearest verified person behind navigation. Never carry
     * details, previous forecasts, or a stale question into a new handoff. */
    private static function bind(array &$item,array $input): bool
    {
        if (!$input || !$item['input_id'] || isset($input['idea_preview']) || !empty($input['restricted'])
            || !empty($input['support']) || ($input['next_action'] ?? null)==='no_contact'
            || ($input['sol']['reason_code'] ?? null)==='support') return false;
        $hint=$input['evidence'] ?? null;
        unset($input['evidence']);
        if ($hint!==null) {
            if (!is_int($hint['id'] ?? null) || $hint['id']<1 || $hint['id']>(int)$item['input_id']
                || !is_int($hint['at'] ?? null) || $hint['at']<1) return false;
            $item['anchor']=['id'=>$hint['id'],'at'=>$hint['at']];
        }
        if (!$input) return $hint!==null;
        if (!array_key_exists('input_at',$input) || $item['manager_tail']) return false;
        $id=$input['input_id'] ?? $hint['id'] ?? null;
        if (!is_int($id) || ($hint && ($id!==$hint['id'] || $input['input_at']!==$hint['at']))
            || (isset($input['input_id']) && $id!==(int)$item['input_id'])
            || (isset($input['form_dispatch']) && !isset($item['handoff_at']))) return false;
        $item['anchor']=['id'=>$id,'at'=>$input['input_at']];
        if (!isset($input['input_id']) && !isset($input['form_dispatch'])) $item['interrupted']=true;
        $item['pending_activity']=true;
        return true;
    }

    /** Recheck scope and current profile. Message access requires an
     * untracked subject or a complete profile. The CRM-only pass checks
     * access and outcomes independently, returning markers but no messages. */
    public static function scopes(PDO $pdo,array $allowed,bool $mysql,int $now,?array &$admittedMarkers=null,bool $crmOnly=false,
        bool $reviewDocuments=false,?array &$unsupported=null): array
    {
        if (!$allowed || count($allowed)>200 || $pdo->inTransaction() || ($crmOnly && $admittedMarkers===null)) return [];
        [$latest,$denied]=Manager3IdeaValue::profileScopeSql($mysql);
        [, $tracked]=Manager3IdeaValue::profileScopeSql($mysql,true);
        $open=Manager3ReadAccess::openPredicate($pdo);
        $owner=InternalOwnerDialogueScope::conversationSql('c');
        $marks=implode(',',array_fill(0,count($allowed),'?'));
        // A long profile may still have a small, intact admission packet.
        // Only the CRM projection can read that packet. Do not fetch
        // references, text, or the remaining contents of a large profile.
        $limit=$crmOnly ? 524288 : 131072;
        $doc="CASE WHEN LENGTH(p.profile_json)<=$limit AND JSON_VALID(p.profile_json) THEN p.profile_json ELSE '{}' END";
        $sources=$crmOnly ? '' : ",'$.source_references','$.profile.observation_input.evidence'";
        $fields="JSON_EXTRACT($doc,'$.access_status','$.subject','$.profile.prediction_at','$.semantic_prediction',
            '$.deal_value_prediction'$sources)";
        // Pages of older native conversations often have no profile at
        // all. Still recheck both indexed frontiers. The all-source test
        // includes every denial and avoids a second probe of the same key.
        $profileColumns='NULL AS profile_id';
        $join='';
        $native=$crmOnly ? $denied : $tracked;
        $admitted="$latest IS NULL AND NOT $native";
        if (array_filter(array_column($allowed,'profile_id'))) {
            if ($crmOnly) $fields="CASE WHEN LENGTH($fields)<=32768 THEN $fields END";
            $profileColumns="p.id AS profile_id,p.journal_cursor,p.observed_at_unix,
                CASE WHEN p.id IS NOT NULL THEN $fields END AS parts";
            if ($admittedMarkers===null) $profileColumns.=",JSON_EXTRACT($doc,'$.coverage.errors') AS omissions";
            $join="LEFT JOIN modeled_conversion_profile_versions p ON p.id=$latest";
            $admitted=$crmOnly ? "NOT $denied" : "CASE WHEN p.id IS NULL THEN NOT $tracked ELSE NOT $denied END";
        }
        $index=$mysql ? ' FORCE INDEX (idx_conversation_events_conversation)' : '';
        $messages=$mysql ? ' FORCE INDEX (idx_messages_conversation)' : '';
        $markers=$admittedMarkers===null ? '' : "(SELECT m.id FROM messages m$messages WHERE m.conversation_id=c.id
                ORDER BY m.id DESC LIMIT 1) AS frontier,";
        $recipient=$admittedMarkers===null ? '' : "AND EXISTS (SELECT 1 FROM customer_channels cc
                WHERE cc.id=c.customer_channel_id AND cc.customer_id=c.customer_id
                AND HEX(cc.project_key)=HEX(c.project_key) AND HEX(cc.channel)=HEX(c.channel)
                AND HEX(cc.external_chat_id)=HEX(c.external_chat_id) AND TRIM(c.external_chat_id)<>''
                AND TRIM(cc.external_user_id)<>'')";
        $q=$pdo->prepare("SELECT c.id,c.channel,c.customer_id,c.customer_channel_id,c.status,c.manager_id,c.source_id,
                $markers $profileColumns
            FROM conversations c $join
            WHERE c.id IN ($marks) AND $open AND NOT $owner AND (c.lead_outcome IS NULL OR c.lead_outcome='open')
                AND ($admitted) $recipient
                AND NOT EXISTS (SELECT 1 FROM conversation_events e$index
                    WHERE e.conversation_id=c.id AND e.event_type='tour_booking_record')");
        $q->execute(array_keys($allowed));
        $scopes=[];
        while ($r=$q->fetch(PDO::FETCH_ASSOC)) {
            $id=(int)$r['id'];
            $item=$allowed[$id];
            foreach (['channel','customer_id','customer_channel_id','status','manager_id','source_id','profile_id'] as $key) {
                if ((string)$item[$key] !== (string)$r[$key]) continue 2;
            }
            if ($admittedMarkers!==null && (int)$r['frontier']!==(int)$item['latest_message_id']) continue;
            if ($r['profile_id']!==null) {
                $parts=json_decode((string)$r['parts'],true,32);
                if (!is_array($parts) || count($parts)!==($crmOnly ? 5 : 7) || $parts[0]!=='allowed') continue;
                $subject=['project_key'=>'anytour','platform'=>$item['channel'],'customer_key'=>(string)$item['customer_id'],
                    'conversation_id'=>(string)$id];
                // Incomplete evidence must not hide an otherwise admitted
                // send from the denominator. This set grants no text access.
                if (!$crmOnly && $admittedMarkers!==null && empty($parts[3]['outcome_observations']) && empty($parts[4]['payment_hold_observed'])) {
                    foreach ($subject as $k=>$v) if (($parts[1][$k] ?? null)!==$v) continue 2;
                    $admittedMarkers[$id]=true;
                }
                if (!$crmOnly && (!is_array($parts[6]) || !array_is_list($parts[6]))) continue;
                $packet=['access_status'=>'allowed','subject'=>$parts[1],'profile'=>['prediction_at'=>$parts[2]],
                    'semantic_prediction'=>$parts[3],'deal_value_prediction'=>$parts[4]];
                $check=ModeledConversionValueRegistry::predictionFields($packet);
                $p=$check['semantic_prediction']['value'];
                if ($check['prediction_subject']!==$subject) continue;
                if ($unsupported!==null && $crmOnly) $unsupported[$id]='general_profile';
                if (!is_array($p)
                    || $p['journal_cursor']!==(string)$r['journal_cursor']
                    || strtotime($p['profile_prediction_at'])!==(int)$r['observed_at_unix']
                    || strtotime($p['frozen_at'])>$now) continue;
                $money=ModeledConversionDealValue::saved($packet);
                if (!$money || $money['payment_hold_observed']) continue;
                if ($p['status']==='known_outcome' && count($p['outcome_observations'])===1
                    && $p['outcome_observations'][0]['kind']==='document_issuance') {
                    if ($unsupported!==null && $crmOnly) $unsupported[$id]='general_document';
                    if (!$reviewDocuments || $admittedMarkers!==null || $crmOnly || !empty($item['control_only'])
                        || $p['outcome_observations'][0]['source_version_no']!==1
                        || !empty($p['features']['explicit_decline'])) continue;
                    $item['document_observation']=$p['outcome_observations'][0];
                } elseif (!in_array($p['status'],['predicted','insufficient_context'],true) || $p['outcome_observations']) continue;
                if ($crmOnly) {
                    $admittedMarkers[$id]=true;
                    continue;
                }
                // This gate may outlive the forecast horizon. A previous
                // prediction, price, journey or timing never enters estimate().
                $refs=json_encode($parts[5]);
                if ($refs===false) continue;
                $item['refs']=Manager3TripAnswers::sourceRefs($refs,(int)$r['journal_cursor'],strtotime($p['input_cutoff_at']));
                if (!$item['refs'] && isset($item['document_observation'])) {
                    $item['refs']=self::documentRefs($item,$parts[5],(int)$r['journal_cursor'],strtotime($p['input_cutoff_at']));
                }
                if (!$item['refs']) continue;
                $item['evidence']=[];
                foreach ($parts[6] as $entry) {
                    if (($entry['kind'] ?? '')==='customer_message' && is_string($entry['id'] ?? null)) {
                        if (array_key_exists('subject',$entry)) {
                            foreach ($subject as $k=>$v) if (($entry['subject'][$k] ?? null)!==$v) continue 2;
                        }
                        $item['evidence'][$entry['id']]=true;
                    }
                }
                // A receipt is independent of evidence of demand. Only an
                // explicitly empty, insufficient observation admits this case.
                $item['empty_observation']=!$parts[6] && $p['status']==='insufficient_context'
                    && $p['current_customer_turn_count']===0 && !$p['evidence'] && !$p['outcome_observations']
                    && $p['current_request_anchor']===null;
                $errors=json_decode($r['omissions'] ?? '',true,4);
                foreach (['source_clock_unresolved','action_or_unknown_message_type'] as $reason) {
                    if (is_int($errors[$reason] ?? null) && $errors[$reason]>0) $item['omissions'][$reason]=true;
                }
            }
            if ($crmOnly) $admittedMarkers[$id]=true;
            else $scopes[$id]=$item;
        }
        return $scopes;
    }

    /** A correction to an unrelated message invalidates the full
     * trajectory. A document review reads just three immutable turns.
     * Keep all links and validate every other field as before. A later
     * revision can never substitute for any of the three exact records. */
    private static function documentRefs(array $item,mixed $list,int $cursor,int $cutoff): array
    {
        if (!is_array($list) || !array_is_list($list) || count($list)>50 || !$item['input_id']) return [];
        $observation=$item['document_observation'];
        $selected=[];
        $seen=$ids=[];
        $docId=null;
        $current=[(int)$item['input_id']=>true,(int)$item['latest_message_id']=>true];
        foreach ($list as $ref) {
            if (!is_array($ref)) return [];
            if (($ref['source_kind']??null)!=='message') continue;
            $journal=$ref['journal_id']??null;
            $id=$ref['source_id']??null;
            $version=$ref['source_version_no']??null;
            if (!is_string($id) || (int)$id<1 || (string)(int)$id!==$id
                || !is_string($journal) || (int)$journal<1 || (string)(int)$journal!==$journal || (int)$journal>$cursor
                || isset($seen[$journal]) || isset($ids[$id]) || !is_int($version) || $version<1
                || ($ref['progress_journal_id']??null)!==$journal || ($ref['source_status']??null)!=='present') return [];
            $seen[$journal]=$ids[$id]=true;
            $statement='journal:'.$journal===$observation['source_ref'];
            if ($statement) $docId=(int)$id;
            if ($version===1 || $statement || isset($current[$id])) $selected[]=$ref;
            else {
                $observed=$ref['observed_at']??null;
                $hash=$ref['snapshot_sha256']??null;
                if (!is_string($observed) || !($at=strtotime($observed)) || $at>$cutoff
                    || gmdate('Y-m-d\TH:i:s\Z',$at)!==$observed || !is_string($hash)
                    || !preg_match('/\A[a-f0-9]{64}\z/D',$hash)) return [];
            }
        }
        // Never widen the final dispatch test, only allow a fresh customer
        // response whose clock is later than the disputed manager statement.
        if (!$docId || $docId>=(int)$item['input_id'] || array_diff_key($current,$ids)) return [];
        $json=json_encode($selected);
        return is_string($json)?Manager3TripAnswers::sourceRefs($json,$cursor,$cutoff):[];
    }

    /** Activity uses twelve indexed rows and no text. The separate private
     * comparison and residual pass consume bounded windows after scope
     * verification. No bare DATETIME can establish a recording instant. */
    public static function recent(PDO $pdo,array $scopes,bool $mysql,bool $offers=false,bool $detail=false): array
    {
        if (!$scopes || count($scopes)>($offers ? 16 : ($detail ? 32 : 200))) return [];
        $profiles=array_filter($scopes,static fn(array $item)=>$item['profile_id']!==null);
        $journalFields=$journalJoin='';
        if ($profiles) {
            if (!$mysql) new ModeledConversionStream($pdo);
            $hash=ModeledConversionStream::payloadHashSql($mysql,'message');
            $journalFields="x.source_status,x.platform,x.customer_key,x.conversation_id AS scope_id,j.observed_at_unix,
                CASE WHEN x.journal_id IS NOT NULL THEN $hash END AS digest,
                CASE WHEN LENGTH(j.snapshot_json)<=16384 THEN j.snapshot_json END AS snapshot,";
            $journalJoin="LEFT JOIN modeled_conversion_stream_versions j ON j.id=x.journal_id AND j.project_key='anytour'
                AND j.source_kind='message' AND j.source_id=s.id AND j.version_no=1";
        }
        $sender=$mysql ? 'CAST(c.manager_id AS BINARY)' : 'CAST(c.manager_id AS TEXT)';
        $index=$mysql ? ' FORCE INDEX (idx_messages_conversation)' : '';
        $width=($offers || $detail) ? 64 : 12;
        $slice="SELECT * FROM (SELECT id FROM messages$index WHERE conversation_id=? ORDER BY id DESC LIMIT $width) recent";
        $batch=implode(' UNION ALL ',array_fill(0,count($scopes),$slice));
        $open=Manager3ReadAccess::openPredicate($pdo);
        $limit=count($scopes)*$width;
        $offerColumns=$offers ? "CASE WHEN LENGTH(s.text)<=CASE WHEN s.sender_type='manager' THEN 32768 ELSE 4096 END
                THEN s.text END AS body,HEX(cc.external_chat_id)=HEX(c.external_chat_id)
                AND TRIM(c.external_chat_id)<>'' AND TRIM(cc.external_user_id)<>'' AS recipient," : '';
        if ($detail) $offerColumns="s.created_at AS local_date,c.last_message_at AS last_day,
                CASE WHEN s.direction='inbound' AND s.sender_type='customer' AND LENGTH(s.text)<=1024
                THEN s.text END AS body,HEX(cc.external_chat_id)=HEX(c.external_chat_id)
                AND TRIM(c.external_chat_id)<>'' AND TRIM(cc.external_user_id)<>'' AS recipient,";
        $ordinary=str_replace('m.text','s.text',Manager3TurnSignals::notRestartSql('m'));
        $customer="s.direction='inbound' AND s.sender_type='customer'";
        // Begin at the bounded ID slice. A join starting at the open
        // conversations can instead visit the entire message history.
        $join=$mysql ? 'STRAIGHT_JOIN' : 'CROSS JOIN';
        $versions=$mysql ? ' FORCE INDEX (uq_modeled_source_version)' : '';
        $q=$pdo->prepare("SELECT s.id,s.conversation_id AS cid,s.direction,s.sender_type,s.channel,
                c.customer_id,c.customer_channel_id,c.status,c.manager_id,c.source_id,c.channel AS platform_now,
                TRIM(s.external_message_id)<>'' AS delivered,s.sender_id IS NULL AS automated,
                s.sender_id=$sender AS owned, HEX(s.sender_id)=HEX(cc.external_user_id) AND TRIM(cc.external_user_id)<>'' AS peer,
                CASE WHEN $customer THEN TRIM(s.text)<>'' AND SUBSTR(TRIM(s.text),1,1)<>'/' END AS substantive,
                CASE WHEN $customer AND INSTR(s.text,'/')>0 THEN NOT $ordinary ELSE 0 END AS restart,
                CASE WHEN s.metadata_json IS NULL THEN '{}' WHEN LENGTH(s.metadata_json)<=8192 THEN s.metadata_json END AS meta,
                $offerColumns $journalFields x.journal_id,
                EXISTS (SELECT 1 FROM modeled_conversion_stream_versions v$versions WHERE v.project_key='anytour'
                    AND v.source_kind='message' AND v.source_id=s.id AND (x.journal_id IS NULL OR v.version_no>1)) AS conflict
            FROM (SELECT id FROM ($batch) page LIMIT $limit) turns $join messages s ON s.id=turns.id
            $join conversations c ON c.id=s.conversation_id
            $join customer_channels cc ON cc.id=c.customer_channel_id AND cc.customer_id=c.customer_id
                AND cc.project_key=c.project_key AND cc.channel=c.channel
            LEFT JOIN modeled_conversion_profile_sources x ON x.project_key='anytour' AND x.source_kind='message' AND x.source_id=s.id
            $journalJoin
            WHERE $open AND (c.lead_outcome IS NULL OR c.lead_outcome='open')");
        $q->execute(array_keys($scopes));
        $rows=[];
        while ($r=$q->fetch(PDO::FETCH_ASSOC)) $rows[(int)$r['cid']][(int)$r['id']]=$r;
        return $rows;
    }

    public static function verified(array $item,array $row,?int $at,?bool &$clockOmitted=null): bool
    {
        $clockOmitted=false;
        if ($row['conflict'] || $row['channel']!==$item['channel']) return false;
        if ($item['profile_id']===null) return $row['journal_id']===null;
        $jid=(int)$row['journal_id'];
        $observed=(int)$row['observed_at_unix'];
        $ref=$item['refs'][$jid] ?? null;
        if (!$ref || $row['source_status']!=='present' || $row['platform']!==$item['channel']
            || (string)$row['customer_key']!==(string)$item['customer_id'] || (string)$row['scope_id']!==(string)$item['id']
            || $ref['at']!==$observed || $ref['id']!==(int)$row['id'] || !$row['snapshot']) return false;
        $doc=json_decode($row['snapshot'],true,8);
        if (!is_array($doc) || ($doc['project_key'] ?? '')!=='anytour' || ($doc['platform'] ?? '')!==$item['channel']
            || (string)($doc['customer_key'] ?? '')!==(string)$item['customer_id']
            || (string)($doc['conversation_id'] ?? '')!==(string)$item['id']
            || ($doc['payload_sha256'] ?? '')!==$row['digest']) return false;
        if ($at!==null) {
            if ($at>$observed || (int)($doc['source_created_at_unix'] ?? 0)!==$at) return false;
            try {
                return Manager3TripAnswers::matchesSource($item['refs'],$jid,(int)$row['id'],$observed,$row['snapshot']);
            } catch (JsonException $invalidSnapshot) {
                return false;
            }
        }
        // This legacy timestamp cannot establish age. Bind only the immutable
        // source and payload to prove sender and direction, never its time.
        if (($doc['source_timestamp_basis'] ?? '')!=='database_session_timezone_to_unix'
            || ($doc['source_kind'] ?? '')!=='message' || (string)($doc['source_id'] ?? '')!==(string)$row['id']
            || ($doc['source_status'] ?? '')!=='present' || ($doc['payload_status'] ?? '')!=='copied'
            || !is_array($doc['payload'] ?? null)) return false;
        ksort($doc,SORT_STRING);
        ksort($doc['payload'],SORT_STRING);
        $canonical=json_encode($doc,JSON_UNESCAPED_SLASHES);
        if (!is_string($canonical) || !hash_equals($ref['hash'],hash('sha256',$canonical))) return false;
        // Match the exact omission test in profile_conversion_journal.py.
        // The imported date may explain a missing textual observation only.
        $wall=$doc['source_created_at_unix'] ?? null;
        $clockOmitted=is_int($wall) && ($wall<946684800 || $wall>$observed);
        return true;
    }

    /**
     * Only for unresolved priors after the regular bounded passes. A long
     * bot menu can hide a real question, and a request for a human is a
     * different observation from an enquiry. Neither authorizes an action.
     */
    public static function supplement(PDO $pdo,array $current,array $inputs,array $out,int $now,?array &$crmChecks=null): array
    {
        $crmChecks=[];
        if (!$current || count($current)>200 || $pdo->inTransaction()) return [];
        $allowed=$result=[];
        foreach ($current as $id=>$item) {
            $prior=$out[$id] ?? null;
            if (!$prior || $prior['source']!=='baseline' || !empty($prior['contextual'])
                || isset($prior['priced']) || isset($prior['budgeted']) || isset($prior['sales_check'])
                || isset($prior['confirmed_request']) || $item['excluded'] || !$item['latest_message_id']
                || (string)$item['inbound_id']!==(string)$item['input_id']
                || $item['channel']!==$item['last_channel']) continue;
            if (array_key_exists($id,$inputs)) {
                if (!is_array($inputs[$id])) continue;
                if (!self::bind($item,$inputs[$id])) {
                    if (!self::interruptedControl($item,$inputs[$id],$now)) continue;
                    $item['control_only']=true;
                }
            }
            $allowed[$id]=$item;
        }
        if (!$allowed) return [];
        $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
        try {
            $markers=null;
            $scopes=self::scopes($pdo,$allowed,$mysql,$now,$markers,false,true);
            foreach (array_chunk($scopes,32,true) as $page) {
                foreach (self::recent($pdo,$page,$mysql,false,true) as $id=>$rows) {
                    if (isset($page[$id]['document_observation'])) {
                        $review=self::documentReview($page[$id],$rows,$out[$id],$now);
                        if ($review===true) $crmChecks[$id]=['documents_sent'=>true,'excluded'=>true];
                        elseif ($review) $result[$id]=$review;
                        continue;
                    }
                    if (!empty($page[$id]['control_only'])) {
                        if ($check=self::control($page[$id],$rows,$now)) $crmChecks[$id]=['detached'=>true]+$check;
                        continue;
                    }
                    $excluded=false;
                    $value=self::trajectory($page[$id],$rows,$out[$id],$now,$excluded);
                    if ($value) $result[$id]=$value;
                    elseif ($excluded) $crmChecks[$id]=['excluded'=>true];
                    elseif ($check=self::crmCheck($page[$id],$rows,$now)) $crmChecks[$id]=$check;
                    elseif ($check=self::control($page[$id],$rows,$now)) $crmChecks[$id]=$check;
                }
            }
        } catch (PDOException $unavailable) {
            // Optional analysis cannot invalidate the admitted prior.
            return [];
        }
        return $result;
    }

    /** interrupted() may carry a neutral earlier turn without an ID.
     * Its preview and timing cannot stand in for the current control. */
    public static function interruptedControl(array $item,array $input,int $now): bool
    {
        $launch=$item['channel']==='telegram' && !empty($item['restart']);
        if ((!$launch && $item['channel']!=='max') || !$item['input_id']
            || ($input['ready_to_book'] ?? null)!==false || ($input['support'] ?? null)!==false
            || !array_key_exists('input_at',$input)
            || array_diff_key($input,['input_at'=>true,'ready_to_book'=>true,'support'=>true,'idea_preview'=>true,'evidence'=>true])
            || (isset($input['idea_preview']) && (!$launch || !is_string($input['idea_preview'])))) return false;
        $at=$input['input_at'];
        if (array_key_exists('evidence',$input)) {
            // The queue may attach the former question to interrupted().
            // It must corroborate its clock and precede this control.
            $hint=$input['evidence'];
            if (!is_int($hint['id']??null) || $hint['id']<1 || $hint['id']>=(int)$item['input_id']
                || !is_int($at) || ($hint['at']??null)!==$at || ($hint['interest']??null)!==null) return false;
        }
        return $at===null || (is_int($at) && $at>0 && $at<=($item['input_at'] ?? $now));
    }

    /** A frozen document flag is not a payment. An old rule can match
     * "готов" inside "подготовлю". Only a subsequent independently
     * verified customer turn may discount a prior after that template.
     * True denotes a current receipt for actual document delivery. */
    private static function documentReview(array $item,array $rows,array $base,int $now): array|bool
    {
        $obs=$item['document_observation'];
        if ($item['status']!=='manager' || !$item['manager_id'] || !empty($item['restart'])
            || !empty($item['receipt_failed']) || !in_array($item['channel'],['max','telegram'],true)
            || !preg_match('/\Ajournal:([1-9]\d*)\z/D',$obs['source_ref'],$match)
            || max(array_keys($rows))!==(int)$item['latest_message_id']) return false;
        $ref=$item['refs'][$match[1]]??null;
        $m=$rows[$ref['id']??0]??null;
        if (!$m || (string)$m['journal_id']!==$match[1] || $m['direction']!=='outbound'
            || $m['sender_type']!=='manager' || !$m['owned'] || !$m['recipient'] || !$m['delivered']
            || $m['platform_now']!==$item['channel'] || $ref['at']!==strtotime($obs['available_at'])) return false;
        foreach (['customer_id','customer_channel_id','status','manager_id','source_id'] as $field) {
            if ((string)$m[$field] !== (string)$item[$field]) return false;
        }
        $at=ConversationRecordClock::read($m['meta']);
        $meta=json_decode($m['meta']??'',true,32);
        if (!$at || $at!==strtotime($obs['occurred_at']) || !self::intact($item,$m,$meta,$now,$at,$omitted)
            || ($meta['type']??'message')!=='message' || !empty($meta['linked_message'])
            || !empty($meta['attachments']) || !empty($meta['is_bot'])) return false;
        if (array_key_exists('_manager_reply_boundary',$meta)) {
            $proof=$meta['_manager_reply_boundary'];
            if (($proof['version']??null)!==1 || count($proof)!==3 || !is_int($proof['customer_message_id']??null)
                || $proof['customer_message_id']<0 || $proof['customer_message_id']>=$ref['id']
                || !is_int($proof['request_event_id']??null) || $proof['request_event_id']<0) return false;
        }
        $body=json_decode($m['snapshot'],true,8)['payload']['text']??null;
        if (!is_string($body) || strlen($body)>8192) return false;
        if ($ref['id']===(int)$item['latest_message_id']) {
            // Only a literal final dispatch, never a promise, draft, or quote.
            return (bool)preg_match('~\A(?:(?:[а-яё-]{2,30},\s*)?(?:добрый (?:день|вечер)|доброе утро|здравствуйте)[!.]\s+)?'
                .'документы готовы[,!. ]+\s*(?:направил[аи]?|отправил[аи]?) (?:вам )?на (?:электронную )?почту[!. ]*\z~iuD',trim($body));
        }
        if ($ref['id']>=(int)$item['input_id'] || $item['input_at']<=$at) return false;
        // The template only explains the obsolete label. No earlier
        // offer, stage or intent contributes to the current estimate.
        foreach ($rows as $id=>$row) {
            if ($id<=$ref['id']) continue;
            $info=json_decode($row['meta']??'',true,32);
            if (!is_array($info) || in_array($info['type']??'',['start','bot_started'],true)
                || !empty($info['is_hidden']) || !empty($info['is_deleted']) || !empty($info['is_spam'])
                || $row['restart'] || $row['platform_now']!==$item['channel'] || $row['channel']!==$item['channel']
                || ($row['direction']==='inbound' && (!$row['peer'] || $row['sender_type']!=='customer'))
                || ($row['sender_type']==='manager' && !$row['owned'])) return false;
            if ($id===(int)$item['latest_message_id']) {
                $tailAt=ConversationRecordClock::read($row['meta']);
                if (!$tailAt || $tailAt<$item['input_at']
                    || !self::intact($item,$row,$info,$now,$tailAt,$omitted)) return false;
            }
        }
        $rest=preg_replace('~\bпосле\s+получения\s+(?:ваших\s+)?документов\s+я\s+подготовлю\s+договор\b~iu','',$body,-1,$n);
        if ($n!==1 || !is_string($rest) || preg_match('~(?:документ|ваучер)\pL*.{0,40}(?:отправлен|выдан|готов|на\s+почте)|(?:направляю|отправил\pL*).{0,40}(?:документ|ваучер)~isu',$rest)) return false;
        $turn=self::crmCheck($item,$rows,$now);
        if (!isset($turn['weight']) || $turn['weight']<=0 || $turn['weight']>=0.2) return false;
        $p=Manager3IdeaValue::general()['probability']*$turn['weight'];
        if ($p>=$base['probability']) return false;
        return ['probability'=>$p,'value_rub'=>(int)round($base['base_rub']*$p),
            'contextual'=>true,'history_only'=>true,'behavioural'=>true,'refinement'=>'procedure']+$base;
    }

    /** An authenticated launch or repeated form navigation can date a
     * session even when it contains no confirmed human enquiry. Return
     * only an age discount. Never carry form values or a previous trip. */
    private static function control(array $item,array $rows,int $now): array
    {
        $launch=$item['channel']==='telegram' && !empty($item['restart']);
        $mid=(int)$item['input_id'];
        if ((!$launch && $item['channel']!=='max') || !$mid || !isset($rows[$mid])) return [];
        krsort($rows,SORT_NUMERIC);
        $tail=reset($rows);
        if ((int)$tail['id']!==(int)$item['latest_message_id'] || $tail['platform_now']!==$item['channel']
            || !$tail['recipient'] || (!empty($item['receipt_failed']) && $tail['delivered'])) return [];
        foreach (['customer_id','customer_channel_id','status','manager_id','source_id'] as $key) {
            if ((string)$item[$key] !== (string)$tail[$key]) return [];
        }
        $last=$now;
        $first=null;
        $verified=false;
        foreach ($rows as $id=>$row) {
            $meta=json_decode($row['meta'] ?? '',true,32);
            $at=ConversationRecordClock::read($row['meta']);
            if (!self::intact($item,$row,$meta,$last,$at,$omitted) || $omitted || !empty($meta['linked_message'])
                || !empty($meta['is_bot'])) return [];
            $last=$at ?? $last;
            if ($row['direction']==='outbound') {
                if ($row['sender_type']==='manager') {
                    if (!$row['owned'] || $item['status']!=='manager') return [];
                    if (array_key_exists('_manager_reply_boundary',$meta)) {
                        $proof=$meta['_manager_reply_boundary'];
                        if (($proof['version'] ?? null)!==1 || count($proof)!==3
                            || !in_array($proof['customer_message_id'] ?? null,[0,$mid],true)
                            || !is_int($proof['request_event_id'] ?? null) || $proof['request_event_id']<0) return [];
                    }
                } elseif (!$row['automated'] || !in_array($row['sender_type'],['system','ai','bot'],true)) return [];
                continue;
            }
            $source=$meta['source_key'] ?? null;
            if ($row['direction']!=='inbound' || $row['sender_type']!=='customer' || !$row['peer']
                || !$row['delivered'] || !is_string($source) || trim($source)==='') return [];
            if ($first===null && ($id!==$mid || (string)$at!==(string)$item['input_at'])) return [];
            $body=$row['body'] ?? '';
            if ($launch) {
                if (!$row['restart'] || !in_array($meta['type'] ?? 'message',['message','start'],true)
                    || !preg_match('/\A\/start(?:\s+[a-z0-9_-]{1,512})?\z/iD',trim($body))) return [];
                $verified=true;
                break;
            }
            if (($meta['type'] ?? '')!=='callback' || !self::formControl($body)) return [];
            if ($first!==null) {
                $verified=$first===$source;
                break;
            }
            $first=$source;
        }
        if (!$verified) return [];
        $at=ConversationRecordClock::read($rows[$mid]['meta']);
        $anchor=$item['anchor'] ?? null;
        if ($anchor && !($anchor['id']===$mid && $anchor['at']===$at)
            && (isset($item['pending_activity']) || $anchor['id']>=$mid || $anchor['at']>($at ?? $now))) return [];
        $zone=new DateTimeZone('Europe/Moscow');
        if ($at!==null) {
            $day=(new DateTimeImmutable('@'.$at))->setTimezone($zone)->format('Y-m-d');
            $age=self::decay($now-$at);
        } else {
            $day=self::crmDay($item,$rows[$mid],$tail,$now);
            if (!$day) return [];
            $today=(new DateTimeImmutable('@'.$now))->setTimezone($zone)->setTime(0,0);
            $days=$today->diff(new DateTimeImmutable($day,$zone))->days;
            $age=0.1/(1+max(0,$days-1)/14);
        }
        return ['input_id'=>$mid,'at'=>$at,'local_date'=>$day,'control'=>($launch ? 0.005 : 0.00325)*$age];
    }

    private static function formControl(string $raw): bool
    {
        $wrapped=CallbackGeneration::parse($raw);
        if ($wrapped && CallbackGeneration::wrap($wrapped['payload'],$wrapped['generation'])!==$raw) return false;
        return preg_match('/\A(?:show_tours|tours_checked|start_search|ai_start|search_options|restart'
            .'|(?:edit|back)_(?:params|tourists|city|country|pick_city|pick_country|adults|child|stars|meal|nights|date|calendar|check|phone)'
            .'|pick_(?:city|country)_(?:[1-9]\d*|other)|adults_[1-6]|child_[0-3]|star_[1-5]|meal_(?:[3457]|999)'
            .'|nights_(?:6_8|9_11|12_14|other)|pick_date_\d{2}_\d{2}_\d{4}|month_change_\d{2}\.\d{4})\z/D',
            $wrapped['payload'] ?? $raw)===1;
    }

    /** An incomplete chain cannot establish an exchange. Recheck only
     * the customer's exact latest turn, with the same scope and immutable
     * source requirements. No body, quote or request details leave here.
     * Positive evidence remains conditional on an independent CRM fact. */
    private static function crmCheck(array $item,array $rows,int $now): array
    {
        $mid=(int)$item['input_id'];
        $r=$rows[$mid] ?? null;
        $tail=$rows[(int)$item['latest_message_id']] ?? null;
        if (!$r || !$tail || max(array_keys($rows))!==(int)$tail['id'] || !$r['recipient']
            || $r['sender_type']!=='customer' || $r['direction']!=='inbound' || !$r['peer']
            || !$r['delivered'] || $r['restart'] || $r['platform_now']!==$item['channel'] || $r['body']===null) return [];
        foreach (['customer_id','customer_channel_id','status','manager_id','source_id'] as $key) {
            if ((string)$item[$key] !== (string)$r[$key]) return [];
        }
        $at=ConversationRecordClock::read($r['meta']);
        $meta=json_decode($r['meta'] ?? '',true,32);
        if ((string)$at!==(string)$item['input_at'] || !self::intact($item,$r,$meta,$now,$at,$omitted)
            || !self::personal($item,$r,$meta,$at,$omitted) || ($meta['type'] ?? 'message')!=='message') return [];
        if ($item['channel']==='website') {
            require_once __DIR__.'/WebsiteSessionService.php';
            if (($meta['source_key'] ?? null)!==WebsiteSessionService::sourceKey()) return [];
        }
        $kind=Manager3TurnSignals::classify($r['body'],$meta);
        $interest=Manager3IdeaInterest::classify($r['body'],$meta);
        if (in_array($kind,['support','declined'],true) || $interest==='decline') return ['excluded'=>true];
        if (!is_string($meta['source_key'] ?? null) || trim($meta['source_key'])===''
            || (isset($item['anchor']) && ($item['anchor']['id']!==$mid || $item['anchor']['at']!==$at))
            || ($tail['sender_type']==='manager' && !$tail['owned'])) return [];
        $recency=$at===null ? 0.1*self::oldDayDiscount($r['local_date'],$tail,$now) : self::decay($now-$at);
        if ($at===null && ($r['observed_at_unix'] ?? null)>0 && $r['observed_at_unix']<$now) {
            $recency=min($recency,self::decay($now-$r['observed_at_unix']));
        }
        $check=['input_id'=>$mid,'at'=>$at,'weight'=>0.10*self::interestWeight($interest)*$recency];
        if ($at===null && !$omitted && ($day=self::crmDay($item,$r,$tail,$now))!==null) $check['local_date']=$day;
        return $check;
    }

    /** The caller has already authenticated the exact customer turn.
     * Permit ordering by calendar day only when the tail, conversation
     * and any immutable source timestamps independently agree. */
    private static function crmDay(array $item,array $r,array $tail,int $now): ?string
    {
        $day=self::matchingDay($r['local_date'],$tail);
        if (!$day || !$tail['recipient']) return null;
        $tailAt=ConversationRecordClock::read($tail['meta']);
        $meta=json_decode($tail['meta'] ?? '',true,32);
        if (!self::intact($item,$tail,$meta,$now,$tailAt,$omitted) || $omitted) return null;
        if ($tail['id']!==$r['id'] && ($tail['direction']!=='outbound'
            || ($tail['sender_type']==='manager' ? !$tail['owned']
                : (!$tail['automated'] || !in_array($tail['sender_type'],['system','ai','bot'],true))))) return null;
        $zone=new DateTimeZone('Europe/Moscow');
        $local=static fn(int $at)=>(new DateTimeImmutable('@'.$at))->setTimezone($zone)->format('Y-m-d');
        if ($day>$local($now) || ($tailAt!==null && $local($tailAt)!==$day)) return null;
        if ($item['profile_id']!==null) {
            foreach ([$r,$tail] as $source) {
                $snapshot=json_decode($source['snapshot'] ?? '',true,8);
                $wall=$snapshot['source_created_at_unix'] ?? null;
                if (!is_int($wall) || $wall<946684800 || $wall>$source['observed_at_unix']
                    || $source['observed_at_unix']>$now || $local($wall)!==$day) return null;
            }
        }
        return $day;
    }

    private static function interestWeight(?string $interest): float
    {
        return match ($interest) {
            'pause','price','courtesy','ping'=>0.40,
            'booking','offer','request'=>1.12,
            default=>1.0,
        };
    }

    private static function trajectory(array $item,array $rows,array $base,int $now,bool &$excluded): ?array
    {
        krsort($rows,SORT_NUMERIC);
        $tail=reset($rows);
        if (!$tail['recipient'] || (int)$tail['id']!==(int)$item['latest_message_id']
            || $tail['platform_now']!==$item['channel']) return null;
        foreach (['customer_id','customer_channel_id','status','manager_id','source_id'] as $key) {
            if ((string)$item[$key] !== (string)$tail[$key]) return null;
        }
        $last=$now;
        $activity=$boundary=$previous=$interest=$handoffAt=$observed=null;
        $turns=$switches=$sends=0;
        $activityDay=$handoffDay=null;
        $inbound=$menu=$handoff=$unverifiedControl=$unconfirmed=$entry=false;
        // A failed receipt can be a changed owner, an altered journal, or
        // just a missing external ID. Only the last case is recoverable,
        // and only the independent inbound may then affect the estimate.
        if (!empty($item['receipt_failed']) && (!$item['manager_tail'] || $tail['delivered'])) return null;
        foreach ($rows as $mid=>$r) {
            $meta=json_decode($r['meta'] ?? '',true,32);
            $at=ConversationRecordClock::read($r['meta']);
            $type=$meta['type'] ?? 'message';
            $linked=$meta['linked_message'] ?? null;
            if (!self::intact($item,$r,$meta,$last,$at,$clockOmitted)) return null;
            $last=$at ?? $last;
            if ($r['sender_type']==='customer' && $r['direction']==='inbound') {
                if (!$r['peer'] || !$r['delivered'] || (!$inbound && ($mid!==(int)$item['input_id']
                    || (string)$at!==(string)$item['input_at']))) return null;
                if ($item['channel']==='website') {
                    require_once __DIR__.'/WebsiteSessionService.php';
                    if (($meta['source_key'] ?? '')!==WebsiteSessionService::sourceKey()) return null;
                }
                $inbound=true;
                if ($unconfirmed && ($mid!==(int)$item['input_id'] || $type!=='message'
                    || !is_string($meta['source_key'] ?? null) || trim($meta['source_key'])==='')) return null;
                if ($type==='callback') {
                    if ($linked || !is_string($meta['source_key'] ?? null) || trim($meta['source_key'])==='') return null;
                    $menu=true;
                    if ($clockOmitted || ($item['profile_id']!==null
                        && empty($item['omissions']['action_or_unknown_message_type']))) $unverifiedControl=true;
                    if (!$handoff && !$turns && self::requestsManager($r['body'] ?? '')) {
                        $handoff=true;
                        $handoffAt=$at;
                        $handoffDay=$r['local_date'];
                    }
                    continue;
                }
                if ($r['restart'] || in_array($type,['start','bot_started'],true)) {
                    $newer=$turns || $handoff || ($menu && $sends);
                    if ($newer && $boundary!==$mid) break;
                    // An older launch need only be authenticated if an
                    // owner response explicitly references it. Do not
                    // discard genuine turns that followed that response.
                    if ((!$newer && $mid!==(int)$item['input_id']) || $linked || !empty($meta['is_bot'])
                        || $item['channel']==='website' || !in_array($boundary,[null,0,$mid],true)
                        || !is_string($meta['source_key'] ?? null) || trim($meta['source_key'])===''
                        || !preg_match('/\A\/start(?:\s+[a-z0-9_-]{1,512})?\z/iD',trim($r['body'] ?? ''))
                        || ($item['profile_id']!==null && !isset($item['evidence']['message:journal:'.$r['journal_id']])
                            && empty($item['omissions']['action_or_unknown_message_type']))) return null;
                    $boundary=null;
                    if ($newer) break;
                    // A standalone evidence hint can belong to the trip
                    // that ended at this launch. It supplies no current
                    // input, timing or demand. Never detach pending work.
                    if (isset($item['anchor']) && !isset($item['pending_activity'])
                        && $item['anchor']['id']<$mid && $item['anchor']['at']<=($at ?? $now)) {
                        unset($item['anchor']);
                    }
                    // Stop at the launch. A later owner receipt belongs
                    // to the current session and keeps its own clock.
                    if ($sends && ($at===null || $activity!==null) && !$clockOmitted) {
                        $menu=true;
                        break;
                    }
                    $entry=true;
                    $activity=$at;
                    $activityDay=$r['local_date'];
                    $observed=$r['observed_at_unix'] ?? null;
                    $sends=0;
                    break;
                }
                if (!self::personal($item,$r,$meta,$at,$clockOmitted)) return null;
                if (!$turns && isset($item['anchor']) && ($item['anchor']['id']!==$mid || $item['anchor']['at']!==$at)) return null;
                if ($boundary!==null && $boundary!==$mid) return null;
                $boundary=null;
                if (!$turns) {
                    $text=$r['body'] ?? '';
                    $kind=Manager3TurnSignals::classify($text,$meta);
                    $interest=Manager3IdeaInterest::classify($text,$meta);
                    if (in_array($kind,['support','declined'],true) || $interest==='decline') {
                        $excluded=true;
                        return null;
                    }
                }
                ++$turns;
            } elseif ($r['direction']==='outbound' && $type==='message' && empty($meta['is_bot']) && !$linked) {
                if (in_array($r['sender_type'],['system','ai','bot'],true)) {
                    if (!$r['automated']) return null;
                    if (isset($item['pending_activity']) && $mid===(int)$item['latest_message_id'] && $r['sender_type']!=='system') {
                        if (isset($meta['ghost_bot_reply_for'])) return null;
                        if (array_key_exists('ghost_handoff_ack_for',$meta)) {
                            if (ManagerGhostHandoff::target($r['meta'],$mid)!==$item['anchor']['id']) return null;
                        } elseif (!isset($item['interrupted']) && !isset($item['handoff_at'])) return null;
                    }
                    continue;
                }
                if ($r['sender_type']!=='manager' || !$r['owned'] || $item['status']!=='manager') return null;
                if (!$r['delivered']) {
                    if ($at===null && $item['input_at']===null && !array_key_exists('_manager_reply_boundary',$meta)) continue;
                    if ($inbound || $sends || !$item['input_id']) return null;
                    if (array_key_exists('_manager_reply_boundary',$meta)) {
                        $proof=$meta['_manager_reply_boundary'];
                        if (($proof['version'] ?? null)!==1 || count($proof)!==3
                            || ($proof['customer_message_id'] ?? null)!==(int)$item['input_id']
                            || !is_int($proof['request_event_id'] ?? null) || $proof['request_event_id']<0) return null;
                    }
                    $unconfirmed=true;
                    continue;
                }
                if ($unconfirmed) return null;
                if (!$inbound && isset($item['pending_activity'])) return null;
                if (array_key_exists('_manager_reply_boundary',$meta)) {
                    $proof=$meta['_manager_reply_boundary'];
                    $target=$proof['customer_message_id'] ?? null;
                    if (($proof['version'] ?? null)!==1 || count($proof)!==3 || !is_int($target) || $target<0 || $target>=$mid
                        || !is_int($proof['request_event_id'] ?? null) || $proof['request_event_id']<0
                        || ($boundary!==null && $target!==$boundary)) return null;
                    $boundary=$target;
                }
                ++$sends;
            } else return null;
            if ($previous===null) {
                $activity=$at;
                $activityDay=$r['local_date'];
                $observed=$r['observed_at_unix'] ?? null;
            } elseif ($previous!==$r['sender_type']) ++$switches;
            $previous=$r['sender_type'];
            if ($turns>=6 || ($turns && $unconfirmed)) break;
        }
        if (($item['input_id'] && !$inbound) || ($boundary!==null && $boundary!==0) || (!$turns && isset($item['anchor']))) return null;
        if (!$entry && !$turns && ($unverifiedControl || (!$sends && !$handoff))) return null;
        if (!$entry && !$turns && !$sends) {
            $activity=$handoffAt;
            $activityDay=$handoffDay;
        }
        $code=match(true) {
            $entry=>'entry',
            $unconfirmed=>'inquiry',
            !$turns=>$sends ? 'delivery' : 'handoff',
            $activity===null=>$sends ? 'legacy_exchange' : 'legacy_customer',
            default=>$sends ? 'exchange' : 'customer',
        };
        // Same conservative participation weights as the short window.
        // Repeated back-and-forth is stronger than a single long monologue.
        $factor=$turns ? ($sends ? 0.30 : 0.20) : ($sends ? 0.10 : 0.04);
        if ($entry) $factor=0.005;
        if ($menu) $factor*=0.65;
        if ($turns) {
            $factor*=1+0.07*$turns+0.04*min(4,$switches);
            $factor*=self::interestWeight($interest);
        }
        // A journal observation bounds how long ago this action took
        // place. It cannot date it precisely or make old activity fresher.
        $recency=$activity!==null ? self::decay($now-$activity) : 0.10;
        if ($activity===null) {
            if ($observed && $observed<$now) $recency=min($recency,self::decay($now-$observed));
            $recency*=self::oldDayDiscount($activityDay,$tail,$now);
        }
        $p=round(min($base['probability'],Manager3IdeaValue::general()['probability'])*$factor*$recency,6);
        if ($p<=0 || $p>=$base['probability']) return null;
        return ['probability'=>$p,'value_rub'=>(int)round($base['base_rub']*$p),
            'contextual'=>true,'behavioural'=>true,'history_only'=>true,'refinement'=>$code]+$base;
    }

    private static function requestsManager(string $action): bool
    {
        if ($action==='source_choice_manager') return true;
        $wrapped=CallbackGeneration::parse($action);
        if ($wrapped && CallbackGeneration::wrap($wrapped['payload'],$wrapped['generation'])!==$action) return false;
        return in_array($wrapped['payload'] ?? $action,['manager_request','manager_after_tours'],true);
    }

    private static function matchingDay(?string $date,array $tail): ?string
    {
        require_once __DIR__.'/Manager3IdeaObligations.php';
        $day=Manager3IdeaObligations::calendarDay($date);
        if (!$day || $day<'2000-01-01' || $day!==Manager3IdeaObligations::calendarDay($tail['local_date'])
            || $day!==Manager3IdeaObligations::calendarDay($tail['last_day'])) return null;
        return $day;
    }

    /** Discount the undated prior per 30 days of inactivity. Require
     * agreement of the last verified action, tail and conversation day,
     * with two whole days of slack. Never synthesize a Unix timestamp. */
    private static function oldDayDiscount(?string $date,array $tail,int $now): float
    {
        $day=self::matchingDay($date,$tail);
        if (!$day) return 1.0;
        $zone=new DateTimeZone('Europe/Moscow');
        $today=(new DateTimeImmutable('@'.$now))->setTimezone($zone)->setTime(0,0);
        if ($day>=$today->format('Y-m-d')) return 1.0;
        $days=(new DateTimeImmutable($day,$zone))->diff($today)->days;
        return 1.0/sqrt(1+intdiv(max(0,$days-2),30));
    }

    private static function decay(int $age): float
    {
        $active=min($age,Manager3IdeaValue::ACTIVITY_WINDOW);
        return pow(0.5,$active/(5*86400))/sqrt(1+($age-$active)/(5*86400));
    }

    private static function intact(array $item,array $r,$meta,int $last,?int $at,?bool &$clockOmitted): bool
    {
        $linked=$meta['linked_message'] ?? null;
        return is_array($meta) && (!array_key_exists('_recorded_clock',$meta) || $at!==null) && $at<=$last
            && ($meta['project_key'] ?? 'anytour')==='anytour' && empty($meta['is_deleted']) && empty($meta['is_hidden'])
            && empty($meta['is_spam']) && !isset($meta['edited_at']) && empty($meta['forwarded']) && empty($meta['is_forwarded'])
            && empty($meta['forward_origin']) && (!$linked || ($linked['type'] ?? '')==='reply')
            && self::verified($item,$r,$at,$clockOmitted);
    }

    private static function personal(array $item,array $r,array $meta,?int $at,bool $clockOmitted): bool
    {
        $type=$meta['type'] ?? 'message';
        if (!in_array($type,['message','contact'],true) || !empty($meta['is_bot']) || !$r['substantive']) return false;
        if ($item['profile_id']===null || $item['empty_observation']
            || isset($item['evidence']['message:journal:'.$r['journal_id']])) return true;
        // Actions are deliberately omitted by the journal adapter. Require
        // both an explicit omission and a match on the immutable message.
        $action=$type==='contact' || ($at===null && !array_key_exists('type',$meta));
        $omitted=$clockOmitted ? !empty($item['omissions']['source_clock_unresolved'])
            : $action && !empty($item['omissions']['action_or_unknown_message_type']);
        return $omitted && empty($meta['linked_message']);
    }

    private static function estimate(array $item,array $rows,array $base,int $now): ?array
    {
        krsort($rows,SORT_NUMERIC);
        $rows=array_values($rows);
        if ((int)$rows[0]['id']!==(int)$item['latest_message_id'] || $rows[0]['platform_now']!==$item['channel']) return null;
        foreach (['customer_id','customer_channel_id','status','manager_id','source_id'] as $key) {
            if ((string)$item[$key] !== (string)$rows[0][$key]) return null;
        }
        $last=$now;
        $activity=$boundary=null;
        $sent=$handoff=$contact=$navigation=$inbound=$legacyControl=false;
        $turns=0;
        foreach ($rows as $offset=>$r) {
            $meta=json_decode($r['meta'] ?? '',true,32);
            $at=ConversationRecordClock::read($r['meta']);
            $mid=(int)$r['id'];
            $type=$meta['type'] ?? 'message';
            $linked=$meta['linked_message'] ?? null;
            if (!self::intact($item,$r,$meta,$last,$at,$clockOmitted)) break;
            $last=$at ?? $last;
            if ($r['sender_type']==='customer' && $r['direction']==='inbound') {
                if (!$r['peer'] || !$r['delivered'] || (!$inbound && ($mid!==(int)$item['input_id']
                    || (string)$at!==(string)$item['input_at']))) break;
                $inbound=true;
                // MAX's callback may carry the bot flag of the *enclosing*
                // message. Neither this nor a native restart proves interest.
                // Pass a recorded control only to find a separately proved
                // human turn. Its clock cannot restart the decay interval.
                if (in_array($type,['start','bot_started'],true) || ($type==='message' && $r['restart'])) {
                    // A more recent verified control plus an independent
                    // receipt must survive this older session boundary.
                    if (!$turns && !$navigation) return null;
                    break;
                }
                if ($type==='callback') {
                    if ($turns || $linked
                        || ($item['profile_id']===null && (!is_string($meta['source_key'] ?? null)
                            || trim($meta['source_key'])===''))) break;
                    $navigation=true;
                    // A long menu can fill the window. A verified owner send
                    // after the last callback proves only one-way activity,
                    // dated solely by the receipt when available. Native
                    // rows were checked for absence of any tracked source.
                    if ($sent && $boundary===null && ($at===null || $activity!==null) && !$clockOmitted
                        && $type==='callback' && is_string($meta['source_key'] ?? null) && trim($meta['source_key'])!==''
                        && ($item['profile_id']===null ? $mid===(int)$item['input_id']
                            : !empty($item['omissions']['action_or_unknown_message_type']))) $legacyControl=true;
                    continue;
                }
                // Linked replies keep quoted bodies in metadata. Only the
                // author's own nonempty message is considered. A native
                // contact is an action, never a phone or a price feature.
                if (!self::personal($item,$r,$meta,$at,$clockOmitted)) break;
                if (!$turns) {
                    if ((isset($item['anchor']) && ($item['anchor']['id']!==$mid || $item['anchor']['at']!==$at))
                        || ($boundary!==null && $boundary!==$mid)) return null;
                    if (!$sent) $activity=$at;
                    $contact=$type==='contact';
                }
                ++$turns;
                if ($turns>=5) break;
                continue;
            }
            if ($r['direction']!=='outbound' || $type!=='message' || !empty($meta['is_bot']) || $linked) break;
            if ($r['sender_type']==='manager') {
                if (!$r['owned'] || $item['status']!=='manager') break;
                // An old mirror without an external receipt is never an
                // answer. Only an independently confirmed customer message
                // can still establish participation in an undated archive.
                if (!$r['delivered']) {
                    if ($at!==null || $item['input_at']!==null || !$item['input_id'] || $inbound) break;
                    continue;
                }
                if (!$sent && !$inbound) {
                    if (isset($item['pending_activity'])) break;
                    if (array_key_exists('_manager_reply_boundary',$meta)) {
                        $proof=$meta['_manager_reply_boundary'];
                        $unbound=!$item['input_id'] && $proof===['version'=>0,'customer_message_id'=>0,'request_event_id'=>0];
                        if (!$unbound && (($proof['version'] ?? null)!==1 || !is_int($proof['customer_message_id'] ?? null)
                            || $proof['customer_message_id']<0 || $proof['customer_message_id']>(int)$item['input_id'])) break;
                        $boundary=$proof['customer_message_id'];
                    }
                    $sent=true;
                    $activity=$at;
                }
                continue;
            }
            if (!in_array($r['sender_type'],['system','ai'],true) || !$r['automated']) break;
            if ($offset===0 && $r['sender_type']==='ai' && isset($item['pending_activity'])) {
                $target=ManagerGhostHandoff::target($r['meta'],$mid);
                if (isset($meta['ghost_bot_reply_for']) || (array_key_exists('ghost_handoff_ack_for',$meta)
                    && $target!==$item['anchor']['id'])) break;
                $handoff=$target!==null || (isset($item['handoff_at']) && $item['handoff_at']===$at);
                if (!$handoff && !isset($item['interrupted'])) break;
            }
        }
        if (!$turns && (!$sent || isset($item['anchor']) || ($item['input_id'] && !($navigation && ($boundary===0 || $legacyControl))))) return null;
        // Conservative ranking priors, not measured conversion rates. A
        // one-sided send carries less weight than a two-way exchange. Missing
        // clocks have a separate low weight. Real clocks use the existing
        // five-day half-life, then continue decreasing beyond the active
        // window without reviving the earlier request or rounding p to zero.
        $factor=$sent ? ($turns ? 0.30 : 0.10) : 0.20;
        if ($navigation) $factor*=0.65;
        if ($contact) $factor*=0.70;
        if ($handoff) $factor*=0.90;
        $factor*=1+$turns*0.07;
        $recency=$activity!==null ? self::decay($now-$activity) : 0.10;
        $p=round($base['probability']*$factor*$recency,6);
        return ['probability'=>$p,'value_rub'=>(int)round($base['base_rub']*$p),
            'contextual'=>true,'behavioural'=>true,'history_only'=>true]+$base;
    }
}
