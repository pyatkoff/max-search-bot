<?php
require_once __DIR__ . '/../integrations/MaxIncomingAdapter.php';
require_once __DIR__ . '/../services/IncomingUpdateDispatcher.php';
require_once __DIR__ . '/../services/DialogueController.php';
require_once __DIR__ . '/../services/IncomingUpdateDeduplicator.php';
require_once __DIR__ . '/../services/TrafficAttributionService.php';
require_once __DIR__ . '/../services/MaxInboundMediaArchiveService.php';
require_once __DIR__ . '/../services/MaxStartSourcePolicy.php';
if (is_file(__DIR__.'/../services/ChannelPostEntryService.php')) require_once __DIR__.'/../services/ChannelPostEntryService.php';

class MaxUpdateHandler
{
    public static function handle()
    {
        $content = file_get_contents('php://input');
        $update = json_decode($content, true);

        $incomingSecret = $_SERVER['HTTP_X_MAX_BOT_API_SECRET'] ?? '';
        if (defined('MAX_SEARCH_WEBHOOK_SECRET') && MAX_SEARCH_WEBHOOK_SECRET !== '' && !hash_equals(MAX_SEARCH_WEBHOOK_SECRET, (string)$incomingSecret)) {
            http_response_code(403);
            echo 'forbidden';
            exit;
        }

        if (defined('MAX_SEARCH_MAX_SHADOW_MODE') && MAX_SEARCH_MAX_SHADOW_MODE === true) {
            if (function_exists('put_log_in')) {
                $type = is_array($update) ? (string)($update['update_type'] ?? '') : '';
                put_log_in('SHADOW_UPDATE_RECEIVED type=' . $type);
            }
            http_response_code(200);
            echo 'ok';
            exit;
        }

        if (!is_array($update)) {
            http_response_code(200);
            echo 'ok';
            exit;
        }

        $type = (string)($update['update_type'] ?? '');
        if (function_exists('put_log_in')) put_log_in('LIVE_UPDATE_RECEIVED type=' . $type);

        if ($type==='bot_started' && ProjectConfig::projectId()==='anytour') {
            require_once __DIR__.'/../services/Max2HotelCatalogStart.php';
            if (Max2HotelCatalogStart::reserved($update)) {
                $status=Max2HotelCatalogStart::receive($update);
                http_response_code($status);
                echo $status===200?'ok':($status===403?'forbidden':'retry');
                return;
            }
        }

        if (class_exists('ChannelPostRuntime')&&ChannelPostIncomingAdapter::isChannelUpdate('max',$update)) {
            $post=ChannelPostRuntime::receive('max',$update);
            if (ChannelPostRuntime::storageFailed('max')) {http_response_code(503);echo 'retry';return;}
            http_response_code(200);echo 'ok';
            if (!empty($post['publication_id'])) {
                if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
                ChannelPostRuntime::finish('max');
            }
            return;
        }

        // Selection starts recover from failed saves/handoffs using their durable
        // DB intent; ordinary file deduplication consumes before processing.
        $selectionStart=$type==='bot_started' && preg_match('/\A(?:ts_|s3_)/',trim((string)($update['payload']??$update['start_payload']??'')));
        if (!$selectionStart && !IncomingUpdateDeduplicator::claim($update)) {
            if (function_exists('put_log_in')) put_log_in('DUPLICATE_UPDATE_SKIPPED ' . IncomingUpdateDeduplicator::key($update));
            http_response_code(200);
            echo 'ok';
            exit;
        }

        $user = MaxIncomingAdapter::user($update);
        $userId = (int)($user['user_id'] ?? $user['id'] ?? 0);
        $archiveExternalMessageId = '';

        if ($type === 'bot_started' && $userId) {
            self::handleStarted($update);
        }
        elseif (in_array($type, ['message_created','message_callback'], true) && $userId) {
            $incoming = MaxIncomingAdapter::fromUpdate($update);
            if ($incoming) {
                $dispatcher = new IncomingUpdateDispatcher();
                $dispatcher->dispatch($incoming);
                if ($type === 'message_created') {
                    foreach ((array)($incoming['attachments'] ?? []) as $attachment) {
                        if (is_array($attachment) && in_array((string)($attachment['type'] ?? ''), ['image','video','audio','file'], true)) {
                            $archiveExternalMessageId = trim((string)($incoming['message_id'] ?? ''));
                            break;
                        }
                    }
                }
            }
        }

        http_response_code(200);
        echo 'ok';
        if (class_exists(ManagerAutomaticDraftDispatch::class,false)) {
            ManagerAutomaticDraftDispatch::afterResponse($archiveExternalMessageId !== '');
        } elseif ($archiveExternalMessageId !== '' && function_exists('fastcgi_finish_request')) {
            @fastcgi_finish_request();
        }

        // Do not make MAX wait for a potentially slow media download. The customer
        // message is already recorded and the 200 response is flushed first in FPM.
        // If archival fails, the authenticated media endpoint can retry from saved mid.
        if ($archiveExternalMessageId !== '') {
            try { MaxInboundMediaArchiveService::archiveRecordedMessage($archiveExternalMessageId); }
            catch (Throwable $ignored) {}
        }
    }

