<?php
declare(strict_types=1);

require_once __DIR__.'/fixtures/channel_post_entry_fixture.php';
require_once dirname(__DIR__).'/services/Max2HotelCatalog.php';
require_once dirname(__DIR__).'/services/ManagerHandoffContextService.php';
[$pdo, $registry, $publications] = createChannelPostEntryFixture();
$pdo->exec("CREATE TABLE max2_catalog_entries (id INTEGER PRIMARY KEY,conversation_id INTEGER,customer_channel_id INTEGER,external_user_id TEXT,offer_id TEXT,created_at TEXT DEFAULT CURRENT_TIMESTAMP)");
$pdo->exec("UPDATE post_channels SET channel_id='-80492244209683' WHERE platform='max'");
$sent = []; $checks = 0;
IntegrationRegistry::useMessenger(new MaxMessengerAdapter(
    static function ($chat, string $text) use (&$sent): bool { $sent[]=compact('chat','text'); return true; },
    static function ($chat, string $text, array $buttons) use (&$sent): bool { $sent[]=compact('chat','text','buttons'); return true; },
    'system'
));
function catalogCheck(bool $valid, string $why): void {
    global $checks;
    if (!$valid) throw new RuntimeException($why);
    $checks++;
}
function catalogChat(int $user): array {
    global $pdo;
    $in=['platform'=>'max','type'=>'bot_started','entry_kind'=>'hotel_catalog','source_key'=>'max_anytour_msk1',
        'user'=>['chat_id'=>-$user,'external_user_id'=>$user]];
    catalogCheck((bool)ConversationRecorder::inbound($in),'seed');
    $q=$pdo->prepare("SELECT id FROM conversations WHERE channel='max' AND external_chat_id=?");
    $q->execute([(string)-$user]);
    $id=(int)$q->fetchColumn();
    $pdo->prepare("UPDATE conversations SET source_id=2 WHERE id=?")->execute([$id]);
    MaxSearchApi::$needContexts[-$user]=['city'=>'Казань','adults'=>2,'children'=>0,'nights'=>'9'];
    MaxSearchApi::$missingNeeds[-$user]=['country','date'];
    return [$id,$in];
}
function catalogEntry(int $id,array $in,string $offer,string $actor='system'): array {
    global $pdo;
    $pdo->prepare('INSERT INTO max2_catalog_entries (conversation_id,customer_channel_id,external_user_id,offer_id) SELECT id,customer_channel_id,?,? FROM conversations WHERE id=?')
        ->execute([(string)$in['user']['external_user_id'],$offer,$id]);
    $entry=(string)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO conversation_events (conversation_id,event_type,actor_type,payload_json) VALUES (?,'max2_catalog_entry',?,?)")
        ->execute([$id,$actor,json_encode(['catalog_entry_id'=>$entry,'offer_id'=>$offer])]);
    return $in+['catalog_entry_id'=>$entry,'catalog_offer_id'=>$offer];
}
function catalogDraftPosts(int $id,?array &$intent=null,bool $incomplete=false): array {
    global $pdo;
    require_once dirname(__DIR__).'/services/ManagerAiDraftReferenceContext.php';
    $conversation=$pdo->query("SELECT * FROM conversations WHERE id=$id")->fetch();
    $context=['conversation_id'=>$id,'as_of_message_id'=>1,'messages'=>[],'history_incomplete'=>$incomplete];
    $data=ManagerAiDraftReferenceContext::capture($pdo,$conversation,$context,SourceHotelIntentService::projection($id))->forContext($context);
    $intent=$data['hotel_request_intent'] ?? null;
    return $data['origin_posts'];
}
function catalogChoose(array $in,string $callback,string $input): bool {
    return SourceHandlingService::handle(['platform'=>'max','type'=>'callback','callback_data'=>$callback,'callback_id'=>$input,'user'=>$in['user']]);
}
[$id,$start]=catalogChat(941020);
$entry=catalogEntry($id,$start,'max_228');
catalogCheck(SourceHandlingService::handle($entry),'catalog start consumed');
catalogCheck(count($sent)===1 && str_contains($sent[0]['text'],'Carina Beach Resort') && count($sent[0]['buttons'])===2,'first verified hotel prompt with two choices');
$button=$sent[0]['buttons'][0][0]['callback_data'];
catalogCheck(SourceHandlingService::handle($entry) && count($sent)===1,'same receipt is quiet');
catalogCheck(catalogChoose($entry,$button,'choice.1') && count($sent)===2 && str_contains($sent[1]['text'],'Когда планируете отдых?'),'next missing need');
$projection=SourceHotelIntentService::projection($id);
catalogCheck($projection['status']==='catalog_hotel' && $projection['offer_id']==='max_228'
    && !isset($projection['publication_id']) && !isset($projection['token']),'confirmed catalog choice without post or token');
