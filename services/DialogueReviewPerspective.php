<?php
declare(strict_types=1);

/** Private extension of the current inventory. The signed subject narrows the
 * existing administrator's read. No session, tasks or write capability move. */
trait DialogueReviewPerspective
{
    private function viewCursor(int $admin,string $connection,string $key,string $lane='directory',
        string $subject='',int $after=0,int $page=1):string
    {
        return 'mv.'.$this->encode(['v'=>1,'k'=>'manager3_view','e'=>$this->now()+self::CURSOR_TTL,
            'l'=>$lane,'s'=>$subject,'a'=>$after,'p'=>$page],$key,$admin,$connection);
    }

    private static function viewSubject(array $manager,string $key,string $connection):string
    {
        return hash_hmac('sha256',"manager3.perspective.v1\0".$connection."\0".self::json($manager),$key);
    }

    /** Independent control population, including visible open rows without an idea.
     * Advance over the SQL batch even when routing removes every row. */
    private function viewScope(int $actor,int $after,int $limit,bool $team=false):array
    {
        $params=$after?[$after]:[];
        $where=Manager3ReadAccess::openPredicate($this->pdo);
        if (!$team) $where.=' AND '.Manager3IdeaFeed::managerPredicate($actor,$params);
        $raw=$this->nativeRows(($after?' AND c.id<?':'')." AND $where",$params,$limit+1,true);
        $batch=array_slice($raw,0,$limit);
        $last=$batch?(int)end($batch)['id']:0;
        return [ManagerConversationAccessPolicy::visibleRows($actor,$batch),count($raw)>$limit?$last:0];
    }

    /** One explicit admin read. Neither the financial projection nor its
     * private inputs may be copied to the inventory, even on a future change. */
    private function forecastCategories(int $admin,array $cards,int $asOf):array
    {
        if (!$cards) return ['audit'=>[],'attention'=>[]];
        $ids=array_map('intval',array_column($cards,'id'));
        $audit=Manager3IdeaFeed::forecastAudit($this->pdo,$admin,$ids,$asOf,$attention);
        if (count($audit)!==count($ids) || count($attention)!==count($ids)
            || array_diff($attention,Manager3SalesCoverage::SIGNALS)) self::fail('source_changed');
        $allowed=[
            'before'=>['individual','excluded','no_input','clock','blocked','receipt','profile','other'],
            'after'=>['individual','excluded','general','exchange','customer','outbound','activity','history','request','stage','handoff','contact','assigned','inquiry','entry','attempt','recency',
                'procedure','documents_sent','general_profile','general_document',
                'general_restart','general_signal','general_source','general_event','general_link','general_date','general_boundary'],
            'priority'=>['sale','both','urgent','service','deferred','backlog','quiet','excluded','decision','checkout','request','review'],
        ];
        $result=[];
        foreach ($ids as $id) {
            $item=$audit[$id]??null;
            if (!is_array($item) || count($item)!==count($allowed)) self::fail('source_changed');
            $safe=[];
            foreach ($allowed as $field=>$values) {
                if (!in_array($item[$field]??null,$values,true)) self::fail('source_changed');
                $safe[$field]=$item[$field];
            }
            $result[]=$safe;
        }
        return ['audit'=>$result,'attention'=>$attention];
    }

