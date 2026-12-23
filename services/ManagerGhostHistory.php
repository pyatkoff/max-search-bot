<?php
declare(strict_types=1);

require_once __DIR__.'/ManagerAiTextRedactor.php';
require_once __DIR__.'/ManagerSelectionLinks.php';
require_once __DIR__.'/CallbackGeneration.php';
require_once __DIR__.'/ManagerCallbackPresentationService.php';
require_once __DIR__.'/ConversationRecordClock.php';
require_once __DIR__.'/SourceHotelIntentService.php';
require_once __DIR__.'/NativeReviewEvidence.php';

/** Stable part of the private draft context. Call only inside the authorized scope. */
final class ManagerGhostHistory
{
    public const MAX_MESSAGES = 120;
    public const MAX_TEXT_CHARACTERS = 40000;
    private const MAX_BYTES = 262144;
    // Bump when changing the redactor, receipt, callback or row projection.
    public const VERSION = 3;
    private static ?array $generation=null;

    /** Reuse one projection only inside a single automatic call, including its final validation. */
    public static function duringGeneration(Closure $work): array
    {
        $outer=self::$generation;
        self::$generation=[];
        try{return $work();}
        finally{self::$generation=$outer;}
    }

    /** Same bounded window and manager HTML decoding as detail, without inbox/UI joins. */
    public static function window(PDO $pdo,int $cid,int $before=0): array
    {
        $q=$pdo->prepare('SELECT id,direction,sender_type,text,created_at,metadata_json FROM messages WHERE conversation_id=?'
            .($before>0?' AND id<?':'').' ORDER BY id DESC LIMIT '.(self::MAX_MESSAGES+1));
        $q->execute($before>0?[$cid,$before]:[$cid]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        $more=count($rows)>self::MAX_MESSAGES;
        if($more)array_pop($rows);
        return ['rows'=>array_reverse($rows),'more'=>$more,'latest'=>(int)($rows[0]['id']??0)];
    }

    /** The optional cache never supplies IDs, ordering, raw links, attachments, or authorization. */
    private static function cached(PDO $pdo,int $cid): array
    {
        try {
            $q=$pdo->prepare('SELECT payload,payload_sha256 FROM manager_ghost_history WHERE conversation_id=? AND version=? AND LENGTH(payload)<=?');
            $q->execute([$cid,self::VERSION,self::MAX_BYTES]);
            $row=$q->fetch(PDO::FETCH_ASSOC);
            if(!$row||!hash_equals($row['payload_sha256'],hash('sha256',$row['payload'])))return [];
            $data=json_decode($row['payload'],true,8,JSON_THROW_ON_ERROR);
            return is_array($data)&&count($data)<=self::MAX_MESSAGES?$data:[];
        } catch(Throwable $ignored){return [];}
    }

    /** Redact only new/changed rows. Keep canonical full-source revisions even for identical redactions. */
    public static function project(PDO $pdo,int $conversationId,array $window,bool $useCache): array
    {
        // All access, policy and current source reads happen again. Compare every
        // original field, not just the tip ID, before skipping JSON/redaction work.
        if($useCache&&self::$generation&&self::$generation['pdo']===$pdo
            &&self::$generation['conversationId']===$conversationId&&self::$generation['window']===$window)
            return self::$generation['result'];
        $cache=$useCache?self::cached($pdo,$conversationId):[];
        $latest=$window['latest'];
        $source=$metadata=$projected=$selectionSources=$keys=[];
        $periodHash=null;
        $staleClicks=[];
        $metadataIncomplete=false;
        $reused=0;
        foreach($window['rows'] as $row){
            $id=(int)$row['id'];
            $raw=$metadata[$id]=(string)($row['metadata_json']??'');
            $text=(string)$row['text'];
            if($row['sender_type']==='manager')$text=html_entity_decode($text,ENT_QUOTES|ENT_HTML5,'UTF-8');
            $entry=[$id,(string)$row['direction'],(string)$row['sender_type'],$text,(string)$row['created_at'],hash('sha256',$raw)];
            $source[]=$entry;
            $stored=$cache[$id]??null;
            // Bind the redacted projection to this precise source, including metadata.
            if(is_array($stored)&&($stored[1]['id']??null)===$id&&is_string($stored[1]['text']??null)
                &&($stored[0]??null)===hash('sha256',serialize([self::VERSION,$conversationId,$entry,$stored[1]]))){
                $message=$stored[1];
                $keys[$id]=$stored[0];
                ++$reused;
            }else{
                $message=self::message($id,$row,$raw,$text,$metadataIncomplete);
                $keys[$id]=hash('sha256',serialize([self::VERSION,$conversationId,$entry,$message]));
            }
            $projected[]=$message;
            // A callback is recorded before the controller accepts or rejects it.
            // Re-evaluate the surrounding keyboard even for cached rows. Older
            // prompts have no fingerprint and can only establish a labelled tap.
            if($row['direction']==='outbound'&&$row['sender_type']==='ai'&&str_contains($raw,'"period_button_hash"')){
                $meta=json_decode($raw,true,32);
                if(($meta['has_buttons']??false)===true)$periodHash=$meta['period_button_hash']??'';
            }
            if($periodHash!==null&&$message['event_type']==='callback'&&$row['direction']==='inbound'&&$row['sender_type']==='customer'){
                $base=CallbackGeneration::base($text);
                if(ManagerCallbackPresentationService::dateChoiceLabel($base)!==null){
                    if(!is_string($periodHash)||!hash_equals($periodHash,hash('sha256',substr($base,-32))))$staleClicks[$id]=true;
                    else $periodHash=''; // The same keyboard cannot change the confirmed choice.
                }
            }
            if($message['event_type']==='message'&&stripos($text,'qui-quo.ru')!==false){
                $selectionSources[$id]=ManagerSelectionLinks::inMessage($text,$id,$message['sender_type'],$message['created_at']);
            }
        }
        $incomplete = $window['more'] || $metadataIncomplete;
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

        // Only the normalized, bounded model history is eligible for storage.
        // Never reuse a truncated message if the window later shifts.
        $records=[];
        if(!$metadataIncomplete)foreach($messages as $message){
            // contact_phone can be a short local number. Never persist contact or unknown events.
            if(empty($message['text_truncated'])&&$message['event_type']!=='unknown')
                $records[$message['id']]=[$keys[$message['id']],$message];
        }
        // Cache only row-local facts. This shorter label depends on adjacent rows.
        if($staleClicks)foreach($context['messages'] as $i=>$message){
            if(isset($staleClicks[$message['id']]))$context['messages'][$i]['text']='Старая кнопка периода';
        }
        $result=compact('context','source','metadata','selectionLinks','records','reused');
        if($useCache&&self::$generation!==null)self::$generation=compact('pdo','conversationId','window','result');
        return $result;
    }

    public static function save(PDO $pdo,int $cid,int $latest,array $records): bool
    {
        if(!$records||$latest<1||$pdo->inTransaction())return false;
        $json=json_encode($records,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
        if(strlen($json)>self::MAX_BYTES)return false;
        $sql='INSERT INTO manager_ghost_history(conversation_id,latest_message_id,version,payload,payload_sha256) VALUES(?,?,?,?,?)';
        // Never let a delayed worker roll a newer cache back.
        $sql.=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'
            ? ' ON DUPLICATE KEY UPDATE payload=IF(latest_message_id<=VALUES(latest_message_id),VALUES(payload),payload),
                payload_sha256=IF(latest_message_id<=VALUES(latest_message_id),VALUES(payload_sha256),payload_sha256),
                version=IF(latest_message_id<=VALUES(latest_message_id),VALUES(version),version),
                latest_message_id=GREATEST(latest_message_id,VALUES(latest_message_id))'
            : ' ON CONFLICT(conversation_id) DO UPDATE SET payload=excluded.payload,payload_sha256=excluded.payload_sha256,
                version=excluded.version,latest_message_id=excluded.latest_message_id WHERE latest_message_id<=excluded.latest_message_id';
        $q=$pdo->prepare($sql);
        return $q->execute([$cid,$latest,self::VERSION,$json,hash('sha256',$json)]);
    }

    private static function message(int $id,array $row,string $raw,string $text,bool &$metadataIncomplete): array
    {
        $meta = $raw !== '' ? json_decode($raw, true, 32) : [];
        $validMetadata = is_array($meta);
        if (!$validMetadata) { $meta = []; $metadataIncomplete = true; }
        // SQL wall-clock bases are mixed historically. Only a canonical
        // server receipt establishes an instant for the reply context.
        $recordedAt = ConversationRecordClock::read($raw);
        $displayCreatedAt = $recordedAt === null ? (string)($row['created_at'] ?? '')
            : gmdate('Y-m-d\TH:i:s\Z', $recordedAt);
        if (preg_match('//u', $text) !== 1) throw new UnexpectedValueException('invalid_context_text');
        $type = $validMetadata ? (string)($meta['type'] ?? 'message') : 'unknown';
        if (!in_array($type, ['message','callback','start','bot_started'], true)) $type = 'unknown';
        $sender = (string)($row['sender_type'] ?? '');
        if (!in_array($sender, ['customer','manager','ai','system'], true)) $sender = 'system';
        $linkUnread = false;
        $linksRedacted = false;
        if ($type === 'callback') $text = self::callbackText($row);
        else $text = ManagerAiTextRedactor::redact($text, $linkUnread, $linksRedacted);
        $attachments = is_array($meta['attachments'] ?? null) ? $meta['attachments'] : [];
        // Reply/forward content is not silently substituted for the
        // speaker's own text; absent media/quotes remain unread evidence.
        $mediaUnread = $attachments !== [] || !empty($meta['linked_message']);
        return ['id'=>$id, 'sender_type'=>$sender, 'text'=>$text,
            'event_type'=>$type, 'created_at'=>$displayCreatedAt,
            'media_unread'=>$mediaUnread, 'links_redacted'=>$linksRedacted,
            'selections_link_unread'=>$linkUnread];
    }

    private static function callbackText(array $row): string
    {
        $unknown = 'Нажата кнопка; действие не распознано';
        if ($row['direction'] !== 'inbound' || $row['sender_type'] !== 'customer') return $unknown;
        $base = CallbackGeneration::base((string)$row['text']);
        // Validate the original wrapper before dropping its token. Only fixed country buttons have labels.
        if (CountryValueContract::fromCallbackPayload($base) !== null) {
            return NativeReviewEvidence::click((string)$row['text']) ? 'Нажата кнопка: '.$base : $unknown;
        }
        $dateChoice = ManagerCallbackPresentationService::dateChoiceLabel($base);
        if ($dateChoice !== null) return $dateChoice;
        $hotelChoice = SourceHotelIntentService::callback($base);
        if ($hotelChoice) return 'Нажата кнопка «'.($hotelChoice['choice']==='same'?'В этот отель':'Подобрать другой').'»; применение выбора проверяется по hotel_request_intent';
        $known = in_array($base, ['ai_start','search_options','start_search','manager_request',
            'manager_after_tours','phone_manual','show_tours','tours_checked','tours_found',
            'edit_params','restart','back_phone','back_check','pick_city_other','pick_country_other',
            'nights_other','back_pick_city','back_pick_country','finish'], true)
            || preg_match('/\A(?:pick_city_[1-9][0-9]{0,8}|adults_[1-6]|child_[0-3]|star_[1-5]|meal_(?:3|4|5|7|999)|nights_[0-9]{1,2}(?:_[0-9]{1,2})?|(?:edit|back)_(?:city|country|tourists|stars|meal|nights|date)|pick_date_[0-9]{2}\.[0-9]{2}\.[0-9]{4}|month_change_[0-9]{2}\.[0-9]{4})\z/D', $base) === 1;
        return $known ? 'Нажата кнопка: '.$base : $unknown;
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
