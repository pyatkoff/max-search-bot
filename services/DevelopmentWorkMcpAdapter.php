<?php
declare(strict_types=1);
require_once __DIR__.'/ManagerPreparationOAuth.php';
require_once __DIR__.'/DevelopmentWorkQueue.php';

/** Separate development metadata capability; never a source/publisher lease. */
final class DevelopmentWorkMcpAdapter
{
    public const NAMES=['development_work_create','development_work_append','development_work_status','development_work_claim','development_work_started','development_work_complete','development_work_resolve_existing_run','development_work_retire_unclaimed','development_work_handoff_preflight','development_work_handoff_connection','development_work_roadmap_admit'];
    public function __construct(private PDO $pdo,private $store=null,private $clock=null,private ?DevelopmentWorkEventService $events=null,private $registrationTraceReader=null) {}
    public static function tools(): array
    {
        $id=['type'=>'string','pattern'=>'^[A-Za-z0-9_-]{1,80}$'];
        $run=['type'=>'string','pattern'=>'^[A-Za-z0-9_-]{1,128}$'];$sha=['type'=>'string','pattern'=>'^[a-f0-9]{64}$'];
        $nullableSha=['type'=>['string','null'],'pattern'=>$sha['pattern']];$nullableRun=['type'=>['string','null'],'pattern'=>$run['pattern']];
        $task=['type'=>'object','properties'=>['task_id'=>$id,'owner_task_id'=>$run,'reviewer_task_id'=>$run,'input_sha256'=>$sha,'acceptance_contract_sha256'=>$sha,
            'deps'=>['type'=>'array','items'=>$id,'minItems'=>0,'maxItems'=>20,'uniqueItems'=>true],'priority'=>['type'=>'integer','minimum'=>0,'maximum'=>100]],
            'required'=>['task_id','owner_task_id','reviewer_task_id','input_sha256','acceptance_contract_sha256','deps','priority'],'additionalProperties'=>false];
        $tasks=['type'=>'array','items'=>$task,'minItems'=>1,'maxItems'=>20];
        $claim=['queue_id'=>$id,'task_id'=>$id,'spec_sha256'=>$sha,'claim_key'=>$sha];
        $receipt=['type'=>'object','properties'=>['run_id'=>$nullableRun,'outcome'=>['type'=>'string','enum'=>['accepted_readback','terminal_blocked','unknown']],
            'result_sha256'=>$nullableSha,'readback_sha256'=>$nullableSha,'acceptance_sha256'=>$nullableSha,'reviewer_run_id'=>$nullableRun,'owned_claims_released'=>['type'=>'boolean']],
            'required'=>['run_id','outcome','result_sha256','readback_sha256','acceptance_sha256','reviewer_run_id','owned_claims_released'],'additionalProperties'=>false];
        $resolved=$receipt;
        $resolved['properties']['outcome']=['type'=>'string','enum'=>['accepted_readback','terminal_blocked']];$resolved['properties']['run_id']=$run;
        foreach (['result_sha256','readback_sha256'] as $field) $resolved['properties'][$field]=$sha;
        $resolved['properties']['owned_claims_released']=['type'=>'boolean','const'=>true];

        $row=['type'=>'array','minItems'=>9,'maxItems'=>9,'items'=>['type'=>['string','integer','null']]];
        $finance=['schema'=>['type'=>'string','const'=>DevelopmentRoadmapSavedResult::VERSION],'namespace_sha256'=>$sha,'membership_sha256'=>$sha,
            'profile_cutoff_unix'=>['type'=>'integer','minimum'=>946684800],'events'=>['type'=>'integer','minimum'=>1,'maximum'=>64],
            'value_rub'=>['type'=>'integer','minimum'=>1,'maximum'=>1600000],'old_receipts'=>['type'=>'array','maxItems'=>64,'items'=>$row],
            'excluded_original_refs'=>['type'=>'array','maxItems'=>3,'items'=>$sha,'uniqueItems'=>true],
            'api_observed_not_before_unix'=>['type'=>'integer','minimum'=>946684800],
            'max_snapshot_age_seconds'=>['type'=>'integer','minimum'=>1,'maximum'=>60]];
        $financeRequired=array_keys($finance);
        $stamp=['type'=>'string','pattern'=>'^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$'];
        $saved=['available'=>['type'=>'boolean','const'=>true],'goal_id'=>['type'=>'string','const'=>'678187097'],
            'counter_id'=>['type'=>'string','const'=>'98615635'],'receipt_ref'=>$sha,
            'basis'=>['type'=>'string','const'=>'current_primary_saved_outbox_receipt_status'],
            'provider_requests'=>['type'=>'integer','const'=>0],'conversion_uploads'=>['type'=>'integer','const'=>0],
            'per_receipt_visit_linkage'=>['type'=>'string','const'=>'not_checked'],'checked_at'=>$stamp,
            'coverage_complete'=>['type'=>'boolean','const'=>true],'inspected_rows'=>['type'=>'integer','minimum'=>1,'maximum'=>1000],
            'state'=>['type'=>'string','enum'=>['accepted','processed']],
            'upload_status'=>['type'=>'string','enum'=>['UPLOADED','EXPORTED','MATCHED','PROCESSED']],
            'event_at'=>$stamp,'first_api_observed_at'=>$stamp,'processed_at'=>['type'=>['string','null'],'pattern'=>$stamp['pattern']],
            'first_api_clock_known'=>['type'=>'boolean','const'=>true],'terminal_processing'=>['type'=>'boolean'],
            'processed_upload_row'=>['type'=>'boolean']];
        $finance['exact_receipt']=['type'=>'object','properties'=>['receipt_ref'=>$sha,
            'baseline_saved_receipt'=>['type'=>'object','properties'=>$saved,'required'=>array_keys($saved),'additionalProperties'=>false]],
            'required'=>['receipt_ref','baseline_saved_receipt'],'additionalProperties'=>false];
        $install=['application_sha'=>['type'=>'string','pattern'=>'^[a-f0-9]{40}$'],'original_deploy_run_id'=>['type'=>'integer','minimum'=>1],
            'verified_at_unix'=>['type'=>'integer','minimum'=>946684800],'technical_terminal_at_unix'=>['type'=>'integer','minimum'=>946684800],'receipt_sha256'=>$sha];
        $review=['manifest_sha256'=>$sha,'decision_sha256'=>$sha,'readback_sha256'=>$sha];
        $definitions=[
            ['development_work_create','Register one explicitly authorized immutable development plan on the shared DEVELOPMENT lane. Tasks name existing distinct owners/reviewers and immutable input/acceptance hashes; dependencies must already exist or occur earlier in this batch. Metadata only: no source edits, worker dispatch, merge or deploy.',
                ['queue_id'=>$id,'plan_sha256'=>$sha,'tasks'=>$tasks],['queue_id','plan_sha256','tasks'],false],
            ['development_work_append','Append 1–20 new immutable tasks with an expected-plan CAS. An exact recorded batch is idempotent and never resets a task, acknowledgement, claim or run. Current admitted work is preserved. An exact single server_model candidate explicitly opts into its finite future ordinary-cron model calls (ARM); no inline send, source edit or deploy occurs.',
                ['queue_id'=>$id,'expected_plan_sha256'=>$sha,'plan_sha256'=>$sha,'tasks'=>$tasks],['queue_id','expected_plan_sha256','plan_sha256','tasks'],false],
            ['development_work_status','Read one owned development metadata queue and its current task. Hashes and counters are authenticated attestations, not independent artifact, CI or production proof. For the fixed server_model control pair, return the installed opt-in candidate or full bounded original request/result/review bytes as base64. No credential, claim key, customer/hotel content or publisher permission is returned.',
                ['queue_id'=>$id],['queue_id'],true],
            ['development_work_claim','Claim the exact current task using expected_pending_event_id from the actual fresh trusted signed development_work.pending delivery. Never manufacture that evidence from status. Check the existing owner, private UNKNOWN, active jobs/files and source/publisher gates first. An already-claimed result never authorizes another dispatch.',
                $claim+['expected_pending_event_id'=>['type'=>'string','pattern'=>'^dev_evt_[a-f0-9]{64}$']],[...array_keys($claim),'expected_pending_event_id'],false],
            ['development_work_started','Attest the actual original worker run for this exact claim once. Does not start a worker or replace source/publisher ownership. An uncertain or absent run must not be guessed or restarted.',
                $claim+['run_id'=>$run],[...array_keys($claim),'run_id'],false],
            ['development_work_complete','Record one exact independently verified terminal result. Accepted results require the original run, result/readback/acceptance hashes, a distinct reviewer run and released owned claims. Terminal blocked does not satisfy dependencies. UNKNOWN holds WIP indefinitely; hashes alone never prove acceptance, CI or installation.',
                $claim+['receipt'=>$receipt],[...array_keys($claim),'receipt'],false],
            ['development_work_resolve_existing_run','Resolve a held UNKNOWN only against its immutable original receipt hash, retained claim and already-known original run. Preserve any previously known result hash. Independently verify either accepted_readback with a distinct reviewer or terminal_blocked with null acceptance/reviewer fields, and released owned claims. Blocked never satisfies dependencies. Never dispatch, retry or invent a run.',
                $claim+['unknown_receipt_sha256'=>$sha,'expected_run_id'=>$run,'receipt'=>$resolved],[...array_keys($claim),'unknown_receipt_sha256','expected_run_id','receipt'],false],
            ['development_work_retire_unclaimed','Retire only exact unclaimed READY metadata after an independent saved decision/readback. Pin the current plan and pending delivery identity as CAS values, not dispatch evidence. Verify the existing owner/route and no private UNKNOWN or unresolved claim/dispatch intent first. No age, worker run, retry or publication is authorized. The task becomes blocked and never satisfies dependencies; only a later ordinary pending may admit another independent task.',
                ['queue_id'=>$id,'task_id'=>$id,'spec_sha256'=>$sha,'expected_plan_sha256'=>$sha,'expected_pending_event_id'=>['type'=>'string','pattern'=>'^dev_evt_[a-f0-9]{64}$'],
                    'decision'=>['type'=>'object','properties'=>['decision_sha256'=>$sha,'readback_sha256'=>$sha,'reviewer_run_id'=>$run],
                        'required'=>['decision_sha256','readback_sha256','reviewer_run_id'],'additionalProperties'=>false]],
                ['queue_id','task_id','spec_sha256','expected_plan_sha256','expected_pending_event_id','decision'],false],

            ['development_work_handoff_preflight','Read bounded administrative recovery metadata for an exact historical DEV connection and the current authenticated caller, both proven to belong to the same active project administrator. Expected caller is an equality CAS, never a credential selector. Returned event identity is a retirement CAS, never signed pending evidence or dispatch permission. No row, acknowledgement, deadline, grant or worker changes. Optional inspect_existing_handoff reads the already-transferred queue and grant-pair metadata without authorizing another handoff.',
                ['queue_id'=>$id,'old_connection_id'=>['type'=>'string','pattern'=>'^[a-f0-9]{32}$'],
                    'expected_caller_connection_id'=>['type'=>'string','pattern'=>'^[a-f0-9]{32}$'],
                    'inspect_existing_handoff'=>['type'=>'boolean','const'=>true]],
                ['queue_id','old_connection_id','expected_caller_connection_id'],true],
            ['development_work_handoff_connection','Atomically retire exactly one original READY unclaimed task as blocked administrative metadata and hand queue authority to the actual authenticated same-admin DEV caller. Require exact saved preflight CAS, a completed independent retirement decision/readback and a private check of unresolved work or dispatch intent. The target cannot be selected. Reject claims, runs, work UNKNOWN, receipts, plan appends, prior retirement, other items or caller drift. Preserve history and configuration UNKNOWN. Retirement is never worker acceptance and never satisfies dependencies. No callback, worker, native configuration or replacement plan is created. A matching recorded intent reads back without another mutation.',
                ['queue_id'=>$id,'task_id'=>$id,'spec_sha256'=>$sha,'expected_plan_sha256'=>$sha,
                    'expected_pending_event_id'=>['type'=>'string','pattern'=>'^dev_evt_[a-f0-9]{64}$'],
                    'old_connection_id'=>['type'=>'string','pattern'=>'^[a-f0-9]{32}$'],
                    'expected_caller_connection_id'=>['type'=>'string','pattern'=>'^[a-f0-9]{32}$'],
                    'decision'=>['type'=>'object','properties'=>['decision_sha256'=>$sha,'readback_sha256'=>$sha,'reviewer_run_id'=>$run],
                        'required'=>['decision_sha256','readback_sha256','reviewer_run_id'],'additionalProperties'=>false]],
                ['queue_id','task_id','spec_sha256','expected_plan_sha256','expected_pending_event_id','old_connection_id','expected_caller_connection_id','decision'],false],
            ['development_work_roadmap_admit','Admit one reviewed finite saved-finance phase: two saved-result tasks and at most two independent reviews on future ordinary cron. Explicit exact_receipt input selects one ordinary receipt outside the unchanged repair frontier with its known saved API clock; otherwise the original frozen-cohort input is unchanged. Pin archive, current caller, implementation and owner-verified financial installation. Preserve old calls and UNKNOWN. No inline send, upload, native owner, coding or deployment.',
                ['queue_id'=>$id,'expected_archive_sha256'=>$sha,'expected_plan_sha256'=>$sha,
                    'expected_caller_connection_id'=>['type'=>'string','pattern'=>'^[a-f0-9]{32}$'],'implementation_sha256'=>$sha,
                    'financial_installation'=>['type'=>'object','properties'=>$install,'required'=>array_keys($install),'additionalProperties'=>false],
                    'financial_input'=>['type'=>'object','properties'=>$finance,'required'=>$financeRequired,'additionalProperties'=>false],
                    'review'=>['type'=>'object','properties'=>$review,'required'=>array_keys($review),'additionalProperties'=>false]],
                ['queue_id','expected_archive_sha256','expected_plan_sha256','expected_caller_connection_id','implementation_sha256','financial_installation','financial_input','review'],false],
        ];
        $out=[];$security=[['type'=>'oauth2','scopes'=>[ManagerPreparationOAuth::DEVELOPMENT_SCOPE]]];
        foreach ($definitions as [$name,$description,$properties,$required,$readOnly]) $out[]=['name'=>$name,'description'=>$description,
            'inputSchema'=>['type'=>'object','properties'=>$properties,'required'=>$required,'additionalProperties'=>false],
            'annotations'=>['readOnlyHint'=>$readOnly,'destructiveHint'=>$name==='development_work_handoff_connection','idempotentHint'=>true,'openWorldHint'=>false],
            'securitySchemes'=>$security,'_meta'=>['securitySchemes'=>$security]];
        foreach($out as&$tool)if($tool['name']==='development_work_roadmap_admit'){
            $tool['securitySchemes']=[['type'=>'oauth2','scopes'=>[ManagerPreparationOAuth::DEVELOPMENT_SCOPE,ManagerPreparationOAuth::FORECAST_SCOPE]]];
            $tool['_meta']['securitySchemes']=$tool['securitySchemes'];
        }unset($tool);
        return $out;
    }