catalogDraftPosts($id,$intent);
catalogCheck($intent===['status'=>'catalog_hotel','source_hotel_name'=>$projection['source_hotel_name']],
    'draft reference carries only the applied catalog choice and hotel name');
catalogDraftPosts($id,$intent,true);
catalogCheck($intent===null,'partial history cannot confirm that a catalog choice is still current');
$summary=ManagerHandoffContextService::build([],[],['hotel_request_intent'=>$projection]);
catalogCheck(str_contains($summary,'Карточка отеля Carina Beach Resort') && !str_contains($summary,'публикация'),'manager summary names a card');
catalogCheck(catalogChoose($entry,$button,'choice.1') && count($sent)===2,'replay is quiet');
$repeat=catalogEntry($id,$start,'max_228');
catalogCheck(SourceHandlingService::handle($repeat) && count($sent)===3 && SourceHotelIntentService::projection($id)===$projection
    && !str_contains(end($sent)['text'],'Здравствуйте') && str_contains(end($sent)['text'],'Carina Beach Resort')
    && str_contains(end($sent)['text'],'дат'),'fresh catalog start resumes same hotel without a new greeting');
catalogCheck(SourceHandlingService::handle($repeat) && count($sent)===3,'repeat of the same return receipt stays quiet');
catalogChoose($repeat,$sent[0]['buttons'][1][0]['callback_data'],'old.change');
catalogCheck(SourceHotelIntentService::projection($id)===$projection,'reentry revokes earlier keyboard');
$chat=$start['user']['chat_id'];
$input=['platform'=>'max','type'=>'message','text'=>'На 10 января','message_id'=>'test.date','user'=>$start['user']];
catalogCheck(!SourceHandlingService::handle($input) && MaxSearchApi::getAiMissingFields($chat)===['date'],'confirmed hotel supplies intent for qualification only');
catalogCheck(MaxSearchApi::getAiMissingFields($chat,true)===['country','date'] && MaxSearchApi::$needContexts[$chat]['city']==='Казань','original trip persists');
catalogCheck(SourceHandlingService::sourcePostContext($chat)===[] && SourceHandlingService::recentDialogueContext($chat)===[],'catalog never borrows a post');
catalogCheck(is_callable([SourceHandlingService::class,'confirmedCatalogHotel'])
    && SourceHandlingService::confirmedCatalogHotel($chat)==='Carina Beach Resort',
    'Sol gets just the explicitly selected hotel name');
catalogCheck((int)$pdo->query("SELECT COUNT(*) FROM conversation_events WHERE event_type='manager_request'")->fetchColumn()===0,'no automatic queue on open');
MaxSearchApi::$missingNeeds[$chat]=['country'];
catalogCheck(SourceHandlingService::completeQualification($chat,['source_need_applied'=>true])===true,'real needs handoff');
catalogCheck($pdo->query("SELECT status FROM conversations WHERE id=$id")->fetchColumn()==='waiting_manager','queue persisted');
foreach (['waiting_manager','manager'] as $status) {
    $pdo->prepare("UPDATE conversations SET status=?,manager_id=? WHERE id=?")->execute([$status,$status==='manager'?11:null,$id]);
    $before=count($sent);
    catalogCheck(SourceHandlingService::handle(catalogEntry($id,$start,'max_516')) && count($sent)===$before,'quiet '.$status);
    catalogCheck((int)$pdo->query("SELECT COUNT(*) FROM conversation_events WHERE event_type='manager_request'")->fetchColumn()===1,'no duplicate handoff');
}
foreach (['max_228','max_516','max_877','max_1554','max_1654','max_2077','max_3726','max_3737'] as $n=>$offer) {
    [$id,$start]=catalogChat(941040+$n);
    $in=catalogEntry($id,$start,$offer);
    $before=count($sent);
    catalogCheck(SourceHandlingService::handle($in) && count($sent)===$before+1 && str_contains(end($sent)['text'],htmlspecialchars(Max2HotelCatalog::row($offer)['name'])),'verified name '.$offer);
    $other=end($sent)['buttons'][1][0]['callback_data'];
    catalogCheck(catalogChoose($in,$other,'other.'.$n) && end($sent)['text']==='Куда хотите поехать?','other keeps qualification '.$offer);
    catalogCheck(SourceHotelIntentService::projection($id)['status']==='custom_request','different hotel confirmed');
}
$reopen=catalogEntry($id,$start,$offer);
catalogCheck(SourceHandlingService::handle($reopen) && str_contains(end($sent)['text'],'«в этот отель»')
    && SourceHotelIntentService::projection($id)['status']==='custom_request','custom choice remains explicit on reopening');
