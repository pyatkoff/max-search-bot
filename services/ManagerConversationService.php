<?php
require_once __DIR__ . '/ConversationDb.php';
require_once __DIR__ . '/ConversationRecordClock.php';
require_once __DIR__ . '/ConversationControlService.php';
require_once __DIR__ . '/ProjectAccessService.php';
require_once __DIR__ . '/ProjectMaxConnection.php';
require_once __DIR__ . '/RoutingAccessService.php';
require_once __DIR__ . '/ManagerConversationAccessPolicy.php';
require_once __DIR__ . '/ManagerReadService.php';
require_once __DIR__ . '/ManagerAuthService.php';
require_once __DIR__ . '/ManagerDeliveryStateService.php';
require_once __DIR__ . '/SalesPipelineService.php';
require_once __DIR__ . '/ManagerCallbackPresentationService.php';
require_once __DIR__ . '/ManagerHandoffCancellationViewService.php';
require_once __DIR__ . '/TourChoiceService.php';
require_once __DIR__ . '/ManagerReplyQueueService.php';
require_once __DIR__ . '/ManagerMessageMaterials.php';

class ManagerConversationService
{
    /** Display only; stored text and server-side search remain unchanged. */
    private static function lastMessageAction(array $row): ?array
    {
        $text = (string)($row['last_text'] ?? '');
        return ManagerCallbackPresentationService::fromMessage([
            'text' => $text,
            'direction' => $row['last_direction'] ?? '',
            'sender_type' => $row['last_sender_type'] ?? '',
            'metadata_json' => $row['last_metadata_json'] ?? null,
        ]);
    }

    private static function resolveProject(int $managerId, string $projectKey=''): string
    {
        $projectKey=trim($projectKey);
        if($projectKey==='')$projectKey=ProjectAccessService::defaultProjectKey($managerId);
        return ProjectAccessService::canAccess($managerId,$projectKey)?$projectKey:'';
    }

    private static function latestManagerRequestSql(string $conversationAlias='c'): string
    {
        return "(SELECT MAX(er.created_at) FROM conversation_events er WHERE er.conversation_id={$conversationAlias}.id AND er.event_type='waiting_manager')";
    }

    private static function awaitingFirstReplySql(string $conversationAlias='c',?string $request=null): string
    {
        $request??=self::latestManagerRequestSql($conversationAlias);
        return "({$conversationAlias}.status='manager' AND {$request} IS NOT NULL AND NOT EXISTS (SELECT 1 FROM messages mr WHERE mr.conversation_id={$conversationAlias}.id AND mr.direction='outbound' AND mr.sender_type='manager' AND mr.created_at>={$request}))";
    }

    /** Read state is independent of a recorded manager reply. Callbacks are not customer messages. */
    public static function awaitingManagerReplySql(string $conversationAlias='c',bool $mysql=true): string
    {
        return ManagerReplyQueueService::neededSql($conversationAlias,$mysql);
    }

    private static function formatWaitAge(int $seconds): string
    {
        $seconds=max(0,$seconds);
        if($seconds<60)return '⏱ Без ответа <1 мин';
        $minutes=(int)floor($seconds/60);
        if($minutes<60)return '⏱ Без ответа '.$minutes.' мин';
        $hours=(int)floor($minutes/60);$rest=$minutes%60;
        return '⏱ Без ответа '.$hours.' ч'.($rest>0?' '.$rest.' мин':'');
    }

    /** One canonical lifecycle/ownership predicate, also used by saved unions. */
    private static function queuePredicate(string $queue,int $managerId,bool $isAdmin,array &$args,bool $rawWaiting=false,bool $aggregateWaiting=false): string
    {
        if($queue==='attention'||$queue==='waiting'){
            $mysql=ConversationDb::connection()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
            $sql=$rawWaiting?"((c.status='waiting_manager' AND c.manager_id IS NULL) OR ".self::awaitingFirstReplySql('c').')':ManagerReplyQueueService::neededSql('c',$mysql,$aggregateWaiting);
            if($queue==='waiting'||!$isAdmin){$sql.=' AND (c.manager_id IS NULL OR c.manager_id=?)';$args[]=$managerId;}
            return '('.$sql.')';
        }
        if($queue==='requested'){
            $sql=self::latestManagerRequestSql('c').' IS NOT NULL';
            if(!$isAdmin){$sql.=' AND (c.manager_id IS NULL OR c.manager_id=?)';$args[]=$managerId;}
            return '('.$sql.')';
        }
        if($queue==='mine'){array_push($args,'manager',$managerId);return '(c.status=? AND c.manager_id=?)';}
        if($queue==='closed'){$args[]='closed';return 'c.status=?';}
        $args[]='closed';$sql='c.status<>?';
        if(!$isAdmin){$sql.=' AND (c.manager_id IS NULL OR c.manager_id=?)';$args[]=$managerId;}
        return '('.$sql.')';
    }

    public static function list(int $managerId, string $queue='waiting', int $limit=100, string $projectKey='*', string $managerFilter='', string $leadStageKey='', int $leadTagId=0, array $personalFilters=[], ?array &$pageMetadata=null): array
    {
        return self::listRows($managerId,$queue,$limit,$projectKey,$managerFilter,$leadStageKey,$leadTagId,$personalFilters,$pageMetadata,false);
    }

    /** Pipeline candidates retain access, ordering and search facts; sales presentation is page-only. */
    public static function listPipelineCandidates(int $managerId,string $queue,string $projectKey='*',string $managerFilter='',string $leadStageKey='',int $leadTagId=0): array
    {
        $pageMetadata=null;
        return self::listRows($managerId,$queue,200,$projectKey,$managerFilter,$leadStageKey,$leadTagId,[],$pageMetadata,false,false,true);
    }

    /** Internal queue counters retain the list's candidate/routing rules, without display data. */
    public static function queueCountRows(int $managerId,string $queue,string $projectKey='*'): array
    {
        if(!in_array($queue,['waiting','requested','mine'],true))throw new InvalidArgumentException('Invalid counter queue');
        $pageMetadata=null;
        return self::listRows($managerId,$queue,200,$projectKey,'','',0,[],$pageMetadata,true);
    }

    /** Notification unread keeps its prior raw lifecycle population; a decision is not reading. */
    public static function notificationWaitingRows(int $managerId,string $projectKey='*'): array
    {
        return self::listRows($managerId,'waiting',200,$projectKey,'','',0,[],$pageMetadata,true,true);
    }

