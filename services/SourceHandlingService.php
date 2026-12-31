<?php
require_once __DIR__ . '/ConversationDb.php';
require_once __DIR__ . '/ConversationRecorder.php';
require_once __DIR__ . '/IntegrationRegistry.php';
require_once __DIR__ . '/ManagerHandoffDispatchService.php';
require_once __DIR__ . '/SourceHotelIntentService.php';

/**
 * Applies the configured conversation start policy for a concrete source.
 * This layer deliberately does not emit Metrika goals and does not alter
 * manager availability, shifts, priority bonuses or routing rules.
 */
class SourceHandlingService
{
    public const AI='ai';
    public const MANAGER='manager';
    public const ASK='ask';
    private const CHOICE_MANAGER='source_choice_manager';
    private const CHOICE_AI='source_choice_ai';
    private const QUALIFICATION_REASON='source_needs_first';
    private static ?array $qualificationTurn=null;
    private static ?array $postContextTurn=null;

    public static function handle(array $incoming): bool
    {
        // Only the current authenticated input may finish its own qualification.
        // This is request-local context; the existing choice event owns persistence.
        self::$qualificationTurn=null;
        self::$postContextTurn=null;
        try {
            if(!ConversationDb::isConfigured())return false;
            $platform=strtolower(trim((string)($incoming['platform']??'')));
            $chatId=$incoming['user']['chat_id']??0;
            $type=(string)($incoming['type']??'');
            if($platform===''||!$chatId)return false;
            $maxStart=$platform==='max'&&$type==='bot_started';
            $postStart=$platform==='telegram'&&$type==='message'
                &&($incoming['entry_kind']??'')==='channel_post'
                &&preg_match('~\A/start(?:@[A-Za-z0-9_]+)?\s+p_[A-Za-z0-9_-]{1,62}\s*\z~u',trim((string)($incoming['text']??'')));
            $explicitStart=$maxStart||$postStart;

            if ($type==='callback' && preg_match('/\Ahotel_intent_(trip|window):([a-f0-9]{32})\z/D',
                (string)($incoming['callback_data'] ?? ''), $parts)) {
                require_once __DIR__.'/InteractionGuard.php';
                return InteractionGuard::synchronized((int)$chatId, 'hotel_dates',
                    static fn()=>self::applyPeriodButton($incoming, $platform, $chatId, $parts[1], $parts[2]));
            }
            $row=self::conversation($platform,$chatId);
            if(!$row)return false;
            $mode=(string)($row['handling_mode']??self::AI);
            if(!in_array($mode,[self::AI,self::MANAGER,self::ASK],true)||$mode===self::AI)return false;

            $callback=$type==='callback'?(string)($incoming['callback_data']??''):'';
            if(in_array($callback,['back_check','tours_checked'],true)){
                if($row['status']==='manager'||(int)($row['manager_id']??0)>0)return false;
                self::recordChoice($platform,$chatId,self::AI,'handoff_back',['source_id'=>(int)($row['source_id']??0)]);
                return false;
            }

            // Existing dispatcher ownership must still receive replies and contacts.
            // Keep Back above this check so its saved self-service choice is restored.
            if(in_array($platform,['max','telegram'],true)&&!$explicitStart&&in_array((string)$row['status'],['manager','waiting_manager'],true))return false;

            $savedChoice=self::latestChoiceData((int)$row['id']);
            $choice=$savedChoice['choice']??null;

            // A configured publication source identifies the bounded hotel/feed
            // entry policy. Other manager/ask sources keep their existing route.
            $catalog=($incoming['entry_kind']??'')==='hotel_catalog';
            $sourceQualifies=self::qualificationSource($row,$platform);
            if($catalog&&(!$maxStart||!$sourceQualifies||($incoming['source_key']??'')!==$row['source_key']))return true;
            if($catalog&&!empty($incoming['catalog_repeat'])&&!self::isQualificationChoice($savedChoice,$row))return true;
            if($sourceQualifies){
                if((int)($row['manager_id']??0)>0||in_array((string)$row['status'],['manager','waiting_manager'],true)){
                    return $explicitStart;
                }
                if($catalog){
                    $intent=SourceHotelIntentService::beginCatalog((int)$row['id'],$incoming);
                    if(!$intent||(empty($intent['entry_return'])&&($intent['choice']!=='pending'||$intent['prompted'])))return true;
                    if(!self::isQualificationChoice($savedChoice,$row)){
                        self::recordChoice($platform,$chatId,self::AI,self::QUALIFICATION_REASON,['source_id'=>(int)$row['source_id']]);
                    }
                    self::presentHotelStart($chatId,$platform,$row,$intent,'bot_started');
                    return true;
                }
                $sourceStart=$explicitStart||($type==='message'
                    &&(string)($incoming['source_key']??'')===(string)$row['source_key']
                    &&preg_match('~\A/start(?:@[A-Za-z0-9_]+)?(?:\s+\S+)?\s*\z~u',trim((string)($incoming['text']??''))));
                $qualifying=self::isQualificationChoice($savedChoice,$row);
                // Old handoff-back receipts have no source_id. They may restore
                // their own runtime boundary, but cannot import historical posts.
                if(!$sourceStart&&$type==='message'&&(string)$row['status']==='ai'
                    &&$choice===self::AI&&($savedChoice['reason']??'')==='handoff_back'){
                    require_once __DIR__.'/DialogueView.php';
                    DialogueView::prepareSourceTrip($chatId);
                }
                // Returning to self-service keeps the same publication available
                // as context without qualifying for another automatic handoff.
                if(!$sourceStart&&(string)$row['status']==='ai'&&$choice===self::AI&&($savedChoice['reason']??'')==='handoff_back'
                    &&(int)($savedChoice['source_id']??0)===(int)$row['source_id']){
                    self::$postContextTurn=[
                        'incoming'=>$incoming,'conversation_id'=>(int)$row['id'],
                        'project_key'=>ProjectConfig::projectId(),'source_id'=>(int)$row['source_id'],
                    ];
                }
                // Free-text manager intent keeps its canonical V2 interpretation;
                // this exact button is an explicit choice and needs no questions.
                if($callback===self::CHOICE_MANAGER){
                    if(self::handoff($incoming,$platform,$chatId,'customer_choice',false)){
                        self::recordChoice($platform,$chatId,self::MANAGER,'customer_choice');
                    }
                    return true;
                }
                if($callback===self::CHOICE_AI&&($qualifying||$mode===self::ASK)){
                    self::recordChoice($platform,$chatId,self::AI,'customer_choice');
                    self::sendSelfServiceStart($chatId);
                    return true;
                }
                if($type==='callback'&&str_starts_with($callback,'hotel_intent_')){
                    if(!$qualifying)return true;
                    $selection=SourceHotelIntentService::callback($callback);
                    $selected=$selection?SourceHotelIntentService::choose((int)$row['id'],$selection,
                        (string)($incoming['callback_id']??$incoming['message_id']??'')):[];
                    if($selected)self::continueHotelChoice($incoming,$row,$selected);
                    return true;
                }
                if($sourceStart||$qualifying||$choice===null){
                    if(!$qualifying){
                        self::recordChoice($platform,$chatId,self::AI,self::QUALIFICATION_REASON,['source_id'=>(int)$row['source_id']]);
                    }
                    if($sourceStart){
                        $trigger=$maxStart?'bot_started':'start';
                        // Reentry keeps current needs and does not manufacture a
                        // tourist message or complete an older trip by itself.
                        $postContext=self::greetingContext($incoming,$row,$platform);
                        if(!empty($postContext['hotel_name'])){
                            $intent=SourceHotelIntentService::begin((int)$row['id'],$postContext);
                            if(!$intent)$intent=SourceHotelIntentService::current((int)$row['id']);
                            if(!$intent){
                                $fresh=self::conversation($platform,$chatId);
                                if($fresh&&(string)$fresh['status']==='ai'&&(int)($fresh['manager_id']??0)===0){
                                    require_once __DIR__.'/DialogueView.php';
                                    DialogueView::sourceQualificationStart($chatId,['country'],true,'',[],$trigger);
                                }
                                return true;
                            }
                            if($intent['schema']!==1||$intent['publication_id']!==(int)$postContext['publication_id']
                                ||$intent['version_id']!==(int)$postContext['version_id'])return true;
                            if(!empty($intent['entry_return'])||($intent['choice']==='pending'&&!$intent['prompted'])){
                                self::presentHotelStart($chatId,$platform,$row,$intent,$trigger);
                            }
                            return true;
                        }
                        $visit=!empty($postContext['native_start'])||($maxStart&&($incoming['entry_kind']??'')==='paid_source');
                        if($visit)SourceHotelIntentService::clearForStart($platform,$chatId);
                        $differentPost=!empty($postContext['publication_id'])
                            &&(int)$postContext['publication_id']!==(int)($savedChoice['publication_id']??0);
                        $reopen=$visit&&$qualifying&&!empty($savedChoice['prompted']);
                        if($reopen||!$qualifying||empty($savedChoice['prompted'])||$differentPost){
                            require_once __DIR__.'/DialogueView.php';
                            if(DialogueView::sourceQualificationStart($chatId,self::missing($chatId),!$reopen,(string)($postContext['hotel_name']??''),[],$trigger)){
                                self::recordChoice($platform,$chatId,self::AI,self::QUALIFICATION_REASON,
                                    ['source_id'=>(int)$row['source_id'],'prompted'=>true,'publication_id'=>(int)($postContext['publication_id']??0)]);
                            }
                        }
                        return true;
                    }
                    if($type==='message'&&(string)$row['status']==='ai'){
                        require_once __DIR__.'/DialogueView.php';
                        DialogueView::prepareSourceTrip($chatId);
                    }
                    self::$qualificationTurn=[
                        'incoming'=>$incoming,'conversation_id'=>(int)$row['id'],
                        'project_key'=>ProjectConfig::projectId(),'source_id'=>(int)$row['source_id'],
                        'before'=>self::needContext($chatId),
                    ];
                    self::$postContextTurn=self::$qualificationTurn;
                    if($type==='message'&&($incoming['linked_message']['type']??'')!=='forward'){
                        $selected=SourceHotelIntentService::fromText((int)$row['id'],(string)($incoming['text']??''),
                            (string)($incoming['message_id']??''));
                        if($selected&&SourceHotelIntentService::choiceOnly((string)($incoming['text']??''))){
                            self::continueHotelChoice($incoming,$row,$selected);
                            return true;
                        }
                    }
                    // A first real message may arrive without a separate start.
                    // It must reach the canonical collector rather than be lost
                    // behind an introductory question or an old check surface.
                    if(!$qualifying&&$type==='message'&&class_exists('MaxSearchApi')){
                        MaxSearchApi::setStatus($chatId,MaxSearchApi::$statusAi);
                    }
                    return false;
                }
            }
            // A new explicit MAX source entry must not inherit an obsolete AI choice.
            if($choice===self::AI&&!$explicitStart)return false;
            if($choice===self::MANAGER){
                // A fresh explicit manager entry is a new request even if an older
                // attempt failed before recording its presentation outcome.
                if((string)$row['status']==='ai'
                    &&(($explicitStart&&$mode===self::MANAGER)||$callback===self::CHOICE_MANAGER)){
                    self::handoff($incoming,$platform,$chatId,'source_policy');
                    return true;
                }
                if($platform==='max'&&!$maxStart){
                    if($type==='contact'||$callback==='phone_manual')return false;
                    if($type==='message'&&class_exists('MaxSearchApi')&&isset(MaxSearchApi::$statusPhone)
                        &&method_exists('MaxSearchApi','getCurentStatus')
                        &&MaxSearchApi::getCurentStatus($chatId)==MaxSearchApi::$statusPhone)return false;
                }
                return true;
            }

            if($mode===self::ASK){
                if($callback===self::CHOICE_AI){
                    self::recordChoice($platform,$chatId,self::AI,'customer_choice');
                    self::sendSelfServiceStart($chatId);
                    return true;
                }
                if($callback===self::CHOICE_MANAGER){
                    self::recordChoice($platform,$chatId,self::MANAGER,'customer_choice');
                    self::handoff($incoming,$platform,$chatId,'source_choice');
                    return true;
                }
                if(self::wasPrompted((int)$row['id']))return true;
                if($type!=='message'&&$type!=='contact'&&!$maxStart)return false;
                if(self::sendChoicePrompt($chatId)){
                    ConversationRecorder::eventByChat($platform,$chatId,'source_handling_prompted',['mode'=>self::ASK],'system');
                    return true;
                }
                return false;
            }

            if($mode===self::MANAGER){
                if($type==='callback')return false;
                self::recordChoice($platform,$chatId,self::MANAGER,'source_policy');
                self::handoff($incoming,$platform,$chatId,'source_policy');
                return true;
            }
            return false;
        }catch(Throwable $e){
            return false;
        }
    }

