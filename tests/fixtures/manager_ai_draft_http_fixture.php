<?php

declare(strict_types=1);

require_once dirname(__DIR__,2).'/services/ManagerCompanyKnowledge.php';
require_once dirname(__DIR__,2).'/services/ManagerSelectionSnapshot.php';

/** Synthetic dependencies for the actual ai-draft.php HTTP boundary only. */
function managerAiHttpFixtureDirectory(): string
{
    return (string) ($GLOBALS['manager_ai_http_fixture_directory'] ?? '');
}

function managerAiHttpFixtureState(): array
{
    $value = json_decode((string) file_get_contents(managerAiHttpFixtureDirectory().'/state.json'), true);
    if (!is_array($value)) throw new RuntimeException('Invalid synthetic fixture state');
    return $value;
}

function managerAiHttpFixtureEvent(string $event, array $data = []): void
{
    file_put_contents(managerAiHttpFixtureDirectory().'/events.jsonl', json_encode(['event'=>$event]+$data)."\n", FILE_APPEND|LOCK_EX);
}

// Synthetic policy dependency; real policy/CAS/DB behavior is covered by the
// SQLite/native preparation suite. This fixture executes the HTTP/session seam.
final class ConversationDb
{
    public static function connection(): ?PDO { return null; }
}
final class ManagerPreparationPolicy
{
    public static function effective($pdo,int $owner,int $cid,string $project): array
    {
        return managerAiHttpFixtureState()['preparation_policy']??['allowed'=>true,'binding'=>null,'mode'=>'legacy','scope'=>'legacy','until_utc'=>null];
    }
}

final class ProjectAccessService
{
    public static function initializeReadOnly(): void
    {
        $GLOBALS['manager_ai_http_fixture_read_only'] = true;
        managerAiHttpFixtureEvent('initialize_read_only');
    }
}

final class ManagerAuthService
{
    public static function byId(int $id): ?array
    {
        managerAiHttpFixtureEvent('auth', ['manager_id'=>$id]);
        if (empty($GLOBALS['manager_ai_http_fixture_read_only'])) {
            throw new RuntimeException('Auth preceded read-only initialization');
        }
        $state = managerAiHttpFixtureState();
        return $id === 7 && $state['active'] ? ['id'=>7,'is_active'=>1,'role'=>$state['role']??'manager',
            'projects'=>$state['projects']??[['project_key'=>'anytour']],
            'login'=>$state['login']??'employee','display_name'=>$state['display_name']??'Мария'] : null;
    }

    public static function isAdmin(array $manager): bool
    {
        return $manager['role']==='admin';
    }
}

final class ManagerConversationAccessPolicy
{
    public static function canEditVisibleConversation(array $conversation, array $manager): bool
    {
        return false;
    }
}

final class ManagerAiDraftContextService
{
    public static function viewerSnapshot(int $conversationId,int $viewer): array
    {
        $s=self::snapshot($conversationId,$viewer);if(empty($s['ok']))return $s;
        $state=managerAiHttpFixtureState();
        return $s+['owner_id'=>!empty($state['supervisor_read'])?($state['owner_id']??8):$viewer,'supervisor_read'=>!empty($state['supervisor_read'])]+(!empty($state['supervisor_read'])?['viewer_id'=>$viewer,'owner_read'=>!empty($state['owner_read']),'viewer_access_revision'=>$state['viewer_access_revision']??str_repeat('e',64)]:[]);
    }

    public static function snapshot(int $conversationId, int $managerId): array
    {
        // Re-read the backing file every time: a cached pre-provider snapshot
        // must not make the fresh revision or access checks pass accidentally.
        $state = managerAiHttpFixtureState();
        managerAiHttpFixtureEvent('snapshot', [
            'conversation_id'=>$conversationId,'manager_id'=>$managerId,
            'revision'=>$state['revision'],'latest_message_id'=>$state['latest_message_id'],
            'session_status'=>session_status(),
        ]);
        if ($conversationId === 404) return ['ok'=>false,'error'=>'not_found'];
        if (!$state['active']) return ['ok'=>false,'error'=>'unauthorized'];
        if (!$state['access']) return ['ok'=>false,'error'=>'forbidden'];
        if ($state['context_error'] !== '') return ['ok'=>false,'error'=>$state['context_error']];
        return [
            'ok'=>true,'project_key'=>$state['project_key']??'legacy','revision'=>$state['revision'],'latest_message_id'=>$state['latest_message_id'],
            'company_knowledge'=>ManagerCompanyKnowledge::forProject('anytour', new DateTimeImmutable('2026-10-18T00:00:00Z')),
            'reference_context'=>(object)['synthetic_revision'=>$state['revision']],
            'photo_context'=>new class { public function read(array $context): array { return ['context'=>$context,'images'=>[['type'=>'input_image']]]; } },
            'context'=>['conversation_id'=>$conversationId,'as_of_message_id'=>$state['latest_message_id'],
                'history_incomplete'=>false,'media_unread'=>false,
                'messages'=>[['id'=>$state['latest_message_id'],'sender_type'=>'customer','text'=>'Нужен отдых на море.']]],
        ];
    }
}

