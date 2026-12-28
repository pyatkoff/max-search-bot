<?php
declare(strict_types=1);

require_once __DIR__.'/ManagerGhostAuditService.php';
require_once __DIR__.'/ManagerCallbackPresentationService.php';

/** Private blind projection. The caller owns authorization, assignment and transaction. */
final class ManagerGhostReviewSource
{
    public static function read(PDO $pdo,string $job,bool $display=false): ?array
    {
        if(ProjectConfig::projectId()!=='anytour'||!preg_match('/\A[a-f0-9]{64}\z/D',$job)
            ||!ManagerPreparedReplyService::isAutomaticJob($job))return null;

        // Both foreground and default-tier Sol qualify. Never infer the author
        // from the tier, a manager impression, or the existence of a ready text.
        $q=$pdo->prepare("SELECT r.job_id AS preparation_job_id,r.ghost_id,r.conversation_id,r.project_key,
                r.latest_message_id,r.instruction_revision,r.proposal_json,r.proposal_sha256,i.receipt_id,i.packet_sha256
            FROM manager_prepared_replies r
            JOIN manager_ghost_modes m ON m.job_id=r.job_id AND m.result_kind='sol' AND m.requested_tier IN ('default','fast')
            JOIN manager_prepared_reply_input_links l ON l.job_id=r.job_id
            JOIN manager_prepared_reply_inputs i ON i.receipt_id=l.receipt_id AND i.job_id=r.job_id
                AND i.admin_id=0 AND i.connection_id=?
            JOIN conversations c ON c.id=r.conversation_id AND c.project_key=r.project_key
            JOIN projects p ON p.project_key=c.project_key AND p.is_active=1
            JOIN customer_channels cc ON cc.id=c.customer_channel_id AND cc.customer_id=c.customer_id
                AND cc.project_key=c.project_key AND cc.channel=c.channel
            WHERE r.job_id=? AND r.project_key='anytour' AND r.purpose='background' AND r.status='ready'
                AND r.ghost_id IS NOT NULL AND c.channel IN ('max','telegram') AND c.is_test=0
                AND NOT ".InternalOwnerDialogueScope::conversationSql('c'));
        $q->execute([str_repeat('0',32),$job]);
        $row=$q->fetch(PDO::FETCH_ASSOC);
        $q->closeCursor();
        if(!$row||$row['preparation_job_id']!==$job||!is_string($row['proposal_json'])
            ||strlen($row['proposal_json'])>ManagerPreparedReplyService::MAX_PROPOSAL_BYTES
            ||$row['proposal_sha256']!==hash('sha256',$row['proposal_json'])
            ||$row['ghost_id']!==ManagerPreparedReplyService::ghostId($job,$row['proposal_sha256']))return null;

        $proposal=json_decode($row['proposal_json'],true,16);
        if(!ManagerAiDraftProposal::valid($proposal)||!$proposal['should_draft']
            ||ManagerAiDraftProposal::json($proposal)!==$row['proposal_json'])return null;
        $input=ManagerPreparedInputService::read($pdo,$row);
        if(empty($input['available'])||$input['input_receipt']!==$row['receipt_id']
            ||$input['input_sha256']!==$row['packet_sha256'])return null;
        $evidence=$input['input_evidence'];
        $context=$evidence['context'];
        if($proposal['history_incomplete']!==$context['history_incomplete'])return null;

        // A removed source must disappear from review. Only check membership:
        // neither newer messages nor later edits replace the frozen wording.
        $ids=array_column($context['messages'],'id');
        $q=$pdo->prepare('SELECT COUNT(*) FROM messages WHERE conversation_id=? AND id IN ('
            .implode(',',array_fill(0,count($ids),'?')).')');
        $q->execute([$row['conversation_id'],...$ids]);
        $available=(int)$q->fetchColumn();
        $q->closeCursor();
        if($available!==count($ids))return null;

        $draft=ManagerExternalBenchmarkTextRedactor::redactForExternalBenchmark($proposal['draft']);
        $maskedDraft=$draft===null;
        if($display||$maskedDraft)require_once __DIR__.'/ManagerGhostReviewDisplay.php';
        if($maskedDraft)$draft=ManagerGhostReviewDisplay::maskedHotelDraft($proposal['draft'],$context);
        // A click is evidence of a choice, not proof it was applied. The audit
        // normally drops callbacks. Keep their place here without showing tokens.
        foreach($context['messages'] as $index=>$message){
            if(($message['event_type']??null)!=='callback'||$message['sender_type']!=='customer')continue;
            $label='Клиент нажал кнопку';
            if(preg_match('/\AНажата кнопка: ([a-z0-9_.]+)\z/Du',$message['text'],$match)){
                $click=ManagerCallbackPresentationService::fromMessage(
                    ['direction'=>'inbound','sender_type'=>'customer','text'=>$match[1]],['type'=>'callback']);
                $label=$click['label']??$label;
            }
            if($label==='Клиент нажал кнопку')$context['history_incomplete']=true;
            $context['messages'][$index]['text']=$label;
            $context['messages'][$index]['event_type']='message';
        }
        $safe=ManagerGhostAuditService::context($context);
        if($draft===null||trim($draft)===''||!in_array('customer',array_column($safe['messages'],'role'),true))return null;
        $post=$safe['origin_post']===null?'':trim(implode("\n",array_unique(array_values($safe['origin_post']))));
        $origin=$context['origin_posts']['current']??[];
        $incomplete=$maskedDraft||$safe['history_incomplete']||$safe['media_unread']||$context['selections_link_unread']
            ||$evidence['coverage']!=='text_only'||!empty($origin['unavailable'])||!empty($origin['text_truncated'])
            ||!empty($origin['media_unread'])||!empty($context['selection_snapshots'])
            ||str_contains($post,'[фрагмент скрыт]')||in_array('[фрагмент скрыт]',array_column($safe['messages'],'text'),true);
        foreach($context['messages'] as $message){
            if(!empty($message['text_truncated'])||!empty($message['media_unread'])||!empty($message['selections_link_unread']))
                $incomplete=true;
        }
        $view=['ghost_id'=>$row['ghost_id'],'draft'=>$draft,'messages'=>$safe['messages'],
            'incomplete'=>$incomplete,'post'=>$post===''?null:$post];
        $revision=hash('sha256',json_encode(['ghost_review_v1',$row['packet_sha256'],$row['proposal_sha256'],
            $row['instruction_revision'],$view],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
        // Keep v1 bound to the exact original packet and proposal. A change to
        // the display of that same evidence must not detach earlier ratings.
        if($display){
            $rendered=ManagerGhostReviewDisplay::format($view,$evidence['context'],$evidence['coverage'],$maskedDraft);
            if($rendered['messages']!==$view['messages']||$rendered['post']!==$view['post'])$rendered['restored']=true;
            $view=$rendered;
        }
        return ['revision'=>$revision]+$view;
    }
}