    /** Positions count the original UI slots before intersecting native scope.
     * Never put the manager record, installation IDs or a card in the wire response. */
    private function viewPage(array $state,int $admin,string $connection,string $key,int $limit,Closure $clock,
        ?int &$asOf,?array &$cards):array
    {
        $after=$state['a'];$subject=$state['s'];
        $view=['next'=>null,'limit'=>$limit,'lane'=>$state['l']];
        if ($state['l']==='all') {
            return $this->rankedView($view,$state,$admin,$connection,$key,$clock,$asOf,$cards);
        }
        if ($state['l']==='audit') {
            [$cards,$next]=$this->viewScope($admin,$after,$limit,true);
            $asOf=$clock(false);
            $view['markers']=$this->activityMarkers($cards);
            $view['categories']=$this->forecastCategories($admin,$cards,$asOf);
            if ($next) $view['next']=$this->viewCursor($admin,$connection,$key,'audit','',$next);
            return $view+['boundary'=>$next];
        }
        require_once __DIR__.'/Manager3Perspective.php';
        $directory=Manager3Perspective::managers($this->pdo,$admin);
        if ($state['l']==='directory') {
            $cards=[];$view['managers']=[];
            foreach (array_slice($directory,$after,$limit) as $manager) {
                $ref=self::viewSubject($manager,$key,$connection);
                $view['managers'][]=['name'=>$manager['name'],
                    'ideas_cursor'=>$this->viewCursor($admin,$connection,$key,'ideas',$ref),
                    'scope_cursor'=>$this->viewCursor($admin,$connection,$key,'scope',$ref)];
            }
            if ($after+$limit<count($directory)) {
                $view['next']=$this->viewCursor($admin,$connection,$key,'directory','',$after+$limit);
            }
            return $view+['directory'=>$directory];
        }
        foreach ($directory as $person) {
            if (hash_equals($subject,self::viewSubject($person,$key,$connection))) $selected=$person;
        }
        if (!isset($selected) || !Manager3Perspective::allowed($this->pdo,$admin,$selected['id'])) self::fail('stale_cursor');
        $manager=$selected['id'];
        $view['selected']=$selected;
        if ($state['l']==='scope') {
            [$cards,$next]=$this->viewScope($manager,$after,$limit);
            $asOf=$clock(false);
            // Score the whole control batch together, never the entire feed per ID.
            $view['reasons']=$cards ? Manager3IdeaFeed::explain($this->pdo,$manager,array_column($cards,'id'),$asOf) : [];
            if (count($view['reasons'])!==count($cards)) self::fail('source_changed');
            if ($next) $view['next']=$this->viewCursor($admin,$connection,$key,'scope',$subject,$next);
            return $view+['boundary'=>$next];
        }
        $guard=function(bool $retry) use ($clock,$admin,$manager):int {
            $time=$clock($retry);
            if ($retry && !Manager3Perspective::allowed($this->pdo,$admin,$manager)) self::fail('permission_changed');
            return $time;
        };
        return $this->rankedView($view,$state,$admin,$connection,$key,$guard,$asOf,$cards);
    }

    /** Count each card in its primary section before applying either the
     * smaller review window or native visibility. Dual cards count as sales. */
    private function rankedView(array $view,array $state,int $admin,string $connection,string $key,Closure $clock,
        ?int &$asOf,?array &$cards):array
    {
        $team=$view['lane']==='all';
        $page=$state['p'];$after=$state['a'];
        $first=$page===1 && $after===0;
        $ranked=Manager3IdeaFeed::livePage($this->pdo,$team?$admin:$view['selected']['id'],
            $team?'admin':'manager',$page,$clock,$asOf,$meta,$first?'audit':null);
        $offset=($page-1)*100;
        $regular=min(100,max(0,$meta['ideas_total']-$offset));
        $active=$meta['ideas_total']-($meta['backlog_total']??0);
        if ($first) {
            foreach (['all','urgent','sale','review','watch'] as $name) {
                $count=$meta['feeds'][$name]??null;
                if (!is_int($count) || $count<0) self::fail('source_changed');
                $view['feed_counts'][$name]=$count;
            }
            $watch=$meta['watch_rows']??null;
            if (($meta['feeds']['selected']??null)!=='audit' || !is_array($watch) || !array_is_list($watch)
                || count($watch)!==$view['feed_counts']['watch'] || $active+count($watch)!==$view['feed_counts']['all']
                || ($meta['backlog_total']??0)!==$view['feed_counts']['review']) self::fail('source_changed');
            $view['watch_rows']=$watch;
        }
        if ($team) $ranked=array_slice($ranked,0,min(100,max(0,$active-$offset)));
        if ($meta['ideas_page']!==$page || $after>count($ranked)) self::fail('source_changed');
        $cards=array_slice($ranked,$after,$view['limit']);
        $positions=$meta['lane_offsets']??['active'=>0,'urgent'=>0,'service'=>0];
        if (array_sum($positions)!==min($offset,$active)) self::fail('source_changed');
        $positions['backlog']=max(0,$offset-$active);
        $positions['deferred']=$offset;
        foreach ($ranked as $slot=>$card) {
            $deferred=$slot>=$regular;
            $backlog=!empty($card['idea']['backlog']);
            $lane=$card['idea_lane']??'';
            if ($deferred!==!empty($card['deferral']['defer_until']) || (!$deferred && $backlog!==($offset+$slot>=$active))
                || ($backlog ? $lane!=='' : !in_array($lane,['sale','both','urgent','service'],true))) self::fail('source_changed');
            $section=match(true) {
                $deferred=>'deferred', $backlog=>'backlog',
                $lane==='urgent', $lane==='service'=>$lane, default=>'active',
            };
            ++$positions[$section];
            $i=$slot-$after;
            if (!isset($cards[$i])) continue;
            $check=$card['idea']['sales_check']??'';
            if (!in_array($check,['','checkout','party','origin','date','decision','changes','opportunity','first_check','terms'],true))
                self::fail('source_changed');
            $view['checks'][$i]=$check;
            $view['sections'][$i]=$section;
            $view['positions'][$i]=$positions[$section];
            $view['lanes'][$i]=$lane;
        }
        if ($after+count($cards)<count($ranked)) {
            $view['next']=$this->viewCursor($admin,$connection,$key,$view['lane'],$state['s'],$after+count($cards),$page);
        } elseif ($team ? $active>$offset+100 : $page<$meta['ideas_pages']) {
            $view['next']=$this->viewCursor($admin,$connection,$key,$view['lane'],$state['s'],0,$page+1);
        }
        return $view;
    }

