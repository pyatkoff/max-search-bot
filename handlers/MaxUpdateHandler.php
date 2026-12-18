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
            if (!is_file(__DIR__.'/../services/Max2HotelEntryReceipt.php')) return;
            require_once __DIR__.'/../services/Max2HotelEntryReceipt.php';
            $hotel = Max2HotelEntryReceipt::decode($update);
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
        }
        ConversationRecorder::captureEntryRegion($incoming);
        if (MaxStartSourcePolicy::apply($incoming,$entry)) {
            if ($post) {
                // Both existing entry observers must see the original native event identity.
                $eventKey = ChannelPostEntryService::eventKey('max', $update);
                $record = ChannelPostEntryService::record('max',$internalId,$post,$eventKey,MaxStartSourcePolicy::preservedEntryReceipt());
                if ($tagged && is_array($record)) {
                    try {
                        Max2HotelEntryReceipt::observe($record, $post, $eventKey);
                    } catch (Throwable $ignored) { /* Optional receipt cannot change the completed handoff. */ }
                }
            }
            return;
        }

        DialogueController::start($internalId, $meta, 'max');
    }
}