    private static function listRows(int $managerId,string $queue,int $limit,string $projectKey,string $managerFilter,string $leadStageKey,int $leadTagId,array $personalFilters,?array &$pageMetadata,bool $countsOnly,bool $rawWaiting=false,bool $deferSalesProjection=false): array
    {
        RoutingAccessService::ensureSchema();ManagerReadService::ensureSchema();
        $manager=ManagerAuthService::byId($managerId);if(!$manager)return[];$isAdmin=ManagerAuthService::isAdmin($manager);
        $limit=max(1,min(200,$limit));$where=['c.is_test=0'];$args=[];
        if($projectKey==='*' || trim($projectKey)===''){
            $projects=ProjectAccessService::projectsForManager($managerId);
            $keys=array_values(array_filter(array_map(static function($p){return (string)($p['project_key']??'');},$projects)));
            if(!$keys)return[];$where[]='c.project_key IN ('.implode(',',array_fill(0,count($keys),'?')).')';foreach($keys as $key)$args[]=$key;
        }else{
            $projectKey=self::resolveProject($managerId,$projectKey);if($projectKey==='')return[];$where[]='c.project_key=?';$args[]=$projectKey;
        }
        $mysql=ConversationDb::connection()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
        $materializeBoundary=ManagerReplyQueueService::supportsCorrelatedBoundary(ConversationDb::connection());
        // Ordinary Waiting checks assigned histories before the cap. Use Mine's
        // single legacy event lookup in both its filter and wait clock.
        $aggregateWaiting=$queue==='waiting'&&!$rawWaiting&&!$personalFilters&&$mysql&&$materializeBoundary;
        $queues=$personalFilters['queues']??null;
        if(array_key_exists('queues',$personalFilters)){
            if(!is_array($queues)||!array_is_list($queues)||!$queues||count($queues)>4||count(array_unique($queues,SORT_REGULAR))!==count($queues))throw new InvalidArgumentException('Invalid personal queues');
            $parts=[];
            foreach($queues as $selectedQueue){
                if(!is_string($selectedQueue)||!in_array($selectedQueue,['waiting','mine','all','closed'],true))throw new InvalidArgumentException('Invalid personal queue');
                $parts[]=self::queuePredicate($selectedQueue,$managerId,$isAdmin,$args);
            }
            $where[]='('.implode(' OR ',$parts).')';
            // A union has one newest-first bounded page, never one page per queue.
            $queue=count($queues)===1?$queues[0]:'personal';
        }else $where[]=self::queuePredicate($queue,$managerId,$isAdmin,$args,$rawWaiting,$aggregateWaiting);

        if($isAdmin && $queue!=='mine'){
            $managerFilter=trim($managerFilter);
            if($managerFilter==='unassigned'){$where[]='c.manager_id IS NULL';}
            elseif($managerFilter==='mine'){$where[]='c.manager_id=?';$args[]=$managerId;}
            elseif(ctype_digit($managerFilter) && (int)$managerFilter>0){$where[]='c.manager_id=?';$args[]=(int)$managerFilter;}
        }
        if($isAdmin && $queue==='mine' && $queues!==null){
            // Personal conditions always intersect the external manager filter.
            // Ordinary Mine keeps its historical global-filter behavior.
            $managerFilter=trim($managerFilter);
            if($managerFilter==='unassigned'||(ctype_digit($managerFilter)&&(int)$managerFilter>0&&(int)$managerFilter!==$managerId))$where[]='1=0';
        }

        $leadStageKey=trim($leadStageKey);
        if($leadStageKey!==''){$where[]='c.lead_stage_key=?';$args[]=$leadStageKey;}
        if($leadTagId>0){$where[]='EXISTS (SELECT 1 FROM conversation_lead_tags clt_filter WHERE clt_filter.conversation_id=c.id AND clt_filter.tag_id=?)';$args[]=$leadTagId;}

        // Account preference owner supplies values only, never arbitrary SQL.
        // Select the one collection before the existing bounded candidate page.
        if($personalFilters){
            if(array_diff(array_keys($personalFilters),['queues','channels','source_ids','channel','source_id','reply_needed','ids']))throw new InvalidArgumentException('Invalid personal filters');
            foreach(['channels'=>3,'source_ids'=>100] as $field=>$max){
                if(!array_key_exists($field,$personalFilters))continue;
                $values=$personalFilters[$field];
                if(!is_array($values)||!array_is_list($values)||count($values)>$max||count(array_unique($values,SORT_REGULAR))!==count($values))throw new InvalidArgumentException('Invalid personal '.$field);
                foreach($values as $value){
                    if($field==='channels'&&(!is_string($value)||!in_array($value,['max','telegram','website'],true)))throw new InvalidArgumentException('Invalid personal channel');
                    if($field==='source_ids'&&(!is_int($value)||$value<=0))throw new InvalidArgumentException('Invalid personal source');
                }
                if($values){$where[]=($field==='channels'?'c.channel':'c.source_id').' IN ('.implode(',',array_fill(0,count($values),'?')).')';array_push($args,...$values);}
            }
            $channel=$personalFilters['channel']??'';
            if(!in_array($channel,['','max','telegram','website'],true))throw new InvalidArgumentException('Invalid personal channel');
            if($channel!==''){$where[]='c.channel=?';$args[]=$channel;}
            $source=$personalFilters['source_id']??0;
            if(!is_int($source)||$source< -1)throw new InvalidArgumentException('Invalid personal source');
            if($source>0){$where[]='c.source_id=?';$args[]=$source;}
            elseif($source===-1)$where[]='(c.source_id IS NULL OR c.source_id<=0)';
            if(isset($personalFilters['reply_needed'])&&!is_bool($personalFilters['reply_needed']))throw new InvalidArgumentException('Invalid personal reply filter');
            if(!empty($personalFilters['reply_needed']))$where[]=self::awaitingManagerReplySql('c',$mysql);
            if(array_key_exists('ids',$personalFilters)){
                $ids=$personalFilters['ids'];
                if(!is_array($ids)||!array_is_list($ids)||count($ids)>2000)throw new InvalidArgumentException('Invalid personal IDs');
                foreach($ids as $id)if(!is_int($id)||$id<=0)throw new InvalidArgumentException('Invalid personal ID');
                if(!$ids)$where[]='1=0';
                else{$where[]='c.id IN ('.implode(',',array_fill(0,count($ids),'?')).')';array_push($args,...$ids);}
            }
        }

        $mid=(int)$managerId;
        $requestSql=self::latestManagerRequestSql('c');
        $awaitingSql=self::awaitingFirstReplySql('c');
        $aggregateLegacyRequest=$queue==='mine'&&$mysql&&$materializeBoundary;
        $replySql=ManagerReplyQueueService::neededSql('c',$mysql,$aggregateLegacyRequest);
        $replyProjection='CASE WHEN '.$replySql.' THEN 1 ELSE 0 END';
        $currentWaitOrder=in_array($queue,['waiting','attention'],true)&&!$rawWaiting;
        if(!$isAdmin)$where[]=RegionalRoutingScopeService::candidatePredicate($managerId,'c',$args,(array)($manager['projects']??[]));
        $whereSql=implode(' AND ',$where);
        $orderSql=$currentWaitOrder?'(reply_wait_started_unix IS NULL) ASC,reply_wait_started_unix ASC':(($queue==='attention'||$queue==='waiting')?'COALESCE(manager_request_at,c.last_message_at,c.started_at) ASC':($queue==='requested'?'manager_request_at DESC':($queue==='mine'?'awaiting_manager_reply DESC,COALESCE(c.last_message_at,c.started_at) DESC':'COALESCE(c.last_message_at,c.started_at) DESC')));
        // A projection's row width may change a database sort plan. Resolve
        // equal timestamps identically before the cap in list and counters.
        if(in_array($queue,['waiting','attention','requested','mine'],true))$orderSql.=',c.id '.(in_array($queue,['waiting','attention'],true)?'ASC':'DESC');
        $fromSql='FROM conversations c JOIN customers cu ON cu.id=c.customer_id';
        $predicateSql=' WHERE '.$whereSql;
        if($queue==='mine'){
            // Rank every eligible assignment before the cap, then annotate only
            // that page. Reuse its exact reply rank rather than evaluating it again.
            $rankedSql='SELECT c.id,'.$replyProjection.' AS awaiting_manager_reply FROM conversations c JOIN customers cu ON cu.id=c.customer_id WHERE '.$whereSql.' ORDER BY '.$orderSql.' LIMIT 200';
            if($mysql&&$deferSalesProjection&&!$countsOnly){
                // Native paired evidence: compute the legacy request clock once
                // after the unchanged cap. Preserve the current reply policy.
                $rankedSql='SELECT ranked.id,ranked.awaiting_manager_reply,'.self::latestManagerRequestSql('ranked')
                    .' AS manager_request_at FROM ('.$rankedSql.') ranked LIMIT 200';
                $requestSql='inbox_page.manager_request_at';
                $awaitingSql=self::awaitingFirstReplySql('c',$requestSql);
            }
            $fromSql='FROM ('.$rankedSql.') inbox_page JOIN conversations c ON c.id=inbox_page.id JOIN customers cu ON cu.id=c.customer_id';
            $predicateSql='';
            $replyProjection='inbox_page.awaiting_manager_reply';
        }elseif($queue==='all'||$queue==='closed'||$queue==='personal'){
            // These queues rank only conversation timestamps. Materialize their
            // customer-backed candidate page before annotating messages/events;
            // Other request-ranked queues keep their original query path.
            $fromSql='FROM (SELECT c.id FROM conversations c JOIN customers cu ON cu.id=c.customer_id WHERE '.$whereSql.' ORDER BY '.$orderSql.' LIMIT 200) inbox_page JOIN conversations c ON c.id=inbox_page.id JOIN customers cu ON cu.id=c.customer_id';
            $predicateSql='';
        }
        if($currentWaitOrder){
            // The queue predicate already excludes resolved and suspended conversations.
            $replyProjection='1';
            $currentWaitSql=ManagerReplyQueueService::pendingWaitStartedSql('c',$mysql,$materializeBoundary,$aggregateWaiting);
        }elseif($queue==='mine'){
            $currentWaitSql='(CASE WHEN inbox_page.awaiting_manager_reply=1 THEN '.ManagerReplyQueueService::pendingWaitStartedSql('c',$mysql,$materializeBoundary,$aggregateLegacyRequest).' ELSE NULL END)';
        }else{
            $currentWaitSql=ManagerReplyQueueService::waitStartedSql('c',$mysql,$materializeBoundary);
        }
        $unreadProjection='(SELECT COUNT(*) FROM messages um WHERE um.conversation_id=c.id AND '.ManagerReadService::messageSql('um').' AND um.id>COALESCE((SELECT rr.last_read_message_id FROM manager_conversation_reads rr WHERE rr.manager_id='.$mid.' AND rr.conversation_id=c.id LIMIT 1),0)) AS unread_count ';
        if($countsOnly){
            $rankProjection=$queue==='mine'?$replyProjection.' AS awaiting_manager_reply':$requestSql.' AS manager_request_at';
            $sql='SELECT c.id,c.project_key,c.source_id,c.status,c.manager_id,c.started_at,c.last_message_at,'
                .$rankProjection.','.($currentWaitOrder?$currentWaitSql.' AS reply_wait_started_unix,':'').$unreadProjection.$fromSql.$predicateSql.' ORDER BY '.$orderSql.' LIMIT 200';
        }else $sql='SELECT c.id,c.project_key,c.source_id,c.channel,c.entry_channel,c.attribution_region,c.attribution_campaign,c.status,c.lead_stage_key,c.manager_id,c.started_at,c.last_message_at,c.closed_at,c.customer_id,'
            .'cu.display_name AS original_display_name,cn.working_name,COALESCE(cn.version,0) AS customer_name_version,COALESCE(cn.working_name,cu.display_name) AS display_name,m.display_name AS manager_name,p.display_name AS project_name,s.display_name AS source_name,'
            .$requestSql.' AS manager_request_at,CASE WHEN '.$awaitingSql.' THEN 1 ELSE 0 END AS awaiting_first_reply,'
            .$replyProjection.' AS awaiting_manager_reply,'
            .'GREATEST(TIMESTAMPDIFF(SECOND,'.$requestSql.',NOW()),0) AS wait_age_seconds,'
            .$currentWaitSql.' AS reply_wait_started_unix,'
            .'last_message.text AS last_text,last_message.direction AS last_direction,last_message.sender_type AS last_sender_type,last_message.metadata_json AS last_metadata_json,'
            .$unreadProjection
            .$fromSql.' LEFT JOIN messages last_message ON last_message.id=(SELECT mm.id FROM messages mm WHERE mm.conversation_id=c.id ORDER BY mm.id DESC LIMIT 1) LEFT JOIN manager_customer_names cn ON cn.customer_id=c.customer_id LEFT JOIN managers m ON m.id=c.manager_id LEFT JOIN projects p ON p.project_key=c.project_key LEFT JOIN conversation_sources s ON s.id=c.source_id'.$predicateSql
            .' ORDER BY '.$orderSql.' LIMIT 200';
        $q=ConversationDb::connection()->prepare($sql);$q->execute($args);$rows=$q->fetchAll();
        $pageMetadata=['candidate_count'=>count($rows),'limit_reached'=>count($rows)===200];
        $rows=ManagerConversationAccessPolicy::visibleRows($managerId,$rows);
        if($countsOnly){
            // Only actionable Waiting uses delivery state. Other counters and
            // the raw notification union need no presentation/failure lookup.
            if($queue==='waiting'){
                $failures=ManagerDeliveryStateService::activeFailures(array_column($rows,'id'));
                foreach($rows as &$row)$row['delivery_failure_category']=$failures[(int)$row['id']]['category']??null;
                unset($row);
            }
            return array_slice($rows,0,$limit);
        }
        foreach($rows as &$row)$row['can_edit_customer_name']=ManagerConversationAccessPolicy::canEditVisibleConversation($row,$manager);
        unset($row);
        if(!$deferSalesProjection)$rows=SalesPipelineService::decorateConversationRows($rows);
        $failures=ManagerDeliveryStateService::activeFailures(array_map(static function($row){return(int)($row['id']??0);},$rows));
        $rows=ManagerReplyQueueService::decorate($rows);
        $rows=self::decorateLastMessagePreviews($rows,$failures);
        return array_slice($rows,0,$limit);
    }

