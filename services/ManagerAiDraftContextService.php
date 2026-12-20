<?php

declare(strict_types=1);

require_once __DIR__.'/ManagerConversationService.php';
require_once __DIR__.'/ManagerAuthService.php';
require_once __DIR__.'/ManagerDeliveryStateService.php';
require_once __DIR__.'/ProjectAccessService.php';
require_once __DIR__.'/CallbackGeneration.php';
require_once __DIR__.'/ManagerCompanyKnowledge.php';
require_once __DIR__.'/ManagerAiTextRedactor.php';
require_once __DIR__.'/ManagerSelectionLinks.php';
require_once __DIR__.'/ManagerAiDraftReferenceContext.php';
require_once __DIR__.'/ManagerAiDraftPhotoContext.php';
require_once __DIR__.'/ConversationRecordClock.php';
require_once __DIR__.'/ManagerGhostHandoff.php';
require_once __DIR__.'/ManagerGhostBeforeHandoff.php';
require_once __DIR__.'/SourceHotelIntentService.php';

/** A bounded, read-only input snapshot. It neither generates nor sends a reply. */
final class ManagerAiDraftContextService
{
    public const MAX_MESSAGES = 120;
    public const MAX_TEXT_CHARACTERS = 40000;

    /**
     * Every call owns a new short snapshot. In particular, a post-generation
     * check must not reuse a caller's older REPEATABLE READ transaction.
     */
    public static function snapshot(int $conversationId, int $actor): array
    {
        return self::capture($conversationId, $actor, false);
    }

    /** Viewer authorization is separate from the unchanged canonical owner revision. */
    public static function viewerSnapshot(int $conversationId,int $viewer): array
    {
        $own=self::snapshot($conversationId,$viewer);
        if(!empty($own['ok']))return $own+['owner_id'=>$viewer,'supervisor_read'=>false];
        if(!in_array($own['error']??'',['reply_not_allowed','not_found'],true))return $own;
        try{
            $scopes=ManagerSupervisorAccessService::scopes($viewer);
            $c=ManagerConversationService::visibleConversation($conversationId,$viewer,true);
            if(!$c||!ManagerSupervisorAccessService::permits($scopes,$c))return $own;
            $owner=(int)($c['manager_id']??0);
            $workspaceOwner=ManagerAuthService::isAdmin(ManagerAuthService::byId($viewer));
            if($workspaceOwner&&($owner<=0||$owner===$viewer||$c['status']!=='manager'||ManagerAuthService::byId($owner)===null)){
                $waiting=$owner===0&&$c['status']==='waiting_manager';
                $snapshot=self::capture($conversationId,$viewer,$waiting,!$waiting);
                if(empty($snapshot['ok']))return $snapshot;
            }else{
                if($owner<=0||$owner===$viewer||$c['status']!=='manager')return $own;
                $snapshot=self::snapshot($conversationId,$owner);
                if(empty($snapshot['ok'])&&$workspaceOwner&&in_array($snapshot['error']??'',['unauthorized','not_found','reply_not_allowed'],true))$snapshot=self::capture($conversationId,$viewer,false,true);
                if(empty($snapshot['ok']))return $snapshot;
            }
            $fresh=ManagerConversationService::visibleConversation($conversationId,$viewer,true);
            $after=ManagerSupervisorAccessService::scopes($viewer);
            if(!$fresh||(int)$fresh['manager_id']!==$owner||!ManagerSupervisorAccessService::permits($after,$fresh)
                ||$after!==$scopes||array_intersect_key($fresh,array_flip(['project_key','source_id','channel','status','manager_id']))!==array_intersect_key($c,array_flip(['project_key','source_id','channel','status','manager_id'])))return self::failure('reply_not_allowed');
            return $snapshot+['owner_id'=>$owner,'viewer_id'=>$viewer,'supervisor_read'=>true,'owner_read'=>$workspaceOwner,
                'viewer_access_revision'=>hash('sha256',json_encode($after,JSON_THROW_ON_ERROR))];
        }catch(Throwable $ignored){return self::failure('context_unavailable');}
    }

