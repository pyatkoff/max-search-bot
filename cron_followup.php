<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$documentRoot = dirname(__DIR__);
$_SERVER['DOCUMENT_ROOT'] = $documentRoot;

$logFile = __DIR__ . '/cron_followup.log';

function cronLog($text) {
    global $logFile;
    @file_put_contents(
        $logFile,
        date('d.m.Y H:i:s') . '--- ' . $text . PHP_EOL,
        FILE_APPEND | LOCK_EX
    );
}

cronLog('START php=' . PHP_VERSION . ' sapi=' . PHP_SAPI . ' root=' . $documentRoot);

try {
    require_once(__DIR__ . '/config.php');
    require_once(__DIR__ . '/services/RuntimeBootstrap.php');
    RuntimeBootstrap::boot($documentRoot);
    require_once(__DIR__ . '/maxsearchclass.php');
    require_once(__DIR__ . '/services/FollowupQueueService.php');
    require_once(__DIR__ . '/services/DialogueView.php');
    require_once(__DIR__ . '/services/ConversationControlService.php');
    require_once(__DIR__ . '/services/ManagerPhoneFallbackService.php');
    require_once(__DIR__ . '/services/LeadTaskReminderService.php');

    $now = time();
    // Existing scheduler, no second queue or webhook replay. Recovery is off by default.
    try {
        $rawRecoveryEpoch=getenv('APPLE_SERVICE39_TELEGRAM_RECOVERY_FROM_UNIX');
        $epoch=null;
        if(is_string($rawRecoveryEpoch)&&$rawRecoveryEpoch!==''){
            require_once __DIR__.'/services/AppleService39TelegramIngress.php';
            $epoch=AppleService39TelegramIngress::recoveryEpoch();
        }
        if($epoch!==null&&$now>=$epoch){
            $repairBinding=AppleService39TelegramConnection::forecastBinding(ConversationDb::connection());
            $recovery=$repairBinding===null?['enabled'=>true,'error'=>'verified_binding_unavailable']:
                AppleService39TelegramIngress::recoverCurrent($repairBinding,null,$now);
            cronLog('APPLE_SERVICE39_TELEGRAM_RECOVERY '.json_encode($recovery,JSON_THROW_ON_ERROR));
        }
    }catch(Throwable $unavailable){
        cronLog('APPLE_SERVICE39_TELEGRAM_RECOVERY {"enabled":true,"error":"recovery_unavailable"}');
    }
    try {
        $rawMaxRecoveryEpoch=getenv('APPLE_SERVICE39_MAX_RECOVERY_FROM_UNIX');
        if(is_string($rawMaxRecoveryEpoch)&&$rawMaxRecoveryEpoch!==''){
            require_once __DIR__.'/services/RepairMaxWebhookService.php';
            $maxEpoch=RepairMaxWebhookService::appleRecoveryEpoch();
            if($maxEpoch!==null&&$now>=$maxEpoch){
                $repairConnection=ProjectMaxConnection::resolve('appleservice39');
                $maxRecovery=$repairConnection===null?['enabled'=>true,'error'=>'verified_binding_unavailable']:
                    RepairMaxWebhookService::recoverAppleCurrent($repairConnection,null,$now);
                cronLog('APPLE_SERVICE39_MAX_RECOVERY '.json_encode($maxRecovery,JSON_THROW_ON_ERROR));
            }
        }
    }catch(Throwable $unavailable){
        cronLog('APPLE_SERVICE39_MAX_RECOVERY {"enabled":true,"error":"recovery_unavailable"}');
    }
    $sent = 0;
    $waiting = 0;
    $files = FollowupQueueService::list(__DIR__);
    $dir = FollowupQueueService::dir(__DIR__);

    cronLog('QUEUE files=' . count($files) . ' dir=' . $dir);

    foreach ($files as $file) {
        $entry = FollowupQueueService::readFile($file);
        if (empty($entry['ok'])) {
            cronLog('BAD_QUEUE_FILE ' . basename($file) . ' raw=' . ($entry['raw'] ?? ''));
            @unlink($file);
            continue;
        }

        $data = $entry['data'];
        $chatID = (string)$data['chat_id'];
        $state = FollowupQueueService::classify($data, $now);

        if (($state['status'] ?? '') === 'waiting') {
            $waiting++;
            cronLog('WAIT chat=' . $chatID . ' seconds=' . (int)($state['seconds'] ?? 0));
            continue;
        }

        $claim = MaxSearchApi::getLastClaimForChat($chatID);
        $hasPhone = $claim && !empty($claim['UF_PHONE']);

        if ($hasPhone) {
            cronLog('SKIP_PHONE chat=' . $chatID);
            @unlink($file);
            continue;
        }

        // A tour URL can enqueue a new reminder after handoff. Recheck the
        // canonical ownership policy at delivery time, not only at scheduling.
        if (!ConversationControlService::shouldRouteToAi(
            (string)ProjectConfig::get('messenger.provider', 'max'),
            $chatID
        )) {
            cronLog('SKIP_MANAGER chat=' . $chatID);
            @unlink($file);
            continue;
        }

        $type = (string)($data['type'] ?? 'tours');
        if ($type === 'search_intro') {
            $status = MaxSearchApi::getCurentStatus($chatID);
            if ((int)$status !== (int)MaxSearchApi::$statusStart) {
                cronLog('SKIP_SEARCH_INTRO_PROGRESS chat=' . $chatID . ' status=' . (string)$status);
                @unlink($file);
                continue;
            }
            cronLog('SEND_SEARCH_INTRO chat=' . $chatID);
            $result = DialogueView::delayedSearchIntro($chatID);
        } else {
            cronLog('SEND_START chat=' . $chatID);
            MaxSearchApi::funnelLog($chatID, 'followup_sent');
            $result = DialogueView::toursFollowup($chatID);
        }
        cronLog('SEND_DONE chat=' . $chatID . ' type=' . $type . ' result=' . var_export($result, true));

        $sent++;
        @unlink($file);
    }

    $managerFallback = ManagerPhoneFallbackService::runDue($now);
    cronLog('MANAGER_PHONE_FALLBACK ' . json_encode($managerFallback, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));

    $taskReminders = LeadTaskReminderService::runDue();
    cronLog('LEAD_TASK_REMINDERS ' . json_encode($taskReminders, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));

    $summary = 'OK sent=' . $sent . ' waiting=' . $waiting . ' queue=' . count($files)
        . ' manager_phone_sent=' . (int)($managerFallback['sent'] ?? 0)
        . ' manager_phone_failed=' . (int)($managerFallback['failed'] ?? 0)
        . ' manager_phone_outside_hours=' . (!empty($managerFallback['outside_hours']) ? '1' : '0')
        . ' task_reminders_due=' . (int)($taskReminders['due'] ?? 0)
        . ' task_reminders_notified=' . (int)($taskReminders['notified'] ?? 0)
        . ' task_reminders_failed=' . (int)($taskReminders['failed'] ?? 0);
    cronLog($summary);

    if (PHP_SAPI !== 'cli') {
        header('Content-Type: text/plain; charset=utf-8');
    }
    echo $summary . PHP_EOL;

} catch (\Throwable $e) {
    cronLog(
        'FATAL ' . get_class($e) . ': ' . $e->getMessage() .
        ' FILE=' . $e->getFile() .
        ' LINE=' . $e->getLine()
    );

    if (PHP_SAPI !== 'cli') {
        header('Content-Type: text/plain; charset=utf-8');
        http_response_code(500);
    }

    echo 'ERROR: ' . $e->getMessage() . PHP_EOL;
    exit(1);
}
