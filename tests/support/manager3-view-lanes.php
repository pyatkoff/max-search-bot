<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli' || !function_exists('preparedReplyFixture')) exit;

(static function():void {
    require_once dirname(__DIR__,2).'/services/DialogueReviewReadService.php';
    require_once dirname(__DIR__,2).'/services/DialogueReviewMcpAdapter.php';
    require_once dirname(__DIR__,2).'/services/Manager3InboxSnapshot.php';
    $pdo=preparedReplyFixture();
    preparedReplyPortraitSchema($pdo);
    $now=time();
    $utc=gmdate('Y-m-d H:i:s',$now-1200);
    $stamp=$pdo->quote(json_encode(ConversationRecordClock::stamp([],$now-1200)));
    $button=$pdo->quote(json_encode(ConversationRecordClock::stamp(['type'=>'callback'],$now-1200)));
    $people=$channels=$messages=$requests=[];
    foreach (range(301,408) as $id) {
        $handoff=$id>=303 && $id<=354;
        $text=$id<=302?'Трансфер не приехал':($handoff?'Кнопка':'Подберите тур на двоих');
        $metadata=$handoff?$button:$stamp;
        if ($handoff) $requests[]="($id,$id,'waiting_manager','customer',$stamp,'$utc')";
        $people[]="($id,10,$id,'anytour',0,'telegram','manager',1,'$utc','$utc','chat$id')";
        $channels[]="($id,10,'anytour','telegram','guest$id','chat$id')";
        $messages[]="($id,$id,'inbound','customer','$text','telegram','$utc',$metadata)";
    }
    $pdo->mutate("ALTER TABLE conversations ADD COLUMN lead_outcome VARCHAR(32);
        ALTER TABLE conversations ADD COLUMN updated_at VARCHAR(19);
        ALTER TABLE conversation_events ADD COLUMN actor_id VARCHAR(40);
        ALTER TABLE customer_channels ADD COLUMN external_chat_id VARCHAR(80);
        UPDATE conversations SET status='ai' WHERE id=101;
        INSERT INTO conversations(id,customer_id,customer_channel_id,project_key,source_id,channel,status,manager_id,
            started_at,last_message_at,external_chat_id) VALUES ".implode(',',$people).";
        INSERT INTO customer_channels VALUES ".implode(',',$channels).";
        INSERT INTO conversation_events(id,conversation_id,event_type,actor_type,payload_json,created_at)
            VALUES ".implode(',',$requests).";
        INSERT INTO messages(id,conversation_id,direction,sender_type,text,channel,created_at,metadata_json)
            VALUES ".implode(',',$messages));
    $reader=new DialogueReviewReadService($pdo,static fn()=>$now,static fn()=>str_repeat('k',32));
    $connection=str_repeat('a',32);
    $read=static fn(?string $cursor=null)=>$reader->inventory(2,$connection,
        $cursor===null?[]:['cursor'=>$cursor,'limit'=>37]);
    $start=$read();
    $all=$start['manager3_ideas']['all_cursor']??null;
    preparedReplyCheck('Only explicit current reads can sample the entire Ideas order',is_string($all));
    $personal=$read($start['manager3_views']['start_cursor'])['manager3_views']['managers'][0]['ideas_cursor'];
    $top=$read($start['manager3_ideas']['start_cursor']);
    preparedReplyCheck('Ordinary inventory and the commercial sample do not enumerate extra feeds',
        !isset($start['coverage']['feed_counts']) && !isset($top['coverage']['feed_counts'])
        && !isset($start['coverage']['self_search_ids']) && !isset($top['coverage']['self_search_ids']));
    $audit=$start['manager3_ideas']['audit_cursor']??null;
    preparedReplyCheck('Only an explicit signed forecast inventory can return per-dialogue classifications',
        is_string($audit) && !isset($start['coverage']['forecast_audit']) && !isset($top['coverage']['forecast_audit'])
        && !isset($read($personal)['coverage']['forecast_audit']) && !isset($read($all)['coverage']['forecast_audit']));
    $cursor=$audit;
    $sizes=$classified=[];
    $adapter=new DialogueReviewMcpAdapter($pdo,$reader);
    do {
        $part=$adapter->call('list_current_dialogues',['cursor'=>$cursor,'limit'=>50],2,$connection);
        $sizes[]=$part['returned'];
        $items=$part['coverage']['forecast_audit'];
        $signals=$part['coverage']['sales_attention']??null;
        preparedReplyCheck('Only the private audit carries one bounded sales signal per admitted dialogue',
            is_array($signals) && array_is_list($signals) && count($signals)===count($items)
            && !array_diff($signals,['','booking','soon','request','offer','handoff','quote'])
            && !isset($top['coverage']['sales_attention']) && !isset($start['coverage']['sales_attention']));
        $valid=$part['coverage']['order']==='manager3_audit' && array_is_list($items)
            && $part['coverage']['population']==='current_authorized_anytour_max_telegram_manager_or_waiting_manager'
            && count($items)===$part['returned'] && !$part['coverage']['transcripts_returned']
            && $part['coverage']['transcripts_read'] && !isset($part['manager3_ideas'])
            && !$part['database_writes'] && !$part['customer_sends'] && !$part['read_markers_changed'];
        foreach ($part['dialogues'] as $i=>$row) {
            $valid=$valid && array_keys($row)===array_keys($start['dialogues'][0])
                && array_keys($items[$i])===['before','after','priority'];
            $classified[$row['dialogue_id']]=$items[$i];
        }
        preparedReplyCheck('Forecast inventory preserves the ordinary row shape and exposes no amounts, scores or identities',
            $valid && !preg_match('/expected_rub|value_rub|priority_score|priority_band|sort|PRIVATE/',json_encode($part['coverage'])));
        $cursor=$part['next_cursor'];
    } while ($cursor);
    preparedReplyCheck('Every assigned native row is covered once across full pages, including service and button-only rows',
        $sizes===[50,50,8] && array_keys($classified)===range(408,301)
        && $classified[408]['before']==='individual' && $classified[301]['before']==='excluded'
        && $classified[301]['after']==='excluded' && $classified[304]['before']!=='individual');
    $sales=array_map('strval',range(355,408));
    preparedReplyCheck('The first ten sales exclude service-only requests without skipping dual-purpose cards',
        !$top['has_more'] && $top['coverage']['positions']===range(1,10)
        && !isset($top['coverage']['sales_comparison'])
        && array_column($top['dialogues'],'dialogue_id')===array_slice($sales,0,10));
    foreach (['manager3_all'=>$all,'manager3_view'=>$personal] as $order=>$cursor) {
        $sections=$sizes=[];
        do {
            $part=$read($cursor);
            $sizes[]=$part['returned'];
            preparedReplyCheck('Only the first ranked slice reports feed counts, with each dual-purpose card counted once in all',
                count($sizes)===1
                    ? ($part['coverage']['feed_counts']??null)===['all'=>108,'urgent'=>108,'sale'=>54,'review'=>0,'watch'=>0]
                        && ($part['coverage']['self_search_ids']??null)===[]
                    : !isset($part['coverage']['feed_counts']) && !isset($part['coverage']['self_search_ids']));
            $valid=$part['coverage']['order']===$order && !isset($part['manager3_ideas'])
                && $part['coverage']['transcripts_read'] && !$part['coverage']['transcripts_returned'];
            $comparison=$part['coverage']['sales_comparison']??null;
            $valid=$valid && ($order==='manager3_all' ? $comparison===null :
                $comparison===array_map(static fn($section)=>$section==='active'?'same':'',$part['coverage']['sections']));
            foreach ($part['dialogues'] as $i=>$row) {
                $section=$part['coverage']['sections'][$i];
                $sections[$section][]=$row['dialogue_id'];
                $valid=$valid && $part['coverage']['positions'][$i]===count($sections[$section])
                    && $part['coverage']['idea_lanes'][$i]===($section==='active'?'both':'urgent')
                    && !isset($row['idea_reason']) && !isset($row['idea_lane']);
            }
            preparedReplyCheck('Independent positions survive private slices and the second Ideas page',$valid);
            if (count($sizes)===3) {
                preparedReplyCheck('Fifty concrete requests and fifty urgent cases share the first hundred slots',
                    count($sections['active'])===50 && count($sections['urgent'])===50 && $part['has_more']);
            }
            $cursor=$part['next_cursor'];
        } while ($cursor);
        preparedReplyCheck('Each authorized row appears once in its primary section',
            $sizes===[37,37,26,8] && $sections['active']===$sales && $sections['urgent']===array_map('strval',range(301,354)));
    }
    // A native return to search has no active sales position. Its ID shares
    // the same 50-row read budget and is never an independent read grant.
    require_once dirname(__DIR__,2).'/services/ManagerRequestService.php';
    $stampAt=static fn(int $offset,array $fields)=>$pdo->quote(json_encode(ConversationRecordClock::stamp($fields,$now-1200+$offset)));
    $request=$stampAt(0,['source'=>'manager_dispatch','trip_after_message_id'=>800]);
    $cancel=$stampAt(2,['reason'=>'handoff_cancelled']);
    $startText=$stampAt(0,['type'=>'message']);
    $wait=$stampAt(1,['has_buttons'=>true]);
    $back=$stampAt(2,['type'=>'callback']);
    $search=$stampAt(3,['type'=>'callback']);
    $confirmation=$pdo->quote(ManagerRequestService::onlineMessageText());
    $resumed=gmdate('Y-m-d H:i:s',$now-1198);
    // Both indexed fixture columns are TEXT, so MySQL needs explicit prefix lengths.
    $eventKeys=PreparedReplyPdo::$mysqlFixture?'event_type(64),created_at(19)':'event_type,created_at';
    $pdo->mutate("CREATE TABLE manager_send_attempts(conversation_id INTEGER,state TEXT,updated_at TEXT);
        CREATE INDEX idx_conversation_events_type ON conversation_events($eventKeys);
        INSERT INTO conversation_sources(id,is_active,primary_group_id,fallback_mode) VALUES(8,1,80,'none');
        INSERT INTO customer_channels VALUES(800,10,'anytour','max','guest800','chat800');
        INSERT INTO conversations(id,customer_id,customer_channel_id,project_key,source_id,channel,status,lead_stage_key,
            started_at,last_message_at,external_chat_id) VALUES(800,10,800,'anytour',0,'max','ai','new','$utc','$utc','chat800');
        INSERT INTO conversation_events(id,conversation_id,event_type,actor_type,payload_json,created_at) VALUES
            (800,800,'waiting_manager','customer',$request,'$utc'),(802,800,'ai_resumed','customer',$cancel,'$resumed');
        INSERT INTO messages(id,conversation_id,direction,sender_type,sender_id,external_message_id,channel,text,metadata_json) VALUES
            (800,800,'inbound','customer','guest800','x','max','Подключите менеджера',$startText),
            (801,800,'outbound','ai',NULL,NULL,'max',$confirmation,$wait),
            (802,800,'inbound','customer','guest800','y','max','back_check',$back),
            (803,800,'inbound','customer','guest800','z','max','g1_0123abcd_show_tours',$search)");
    $watch=$adapter->call('list_current_dialogues',['cursor'=>$all,'limit'=>49],2,$connection);
    $full=$adapter->call('list_current_dialogues',['cursor'=>$all,'limit'=>50],2,$connection);
    preparedReplyCheck('A scoped search ID uses the last available slot without displacing a ranked dialogue',
        $watch['returned']===49 && $watch['coverage']['feed_counts']===['all'=>109,'urgent'=>108,'sale'=>54,'review'=>0,'watch'=>1]
        && $watch['coverage']['self_search_ids']===['800'] && $full['returned']===50
        && $full['coverage']['self_search_ids']===[] && $read($personal)['coverage']['self_search_ids']===['800']);
    $calls=0;
    $race=new DialogueReviewReadService($pdo,static fn()=>$now,static function()use(&$calls,$pdo) {
        if (++$calls===2) $pdo->mutate("UPDATE conversations SET source_id=8 WHERE id=800");
        return str_repeat('k',32);
    });
    $rejected=false;
    try { $race->inventory(2,$connection,['cursor'=>$personal]); }
    catch (DialogueReviewReadException $e) { $rejected=$e->reason==='source_changed'; }
    $narrow=$read($personal)['coverage'];
    preparedReplyCheck('Losing routing access during review withholds the page and removes the private search ID on retry',
        $rejected && $narrow['feed_counts']['watch']===0 && $narrow['self_search_ids']===[]
        && $read($all)['coverage']['self_search_ids']===['800'] && !$pdo->sourceWriteAttempts && !$pdo->cacheWrites);
    $pdo->mutate("UPDATE conversations SET is_test=1 WHERE id=800");
    // Keep an ordinary UI card without a matching native channel. The
    // inventory must not fill that position with a lower-ranked result.
    $pdo->mutate("UPDATE conversations SET status='ai' WHERE id>357 OR id BETWEEN 305 AND 354;
        UPDATE conversations SET customer_channel_id=NULL WHERE id=356");
    $short=$read($start['manager3_ideas']['start_cursor']);
    $complete=$read($all);
    preparedReplyCheck('Fewer than ten available sales leave gaps and never include support to fill the sample',
        $short['coverage']['positions']===[1,3] && array_column($short['dialogues'],'dialogue_id')===['355','357']
        && $complete['coverage']['positions']===[1,3,1,2,3,4]
        && $complete['coverage']['sections']===['active','active','urgent','urgent','urgent','urgent']);
    $pdo->mutate("UPDATE conversations SET manager_id=NULL,status='waiting_manager' WHERE id=357");
    $shared=$read($personal);
    $filtered=$read($audit);
    preparedReplyCheck('The forecast inventory includes shared unassigned work but excludes AI and unmatched native contacts',
        array_column($filtered['dialogues'],'dialogue_id')===['357','355','304','303','302','301']
        && !$filtered['dialogues'][0]['assigned'] && !$filtered['has_more']
        && count($filtered['coverage']['forecast_audit'])===6);
    preparedReplyCheck('The private comparison covers a shared unassigned sale and preserves native gaps without exposing scores',
        $shared['coverage']['sales_comparison']===['same','same','','','','']
        && array_column($shared['dialogues'],'dialogue_id')===['355','357','301','302','303','304']
        && !$shared['dialogues'][1]['assigned']
        && !preg_match('/expected_rub|value_rub|priority_score|priority_band|sort/',json_encode($shared['coverage'])));
    $front=array_column(Manager3IdeaFeed::page($pdo,1,'manager',gmdate('Y-m-d H:i:s',$now)),null,'id');
    $sharedCards=[$front[355],$front[357]];
    $different=$sharedCards;
    ++$different[1]['sort'][0];
    preparedReplyCheck('Even one ruble of difference in an otherwise equal shared priority is detected',
        Manager3IdeaFeed::compareSales($pdo,2,$different,$now)===[355=>'same',357=>'different']);
    $pdo->mutate("INSERT INTO messages(id,conversation_id,direction,sender_type,text,channel,created_at,metadata_json)
        VALUES(500,355,'inbound','customer','Уточню бюджет','telegram','$utc',$stamp)");
    preparedReplyCheck('A new latest message during the comparison invalidates only the changed dialogue',
        Manager3IdeaFeed::compareSales($pdo,2,$sharedCards,$now)===[355=>'changed',357=>'same']);
    $reject=static function(callable $call):bool {
        try { $call(); } catch (DialogueReviewReadException $e) { return in_array($e->reason,['forbidden','stale_cursor'],true); }
        return false;
    };
    preparedReplyCheck('The full review requires the same administrator, connection, grant and current cursor',
        $reject(fn()=>$reader->inventory(1,$connection,['cursor'=>$all]))
        && $reject(fn()=>$reader->inventory(2,str_repeat('b',32),['cursor'=>$all]))
        && $reject(fn()=>$read('m3.'.substr($all,3)))
        && $reject(fn()=>(new DialogueReviewReadService($pdo,static fn()=>$now,static fn()=>str_repeat('k',32),historyAudit:true))
            ->inventory(2,$connection,['cursor'=>$all]))
        && !$pdo->sourceWriteAttempts && !$pdo->cacheWrites);
    $future=new DialogueReviewReadService($pdo,static fn()=>$now+DialogueReviewReadService::CURSOR_TTL+1,static fn()=>str_repeat('k',32));
    preparedReplyCheck('Forecast review is unavailable for another actor, connection, mode or expired cursor',
        $reject(fn()=>$reader->inventory(1,$connection,['cursor'=>$audit]))
        && $reject(fn()=>$reader->inventory(2,str_repeat('b',32),['cursor'=>$audit]))
        && $reject(fn()=>$read('m3.'.substr($audit,3)))
        && $reject(fn()=>$future->inventory(2,$connection,['cursor'=>$audit]))
        && $reject(fn()=>(new DialogueReviewReadService($pdo,static fn()=>$now,static fn()=>str_repeat('k',32),forecastReview:true))
            ->inventory(2,$connection,['cursor'=>$audit]))
        && $reject(fn()=>(new DialogueReviewReadService($pdo,static fn()=>$now,static fn()=>str_repeat('k',32),historyAudit:true))
            ->inventory(2,$connection,['cursor'=>$audit])));
    $pdo->mutate("INSERT INTO customer_channels VALUES(601,10,'anytour','max','guest601','chat601'),
        (602,10,'anytour','website','guest602','chat602');
        INSERT INTO conversations(id,customer_id,customer_channel_id,project_key,source_id,channel,status,manager_id,
            started_at,last_message_at,external_chat_id,is_test) VALUES
            (601,10,601,'anytour',0,'max','manager',1,'$utc','$utc','chat601',0),
            (602,10,602,'anytour',0,'website','manager',1,'$utc','$utc','chat602',0),
            (603,10,601,'anytour',0,'max','manager',1,'$utc','$utc','chat601',1),
            (604,10,601,'anytour',0,'max','closed',1,'$utc','$utc','chat601',0),
            (1,10,301,'anytour',0,'telegram','manager',1,'$utc','$utc','chat301',0)");
    $sparse=$read($audit);
    preparedReplyCheck('Quiet MAX rows without messages remain visible while test, website, owner and closed rows stay outside',
        array_column($sparse['dialogues'],'dialogue_id')===['601','357','355','304','303','302','301']
        && $sparse['dialogues'][0]['latest_message_id']==='0' && $sparse['dialogues'][0]['platform']==='max');
    $calls=0;
    $race=new DialogueReviewReadService($pdo,static fn()=>$now,static function()use(&$calls,$pdo) {
        if (++$calls===2) $pdo->mutate("INSERT INTO conversation_events(id,conversation_id,event_type) VALUES(700,357,'test')");
        return str_repeat('k',32);
    });
    $rejected=false;
    try { $race->inventory(2,$connection,['cursor'=>$audit]); }
    catch (DialogueReviewReadException $e) { $rejected=$e->reason==='source_changed'; }
    preparedReplyCheck('A new event during the private audit withholds the entire page even if the category stays unchanged',
        $rejected && !$pdo->inTransaction() && !$pdo->sourceWriteAttempts && !$pdo->cacheWrites);
    $calls=0;
    $race=new DialogueReviewReadService($pdo,static fn()=>$now,static function()use(&$calls,$pdo) {
        if (++$calls===2) $pdo->mutate("UPDATE managers SET is_active=0 WHERE id=2");
        return str_repeat('k',32);
    });
    $rejected=false;
    try { $race->inventory(2,$connection,['cursor'=>$audit]); }
    catch (DialogueReviewReadException $e) { $rejected=$e->reason==='permission_changed'; }
    preparedReplyCheck('Revoking current access before release withholds all forecast classifications',
        $rejected && !$pdo->inTransaction() && !$pdo->sourceWriteAttempts && !$pdo->cacheWrites);
    $pdo->mutate("UPDATE managers SET is_active=1 WHERE id=2; UPDATE conversations SET status='ai'");
    $empty=$read($audit);
    preparedReplyCheck('An empty audit never reads the wider native population for forecasts',
        $empty['dialogues']===[] && $empty['coverage']['forecast_audit']===[]
        && !$empty['coverage']['transcripts_read'] && !$empty['has_more'] && $empty['next_cursor']===null);
    $pdo->mutate("UPDATE conversations SET is_test=0,source_id=0 WHERE id=800");
    $quiet=$read($personal);
    preparedReplyCheck('After the human queue is exhausted a valid search remains visible without inventing a sale',
        !$quiet['has_more'] && $quiet['dialogues']===[] && $quiet['coverage']['self_search_ids']===['800']
        && $quiet['coverage']['feed_counts']===['all'=>1,'urgent'=>0,'sale'=>0,'review'=>0,'watch'=>1]);
    $pdo->mutate("UPDATE conversations SET id=2 WHERE id=800;
        UPDATE conversation_events SET conversation_id=2 WHERE conversation_id=800;
        UPDATE messages SET conversation_id=2 WHERE conversation_id=800");
    preparedReplyCheck('The internal owner exclusion also applies to an otherwise eligible search',
        $read($personal)['coverage']['self_search_ids']===[] && $read($all)['coverage']['self_search_ids']===[]);
})();