    /** Never pass the tagged form into the ordinary traffic, message or funnel stores. */
    private static function decodeHotelEntry(array $update): ?array
    {
        if (ProjectConfig::projectId() !== 'anytour' || ($update['update_type'] ?? null) !== 'bot_started'
            || isset($update['message']) || isset($update['callback'])) return null;
        $payload = $update['payload'] ?? $update['start_payload'] ?? null;
        foreach (['payload', 'start_payload'] as $name) {
            if (array_key_exists($name, $update) && $update[$name] !== $payload) return null;
        }
        if (!is_string($payload) || !preg_match('/\Am2h_([A-Za-z0-9_-]{24})_([0-9a-f]{30})\z/D', $payload, $parts)) return null;
        $user = $update['user'] ?? null;
        if (!is_array($user) || !empty($user['is_bot'])) return null;
        $actor = $user['user_id'] ?? $user['id'] ?? null;
        foreach ([$actor, $user['id'] ?? $actor, $update['user_id'] ?? $actor] as $id) {
            if (!(is_int($id) || is_string($id)) || (string)$id !== (string)$actor
                || !preg_match('/\A[1-9][0-9]{0,18}\z/D', (string)$id) || (string)(int)$id !== (string)$id) return null;
        }
        $stamp = $update['timestamp'] ?? null;
        if (!(is_int($stamp) || is_string($stamp)) || !preg_match('/\A[1-9][0-9]{0,19}\z/D', (string)$stamp)) return null;
        return ['post'=>'p_'.$parts[1], 'actor'=>(string)$actor, 'digest'=>hash('sha256','anytour/max2/bind/v1|'.$parts[2])];
    }

