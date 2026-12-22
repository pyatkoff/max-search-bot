<?php
declare(strict_types=1);

require_once __DIR__.'/ManagerGhostReviewSource.php';
require_once __DIR__.'/ManagerGhostReviewTeam.php';
require_once __DIR__.'/ManagerGhostAstraService.php';
require_once __DIR__.'/ManagerConversationAccessPolicy.php';

/** This service writes only the review roster and verdicts. Never wake a draft worker. */
final class ManagerGhostReviewService
{
    private const PROJECT='anytour';
    private const OWNER_ACTIONS=['overview','save_team'];
    private const REVIEWER_ACTIONS=['queue','vote'];

    private function __construct(private PDO $pdo,private int $actor,private bool $writing) {}

    public static function member(?array $manager,bool $write=false): bool
    {
        return ProjectConfig::projectId()===self::PROJECT && $manager && !empty($manager['is_active'])
            && in_array($manager['role']??null,['manager','admin'],true)
            && ProjectAccessService::canAccess((int)$manager['id'],self::PROJECT,$write)
            && (ManagerAuthService::isAdmin($manager)
                ||ManagerGhostReviewTeam::selected(ConversationDb::connection(),(int)$manager['id'],$write));
    }

    private static function error(string $name): array
    {
        return ['ok'=>false,'error'=>$name];
    }

