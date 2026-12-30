<?php
declare(strict_types=1);

/**
 * Last resort for an already admitted general forecast. This projection
 * knows participation and delivery only. No trip, intent, historic amount,
 * contact permission, or action is inferred from silence.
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

    /** Recheck scope and current profile. A missing profile is native only
     * when no source for this subject has entered the profile index. */
    public static function scopes(PDO $pdo,array $allowed,bool $mysql,int $now,?array &$admittedMarkers=null): array
    {
        if (!$allowed || count($allowed)>200 || $pdo->inTransaction()) return [];
        [$latest,$denied]=Manager3IdeaValue::profileScopeSql($mysql);
        [, $tracked]=Manager3IdeaValue::profileScopeSql($mysql,true);
        $open=Manager3ReadAccess::openPredicate($pdo);
        $owner=InternalOwnerDialogueScope::conversationSql('c');
        $marks=implode(',',array_fill(0,count($allowed),'?'));
        $doc="CASE WHEN LENGTH(p.profile_json)<=131072 AND JSON_VALID(p.profile_json) THEN p.profile_json ELSE '{}' END";
        $fields="JSON_EXTRACT($doc,'$.access_status','$.subject','$.profile.prediction_at','$.semantic_prediction',
            '$.deal_value_prediction','$.source_references','$.profile.observation_input.evidence')";
        // Pages of older native conversations often have no profile at
        // all. Still recheck both indexed frontiers. The all-source test
        // includes every denial and avoids a second probe of the same key.
        $profileColumns='NULL AS profile_id';
        $join='';
        $admitted="$latest IS NULL AND NOT $tracked";
        if (array_filter(array_column($allowed,'profile_id'))) {
            $profileColumns="p.id AS profile_id,p.journal_cursor,p.observed_at_unix,
                CASE WHEN p.id IS NOT NULL THEN $fields END AS parts";
            if ($admittedMarkers===null) $profileColumns.=",JSON_EXTRACT($doc,'$.coverage.errors') AS omissions";
            $join="LEFT JOIN modeled_conversion_profile_versions p ON p.id=$latest";
            $admitted="CASE WHEN p.id IS NULL THEN NOT $tracked ELSE NOT $denied END";
        }
        $index=$mysql ? ' FORCE INDEX (idx_conversation_events_conversation)' : '';
        $messages=$mysql ? ' FORCE INDEX (idx_messages_conversation)' : '';
        $markers=$admittedMarkers===null ? '' : "(SELECT m.id FROM messages m$messages WHERE m.conversation_id=c.id
                ORDER BY m.id DESC LIMIT 1) AS frontier,";
        $recipient=$admittedMarkers===null ? '' : "AND EXISTS (SELECT 1 FROM customer_channels cc
                WHERE cc.id=c.customer_channel_id AND cc.customer_id=c.customer_id
                AND cc.project_key=c.project_key AND cc.channel=c.channel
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
                if (!is_array($parts) || count($parts)!==7 || $parts[0]!=='allowed') continue;
                $subject=['project_key'=>'anytour','platform'=>$item['channel'],'customer_key'=>(string)$item['customer_id'],
                    'conversation_id'=>(string)$id];
                // Incomplete evidence must not hide an otherwise admitted
                // send from the denominator. This set grants no text access.
                if ($admittedMarkers!==null && empty($parts[3]['outcome_observations']) && empty($parts[4]['payment_hold_observed'])) {
                    foreach ($subject as $k=>$v) if (($parts[1][$k] ?? null)!==$v) continue 2;
                    $admittedMarkers[$id]=true;
                }
                if (!is_array($parts[6]) || !array_is_list($parts[6])) continue;
                $packet=['access_status'=>'allowed','subject'=>$parts[1],'profile'=>['prediction_at'=>$parts[2]],
                    'semantic_prediction'=>$parts[3],'deal_value_prediction'=>$parts[4]];
                $check=ModeledConversionValueRegistry::predictionFields($packet);
                $p=$check['semantic_prediction']['value'];
                if ($check['prediction_subject']!==$subject || !is_array($p)
                    || !in_array($p['status'],['predicted','insufficient_context'],true)
                    || $p['journal_cursor']!==(string)$r['journal_cursor']
                    || strtotime($p['profile_prediction_at'])!==(int)$r['observed_at_unix']
                    || strtotime($p['frozen_at'])>$now || $p['outcome_observations']) continue;
                $money=ModeledConversionDealValue::saved($packet);
                if (!$money || $money['payment_hold_observed']) continue;
                // This gate may outlive the forecast horizon. A previous
                // prediction, price, journey or timing never enters estimate().
                $refs=json_encode($parts[5]);
                if ($refs===false) continue;
                $item['refs']=Manager3TripAnswers::sourceRefs($refs,(int)$r['journal_cursor'],strtotime($p['input_cutoff_at']));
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
            $scopes[$id]=$item;
        }
        return $scopes;
    }

    /** Activity uses twelve indexed rows and no text. The separate private
     * comparison consumes a larger bounded window after scope verification.
     * Keep invalid rows as barriers. Neither projection uses bare DATETIME. */
    public static function recent(PDO $pdo,array $scopes,bool $mysql,bool $offers=false): array
    {
        if (!$scopes || count($scopes)>($offers ? 16 : 200)) return [];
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
        $width=$offers ? 64 : 12;
        $slice="SELECT * FROM (SELECT id FROM messages$index WHERE conversation_id=? ORDER BY id DESC LIMIT $width) recent";
        $batch=implode(' UNION ALL ',array_fill(0,count($scopes),$slice));
        $open=Manager3ReadAccess::openPredicate($pdo);
        $limit=count($scopes)*$width;
        $offerColumns=$offers ? "CASE WHEN LENGTH(s.text)<=CASE WHEN s.sender_type='manager' THEN 32768 ELSE 4096 END
                THEN s.text END AS body,HEX(cc.external_chat_id)=HEX(c.external_chat_id)
                AND TRIM(c.external_chat_id)<>'' AND TRIM(cc.external_user_id)<>'' AS recipient," : '';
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
            if (!is_array($meta) || (array_key_exists('_recorded_clock',$meta) && $at===null) || $at>$last
                || ($meta['project_key'] ?? 'anytour')!=='anytour'
                || !empty($meta['is_deleted']) || !empty($meta['is_hidden']) || !empty($meta['is_spam'])
                || isset($meta['edited_at']) || !empty($meta['forwarded']) || !empty($meta['is_forwarded'])
                || !empty($meta['forward_origin']) || ($linked && ($linked['type'] ?? '')!=='reply')
                || !self::verified($item,$r,$at,$clockOmitted)) break;
            $last=$at ?? $last;
            if ($r['sender_type']==='customer' && $r['direction']==='inbound') {
                if (!$r['peer'] || !$r['delivered'] || (!$inbound && ($mid!==(int)$item['input_id']
                    || (string)$at!==(string)$item['input_at']))) break;
                $inbound=true;
                // MAX's callback may carry the bot flag of the *enclosing*
                // message. Neither this nor a native restart proves interest.
                // Pass a recorded control only to find a separately proved
                // human turn. Its clock cannot restart the decay interval.
                if (in_array($type,['callback','start','bot_started'],true) || ($type==='message' && $r['restart'])) {
                    if ($turns || $linked || ($type!=='callback' && !empty($meta['is_bot']))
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
                if (!in_array($type,['message','contact'],true) || !empty($meta['is_bot']) || !$r['substantive']) break;
                if ($item['profile_id']!==null && !$item['empty_observation']
                    && !isset($item['evidence']['message:journal:'.$r['journal_id']])) {
                    // The journal adapter deliberately excludes actions from
                    // textual evidence. Require both the reported omission
                    // and an independent match on this immutable message.
                    $action=$type==='contact' || ($at===null && !array_key_exists('type',$meta));
                    $omitted=$clockOmitted ? !empty($item['omissions']['source_clock_unresolved'])
                        : $action && !empty($item['omissions']['action_or_unknown_message_type']);
                    if (!$omitted || $linked) break;
                }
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
        $recency=0.10;
        if ($activity!==null) {
            $age=$now-$activity;
            $active=min($age,Manager3IdeaValue::ACTIVITY_WINDOW);
            $recency=pow(0.5,$active/(5*86400))/sqrt(1+($age-$active)/(5*86400));
        }
        $p=round($base['probability']*$factor*$recency,6);
        return ['probability'=>$p,'value_rub'=>(int)round($base['base_rub']*$p),
            'contextual'=>true,'behavioural'=>true,'history_only'=>true]+$base;
    }
}