    /** Called only after recordEntry has committed and the existing V2 hook has returned. */
    private static function observeHotelEntry(array $record, array $post, string $eventKey): void
    {
        if (($record['duplicate'] ?? null) !== false || ($post['project_key'] ?? null) !== 'anytour'
            || ($post['platform'] ?? null) !== 'max' || !ConversationDb::isConfigured()) return;
        require_once __DIR__.'/../services/Max2CommonFrameV2.php';
        require_once __DIR__.'/../services/Max2CommonEntryEvidenceV2.php';
        $request = Max2CommonFrameV2::currentRequest('bot_started');
        if (!$request || !Max2CommonFrameV2::sha($eventKey)
            || ChannelPostEntryService::eventKey('max', $request) !== $eventKey) return;
        $tag = self::decodeHotelEntry($request);
        if (!$tag || $tag['post'] !== ($post['start_payload'] ?? null)) return;
        $id = (string)($record['entry_id'] ?? '');
        $pdo = ConversationDb::connection();
        if (!Max2CommonFrameV2::id($id) || $pdo->inTransaction()) return;
        $q = $pdo->prepare('SELECT /*+ MAX_EXECUTION_TIME(250) */ conversation_id FROM post_entries WHERE id=? LIMIT 1');
        $q->execute([$id]);
        $conversation = (string)$q->fetchColumn();
        $q->closeCursor();
        $map = dirname(__DIR__).'/resources/max2-common-v2/canonical-map-v1055.json';
        $e = (new Max2CommonEntryEvidenceV2($pdo, $map))->read($id, $conversation, $tag['actor'], $eventKey);
        if (!$e || $e['publication_id'] !== (string)($post['publication_id'] ?? '')
            || $e['version_id'] !== (string)($record['version_id'] ?? '')
            || $e['version_id'] !== (string)($post['version_id'] ?? '')) return;
        require_once __DIR__.'/../services/ConversationRecordClock.php';
        // post_entries de-duplicates the native start. A fresh start may still replay
        // a tag, even in a different dialogue. Serialize only claims for this digest.
        $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $lock = 'max2h:'.substr($tag['digest'], 0, 56);
        if ($mysql) {
            $q = $pdo->prepare('SELECT GET_LOCK(?,0)');
            $q->execute([$lock]);
            if ((string)$q->fetchColumn() !== '1') return;
        }
        try {
            // The journal has an event_type index, but no unique digest column.
            // A timed-out read or ambiguous insert must never be retried here.
            $actor = 'max2-entry:'.$id;
            $type = 'max2_hotel_entry_observed';
            $q = $pdo->prepare('SELECT /*+ MAX_EXECUTION_TIME(250) */ id FROM conversation_events
                WHERE event_type=? AND (actor_id=? OR INSTR(payload_json,?)>0) LIMIT 1');
            $q->execute([$type,$actor,$tag['digest']]);
            if ($q->fetchColumn() !== false) return;
            $q->closeCursor();
            $payload = ConversationRecordClock::stamp(['version'=>1,'tag_sha256'=>$tag['digest']], time());
            $q = $pdo->prepare('INSERT INTO conversation_events (conversation_id,event_type,actor_type,actor_id,payload_json)
                VALUES (?,?,?,?,?)');
            $q->execute([$conversation,$type,'system',$actor,json_encode($payload, JSON_THROW_ON_ERROR)]);
        } finally {
            if ($mysql) {
                $q = $pdo->prepare('SELECT RELEASE_LOCK(?)');
                $q->execute([$lock]);
            }
        }
    }

    /** Called only after the webhook's secret, shadow and update-deduplication checks. */
    public static function handleStarted(array $update): void
    {
        $user = MaxIncomingAdapter::user($update);
        $userId = (int)($user['user_id'] ?? $user['id'] ?? 0);
        if (!$userId) return;
        $internalId = $userId > 0 ? -$userId : $userId;
        $payload = trim((string)($update['payload'] ?? $update['start_payload'] ?? ''));
        $tagged = str_starts_with($payload, 'm2h_')
            || (is_string($update['start_payload'] ?? null) && str_starts_with(trim($update['start_payload']), 'm2h_'));
        if ($tagged) {
            $hotel = self::decodeHotelEntry($update);
            if (!$hotel) return;
            $payload = $hotel['post'];
        }
        // This explicit inquiry is not an advertising entry or a trip reset.
        if (str_starts_with($payload,'ts_')||str_starts_with($payload,'s3_')) {
            require_once __DIR__.'/../services/TourSelectionBotEntryService.php';
            TourSelectionBotEntryService::handle(['platform'=>'max','type'=>'bot_started','start_payload'=>$payload,'raw'=>$update,
                'user'=>['chat_id'=>$internalId,'external_user_id'=>$userId,'first_name'=>(string)($user['first_name']??$user['name']??''),'last_name'=>(string)($user['last_name']??''),'username'=>(string)($user['username']??'')]]);
            return;
        }
        $meta=TrafficAttributionService::parseStartPayload($payload);
        $postPayload=class_exists('ChannelPostEntryService')&&ChannelPostEntryService::isPayload($payload);
        $post=$postPayload?ChannelPostEntryService::resolve('max',$payload):null;
        $paidSource=!$postPayload && class_exists('ChannelPostEntryService') && !empty($meta['yclid']) && !empty($meta['entry_channel']);
        if (($post || $paidSource) && ProjectConfig::projectId()==='anytour') {
            require_once __DIR__.'/../services/NativeAdStart.php';
            NativeAdStart::visit('max',$internalId,$update,$post,static function(bool $fresh,int $owner) use (
                $update,$user,$userId,$internalId,$payload,$tagged,$meta,$post
            ): bool {
                self::routeStart($update,$user,$userId,$internalId,$payload,$tagged,$meta,$post!==null,$post,$fresh,$owner);
                return true;
            });
            return;
        }
        self::routeStart($update,$user,$userId,$internalId,$payload,$tagged,$meta,$postPayload,$post);
    }

    private static function routeStart(array $update,array $user,int $userId,int $internalId,string $payload,
        bool $tagged,array $meta,bool $postPayload,?array $post,bool $fresh=false,int $owner=0): void
    {
        $trafficEntry=null;
        if ($postPayload) {
            $previous=TrafficAttributionService::get(dirname(__DIR__),$internalId);
            foreach (['yclid','region_id','campaign_id'] as $key) $meta[$key]=(string)($previous[$key]??'');
            $owned=ChannelPostEntryService::managerOwned('max',$internalId);
            // Post attribution has its own immutable ledger. Keep the existing
            // traffic source of an assigned dialogue so its next message cannot
            // rebind routing through ConversationAttributionService.
            if ($owned) $trafficEntry=(string)($previous['entry_channel']??'');
            if (!$post) {
                $meta['entry_channel']=(string)($previous['entry_channel']??'');
                ChannelPostEntryService::record('max',$internalId,null,ChannelPostEntryService::eventKey('max',$update));
                if ($owned) return;
            } else {
                $meta['entry_channel']=(string)$post['source_key'];
            }
        }
        $yclid=(string)($meta['yclid']??'');
        $region=(string)($meta['region_id']??'');
        $campaign=(string)($meta['campaign_id']??'');
        $entry=(string)($meta['entry_channel']??'');

        // Paid routes keep the new advertising fields but may not rebind the
        // assigned source when the next ordinary message synchronizes traffic.
        if ($owner && !$postPayload) {
            $trafficEntry=(string)(TrafficAttributionService::get(dirname(__DIR__),$internalId)['entry_channel']??'');
        }
        // Keep the existing attribution and paid-entry renderer unchanged.
        TrafficAttributionService::save(dirname(__DIR__),$internalId,$yclid,$region,$campaign,$payload,$trafficEntry??$entry);
        if (!$postPayload&&$yclid !== '' && class_exists('Bitrix\\Main\\Loader')) MaxSearchApi::addYclid($internalId, $yclid);
        MaxSearchApi::funnelLog($internalId, 'bot_started', ['payload'=>$payload,'entry_channel'=>$entry]);

        $incoming = [
            'platform'=>'max','type'=>'bot_started','source_key'=>$entry,
            'start_payload'=>$payload,'raw'=>['timestamp'=>$update['timestamp']??null],
            'user'=>[
                'chat_id'=>$internalId,'external_user_id'=>$userId,
                'first_name'=>(string)($user['first_name']??$user['name']??''),
                'last_name'=>(string)($user['last_name']??''),
                'username'=>(string)($user['username']??''),
            ],
        ];
        if ($post) {
            require_once __DIR__.'/../services/SourceQualificationPrompt.php';
            $incoming['entry_kind']='channel_post';
            $incoming['source_post_context']=SourceQualificationPrompt::publicationContext($post);
            if ($fresh) $incoming['source_post_context']['native_start']=true;
            // Keep the MiniApp attribution separate from ordinary post visits.
            if ($tagged) $incoming['source_post_context']['miniapp_started_at']=(string)$update['timestamp'];
        }
        if ($fresh && !$postPayload) $incoming['entry_kind']='paid_source';
        ConversationRecorder::captureEntryRegion($incoming);
        if (MaxStartSourcePolicy::apply($incoming,$entry)) {
            if ($post) {
                // Both existing entry observers must see the original native event identity.
                $eventKey = ChannelPostEntryService::eventKey('max', $update);
                $record = ChannelPostEntryService::record('max',$internalId,$post,$eventKey,MaxStartSourcePolicy::preservedEntryReceipt());
                if ($tagged && is_array($record)) {
                    try {
                        self::observeHotelEntry($record, $post, $eventKey);
                    } catch (Throwable $ignored) { /* Optional receipt cannot change the completed handoff. */ }
                }
            }
            if ($owner && (!$post || ($record['duplicate']??true)===false)
                && (MaxStartSourcePolicy::preservedEntryReceipt()['conversation_id']??null)===(string)$owner) {
                NativeAdStart::acknowledge($owner,'max',$internalId,IntegrationRegistry::messenger());
            }
            return;
        }

        DialogueController::start($internalId, $meta, 'max');
    }
}
