<?php
declare(strict_types=1);

/** Merge ranked work and protected waits before paging. No texts, profiles or drafts. */
final class Manager3IdeaOrder
{
    private const SIZE = 100;
    private const RESERVE_EVERY = 5;
    private array $active = [], $waiting = [], $held = [];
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
            $this->active[$id]=$entry['sort'];
            if (!empty($entry['idea']['backlog'])) {
                ++$this->backlogCount;
                continue;
            }
            if (isset($entry['idea']['long_wait']) && $entry['sort'][0]!==0) {
                $this->waiting[$id]=[$entry['idea']['since'],$id];
            }
        }
        // The live first page needs at most one page per ordering, even if
        // every protected customer is also near the front of the sales order.
        if ($this->requested===1) {
            foreach (['active','waiting','held'] as $name) {
                if (count($this->$name)<=self::SIZE) continue;
                if ($name==='active') uasort($this->$name,self::compare(...));
                else asort($this->$name);
                $this->$name=array_slice($this->$name,0,self::SIZE,true);
            }
        }
    }

    public function keep(): array
    {
        return $this->active + $this->waiting + $this->held;
    }

    /** @return array<int,array> Selected IDs in exact display order, with their private keys. */
    public function window(?array &$meta, ?string $session=null): array
    {
        $pages=max(1,intdiv(max($this->activeCount,$this->heldCount)+self::SIZE-1,self::SIZE));
        $page=min($this->requested,$pages);
        $meta=['ideas_page'=>$page,'ideas_pages'=>$pages,'ideas_total'=>$this->activeCount,'deferred_total'=>$this->heldCount];
        if ($this->backlogCount) $meta['backlog_total']=$this->backlogCount;
        $offset=($page-1)*self::SIZE;
        uasort($this->active,self::compare(...));
        asort($this->waiting);
        asort($this->held);
        $oldest=array_keys($this->waiting);
        $regular=array_keys($this->active);
        // Compare exactly the IDs already shown on earlier pages. A clock tick
        // or a price change with no movement must not create a false warning.
        $out=[];
        $prefix=hash_init('sha256');
        $held=array_keys($this->held);
        $revision=static function(int $limit) use ($session,$prefix,$held):string {
            $active=hash_final(hash_copy($prefix));
            return hash_hmac('sha256',$active.'|'.implode(',',array_slice($held,0,$limit)),(string)$session);
        };
        $i=$j=$position=$ordinary=0;
        $protected=null;
        while ($position<$offset+self::SIZE) {
            while (isset($regular[$i]) && !isset($this->active[$regular[$i]])) ++$i;
            if (!isset($regular[$i])) break;
            $id=$regular[$i];
            if ($this->active[$id][0]!==0) {
                // Guarantee the oldest outstanding turn a place in this group.
                // If it surfaced naturally, keep the fifth place in sales order.
                if ($ordinary % self::RESERVE_EVERY===0) {
                    while (isset($oldest[$j]) && !isset($this->waiting[$oldest[$j]])) ++$j;
                    $protected=$oldest[$j] ?? null;
                }
                if (++$ordinary % self::RESERVE_EVERY===0 && $protected!==null && isset($this->waiting[$protected])) {
                    $id=$protected;
                }
            }
            if ($session!==null) {
                if ($position===$offset && $offset>0) $meta['ideas_previous_revision']=$revision($offset);
                hash_update($prefix,$id.',');
            }
            if ($position++ >= $offset) $out[$id]=$this->active[$id] ?? $this->waiting[$id];
            unset($this->active[$id],$this->waiting[$id]);
        }
        if ($session!==null) {
            // Deferred-only pages have no active row at the page boundary.
            if ($offset>0) $meta['ideas_previous_revision'] ??= $revision($offset);
            $meta['ideas_revision']=$revision($offset+self::SIZE);
        }
        return $out + array_slice($this->held,$offset,self::SIZE,true);
    }
}
