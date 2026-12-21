<?php
declare(strict_types=1);

require_once dirname(__DIR__,2).'/services/ManagerGhostReviewSource.php';

if(!function_exists('ghostReviewSourceFixture')){
    /** Prepared worker, real input receipt and native project scope. Both providers are synthetic. */
    function ghostReviewSourceFixture(string $case='sol'): array
    {
        $channel=$case==='max'?'max':'telegram';
        $pdo=preparedReplyFixture($channel);
        $pdo->mutate("ALTER TABLE conversation_sources ADD COLUMN project_id INTEGER;
            ALTER TABLE conversation_sources ADD COLUMN channel VARCHAR(32)");
        $now=ManagerGhostTriggerLatency::now();
        $meta=ManagerAutomaticDraftDispatch::stampWebhookMessage(['type'=>'message','_ghost_quiet_ms'=>0],$now-1,$now-2);
        $text=$case==='local'?'Что значит HB?':'Какая страховка нужна для поездки с ребёнком 8 лет?';
        $pdo->mutate('UPDATE messages SET text='.$pdo->quote($text).',metadata_json='.$pdo->quote(json_encode($meta,JSON_THROW_ON_ERROR)).' WHERE id=2');
        $job=ManagerAutomaticDraftService::request(101,2);
        $sol=static fn()=>$case==='fallback'?['_error'=>'provider_timeout']:
            ['draft'=>'Какой вид страховки вас интересует?','next_action'=>'clarify'];
        $backup=static fn()=>['draft'=>'Что нужно включить в страховку?','next_action'=>'clarify','rationale'=>'Неизвестны условия.'];
        if(!is_string($job)||ManagerAutomaticDraftService::run($job,true,$sol,$backup)['state']!=='ready')
            throw new RuntimeException('ghost_review_fixture');
        preparedReplyPortraitSchema($pdo);
        $pdo->mutate("INSERT INTO customer_channels VALUES(41,10,'anytour','$channel','PRIVATE');
            UPDATE conversations SET customer_channel_id=41 WHERE id=101");
        return [$pdo,$job];
    }
}

(static function():void {
    [$pdo,$job]=ghostReviewSourceFixture();
    $writes=$pdo->cacheWrites;
    $read=static fn()=>ManagerGhostReviewSource::read($pdo,$job);
    $view=$read();
    preparedReplyCheck('blind review accepts an unseen Sol Ghost and only the bounded projection',
        $view!==null&&array_keys($view)===['revision','ghost_id','draft','messages','incomplete','post']
        &&$view['ghost_id']===$pdo->query('SELECT ghost_id FROM manager_prepared_replies')->fetchColumn()
        &&$view['draft']==='Какой вид страховки вас интересует?'&&$view['post']===null&&!$view['incomplete']
        &&$view['messages']===[['role'=>'manager','text'=>'Здравствуйте!'],
            ['role'=>'customer','text'=>'Какая страховка нужна для поездки с ребёнком 8 лет?']]
        &&$writes===$pdo->cacheWrites&&$pdo->sourceWriteAttempts===0);
    $pdo->mutate("UPDATE messages SET text='EDIT' WHERE id=2;
        INSERT INTO messages(id,conversation_id,direction,sender_type,text,channel) VALUES(3,101,'outbound','manager','FUTURE','telegram');
        INSERT INTO conversation_events(id,conversation_id,event_type,actor_type,payload_json)
            VALUES(1,101,'manager_ghost_shown','manager','{}');
        UPDATE manager_ghost_modes SET requested_tier='fast'");
    preparedReplyCheck('fast tier, later edits, display and send cannot replace the original answer or input',$read()===$view);

    // Every change is isolated, so each rejection exercises its own precondition.
    foreach([
        'APP receipt'=>'UPDATE manager_prepared_reply_inputs SET admin_id=2',
        'APP connection'=>"UPDATE manager_prepared_reply_inputs SET connection_id='".str_repeat('1',32)."'",
        'linked receipt'=>'DELETE FROM manager_prepared_reply_input_links',
        'ghost revision'=>"UPDATE manager_prepared_replies SET ghost_id='".str_repeat('a',64)."'",
        'input integrity'=>"UPDATE manager_prepared_reply_inputs SET packet_sha256='".str_repeat('b',64)."'",
        'proposal integrity'=>"UPDATE manager_prepared_replies SET proposal_json='{}'",
        'instruction binding'=>"UPDATE manager_prepared_replies SET instruction_revision='".str_repeat('c',64)."'",
        'fallback with conflicting APP receipt'=>"UPDATE manager_ghost_modes SET result_kind='fallback'",
        'non-test scope'=>'UPDATE conversations SET is_test=1',
        'active project'=>'UPDATE projects SET is_active=0 WHERE id=1',
        'native identity'=>'UPDATE customer_channels SET customer_id=99',
        'retained messages'=>'DELETE FROM messages WHERE id=1',
    ] as $case=>$sql){
        $pdo->beginTransaction();
        try{
            $pdo->mutate($sql);
            preparedReplyCheck('blind review requires '.$case,$read()===null);
        }finally{$pdo->rollBack();}
    }
    $packet=json_decode($pdo->query('SELECT packet_json FROM manager_prepared_reply_inputs')->fetchColumn(),true,64,JSON_THROW_ON_ERROR);
    $context=&$packet['packet']['context'];
    $context['messages'][0]['text']='Мой телефон +7 999 555 44 33';
    $context['media_unread']=true;
    $context['origin_posts']['current']=['title'=>'Публикация','text'=>'Маршрут https://private.example.test/PRIVATE'];
    $encoded=json_encode($packet,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    $pdo->prepare('UPDATE manager_prepared_reply_inputs SET packet_json=?,packet_sha256=?')->execute([$encoded,hash('sha256',$encoded)]);
    $masked=$read();
    preparedReplyCheck('private details are masked, missing media is explicit and the revision follows the new input',
        $masked!==null&&$masked['incomplete']&&$masked['revision']!==$view['revision']
        &&$masked['messages'][0]['text']==='Мой телефон [телефон скрыт]'
        &&$masked['post']==="Публикация\nМаршрут [ссылка не прочитана]"&&!str_contains(json_encode($masked),'PRIVATE'));
    $context['messages'][0]['event_type']='callback';
    $context['messages'][0]['sender_type']='customer';
    foreach(['Нажата кнопка: child_2'=>'Нажата кнопка «2 ребёнка»','PRIVATE_TOKEN'=>'Клиент нажал кнопку'] as $raw=>$label){
        $context['messages'][0]['text']=$raw;
        $encoded=json_encode($packet,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
        $pdo->prepare('UPDATE manager_prepared_reply_inputs SET packet_json=?,packet_sha256=?')->execute([$encoded,hash('sha256',$encoded)]);
        $click=$read();
        preparedReplyCheck('blind review keeps the button choice without the callback token',
            $click['messages'][0]===['role'=>'customer','text'=>$label]&&!str_contains(json_encode($click),$raw));
    }
    foreach(['local','fallback','max'] as $case){
        [$pdo,$job]=ghostReviewSourceFixture($case);
        $source=ManagerGhostReviewSource::read($pdo,$job);
        preparedReplyCheck('blind review eligibility '.$case,($source!==null)===($case==='max'));
    }
})();