    /** Keep display labels and warning prefixes separate from raw search text. */
    public static function decorateLastMessagePreviews(array $rows, array $failures = []): array
    {
        foreach($rows as &$row){
            $recorded=ConversationRecordClock::read($row['last_metadata_json']??null);
            if($recorded!==null)$row['last_message_recorded_at']=gmdate('Y-m-d\TH:i:s\Z',$recorded);
            $action=self::lastMessageAction($row);
            $row['last_preview_text']=$action['label']??(string)($row['last_text']??'');
            // The shared projection redacts private like-button tokens from
            // every browser-visible field, including the legacy preview.
            if($action!==null&&$action['raw_payload']!==(string)($row['last_text']??''))$row['last_text']=$action['label'];
            unset($row['last_metadata_json']);
            $id=(int)($row['id']??0);$failure=$failures[$id]??null;$row['delivery_failure_category']=$failure['category']??null;
            if(($failure['category']??null)==='suspended'){
                $row=ManagerDeliveryStateService::suspendReplySignals($row,$failure);
                foreach(['last_text','last_preview_text'] as $field){$preview=trim((string)($row[$field]??''));$row[$field]='Клиент недоступен в MAX'.($preview!==''?' · '.$preview:'');}
                continue;
            }
            $hasCurrent=array_key_exists('reply_wait_age_seconds',$row);
            if($hasCurrent?!empty($row['awaiting_manager_reply']):!empty($row['awaiting_first_reply'])){foreach(['last_text','last_preview_text'] as $field){$preview=trim((string)($row[$field]??''));$age=$hasCurrent?$row['reply_wait_age_seconds']:($row['wait_age_seconds']??0);$marker=$age===null?'⏱ Ждёт ответа · время неизвестно':self::formatWaitAge((int)$age);$row[$field]=$marker.($preview!==''?' · '.$preview:'');}}
        }unset($row);
        return $rows;
    }

    /** Browser response copy only; internal queue/routing timestamps stay unchanged. */
    public static function displayRows(array $rows): array
    {
        foreach($rows as &$row){
            if(is_string($row['last_message_recorded_at']??null))$row['last_message_at']=$row['last_message_recorded_at'];
            unset($row['last_message_recorded_at']);
        }unset($row);
        return $rows;
    }

    public static function filterManagers(int $managerId): array
    {
        $manager=ManagerAuthService::byId($managerId);if(!ManagerAuthService::isAdmin($manager))return[];
        $projects=ProjectAccessService::projectsForManager($managerId);$projectIds=array_values(array_filter(array_map(static function($p){return(int)($p['id']??0);},$projects)));
        $pdo=ConversationDb::connection();
        if(!$projectIds){$q=$pdo->query('SELECT id,login,display_name FROM managers WHERE is_active=1 ORDER BY COALESCE(display_name,login),id');return$q->fetchAll();}
        $sql='SELECT DISTINCT m.id,m.login,m.display_name FROM managers m LEFT JOIN manager_projects mp ON mp.manager_id=m.id WHERE m.is_active=1 AND (mp.project_id IN ('.implode(',',array_fill(0,count($projectIds),'?')).') OR m.role=\'admin\') ORDER BY COALESCE(m.display_name,m.login),m.id';
        $q=$pdo->prepare($sql);$q->execute($projectIds);return$q->fetchAll();
    }