final class ManagerAutomaticDraftService
{
    public static function preview(int $cid,int $actor,array $prepared,array $proposal,array $before): array
    {
        $state=managerAiHttpFixtureState();
        managerAiHttpFixtureEvent('preview_check',['owner'=>$before['owner_id']??null,'latest'=>$before['latest_message_id']??null]);
        if(($prepared['job_id']??null)!==($state['preview_job']??null))return ['ok'=>false,'error'=>'context_stale'];
        return ['ok'=>true,'admission'=>ManagerAiReplyAdmission::unavailable(),'draft_suggestion'=>['draft'=>$proposal['draft'],'latest_message_id'=>$prepared['latest_message_id']]];
    }

    public static function auditSuggestion(int $cid,array $snapshot): ?array
    {
        managerAiHttpFixtureEvent('ghost_audit',['conversation_id'=>$cid,'owner_id'=>$snapshot['owner_id'],
            'session_closed'=>session_status()!==PHP_SESSION_ACTIVE]);
        ManagerPreparedReplyService::waitForPrepared();
        return managerAiHttpFixtureState()['ghost']??null;
    }

    public static function requestFromOpen(int $cid,int $owner,array $snapshot): array
    {
        managerAiHttpFixtureEvent('native_preparation_requested',['conversation_id'=>$cid,'owner_id'=>$owner,
            'session_closed'=>session_status()!==PHP_SESSION_ACTIVE]);
        return ['ok'=>true,'preparation_state'=>'pending'];
    }
}

final class ManagerPreparedReplyService
{
    public static function admission(int $cid,int $viewer,array $before,array $prepared,array $proposal): array
    {
        if(isset(managerAiHttpFixtureState()['preview_job']))managerAiHttpFixtureEvent('separate_admission',[]);
        return ['ok'=>true,'admission'=>ManagerAiReplyAdmission::unavailable()];
    }

    public const TTL_SECONDS=3600;

    public static function tryGeneration(int $cid): bool { return true; }
    public static function releaseGeneration(int $cid): void
    {
        if((managerAiHttpFixtureState()['prepared_result']['error']??null)==='prepared_unavailable')
            managerAiHttpFixtureEvent('released_after_failure',[]);
    }
    public static function retireQueuedForManual(int $cid,int $owner,array $snapshot): void {}

    public static function hasPendingForViewer(int $cid,int $viewer,array $snapshot,bool $startedOnly=false): bool
    {
        $state=managerAiHttpFixtureState();
        return ($state[$startedOnly?'preparation_started':'preparation_pending']??false)===true;
    }

    public static function requestOnOpen(int $cid,int $viewer,array $snapshot):array
    {
        managerAiHttpFixtureEvent('preparation_requested',['conversation_id'=>$cid,'viewer_id'=>$viewer,
            'owner_id'=>$snapshot['owner_id'],'session_closed'=>session_status()!==PHP_SESSION_ACTIVE]);
        if((managerAiHttpFixtureState()['ensure_mode']??'')==='wait'){
            file_put_contents(managerAiHttpFixtureDirectory().'/ensure-ready','ready');
            $deadline=microtime(true)+6;
            while(!is_file(managerAiHttpFixtureDirectory().'/ensure-release')){
                if(microtime(true)>$deadline)throw new RuntimeException('Synthetic preparation barrier timed out');
                usleep(10000);
            }
        }
        return managerAiHttpFixtureState()['ensure_result']??['ok'=>true,'requested'=>true,'preparation_state'=>'pending'];
    }

    public static function prepared(int $cid,int $actor,array $snapshot,bool $passive=false,?string $automaticJob=null,bool $reportUnavailable=false,?array $pollPolicy=null):array
    {
        managerAiHttpFixtureEvent('prepared_read',['conversation_id'=>$cid,'manager_id'=>$actor,
            'session_closed'=>session_status()!==PHP_SESSION_ACTIVE,'poll_policy'=>$pollPolicy]);
        self::waitForPrepared();
        if($passive&&(managerAiHttpFixtureState()['preparation_policy']['allowed']??true)===false)return ['ok'=>true,'prepared'=>false];
        $result=managerAiHttpFixtureState()['prepared_result']??['ok'=>true,'prepared'=>false];
        return !$reportUnavailable&&empty($result['ok'])?['ok'=>true,'prepared'=>false]:$result;
    }

