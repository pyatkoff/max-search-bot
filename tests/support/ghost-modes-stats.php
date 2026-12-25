<?php

declare(strict_types=1);

// Run inside the audit fixture transaction. Preserve its original job, usage and render for the following checks.
$pdo->exec('SAVEPOINT ghost_modes_stats');
try {
    // A single breach among 20 samples can be invisible in p95. Preserve count and
    // maximum, with the correct inclusive/exclusive boundaries per phase.
    $sloMethod=new ReflectionMethod(ManagerGhostTriggerLatency::class,'sloEvidence');
    $measure=$sloMethod->invoke(null,['trigger_to_worker'=>array_merge(array_fill(0,19,1),[100]),
        'ready_to_shown'=>[100,101]],'event');
    preparedReplyCheck('event wake includes the exact 100 ms boundary and does not hide a rare breach behind p95',
        $measure['trigger_to_worker']===['n'=>20,'max_ms'=>100,'violations'=>1]
        &&$measure['ready_to_shown']===['n'=>2,'max_ms'=>101,'violations'=>1]);
    $empty=$sloMethod->invoke(null,[],'cron');
    preparedReplyCheck('cron does not use the event wake SLO and absent display has no verdict',
        !isset($empty['trigger_to_worker'])
        &&$empty['ready_to_shown']===['n'=>0,'max_ms'=>null,'violations'=>null]);
    $observedGroups=0;
    foreach($usage['groups'] as $lanes)foreach($lanes as $sources)foreach($sources as $group){
        ++$observedGroups;
        preparedReplyCheck('saved-to-ready phases and boundary evidence have independent sample counts',
            isset($group['intervals_ms']['saved_to_ready']['n'],
                $group['intervals_ms']['saved_to_draft_ready']['n'],$group['slo_evidence']['ready_to_shown']['n']));
    }
    preparedReplyCheck('at least one trace group is present in the fixture',$observedGroups>0);
    $standard=$usage['by_requested_tier']['default'];
    preparedReplyCheck('the real worker decision counts only claimed jobs and never infers a served tier or output usage',
        $standard['claimed']===1&&$standard['result_kind']===['sol'=>1]
        &&$standard['served_tier']===['unknown'=>1]&&$standard['output_tokens']===['known'=>0,'sum'=>null]);
    $pdo->exec('SAVEPOINT paired_http');
    $pdo->prepare('UPDATE manager_ghost_trigger_latency SET sol_request_ms=?,ready_ms=?,has_draft=1 WHERE job_id=?')
        ->execute([$now,$now+1400,$job]);
    $pdo->prepare('UPDATE manager_ghost_sol_metrics SET total_ms=1300,input_tokens=2000,cached_tokens=1024,fallback_attempted=0 WHERE job_id=?')->execute([$job]);
    $paired=ManagerGhostTriggerLatency::stats($pdo,$from,$until)['by_requested_tier']['default']['intervals_ms'];
    preparedReplyCheck('paired Sol HTTP and remaining time use the same successful draft',
        $paired['sol_http_cached']['p50']===1300 && $paired['sol_http_uncached']['n']===0
        && $paired['sol_outside_http']['p50']===100);
    $pdo->prepare('UPDATE manager_ghost_sol_metrics SET total_ms=1500,cached_tokens=NULL WHERE job_id=?')->execute([$job]);
    $missing=ManagerGhostTriggerLatency::stats($pdo,$from,$until)['by_requested_tier']['default']['intervals_ms'];
    preparedReplyCheck('unknown cache and inverted clocks cannot become a miss or zero latency',
        $missing['sol_http_cached']['n']===0 && $missing['sol_http_uncached']['n']===0
        && $missing['sol_outside_http']['n']===0);
    $pdo->exec('ROLLBACK TO SAVEPOINT paired_http');
    $pdo->exec('RELEASE SAVEPOINT paired_http');
    $pdo->exec('SAVEPOINT missing_decision');
    $pdo->prepare('DELETE FROM manager_ghost_modes WHERE job_id=?')->execute([$job]);
    $legacy=ManagerGhostTriggerLatency::stats($pdo,$from,$until);
    preparedReplyCheck('a missing decision is unknown, unclaimed attempts do not count and the original groups are unchanged',
        $legacy['groups']===$usage['groups']&&array_keys($legacy['by_requested_tier'])===['unknown']
        &&$legacy['by_requested_tier']['unknown']['claimed']===1);
    $pdo->exec('ROLLBACK TO SAVEPOINT missing_decision');
    $pdo->exec('RELEASE SAVEPOINT missing_decision');

    $failedJob=str_repeat('e',64);
    $pdo->prepare("INSERT INTO manager_prepared_replies(job_id,conversation_id,manager_id,project_key,context_revision,
        instruction_revision,latest_message_id,status,created_at,expires_at)
        SELECT ?,conversation_id,manager_id,project_key,context_revision,instruction_revision,latest_message_id,
            'pending',created_at,expires_at FROM manager_prepared_replies WHERE job_id=?")->execute([$failedJob,$job]);
    $pdo->prepare("INSERT INTO manager_ghost_trigger_latency(incoming_message_id,trigger_source,trigger_attempt_ms,claimed_ms,job_id)
        VALUES (2,'event',?,?,?)")->execute([$now-1,$now,$failedJob]);
    $pdo->prepare("UPDATE manager_ghost_modes SET focus_cabinet='manager3',requested_tier='fast',served_tier='default',
        result_kind='fallback',output_tokens=32 WHERE job_id=?")->execute([$job]);
    $pdo->prepare("INSERT INTO manager_ghost_modes(job_id,decided_ms,focus_cabinet,requested_tier,result_kind)
        VALUES (?,?,'manager2','fast','failed')")->execute([$failedJob,$now]);
    $pdo->prepare('UPDATE manager_ghost_sol_metrics SET ttfb_ms=0,total_ms=750,fallback_attempted=1 WHERE job_id=?')->execute([$job]);
    $received=$now-3014;
    $pdo->prepare('UPDATE manager_ghost_trigger_latency SET claimed_ms=?,ready_ms=? WHERE job_id=?')
        ->execute([$now,$received+5000,$job]);
    $pdo->exec("DELETE FROM conversation_events WHERE event_type='manager_ghost_shown'");
    ConversationControlService::event(101,'manager_ghost_shown','manager',1,['job_id'=>$job,'shown_ms'=>$received+5001]);
    $fast=ManagerGhostTriggerLatency::stats($pdo,$from,$until)['by_requested_tier']['fast'];
    preparedReplyCheck('requested speed does not imply a matching provider tier or a successful draft',
        $fast['claimed']===2&&$fast['served_tier']['default']===1&&$fast['served_tier']['unknown']===1
        &&$fast['result_kind']['fallback']===1&&$fast['result_kind']['failed']===1
        &&$fast['focus_cabinet']['manager3']===1&&$fast['focus_cabinet']['manager2']===1
        &&$fast['fallback_observed']===1&&$fast['fallback_attempted']===1);
    preparedReplyCheck('transport and token summaries count measured zero and preserve missing samples',
        $fast['intervals_ms']['ttfb']===['n'=>1,'p50'=>0,'p90'=>0,'p95'=>0]
        &&$fast['intervals_ms']['total']['p90']===750
        &&$fast['input_tokens']===['known'=>1,'sum'=>1200]&&$fast['output_tokens']===['known'=>1,'sum'=>32]);
    preparedReplyCheck('five seconds includes the boundary, separates ready from shown and retains failed claims',
        $fast['intervals_ms']['webhook_to_draft_ready']['n']===1&&$fast['intervals_ms']['webhook_to_shown']['p50']===5001
        &&$fast['within_5s']['draft_ready']===['confirmed'=>1,'claimed'=>2,'share'=>0.5]
        &&$fast['within_5s']['shown']['confirmed']===0&&$fast['within_5s']['shown']['claimed']===2);

    $pdo->prepare("UPDATE manager_ghost_modes SET requested_tier='none',result_kind='local',served_tier=NULL,
        output_tokens=NULL WHERE job_id=?")->execute([$job]);
    $pdo->prepare('DELETE FROM manager_ghost_sol_metrics WHERE job_id=?')->execute([$job]);
    $pdo->prepare("UPDATE manager_ghost_modes SET requested_tier='default',result_kind='no_draft' WHERE job_id=?")
        ->execute([$failedJob]);
    $pdo->prepare('UPDATE manager_ghost_trigger_latency SET ready_ms=?,has_draft=0 WHERE job_id=?')->execute([$now,$failedJob]);
    $split=ManagerGhostTriggerLatency::stats($pdo,$from,$until)['by_requested_tier'];
    preparedReplyCheck('local work stays separate from default and a committed no-draft is not a usable suggestion',
        $split['none']['claimed']===1&&$split['default']['claimed']===1
        &&$split['none']['input_tokens']===['known'=>0,'sum'=>null]&&$split['none']['fallback_observed']===0
        &&$split['default']['intervals_ms']['webhook_to_draft_ready']['n']===0
        &&$split['default']['within_5s']['draft_ready']['confirmed']===0);
} finally {
    $pdo->exec('ROLLBACK TO SAVEPOINT ghost_modes_stats');
    $pdo->exec('RELEASE SAVEPOINT ghost_modes_stats');
}