    /** Only the unused part of the private 50-row budget. Do not copy times,
     * channel metadata or a reference to a dialogue outside native scope. */
    private function selfSearchIds(array $watch,int $remaining):array
    {
        $prefix=array_slice($watch,0,$remaining);
        if (!$prefix) return [];
        $ids=array_column($prefix,'id');
        if (count($ids)!==count($prefix)) self::fail('source_changed');
        $native=array_column($this->nativeRows(' AND c.id IN ('.implode(',',array_fill(0,count($ids),'?')).')',
            $ids,count($ids)),null,'id');
        $result=[];
        foreach ($prefix as $item) {
            $id=$item['id'];
            $row=$native[$id]??null;
            if (!$row) continue;
            if ($row['channel']!==$item['channel'] || $row['status']!=='ai' || $row['manager_id']!==null
                || isset($this->boundScopes[$id])) self::fail('source_changed');
            $this->boundScopes[$id]=$this->identity($row);
            $result[]=(string)$id;
        }
        return $result;
    }

    /** Compare only the native sales already in this private manager slice.
     * The administrator projection runs once outside the read transaction. */
    private function salesComparison(array $result,array $cards,int $admin,int $asOf):array
    {
        $byId=array_column($cards,null,'id');
        $selected=[];
        $comparison=array_fill(0,count($result['dialogues']),'');
        foreach ($result['dialogues'] as $i=>$row) {
            if ($result['coverage']['sections'][$i]!=='active') continue;
            $card=$byId[$row['dialogue_id']]??null;
            if (!in_array($card['idea_lane']??null,['sale','both'],true)
                || !empty($card['deferral']['defer_until'])) self::fail('source_changed');
            $selected[$i]=$card;
        }
        if (!$selected) return $comparison;
        $matches=Manager3IdeaFeed::compareSales($this->pdo,$admin,array_values($selected),$asOf);
        foreach ($selected as $i=>$card) {
            $status=$matches[$card['id']]??null;
            if (!in_array($status,['same','different','absent','deferred','changed'],true)) self::fail('source_changed');
            $comparison[$i]=$status;
        }
        return $comparison;
    }

    private function checkView(array $view,array $state,array $cards,int $admin,?int $asOf):bool
    {
        if ($view['lane']==='all') {
            return Manager3IdeaFeed::stillOpen($this->pdo,$cards,$admin,'admin',gmdate('Y-m-d H:i:s',$asOf))
                && (!isset($view['watch_rows']) || Manager3SelfSearch::rows($this->pdo,$admin,'admin',$asOf)===$view['watch_rows']);
        }
        if ($view['lane']==='audit') {
            return $this->viewScope($admin,$state['a'],$view['limit'],true)===[$cards,$view['boundary']]
                && $this->forecastCategories($admin,$cards,$asOf)===$view['categories']
                && $this->activityMarkers($cards)===$view['markers'];
        }
        $current=Manager3Perspective::managers($this->pdo,$admin);
        if ($view['lane']==='directory') return $current===$view['directory'];
        $selected=$view['selected'];$manager=$selected['id'];
        if (!in_array($selected,$current,true) || !Manager3Perspective::allowed($this->pdo,$admin,$manager)) return false;
        $same=$view['lane']==='scope'
            ? $this->viewScope($manager,$state['a'],$view['limit'])===[$cards,$view['boundary']]
                && (!$cards || Manager3IdeaFeed::explain($this->pdo,$manager,array_column($cards,'id'),$asOf)===$view['reasons'])
            : Manager3IdeaFeed::stillOpen($this->pdo,$cards,$manager,'manager',gmdate('Y-m-d H:i:s',$asOf));
        return $same && (!isset($view['watch_rows']) || Manager3SelfSearch::rows($this->pdo,$manager,'manager',$asOf)===$view['watch_rows'])
            && Manager3Perspective::allowed($this->pdo,$admin,$manager);
    }
}