    public static function handle(int $actor,array $input): array
    {
        $action=$input['action']??null;
        $write=in_array($action,['vote','save_team'],true);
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
            if(!self::member($manager,$write))return self::error('forbidden');
            $owner=ManagerAuthService::isAdmin($manager);
            // Report access and an invitation to grade are separate capabilities.
            $reviewer=!$owner||ManagerGhostReviewTeam::selected($pdo,$actor,$action==='vote');
            if(!($owner&&in_array($action,self::OWNER_ACTIONS,true))
                &&!($reviewer&&in_array($action,self::REVIEWER_ACTIONS,true)))return self::error('forbidden');
            $service=new self($pdo,$actor,$write);
            if($action==='save_team'){
                $error=ManagerGhostReviewTeam::save($pdo,$actor,$input);
                if($error)return self::error($error);
                // Release the roster before reading any transcripts.
                $pdo->commit();
                $started=false;
                return self::handle($actor,['action'=>'overview']);
            }
            $result=match($action){
                'vote'=>$service->submit($input),
                'overview'=>$service->overview($input,$reviewer),
                'queue'=>$service->queue(),
            };
            if(!$result['ok'])return $result;
            $pdo->commit();
            $started=false;
            if(!$write){
                $fresh=ManagerAuthService::byId($actor);
                if(!self::member($fresh)||ManagerAuthService::isAdmin($fresh)!==$owner)return self::error('forbidden');
                if($owner&&ManagerGhostReviewTeam::selected($pdo,$actor)!==$reviewer)return self::error('case_changed');
                if($action==='queue'&&!$service->stillVisible($result['items']))return self::error('case_changed');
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
    private const FIELDS="SELECT p.job_id,p.ghost_id,p.prepared_at,p.latest_message_id,p.manager_id AS prepared_for,
            p.instruction_revision,l.receipt_id,i.packet_sha256,c.id,c.project_key,c.source_id,
            c.status,c.manager_id,c.channel,c.started_at,c.last_message_at ";

    private const ARCHIVE="FROM manager_prepared_replies p JOIN conversations c ON c.id=p.conversation_id AND c.project_key=p.project_key
        JOIN manager_prepared_reply_input_links l ON l.job_id=p.job_id
        JOIN manager_prepared_reply_inputs i ON i.receipt_id=l.receipt_id AND i.job_id=p.job_id
            AND i.admin_id=0 AND i.connection_id='00000000000000000000000000000000'
        JOIN customer_channels cc ON cc.id=c.customer_channel_id AND cc.customer_id=c.customer_id
            AND cc.project_key=c.project_key AND cc.channel=c.channel
        JOIN manager_ghost_modes m ON m.job_id=p.job_id AND m.result_kind='sol' AND m.requested_tier IN ('default','fast')
        JOIN projects pr ON pr.project_key=c.project_key AND pr.is_active=1
        LEFT JOIN conversation_sources s ON s.id=c.source_id AND s.project_id=pr.id AND s.is_active=1
        WHERE p.project_key='anytour' AND c.is_test=0 AND c.channel IN ('max','telegram') AND p.prepared_at IS NOT NULL
            AND p.ghost_id IS NOT NULL AND p.status='ready'
            AND p.purpose='background' AND (c.source_id IS NULL OR c.source_id=0 OR s.id IS NOT NULL) ";

    public static function archive(): string
    {
        return self::ARCHIVE.' AND NOT '.InternalOwnerDialogueScope::conversationSql('c');
    }

    /** Bind imports to the same validated, redacted version that humans see. */
    public static function retained(PDO $pdo,string $job): ?array
    {
        if(PHP_SAPI!=='cli'||!$pdo->inTransaction())return null;
        return self::validatedVersion($pdo,$job);
    }

    /** Only the revision is needed for a read-only comparison. */
    public static function reviewRevision(PDO $pdo,string $job): ?string
    {
        if(!$pdo->inTransaction())return null;
        return self::validatedVersion($pdo,$job)['revision']??null;
    }

    private static function validatedVersion(PDO $pdo,string $job): ?array
    {
        $service=new self($pdo,0,false);
        $row=$service->rows(self::FIELDS.',p.proposal_sha256 '.self::archive().' AND p.job_id=?',[$job])[0]??null;
        $item=$row?$service->view($row,false):null;
        return $item?['revision'=>$item['revision']]+array_intersect_key($row,
            array_flip(['proposal_sha256','packet_sha256','instruction_revision','source_id','channel'])):null;
    }

    /** Metadata only. Packet integrity and redaction are checked on display. */
    public static function archiveCount(PDO $pdo): int
    {
        return (int)$pdo->query('SELECT COUNT(*) '.self::archive())->fetchColumn();
    }

    /** Installed APP check. Exercise the normal queues, return only aggregate availability. */
    public static function readiness(PDO $pdo): array
    {
        if(PHP_SAPI!=='cli'||!$pdo->inTransaction())throw new LogicException('review_status_only');
        $next=[];
        foreach(ManagerGhostReviewTeam::read($pdo)['roster'] as $member){
            if(!$member['selected'])continue;
            $reviewer=new self($pdo,$member['id'],false);
            $items=$reviewer->queue()['items'];
            if($items&&$reviewer->stillVisible($items))$next[]=$items[0]['revision'];
        }
        return ['ready_reviewers'=>count($next),'distinct_next'=>count(array_unique($next))];
    }

    private function locate(string $id): ?array
    {
        // Resolve the public version without a locking scan. Lock only the exact job.
        $jobs=$this->rows('SELECT job_id FROM manager_prepared_replies WHERE ghost_id=? LIMIT 2',[$id]);
        if(count($jobs)!==1)return null;
        return $this->rows(self::FIELDS.self::archive().' AND p.job_id=? AND p.ghost_id=?'.$this->lock(),
            [$jobs[0]['job_id'],$id])[0]??null;
    }

    private function view(array $row,bool $display=true): ?array
    {
        $data=ManagerGhostReviewSource::read($this->pdo,$row['job_id'],$display);
        if(!$data||$data['ghost_id']!==$row['ghost_id'])return null;
        // Reassignment to another source invalidates an outstanding review.
        $revision=hash('sha256',$data['revision'].'|'.(int)$row['source_id'].'|'.$row['channel']);
        unset($data['ghost_id'],$data['revision']);
        return ['id'=>$row['ghost_id'],'revision'=>$revision]+$data;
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
            $row=$this->locate($item['id']);
            if(!$row||!$this->eligible($this->actor,$row)||!$this->pending($row,$item['revision']))return false;
            if(($this->view($row)['revision']??null)!==$item['revision'])return false;
        }
        return true;
    }

    // Exclude obsolete versions if a later answer has already been graded.
    private const PENDING=" AND NOT EXISTS (SELECT 1 FROM manager_ghost_reviews own
            WHERE own.job_id=p.job_id AND own.reviewer_id=? AND own.reviewed_at IS NOT NULL)
        AND NOT EXISTS (SELECT 1 FROM manager_ghost_reviews later JOIN manager_prepared_replies newer ON newer.job_id=later.job_id
            WHERE later.reviewer_id=? AND later.reviewed_at IS NOT NULL AND newer.conversation_id=p.conversation_id
            AND newer.latest_message_id>p.latest_message_id)";