    /** Bounded read-only facts from this exact wrapper and its canonical current grant. */
    public static function roadmapCatalogStatus(PDO $pdo,?callable $clock,string $surface,int $admin,string $connection,?array $presentedScopes,array $publishedTools): array
    {
        if(!in_array($surface,['generic','development'],true)||$pdo->inTransaction())throw new InvalidArgumentException('development_catalog_context');
        $profile=$surface==='development'?ManagerPreparationOAuth::PROFILE_DEVELOPMENT:ManagerPreparationOAuth::PROFILE_LEGACY;
        $oauth=new ManagerPreparationOAuth($pdo,$clock,$profile);
        $current=$oauth->currentAuthorizationMetadata($connection,$admin,[ManagerPreparationOAuth::DEVELOPMENT_SCOPE]);
        if($current===null)throw new DomainException('development_work_access_denied');
        $required=[ManagerPreparationOAuth::DEVELOPMENT_SCOPE,ManagerPreparationOAuth::FORECAST_SCOPE];
        $granted=$current['granted_scopes'];$known=$presentedScopes!==null;
        $pair=ManagerPreparationOAuth::hasScopes($granted,$required);
        $presentedPair=$known&&ManagerPreparationOAuth::hasScopes($presentedScopes,$required);
        $entry=null;foreach($publishedTools as$tool)if(($tool['name']??null)==='development_work_roadmap_admit'){$entry=$tool;break;}
        $published=$entry!==null;
        return ['schema'=>'development-roadmap-tool-catalog-v1','surface'=>$surface,
            'resource'=>$surface==='development'?ManagerPreparationOAuth::DEVELOPMENT_RESOURCE:ManagerPreparationOAuth::RESOURCE,
            'published_tool_count'=>count($publishedTools),'admission_method'=>'development_work_roadmap_admit',
            'admission_method_published'=>$published,
            'admission_schema_sha256'=>$entry===null?null:hash('sha256',json_encode($entry,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)),
            'required_scopes'=>$required,'presented_scopes_known'=>$known,
            'presented_development_scope'=>$known?ManagerPreparationOAuth::hasScopes($presentedScopes,[ManagerPreparationOAuth::DEVELOPMENT_SCOPE]):null,
            'presented_forecast_scope'=>$known?ManagerPreparationOAuth::hasScopes($presentedScopes,[ManagerPreparationOAuth::FORECAST_SCOPE]):null,
            'same_connection_development_scope'=>ManagerPreparationOAuth::hasScopes($granted,[ManagerPreparationOAuth::DEVELOPMENT_SCOPE]),
            'same_connection_forecast_scope'=>ManagerPreparationOAuth::hasScopes($granted,[ManagerPreparationOAuth::FORECAST_SCOPE]),
            'same_connection_required_scope_pair'=>$pair,
            'current_wrapper_authorization_sufficient'=>$surface==='generic'&&$published&&$pair&&$presentedPair,
            'diagnostic_only'=>true,'dispatch_permission'=>false,
            'meaning'=>'current_wrapper_and_same_grant_facts_not_host_catalog_or_admission_proof'];
    }

