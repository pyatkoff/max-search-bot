<?php
declare(strict_types=1);
require_once __DIR__.'/Max2HotelCatalog.php';
require_once __DIR__.'/Max2CommonFrameV2.php';
require_once __DIR__.'/ChannelPostEntryService.php';
require_once __DIR__.'/MaxStartSourcePolicy.php';
require_once __DIR__.'/NativeAdStart.php';

/** A catalog start requests a specific hotel. Only the independent tracker lookup can prove a paid visit. */
final class Max2HotelCatalogStart
{
    private const BOT='id9704048781_1_bot';
    private const CHANNEL='-80492244209683';

    private function __construct(
        private string $actor, private string $offer, private string $eventKey, private ?string $claim
    ) {}

    public static function reserved(array $update): bool
    {
        foreach (['payload','start_payload'] as $field) {
            $s=$update[$field]??null;
            if (is_string($s) && preg_match('/\Am2[co]_/i',trim($s))) return true;
        }
        return false;
    }

    private static function parse(array $u): ?self
    {
        if (($u['update_type']??null)!=='bot_started' || !is_array($u['user']??null) || !empty($u['user']['is_bot'])
            || array_intersect(['callback','message','recipient','sender'],array_keys($u))) return null;
        $payload=$u['payload']??$u['start_payload']??null;
        foreach (['payload','start_payload'] as $field) {
            if (array_key_exists($field,$u) && $u[$field]!==$payload) return null;
        }
        if (!is_string($payload) || !preg_match('/\Am2([co])_([1-9][0-9]{0,3})(?:_([0-9a-f]{30}))?\z/D',$payload,$m)
            || ($m[1]==='c')!==isset($m[3]) || !Max2HotelCatalog::row('max_'.$m[2])) return null;
        $actor=$u['user']['user_id']??$u['user']['id']??null;
        foreach ([$actor,$u['user']['id']??$actor,$u['user_id']??$actor] as $id) {
            if (!(is_int($id)||is_string($id)) || (string)$id!==(string)$actor || (string)(int)$id!==(string)$id || (int)$id<1) return null;
        }
        $stamp=$u['timestamp']??null;
        if (!(is_int($stamp)||is_string($stamp)) || !preg_match('/\A[1-9][0-9]{0,19}\z/D',(string)$stamp)) return null;
        $key=hash('sha256','anytour/catalog/entry/v1|'.(string)$actor.'|'.(string)$stamp.'|'.$payload);
        return new self((string)$actor,'max_'.$m[2],$key,isset($m[3])?hash('sha256','catalog/claimed/v1|'.$m[3]):null);
    }

    /** Reject unverified or mixed starts before any traffic, post, message or routing side effect. */
    public static function receive(array $update): int
    {
        $raw=Max2CommonFrameV2::currentRequest('bot_started');
        if (!$raw || $raw!==$update) return 403;
        return self::dispatch($raw);
    }

    private static function dispatch(array $u): int
    {
        $start=self::parse($u);
        if (!$start || ProjectConfig::projectId()!=='anytour') return 200;
        try {
            $bot=ChannelPostRuntime::identity('max');
            if (($bot['bot_key']??null)!==self::BOT || ($bot['project_key']??null)!=='anytour'
                || !ConversationDb::isConfigured()) return 503;
            $pdo=ConversationDb::connection();
            $source=self::source($pdo);
            $user=$u['user'];
            $incoming=['platform'=>'max','type'=>'bot_started','entry_kind'=>'hotel_catalog',
                'source_key'=>$source['source_key'],'catalog_offer_id'=>$start->offer,
                'raw'=>['timestamp'=>$u['timestamp']], 'user'=>['chat_id'=>-(int)$start->actor,'external_user_id'=>$start->actor]];
            foreach (['first_name','last_name','username'] as $name) {
                $field=$user[$name]??($name==='first_name'?($user['name']??''):'');
                $incoming['user'][$name]=is_string($field)?$field:'';
            }
            return NativeAdStart::synchronized($incoming['user']['chat_id'],
                static fn(): bool=>MaxStartSourcePolicy::apply($incoming,$source['source_key'],$start))?200:503;
        } catch (Throwable $e) {
            try { DiagnosticLogger::log('max_catalog_start','storage_unavailable',[],null,'error'); } catch (Throwable $ignored) {}
            return 503;
        }
    }

    /** Use the approved queue, with zero dependence on the existence of an individual publication. */
    private static function source(PDO $pdo): array
    {
        $q=$pdo->prepare("SELECT s.id,s.source_key FROM projects p
            JOIN conversation_sources s ON s.project_id=p.id
            JOIN manager_groups g ON g.project_id=p.id AND g.id=s.primary_group_id AND g.is_active=1
            JOIN post_channels pc ON pc.project_id=p.id AND pc.source_id=s.id
            WHERE p.is_active=1 AND p.project_key='anytour' AND s.channel='max' AND s.handling_mode='manager'
            AND s.is_active=1 AND pc.is_enabled=1 AND pc.platform='max' AND pc.bot_key=?
            AND pc.canonical_bot_username=? AND pc.bot_url=? AND pc.channel_id=? LIMIT 2");
        $q->execute([self::BOT,self::BOT,'https://max.ru/'.self::BOT,self::CHANNEL]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows)!==1 || !preg_match('/\Amax_anytour_[a-z0-9_-]{1,48}\z/D',$rows[0]['source_key'])) {
            throw new RuntimeException('catalog_route_unavailable');
        }
        return $rows[0];
    }