$reply=['platform'=>'max','type'=>'message','text'=>'В этот отель','message_id'=>'return.text','user'=>$start['user']];
ConversationRecorder::inbound($reply);
catalogCheck(SourceHandlingService::handle($reply) && SourceHotelIntentService::projection($id)['status']==='catalog_hotel',
    'explicit return text switches back to the same hotel');
catalogChoose($in,'source_choice_manager','call.1');
catalogCheck($pdo->query("SELECT status FROM conversations WHERE id=$id")->fetchColumn()==='waiting_manager','immediate explicit handoff');
catalogCheck((int)$pdo->query('SELECT COUNT(*) FROM post_entries')->fetchColumn()===0,'no synthetic post entries');

[$id,$start]=catalogChat(941060);
$chat=$start['user']['chat_id'];
$initial=catalogEntry($id,$start,'max_228');
SourceHandlingService::handle($initial);
$original=end($sent)['buttons'][0][0]['callback_data'];
$next=catalogEntry($id,$start,'max_877');
catalogCheck(SourceHotelIntentService::current($id)===[],'fresh pointer invalidates the previous pending choice before processing');
SourceHandlingService::handle($next);
$before=count($sent);
catalogChoose($initial,$original,'wrong.1');
catalogCheck(count($sent)===$before && SourceHotelIntentService::current($id)['choice']==='pending','old button cannot confirm second card');
SourceHandlingService::handle($initial);
catalogCheck(count($sent)===$before && SourceHotelIntentService::projection($id)['offer_id']==='max_877','stale webhook cannot roll back current intent');
$reply=['platform'=>'max','type'=>'message','text'=>'В этот отель','message_id'=>'choice.text','user'=>$start['user']];
ConversationRecorder::inbound($reply);
catalogCheck(SourceHandlingService::handle($reply) && SourceHotelIntentService::projection($id)['status']==='catalog_hotel','explicit words use current intent');
$before=count($sent);
SourceHandlingService::handle(catalogEntry($id,$start,'max_516'));
catalogCheck(count($sent)===$before+1 && str_contains(end($sent)['text'],'Uni Sharm Aqua Park')
    && !str_contains(end($sent)['text'],'Здравствуйте') && SourceHotelIntentService::projection($id)['status']==='unconfirmed',
    'new offer asks for fresh confirmation without borrowing prior consent');
$select=end($sent)['buttons'][0][0]['callback_data'];
catalogCheck(catalogChoose($start,$select,'new.hotel') && SourceHotelIntentService::projection($id)['offer_id']==='max_516'
    && SourceHotelIntentService::projection($id)['status']==='catalog_hotel' && MaxSearchApi::$needContexts[$chat]['nights']==='9',
    'changing hotel explicitly keeps entered needs');

[$id,$start]=catalogChat(941061);
$chat=$start['user']['chat_id'];
$old=$registry->registerPublication('anytour','max','id9704048781_1_bot','-80492244209683','mid.old',
    ['text'=>"🏖 Side Star Resort 5★ | Турция, Сиде\nМосква, семь ночей.",'format'=>'native']);
$post=array_replace($start,['entry_kind'=>'channel_post','source_post_context'=>['platform'=>'max','source_key'=>$start['source_key'],'source_id'=>2,
    'hotel_name'=>'Side Star Resort','publication_id'=>$old['publication_id'],'version_id'=>$old['version_id']]]);