    public function call(string $name,array $args,int $admin,string $connection): array
    {
        if (!in_array($name,self::NAMES,true)||$admin<1||preg_match('/\A[a-f0-9]{32}\z/D',$connection)!==1) throw new InvalidArgumentException('invalid_development_work_call');
        if (strlen(json_encode($args,JSON_THROW_ON_ERROR))>32768) throw new InvalidArgumentException('development_work_arguments_too_large');
        $definition=null;
        foreach (self::tools() as $tool) if ($tool['name']===$name) {$definition=$tool;break;}
        if ($definition===null) throw new InvalidArgumentException('invalid_development_work_call');
        $remaining=2048;self::validateInput($args,$definition['inputSchema'],0,$remaining);
        $operation=substr($name,strlen('development_work_'));
        if ($operation==='status') {
            if (count($args)!==1||!is_string($args['queue_id']??null)) throw new InvalidArgumentException('invalid_development_work_fields');
            $arguments=[$admin,$connection,$args['queue_id']];
        } else $arguments=[$admin,$connection,$args];
        try {
            if (is_callable($this->store)) $result=($this->store)($operation,$arguments);
            else {
                if ($this->store===null) $this->store=new DevelopmentWorkQueue($this->pdo,$this->clock);
                if (in_array($operation,['handoff_preflight','handoff_connection'],true)) {
                    require_once __DIR__.'/DevelopmentWorkConnectionAuthority.php';
                    $authority=new DevelopmentWorkConnectionAuthority($this->pdo,$this->clock);
                    $proof=($args['inspect_existing_handoff']??false)===true
                        ?static fn(string $old,int $actor,bool $recorded):array=>$authority->recoveryPair($actor,$old,$connection)
                        :static fn(string $old,int $actor,bool $recorded):bool=>$recorded
                            ?$authority->assertCurrent($actor,$connection):$authority->assertPair($actor,$old,$connection);
                    $result=$this->store->$operation(...[...$arguments,$proof]);
                } else $result=$this->store->$operation(...$arguments);
            }
        } catch (DevelopmentWorkQueueConflict $error) {return ['ok'=>false,'reason'=>$error->reason];}
        if (!is_array($result)) throw new RuntimeException('invalid_development_work_result');
        if ($operation==='status') {
            require_once __DIR__.'/DevelopmentWorkHealth.php';
            $result['cron_health']=DevelopmentWorkHealth::snapshot($this->clock!==null?(int)($this->clock)():null);
            if(($result['execution_kind']??null)==='server_saved_finance'){
                DevelopmentWorkServerContract::assertReadback($result);return $result;
            }
            if(($result['execution_kind']??null)==='roadmap_archive_preparation'){
                $result['subscription_setup']=['semantics'=>'not_armed_no_native_host_route'];return $result;
            }
            if(in_array($result['execution_kind']??null,['server_model','server_model_candidate'],true)) {
                $result['subscription_setup']=['semantics'=>'not_applicable_server_owned_cron_no_native_subscription'];
                DevelopmentWorkServerContract::assertReadback($result);return $result;
            }
            require_once __DIR__.'/DevelopmentWorkEventService.php';
            $result['subscription_setup']=DevelopmentWorkEventService::unavailableSubscriptionSetup();
            $trace=self::unavailableRegistrationTrace();$traceAuthorized=false;
            if ($this->store instanceof DevelopmentWorkQueue) {
                // Global transport observations are read first. They never authorize a queue.
                $trace=$this->registrationTrace();
                try {
                    $reader=$this->events??new DevelopmentWorkEventService($this->pdo,null,$this->clock,null,$this->store);
                    $result['subscription_setup']=$reader->subscriptionSetup($admin,$connection,$args['queue_id']);
                    $traceAuthorized=true;
                } catch (RuntimeException $unavailable) {
                    $result['subscription_setup']=DevelopmentWorkEventService::unavailableSubscriptionSetup();
                }
            }
            // The canonical getter above must finish its fresh authority checks first.
            $result['subscription_setup']['registration_trace']=$traceAuthorized?$trace:self::unavailableRegistrationTrace();
        }
        return $result;
    }