    /** Visible conversation metadata without read-state or transcript side effects. */
    public static function visibleConversation(int $conversationId,int $managerId,bool $allowSupervisor=false,bool$currentRead=false): ?array
    {
        RoutingAccessService::ensureSchema();
        $q=ConversationDb::connection()->prepare('SELECT c.id,c.project_key,c.source_id,c.channel,c.entry_channel,c.attribution_region,c.attribution_campaign,c.status,c.lead_stage_key,c.manager_id,c.started_at,c.last_message_at,c.closed_at,c.customer_id,c.external_chat_id,cu.display_name AS original_display_name,cn.working_name,COALESCE(cn.version,0) AS customer_name_version,COALESCE(cn.working_name,cu.display_name) AS display_name,cu.phone,cu.email,m.display_name AS manager_name,p.display_name AS project_name,s.display_name AS source_name FROM conversations c JOIN customers cu ON cu.id=c.customer_id LEFT JOIN manager_customer_names cn ON cn.customer_id=c.customer_id LEFT JOIN managers m ON m.id=c.manager_id LEFT JOIN projects p ON p.project_key=c.project_key LEFT JOIN conversation_sources s ON s.id=c.source_id WHERE c.id=? LIMIT 1');
        $q->execute([$conversationId]);$conversation=$q->fetch();if(!$conversation||!($allowSupervisor?ManagerConversationAccessPolicy::canRead($managerId,$conversation):ManagerConversationAccessPolicy::canView($managerId,$conversation,$currentRead)))return null;
        return$conversation;
    }

    /** Display projection for an already-authorized conversation, never request input. */
    public static function requestKind(array $conversation): string
    {
        $project=(string)($conversation['project_key']??'');
        if($project==='appleservice39'&&($conversation['channel']??'')==='telegram')return 'device_repair';
        if(ProjectMaxConnection::isLegacyProject($project))return 'travel';
        try{
            $connection=ProjectMaxConnection::resolve($project);
            if($connection!==null){
                require_once __DIR__.'/RepairProjectSettings.php';
                if(RepairProjectSettings::businessKind($connection->settings())==='device_repair')return 'device_repair';
            }
        }catch(Throwable $ignored){
            // Unavailable or unsupported company settings do not make it a trip.
        }
        return 'general';
    }

    /** A bounded projection from this already-authorized conversation only. */
    private static function repairContext(array $conversation): ?array
    {
        if(($conversation['project_key']??null)==='appleservice39'&&($conversation['channel']??null)==='telegram'){
            $context=self::repairEntryContext($conversation);
            return $context!==null?['model'=>$context['model'],'service'=>$context['service']]:null;
        }
        if((string)($conversation['channel']??'')!=='max'
            ||ProjectMaxConnection::isLegacyConversation($conversation)
            ||ProjectMaxConnection::resolve((string)($conversation['project_key']??''))===null)return null;
        try{
            $q=ConversationDb::connection()->prepare('SELECT metadata_json FROM conversations WHERE id=? AND project_key=? AND channel=? LIMIT 1');
            $q->execute([(int)$conversation['id'],(string)$conversation['project_key'],'max']);
            $metadata=json_decode((string)$q->fetchColumn(),true);
            $saved=is_array($metadata)?($metadata['repair_context']??null):null;
            if(!is_array($saved))return null;
            $context=[];
            foreach(['model'=>160,'service'=>240,'entry_code'=>128] as $key=>$limit){
                if(!is_string($saved[$key]??null))continue;
                $value=trim($saved[$key]);
                if($value==='')continue;
                $context[$key]=function_exists('mb_substr')?mb_substr($value,0,$limit,'UTF-8'):substr($value,0,$limit);
            }
            return $context?:null;
        }catch(Throwable $ignored){return null;}
    }