    /** Runs only inside the ordinary MAX start mutex. Persist the start, hotel and history atomically before greeting. */
    public function store(PDO $pdo,array $incoming,int $sourceId): bool
    {
        if ($pdo->inTransaction() || (string)$incoming['user']['external_user_id']!==$this->actor
            || (string)$incoming['user']['chat_id']!=='-'.$this->actor || $sourceId<1) return false;
        $pdo->beginTransaction();
        try {
            $source=self::source($pdo);
            if ((int)$source['id']!==$sourceId || $incoming['source_key']!==$source['source_key']) throw new RuntimeException('catalog_route_changed');
            $lock=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
            $q=$pdo->prepare("SELECT id,manager_id,status FROM conversations WHERE project_key='anytour'
                AND channel='max' AND external_chat_id=? AND status<>'closed' ORDER BY id DESC LIMIT 2".$lock);
            $q->execute(['-'.$this->actor]);
            $open=$q->fetchAll(PDO::FETCH_ASSOC);
            if (count($open)>1) throw new RuntimeException('ambiguous_catalog_chat');
            $previous=$open[0]??null;
            $owned=$previous && ((int)$previous['manager_id']>0 || in_array($previous['status'],['manager','waiting_manager'],true));
            $stamp=(string)$incoming['raw']['timestamp'];
            $q=$pdo->prepare('SELECT id,entry_key,offer_id,conversation_id,customer_channel_id FROM max2_catalog_entries
                WHERE entry_key=? OR (external_user_id=? AND click_digest=?) LIMIT 1');
            $q->execute([$this->eventKey,$this->actor,$this->claim]);
            if ($prior=$q->fetch()) {
                // A paid click can be reused only for the current card and the same open chat.
                $conversation=(int)$prior['conversation_id'];
                $id=(string)$prior['id'];
                if (!$previous || (int)$previous['id']!==$conversation || $this->claim===null
                    || $prior['entry_key']===$this->eventKey || $prior['offer_id']!==$this->offer
                    || ($recordedAt=SourceHotelIntentService::catalogReturnClock($conversation,$id,$this->offer))===null
                    || !NativeAdStart::advance($conversation,'max',$stamp,$recordedAt)) {
                    $pdo->rollBack();
                    return true;
                }
                $incoming['catalog_repeat']=true;
            } elseif ($owned) {
                $conversation=(int)$previous['id'];
                if (!ConversationRecorder::eventForConversation($conversation,'bot_started',['source_key'=>$source['source_key'],
                    'context_preserved'=>['version'=>1,'origin'=>'max_start_source_policy',
                        'reason'=>'existing_handoff_without_reset','conversation_id'=>(string)$conversation]],'system')) {
                    throw new RuntimeException('catalog_start_not_recorded');
                }
            } else {
                if (!ConversationRecorder::inboundForProject('anytour',$incoming,$conversation)
                    || !$conversation || ($previous && (int)$previous['id']!==$conversation)) throw new RuntimeException('catalog_no_chat');
            }
            $q=$pdo->prepare("SELECT c.customer_channel_id,c.status,c.manager_id FROM conversations c
                JOIN customer_channels cc ON cc.id=c.customer_channel_id AND cc.customer_id=c.customer_id
                    AND cc.project_key=c.project_key AND cc.channel=c.channel AND cc.external_chat_id=c.external_chat_id
                WHERE c.id=? AND c.is_test=0 AND c.project_key='anytour' AND c.channel='max'
                  AND c.external_chat_id=? AND cc.external_user_id=? AND c.status<>'closed'".$lock);
            $q->execute([$conversation,'-'.$this->actor,$this->actor]); $current=$q->fetch(PDO::FETCH_ASSOC);
            if (!$current || (!$owned && ($current['status']!=='ai'||(int)$current['manager_id']>0))) throw new RuntimeException('catalog_chat_changed');
            if ($prior) {
                if ((int)$current['customer_channel_id']!==(int)$prior['customer_channel_id']) {
                    $pdo->rollBack();
                    return true;
                }
            } else {
                if (!NativeAdStart::advance($conversation,'max',$stamp)) {
                    $pdo->rollBack();
                    return true;
                }
                $sql=$owned?'UPDATE conversations SET entry_channel=? WHERE id=?':'UPDATE conversations SET source_id=?,entry_channel=? WHERE id=?';
                $pdo->prepare($sql)->execute($owned?[$source['source_key'],$conversation]:[$sourceId,$source['source_key'],$conversation]);
                $q=$pdo->prepare('INSERT INTO max2_catalog_entries
                    (entry_key,click_digest,conversation_id,customer_channel_id,external_user_id,offer_id,created_at) VALUES (?,?,?,?,?,?,?)');
                $q->execute([$this->eventKey,$this->claim,$conversation,$current['customer_channel_id'],$this->actor,$this->offer,gmdate('Y-m-d H:i:s')]);
                $id=(string)$pdo->lastInsertId();
                if (!Max2CommonFrameV2::id($id) || !ConversationRecorder::eventForConversation($conversation,'max2_catalog_entry',
                    ['catalog_entry_id'=>$id,'offer_id'=>$this->offer],'system')) throw new RuntimeException('catalog_receipt_missing');
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        // Transport only after commit. Never reassign or dispatch a customer message.
        if ($owned) {
            NativeAdStart::acknowledge($conversation,'max',-(int)$this->actor,IntegrationRegistry::messenger());
        } else {
            $incoming['catalog_entry_id']=$id;
            SourceHandlingService::handle($incoming);
        }
        return true;
    }
}
