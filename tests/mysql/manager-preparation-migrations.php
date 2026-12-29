<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$pdo=null;$safe=false;$tables=['lead_outcome_trip_bindings','manager_prepared_reply_input_links','manager_prepared_reply_inputs','manager_request_profiles','manager_ai_sent_texts','messages','manager_preparation_cursors','virtual_reply_jobs','virtual_reply_cases','virtual_reply_cursors','virtual_reply_quotas','manager_assistant_decisions','manager_preparation_oauth_tokens','manager_preparation_oauth_codes','manager_preparation_oauth_grants','manager_preparation_oauth_clients','manager_preparation_events','manager_prepared_replies','manager_ai_draft_inputs','manager_ai_drafts','telegram_dialogue_messages','customer_channels','conversations','managers'];
try{
    $dsn=(string)getenv('PREPARED_REPLY_MYSQL_DSN');
    if(preg_match('/\Amysql:.*(?:\Amysql:|;)dbname=(maxbot_prepared_test(?:_[a-zA-Z0-9_]+)?)(?:;|\z)/D',$dsn,$m)!==1)throw new RuntimeException('unsafe_fixture_database');
    $pdo=new PDO($dsn,getenv('PREPARED_REPLY_MYSQL_USER')?:null,getenv('PREPARED_REPLY_MYSQL_PASS')?:null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    if($pdo->query('SELECT DATABASE()')->fetchColumn()!==$m[1])throw new RuntimeException('unsafe_fixture_database');
    $safe=true;
    array_unshift($tables,'manager3_sol_turns','sol_dialogue_assessments');
    foreach($tables as $table)$pdo->exec('DROP TABLE IF EXISTS '.$table);
    $pdo->exec('CREATE TABLE managers(id BIGINT UNSIGNED PRIMARY KEY) ENGINE=InnoDB');
    $pdo->exec('CREATE TABLE conversations(id BIGINT UNSIGNED PRIMARY KEY) ENGINE=InnoDB');
    require __DIR__.'/project-funnel-migrations.php';
    nativeProjectFunnelMigrationChecks($pdo);
    foreach(['043_manager_ai_draft_feedback.sql','044_manager_prepared_replies.sql','045_manager_preparation_oauth.sql','046_manager_preparation_events.sql','047_prepared_reply_feedback.sql','048_manager_assistant_decisions.sql','049_virtual_reply_learning.sql','050_manager_preparation_cursors.sql','062_prepared_reply_customer_input.sql']as $name){
        $pdo->exec(file_get_contents(dirname(__DIR__,2).'/migrations/'.$name));
        echo 'PASS native MySQL forward migration '.$name."\n";
    }
    $pdo->exec("INSERT INTO manager_preparation_cursors VALUES('anytour','waiting',42,7)");
    $cursorBefore=$pdo->query('SELECT * FROM manager_preparation_cursors')->fetchAll();
    $pdo->exec(file_get_contents(dirname(__DIR__,2).'/migrations/050_manager_preparation_cursors.sql'));
    if($pdo->query('SELECT * FROM manager_preparation_cursors')->fetchAll()!==$cursorBefore)throw new RuntimeException('preparation_cursor_migration_retry_changed_data');
    echo "PASS native MySQL preparation cursor migration retry preserves progress\n";
    $pdo->exec('INSERT INTO managers VALUES(1)');
    $pdo->exec('INSERT INTO conversations VALUES(1)');
    $prepared=$pdo->prepare("INSERT INTO manager_prepared_replies (job_id,conversation_id,manager_id,project_key,context_revision,instruction_revision,latest_message_id,status,created_at,expires_at) VALUES(?,1,1,'anytour',?,?,2,'ready',?,?)");
    $prepared->execute([str_repeat('e',64),str_repeat('f',64),str_repeat('a',64),gmdate('Y-m-d H:i:s'),gmdate('Y-m-d H:i:s',time()+3600)]);
    $preparedBefore=$pdo->query('SELECT * FROM manager_prepared_replies')->fetchAll();
    $pdo->exec(file_get_contents(dirname(__DIR__,2).'/migrations/062_prepared_reply_customer_input.sql'));
    if($pdo->query('SELECT * FROM manager_prepared_replies')->fetchAll()!==$preparedBefore||$preparedBefore[0]['customer_input_revision']!==null)throw new RuntimeException('prepared_input_migration_changed_old_provenance');
    if(!$pdo->query("SHOW INDEX FROM manager_prepared_replies WHERE Key_name='idx_prepared_customer_input'")->fetch())throw new RuntimeException('missing_prepared_input_index');
    echo "PASS native MySQL input dedup migration retry preserves old nullable provenance and index\n";
    $pdo->exec(file_get_contents(dirname(__DIR__,2).'/migrations/069_prepared_reply_open_requests.sql'));
    $preparedAfter=$pdo->query('SELECT * FROM manager_prepared_replies')->fetchAll();
    if(array_intersect_key($preparedAfter[0],$preparedBefore[0])!==$preparedBefore[0])throw new RuntimeException('prepared_open_migration_changed_legacy_row');
    $preparedBefore=$preparedAfter;
    $pdo->exec(file_get_contents(dirname(__DIR__,2).'/migrations/069_prepared_reply_open_requests.sql'));
    if($pdo->query('SELECT * FROM manager_prepared_replies')->fetchAll()!==$preparedBefore
        ||$preparedBefore[0]['purpose']!=='background'||$preparedBefore[0]['requested_by_manager_id']!==null
        ||$preparedBefore[0]['viewer_access_revision']!==null)throw new RuntimeException('prepared_open_migration_changed_old_provenance');
    if(!$pdo->query("SHOW INDEX FROM manager_prepared_replies WHERE Key_name='idx_prepared_open_request'")->fetch())throw new RuntimeException('missing_prepared_open_index');
    echo "PASS native MySQL opened-chat migration retry preserves background provenance and request index\n";
    $feedback=$pdo->prepare('INSERT INTO manager_ai_drafts (draft_id,conversation_id,manager_id,project_key,context_revision,instruction_revision,latest_message_id,proposal_json,created_at,preparation_job_id) VALUES(?,?,?,?,?,?,?,?,?,?)');
    $feedback->execute([str_repeat('a',32),1,1,'anytour',str_repeat('b',64),str_repeat('c',64),2,'synthetic immutable proposal',gmdate('Y-m-d H:i:s'),str_repeat('d',64)]);
    $feedbackBefore=$pdo->query('SELECT * FROM manager_ai_drafts')->fetchAll();
    $pdo->exec(file_get_contents(dirname(__DIR__,2).'/migrations/047_prepared_reply_feedback.sql'));
    if($pdo->query('SELECT * FROM manager_ai_drafts')->fetchAll()!==$feedbackBefore)throw new RuntimeException('feedback_migration_retry_changed_data');
    echo "PASS native MySQL prepared feedback column and migration retry preserve provenance\n";
    $pdo->exec(file_get_contents(dirname(__DIR__,2).'/migrations/078_manager_ai_draft_inputs.sql'));
    if($pdo->query('SELECT * FROM manager_ai_drafts')->fetchAll()!==$feedbackBefore
        ||(int)$pdo->query('SELECT COUNT(*) FROM manager_ai_draft_inputs')->fetchColumn()!==0)throw new RuntimeException('draft_input_migration_changed_existing_provenance');
    echo "PASS native MySQL forward input migration preserves existing drafts without backfill\n";
    require_once dirname(__DIR__,2).'/services/ManagerAiDraftInputEvidence.php';
    $inputContext=['conversation_id'=>1,'as_of_message_id'=>2,'history_incomplete'=>false,'media_unread'=>false,
        'selections_link_unread'=>false,'verified_company_facts'=>[],
        'messages'=>[['id'=>1,'sender_type'=>'customer','text'=>"Синтетический запрос: «даты те же» 🧳\nДвое взрослых."],
            ['id'=>2,'sender_type'=>'customer','text'=>"Добавьте ребёнка 12 лет; бюджет 250\u{00A0}000 ₽. e\u{0301}"]]];
    // Exercise MEDIUMTEXT beyond the ordinary TEXT boundary, including actual
    // four-byte Unicode, combining characters and JSON-escaped line breaks.
    $inputInstructions="Синтетическая инструкция:\n".str_repeat("Сохрани «условия» 🧳; e\u{0301}.\n",1600);
    $inputEvidence=ManagerAiDraftInputEvidence::capture($inputContext,$inputInstructions);
    if($inputEvidence===null||strlen($inputEvidence->json())<=65535)throw new RuntimeException('draft_input_unicode_fixture_invalid');
    $inputInsert=$pdo->prepare('INSERT INTO manager_ai_draft_inputs (draft_id,input_json,input_sha256) VALUES(?,?,?)');
    $inputInsert->execute([str_repeat('a',32),$inputEvidence->json(),$inputEvidence->hash()]);
    $inputRead=$pdo->query('SELECT input_json,input_sha256,HEX(input_json) AS input_hex,SHA2(input_json,256) AS mysql_sha256,OCTET_LENGTH(input_json) AS input_bytes FROM manager_ai_draft_inputs')->fetch();
    $inputRestored=ManagerAiDraftInputEvidence::fromJson($inputRead['input_json']??'');
    if($inputRead['input_json']!==$inputEvidence->json()||$inputRead['input_sha256']!==$inputEvidence->hash()
        ||strtolower($inputRead['input_hex'])!==bin2hex($inputEvidence->json())||$inputRead['mysql_sha256']!==$inputEvidence->hash()
        ||(int)$inputRead['input_bytes']!==strlen($inputEvidence->json())||$inputRestored?->context()!==$inputContext
        ||$inputRestored?->instructionHash()!==hash('sha256',$inputInstructions))throw new RuntimeException('draft_input_native_exact_roundtrip_failed');
    echo "PASS native MySQL input Unicode bytes and PHP/MySQL digests round-trip exactly beyond 64 KiB\n";
    $inputsBefore=$pdo->query('SELECT * FROM manager_ai_draft_inputs ORDER BY draft_id')->fetchAll();
    $pdo->exec(file_get_contents(dirname(__DIR__,2).'/migrations/078_manager_ai_draft_inputs.sql'));
    if($pdo->query('SELECT * FROM manager_ai_draft_inputs ORDER BY draft_id')->fetchAll()!==$inputsBefore
        ||$pdo->query('SELECT * FROM manager_ai_drafts')->fetchAll()!==$feedbackBefore)throw new RuntimeException('draft_input_migration_retry_changed_data');
    $pdo->exec('CREATE TABLE messages(id BIGINT UNSIGNED PRIMARY KEY,conversation_id BIGINT UNSIGNED,direction VARCHAR(20),sender_type VARCHAR(20),sender_id VARCHAR(64),text MEDIUMTEXT) ENGINE=InnoDB');
    $solMigration=file_get_contents(dirname(__DIR__,2).'/migrations/121_sol_dialogue_assessments.sql');
    $pdo->exec($solMigration);
    $pdo->exec("INSERT INTO messages VALUES(89,1,'inbound','customer','1','fixture')");
    $turnMigration=file_get_contents(dirname(__DIR__,2).'/migrations/127_manager3_sol_turns.sql');
    $pdo->exec($turnMigration);
    $turnInsert=$pdo->prepare('INSERT INTO manager3_sol_turns(revision,conversation_id,input_message_id,claimed_at_unix) VALUES(?,1,89,1800000000)');
    $turnRevision=str_repeat('b',64);
    $turnInsert->execute([$turnRevision]);
    $claim=$pdo->query('SELECT * FROM manager3_sol_turns')->fetch();
    if(!$claim||$claim['reason']!==null)throw new RuntimeException('manager3_sol_claim_failed');
    $duplicateTurn=false;
    try{$turnInsert->execute([$turnRevision]);}
    catch(PDOException $e){$duplicateTurn=($e->errorInfo[1]??null)===1062;}
    if(!$duplicateTurn)throw new RuntimeException('manager3_sol_duplicate_claim');
    $invalidTurn=false;
    try{$pdo->exec("UPDATE manager3_sol_turns SET reason='unknown'");}
    catch(PDOException $e){$invalidTurn=in_array($e->errorInfo[1]??null,[3819,4025],true);}
    if(!$invalidTurn)throw new RuntimeException('manager3_sol_invalid_reason');
    $pdo->exec("UPDATE manager3_sol_turns SET reason='support' WHERE reason IS NULL");
    $turnInsert->execute([str_repeat('c',64)]);
    $pdo->exec($turnMigration);
    $turns=$pdo->query('SELECT * FROM manager3_sol_turns ORDER BY revision')->fetchAll();
    if($turns!==[array_replace($claim,['reason'=>'support']),array_replace($claim,['revision'=>str_repeat('c',64)])])
        throw new RuntimeException('manager3_sol_retry_changed_data');
    $pdo->exec("INSERT INTO sol_dialogue_assessments VALUES(89,1,1800000000,1,0,'high','support')");
    $solBefore=$pdo->query('SELECT * FROM sol_dialogue_assessments')->fetchAll();
    $pdo->exec($solMigration);
    $duplicateSol=false;
    try{$pdo->exec("INSERT INTO sol_dialogue_assessments VALUES(89,1,1800000001,1,100,'normal','booking')");}
    catch(PDOException $e){$duplicateSol=($e->errorInfo[1]??null)===1062;}
    if(!$duplicateSol||$pdo->query('SELECT * FROM sol_dialogue_assessments')->fetchAll()!==$solBefore)
        throw new RuntimeException('sol_assessment_not_immutable');
    $pdo->exec('DELETE FROM messages WHERE id=89');
    if((int)$pdo->query('SELECT COUNT(*) FROM manager3_sol_turns')->fetchColumn()!==0)
        throw new RuntimeException('manager3_sol_input_cascade_failed');
    echo "PASS native MySQL Manager3 Sol claim, reason, retry and input deletion\n";
    if((int)$pdo->query('SELECT COUNT(*) FROM sol_dialogue_assessments')->fetchColumn()!==0)
        throw new RuntimeException('sol_assessment_input_cascade_failed');
    echo "PASS native MySQL Sol assessment, retry, duplicate and input deletion\n";
    $pdo->exec(file_get_contents(dirname(__DIR__,2).'/migrations/079_manager_ai_sent_texts.sql'));
    require_once dirname(__DIR__,2).'/services/ManagerAiSentTextService.php';
    $sentText=str_repeat('🧳',19980)."\nA &amp; <b> literal";$sentStored=htmlspecialchars($sentText,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $pdo->prepare("INSERT INTO messages VALUES(90,1,'outbound','manager','1',?)")->execute([$sentStored]);
    $sentMetadata=['project_key'=>'anytour','ai_draft'=>['draft_id'=>str_repeat('a',32),'text_matches_proposal'=>false,'sent_text_sha256'=>hash('sha256',$sentText)]];
    if(!ManagerAiSentTextService::record($pdo,90,1,'manager','1',$sentStored,$sentMetadata,$sentText))throw new RuntimeException('native_initial_text_not_captured');
    $sentBefore=$pdo->query('SELECT * FROM manager_ai_sent_texts')->fetchAll();
    $sentRow=$pdo->query('SELECT text_value,SHA2(text_value,256) AS native_hash FROM manager_ai_sent_texts')->fetch();
    if($sentRow['text_value']!==$sentText||$sentRow['native_hash']!==hash('sha256',$sentText))throw new RuntimeException('native_initial_text_bytes_changed');
    $pdo->exec(file_get_contents(dirname(__DIR__,2).'/migrations/079_manager_ai_sent_texts.sql'));
    if($pdo->query('SELECT * FROM manager_ai_sent_texts')->fetchAll()!==$sentBefore
        ||ManagerAiSentTextService::record($pdo,90,1,'manager','1',$sentStored,$sentMetadata,$sentText))throw new RuntimeException('native_initial_text_overwritten');
    $pdo->exec("UPDATE messages SET text='Later edit' WHERE id=90");
    if($pdo->query('SELECT * FROM manager_ai_sent_texts')->fetchAll()!==$sentBefore)throw new RuntimeException('native_initial_text_lost_after_edit');
    $pdo->exec('DELETE FROM messages WHERE id=90');
    if((int)$pdo->query('SELECT COUNT(*) FROM manager_ai_sent_texts')->fetchColumn()!==0)throw new RuntimeException('native_initial_text_message_cascade_failed');
    $pdo->prepare("INSERT INTO messages VALUES(91,1,'outbound','manager','1',?)")->execute([$sentStored]);
    $feedback->execute([str_repeat('d',32),1,1,'anytour',str_repeat('b',64),str_repeat('c',64),2,'sent-text deletion fixture',gmdate('Y-m-d H:i:s'),null]);
    $sentMetadata['ai_draft']['draft_id']=str_repeat('d',32);
    if(!ManagerAiSentTextService::record($pdo,91,1,'manager','1',$sentStored,$sentMetadata,$sentText))throw new RuntimeException('native_initial_text_second_capture_failed');
    $pdo->prepare('DELETE FROM manager_ai_drafts WHERE draft_id=?')->execute([str_repeat('d',32)]);
    if((int)$pdo->query('SELECT COUNT(*) FROM manager_ai_sent_texts')->fetchColumn()!==0)throw new RuntimeException('native_initial_text_draft_cascade_failed');
    echo "PASS native MySQL079 exact Unicode/digest capture, immutable retry, later edit and message/draft retention cascades\n";
    $pdo->exec(file_get_contents(dirname(__DIR__,2).'/migrations/080_manager_request_profiles.sql'));
    $profileJson=json_encode(['schema_version'=>1,'label'=>'Поездка 🧳','fields'=>['dates'=>['value'=>"19 декабря\ne\u{0301}"]]],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
    $profileInsert=$pdo->prepare('INSERT INTO manager_request_profiles (conversation_id,version,trip_id,boundary_message_id,manager_id,operation_id,request_sha256,context_sha256,profile_json,profile_sha256,changed_fields_json,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)');
    $profileValues=[1,1,str_repeat('a',32),2,1,str_repeat('b',32),str_repeat('c',64),str_repeat('d',64),$profileJson,hash('sha256',$profileJson),'["dates"]',gmdate('Y-m-d H:i:s')];
    $profileInsert->execute($profileValues);$profileValues[1]=2;$profileValues[5]=str_repeat('e',32);$profileInsert->execute($profileValues);
    $profilesBefore=$pdo->query('SELECT * FROM manager_request_profiles ORDER BY version')->fetchAll();
    $nativeProfile=$pdo->query('SELECT profile_json,SHA2(profile_json,256) AS native_hash FROM manager_request_profiles LIMIT 1')->fetch();
    if($nativeProfile['profile_json']!==$profileJson||$nativeProfile['native_hash']!==hash('sha256',$profileJson))throw new RuntimeException('native_profile_unicode_digest_failed');
    $pdo->exec(file_get_contents(dirname(__DIR__,2).'/migrations/080_manager_request_profiles.sql'));
    if($pdo->query('SELECT * FROM manager_request_profiles ORDER BY version')->fetchAll()!==$profilesBefore)throw new RuntimeException('native_profile_migration_retry_changed_history');
    $duplicateOperation=false;$profileValues[1]=3;
    try{$profileInsert->execute($profileValues);}catch(PDOException $e){$duplicateOperation=$e->getCode()==='23000';}
    if(!$duplicateOperation)throw new RuntimeException('native_profile_duplicate_operation_allowed');
    $pdo->exec('INSERT INTO conversations VALUES(99)');$profileValues[0]=99;$profileValues[1]=1;$profileValues[5]=str_repeat('f',32);$profileInsert->execute($profileValues);
    $pdo->exec('DELETE FROM conversations WHERE id=99');
    if((int)$pdo->query('SELECT COUNT(*) FROM manager_request_profiles WHERE conversation_id=99')->fetchColumn()!==0)throw new RuntimeException('native_profile_conversation_retention_failed');
    echo "PASS native MySQL080 append-only versions, exact Unicode digest, operation uniqueness, migration retry and conversation retention\n";
    // Exercise the shipped bounded history query on native prepared statements;
    // actor/CSRF/scope fences are exercised by the real HTTP profile regression.
    require_once dirname(__DIR__,2).'/services/ManagerRequestProfileService.php';
    $pdo->exec("ALTER TABLE managers ADD display_name VARCHAR(160) NULL");
    $pdo->exec("UPDATE managers SET display_name='Синтетический автор 🧳' WHERE id=1");
    $pdo->exec('INSERT INTO conversations VALUES(98)');
    for($historyVersion=1;$historyVersion<=8;$historyVersion++){
        $historyJson=json_encode(['schema_version'=>1,'label'=>'История 🧳','fields'=>['budget'=>[
            'value'=>'Сумма '.$historyVersion.' ₽','kind'=>'manager_interpretation','importance'=>'unknown','note'=>'','citation'=>null,
        ]]],ManagerRequestProfile::FLAGS);
        $profileInsert->execute([98,$historyVersion,str_repeat($historyVersion===8?'8':'7',32),2,1,sprintf('%032x',9800+$historyVersion),str_repeat('c',64),str_repeat('d',64),$historyJson,hash('sha256',$historyJson),'[]','2026-12-31 22:30:00']);
    }
    $historyBefore=$pdo->query('SELECT * FROM manager_request_profiles WHERE conversation_id=98 ORDER BY version')->fetchAll();
    $historyQuery=new ReflectionMethod(ManagerRequestProfileService::class,'historyRows');
    $historyRows=$historyQuery->invoke(null,$pdo,98,0,7);
    $historyEvent=ManagerRequestHistory::event($historyRows[0],$historyRows[1]);
    $historyOlder=$historyQuery->invoke(null,$pdo,98,5,7);
    $historyNewest=$historyQuery->invoke(null,$pdo,98,0,8);
    if(array_map('intval',array_column($historyRows,'version'))!==[7,6,5,4]
        ||array_map('intval',array_column($historyOlder,'version'))!==[4,3,2,1]
        ||$historyEvent['changes'][0]['before']['value']!=='Сумма 6 ₽'
        ||$historyEvent['changes'][0]['after']['value']!=='Сумма 7 ₽'
        ||$historyEvent['author']['name']!=='Синтетический автор 🧳'
        ||$historyEvent['recorded_at']!=='2026-12-31T22:30:00Z'
        ||ManagerRequestHistory::event($historyNewest[0],$historyNewest[1])['baseline']!=='new_trip'
        ||$pdo->query('SELECT * FROM manager_request_profiles WHERE conversation_id=98 ORDER BY version')->fetchAll()!==$historyBefore)
        throw new RuntimeException('native_profile_history_projection_failed');
    $pdo->exec('DELETE FROM conversations WHERE id=98');$pdo->exec('ALTER TABLE managers DROP COLUMN display_name');
    if($pdo->query('SELECT * FROM manager_request_profiles ORDER BY version')->fetchAll()!==$profilesBefore)throw new RuntimeException('native_profile_history_changed_other_versions');
    echo "PASS native MySQL080 bounded exact-byte history, snapshot keyset, author, instant and separate-trip baseline without history writes\n";
    require __DIR__.'/sales-outcome-trip.php';
    nativeOutcomeTripMigrationChecks($pdo);
    $inputDuplicateRejected=false;
    try{$inputInsert->execute([str_repeat('a',32),$inputEvidence->json(),$inputEvidence->hash()]);}
    catch(PDOException $error){$inputDuplicateRejected=$error->getCode()==='23000';}
    $inputOrphanRejected=false;
    try{$inputInsert->execute([str_repeat('f',32),$inputEvidence->json(),$inputEvidence->hash()]);}
    catch(PDOException $error){$inputOrphanRejected=$error->getCode()==='23000';}
    if(!$inputDuplicateRejected||!$inputOrphanRejected
        ||$pdo->query('SELECT * FROM manager_ai_draft_inputs ORDER BY draft_id')->fetchAll()!==$inputsBefore)throw new RuntimeException('draft_input_native_identity_boundary_failed');
    echo "PASS native MySQL input migration retry, unique draft binding and foreign key preserve saved evidence\n";
    $feedback->execute([str_repeat('b',32),1,1,'anytour',str_repeat('b',64),str_repeat('c',64),2,'synthetic deletion fixture',gmdate('Y-m-d H:i:s'),null]);
    $inputInsert->execute([str_repeat('b',32),$inputEvidence->json(),$inputEvidence->hash()]);
    $pdo->prepare('DELETE FROM manager_ai_drafts WHERE draft_id=?')->execute([str_repeat('b',32)]);
    if($pdo->query('SELECT * FROM manager_ai_draft_inputs ORDER BY draft_id')->fetchAll()!==$inputsBefore
        ||$pdo->query('SELECT * FROM manager_ai_drafts')->fetchAll()!==$feedbackBefore)throw new RuntimeException('draft_input_direct_cascade_failed');
    $pdo->exec('INSERT INTO conversations VALUES(999)');
    $cascadeContext=$inputContext;$cascadeContext['conversation_id']=999;
    $cascadeEvidence=ManagerAiDraftInputEvidence::capture($cascadeContext,$inputInstructions);
    if($cascadeEvidence===null)throw new RuntimeException('draft_input_cascade_fixture_invalid');
    $feedback->execute([str_repeat('c',32),999,1,'anytour',str_repeat('b',64),str_repeat('c',64),2,'synthetic conversation deletion fixture',gmdate('Y-m-d H:i:s'),null]);
    $inputInsert->execute([str_repeat('c',32),$cascadeEvidence->json(),$cascadeEvidence->hash()]);
    $pdo->exec('DELETE FROM conversations WHERE id=999');
    if($pdo->query('SELECT * FROM manager_ai_draft_inputs ORDER BY draft_id')->fetchAll()!==$inputsBefore
        ||$pdo->query('SELECT * FROM manager_ai_drafts')->fetchAll()!==$feedbackBefore)throw new RuntimeException('draft_input_conversation_cascade_failed');
    echo "PASS native MySQL draft and conversation deletion cascade only to their bound input evidence\n";
    $decision=$pdo->prepare('INSERT INTO manager_assistant_decisions (manager_id,conversation_id,project_key,recommendation_revision,context_revision,instruction_revision,decision,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?)');
    $decision->execute([1,1,'anytour',str_repeat('1',64),str_repeat('2',64),str_repeat('3',64),'done',gmdate('Y-m-d H:i:s'),gmdate('Y-m-d H:i:s')]);
    $decisionsBefore=$pdo->query('SELECT * FROM manager_assistant_decisions')->fetchAll();
    $pdo->exec(file_get_contents(dirname(__DIR__,2).'/migrations/048_manager_assistant_decisions.sql'));
    if($pdo->query('SELECT * FROM manager_assistant_decisions')->fetchAll()!==$decisionsBefore)throw new RuntimeException('assistant_migration_retry_changed_data');
    $duplicateRejected=false;
    try{$decision->execute([1,1,'anytour',str_repeat('1',64),str_repeat('2',64),str_repeat('3',64),'irrelevant',gmdate('Y-m-d H:i:s'),gmdate('Y-m-d H:i:s')]);}catch(PDOException $error){$duplicateRejected=$error->getCode()==='23000';}
    if(!$duplicateRejected)throw new RuntimeException('assistant_duplicate_revision_allowed');
    echo "PASS native MySQL assistant migration retry and revision uniqueness\n";
    require_once dirname(__DIR__,2).'/services/VirtualReplyStore.php';
    $virtualReader=new class($pdo){
        public string $text='Египет, трое взрослых';
        public int $lastId=1;
        private PDO $pdo;
        public function __construct(PDO $pdo){$this->pdo=$pdo;}
        public function recent(string $source,int $limit):array{return $this->scan($source,0,$limit);}
        public function scan(string $source,int $after,int $limit):array{
            $ids=$source==='conversation'&&$limit>0?array_values(array_filter(range(1,$this->lastId),static fn(int $id):bool=>$id>$after)):[];
            $selected=array_slice($ids,0,$limit);
            return ['source_ids'=>$selected,'last_id'=>$selected?end($selected):$after,'has_more'=>count($ids)>$limit];
        }
        public function snapshot(string $source,int $id):?array{
            if($this->pdo->inTransaction())throw new RuntimeException('virtual_fixture_recheck_in_transaction');
            if($source!=='conversation'||$id<1||$id>$this->lastId)return null;
            $text=$id===1?$this->text:'Synthetic triage question '.$id;
            return ['project_key'=>'anytour','source_kind'=>$source,'source_id'=>$id,
                'source_revision'=>hash('sha256',$text),'reference_time'=>'2026-10-20T10:00:00Z','mode'=>'live',
                'evidence_message_ids'=>[$id],'payload'=>['messages'=>[['id'=>$id,'sender_type'=>'tourist','text'=>$text,
                    'created_at'=>'2026-10-20T10:00:00Z']],'history_incomplete'=>false,
                    'cutoff'=>['source_id'=>$id,'reference_time'=>'2026-10-20T10:00:00Z']]];
        }
    };
    $virtualNow=1792490400;
    $virtualStore=new VirtualReplyStore($pdo,$virtualReader,static function()use(&$virtualNow):int{return $virtualNow;});
    if($virtualStore->capture('conversation','fresh',10)['captured']!==1)throw new RuntimeException('virtual_native_capture_failed');
    $authorClaim=$virtualStore->claim('author',1,1)['jobs'][0]??null;
    if(!$authorClaim||$authorClaim['profile']!==VirtualReplyProtocol::profile('author'))throw new RuntimeException('virtual_native_author_claim_failed');
    $virtualCase=$authorClaim['case_id'];
    $authorContext=$virtualStore->context($virtualCase,'author',$authorClaim['claim_token'],1);
    if($authorContext['instructions']!==VirtualReplyProtocol::instructions('author')
        ||$authorContext['instruction_revision']!==VirtualReplyProtocol::revision('author'))throw new RuntimeException('virtual_native_author_contract_changed');
    $authorResult=['ok'=>true,'should_draft'=>true,'draft'=>'На какие даты планируете поездку?',
        'next_action'=>'clarify','reason'=>'Направление и состав известны, даты не названы.',
        'checks'=>[],'evidence_message_ids'=>[1],'history_incomplete'=>false];
    $authorMetadata=['model'=>'gpt-6.1-sol','reasoning_effort'=>'low','service_tier'=>'unknown'];
    $authorSaved=$virtualStore->save($virtualCase,'author',$authorClaim['claim_token'],1,$authorResult,$authorMetadata);
    $authorDuplicate=$virtualStore->save($virtualCase,'author',$authorClaim['claim_token'],1,$authorResult,$authorMetadata);
    if($authorSaved['duplicate']!==false||$authorDuplicate['duplicate']!==true
        ||$virtualStore->claim('reviewer',1,1)['jobs']!==[])throw new RuntimeException('virtual_native_author_save_or_delay_failed');
    $virtualNow+=60;
    $reviewerClaim=$virtualStore->claim('reviewer',1,1)['jobs'][0]??null;
    if(!$reviewerClaim||$reviewerClaim['profile']!==VirtualReplyProtocol::profile('reviewer')
        ||$reviewerClaim['profile']['model']!=='gpt-6-astra'
        ||$reviewerClaim['profile']['reasoning']['effort']!=='high')throw new RuntimeException('virtual_native_reviewer_claim_failed');
    $reviewerContext=$virtualStore->context($virtualCase,'reviewer',$reviewerClaim['claim_token'],1);
    if($reviewerContext['payload']['author_result']!==$authorResult
        ||$reviewerContext['instructions']!==VirtualReplyProtocol::instructions('reviewer'))throw new RuntimeException('virtual_native_reviewer_context_changed');
    $reviewerResult=['ok'=>true,'verdict'=>'pass','issues'=>[],'corrected_draft'=>null,'lesson_candidate'=>null];
    $virtualStore->save($virtualCase,'reviewer',$reviewerClaim['claim_token'],1,$reviewerResult,
        ['model'=>'gpt-6-astra','reasoning_effort'=>'high','service_tier'=>'unknown']);
    $virtualReview=$virtualStore->review($virtualCase);
    if($virtualReview['author_result']!==$authorResult||$virtualReview['review_result']!==$reviewerResult
        ||$virtualReview['author_metadata']['provider_verified']!==false
        ||$virtualReview['review_metadata']['provider_verified']!==false
        ||$virtualReview['author_metadata']['declared_profile']['service_tier']!=='unknown'
        ||$virtualReview['review_metadata']['declared_profile']['service_tier']!=='unknown'
        ||$virtualReview['author_metadata']['requested_profile']!==VirtualReplyProtocol::profile('author')
        ||$virtualReview['review_metadata']['requested_profile']!==VirtualReplyProtocol::profile('reviewer'))throw new RuntimeException('virtual_native_frozen_result_or_profile_changed');
    echo "PASS native MySQL virtual author and independent Astra review preserve exact frozen results and unknown actual tier\n";
    $pdo->prepare('UPDATE virtual_reply_jobs SET instruction_revision=? WHERE case_id=?')->execute([str_repeat('9',64),$virtualCase]);
    if($virtualStore->review($virtualCase)['author_result']!==$authorResult)throw new RuntimeException('virtual_native_instruction_change_lost_evidence');
    $virtualStore->disposition($virtualCase,['status'=>'applied','reason'=>'Synthetic instruction correction',
        'change_url'=>'https://github.com/pyatkoff/max-search-bot/pull/123','validation'=>'Synthetic separate-case and counterexample checks'],1);
    echo "PASS native MySQL instruction drift preserves completed lesson evidence and disposition\n";
    $virtualTables=['virtual_reply_cases'=>'id','virtual_reply_jobs'=>'case_id,role',
        'virtual_reply_cursors'=>'project_key,source_kind,lane','virtual_reply_quotas'=>'project_key,day_utc,role'];
    $virtualBefore=[];
    foreach($virtualTables as $table=>$order)$virtualBefore[$table]=$pdo->query('SELECT * FROM '.$table.' ORDER BY '.$order)->fetchAll();
    $pdo->exec(file_get_contents(dirname(__DIR__,2).'/migrations/049_virtual_reply_learning.sql'));
    foreach($virtualTables as $table=>$order){
        if($pdo->query('SELECT * FROM '.$table.' ORDER BY '.$order)->fetchAll()!==$virtualBefore[$table])throw new RuntimeException('virtual_migration_retry_changed_data');
    }
    echo "PASS native MySQL virtual migration retry preserves cases, jobs, cursors and quotas\n";
    $virtualReader->text='Турция, трое взрослых';
    $virtualChanged=false;
    try{$virtualStore->review($virtualCase);}catch(RuntimeException $error){$virtualChanged=$error->getMessage()==='virtual_reply_source_changed';}
    $oldJobs=$pdo->prepare('SELECT COUNT(*) FROM virtual_reply_jobs WHERE case_id=?');$oldJobs->execute([$virtualCase]);
    $currentVirtual=$pdo->query('SELECT case_id,payload_json FROM virtual_reply_cases WHERE source_kind=\'conversation\' AND source_id=1')->fetch();
    if(!$virtualChanged||(int)$oldJobs->fetchColumn()!==0||!$currentVirtual||$currentVirtual['case_id']===$virtualCase
        ||$virtualStore->reviews(10)['reviews']!==[]
        ||json_decode($currentVirtual['payload_json'],true,64,JSON_THROW_ON_ERROR)['messages'][0]['text']!==$virtualReader->text)throw new RuntimeException('virtual_native_source_change_not_purged');
    echo "PASS native MySQL source revision change purges previous results and recaptures current context\n";
    // The recaptured source 1 and these new cases use fresh lifecycle attempts;
    // the original frozen results above are never rewritten for this fixture.
    $virtualReader->lastId=32;
    if($virtualStore->capture('conversation','fresh',100)['captured']!==31)throw new RuntimeException('virtual_native_triage_capture_failed');
    for($batch=0;$batch<2;$batch++)foreach($virtualStore->claim('author',1,20)['jobs']as $job){
        $context=$virtualStore->context($job['case_id'],'author',$job['claim_token'],1);
        $result=$authorResult;$result['evidence_message_ids']=[$context['source']['id']];
        $virtualStore->save($job['case_id'],'author',$job['claim_token'],1,$result,$authorMetadata);
        $virtualNow++;
    }
    $virtualNow+=60;$triageCases=[];
    for($batch=0;$batch<2;$batch++)foreach($virtualStore->claim('reviewer',1,20)['jobs']as $job){
        $context=$virtualStore->context($job['case_id'],'reviewer',$job['claim_token'],1);$id=$context['source']['id'];
        $result=$reviewerResult;
        if(in_array($id,[2,3,4,5,6,32],true))$result=['ok'=>true,'verdict'=>$id===3?'insufficient_context':'revise',
            'issues'=>[['category'=>'context','severity'=>'minor','explanation'=>'Synthetic bounded context finding.','evidence_message_ids'=>[$id]]],
            'corrected_draft'=>null,'lesson_candidate'=>null];
        $virtualStore->save($job['case_id'],'reviewer',$job['claim_token'],1,$result,
            ['model'=>'gpt-6-astra','reasoning_effort'=>'high','service_tier'=>'unknown']);
        $triageCases[$id]=$job['case_id'];$virtualNow++;
    }
    if(count($triageCases)!==32)throw new RuntimeException('virtual_native_triage_lifecycle_incomplete');
    foreach([4=>'rejected',5=>'duplicate',6=>'applied']as $id=>$status)$virtualStore->disposition($triageCases[$id],
        ['status'=>$status,'reason'=>'Synthetic reviewed disposition.','change_url'=>$status==='rejected'?null:'https://github.com/pyatkoff/max-search-bot/pull/123',
            'validation'=>'Synthetic separate-case validation.'],1);
    $triagePage=$virtualStore->reviews(20);$triageAll=$virtualStore->reviews(100);
    $triageOrder=array_merge([2,3,32],range(31,4),[1]);
    if(array_column($triagePage['reviews'],'source_id')!==array_slice($triageOrder,0,20)
        ||$triagePage['has_more']!==true||array_column($triageAll['reviews'],'source_id')!==$triageOrder
        ||$triageAll['has_more']!==false||$virtualStore->reviews(20)!==$triagePage)throw new RuntimeException('virtual_native_triage_order_or_page_failed');
    if(array_column($triageAll['reviews'],'requires_disposition')!==array_merge([true,true,true],array_fill(0,29,false))
        ||array_column(array_slice($triageAll['reviews'],0,3),'verdict')!==['revise','insufficient_context','revise']
        ||$triageAll['reviews'][3]['disposition']['status']!=='unresolved')throw new RuntimeException('virtual_native_triage_metadata_failed');
    echo "PASS native MySQL oldest unresolved findings precede twenty-five newer passes with stable pages and disposition metadata\n";
    // Extend only this disposable fixture after the migration/lifecycle checks.
    // Peers are synthetic; no transcript or native production identity is used.
    require_once dirname(__DIR__,2).'/services/InternalOwnerDialogueScope.php';
    $pdo->exec('ALTER TABLE conversations ADD project_key VARCHAR(64),ADD channel VARCHAR(32),ADD customer_id BIGINT UNSIGNED,ADD customer_channel_id BIGINT UNSIGNED');
    $pdo->exec('CREATE TABLE customer_channels(id BIGINT UNSIGNED PRIMARY KEY,customer_id BIGINT UNSIGNED,project_key VARCHAR(64),channel VARCHAR(32),external_user_id VARCHAR(191),external_chat_id VARCHAR(191)) ENGINE=InnoDB');
    $pdo->exec('CREATE TABLE telegram_dialogue_messages(id BIGINT UNSIGNED PRIMARY KEY,project_key VARCHAR(64),account_id BIGINT UNSIGNED,chat_id BIGINT UNSIGNED) ENGINE=InnoDB');
    $pdo->exec("UPDATE conversations SET project_key='anytour',channel='telegram',customer_id=11,customer_channel_id=71 WHERE id=1;
        INSERT INTO conversations VALUES(2,'anytour','max',12,72),(101,'anytour','telegram',13,NULL),(102,'other','telegram',14,NULL);
        INSERT INTO customer_channels VALUES(71,11,'anytour','telegram','91001','91011'),(72,12,'anytour','max','93001','93011');
        INSERT INTO telegram_dialogue_messages VALUES(1,'anytour',50001,91001),(2,'anytour',50001,92002),(3,'anytour',50001,91011),(4,'other',50001,91001),(5,'anytour',50001,93001)");
    $internalConversation=InternalOwnerDialogueScope::conversationSql('c');
    if(array_map('intval',$pdo->query('SELECT c.id FROM conversations c WHERE NOT '.$internalConversation.' ORDER BY c.id')->fetchAll(PDO::FETCH_COLUMN))!==[101,102])throw new RuntimeException('internal_native_conversation_scope_failed');
    $contrasts="(SELECT 1 AS id,'other' AS project_key,'telegram' AS channel UNION ALL SELECT 1,'anytour','max' UNION ALL SELECT 2,'anytour','telegram') c";
    if((int)$pdo->query('SELECT COUNT(*) FROM '.$contrasts.' WHERE NOT '.$internalConversation)->fetchColumn()!==3)throw new RuntimeException('internal_native_scope_contrasts_failed');
    echo "PASS native MySQL internal conversation predicate preserves other project/channel tuples\n";
    $internalArchive=InternalOwnerDialogueScope::archiveSql('m');
    $eligibleArchive='SELECT m.id FROM telegram_dialogue_messages m WHERE NOT '.$internalArchive.' ORDER BY m.id';
    if(array_map('intval',$pdo->query($eligibleArchive.' LIMIT 1')->fetchAll(PDO::FETCH_COLUMN))!==[2]
        ||array_map('intval',$pdo->query($eligibleArchive)->fetchAll(PDO::FETCH_COLUMN))!==[2,4,5])throw new RuntimeException('internal_native_archive_scope_or_limit_failed');
    foreach(["customer_id=99","channel='max'","project_key='other'","external_user_id='091001',external_chat_id='091011'"]as $mismatch){
        $pdo->exec('UPDATE customer_channels SET '.$mismatch.' WHERE id=71');
        if(array_map('intval',$pdo->query($eligibleArchive)->fetchAll(PDO::FETCH_COLUMN))!==[1,2,3,4,5])throw new RuntimeException('internal_native_archive_binding_failed');
        $pdo->exec("UPDATE customer_channels SET customer_id=11,channel='telegram',project_key='anytour',external_user_id='91001',external_chat_id='91011' WHERE id=71");
    }
    echo "PASS native MySQL correlated archive CAST scope excludes only bound owner peers before LIMIT\n";
    $pdo->exec(file_get_contents(dirname(__DIR__,2).'/migrations/082_manager_prepared_reply_inputs.sql'));
    require_once dirname(__DIR__,2).'/services/ManagerPreparedInputEvidence.php';
    $issuedPacket=['ok'=>true,'job_id'=>str_repeat('e',64),'revision'=>str_repeat('f',64),'preparation_scope'=>'assigned_manager','latest_message_id'=>2,'context'=>$inputContext,
        'company_knowledge'=>['facts'=>[],'revision'=>str_repeat('b',64)],'instructions'=>$inputInstructions,'instruction_revision'=>str_repeat('a',64)];
    $issued=ManagerPreparedInputEvidence::capture($issuedPacket);
    if(!$issued||strlen($issued->json())<=65535)throw new RuntimeException('prepared_input_large_fixture_failed');
    $receiptId=str_repeat('1',64);
    $receiptInsert=$pdo->prepare('INSERT INTO manager_prepared_reply_inputs(receipt_id,job_id,admin_id,connection_id,packet_json,packet_sha256,issued_at) VALUES(?,?,?,?,?,?,?)');
    $receiptInsert->execute([$receiptId,str_repeat('e',64),1,str_repeat('a',32),$issued->json(),$issued->hash(),gmdate('Y-m-d H:i:s')]);
    $pdo->prepare('INSERT INTO manager_prepared_reply_input_links(job_id,receipt_id) VALUES(?,?)')->execute([str_repeat('e',64),$receiptId]);
    $issuedBefore=$pdo->query('SELECT * FROM manager_prepared_reply_inputs')->fetchAll();$linksBefore=$pdo->query('SELECT * FROM manager_prepared_reply_input_links')->fetchAll();
    $nativeIssued=$pdo->query('SELECT packet_json,SHA2(packet_json,256) AS native_sha,OCTET_LENGTH(packet_json) AS bytes FROM manager_prepared_reply_inputs')->fetch();
    if($nativeIssued['packet_json']!==$issued->json()||$nativeIssued['native_sha']!==$issued->hash()||(int)$nativeIssued['bytes']!==strlen($issued->json()))throw new RuntimeException('prepared_input_native_unicode_failed');
    $pdo->exec(file_get_contents(dirname(__DIR__,2).'/migrations/082_manager_prepared_reply_inputs.sql'));
    if($pdo->query('SELECT * FROM manager_prepared_reply_inputs')->fetchAll()!==$issuedBefore||$pdo->query('SELECT * FROM manager_prepared_reply_input_links')->fetchAll()!==$linksBefore)throw new RuntimeException('prepared_input_retry_changed_pair');
    $duplicate=false;try{$receiptInsert->execute([$receiptId,str_repeat('e',64),1,str_repeat('a',32),$issued->json(),$issued->hash(),gmdate('Y-m-d H:i:s')]);}catch(PDOException $e){$duplicate=($e->errorInfo[1]??0)===1062;}
    if(!$duplicate)throw new RuntimeException('prepared_receipt_duplicate_allowed');
    $orphan=false;try{$receiptInsert->execute([str_repeat('2',64),str_repeat('9',64),1,str_repeat('a',32),$issued->json(),$issued->hash(),gmdate('Y-m-d H:i:s')]);}catch(PDOException $e){$orphan=($e->errorInfo[1]??0)===1452;}
    if(!$orphan)throw new RuntimeException('prepared_receipt_orphan_allowed');
    $pdo->prepare('DELETE FROM manager_prepared_replies WHERE job_id=?')->execute([str_repeat('e',64)]);
    if((int)$pdo->query('SELECT COUNT(*) FROM manager_prepared_reply_inputs')->fetchColumn()!==0||(int)$pdo->query('SELECT COUNT(*) FROM manager_prepared_reply_input_links')->fetchColumn()!==0)throw new RuntimeException('prepared_receipt_retention_failed');
    echo "PASS native MySQL082 exact Unicode/digests above64KiB, retry, receipt uniqueness, FK and job retention cascades\n";
    $client=str_repeat('a',48);$family=str_repeat('b',32);
    $pdo->prepare('INSERT INTO manager_preparation_oauth_clients VALUES(?,?,?,?)')->execute([$client,'https://chatgpt.com/connector_platform_oauth_redirect',str_repeat('c',64),time()]);
    $pdo->prepare('INSERT INTO manager_preparation_oauth_grants VALUES(?,?,?,?,?,?,?,?,NULL)')->execute([$family,$client,1,'anytour','https://app.anytoour.ru/manager/ai-mcp.php','queue:read prepared:write',time(),time()+3600]);
    $pdo->prepare('INSERT INTO manager_preparation_oauth_codes VALUES(?,?,?,?,?,NULL)')->execute([str_repeat('d',64),$family,'https://chatgpt.com/connector_platform_oauth_redirect',str_repeat('e',43),time()+300]);
    $pdo->prepare('INSERT INTO manager_preparation_oauth_tokens VALUES(?,?,?,?,NULL)')->execute([str_repeat('f',64),$family,'access',time()+3600]);
    // The live-dialogue scope is explicit; widening storage must not rewrite
    // any existing authorization, code, token or revocation state.
    $oauthTables=['manager_preparation_oauth_grants'=>'grant_id','manager_preparation_oauth_codes'=>'code_hash','manager_preparation_oauth_tokens'=>'token_hash'];
    $oauthBefore=[];
    foreach($oauthTables as $table=>$key)$oauthBefore[$table]=$pdo->query('SELECT * FROM '.$table.' ORDER BY '.$key)->fetchAll();
    $dialogueScopeMigration=file_get_contents(dirname(__DIR__,2).'/migrations/091_manager_dialogue_review_scope.sql');
    foreach([1,2]as $attempt){
        $pdo->exec($dialogueScopeMigration);
        foreach($oauthTables as $table=>$key){
            if($pdo->query('SELECT * FROM '.$table.' ORDER BY '.$key)->fetchAll()!==$oauthBefore[$table])throw new RuntimeException('dialogue_scope_migration_changed_authority');
        }
    }
    $scopeColumn=$pdo->query("SELECT CHARACTER_MAXIMUM_LENGTH,CHARACTER_SET_NAME,COLLATION_NAME,IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='manager_preparation_oauth_grants' AND COLUMN_NAME='scopes'")->fetch();
    if((int)($scopeColumn['CHARACTER_MAXIMUM_LENGTH']??0)!==128||($scopeColumn['CHARACTER_SET_NAME']??null)!=='ascii'
        ||($scopeColumn['COLLATION_NAME']??null)!=='ascii_bin'||($scopeColumn['IS_NULLABLE']??null)!=='NO')throw new RuntimeException('dialogue_scope_column_contract_failed');
    echo "PASS native MySQL091 apply and retry preserve exact grants codes and tokens with ascii_bin128 scope capacity\n";
    require_once dirname(__DIR__,2).'/services/ManagerPreparationOAuth.php';
    $allScopes=implode(' ',array_values(array_filter(ManagerPreparationOAuth::SUPPORTED_SCOPES,static fn(string $scope):bool=>$scope!==ManagerPreparationOAuth::QUALITY_SCOPE&&$scope!==ManagerPreparationOAuth::BOOKING_SCOPE)));$allScopeFamily=str_repeat('c',32);
    if(strlen($allScopes)!==125)throw new RuntimeException('dialogue_scope_full_fixture_invalid');
    $pdo->prepare('INSERT INTO manager_preparation_oauth_grants VALUES(?,?,?,?,?,?,?,?,NULL)')->execute([$allScopeFamily,$client,1,'anytour','https://app.anytoour.ru/manager/ai-mcp.php',$allScopes,time(),time()+3600]);
    $fullScopeRead=$pdo->prepare('SELECT scopes,OCTET_LENGTH(scopes) AS bytes,HEX(scopes) AS hex_value FROM manager_preparation_oauth_grants WHERE grant_id=?');
    $fullScopeRead->execute([$allScopeFamily]);$fullScopeRow=$fullScopeRead->fetch();
    if(($fullScopeRow['scopes']??null)!==$allScopes||(int)($fullScopeRow['bytes']??0)!==125
        ||strtolower((string)($fullScopeRow['hex_value']??''))!==bin2hex($allScopes))throw new RuntimeException('dialogue_scope_native_roundtrip_failed');
    $pdo->prepare('INSERT INTO manager_preparation_oauth_codes VALUES(?,?,?,?,?,NULL)')->execute([str_repeat('1',64),$allScopeFamily,'https://chatgpt.com/connector_platform_oauth_redirect',str_repeat('2',43),time()+300]);
    $pdo->prepare('INSERT INTO manager_preparation_oauth_tokens VALUES(?,?,?,?,NULL)')->execute([str_repeat('3',64),$allScopeFamily,'access',time()+3600]);
    echo "PASS native MySQL complete125-byte explicit scope set round-trips without truncation\n";
    $historyBefore=[];
    foreach($oauthTables as $table=>$key)$historyBefore[$table]=$pdo->query('SELECT * FROM '.$table.' ORDER BY '.$key)->fetchAll();
    $historyMigration=file_get_contents(dirname(__DIR__,2).'/migrations/092_monthly_reply_quality_scope.sql');
    foreach([1,2]as $attempt){
        $pdo->exec($historyMigration);
        foreach($oauthTables as $table=>$key)
            if($pdo->query('SELECT * FROM '.$table.' ORDER BY '.$key)->fetchAll()!==$historyBefore[$table])throw new RuntimeException('history_scope_changed_existing_authority');
    }
    $historyColumn=$pdo->query("SELECT CHARACTER_MAXIMUM_LENGTH,CHARACTER_SET_NAME,COLLATION_NAME,IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='manager_preparation_oauth_grants' AND COLUMN_NAME='scopes'")->fetch();
    if((int)$historyColumn['CHARACTER_MAXIMUM_LENGTH']!==160||$historyColumn['CHARACTER_SET_NAME']!=='ascii'||$historyColumn['COLLATION_NAME']!=='ascii_bin'||$historyColumn['IS_NULLABLE']!=='NO')
        throw new RuntimeException('history_scope_column_contract_failed');
    $historyScopes=implode(' ',array_values(array_filter(ManagerPreparationOAuth::SUPPORTED_SCOPES,static fn(string $scope):bool=>$scope!==ManagerPreparationOAuth::BOOKING_SCOPE)));
    if(strlen($historyScopes)!==138)throw new RuntimeException('history_scope_full_fixture_invalid');
    $historyFamily=str_repeat('4',32);
    $pdo->prepare('INSERT INTO manager_preparation_oauth_grants VALUES(?,?,?,?,?,?,?,?,NULL)')->execute([$historyFamily,$client,1,'anytour','https://app.anytoour.ru/manager/ai-mcp.php',$historyScopes,time(),time()+3600]);
    $fullScopeRead->execute([$historyFamily]);$historyRow=$fullScopeRead->fetch();
    if($historyRow['scopes']!==$historyScopes||(int)$historyRow['bytes']!==138||strtolower($historyRow['hex_value'])!==bin2hex($historyScopes))
        throw new RuntimeException('history_scope_roundtrip_failed');
    echo "PASS native MySQL092 retry preserves old authority; explicitly consented138-byte scope round-trips exactly\n";

    // A new optional read capability fits the already applied schema. Retain
    // the historical125/138 grants and their original codes/tokens byte-exact.
    $bookingBefore=[];
    foreach($oauthTables as $table=>$key)$bookingBefore[$table]=$pdo->query('SELECT * FROM '.$table.' ORDER BY '.$key)->fetchAll();
    $bookingScopes=implode(' ',ManagerPreparationOAuth::SUPPORTED_SCOPES);$bookingFamily=str_repeat('5',32);
    if(strlen($bookingScopes)!==152||strlen($bookingScopes)>160)throw new RuntimeException('booking_scope_full_fixture_invalid');
    $pdo->prepare('INSERT INTO manager_preparation_oauth_grants VALUES(?,?,?,?,?,?,?,?,NULL)')->execute([$bookingFamily,$client,1,'anytour','https://app.anytoour.ru/manager/ai-mcp.php',$bookingScopes,time(),time()+3600]);
    $fullScopeRead->execute([$bookingFamily]);$bookingRow=$fullScopeRead->fetch();
    if($bookingRow['scopes']!==$bookingScopes||(int)$bookingRow['bytes']!==152||strtolower($bookingRow['hex_value'])!==bin2hex($bookingScopes))
        throw new RuntimeException('booking_scope_native_roundtrip_failed');
    foreach($oauthTables as $table=>$key){
        $rows=$pdo->query('SELECT * FROM '.$table.' ORDER BY '.$key)->fetchAll();
        if($table==='manager_preparation_oauth_grants')$rows=array_values(array_filter($rows,static fn(array $row):bool=>$row['grant_id']!==$bookingFamily));
        if($rows!==$bookingBefore[$table])throw new RuntimeException('booking_scope_changed_old_authority');
    }
    echo "PASS native MySQL explicit152-byte booking scope round-trips without changing historical grants codes or tokens\n";

    $jobs=json_encode(array_fill(0,200,str_repeat('1',64)),JSON_THROW_ON_ERROR);
    $q=$pdo->prepare('INSERT INTO manager_preparation_events (subscription_id,admin_id,oauth_connection_id,project_key,event_name,arguments_json,callback_url,signing_secret,verified_at,expires_at,observed_jobs_json,pending_jobs_json,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    $now=gmdate('Y-m-d H:i:s');
    $q->execute(['sub_'.str_repeat('2',64),1,$family,'anytour','manager_replies.pending','{"project_key":"anytour"}','https://callback.example.com/event','whsec_'.base64_encode(str_repeat('x',32)),$now,gmdate('Y-m-d H:i:s',time()+3600),$jobs,$jobs,$now,$now]);
    if($pdo->query('SELECT LENGTH(observed_jobs_json)=LENGTH(pending_jobs_json) FROM manager_preparation_events')->fetchColumn()!=1)throw new RuntimeException('binary_roundtrip_failed');
    $pdo->exec('DELETE FROM managers WHERE id=1');
    if((int)$pdo->query('SELECT COUNT(*) FROM manager_preparation_oauth_tokens')->fetchColumn()!==0)throw new RuntimeException('grant_cascade_failed');
    if((int)$pdo->query('SELECT COUNT(*) FROM manager_preparation_oauth_codes')->fetchColumn()!==0
        ||(int)$pdo->query('SELECT COUNT(*) FROM manager_preparation_oauth_grants')->fetchColumn()!==0)throw new RuntimeException('dialogue_scope_family_cascade_failed');
    if((int)$pdo->query('SELECT COUNT(*) FROM manager_assistant_decisions')->fetchColumn()!==0)throw new RuntimeException('assistant_manager_cascade_failed');
    echo "PASS native OAuth family cascade and bounded event BLOB roundtrip\n";
}catch(Throwable $error){
    // Never print exception text, SQL, values or connection details in CI.
    $state=$error instanceof PDOException?(string)($error->errorInfo[0]??$error->getCode()):'';
    $driver=$error instanceof PDOException?(string)($error->errorInfo[1]??''):'';
    $state=preg_match('/\A[A-Z0-9]{5}\z/D',$state)===1?$state:'unknown';
    $driver=preg_match('/\A[0-9]{1,10}\z/D',$driver)===1?$driver:'unknown';
    fwrite(STDERR,"FAIL native preparation migrations sqlstate=$state driver=$driver\n");exit(1);
}finally{
    if($safe&&$pdo instanceof PDO)foreach($tables as $table)$pdo->exec('DROP TABLE IF EXISTS '.$table);
}


// Standalone runs retain the independent stream and purchase-study fixtures.
if (($argv[1] ?? '') !== '--skip-modeled-stream') {
    require __DIR__.'/modeled-conversion-stream.php';
}

// Independent archive fixture follows the existing disposable-suite cleanup.
require __DIR__.'/archive-research-read.php';

// Real budgeted bearer, dispatcher and saved-reader path in a separate disposable database.
require __DIR__.'/modeled-conversion-status-auth.php';

// Isolated read-only acquisition statistics on a new disposable database.
require __DIR__.'/modeled-conversion-acquisition.php';

// The current-dialogue reader owns an isolated fixture lifecycle and class scope.
$dialogueReadCommand=escapeshellarg(PHP_BINARY).' '.escapeshellarg(dirname(__DIR__).'/run_dialogue_review_read_regression.php').' --mysql';
passthru($dialogueReadCommand,$dialogueReadStatus);
if($dialogueReadStatus!==0)throw new RuntimeException('native_dialogue_review_read_failed');

// Real migration, concurrent binding and rollback proof uses this same required
// MySQL group after the preceding disposable fixture has released its tables.
$promiseTaskCommand=escapeshellarg(PHP_BINARY).' '.escapeshellarg(__DIR__.'/manager-promise-tasks.php');
passthru($promiseTaskCommand,$promiseTaskStatus);
if($promiseTaskStatus!==0)throw new RuntimeException('native_promise_task_failed');

// Calculation completion reuses the ordinary sender and proves native locking
// only after the existing promise fixture has cleaned its disposable schema.
$promiseCalculationCommand=escapeshellarg(PHP_BINARY).' '.escapeshellarg(__DIR__.'/manager-promise-calculations.php');
passthru($promiseCalculationCommand,$promiseCalculationStatus);
if($promiseCalculationStatus!==0)throw new RuntimeException('native_promise_calculation_failed');