    public static function waitForPrepared(): void
    {
        if((managerAiHttpFixtureState()['prepared_mode']??'')==='wait'){
            file_put_contents(managerAiHttpFixtureDirectory().'/prepared-ready','ready');
            $deadline=microtime(true)+6;
            while(!is_file(managerAiHttpFixtureDirectory().'/prepared-release')){
                if(microtime(true)>$deadline)throw new RuntimeException('Synthetic prepared barrier timed out');
                usleep(10000);
            }
        }
    }
}

final class ManagerPreparationMcpService
{
    public function __construct(private $connectionActive=null) {}

    public function hasActiveSubscriptions():bool
    {
        managerAiHttpFixtureEvent('preparation_connection',['session_closed'=>session_status()!==PHP_SESSION_ACTIVE]);
        $state=managerAiHttpFixtureState();
        if(($state['preparation_connection_throws']??false)===true)throw new RuntimeException('synthetic_subscription_read_outage');
        if(array_key_exists('preparation_profile',$state)) {
            if($this->connectionActive===null)return $state['preparation_profile']==='legacy'&&($state['preparation_connected']??true);
            return ($this->connectionActive)(str_repeat('a',32),7)===true;
        }
        return $state['preparation_connected']??true;
    }

    public function deliverPending():array
    {
        managerAiHttpFixtureEvent('preparation_event',['session_closed'=>session_status()!==PHP_SESSION_ACTIVE]);
        if(array_key_exists('preparation_profile',managerAiHttpFixtureState())
            &&($this->connectionActive===null||($this->connectionActive)(str_repeat('a',32),7)!==true)) {
            throw new RuntimeException('Synthetic delivery authority denied');
        }
        if(!empty(managerAiHttpFixtureState()['delivery_throws']))throw new RuntimeException('Synthetic delivery failure');
        return ['accepted'=>1];
    }
}

/** Isolate the endpoint's event-authority choice; real grants are covered by split MCP tests. */
final class ManagerPreparationOAuth
{
    public function eventConnectionAuthorizedAcrossProfiles(string $domain,string $connection,int $admin):bool
    {
        $state=managerAiHttpFixtureState();$profile=$state['preparation_profile']??'legacy';
        managerAiHttpFixtureEvent('preparation_authority',['domain'=>$domain,'profile'=>$profile]);
        if(!in_array($profile,['legacy','replies','hotels','development'],true)||!empty($state['preparation_authority_unknown']))
            throw new RuntimeException('event_oauth_authority_unavailable');
        return $domain==='replies'&&in_array($profile,['legacy','replies'],true)
            &&$connection===str_repeat('a',32)&&$admin===7&&($state['preparation_connected']??true);
    }
}

final class ManagerAiDraftService
{
    public static function instructions(): string { return 'Synthetic exact instructions'; }

    public static function generate(array $context, ?callable $provider = null, ?ManagerCompanyKnowledge $knowledge = null, ?callable $selectionReader = null, ?object $references = null, ?callable $photoReader = null, ?callable $inputObserver = null): array
    {
        $state = managerAiHttpFixtureState();
        $selection = $selectionReader ? $selectionReader()->forContext($context) : null;
        $photos = $photoReader ? $photoReader($context) : null;
        managerAiHttpFixtureEvent('provider', ['session_closed'=>session_status() !== PHP_SESSION_ACTIVE,
            'conversation_id'=>$context['conversation_id'],'as_of_message_id'=>$context['as_of_message_id'],
            'knowledge_ids'=>array_column($knowledge?->facts() ?? [], 'id'),
            'reference_revision'=>$references->synthetic_revision ?? null,
            'photo_reader_received'=>$photoReader!==null,'photo_count'=>count($photos['images']??[]),
            'selection_reader_received'=>$selectionReader!==null, 'selection_count'=>count($selection['selection_snapshots']??[])]);
        if ($state['provider_mode'] === 'throw') {
            throw new RuntimeException('SYNTHETIC_PROVIDER_DETAIL_MUST_STAY_PRIVATE');
        }
        if ($state['provider_mode'] === 'wait') {
            file_put_contents(managerAiHttpFixtureDirectory().'/provider-ready', 'ready');
            $deadline = microtime(true)+6;
            while (!is_file(managerAiHttpFixtureDirectory().'/provider-release')) {
                if (microtime(true) > $deadline) throw new RuntimeException('Synthetic provider barrier timed out');
                usleep(10000);
            }
        }
        if (!empty($state['capture_input']) && $inputObserver !== null) {
            if(!class_exists('ManagerAiDraftInputEvidence',false))require_once dirname(__DIR__,2).'/services/ManagerAiDraftInputEvidence.php';
            $evidence=ManagerAiDraftInputEvidence::capture($context+['selections_link_unread'=>false,'verified_company_facts'=>[]], 'Synthetic exact instructions');
            if ($evidence !== null) $inputObserver($evidence);
        }
        return $state['proposal'];
    }
}

