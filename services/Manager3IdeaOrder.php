<?php
declare(strict_types=1);

/** Page independent queues, never inserting a waiting customer into the sales ranking. */
final class Manager3IdeaOrder
{
    private const SIZE = 100;
    private array $sales = [], $work = [], $backlog = [], $held = [], $lanes = [];
    private int $activeCount = 0, $heldCount = 0, $backlogCount = 0;

    public function __construct(private int $requested)
    {
        if ($requested < 1) throw new InvalidArgumentException('invalid_ideas_page');
    }

    private static function compare(array $a, array $b): int
    {
        // PHP compares array lengths first. Calendar reminders have shorter keys.
        return ($a[0]<=>$b[0]) ?: ($a<=>$b);
    }

    private function sortQueues(): void
    {
        uasort($this->sales,self::compare(...));
        uasort($this->work,self::compare(...));
        asort($this->backlog);
        asort($this->held);
    }

    public function add(array $batch): void
    {
        foreach ($batch as $entry) {
            $id=(int)$entry['id'];
            $until=$entry['deferral']['defer_until'] ?? 0;
            if ($until) {
                ++$this->heldCount;
                $this->held[$id]=[$until,$id];
                continue;
            }
            ++$this->activeCount;
            if (!empty($entry['idea']['backlog'])) {
                ++$this->backlogCount;
                $this->backlog[$id]=$entry['sort'];
                continue;
            }
            $lane=$entry['idea_lane'] ?? 'sale';
            $this->lanes[$id]=$lane;
            if ($lane==='urgent' || $lane==='service') {
                $this->work[$id]=$entry['sort'];
            } else {
                $this->sales[$id]=$entry['sort'];
            }
        }
        // Keep only the best possible page in each stream, even on a cold index.
        if ($this->requested===1 && max(count($this->sales),count($this->work),count($this->held),count($this->backlog))>self::SIZE) {
            $this->sortQueues();
            foreach (['sales','work','backlog','held'] as $name) {
                $this->$name=array_slice($this->$name,0,self::SIZE,true);
            }
            $this->lanes=array_intersect_key($this->lanes,$this->sales+$this->work);
        }
    }

    public function keep(): array
    {
        return $this->sales+$this->work+$this->backlog+$this->held;
    }

    /** One full card per conversation. A dual-purpose row also supplies an urgent shortcut. */
    public function window(?array &$meta, ?string $session=null): array
    {
        $pages=max(1,intdiv(max($this->activeCount,$this->heldCount)+self::SIZE-1,self::SIZE));
        $page=min($this->requested,$pages);
        $meta=['ideas_page'=>$page,'ideas_pages'=>$pages,'ideas_total'=>$this->activeCount,'deferred_total'=>$this->heldCount];
        if ($this->backlogCount) $meta['backlog_total']=$this->backlogCount;
        $this->sortQueues();
        $offset=($page-1)*self::SIZE;
        $prefix=hash_init('sha256');
        $held=array_keys($this->held);
        $revision=static function(int $limit) use ($session,$prefix,$held):string {
            $active=hash_final(hash_copy($prefix));
            return hash_hmac('sha256',$active.'|'.implode(',',array_slice($held,0,$limit)),(string)$session);
        };
        $counts=['active'=>0,'urgent'=>0,'service'=>0];
        $s=$w=$b=0;
        for ($i=1;$i<=$page;++$i) {
            if ($i===$page && $page>1) {
                $meta['lane_offsets']=$counts;
                if ($session!==null) $meta['ideas_previous_revision']=$revision($offset);
            }
            // Guarantee space to both streams. Unused capacity passes to the
            // other stream before history. Neither order depends on batch size.
            $n=min(count($this->sales)-$s,max(intdiv(self::SIZE,2),self::SIZE-count($this->work)+$w));
            $m=min(count($this->work)-$w,self::SIZE-$n);
            $out=array_slice($this->sales,$s,$n,true)+array_slice($this->work,$w,$m,true);
            $s+=$n;
            $w+=$m;
            foreach ($out as $id=>$sort) {
                $lane=$this->lanes[$id];
                ++$counts[in_array($lane,['sale','both'],true)?'active':$lane];
            }
            $history=array_slice($this->backlog,$b,self::SIZE-$n-$m,true);
            $out+=$history;
            $b+=count($history);
            if ($session!==null) foreach ($out as $id=>$sort) {
                hash_update($prefix,$id.':'.($this->lanes[$id]??'backlog').',');
            }
        }
        if ($session!==null) $meta['ideas_revision']=$revision($offset+self::SIZE);
        return $out+array_slice($this->held,$offset,self::SIZE,true);
    }
}