    private static function presentHotelStart($chatId,string $platform,array $row,array $intent,string $trigger): void
    {
        require_once __DIR__.'/DialogueView.php';
        $returning=!empty($intent['entry_return']);
        $missing=self::missing($chatId);
        if($returning&&$intent['choice']==='same'){
            $intent['saved_needs']=self::needContext($chatId);
            $missing=array_values(array_diff($missing,['country']));
            if(in_array('date',$missing,true)){
                require_once __DIR__.'/PendingMonthStore.php';
                $missing=self::afterDepartureChoice($missing,PendingMonthStore::get($chatId)['departure_choice']??null);
            }
        }
        if(!DialogueView::sourceQualificationStart($chatId,$missing,!$returning,$intent['hotel_name'],$intent,$trigger)
            ||$intent['choice']!=='pending')return;
        SourceHotelIntentService::prompted((int)$row['id'],$intent['token']);
        if(!empty($intent['catalog_repeat']))return;
        $entry=$intent['schema']===2?['catalog_entry_id'=>$intent['catalog_entry_id']]:['publication_id'=>$intent['publication_id']];
        self::recordChoice($platform,$chatId,self::AI,self::QUALIFICATION_REASON,
            ['source_id'=>(int)$row['source_id'],'prompted'=>true]+$entry);
    }