    /** Read projection only. The caller must first use visibleConversation for the current manager. */
    public static function repairEntryContext(array $conversation): ?array
    {
        if(($conversation['project_key']??null)==='appleservice39'&&($conversation['channel']??null)==='telegram'){
            require_once __DIR__.'/AppleService39TelegramIngress.php';
            return AppleService39TelegramIngress::managerContext($conversation);
        }
        if (($conversation['channel'] ?? '') !== 'max' || ProjectMaxConnection::isLegacyConversation($conversation)) return null;
        $connection = ProjectMaxConnection::resolve((string)($conversation['project_key'] ?? ''));
        if ($connection === null) return null;
        require_once __DIR__.'/RepairProjectSettings.php';
        $scope = RepairProjectSettings::webhook($connection);
        if ($scope === null) return null;
        $pdo = ConversationDb::connection();
        $q = $pdo->prepare("SELECT c.id,c.customer_id,c.customer_channel_id,c.metadata_json,cc.external_user_id
            FROM conversations c JOIN customer_channels cc ON cc.id=c.customer_channel_id AND cc.customer_id=c.customer_id
            AND cc.project_key=c.project_key AND cc.channel=c.channel AND cc.external_chat_id=c.external_chat_id
            JOIN conversation_sources s ON s.id=c.source_id JOIN projects p ON p.id=s.project_id AND p.project_key=c.project_key
            WHERE c.id=? AND c.project_key=? AND c.source_id=? AND c.channel='max' AND c.external_chat_id=? AND s.source_key=? LIMIT 1");
        $q->execute([(int)$conversation['id'],$connection->projectKey(),(int)$conversation['source_id'],
            (string)$conversation['external_chat_id'],$scope['source_key']]);
        $owner = $q->fetch(PDO::FETCH_ASSOC);
        if (!$owner) return null;
        $metadata = json_decode((string)$owner['metadata_json'], true);
        if (!is_array($metadata) || ($metadata['max_bot_key'] ?? null) !== $connection->botKey()) return null;

        // Entry order is the event ID. Historical bare DATETIME values have mixed bases.
        // A malformed latest entry never promotes an older entry to the current one.
        $q = $pdo->prepare("SELECT id,payload_json FROM conversation_events WHERE conversation_id=?
            AND event_type='bot_started' AND payload_json LIKE ? ORDER BY id DESC LIMIT 1");
        $q->execute([(int)$conversation['id'],'%"repair_entry_reply"%']);
        $event = $q->fetch(PDO::FETCH_ASSOC);
        if (!$event || strlen((string)$event['payload_json']) > 65536) return null;
        $payload = json_decode((string)$event['payload_json'], true, 16);
        $intent = is_array($payload) ? ($payload['repair_entry_reply'] ?? null) : null;
        $context = is_array($payload) ? ($payload['repair_context'] ?? null) : null;
        if (!is_array($intent) || !is_array($context)
            || ($payload['bot_key'] ?? null) !== $connection->botKey()
            || ($payload['source_key'] ?? null) !== $scope['source_key']
            || !is_string($payload['delivery_key'] ?? null) || $payload['delivery_key'] === ''
            || ($intent['delivery_key'] ?? null) !== $payload['delivery_key']
            || ($intent['project_key'] ?? null) !== $connection->projectKey()
            || ($intent['bot_key'] ?? null) !== $connection->botKey()
            || ($intent['conversation_id'] ?? null) !== (int)$owner['id']
            || ($intent['customer_id'] ?? null) !== (int)$owner['customer_id']
            || ($intent['customer_channel_id'] ?? null) !== (int)$owner['customer_channel_id']
            || ($intent['external_user_id'] ?? null) !== (string)$owner['external_user_id']
            || !is_string($intent['entry_code'] ?? null) || preg_match('/\A[A-Za-z0-9_-]{1,128}\z/D', $intent['entry_code']) !== 1
            || ($context['entry_code'] ?? null) !== $intent['entry_code']
            || !is_string($intent['post_id'] ?? null) || preg_match('/\A[A-Za-z0-9_-]{1,64}\z/D', $intent['post_id']) !== 1
            || !in_array($intent['state'] ?? null, ['pending','attempted','delivered','unknown','suppressed'], true)
            || !is_string($intent['text'] ?? null) || trim($intent['text']) === '' || strlen($intent['text']) > 8192) return null;
        foreach (['model'=>160,'service'=>240] as $key=>$limit) {
            if (!is_string($context[$key] ?? null) || mb_strlen($context[$key], 'UTF-8') > $limit
                || preg_match('/[\x00-\x1f\x7f]/u', $context[$key]) !== 0) return null;
        }
        $url = null;
        $appleEntry = $connection->projectKey() === AppleService39PilotCatalog::PROJECT
            ? AppleService39PilotCatalog::resolve($connection->projectKey(), $connection->botKey(), $intent['entry_code']) : null;
        if ($connection->projectKey() === AppleService39PilotCatalog::PROJECT
            && ($appleEntry['post_id'] ?? null) === $intent['post_id']) {
            require_once __DIR__.'/AppleService39PilotPublicationStore.php';
            // A missing/unverified public receipt must not hide the captured entry.
            try { $url = (new AppleService39PilotPublicationStore($pdo))->verifiedPostUrl($intent['post_id'], (int)$conversation['source_id']); }
            catch (Throwable $ignored) { $url = null; }
        }
        return ['event_id'=>(int)$event['id'],'model'=>$context['model'],'service'=>$context['service'],
            'post_url'=>$url ?? '', 'reply'=>['state'=>$intent['state'],'text'=>$intent['text']]];
    }

    public static function detail(int $conversationId,int $managerId,int $beforeId=0,int $limit=200,bool $markRead=false,bool $openUnread=false,bool $reuseQueueContext=false,bool $includeReplyQueue=true): ?array
    {
        if($beforeId<0)throw new InvalidArgumentException('invalid_history_cursor');
        $limit=max(1,min(200,$limit));
        ManagerReadService::ensureSchema();
        // Draft snapshots never display queue actions. Keep the same transcript and access checks.
        $loadQueue=$includeReplyQueue&&$beforeId===0;
        // Capture the displayed action's frontier BEFORE fetching the transcript:
        // an inbound arriving between reads must never be silently resolved.
        if($reuseQueueContext&&$loadQueue){
            $conversationContext=[];
            $replyQueue=ManagerReplyQueueService::snapshot($managerId,$conversationId,$conversationContext);
            // A queue denial may still allow the existing read-only supervisor view.
            $conversation=!empty($replyQueue['ok'])?$conversationContext:self::visibleConversation($conversationId,$managerId,true);
            if(!$conversation)return null;
        }else{
            $conversation=self::visibleConversation($conversationId,$managerId,true);if(!$conversation)return null;
            $replyQueue=$loadQueue?ManagerReplyQueueService::snapshot($managerId,$conversationId):null;
        }
        $supervisorRead=(int)($conversation['manager_id']??0)!==$managerId&&ManagerSupervisorAccessService::canRead($managerId,$conversation);
        $pdo=ConversationDb::connection();
        $sql='SELECT id,direction,sender_type,text,created_at,sender_id FROM messages WHERE conversation_id=?'.($beforeId>0?' AND id<?':'').' ORDER BY id DESC LIMIT '.($limit+1);
        $q=$pdo->prepare($sql);$q->execute($beforeId>0?[$conversationId,$beforeId]:[$conversationId]);$messages=$q->fetchAll();
        $hasMore=count($messages)>$limit;if($hasMore)array_pop($messages);$messages=array_reverse($messages);
        $opening=[];
        $openingOwnerRead=$openUnread&&ManagerAuthService::isAdmin(ManagerAuthService::byId($managerId))&&((int)($conversation['manager_id']??0)!==$managerId||$conversation['status']!=='manager');
        if($openUnread&&$beforeId===0&&$limit===200&&!$supervisorRead&&!$openingOwnerRead){
            $read=ManagerReadService::snapshot($managerId,$conversation);$target=(int)($read['first_unread_id']??0);
            if(!empty($read['acknowledge'])&&$target>0&&$messages){
                if($hasMore&&$target<=(int)$messages[min(19,count($messages)-1)]['id']){
                    // Two bounded, indexed windows: context around the unread
                    // prefix plus the actual latest tail, never a history drain.
                    $q=$pdo->prepare('SELECT id,direction,sender_type,text,created_at,sender_id FROM messages WHERE conversation_id=? AND id<? ORDER BY id DESC LIMIT 20');$q->execute([$conversationId,$target]);$prior=$q->fetchAll();
                    $q=$pdo->prepare('SELECT id,direction,sender_type,text,created_at,sender_id FROM messages WHERE conversation_id=? AND id>=? ORDER BY id ASC LIMIT 100');$q->execute([$conversationId,$target]);$after=$q->fetchAll();
                    if($after&&(int)$after[0]['id']===$target){
                        $context=array_merge(array_reverse($prior),$after);$tail=array_slice($messages,-80);
                        $frontier=(int)$context[count($context)-1]['id'];$tailBefore=(int)$tail[0]['id'];
                        if($frontier<$tailBefore){
                            $messages=array_merge($context,$tail);$hasMore=true;
                            $opening=['initial_unread_id'=>$target,'gap_frontier'=>$frontier,'gap_before_id'=>$tailBefore];
                        }
                    }
                }else if(in_array($target,array_map('intval',array_column($messages,'id')),true))$opening=['initial_unread_id'=>$target];
            }
        }
        $messages=self::messageAuthors($messages);
        foreach($messages as &$message){if(($message['sender_type']??'')==='manager')$message['text']=html_entity_decode((string)$message['text'],ENT_QUOTES|ENT_HTML5,'UTF-8');}unset($message);
        $q=$pdo->prepare("SELECT EXISTS(SELECT 1 FROM messages WHERE conversation_id=? AND direction='outbound' AND sender_type='manager')");$q->execute([$conversationId]);
        $detail=['conversation'=>$conversation,'messages'=>$messages,'has_manager_reply'=>(bool)$q->fetchColumn(),
            'history'=>['has_more'=>$hasMore,'before_id'=>$messages?(int)$messages[0]['id']:0,'page_size'=>$limit,'mode'=>$beforeId>0?'older':'latest']+$opening,
            'handoff_cancellation'=>ManagerHandoffCancellationViewService::fromVisibleContext($conversation)];
        if($loadQueue)$detail['reply_queue']=!empty($replyQueue['ok'])?$replyQueue['reply_queue']:null;
        // Only after the existing visibility check; an optional panel failure
        // must not make the customer's conversation unavailable.
        if ($beforeId === 0) {
            try { $detail['tour_choices'] = ['available'=>true] + TourChoiceService::forConversation($pdo, $conversationId); }
            catch (Throwable $ignored) { $detail['tour_choices'] = ['available'=>false,'offers'=>[],'limited'=>false]; }
            $repairContext=self::repairContext($conversation);
            if($repairContext!==null)$detail['conversation']['repair_context']=$repairContext;
        }
        // Transcript reads never acknowledge display, including direct callers.
        if($supervisorRead){
            $fresh=self::visibleConversation($conversationId,$managerId,true);if(!$fresh)return null;
            foreach(['manager_id','project_key','source_id','status','channel'] as $key)if($fresh[$key]!==$conversation[$key])return null;
        }
        $supervisor=(int)($conversation['manager_id']??0)!==$managerId&&ManagerSupervisorAccessService::canRead($managerId,$conversation);
        $detail['supervisor_read']=$supervisor;
        $detail['owner_read']=ManagerAuthService::isAdmin(ManagerAuthService::byId($managerId))&&((int)($conversation['manager_id']??0)!==$managerId||$conversation['status']!=='manager');
        return$detail;
    }

    /**
     * Resolve a stored quote inside this exact visible conversation. The browser
     * supplies the source row, never a provider ID or another conversation.
     * A bounded context peek does not hydrate the transcript or acknowledge it.
     */
    public static function linkedMessageTarget(int $conversationId,int $managerId,int $sourceMessageId): ?array
    {
        if($conversationId<=0||$managerId<=0||$sourceMessageId<=0)throw new InvalidArgumentException('invalid_message_target');
        $conversation=self::visibleConversation($conversationId,$managerId,true);if(!$conversation)return null;
        $pdo=ConversationDb::connection();
        $q=$pdo->prepare('SELECT id,channel,metadata_json FROM messages WHERE conversation_id=? AND id=? LIMIT 1');
        $q->execute([$conversationId,$sourceMessageId]);$source=$q->fetch();
        $result=['conversation_id'=>$conversationId,'source_message_id'=>$sourceMessageId,'available'=>false];
        $metadata=$source?json_decode((string)($source['metadata_json']??''),true):null;
        $link=is_array($metadata)&&is_array($metadata['linked_message']??null)?$metadata['linked_message']:[];
        $mid=is_string($link['mid']??null)?trim($link['mid']):'';
        if($source&&in_array($link['type']??null,['reply','forward'],true)&&strlen($mid)<=255&&preg_match('/^(?:mid\.)?[A-Za-z0-9_-]+$/D',$mid)){
            // Provider identifiers are conversation/channel scoped. Refuse an
            // ambiguous legacy mirror instead of picking a plausible original.
            $q=$pdo->prepare('SELECT id,external_message_id FROM messages WHERE conversation_id=? AND channel=? AND external_message_id=? ORDER BY id LIMIT 2');
            $q->execute([$conversationId,(string)$source['channel'],$mid]);$matches=$q->fetchAll();
            if(count($matches)===1&&hash_equals($mid,(string)$matches[0]['external_message_id'])&&(int)$matches[0]['id']!==$sourceMessageId){
                $target=(int)$matches[0]['id'];
                    $result=array_replace($result,self::messageWindow($conversationId,$target));
            }
        }
        require_once __DIR__.'/ManagerQuotedMessage.php';
        $original=null;
        foreach($result['messages']??[] as $message)if((int)$message['id']===($result['target_message_id']??0))$original=(string)$message['text'];
        $result['quote_comparison']=ManagerQuotedMessage::compare($link,$original);
        // Recheck every role after the reads; changed assignment/source/project
        // cannot authorize exposing a captured context under obsolete access.
        $fresh=self::visibleConversation($conversationId,$managerId,true);if(!$fresh)return null;
        foreach(['manager_id','project_key','source_id','status','channel'] as $key)if($fresh[$key]!==$conversation[$key])return null;
        return$result;
    }

    /** Resolve saved human authors once for this already-authorized bounded page. */
    private static function messageAuthors(array $messages): array
    {
        $ids=[];
        foreach($messages as &$message){
            $saved=$message['sender_id']??null;unset($message['sender_id']);
            if(($message['sender_type']??'')!=='manager')continue;
            $id=null;
            if(is_string($saved)||is_int($saved)){
                $raw=(string)$saved;
                // Do not coerce legacy/provider values or lose identity in JavaScript.
                if(preg_match('/\A[1-9][0-9]{0,15}\z/',$raw)&&(strlen($raw)<16||strcmp($raw,'9007199254740991')<=0))$id=(int)$raw;
            }
            $message['author']=['manager_id'=>$id,'name'=>null];
            if($id!==null)$ids[$id]=$id;
        }
        unset($message);
        if(!$ids)return$messages;
        // Historical authors may be inactive or no longer assigned to this project.
        // Only their saved identity and display name belong in the transcript DTO.
        $q=ConversationDb::connection()->prepare('SELECT id,display_name FROM managers WHERE id IN ('.implode(',',array_fill(0,count($ids),'?')).')');
        $q->execute(array_values($ids));$names=[];
        foreach($q->fetchAll() as $row){$name=is_string($row['display_name']??null)?trim($row['display_name']):'';$names[(int)$row['id']]=$name!==''?$name:null;}
        foreach($messages as &$message)if(isset($message['author']))$message['author']['name']=$names[$message['author']['manager_id']]??null;
        unset($message);
        return$messages;
    }

    /** Same bounded renderer projection for a quote or an explicit search hit. */
    private static function messageWindow(int $conversationId,int $target): array
    {
        $pdo=ConversationDb::connection();
        $q=$pdo->prepare('SELECT id,direction,sender_type,text,created_at,sender_id FROM messages WHERE conversation_id=? AND id<? ORDER BY id DESC LIMIT 21');
        $q->execute([$conversationId,$target]);$prior=$q->fetchAll();
        $q=$pdo->prepare('SELECT id,direction,sender_type,text,created_at,sender_id FROM messages WHERE conversation_id=? AND id>=? ORDER BY id ASC LIMIT 22');
        $q->execute([$conversationId,$target]);$after=$q->fetchAll();
        if(!$after||(int)$after[0]['id']!==$target)return ['available'=>false];
        $messages=self::messageAuthors(array_merge(array_reverse(array_slice($prior,0,20)),array_slice($after,0,21)));
        foreach($messages as &$message)if(($message['sender_type']??'')==='manager')$message['text']=html_entity_decode((string)$message['text'],ENT_QUOTES|ENT_HTML5,'UTF-8');
        unset($message);
        return ['available'=>true,'target_message_id'=>$target,'messages'=>$messages,'context'=>['has_before'=>count($prior)>20,'has_after'=>count($after)>21]];
    }

    public static function messageContext(int $conversationId,int $managerId,int $target): ?array
    {
        if($conversationId<=0||$managerId<=0||$target<=0)throw new InvalidArgumentException('invalid_message_search');
        if(!ManagerAuthService::byId($managerId))return null;
        $conversation=self::visibleConversation($conversationId,$managerId,true);if(!$conversation)return null;
        $result=['conversation_id'=>$conversationId]+self::messageWindow($conversationId,$target);
        $fresh=self::visibleConversation($conversationId,$managerId,true);if(!$fresh||!ManagerAuthService::byId($managerId))return null;
        foreach(['manager_id','project_key','source_id','status','channel'] as $key)if($fresh[$key]!==$conversation[$key])return null;
        return $result;
    }

    /**
     * Literal Unicode search over the saved text, including old manager entity
     * encodings. Indexed keyset reads bound each request to 1000 rows; only
     * 25 short matching snippets leave the server. Empty partial pages retain
     * a continuation, never an inaccurate global "no matches" result.
     */
    public static function searchMessages(int $conversationId,int $managerId,string $query,int $beforeId=0,int $snapshotId=0): ?array
    {
        if($conversationId<=0||$managerId<=0||!mb_check_encoding($query,'UTF-8')||trim($query)===''||mb_strlen($query,'UTF-8')>200||$beforeId<0||$snapshotId<0||($beforeId>0&&($snapshotId===0||$beforeId>$snapshotId)))throw new InvalidArgumentException('invalid_message_search');
        if(!ManagerAuthService::byId($managerId))return null;
        $conversation=self::visibleConversation($conversationId,$managerId,true);if(!$conversation)return null;
        $pdo=ConversationDb::connection();
        if($snapshotId===0){
            $q=$pdo->prepare('SELECT COALESCE(MAX(id),0) FROM messages WHERE conversation_id=?');$q->execute([$conversationId]);$snapshotId=(int)$q->fetchColumn();
        }
        $sql='SELECT id,sender_type,text,created_at FROM messages WHERE conversation_id=? AND id<=?'.($beforeId>0?' AND id<?':'').' ORDER BY id DESC LIMIT 1001';
        $q=$pdo->prepare($sql);$q->execute($beforeId>0?[$conversationId,$snapshotId,$beforeId]:[$conversationId,$snapshotId]);$rows=$q->fetchAll();
        $matches=[];$scanned=0;$next=0;
        foreach(array_slice($rows,0,1000) as $row){
            $scanned++;$next=(int)$row['id'];$text=(string)($row['text']??'');
            if(($row['sender_type']??'')==='manager')$text=html_entity_decode($text,ENT_QUOTES|ENT_HTML5,'UTF-8');
            $position=mb_stripos($text,$query,0,'UTF-8');if($position===false)continue;
            $start=max(0,$position-60);$length=mb_strlen($query,'UTF-8')+120;
            $snippet=($start>0?'…':'').mb_substr($text,$start,$length,'UTF-8').($start+$length<mb_strlen($text,'UTF-8')?'…':'');
            $matches[]=['message_id'=>$next,'sender_type'=>(string)$row['sender_type'],'created_at'=>(string)$row['created_at'],'snippet'=>$snippet];
            if(count($matches)===25)break;
        }
        $fresh=self::visibleConversation($conversationId,$managerId,true);if(!$fresh||!ManagerAuthService::byId($managerId))return null;
        foreach(['manager_id','project_key','source_id','status','channel'] as $key)if($fresh[$key]!==$conversation[$key])return null;
        return ['conversation_id'=>$conversationId,'query'=>$query,'snapshot_id'=>$snapshotId,'matches'=>$matches,'scanned'=>$scanned,'before_id'=>$next,'has_more'=>$scanned<count($rows)];
    }

    /** Bounded, read-only overview; continuation also covers empty partial pages. */
    public static function messageMaterials(int $conversationId,int $managerId,string $kind='all',int $beforeId=0,int $snapshotId=0): ?array
    {
        if($conversationId<=0||$managerId<=0||!in_array($kind,ManagerMessageMaterials::KINDS,true)||$beforeId<0||$snapshotId<0
            ||($beforeId>0&&($snapshotId===0||$beforeId>$snapshotId)))throw new InvalidArgumentException('invalid_message_materials');
        if(!ManagerAuthService::byId($managerId))return null;
        $conversation=self::visibleConversation($conversationId,$managerId,true);if(!$conversation)return null;
        $pdo=ConversationDb::connection();
        if($snapshotId===0){
            $q=$pdo->prepare('SELECT COALESCE(MAX(id),0) FROM messages WHERE conversation_id=?');$q->execute([$conversationId]);$snapshotId=(int)$q->fetchColumn();
        }
        $sql='SELECT id,direction,sender_type,text,created_at,metadata_json FROM messages WHERE conversation_id=? AND id<=?'
            .($beforeId>0?' AND id<?':'').' ORDER BY id DESC LIMIT 251';
        $q=$pdo->prepare($sql);$q->execute($beforeId>0?[$conversationId,$snapshotId,$beforeId]:[$conversationId,$snapshotId]);$rows=$q->fetchAll();
        $items=[];$scanned=0;$next=0;
        foreach(array_slice($rows,0,250) as $row){
            $scanned++;$next=(int)$row['id'];$item=ManagerMessageMaterials::project($row,$kind);
            if($item!==null)$items[]=$item;
            if(count($items)===25)break;
        }
        $fresh=self::visibleConversation($conversationId,$managerId,true);if(!$fresh||!ManagerAuthService::byId($managerId))return null;
        foreach(['manager_id','project_key','source_id','status','channel'] as $key)if($fresh[$key]!==$conversation[$key])return null;
        return ['conversation_id'=>$conversationId,'kind'=>$kind,'snapshot_id'=>$snapshotId,'items'=>$items,
            'scanned'=>$scanned,'before_id'=>$next,'has_more'=>$scanned<count($rows)];
    }

    private static function accessibleConversation(int $conversationId,int $managerId,bool $forUpdate=false): ?array
    {
        RoutingAccessService::ensureSchema();
        $pdo=ConversationDb::connection();
        $lock=$forUpdate&&$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)!=='sqlite'?' FOR UPDATE':'';
        $sql='SELECT id,project_key,source_id,status,manager_id,external_chat_id,started_at,last_message_at,channel FROM conversations WHERE id=? LIMIT 1'.$lock;
        $q=$pdo->prepare($sql);$q->execute([$conversationId]);$row=$q->fetch();
        if(!$row||($forUpdate&&!RoutingAccessService::lockConversationVisibilityInputs($managerId,$row))||!ManagerConversationAccessPolicy::canView($managerId,$row,$forUpdate))return null;return$row;
    }

    public static function take(int $conversationId,int $managerId): bool
    {
        return self::takeResult($conversationId,$managerId)['ok'];
    }

    /**
     * PHP-only referral from a verified shared-selection bot entry. The caller
     * owns its transaction and locks the source/target conversations in ID order.
     * This is an assignment, not a manager's manual take or a routing-policy edit.
     */
    public static function assignSelectionReferralInTransaction(int $conversationId,int $originId,int $managerId): array
    {
        $pdo=ConversationDb::connection();
        if(!$pdo->inTransaction())throw new LogicException('Selection referral requires the inquiry transaction');
        if($conversationId<=0||$originId<=0||$managerId<=0)return ['state'=>'unavailable','assigned'=>false];
        $lock=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
        $q=$pdo->prepare('SELECT id,project_key,source_id,status,manager_id FROM conversations WHERE id IN (?,?) ORDER BY id'.$lock);
        $q->execute([$originId,$conversationId]);$rows=[];
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row)$rows[(int)$row['id']]=$row;
        $target=$rows[$conversationId]??null;$origin=$rows[$originId]??null;
        if(!$target||!$origin||$target['project_key']!==$origin['project_key']
            ||!in_array($target['status'],['ai','waiting_manager','manager'],true))return ['state'=>'unavailable','assigned'=>false];
        if(!empty($origin['manager_id'])&&(int)$origin['manager_id']!==$managerId)return ['state'=>'state_changed','assigned'=>false];
        if(!empty($target['manager_id']))return ['state'=>(int)$target['manager_id']===$managerId&&$target['status']==='manager'?'same_manager':'existing_owner','assigned'=>false];
        if($conversationId===$originId)return ['state'=>'unavailable','assigned'=>false];
        if(!RoutingAccessService::lockConversationVisibilityInputs($managerId,$origin)||!RoutingAccessService::lockConversationVisibilityInputs($managerId,$target))return['state'=>'unavailable','assigned'=>false];
        $manager=ManagerAuthService::byId($managerId,true);
        // A dedicated referral is independent of a shift. Evaluate the normal
        // source/project visibility of the resulting assigned conversation;
        // never enable a shift, bypass source access or widen a supervisor read.
        $assigned=$target;$assigned['status']='manager';$assigned['manager_id']=$managerId;
        if(!$manager||!ManagerConversationAccessPolicy::canView($managerId,$origin,true)
            ||!RoutingAccessService::canReceiveConversation($managerId,$assigned,true))return ['state'=>'unavailable','assigned'=>false];
        $q=$pdo->prepare("UPDATE conversations SET status='manager',manager_id=? WHERE id=? AND manager_id IS NULL AND status IN ('ai','waiting_manager')");
        $q->execute([$managerId,$conversationId]);
        if($q->rowCount()!==1)return ['state'=>'state_changed','assigned'=>false];
        $pdo->prepare('INSERT INTO manager_assignments(conversation_id,manager_id,assignment_type) VALUES(?,?,?)')->execute([$conversationId,$managerId,'selection_referral']);
        ConversationControlService::event($conversationId,'manager_selection_referral','system',null,['manager_id'=>$managerId]);
        return ['state'=>'assigned','assigned'=>true];
    }