    private static function unavailableRegistrationTrace(string $reason='unavailable'): array
    {
        return ['semantics'=>'observations_only_not_queue_binding_or_native_commit_proof','sampled_count'=>0,'recent_attempts'=>[],
            'available'=>false,'coverage'=>'unavailable','tail_truncated'=>null,'sample_truncated'=>null,'reason'=>$reason];
    }

    private function registrationTrace(): array
    {
        try {
            require_once __DIR__.'/ManagerPreparationMcpDiagnostics.php';
            $trace=$this->registrationTraceReader!==null?($this->registrationTraceReader)():ManagerPreparationMcpDiagnostics::snapshot(true);
            $fields=['sampled_count','recent_attempts','available','coverage','tail_truncated','sample_truncated','reason'];
            if (!is_array($trace)||array_diff(array_keys($trace),$fields)||array_diff($fields,array_keys($trace))
                ||!is_bool($trace['available'])||!is_int($trace['sampled_count'])||$trace['sampled_count']<0||$trace['sampled_count']>20
                ||!is_array($trace['recent_attempts'])||!array_is_list($trace['recent_attempts'])
                ||count($trace['recent_attempts'])!==$trace['sampled_count']) throw new RuntimeException();
            if ($trace['available']) {
                if ($trace['coverage']!=='bounded_log_tail'||$trace['reason']!==null||!is_bool($trace['tail_truncated'])
                    ||!is_bool($trace['sample_truncated'])) throw new RuntimeException();
            } elseif ($trace['coverage']!=='unavailable'||!in_array($trace['reason'],['unavailable','read_error'],true)
                ||$trace['tail_truncated']!==null||$trace['sample_truncated']!==null||$trace['sampled_count']!==0) throw new RuntimeException();
            $versions=['2026-07-28','2025-11-25','2025-06-18','2025-03-26','2024-11-05','absent','other'];
            $enums=['surface'=>['legacy','development','absent','other'],
                'http_method'=>['POST','GET','HEAD','OPTIONS','DELETE','absent','other'],
                'credential_header'=>['missing','redirect_only','bearer','noncanonical_bearer','other','absent'],
                'client_kind'=>['header_probe','other','absent'],
                'rpc_method'=>['initialize','notifications/initialized','server/discover','tools/list','events/list','tools/call','events/subscribe','ping','absent','other'],
                'event_name'=>['development_work.pending','development_work.attention','absent','other'],
                'requested_version'=>$versions,'header_version'=>$versions,
                'http_status'=>[0,200,202,400,401,403,405,413,503],
                'stage'=>['origin','credentials','http_method','body','rpc','complete','unavailable','absent','other'],
                'rpc_error'=>[null,-32700,-32600,-32601,-32602,-32603,-32001,-32015]];
            $rowFields=['at',...array_keys($enums)];
            foreach ($trace['recent_attempts'] as $row) {
                if (!is_array($row)||array_diff(array_keys($row),$rowFields)||array_diff($rowFields,array_keys($row))
                    ||!is_string($row['at'])||preg_match('/\\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(?:Z|[+-][0-9]{2}:[0-9]{2})\\z/D',$row['at'])!==1)
                    throw new RuntimeException();
                foreach ($enums as $field=>$allowed) if (!in_array($row[$field],$allowed,true)) throw new RuntimeException();
                if ($row['rpc_method']!=='events/subscribe'&&$row['event_name']!=='absent') throw new RuntimeException();
            }
            return ['semantics'=>'observations_only_not_queue_binding_or_native_commit_proof']+$trace;
        } catch (Throwable $unavailable) {
            return self::unavailableRegistrationTrace('read_error');
        }
    }