    private static function continueHotelChoice(array $incoming,array $row,array $selected): void
    {
        $chatId=$incoming['user']['chat_id'];
        require_once __DIR__.'/DialogueView.php';
        if(!empty($selected['changed_hotel'])){
            require_once __DIR__.'/DestinationResolver.php';
            DestinationResolver::clearRejectedHotel($chatId,$selected['hotel_name']);
        }
        self::$qualificationTurn=['incoming'=>$incoming,'conversation_id'=>(int)$row['id'],
            'project_key'=>ProjectConfig::projectId(),'source_id'=>(int)$row['source_id'],
            'before'=>self::needContext($chatId),'hotel_choice_applied'=>true];
        self::$postContextTurn=self::$qualificationTurn;
        $missing=self::missing($chatId);
        if(!empty($selected['needs_progressed'])&&$missing===[]){
            require_once __DIR__.'/NeedProgressionService.php';
            NeedProgressionService::advance($chatId,['source_need_applied'=>true]);
            return;
        }
        // An entry choice alone cannot adopt all dates/party from a previous trip.
        if($missing===[])$missing=['date'];
        DialogueView::sourceQualificationStart($chatId,$missing,false,
            $selected['choice']==='same'?$selected['hotel_name']:'',$selected);
    }

    private static function handoff(array $incoming,string $platform,$chatId,string $reason,bool $sourceEntry=true): bool
    {
        $user=(array)($incoming['user']??[]);
        $name=trim(trim((string)($user['first_name']??'')).' '.trim((string)($user['last_name']??'')));
        if($name==='')$name=trim((string)($user['username']??''));
        $handoff=ManagerHandoffDispatchService::dispatch($chatId,$platform,$name,false,null,$sourceEntry,
            null,$reason==='source_needs_complete');
        ConversationRecorder::eventByChat($platform,$chatId,'manager_request',[
            'source'=>$reason,
            'manager_available'=>$handoff['manager_available'],
            'within_working_hours'=>$handoff['within_working_hours'],
        ],'system');
        return (bool)ManagerHandoffDispatchService::applyQueueDecision($handoff,$platform,$chatId,[
            'source'=>$reason,
            'manager_available'=>$handoff['manager_available'],
            'within_working_hours'=>$handoff['within_working_hours'],
        ]);
    }