    /** Explicit UNKNOWN check: current technical state, not an operation receipt. */
    public static function lifecycleState(int $conversationId,int $managerId): ?array
    {
        if($conversationId<=0||$managerId<=0)return null;
        $row=self::accessibleConversation($conversationId,$managerId);
        return $row?['id'=>(int)$row['id'],'status'=>(string)$row['status'],'manager_id'=>$row['manager_id']!==null?(int)$row['manager_id']:null]:null;
    }

    private static function lifecycleRefusal(string $reason): array
    {
        $messages=[
            'unavailable'=>'Диалог недоступен. Возможно, изменились права доступа. Обновите список диалогов.',
            'closed'=>'Диалог уже закрыт. Переоткройте его, чтобы продолжить общение.',
            'owned_elsewhere'=>'Диалог уже назначен другому менеджеру. Обновите список диалогов.',
            'not_owned'=>'Диалог больше не закреплён за вами. Обновите список диалогов.',
            'state_changed'=>'Состояние диалога изменилось. Обновите диалог перед следующим действием.',
        ];
        return ['ok'=>false,'error'=>$reason,'error_message'=>$messages[$reason]];
    }

    public static function takeResult(int $conversationId,int $managerId): array
    {
        $pdo=ConversationDb::connection();
        $pdo->beginTransaction();
        try{
            $row=self::accessibleConversation($conversationId,$managerId,true);
            if(!$row||(string)$row['status']==='closed'||(!empty($row['manager_id'])&&(int)$row['manager_id']!==$managerId)){
                $pdo->rollBack();
                return self::lifecycleRefusal(!$row?'unavailable':((string)$row['status']==='closed'?'closed':'owned_elsewhere'));
            }
            if((string)$row['status']==='manager' && (int)($row['manager_id']??0)===$managerId){
                $pdo->commit();
                return ['ok'=>true];
            }
            $unassigned=$row['manager_id']===null&&$row['project_key']==='anytour';
            $bindGhost=$unassigned&&$row['status']==='waiting_manager';
            if($unassigned&&$row['status']==='ai'){
                try {
                    // A direct manual take can overtake the worker. Only bind the exact
                    // stamped customer turn, never promote a normal bot reply to a receipt.
                    require_once __DIR__.'/ManagerPreparedReplyService.php';
                    $last=$pdo->prepare('SELECT MAX(id) FROM messages WHERE conversation_id=?');
                    $last->execute([$conversationId]);
                    $input=(int)$last->fetchColumn();
                    $last->closeCursor();
                    $bindGhost=ManagerGhostBeforeHandoff::eligible($pdo,$conversationId,$input)
                        &&ManagerPreparationPolicy::effective($pdo,$managerId,$conversationId,'anytour')['allowed'];
                }catch(Throwable $ignored){/* Draft evidence must not block a manager from taking a chat. */}
            }
            $pdo->prepare('UPDATE conversations SET status=?,manager_id=? WHERE id=?')->execute(['manager',$managerId,$conversationId]);
            $pdo->prepare('INSERT INTO manager_assignments (conversation_id,manager_id,assignment_type) VALUES (?,?,?)')->execute([$conversationId,$managerId,'manual']);
            ConversationControlService::event($conversationId,'manager_taken','manager',$managerId);
            if($bindGhost){
                try {
                    require_once __DIR__.'/ManagerPreparedReplyService.php';
                    ManagerPreparedReplyService::recordWaitingTake($pdo,$conversationId,$managerId);
                }catch(Throwable $ignored){/* Draft evidence must not block a manager from taking a chat. */}
            }
            $pdo->commit();
            return ['ok'=>true];
        }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw$e;}
    }

    public static function reassign(int $conversationId,int $adminId,int $targetManagerId): bool
    {
        $admin=ManagerAuthService::byId($adminId);if(!ManagerAuthService::isAdmin($admin)||$targetManagerId<=0)return false;
        $target=ManagerAuthService::byId($targetManagerId);if(!$target)return false;
        $pdo=ConversationDb::connection();$pdo->beginTransaction();
        try{
            $row=self::accessibleConversation($conversationId,$adminId,true);
            if(!$row||(string)$row['status']==='closed'||!RoutingAccessService::lockConversationVisibilityInputs($targetManagerId,$row)||!RoutingAccessService::canReceiveConversation($targetManagerId,$row,true)){$pdo->rollBack();return false;}
            $previous=(int)($row['manager_id']??0);
            if($previous===$targetManagerId&&(string)$row['status']==='manager'){$pdo->commit();return true;}
            $pdo->prepare('UPDATE manager_assignments SET released_at=NOW() WHERE conversation_id=? AND released_at IS NULL')->execute([$conversationId]);
            $pdo->prepare('UPDATE conversations SET status=?,manager_id=? WHERE id=?')->execute(['manager',$targetManagerId,$conversationId]);
            $pdo->prepare("UPDATE lead_tasks SET assigned_manager_id=?,business_revision=business_revision+1,updated_at=UTC_TIMESTAMP() WHERE conversation_id=? AND status='open' AND (assigned_manager_id IS NULL OR assigned_manager_id<>?)")->execute([$targetManagerId,$conversationId,$targetManagerId]);
            $pdo->prepare('INSERT INTO manager_assignments (conversation_id,manager_id,assignment_type) VALUES (?,?,?)')->execute([$conversationId,$targetManagerId,'admin_reassign']);
            ConversationControlService::event($conversationId,'manager_reassigned','manager',$adminId,['from_manager_id'=>$previous?:null,'to_manager_id'=>$targetManagerId]);
            $pdo->commit();return true;
        }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw$e;}
    }

    public static function release(int $conversationId,int $managerId): bool
    {
        return self::releaseResult($conversationId,$managerId)['ok'];
    }
    public static function releaseResult(int $conversationId,int $managerId): array
    {
        $pdo=ConversationDb::connection();$row=self::accessibleConversation($conversationId,$managerId);
        if(!$row)return self::lifecycleRefusal('unavailable');
        if((int)($row['manager_id']??0)!==$managerId)return self::lifecycleRefusal('not_owned');
        if((string)$row['status']!=='manager')return self::lifecycleRefusal('state_changed');
        $chatId=$row['external_chat_id'];$pdo->prepare('UPDATE conversations SET status=?,manager_id=NULL WHERE id=?')->execute(['ai',$conversationId]);$pdo->prepare('UPDATE manager_assignments SET released_at=NOW() WHERE conversation_id=? AND manager_id=? AND released_at IS NULL')->execute([$conversationId,$managerId]);if(ProjectMaxConnection::isLegacyProject((string)($row['project_key']??''))&&class_exists('MaxSearchApi')){try{MaxSearchApi::setStatus($chatId,MaxSearchApi::$statusAi);}catch(Throwable $ignored){}}ConversationControlService::event($conversationId,'manager_released','manager',$managerId);return ['ok'=>true];
    }
    public static function close(int $conversationId,int $managerId): bool
    {
        return self::closeResult($conversationId,$managerId)['ok'];
    }
    public static function closeResult(int $conversationId,int $managerId): array
    {
        $pdo=ConversationDb::connection();$row=self::accessibleConversation($conversationId,$managerId);
        if(!$row)return self::lifecycleRefusal('unavailable');
        if((string)$row['status']==='closed')return self::lifecycleRefusal('closed');
        if(!empty($row['manager_id'])&&(int)$row['manager_id']!==$managerId)return self::lifecycleRefusal('owned_elsewhere');
        $chatId=$row['external_chat_id'];$pdo->prepare('UPDATE conversations SET status=?,closed_at=NOW() WHERE id=?')->execute(['closed',$conversationId]);$pdo->prepare('UPDATE manager_assignments SET released_at=NOW() WHERE conversation_id=? AND released_at IS NULL')->execute([$conversationId]);if(ProjectMaxConnection::isLegacyProject((string)($row['project_key']??''))&&class_exists('MaxSearchApi')){try{MaxSearchApi::deleteAllStatus($chatId);}catch(Throwable $ignored){}}ConversationControlService::event($conversationId,'conversation_closed','manager',$managerId);return ['ok'=>true];
    }
    public static function reopen(int $conversationId,int $managerId): bool
    {
        return self::reopenResult($conversationId,$managerId)['ok'];
    }
    public static function reopenResult(int $conversationId,int $managerId): array
    {
        $pdo=ConversationDb::connection();$pdo->beginTransaction();try{$row=self::accessibleConversation($conversationId,$managerId,true);if(!$row||(string)$row['status']!=='closed'){$pdo->rollBack();return self::lifecycleRefusal(!$row?'unavailable':'state_changed');}$pdo->prepare('UPDATE conversations SET status=?,manager_id=?,closed_at=NULL WHERE id=?')->execute(['manager',$managerId,$conversationId]);$pdo->prepare('INSERT INTO manager_assignments (conversation_id,manager_id,assignment_type) VALUES (?,?,?)')->execute([$conversationId,$managerId,'reopen']);ConversationControlService::event($conversationId,'conversation_reopened','manager',$managerId);$pdo->commit();return ['ok'=>true];}catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw$e;}
    }
}