    private static function validateInput(mixed $value,array $schema,int $depth,int &$remaining): void
    {
        if ($depth>8||--$remaining<0) throw new InvalidArgumentException('invalid_development_work_fields');
        $types=is_array($schema['type']??null)?$schema['type']:[$schema['type']??null];$matched=false;
        foreach ($types as $type) {
            $matched=$matched||match ($type) {
                'object'=>is_array($value)&&($value===[]||!array_is_list($value)),
                'array'=>is_array($value)&&array_is_list($value),'string'=>is_string($value),'integer'=>is_int($value),
                'boolean'=>is_bool($value),'null'=>$value===null,default=>false,
            };
        }
        if (!$matched||(isset($schema['enum'])&&!in_array($value,$schema['enum'],true))
            ||(array_key_exists('const',$schema)&&$value!==$schema['const'])) throw new InvalidArgumentException('invalid_development_work_fields');
        if (is_string($value)) {
            if ((isset($schema['minLength'])&&strlen($value)<$schema['minLength'])||(isset($schema['maxLength'])&&strlen($value)>$schema['maxLength'])
                ||(isset($schema['pattern'])&&preg_match('~'.str_replace('~','\~',$schema['pattern']).'~D',$value)!==1)) throw new InvalidArgumentException('invalid_development_work_fields');
        }
        if (is_int($value)&&((isset($schema['minimum'])&&$value<$schema['minimum'])||(isset($schema['maximum'])&&$value>$schema['maximum']))) throw new InvalidArgumentException('invalid_development_work_fields');
        if (in_array('object',$types,true)&&is_array($value)&&($value===[]||!array_is_list($value))) {
            $properties=$schema['properties']??[];
            if (($schema['additionalProperties']??true)===false&&array_diff(array_keys($value),array_keys($properties))) throw new InvalidArgumentException('invalid_development_work_fields');
            foreach ($schema['required']??[] as $field) if (!array_key_exists($field,$value)) throw new InvalidArgumentException('invalid_development_work_fields');
            foreach ($value as $field=>$child) if (isset($properties[$field])) self::validateInput($child,$properties[$field],$depth+1,$remaining);
        } elseif (in_array('array',$types,true)&&is_array($value)&&array_is_list($value)) {
            if ((isset($schema['minItems'])&&count($value)<$schema['minItems'])||(isset($schema['maxItems'])&&count($value)>$schema['maxItems'])) throw new InvalidArgumentException('invalid_development_work_fields');
            $seen=[];
            foreach ($value as $child) {
                if (($schema['uniqueItems']??false)===true) {
                    $key=json_encode($child,JSON_THROW_ON_ERROR);
                    if (isset($seen[$key])) throw new InvalidArgumentException('invalid_development_work_fields');$seen[$key]=true;
                }
                if (isset($schema['items'])) self::validateInput($child,$schema['items'],$depth+1,$remaining);
            }
        }
    }
}