    public static function qualifyingTurn($chatId): bool
    {
        return self::$qualificationTurn!==null
            &&(string)(self::$qualificationTurn['incoming']['user']['chat_id']??'')===(string)$chatId
            &&self::$qualificationTurn['project_key']===ProjectConfig::projectId();
    }

    /**
     * An earlier hotel-qualification turn must not ask about children after a
     * later, separately recorded native customer answer is already in the queue.
     * This is read-only: the newer turn still owns parsing, application and
     * handoff. Unmatched/ambiguous inputs and DB failures retain normal prompts.
     */
    public static function newerQueuedChildAnswer($chatId): bool
    {
        if (!self::qualifyingTurn($chatId)) return false;
        $turn = self::$qualificationTurn;
        $incoming = (array)$turn['incoming'];
        $platform = (string)($incoming['platform'] ?? '');
        $externalId = trim((string)($incoming['message_id'] ?? ''));
        if (($incoming['type'] ?? '') !== 'message' || $externalId === ''
            || !in_array($platform, ['max', 'telegram'], true)) return false;
        $conversationId = (int)($turn['conversation_id'] ?? 0);
        if ($conversationId < 1) return false;
        try {
            $pdo = ConversationDb::connection();
            $q = $pdo->prepare("SELECT id,text FROM messages WHERE conversation_id=? AND channel=? AND direction='inbound' AND sender_type='customer' AND external_message_id=? ORDER BY id DESC LIMIT 2");
            $q->execute([$conversationId, $platform, $externalId]);
            $rows = $q->fetchAll(PDO::FETCH_ASSOC);
            if (count($rows) !== 1 || (string)$rows[0]['text'] !== (string)($incoming['text'] ?? '')) return false;

            $q = $pdo->prepare("SELECT text,metadata_json FROM messages WHERE conversation_id=? AND channel=? AND direction='inbound' AND sender_type='customer' AND id>? ORDER BY id ASC LIMIT 3");
            $q->execute([$conversationId, $platform, (int)$rows[0]['id']]);
            require_once __DIR__ . '/NeedValueResolver.php';
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $newer) {
                $text = trim((string)$newer['text']);
                if ($text === '' || strlen($text) > 160) continue;
                $metadata = json_decode((string)$newer['metadata_json'], true);
                if (!is_array($metadata) || ($metadata['type'] ?? '') !== 'message') continue;
                if (!empty(NeedValueResolver::resolve('children', $text)['recognized'])) return true;
            }
        } catch (Throwable $ignored) {
            // Missing or uncertain proof never hides an ordinary question.
        }
        return false;
    }

    private static function afterDepartureChoice(array $missing,?array $dates): array
    {
        require_once __DIR__.'/NativeDateService.php';
        if ($dates && in_array($dates['kind'], ['window','either','trip'], true)
            && NativeDateService::isTodayOrFuture($dates['from']) && NativeDateService::isTodayOrFuture($dates['to'])) {
            return array_values(array_diff($missing, ['date']));
        }
        return $missing;
    }

    /** An old button is consumed here, including after handoff. Never notify the queue for a replay. */
    private static function applyPeriodButton(array $incoming, string $platform, $chatId, string $kind, string $key): bool
    {
        $row = self::conversation($platform, $chatId);
        if (!$row || $row['status'] !== 'ai' || (int)($row['manager_id'] ?? 0) > 0
            || !self::qualificationSource($row,$platform)
            || !self::isQualificationChoice(self::latestChoiceData((int)$row['id']),$row)) return true;

        require_once __DIR__.'/AiDateContextService.php';
        require_once __DIR__.'/NeedProgressionService.php';
        $period = PendingMonthStore::get($chatId)['departure_choice'] ?? [];
        $intent = SourceHotelIntentService::current((int)$row['id']);
        if (!$intent || $intent['source_id'] !== (int)$row['source_id']
            || !hash_equals(SourceHotelIntentService::periodKey($intent, $period), $key)) return true;

        $before = self::needContext($chatId);
        $label = $kind === 'trip' ? 'Даты поездки' : 'Любой вылет';
        $result = AiDateContextService::applyDepartureChoice($chatId, $label, '', 'date');
        if (!$result || !empty($result['invalid']) || !empty($result['ask'])
            || (PendingMonthStore::get($chatId)['departure_choice']['kind'] ?? '') !== $kind) {
            MissingFieldQuestionService::send($chatId,'date',['invalid_period'=>true]);
            return true;
        }
        self::$qualificationTurn = ['incoming'=>$incoming,'conversation_id'=>(int)$row['id'],
            'project_key'=>ProjectConfig::projectId(),'source_id'=>(int)$row['source_id'],
            'before'=>$before,'date_choice_applied'=>true];
        NeedProgressionService::advance($chatId,['source_need_applied'=>true]);
        return true;
    }

    public static function dateChoiceKey($chatId, array $period): string
    {
        if (!self::qualifyingTurn($chatId)) return '';
        $intent = SourceHotelIntentService::current(self::$qualificationTurn['conversation_id']);
        return $intent && $intent['source_id'] === self::$qualificationTurn['source_id']
            ? SourceHotelIntentService::periodKey($intent, $period) : '';
    }

    /** A confirmed hotel or departure window can qualify a handoff, never a search ID or date. */
    public static function qualificationMissingFields($chatId,array $missing): array
    {
        if(!self::qualifyingTurn($chatId))return $missing;
        $dates = in_array('date', $missing, true) && class_exists('PendingMonthStore', false)
            ? PendingMonthStore::get($chatId)['departure_choice'] ?? null : null;
        if(!$dates&&!in_array('country',$missing,true))return $missing;
        try{
            $turn=self::$qualificationTurn;
            $incoming=$turn['incoming'];
            if(($incoming['type']??'')!=='message'&&empty($turn['hotel_choice_applied'])&&empty($turn['date_choice_applied']))return $missing;
            $platform=(string)($incoming['platform']??'');
            $row=self::conversation($platform,$chatId);
            if(!$row||(int)$row['id']!==$turn['conversation_id']||(string)$row['status']!=='ai'
                ||(int)($row['manager_id']??0)!==0||(int)$row['source_id']!==$turn['source_id']
                ||!self::qualificationSource($row,$platform)
                ||!self::isQualificationChoice(self::latestChoiceData((int)$row['id']),$row))return $missing;
            $missing=self::afterDepartureChoice($missing,$dates);
            if (!in_array('country', $missing, true)) return $missing;
            $intent=SourceHotelIntentService::current((int)$row['id']);
            if(($intent['choice']??'')!=='same'||(int)($intent['source_id']??0)!==(int)$row['source_id'])return $missing;
            return array_values(array_diff($missing,['country']));
        }catch(Throwable $ignored){return $missing;}
    }

    /** Preserve entered needs, then resolve the outstanding hotel choice before another question. */
    public static function askHotelIntentIfPending($chatId,array $questionOptions=[]): bool
    {
        if(!self::qualifyingTurn($chatId))return false;
        $turn=self::$qualificationTurn;
        $row=self::conversation((string)$turn['incoming']['platform'],$chatId);
        if(!$row||(int)$row['id']!==$turn['conversation_id']||(int)($row['manager_id']??0)>0
            ||(string)$row['status']!=='ai')return false;
        $progress=array_key_exists('source_need_applied',$questionOptions)
            ?!empty($questionOptions['source_need_applied'])
            :self::qualificationNeedsChanged($chatId);
        if($progress){
            SourceHotelIntentService::needsProgressed((int)$row['id']);
        }
        $intent=SourceHotelIntentService::current((int)$row['id']);
        if(!$intent||$intent['choice']!=='pending')return false;
        if(empty(self::$qualificationTurn['hotel_prompt_sent'])){
            self::$qualificationTurn['hotel_prompt_sent']=true;
            require_once __DIR__.'/DialogueView.php';
            DialogueView::sourceQualificationStart($chatId,self::missing($chatId),false,$intent['hotel_name'],$intent);
        }
        return true;
    }

    /** Used before model defaults: only already persisted essential needs count. */
    public static function qualificationNeedsChanged($chatId): bool
    {
        if(!self::qualifyingTurn($chatId))return false;
        $core=array_fill_keys(['city','country','adults','children','child_ages','nights','date'],true);
        return array_intersect_key(self::needContext($chatId),$core)!==array_intersect_key(self::$qualificationTurn['before'],$core);
    }

    /** null: ordinary flow; false: qualification still needs a substantive turn. */
    public static function completeQualification($chatId,array $questionOptions=[]): ?bool
    {
        if(!self::qualifyingTurn($chatId))return null;
        $turn=self::$qualificationTurn;
        $incoming=$turn['incoming'];
        $hotelChoiceApplied=!empty($turn['hotel_choice_applied'])&&($incoming['type']??'')==='callback';
        if(!$hotelChoiceApplied&&empty($turn['date_choice_applied'])&&(($incoming['type']??'')!=='message'||trim((string)($incoming['text']??''))===''
            ||preg_match('~\A/start(?:\s|@|\z)~u',trim((string)($incoming['text']??'')))))return false;
        $platform=(string)$incoming['platform'];
        try{
            $row=self::conversation($platform,$chatId);
            if(!$row||(int)$row['id']!==$turn['conversation_id'])return null;
            if((int)($row['manager_id']??0)>0||in_array((string)$row['status'],['manager','waiting_manager'],true))return true;
            if(!self::qualificationSource($row,$platform)
                ||!self::isQualificationChoice(self::latestChoiceData((int)$row['id']),$row))return null;
            if(self::missing($chatId)!==[])return false;
            // Merely opening a source or saying hello cannot adopt a previous
            // complete trip. Successful canonical writes or changed needs are
            // the evidence that this real turn progressed the current request.
            $progress=array_key_exists('source_need_applied',$questionOptions)
                ?!empty($questionOptions['source_need_applied'])
                :self::qualificationNeedsChanged($chatId);
            $intent=SourceHotelIntentService::current((int)$row['id']);
            if(!$progress&&$intent&&$intent['choice']!=='pending'&&!empty($intent['needs_progressed'])){
                $progress=$hotelChoiceApplied||((string)($intent['input_id']??'')!==''
                    &&(string)$intent['input_id']===(string)($incoming['message_id']??''));
            }
            if(!$progress)return false;
            if(!self::handoff($incoming,$platform,$chatId,'source_needs_complete',false))return false;
            self::recordChoice($platform,$chatId,self::MANAGER,'source_needs_complete');
            return true;
        }catch(Throwable $ignored){return false;}
    }

    /** Bounded immutable post text for this current source, never a live offer. */
    public static function sourcePostContext($chatId): array
    {
        return self::sourceContext($chatId,false);
    }

    /** A mini-app selection identifies a hotel, never a post, an offer or its current terms. */
    public static function confirmedCatalogHotel($chatId): ?string
    {
        if (!self::qualifyingTurn($chatId)) return null;
        $intent = self::sourceContext($chatId, true)['hotel_request_intent'] ?? [];
        if (($intent['entry_kind'] ?? '') !== 'hotel_catalog'
            || ($intent['status'] ?? '') !== 'catalog_hotel') return null;
        $name = trim((string)($intent['source_hotel_name'] ?? ''));
        return $name !== '' && strlen($name) <= 480 ? $name : null;
    }

    /** The resort answer belongs to the explicit alternative, not to the advert. */
    public static function wantsAnotherHotel($chatId): bool
    {
        return self::qualifyingTurn($chatId)
            && (self::sourceContext($chatId,true)['hotel_request_intent']['status']??'')==='custom_request';
    }

    private static function sourceContext($chatId,bool $includeCatalogChoice): array
    {
        if(self::$postContextTurn===null
            ||(string)(self::$postContextTurn['incoming']['user']['chat_id']??'')!==(string)$chatId
            ||self::$postContextTurn['project_key']!==ProjectConfig::projectId())return [];
        try{
            require_once __DIR__.'/ChannelPostEntryService.php';
            $platform=(string)self::$postContextTurn['incoming']['platform'];
            $row=self::conversation($platform,$chatId);
            $identity=ChannelPostRuntime::identity($platform);
            if(!$identity||!$row||(int)$row['id']!==self::$postContextTurn['conversation_id']
                ||(int)$row['source_id']!==self::$postContextTurn['source_id']
                ||(int)($row['manager_id']??0)>0||in_array((string)$row['status'],['manager','waiting_manager'],true))return [];
            if($platform==='max'&&SourceHotelIntentService::blocksPost((int)$row['id'])){
                if(!$includeCatalogChoice)return [];
                $intent=SourceHotelIntentService::projection((int)$row['id']);
                return ($intent['entry_kind']??'')==='hotel_catalog'?['hotel_request_intent'=>$intent]:[];
            }
            if(array_key_exists('post_context',self::$postContextTurn))return self::$postContextTurn['post_context'];
            self::$postContextTurn['post_context']=[];
            $registry=new ChannelPostRegistryService();
            $post=$registry->managerContext((int)$row['id'],ProjectConfig::projectId(),1)['current']??null;
            if(!$post||!empty($post['unavailable'])||($post['source_key']??'')!==$row['source_key'])return [];
            $version=$registry->versionForEntry((int)$row['id'],ProjectConfig::projectId(),(int)$post['entry_id']);
            if(!$version||$version['platform']!==$platform||$version['bot_key']!==$identity['bot_key'])return [];
            self::$postContextTurn['post_entry_id']=(int)$post['entry_id'];
            $out=[];
            foreach(['entry_id','publication_id','version_id'] as $key)$out[$key]=(int)$post[$key];
            foreach(['platform'=>20,'source_key'=>96,'title'=>500,'text'=>12000,'published_at'=>40,'post_url'=>2048] as $key=>$limit){
                $value=(string)($post[$key]??'');
                if(function_exists('mb_substr'))$out[$key]=mb_substr($value,0,$limit,'UTF-8');
                else{$matched=[];preg_match('/\A.{0,'.$limit.'}/us',$value,$matched);$out[$key]=(string)($matched[0]??'');}
            }
            $out['historical_publication']=true;
            $intent=SourceHotelIntentService::projection((int)$row['id']);
            if($intent){
                // A custom request must not inherit the advert's hotel, country,
                // departure or dates. Attribution remains in the immutable ledger.
                $text=(string)(self::$postContextTurn['incoming']['text']??'');
                $postQuestion=preg_match('/(*UCP)\b(?:в|об|про)\s+(?:этом|том|этот|тот)\s+отел/iu',$text)===1
                    ||($intent['source_hotel_name']!==''&&stripos($text,$intent['source_hotel_name'])!==false);
                if(($intent['status']==='custom_request'&&!$postQuestion)||$intent['publication_id']!==(int)$out['publication_id']){
                    $out=['historical_publication'=>true];
                }
                if($intent['status']==='custom_request'&&$postQuestion)$out['reference_only']=true;
                $out['hotel_request_intent']=$intent;
            }
            return self::$postContextTurn['post_context']=$out;
        }catch(Throwable $ignored){return [];}
    }

    /**
     * Read-only reference context for a follow-up question, not another trip state.
     * Only the exact newest recorded input can read a short tail of its current
     * source entry. Older deliveries, reentry and manager ownership fail closed.
     */
    public static function recentDialogueContext($chatId): array
    {
        if (self::sourcePostContext($chatId) === []) return [];
        $turn = self::$postContextTurn;
        $incoming = (array)($turn['incoming'] ?? []);
        $platform = (string)($incoming['platform'] ?? '');
        $externalId = (string)($incoming['message_id'] ?? '');
        if (($incoming['type'] ?? '') !== 'message' || $externalId === ''
            || !in_array($platform, ['max', 'telegram'], true)) return [];
        try {
            require_once __DIR__ . '/ConversationRecordClock.php';
            $pdo = ConversationDb::connection();
            $conversationId = (int)$turn['conversation_id'];
            $q = $pdo->prepare("SELECT id,text,metadata_json,created_at FROM messages WHERE conversation_id=? AND channel=? AND direction='inbound' AND sender_type='customer' AND external_message_id=? ORDER BY id DESC LIMIT 2");
            $q->execute([$conversationId, $platform, $externalId]);
            $inputs = $q->fetchAll(PDO::FETCH_ASSOC);
            if (count($inputs) !== 1 || (string)$inputs[0]['text'] !== (string)($incoming['text'] ?? '')) return [];
            $input = $inputs[0];
            $inputMeta = json_decode((string)$input['metadata_json'], true);
            $link = $inputMeta['linked_message'] ?? [];
            $replyMid = ($link['type'] ?? '') === 'reply' ? (string)($link['mid'] ?? '') : '';
            $isReply = $replyMid !== '' && strlen($replyMid) <= 255
                && ($incoming['linked_message']['type'] ?? '') === 'reply'
                && ($incoming['linked_message']['mid'] ?? '') === $replyMid;
            if (self::recentDialogueMessage($input + ['direction'=>'inbound', 'sender_type'=>'customer'], $isReply) === null) return [];
            $q = $pdo->prepare("SELECT MAX(id) FROM messages WHERE conversation_id=? AND direction='inbound' AND sender_type='customer'");
            $q->execute([$conversationId]);
            if ((int)$q->fetchColumn() !== (int)$input['id']) return [];
            $q = $pdo->prepare('SELECT id,created_at FROM post_entries WHERE conversation_id=? ORDER BY id DESC LIMIT 1');
            $q->execute([$conversationId]);
            $entry = $q->fetch(PDO::FETCH_ASSOC);
            // post_entries is written in UTC by ChannelPostRegistryService::now().
            // Message DATETIMEs are mixed historically: use only their validated
            // server-recording receipts. Equal seconds cannot prove post-entry.
            $entryAt = $entry ? DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',
                (string)$entry['created_at'], new DateTimeZone('UTC')) : false;
            $inputAt = ConversationRecordClock::read((string)$input['metadata_json']);
            if (!$entryAt || $entryAt->format('Y-m-d H:i:s') !== (string)$entry['created_at']
                || (int)$entry['id'] !== (int)(self::$postContextTurn['post_entry_id'] ?? 0)
                || $inputAt === null || $inputAt <= $entryAt->getTimestamp()) return [];
            $replyTo = null;
            if ($isReply) {
                $q = $pdo->prepare('SELECT external_message_id,direction,sender_type,text,metadata_json FROM messages WHERE conversation_id=? AND channel=? AND external_message_id=? AND id<? ORDER BY id DESC LIMIT 2');
                $q->execute([$conversationId, $platform, $replyMid, (int)$input['id']]);
                $targets = $q->fetchAll(PDO::FETCH_ASSOC);
                if (count($targets) !== 1 || $targets[0]['external_message_id'] !== $replyMid) return [];
                $targetAt = ConversationRecordClock::read((string)$targets[0]['metadata_json']);
                if ($targetAt === null || $targetAt <= $entryAt->getTimestamp() || $targetAt > $inputAt) return [];
                $replyTo = self::recentDialogueMessage($targets[0]);
                if ($replyTo === null) return [];
            }
            $q = $pdo->prepare('SELECT direction,sender_type,text,metadata_json,created_at FROM messages WHERE conversation_id=? AND channel=? AND id<? ORDER BY id DESC LIMIT 4');
            $q->execute([$conversationId, $platform, (int)$input['id']]);
            $messages = [];
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $recordedAt = ConversationRecordClock::read((string)$row['metadata_json']);
                if ($recordedAt === null || $recordedAt <= $entryAt->getTimestamp()
                    || $recordedAt > $inputAt || $inputAt - $recordedAt > 1800) break;
                $message = self::recentDialogueMessage($row);
                if ($message === null) break;
                $messages[] = $message;
            }
            if (($messages === [] && $replyTo === null) || self::sourcePostContext($chatId) === []) return [];
            $q = $pdo->prepare("SELECT MAX(id) FROM messages WHERE conversation_id=? AND direction='inbound' AND sender_type='customer'");
            $q->execute([$conversationId]);
            if ((int)$q->fetchColumn() !== (int)$input['id']) return [];
            $q = $pdo->prepare('SELECT id FROM post_entries WHERE conversation_id=? ORDER BY id DESC LIMIT 1');
            $q->execute([$conversationId]);
            if ((int)$q->fetchColumn() !== (int)$entry['id']) return [];
            $context = ['messages'=>array_reverse($messages), 'complete_history'=>false];
            if ($replyTo !== null) $context['reply_to'] = $replyTo;
            return $context;
        } catch (Throwable $ignored) {
            return [];
        }
    }

    /** A barrier is never skipped to recover an older, different subject. */
    private static function recentDialogueMessage(array $row, bool $allowVerifiedReply = false): ?array
    {
        $role = ($row['direction'] ?? '') === 'inbound' && ($row['sender_type'] ?? '') === 'customer'
            ? 'customer' : ((($row['direction'] ?? '') === 'outbound' && ($row['sender_type'] ?? '') === 'ai') ? 'assistant' : '');
        $text = trim((string)($row['text'] ?? ''));
        $meta = json_decode((string)($row['metadata_json'] ?? ''), true);
        if ($role === '' || !is_array($meta) || $text === '' || strlen($text) > 2000
            || !empty($meta['attachments']) || (!$allowVerifiedReply && !empty($meta['linked_message']))
            || ($role === 'customer' && ($meta['type'] ?? '') !== 'message')
            || preg_match('~\A/~u', $text) === 1) return null;
        return ['role'=>$role, 'text'=>$text];
    }

    /** Request-only data attached by the authenticated token-resolution owners. */
    private static function greetingContext(array $incoming,array $row,string $platform): array
    {
        $post=$incoming['source_post_context']??null;
        if(($incoming['entry_kind']??'')!=='channel_post'||!is_array($post)
            ||($post['platform']??'')!==$platform
            ||(int)($post['source_id']??0)!==(int)$row['source_id']
            ||($post['source_key']??'')!==$row['source_key']
            ||(int)($post['publication_id']??0)<1)return [];
        return $post;
    }

    private static function qualificationSource(array $row,string $platform): bool
    {
        if(ProjectConfig::projectId()!=='anytour'||!in_array($platform,['max','telegram'],true))return false;
        try{
            if(!is_array(ProjectConfig::get('channel_posts.'.$platform)))return false;
            require_once __DIR__.'/ChannelPostRuntime.php';
            $identity=ChannelPostRuntime::identity($platform);
            if(!$identity)return false;
            $q=ConversationDb::connection()->prepare("SELECT 1 FROM post_channels pc JOIN projects p ON p.id=pc.project_id JOIN conversation_sources s ON s.id=pc.source_id AND s.project_id=pc.project_id WHERE p.project_key=? AND p.is_active=1 AND pc.source_id=? AND pc.platform=? AND pc.bot_key=? AND pc.is_enabled=1 AND s.channel=? AND s.is_active=1 AND s.handling_mode IN ('manager','ask') LIMIT 1");
            $q->execute([ProjectConfig::projectId(),(int)($row['source_id']??0),$platform,$identity['bot_key'],$platform]);
            return(bool)$q->fetchColumn();
        }catch(Throwable $ignored){return false;}
    }

    private static function isQualificationChoice(array $choice,array $row): bool
    {
        return($choice['choice']??null)===self::AI&&($choice['reason']??'')===self::QUALIFICATION_REASON
            &&(int)($choice['source_id']??0)===(int)($row['source_id']??0);
    }

    private static function missing($chatId): array
    {
        return class_exists('MaxSearchApi')&&method_exists('MaxSearchApi','getAiMissingFields')
            ?(array)MaxSearchApi::getAiMissingFields($chatId):[];
    }

    private static function needContext($chatId): array
    {
        return class_exists('MaxSearchApi')&&method_exists('MaxSearchApi','getAiSearchContext')
            ?(array)MaxSearchApi::getAiSearchContext($chatId):[];
    }

    private static function sendChoicePrompt($chatId): bool
    {
        return (bool)IntegrationRegistry::messenger()->sendWithButtons(
            $chatId,
            'Как вам удобнее продолжить?',
            [
                [['text'=>'👤 Позвать менеджера','callback_data'=>self::CHOICE_MANAGER]],
                [['text'=>'🔎 Подобрать тур самостоятельно','callback_data'=>self::CHOICE_AI]],
            ]
        );
    }

    private static function sendSelfServiceStart($chatId): bool
    {
        return (bool)IntegrationRegistry::messenger()->sendWithButtons(
            $chatId,
            'Хорошо. Напишите, куда и когда хотите поехать — помогу подобрать тур.',
            []
        );
    }

    private static function conversation(string $platform,$chatId): ?array
    {
        $q=ConversationDb::connection()->prepare("SELECT c.id,c.status,c.manager_id,c.source_id,s.source_key,COALESCE(s.handling_mode,'ai') AS handling_mode FROM conversations c LEFT JOIN conversation_sources s ON s.id=c.source_id WHERE c.project_key=? AND c.channel=? AND c.external_chat_id=? AND c.status<>? ORDER BY c.id DESC LIMIT 1");
        $q->execute([ProjectConfig::projectId(),$platform,(string)$chatId,'closed']);
        $row=$q->fetch();
        return$row?:null;
    }

    private static function latestChoiceData(int $conversationId): array
    {
        $q=ConversationDb::connection()->prepare("SELECT payload_json FROM conversation_events WHERE conversation_id=? AND event_type='source_handling_choice' ORDER BY id DESC LIMIT 1");
        $q->execute([$conversationId]);$json=$q->fetchColumn();if(!$json)return [];
        $payload=json_decode((string)$json,true);$choice=(string)($payload['choice']??'');
        return in_array($choice,[self::AI,self::MANAGER],true)&&is_array($payload)?$payload:[];
    }

    private static function wasPrompted(int $conversationId): bool
    {
        $q=ConversationDb::connection()->prepare("SELECT id FROM conversation_events WHERE conversation_id=? AND event_type='source_handling_prompted' ORDER BY id DESC LIMIT 1");
        $q->execute([$conversationId]);return(bool)$q->fetchColumn();
    }

    private static function recordChoice(string $platform,$chatId,string $choice,string $reason,array $metadata=[]): void
    {
        ConversationRecorder::eventByChat($platform,$chatId,'source_handling_choice',array_merge($metadata,['choice'=>$choice,'reason'=>$reason]),'system');
    }
}
