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
    private function viewScope(int $manager,int $after,int $limit):array
    {
        $params=$after?[$after]:[];
        $where=Manager3ReadAccess::openPredicate($this->pdo);
        $filter=Manager3IdeaFeed::managerPredicate($manager,$params);
        $raw=$this->nativeRows(($after?' AND c.id<?':'')." AND $where AND $filter",$params,$limit+1,true);
        $batch=array_slice($raw,0,$limit);
        $last=$batch?(int)end($batch)['id']:0;
        return [ManagerConversationAccessPolicy::visibleRows($manager,$batch),count($raw)>$limit?$last:0];
    }

    /** Positions count the original UI slots before intersecting native scope.
     * Never put the manager record, installation IDs or a card in the wire response. */
    private function viewPage(array $state,int $admin,string $connection,string $key,int $limit,Closure $clock,
        ?int &$asOf,?array &$cards):array
    {
        require_once __DIR__.'/Manager3Perspective.php';
        $directory=Manager3Perspective::managers($this->pdo,$admin);
        $after=$state['a'];$page=$state['p'];$subject=$state['s'];
        $view=['next'=>null,'limit'=>$limit,'lane'=>$state['l']];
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
        $ranked=Manager3IdeaFeed::livePage($this->pdo,$manager,'manager',$page,$guard,$asOf,$meta);
        if ($meta['ideas_page']!==$page || $after>count($ranked)) self::fail('source_changed');
        $cards=array_slice($ranked,$after,$limit);
        $offset=($page-1)*100;
        $regular=min(100,max(0,$meta['ideas_total']-$offset));
        $active=$meta['ideas_total']-($meta['backlog_total']??0);
        foreach ($cards as $i=>$card) {
            $slot=$after+$i;
            $section=$slot>=$regular?'deferred':($offset+$slot>=$active?'backlog':'active');
            if (($section==='deferred')!==!empty($card['deferral']['defer_until'])
                || ($section!=='deferred' && ($section==='backlog')!==!empty($card['idea']['backlog']))) self::fail('source_changed');
            $check=$card['idea']['sales_check']??'';
            if (!in_array($check,['','checkout','party','origin','date','decision','changes','opportunity','first_check','terms'],true))
                self::fail('source_changed');
            $view['checks'][$i]=$check;
            $view['sections'][$i]=$section;
            $view['positions'][$i]=1+$offset+$slot - match($section){'deferred'=>$regular,'backlog'=>$active,default=>0};
        }
        if ($after+count($cards)<count($ranked)) {
            $view['next']=$this->viewCursor($admin,$connection,$key,'ideas',$subject,$after+count($cards),$page);
        } elseif ($page<$meta['ideas_pages']) {
            $view['next']=$this->viewCursor($admin,$connection,$key,'ideas',$subject,0,$page+1);
        }
        return $view;
    }

    private function checkView(array $view,array $state,array $cards,int $admin,?int $asOf):bool
    {
        $current=Manager3Perspective::managers($this->pdo,$admin);
        if ($view['lane']==='directory') return $current===$view['directory'];
        $selected=$view['selected'];$manager=$selected['id'];
        if (!in_array($selected,$current,true) || !Manager3Perspective::allowed($this->pdo,$admin,$manager)) return false;
        $same=$view['lane']==='scope'
            ? $this->viewScope($manager,$state['a'],$view['limit'])===[$cards,$view['boundary']]
                && (!$cards || Manager3IdeaFeed::explain($this->pdo,$manager,array_column($cards,'id'),$asOf)===$view['reasons'])
            : Manager3IdeaFeed::stillOpen($this->pdo,$cards,$manager,'manager',gmdate('Y-m-d H:i:s',$asOf));
        return $same && Manager3Perspective::allowed($this->pdo,$admin,$manager);
    }
}