    /** Pre-existing pending assignments remain pinned to their original version. */
    private function reviewable(array $row,string $revision): bool
    {
        $prior=$this->rows('SELECT case_revision,reviewed_at FROM manager_ghost_reviews
            WHERE job_id=? AND reviewer_id=?'.$this->lock(),[$row['job_id'],$this->actor]);
        return !$prior||($prior[0]['reviewed_at']===null&&$prior[0]['case_revision']===$revision);
    }

    private function pending(array $row,string $revision): bool
    {
        if(!$this->reviewable($row,$revision))return false;
        // An unavailable or withdrawn earlier input must not block a whole conversation.
        $rows=$this->rows(self::FIELDS.self::archive().self::PENDING.' AND p.conversation_id=? AND p.latest_message_id<=?
            ORDER BY p.latest_message_id,p.job_id',[$this->actor,$this->actor,$row['id'],$row['latest_message_id']]);
        foreach($rows as $candidate){
            if($candidate['job_id']===$row['job_id'])return true;
            $earlier=$this->view($candidate);
            if($earlier&&$this->reviewable($candidate,$earlier['revision']))return false;
        }
        return false;
    }

    private function summary(array $assigned,string $revision,array $reviewers,array $visible,string $job,bool $incomplete): array
    {
        $votes=[];
        $waiting=[];
        $unavailable=0;
        foreach($assigned as $r){
            $id=(int)$r['reviewer_id'];
            if($r['case_revision']!==$revision){
                // Old grades cannot be transferred to another version.
                if(isset($reviewers[$id]))++$unavailable;
                unset($reviewers[$id]);
                continue;
            }
            if($r['verdict']===null)continue;
            unset($reviewers[$id]);
            $name=trim((string)$r['display_name'])?:'Менеджер №'.$id;
            $votes[]=['name'=>$name,'verdict'=>$r['verdict'],'reason'=>$r['reason'],
                'comment'=>$r['comment_text'],'improvement'=>$r['improvement'],'participant'=>(bool)$r['participant']];
        }
        foreach($reviewers as $id=>$name){
            if(isset($visible[$id][$job]))$waiting[]=$name;
            else ++$unavailable;
        }
        // A disabled reviewer must not turn a partial result into a complete panel.
        if($incomplete)$unavailable=max($unavailable,4-count($votes)-count($waiting));
        return ['votes'=>$votes,'waiting'=>$waiting,'unavailable'=>$unavailable,
            'pending'=>count($waiting)+$unavailable,
            'disputed'=>count(array_unique(array_column($votes,'verdict')))>1];
    }

    private function queue(): array
    {
        $counts=$this->rows('SELECT COUNT(*) AS n FROM manager_ghost_reviews WHERE reviewer_id=? AND reviewed_at IS NOT NULL',[$this->actor]);
        $items=[];
        $remaining=0;
        // Keep looking past wholly inaccessible pages, without returning their contents or counts.
        for($offset=0;!$items;$offset+=100){
            $rows=$this->rows(self::FIELDS.self::archive().self::PENDING." ORDER BY p.latest_message_id,p.job_id LIMIT 100 OFFSET $offset",
                [$this->actor,$this->actor]);
            $visible=array_values(ManagerConversationAccessPolicy::visibleRows($this->actor,$rows));
            foreach($visible as $index=>$row){
                $item=$this->view($row);
                if(!$item||!$this->reviewable($row,$item['revision']))continue;
                // Count assignments with access. Open only the next usable packet.
                $items[]=$item;
                $remaining=count($visible)-$index;
                break;
            }
            if(count($rows)<100)break;
        }
        return ['ok'=>true,'items'=>$items,'remaining'=>$remaining,'completed'=>(int)$counts[0]['n']];
    }

    private function overview(array $input,bool $reviewer): array
    {
        $filter=$input['filter']??'';
        if(!in_array($filter,['','astra_diff'],true))return self::error('invalid_request');
        $differences=$filter==='astra_diff';
        $result=['ok'=>true,'reviewer'=>$reviewer,'cases'=>[],'next_cursor'=>null]+ManagerGhostReviewTeam::read($this->pdo);
        $where='';
        $args=[];
        if(isset($input['cursor'])){
            $cursor=$input['cursor'];
            if(!is_string($cursor)||!preg_match('/\A[a-f0-9]{64}\z/D',$cursor))return self::error('invalid_request');
            $prev=$this->rows('SELECT prepared_at,latest_message_id,job_id FROM manager_prepared_replies
                WHERE ghost_id=? AND project_key=? LIMIT 2',[$cursor,self::PROJECT]);
            if(count($prev)!==1)return self::error('case_changed');
            $where=' AND (p.prepared_at,p.latest_message_id,p.job_id)<(?,?,?)';
            $args=array_values($prev[0]);
        }
        if($differences){
            $where.=ManagerGhostAstraService::differences($reviewer);
            if($reviewer)$args[]=$this->actor;
        }
        $result['total']=self::archiveCount($this->pdo);
        $rows=$this->rows(self::FIELDS.self::archive().$where.'
            ORDER BY p.prepared_at DESC,p.latest_message_id DESC,p.job_id DESC LIMIT 26',$args);
        if(count($rows)>25){
            array_pop($rows);
            $result['next_cursor']=$rows[24]['ghost_id'];
        }
        if(!$rows)return $result;
        $reviewers=[];
        $visible=[];
        foreach($result['roster'] as $member){
            if(!$member['selected'])continue;
            $id=$member['id'];
            $reviewers[$id]=$member['name'];
            $visible[$id]=array_column(ManagerConversationAccessPolicy::visibleRows($id,$rows),'job_id','job_id');
        }
        // Suppress a request for an older grade if a reviewer already graded a follow-up.
        $conversations=array_unique(array_column($rows,'id'));
        $slots=implode(',',array_fill(0,count($conversations),'?'));
        $latest=[];
        foreach($this->rows("SELECT p.conversation_id,r.reviewer_id,MAX(p.latest_message_id) AS last_seen
            FROM manager_prepared_replies p JOIN manager_ghost_reviews r ON r.job_id=p.job_id
            WHERE r.reviewed_at IS NOT NULL AND p.conversation_id IN ($slots)
            GROUP BY p.conversation_id,r.reviewer_id",array_values($conversations)) as $last){
            $latest[$last['conversation_id']][$last['reviewer_id']]=$last['last_seen'];
        }
        foreach($rows as $row){
            foreach($latest[$row['id']]??[] as $id=>$last){
                if($last>$row['latest_message_id'])unset($visible[$id][$row['job_id']]);
            }
        }
        $assigned=[];
        $marks=implode(',',array_fill(0,count($rows),'?'));
        $ratings=$this->rows("SELECT r.job_id,r.reviewer_id,r.case_revision,r.verdict,r.reason,r.comment_text,r.improvement,
            r.participant,m.display_name FROM manager_ghost_reviews r JOIN managers m ON m.id=r.reviewer_id
            WHERE r.job_id IN ($marks) ORDER BY r.reviewer_id",array_column($rows,'job_id'));
        foreach($ratings as $rating)$assigned[$rating['job_id']][]=$rating;
        $grades=[];
        foreach($this->rows("SELECT job_id,case_revision,verdict,reason,model,graded_at FROM manager_ghost_astra_reviews
            WHERE job_id IN ($marks) AND model='gpt-6.3-astra' AND rubric='ghost-v1'",array_column($rows,'job_id')) as $grade){
            $grades[$grade['job_id']][$grade['case_revision']]=$grade;
        }
        foreach($rows as $row){
            $item=$this->view($row);
            if(!$item)continue;
            $job=$row['job_id'];
            $item['prepared_at']=$row['prepared_at'];
            $ratings=$assigned[$job]??[];
            // An invited administrator may manage the team without seeing
            // even aggregate results for a version they haven't graded.
            $blind=$reviewer;
            foreach($ratings as $rating){
                if((int)$rating['reviewer_id']===$this->actor&&$rating['verdict']!==null
                    &&$rating['case_revision']===$item['revision'])$blind=false;
            }
            $item['blind']=$blind;
            if($blind){
                if($differences)continue;
                $result['cases'][]=$item+['votes'=>[],'waiting'=>[],'unavailable'=>0,'pending'=>4,'disputed'=>false];
                continue;
            }
            $summary=$this->summary($ratings,$item['revision'],
                $reviewers,$visible,$job,$result['team_state']==='incomplete');
            $summary=ManagerGhostAstraService::compare($summary,$grades[$job][$item['revision']]??null);
            if(!$differences||($summary['astra']['different']??0)>0)$result['cases'][]=$item+$summary;
        }
        return $result;
    }

    private function submit(array $input): array
    {
        foreach(['id','revision'] as $key){
            if(!is_string($input[$key]??null)||!preg_match('/\A[a-f0-9]{64}\z/D',$input[$key]))return self::error('invalid_request');
        }
        $row=$this->locate($input['id']);
        if(!$row)return self::error('not_found');
        if(!$this->pending($row,$input['revision'])||!$this->eligible($this->actor,$row))return self::error('not_found');
        $item=$this->view($row);
        if(!$item||!hash_equals($item['revision'],$input['revision']))return self::error('case_changed');
        return $this->vote($row,$input);
    }

    private function vote(array $row,array $input): array
    {
        $verdict=$input['verdict']??null;
        if(!in_array($verdict,['ok','minor','major','critical','insufficient'],true))return self::error('invalid_vote');
        // Keep explicit categories from older forms. Never infer one from a new vote.
        $reason=$verdict==='ok'?'none':null;
        if(array_key_exists('reason',$input)){
            $reason=$input['reason'];
            if(!in_array($reason,$verdict==='ok'?['none']:['context','question','facts','promise','step','style','other'],true))
                return self::error('invalid_vote');
        }
        foreach(['comment','improvement'] as $key){
            $value=$input[$key]??'';
            if(!is_string($value)||mb_strlen($value,'UTF-8')>1000||preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u',$value))
                return self::error('invalid_vote');
            $value=trim($value);
            if($value!==''&&ManagerExternalBenchmarkTextRedactor::redactForExternalBenchmark($value)!==$value)
                return self::error('invalid_vote');
            $input[$key]=$value;
        }
        if(!in_array($verdict,['ok','insufficient'],true)&&!preg_match('/[\p{L}\p{N}]/u',$input['comment']))return self::error('invalid_vote');
        // An implicit assignment becomes durable only when the reviewer votes.
        $key=[$row['job_id'],$this->actor];
        if(!$this->rows('SELECT 1 FROM manager_ghost_reviews WHERE job_id=? AND reviewer_id=?'.$this->lock(),$key)){
            $q=$this->pdo->prepare('INSERT INTO manager_ghost_reviews(job_id,reviewer_id,case_revision,assigned_at)
                VALUES(?,?,?,?)');
            $q->execute([...$key,$input['revision'],gmdate('Y-m-d H:i:s')]);
        }
        $q=$this->pdo->prepare('UPDATE manager_ghost_reviews SET verdict=?,reason=?,comment_text=?,improvement=?,participant=?,reviewed_at=?
            WHERE job_id=? AND reviewer_id=? AND case_revision=? AND reviewed_at IS NULL');
        $q->execute([$verdict,$reason,$input['comment'],$input['improvement'],(int)$this->participant($row),gmdate('Y-m-d H:i:s'),
            $row['job_id'],$this->actor,$input['revision']]);
        return $q->rowCount()===1?['ok'=>true]:self::error('conflict');
    }
}
