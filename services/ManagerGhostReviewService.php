<?php
declare(strict_types=1);

require_once __DIR__.'/ManagerGhostReviewSource.php';
require_once __DIR__.'/ManagerConversationAccessPolicy.php';

/** This service writes only review assignments and verdicts. Never wake a draft worker. */
final class ManagerGhostReviewService
{
    private const PROJECT='anytour';
    private const OWNER_ACTIONS=['overview'];
    private const REVIEWER_ACTIONS=['queue','vote'];

    private function __construct(private PDO $pdo,private int $actor,private bool $writing) {}

    public static function member(?array $manager): bool
    {
        return ProjectConfig::projectId()===self::PROJECT && $manager && !empty($manager['is_active'])
            && in_array($manager['role']??null,['manager','admin'],true)
            && ProjectAccessService::canAccess((int)$manager['id'],self::PROJECT);
    }

    private static function error(string $name): array
    {
        return ['ok'=>false,'error'=>$name];
    }

    public static function handle(int $actor,array $input): array
    {
        $action=$input['action']??null;
        $write=$action==='vote';
        $started=false;
        try {
            ProjectAccessService::initializeReadOnly();
            $pdo=ConversationDb::connection();
            if($pdo->inTransaction())return self::error('unavailable');
            if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'){
                $pdo->exec('SET TRANSACTION ISOLATION LEVEL '.($write?'READ COMMITTED':'REPEATABLE READ'));
                if(!$write)$pdo->exec('SET TRANSACTION READ ONLY');
            }
            $pdo->beginTransaction();
            $started=true;
            $manager=ManagerAuthService::byId($actor,$write);
            if(!self::member($manager))return self::error('forbidden');
            $owner=ManagerAuthService::isAdmin($manager);
            if(!in_array($action,$owner?self::OWNER_ACTIONS:self::REVIEWER_ACTIONS,true))return self::error('forbidden');
            $service=new self($pdo,$actor,$write);
            $result=$write?$service->submit($input):$service->listing($owner);
            if(!$result['ok'])return $result;
            $pdo->commit();
            $started=false;
            if(!$write){
                $fresh=ManagerAuthService::byId($actor);
                if(!self::member($fresh)||ManagerAuthService::isAdmin($fresh)!==$owner)return self::error('forbidden');
                if(!$owner&&!$service->stillVisible($result['items']))return self::error('case_changed');
            }
            return $result;
        }catch(Throwable $ignored){
            return self::error('unavailable');
        }finally{
            if($started&&$pdo->inTransaction())$pdo->rollBack();
        }
    }

    private function rows(string $sql,array $args=[]): array
    {
        $q=$this->pdo->prepare($sql);
        $q->execute($args);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        $q->closeCursor();
        return $rows;
    }

    private function lock(): string
    {
        return $this->writing&&$this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
    }

    // The owner and assigned reviewers get the frozen projection. Internal IDs stay server-side.
    private const BASE="SELECT p.job_id,p.ghost_id,p.latest_message_id,p.manager_id AS prepared_for,
            p.instruction_revision,l.receipt_id,i.packet_sha256,c.id,c.project_key,c.source_id,
            c.status,c.manager_id,c.channel,c.started_at,c.last_message_at
        FROM manager_prepared_replies p JOIN conversations c ON c.id=p.conversation_id AND c.project_key=p.project_key
        JOIN manager_prepared_reply_input_links l ON l.job_id=p.job_id
        JOIN manager_prepared_reply_inputs i ON i.receipt_id=l.receipt_id AND i.job_id=p.job_id
        JOIN manager_ghost_modes m ON m.job_id=p.job_id AND m.result_kind='sol'
        JOIN projects pr ON pr.project_key=c.project_key AND pr.is_active=1
        LEFT JOIN conversation_sources s ON s.id=c.source_id AND s.project_id=pr.id AND s.is_active=1
        WHERE p.project_key='anytour' AND c.is_test=0 AND p.ghost_id IS NOT NULL AND p.status='ready'
            AND p.purpose='background' AND (c.source_id IS NULL OR c.source_id=0 OR s.id IS NOT NULL) ";

    private function locate(string $id,string $revision): ?array
    {
        // Resolve only the actor's assignment through its index. The source table
        // has a job primary key, but no index on the public-facing Ghost version.
        $jobs=$this->rows('SELECT job_id FROM manager_ghost_reviews WHERE reviewer_id=? AND case_revision=?
            AND reviewed_at IS NULL LIMIT 2',[$this->actor,$revision]);
        if(count($jobs)!==1)return null;
        return $this->rows(self::BASE.' AND p.job_id=? AND p.ghost_id=?'.$this->lock(),[$jobs[0]['job_id'],$id])[0]??null;
    }

    private function view(array $row): ?array
    {
        $data=ManagerGhostReviewSource::read($this->pdo,$row['job_id']);
        if(!$data||$data['ghost_id']!==$row['ghost_id'])return null;
        // Reassignment to another source invalidates an outstanding review.
        $revision=hash('sha256',$data['revision'].'|'.(int)$row['source_id'].'|'.$row['channel']);
        unset($data['ghost_id'],$data['revision']);
        return ['id'=>$row['ghost_id'],'revision'=>$revision]+$data;
    }

    /** Run after the worker has persisted both the answer and its Sol provenance. */
    public static function autoAssign(string $job): bool
    {
        if(PHP_SAPI!=='cli'||ProjectConfig::projectId()!==self::PROJECT)return false;
        ProjectAccessService::initializeReadOnly();
        $pdo=ConversationDb::connection();
        if($pdo->inTransaction())return false;
        // Verify and redact the retained packet before locking any staff account.
        $reader=new self($pdo,0,false);
        $team=$reader->team();
        if(count($team)!==3)return false;
        $row=$reader->rows(self::BASE.' AND p.job_id=?',[$job])[0]??null;
        $item=$row?$reader->view($row):null;
        if(!$item)return false;
        if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql')$pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $pdo->beginTransaction();
        try {
            $service=new self($pdo,0,true);
            if(!$service->assignTeam($team,$row,$item))return false;
            $pdo->commit();
            return true;
        }finally{
            if($pdo->inTransaction())$pdo->rollBack();
        }
    }

    /** Retry recent missing groups from the existing minute tick. No generation or notifications. */
    public static function recoverRecent(): array
    {
        $counts=['review_recovered'=>0,'review_skipped'=>0,'review_errors'=>0];
        if(PHP_SAPI!=='cli'||ProjectConfig::projectId()!==self::PROJECT)return $counts;
        $pdo=ConversationDb::connection();
        if($pdo->inTransaction())return $counts;
        $reader=new self($pdo,0,false);
        $now=time();
        $rows=$reader->rows(self::BASE." AND p.expires_at>? AND p.prepared_at>=?
            AND NOT EXISTS (SELECT 1 FROM manager_ghost_reviews r WHERE r.job_id=p.job_id)
            ORDER BY p.latest_message_id,p.job_id LIMIT 25",[gmdate('Y-m-d H:i:s',$now),gmdate('Y-m-d H:i:s',$now-300)]);
        foreach($rows as $row){
            try {
                ++$counts[self::autoAssign($row['job_id'])?'review_recovered':'review_skipped'];
            }catch(Throwable $ignored){
                ++$counts['review_errors'];
            }
        }
        return $counts;
    }

    private function team(): array
    {
        // A shift determines notifications only. Keep the same reviewers across shifts.
        $rows=$this->rows("SELECT m.id FROM managers m JOIN manager_projects mp ON mp.manager_id=m.id
            JOIN projects p ON p.id=mp.project_id WHERE m.is_active=1 AND m.role='manager'
            AND p.project_key='anytour' AND p.is_active=1 ORDER BY m.id".$this->lock());
        return array_map('intval',array_column($rows,'id'));
    }

    private function assignTeam(array $team,array $source,array $item): bool
    {
        $job=$source['job_id'];
        // Match vote lock order: staff before conversations. Revalidate the roster,
        // answer and input versions and routing under the write transaction.
        $this->rows('SELECT id FROM managers WHERE id IN (?,?,?) ORDER BY id'.$this->lock(),$team);
        if($this->team()!==$team)return false;
        $row=$this->rows(self::BASE.' AND p.job_id=?'.$this->lock(),[$job])[0]??null;
        if(!$row)return false;
        foreach(['id','ghost_id','latest_message_id','instruction_revision','receipt_id','packet_sha256','source_id','channel'] as $key){
            if($row[$key]!==$source[$key])return false;
        }
        foreach($team as $id){
            if(!$this->eligible($id,$row))return false;
        }
        $existing=$this->assignments($job);
        if($existing)return array_map('intval',array_column($existing,'reviewer_id'))===$team
            &&array_unique(array_column($existing,'case_revision'))===[$item['revision']];
        // The conversation is locked. A delayed worker must never insert an older
        // question behind a follow-up that has already been shown to the team.
        if($this->rows('SELECT 1 FROM manager_ghost_reviews r JOIN manager_prepared_replies p ON p.job_id=r.job_id
            WHERE p.conversation_id=? AND p.latest_message_id>=? LIMIT 1',[$row['id'],$row['latest_message_id']]))return false;
        $q=$this->pdo->prepare('INSERT INTO manager_ghost_reviews(job_id,case_revision,reviewer_id,assigned_at)
            VALUES(?,?,?,?)');
        $now=gmdate('Y-m-d H:i:s');
        foreach($team as $id)$q->execute([$job,$item['revision'],$id,$now]);
        return true;
    }

    private function eligible(int $reviewer,array $row): bool
    {
        return ManagerConversationAccessPolicy::canView($reviewer,$row,$this->writing);
    }

    /** Flag potential prior exposure at vote time without excluding the case owner. */
    private function participant(array $row): bool
    {
        if($this->actor===(int)$row['prepared_for']||$this->actor===(int)$row['manager_id'])return true;
        $args=[$row['id'],(string)$this->actor];
        return (bool)$this->rows("SELECT 1 FROM messages WHERE conversation_id=? AND sender_type='manager' AND sender_id=? LIMIT 1",$args)
            ||(bool)$this->rows("SELECT 1 FROM conversation_events WHERE conversation_id=? AND actor_type='manager'
                AND actor_id=? AND event_type IN ('manager_ghost_shown','manager_ghost_accepted','manager_ghost_edited') LIMIT 1",$args);
    }

    private function stillVisible(array $items): bool
    {
        foreach($items as $item){
            $row=$this->locate($item['id'],$item['revision']);
            if(!$row||!$this->eligible($this->actor,$row)||!$this->pending($row,$item['revision']))return false;
            if(($this->view($row)['revision']??null)!==$item['revision'])return false;
        }
        return true;
    }

    // Exclude obsolete versions if a later answer has already been graded.
    private const PENDING=" AND p.job_id IN (SELECT job_id FROM manager_ghost_reviews
            WHERE reviewer_id=? AND reviewed_at IS NULL)
        AND NOT EXISTS (SELECT 1 FROM manager_ghost_reviews later JOIN manager_prepared_replies newer ON newer.job_id=later.job_id
            WHERE later.reviewer_id=? AND later.reviewed_at IS NOT NULL AND newer.conversation_id=p.conversation_id
            AND newer.latest_message_id>p.latest_message_id)";

    private function matchesAssignment(array $row,string $revision): bool
    {
        return (bool)$this->rows('SELECT 1 FROM manager_ghost_reviews WHERE job_id=? AND reviewer_id=?
            AND case_revision=? AND reviewed_at IS NULL'.$this->lock(),[$row['job_id'],$this->actor,$revision]);
    }

    private function pending(array $row,string $revision): bool
    {
        if(!$this->matchesAssignment($row,$revision))return false;
        // An unavailable or withdrawn earlier input must not block a whole conversation.
        $rows=$this->rows(self::BASE.self::PENDING.' AND p.conversation_id=? AND p.latest_message_id<=?
            ORDER BY p.latest_message_id,p.job_id',[$this->actor,$this->actor,$row['id'],$row['latest_message_id']]);
        foreach($rows as $candidate){
            if($candidate['job_id']===$row['job_id'])return true;
            $earlier=$this->view($candidate);
            if($earlier&&$this->matchesAssignment($candidate,$earlier['revision']))return false;
        }
        return false;
    }

    private function assignments(string $job): array
    {
        return $this->rows("SELECT r.reviewer_id,r.case_revision,r.verdict,r.reason,r.comment_text,r.improvement,
            r.participant,m.display_name,m.role,m.is_active FROM manager_ghost_reviews r JOIN managers m ON m.id=r.reviewer_id
            WHERE r.job_id=? ORDER BY r.reviewer_id".$this->lock(),[$job]);
    }

    private function summary(array $assigned,array $row): array
    {
        $votes=[];
        $waiting=[];
        $unavailable=[];
        foreach($assigned as $r){
            $id=(int)$r['reviewer_id'];
            $name=trim((string)$r['display_name'])?:'Менеджер №'.$id;
            if($r['verdict']===null){
                if($r['role']!=='manager'||!(int)$r['is_active']||!$this->eligible($id,$row))$unavailable[]=$id;
                else $waiting[]=$name;
                continue;
            }
            $votes[]=['name'=>$name,'verdict'=>$r['verdict'],'reason'=>$r['reason'],
                'comment'=>$r['comment_text'],'improvement'=>$r['improvement'],'participant'=>(bool)$r['participant']];
        }
        return ['votes'=>$votes,'waiting'=>$waiting,'unavailable'=>count($unavailable),
            'pending'=>count($waiting)+count($unavailable),
            'disputed'=>count(array_unique(array_column($votes,'verdict')))>1];
    }

    private function listing(bool $owner): array
    {
        if(!$owner){
            $counts=$this->rows('SELECT COUNT(*) AS n FROM manager_ghost_reviews WHERE reviewer_id=? AND reviewed_at IS NOT NULL',[$this->actor]);
            $items=[];
            $remaining=0;
            // Keep looking past wholly inaccessible pages, without returning their contents or counts.
            for($offset=0;!$items;$offset+=100){
                $rows=$this->rows(self::BASE.self::PENDING." ORDER BY p.latest_message_id,p.job_id LIMIT 100 OFFSET $offset",
                    [$this->actor,$this->actor]);
                $visible=array_values(ManagerConversationAccessPolicy::visibleRows($this->actor,$rows));
                foreach($visible as $index=>$row){
                    $item=$this->view($row);
                    if(!$item||!$this->matchesAssignment($row,$item['revision']))continue;
                    // Count assignments with access. Open only the next usable packet.
                    $items[]=$item;
                    $remaining=count($visible)-$index;
                    break;
                }
                if(count($rows)<100)break;
            }
            return ['ok'=>true,'items'=>$items,'remaining'=>$remaining,'completed'=>(int)$counts[0]['n']];
        }

        $cases=$this->rows(self::BASE." AND EXISTS (SELECT 1 FROM manager_ghost_reviews r WHERE r.job_id=p.job_id)
            ORDER BY p.prepared_at DESC,p.latest_message_id DESC,p.job_id LIMIT 25");
        $result=['ok'=>true,'cases'=>[],'team_size'=>count($this->team())];
        foreach($cases as $row){
            $item=$this->view($row);
            if(!$item)continue;
            $assigned=$this->assignments($row['job_id']);
            if(array_unique(array_column($assigned,'case_revision'))!==[$item['revision']])continue;
            $result['cases'][]=$item+$this->summary($assigned,$row);
        }
        return $result;
    }

    private function submit(array $input): array
    {
        foreach(['id','revision'] as $key){
            if(!is_string($input[$key]??null)||!preg_match('/\A[a-f0-9]{64}\z/D',$input[$key]))return self::error('invalid_request');
        }
        $row=$this->locate($input['id'],$input['revision']);
        if(!$row)return self::error('not_found');
        if(!$this->pending($row,$input['revision'])||!$this->eligible($this->actor,$row))return self::error('not_found');
        $item=$this->view($row);
        if(!$item||!hash_equals($item['revision'],$input['revision']))return self::error('case_changed');
        return $this->vote($row,$input);
    }

    private function vote(array $row,array $input): array
    {
        $verdict=$input['verdict']??null;
        $reason=$input['reason']??null;
        if(!in_array($verdict,['ok','minor','major','critical','insufficient'],true)
            ||!in_array($reason,$verdict==='ok'?['none']:['context','question','facts','promise','step','style','other'],true))
            return self::error('invalid_vote');
        foreach(['comment','improvement'] as $key){
            $value=$input[$key]??'';
            if(!is_string($value)||mb_strlen($value,'UTF-8')>1000||preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u',$value))
                return self::error('invalid_vote');
            $value=trim($value);
            if($value!==''&&ManagerExternalBenchmarkTextRedactor::redactForExternalBenchmark($value)!==$value)
                return self::error('invalid_vote');
            $input[$key]=$value;
        }
        if($verdict!=='ok'&&!preg_match('/[\p{L}\p{N}]/u',$input['comment']))return self::error('invalid_vote');
        $q=$this->pdo->prepare('UPDATE manager_ghost_reviews SET verdict=?,reason=?,comment_text=?,improvement=?,participant=?,reviewed_at=?
            WHERE job_id=? AND reviewer_id=? AND case_revision=? AND reviewed_at IS NULL');
        $q->execute([$verdict,$reason,$input['comment'],$input['improvement'],(int)$this->participant($row),gmdate('Y-m-d H:i:s'),
            $row['job_id'],$this->actor,$input['revision']]);
        return $q->rowCount()===1?['ok'=>true]:self::error('conflict');
    }
}