SourceHandlingService::handle($post);
$oldButton=end($sent)['buttons'][0][0]['callback_data'];
catalogCheck((bool)$registry->recordEntry($id,$old,'old-entry'),'prior post recorded');
$input['user']=$start['user'];
SourceHandlingService::handle($input);
catalogCheck((SourceHandlingService::sourcePostContext($chat)['publication_id']??null)===$old['publication_id'],'prior post fixture active');
catalogCheck(str_contains(catalogDraftPosts($id)['current']['text']??'','Side Star Resort'),'real prior post available to draft before catalog');
$fresh=catalogEntry($id,$start,'max_2077');
SourceHandlingService::handle($fresh);
$catalogButton=end($sent)['buttons'][0][0]['callback_data'];
catalogCheck($registry->managerContext($id,'anytour')===['current'=>null,'history'=>[]],'no stale post in manager read');
$draft=catalogDraftPosts($id);
catalogCheck($draft['status']==='none' && $draft['current']===null && $draft['history']===[],'no stale post or photos in draft');
catalogChoose($post,$oldButton,'post.old');
catalogCheck(SourceHotelIntentService::current($id)['choice']==='pending' && SourceHotelIntentService::projection($id)['offer_id']==='max_2077','old post button cannot win');
SourceHandlingService::handle($input);
catalogCheck(SourceHandlingService::sourcePostContext($chat)===[] && SourceHandlingService::recentDialogueContext($chat)===[],'same source still blocks historical post');
catalogCheck(is_callable([SourceHandlingService::class,'confirmedCatalogHotel'])
    && SourceHandlingService::confirmedCatalogHotel($chat)===null,'unconfirmed hotel does not enter Sol context');
SourceHandlingService::handle($post);
$newButton=end($sent)['buttons'][0][0]['callback_data'];
catalogCheck((bool)$registry->recordEntry($id,$old,'new-entry'),'new post recorded after qualification');
catalogCheck(str_contains(catalogDraftPosts($id)['current']['text']??'','Side Star Resort'),'valid later post becomes current');
catalogChoose($fresh,$catalogButton,'catalog.old');
catalogCheck(SourceHotelIntentService::current($id)['choice']==='pending' && SourceHotelIntentService::current($id)['prompted'],'new post blocks stale catalog choice');
catalogCheck(catalogChoose($post,$newButton,'post.new') && SourceHotelIntentService::projection($id)['status']==='post_hotel','genuine post still works');

foreach (['bad_user','bad_actor','bad_entry','bad_offer','bad_kind','bad_table','post_context','unknown_offer','disabled','wrong_channel'] as $n=>$case) {
    [$id,$start]=catalogChat(941070+$n);
    $entry=catalogEntry($id,$start,$case==='unknown_offer'?'max_498':'max_228',$case==='bad_actor'?'customer':'system');
    if ($case==='bad_user') $entry['user']['external_user_id']++;
    if ($case==='bad_entry') $entry['catalog_entry_id']='0'.$entry['catalog_entry_id'];
    if ($case==='bad_offer') $entry['catalog_offer_id']='max_516';
    if ($case==='bad_kind') $entry['type']='message';
    if ($case==='bad_table') $pdo->exec("UPDATE max2_catalog_entries SET offer_id='max_516' WHERE conversation_id=$id");
    if ($case==='post_context') $entry['source_post_context']=$post['source_post_context'];
    if ($case==='disabled') $pdo->exec("UPDATE post_channels SET is_enabled=0 WHERE platform='max'");
    if ($case==='wrong_channel') $pdo->exec("UPDATE post_channels SET channel_id='-80492244209684' WHERE platform='max'");
    $before=count($sent);
    SourceHandlingService::handle($entry);
    catalogCheck(count($sent)===$before && SourceHotelIntentService::current($id)===[] && $pdo->query("SELECT status FROM conversations WHERE id=$id")->fetchColumn()==='ai','refuse '.$case);
    $pdo->exec("UPDATE post_channels SET is_enabled=1,channel_id='-80492244209683' WHERE platform='max'");
}
[$id,$start]=catalogChat(941090);
$chat=$start['user']['chat_id'];
SourceHandlingService::handle(catalogEntry($id,$start,'max_228'));
$other=end($sent)['buttons'][1][0]['callback_data'];
catalogChoose($start,$other,'change.hotel');
SourceHandlingService::handle(['platform'=>'max','type'=>'message','user'=>$start['user'],'text'=>'Бали','message_id'=>'resort.1']);
catalogCheck(SourceHandlingService::wantsAnotherHotel($chat) && !SourceHandlingService::wantsAnotherHotel($chat-1),'standalone resort follows custom request only in the same conversation');
catalogCheck(SourceHandlingService::sourcePostContext($chat)===[],'custom request still exposes no post');
$pdo->exec("UPDATE conversations SET status='manager',manager_id=11 WHERE id=$id");
catalogCheck(!SourceHandlingService::wantsAnotherHotel($chat),'new owner blocks earlier resort flow');
echo "Catalog qualification checks passed $checks\n";