    /** Worker-only read scope. Zero means no assigned owner, never a synthetic take. */
    public static function preparationSnapshot(int $conversationId, int $owner, ?array $ghostTravel=null, ?int $ghostInput=null): array
    {
        if ($owner > 0) return self::capture($conversationId,$owner,false,false,$ghostTravel,$ghostInput);
        if ($owner !== 0) return self::failure('unauthorized');
        try {
            $pdo = ConversationDb::connection();
            if ($pdo->inTransaction()) return self::failure('context_unavailable');
            $q = $pdo->prepare("SELECT m.id FROM managers m JOIN manager_projects mp ON mp.manager_id=m.id JOIN projects p ON p.id=mp.project_id WHERE m.is_active=1 AND m.role='admin' AND p.is_active=1 AND p.project_key=? ORDER BY m.id LIMIT 1");
            $q->execute([ProjectConfig::projectId()]);
            $admin = (int)$q->fetchColumn();
            return $admin > 0 ? self::capture($conversationId,$admin,true,false,$ghostTravel,$ghostInput) : self::failure('unauthorized');
        } catch (Throwable $ignored) { return self::failure('context_unavailable'); }
    }

    private static function capture(int $conversationId, int $actor, bool $waiting, bool $ownerRead=false, ?array $ghostTravel=null, ?int $ghostInput=null): array
    {
        if ($conversationId <= 0) return self::failure('invalid_conversation_id');
        if ($actor <= 0) return self::failure('unauthorized');
        $pdo = null;
        $started = false;
        try {
            $pdo = ConversationDb::connection();
            if ($pdo->inTransaction()) return self::failure('context_unavailable');
            $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'mysql') {
                $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
                $pdo->exec('SET TRANSACTION READ ONLY');
            } elseif ($driver !== 'sqlite') {
                return self::failure('context_unavailable');
            }
            $pdo->beginTransaction();
            $started = true;
            // This must precede auth: the legacy ensureSchema path UPSERTs the
            // current project. An unready project is refused, never repaired.
            ProjectAccessService::initializeReadOnly();
            $manager = ManagerAuthService::byId($actor);
            if (!$manager) return self::failure('unauthorized');
            $conversation = ManagerConversationService::visibleConversation($conversationId, $actor);
            if (!$conversation) return self::failure('not_found');
            if($ownerRead&&!ManagerAuthService::isAdmin($manager))return self::failure('reply_not_allowed');
            $early=$waiting && $ghostInput!==null && $conversation['status']==='ai'
                && ManagerGhostBeforeHandoff::eligible($pdo,$conversationId,$ghostInput);
            if ($waiting) {
                if (($manager['role'] ?? '') !== 'admin' || (!$early && ($conversation['status'] ?? '') !== 'waiting_manager')
                    || $conversation['manager_id'] !== null) return self::failure('reply_not_allowed');
                $q = $pdo->prepare('SELECT 1 FROM conversations c JOIN projects p ON p.project_key=c.project_key JOIN manager_projects mp ON mp.project_id=p.id WHERE c.id=? AND c.is_test=0 AND c.project_key=? AND p.is_active=1 AND mp.manager_id=?');
                $q->execute([$conversationId,(string)$conversation['project_key'],$actor]);
                if (!$q->fetchColumn()) return self::failure('unauthorized');
            }
            // Admin edit permission is deliberately not reply ownership.
            if (!$waiting && !$ownerRead && (($conversation['status'] ?? '') !== 'manager'
                || (int)($conversation['manager_id'] ?? 0) !== $actor)) {
                return self::failure('reply_not_allowed');
            }
            // The current draft client owns the legacy travel policy only.
            // Other companies keep their manual messenger without sending
            // their history, selections or photos through that AI policy.
            if (!ProjectMaxConnection::isLegacyProject((string)($conversation['project_key'] ?? ''))) {
                return self::failure('project_not_supported');
            }
            if (($conversation['channel'] ?? '') === 'max'
                && ManagerDeliveryStateService::activeFailure($conversationId) !== null) {
                return self::failure('suspended');
            }
            $detail = ManagerConversationService::detail($conversationId, $actor, 0, self::MAX_MESSAGES, includeReplyQueue:false);
            if (!$detail) return self::failure('not_found');
            $rows = $detail['messages'];
            if($ghostInput!==null&&$rows&&(int)end($rows)['id']>$ghostInput){
                $receipt=(int)end($rows)['id'];
                if($early){
                    if(!ManagerGhostBeforeHandoff::privateTail($pdo,$conversationId,$ghostInput,$receipt))return self::failure('stale_context');
                    $receipt=$ghostInput+1;
                }elseif(ManagerGhostHandoff::input($pdo,$conversationId,$receipt)!==$ghostInput)return self::failure('stale_context');
                // Rebuild the original full window, including the oldest row pushed out by the receipt.
                $detail=ManagerConversationService::detail($conversationId,$actor,$receipt,self::MAX_MESSAGES,includeReplyQueue:false);
                if(!$detail)return self::failure('not_found');
                $rows=$detail['messages'];
            }
            if($early&&(!$rows||(int)end($rows)['id']!==$ghostInput))return self::failure('stale_context');
            $ids = array_map(static fn(array $row): int => (int)$row['id'], $rows);
            $metadata = [];
            if ($ids) {
                $q = $pdo->prepare('SELECT id,metadata_json FROM messages WHERE conversation_id=? AND id IN ('.implode(',', array_fill(0, count($ids), '?')).') ORDER BY id');
                $q->execute(array_merge([$conversationId], $ids));
                foreach ($q->fetchAll() as $row) $metadata[(int)$row['id']] = (string)($row['metadata_json'] ?? '');
                if (count($metadata) !== count($ids)) return self::failure('context_unavailable');
            }
            $latest = $ids ? $ids[count($ids)-1] : 0;
            $projected = [];
            $source = [];
            $selectionSources = [];
            $metadataIncomplete = false;
            foreach ($rows as $row) {
                $id = (int)$row['id'];
                $raw = $metadata[$id];
                $meta = $raw !== '' ? json_decode($raw, true, 32) : [];
                $validMetadata = is_array($meta);
                if (!$validMetadata) { $meta = []; $metadataIncomplete = true; }
                // SQL wall-clock bases are mixed historically. Only a canonical
                // server receipt establishes an instant for the reply context.
                $recordedAt = ConversationRecordClock::read($raw);
                $displayCreatedAt = $recordedAt === null ? (string)($row['created_at'] ?? '')
                    : gmdate('Y-m-d\TH:i:s\Z', $recordedAt);
                $text = (string)($row['text'] ?? '');
                if (preg_match('//u', $text) !== 1) return self::failure('context_unavailable');
                $type = $validMetadata ? (string)($meta['type'] ?? 'message') : 'unknown';
                if (!in_array($type, ['message','callback','start','bot_started'], true)) $type = 'unknown';
                $sender = (string)($row['sender_type'] ?? '');
                if (!in_array($sender, ['customer','manager','ai','system'], true)) $sender = 'system';
                if ($type === 'message') $selectionSources[$id] = ManagerSelectionLinks::inMessage($text, $id, $sender, $displayCreatedAt);
                $linkUnread = false;
                $linksRedacted = false;
                if ($type === 'callback') $text = self::callbackText($text);
                else $text = self::safeText($text, $linkUnread, $linksRedacted);
                $attachments = is_array($meta['attachments'] ?? null) ? $meta['attachments'] : [];
                // Reply/forward content is not silently substituted for the
                // speaker's own text; absent media/quotes remain unread evidence.
                $mediaUnread = $attachments !== [] || !empty($meta['linked_message']);
                $projected[] = ['id'=>$id, 'sender_type'=>$sender, 'text'=>$text,
                    'event_type'=>$type, 'created_at'=>$displayCreatedAt,
                    'media_unread'=>$mediaUnread, 'links_redacted'=>$linksRedacted,
                    'selections_link_unread'=>$linkUnread];
                // Hash source edits even when redaction makes two projections
                // identical. Raw metadata/identities are never returned or logged.
                $source[] = [$id, (string)$row['direction'], (string)$row['sender_type'],
                    (string)$row['text'], (string)$row['created_at'], hash('sha256', $raw)];
            }
            $incomplete = !empty($detail['history']['has_more']) || $metadataIncomplete;
            $messages = [];
            $remaining = self::MAX_TEXT_CHARACTERS;
            for ($i=count($projected)-1; $i>=0; --$i) {
                $message = $projected[$i];
                $length = self::length($message['text']);
                if ($length > $remaining) {
                    $incomplete = true;
                    if ($messages === []) {
                        $message['text'] = self::suffix($message['text'], $remaining);
                        $message['text_truncated'] = true;
                        $messages[] = $message;
                    }
                    break;
                }
                $messages[] = $message;
                $remaining -= $length;
            }
            $messages = array_reverse($messages);
            $selectionLinks = [];
            foreach ($messages as $message) if (empty($message['text_truncated'])) {
                array_push($selectionLinks, ...($selectionSources[$message['id']] ?? []));
            }
            $context = ['conversation_id'=>$conversationId, 'as_of_message_id'=>$latest,
                'messages'=>$messages, 'history_incomplete'=>$incomplete,
                'media_unread'=>in_array(true, array_column($messages, 'media_unread'), true),
                'selections_link_unread'=>in_array(true, array_column($messages, 'selections_link_unread'), true)];
            $hotelIntent = SourceHotelIntentService::projection($conversationId);
            if ($hotelIntent) $context['hotel_request_intent'] = $hotelIntent;
            $knowledge = ManagerCompanyKnowledge::forProject((string)$conversation['project_key']);
            $references = ManagerAiDraftReferenceContext::capture($pdo,$conversation,$context);
            $photos = ManagerAiDraftPhotoContext::capture($context,$actor,(string)$conversation['project_key'],
                (string)$conversation['channel'],$metadata,$references->forContext($context)['origin_posts']['current']??null);
            // Evidence continuity permits a ready pre-take draft to be reviewed
            // by its real new owner. Access/state remain freshly checked above.
            $referenceRevision=$references->revision($ghostTravel);
            $preparationRevision = hash('sha256', json_encode([
                'schema'=>'manager_waiting_preparation_v1',
                'conversation'=>array_intersect_key($conversation,array_flip(['id','project_key','source_id','channel'])),
                'source'=>$source, 'context'=>$context, 'company_knowledge'=>$knowledge->revision(),
                'selection_context_schema'=>1, 'reference_context'=>$referenceRevision,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            $revision = hash('sha256', json_encode([
                'schema'=>'manager_ai_draft_context_v2', 'actor'=>$actor,
                'role'=>(string)($manager['role'] ?? ''),
                'conversation'=>array_intersect_key($conversation, array_flip(['id','project_key','source_id','channel','status','manager_id'])),
                'source'=>$source, 'context'=>$context, 'company_knowledge'=>$knowledge->revision(), 'selection_context_schema'=>1,
                'reference_context'=>$referenceRevision,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            if ($waiting) $revision = $preparationRevision;
            $pdo->commit();
            $started = false;
            return ['ok'=>true, 'project_key'=>(string)$conversation['project_key'], 'context'=>$context, 'revision'=>$revision, 'preparation_revision'=>$preparationRevision, 'company_knowledge'=>$knowledge,
                'reference_context'=>$references, 'photo_context'=>$photos,
                'selection_sources'=>array_slice($selectionLinks, -41),
                'latest_message_id'=>$latest, 'history_incomplete'=>$incomplete, 'has_manager_reply'=>(bool)$detail['has_manager_reply']];
        } catch (Throwable $ignored) {
            // No SQL, source text, identity, metadata or provider payload in logs.
            return self::failure('context_unavailable');
        } finally {
            if ($started && $pdo instanceof PDO && $pdo->inTransaction()) {
                try { $pdo->rollBack(); } catch (Throwable $ignored) {}
            }
        }
    }

    private static function failure(string $error): array
    {
        return ['ok'=>false, 'error'=>$error];
    }

    private static function callbackText(string $text): string
    {
        $base = CallbackGeneration::base($text);
        $hotelChoice = SourceHotelIntentService::callback($base);
        if ($hotelChoice) return 'Нажата кнопка «'.($hotelChoice['choice']==='same'?'В этот отель':'Подобрать другой').'»; применение выбора проверяется по hotel_request_intent';
        $known = in_array($base, ['ai_start','search_options','start_search','manager_request',
            'manager_after_tours','phone_manual','show_tours','tours_checked','tours_found',
            'edit_params','restart','back_phone','back_check','pick_city_other','pick_country_other',
            'nights_other','back_pick_city','back_pick_country','finish'], true)
            || preg_match('/\A(?:pick_(?:city|country)_[1-9][0-9]{0,8}|adults_[1-6]|child_[0-3]|star_[1-5]|meal_(?:3|4|5|7|999)|nights_[0-9]{1,2}(?:_[0-9]{1,2})?|(?:edit|back)_(?:city|country|tourists|stars|meal|nights|date)|pick_date_[0-9]{2}\.[0-9]{2}\.[0-9]{4}|month_change_[0-9]{2}\.[0-9]{4})\z/D', $base) === 1;
        return $known ? 'Нажата кнопка: '.$base : 'Нажата кнопка; действие не распознано';
    }

    private static function safeText(string $text, bool &$selectionUnread, bool &$linksRedacted): string
    {
        return ManagerAiTextRedactor::redact($text, $selectionUnread, $linksRedacted);
    }

    private static function length(string $text): int
    {
        return function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : (int)preg_match_all('/./us', $text);
    }

    private static function suffix(string $text, int $length): string
    {
        if ($length <= 0) return '';
        if (function_exists('mb_substr')) return mb_substr($text, -$length, null, 'UTF-8');
        $characters = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);
        return implode('', array_slice($characters ?: [], -$length));
    }
}