/** Isolated feedback dependency; the persistence service has its own SQL suite. */
final class ManagerAiDraftFeedbackService
{
    public static function record(int $cid,int $actor,array $snapshot,array $proposal,?string $preparedJobId=null,?ManagerAiDraftInputEvidence $inputEvidence=null): ?string
    {
        if ($inputEvidence !== null) managerAiHttpFixtureEvent('input_evidence_record', ['sha256'=>$inputEvidence->hash(),'context'=>$inputEvidence->context()]);
        managerAiHttpFixtureEvent('feedback_record',['conversation_id'=>$cid,'manager_id'=>$actor,
            'revision'=>$snapshot['revision'],'latest_message_id'=>$snapshot['latest_message_id']]
            +($preparedJobId===null?[]:['preparation_job_id'=>$preparedJobId]));
        return (managerAiHttpFixtureState()['feedback_available'] ?? true) ? str_repeat('d',32) : null;
    }

    public static function currentManual(int $cid,int $actor,array $snapshot,int $seconds=600): ?array { return null; }
    public static function markInsertRequested(int $cid,int $actor,string $id,string $revision,int $latest): ?string
    {
        managerAiHttpFixtureEvent('feedback_insert_request',['conversation_id'=>$cid,'manager_id'=>$actor,
            'draft_id'=>$id,'revision'=>$revision,'latest_message_id'=>$latest]);
        return (managerAiHttpFixtureState()['feedback_available'] ?? true) && $id===str_repeat('d',32) ? $id : null;
    }
}

/** Real loopback HTTP client, also used from an independent child process. */
function managerAiHttpFixtureRequest(string $address, string $path, array $data = [], string $cookie = '', string $method = 'POST'): array
{
    $headers = ['Content-Type: application/json'];
    if ($cookie !== '') $headers[] = 'Cookie: '.$cookie;
    $context = stream_context_create(['http'=>[
        'method'=>$method,'header'=>implode("\r\n", $headers),
        'content'=>$method === 'POST' ? json_encode($data) : '',
        'ignore_errors'=>true,'timeout'=>10,
    ]]);
    $body = (string) file_get_contents('http://'.$address.$path, false, $context);
    $headers = $http_response_header ?? [];
    preg_match('/^HTTP\/[^ ]+ ([0-9]+)/', (string) ($headers[0] ?? ''), $match);
    $responseCookie = '';
    foreach ($headers as $header) {
        if (preg_match('/^Set-Cookie: (anytour_manager_panel=[^;]+)/i', $header, $cookieMatch)) $responseCookie = $cookieMatch[1];
    }
    return ['status'=>(int) ($match[1] ?? 0),'json'=>json_decode($body, true),
        'body'=>$body,'headers'=>$headers,'cookie'=>$responseCookie];
}

// These commands are executed only by the isolated test, never routed by the
// fixture web server. Session mutations use the real PHP file session handler.
if (PHP_SAPI === 'cli' && ($argv[1] ?? '') === 'http-request') {
    $input = json_decode((string) stream_get_contents(STDIN), true);
    $result = managerAiHttpFixtureRequest($input['address'], '/manager/ai-draft.php', $input['data'], $input['cookie']);
    file_put_contents($input['result_path'], json_encode($result));
    exit;
}
if (PHP_SAPI === 'cli' && ($argv[1] ?? '') === 'mutate-session') {
    session_save_path($argv[2]);
    session_name('anytour_manager_panel');
    session_id($argv[3]);
    session_start();
    if ($argv[4] === 'logout') $_SESSION = [];
    elseif ($argv[4] === 'rotate_csrf') $_SESSION['csrf'] = 'rotated-synthetic-csrf';
    elseif ($argv[4] === 'change_account') $_SESSION['manager_id'] = 8;
    else throw new RuntimeException('Unknown synthetic session mutation');
    session_write_close();
    echo "session-mutated\n";
    exit;
}
