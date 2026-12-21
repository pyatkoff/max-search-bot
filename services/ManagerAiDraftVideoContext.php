<?php
declare(strict_types=1);

require_once __DIR__.'/ManagerAiTextRedactor.php';

/** Join optional, private observations to the already authorized message window.
 * Never mutate the transcript, its media flags, the history cache or trip facts.
 */
final class ManagerAiDraftVideoContext
{
    /** Cron skips pending media, while an event or open worker can await the existing analysis. */
    public static function awaitGhost(int $cid,int $input,bool $cron): ?bool
    {
        try{
            require_once __DIR__.'/TouristVideoContext.php';
            return TouristVideoContext::awaitGhost($cid,$input,$cron);
        }catch(Throwable $ignored){return null;}
    }

    public static function read(int $cid,int $input,string $text): ?array
    {
        require_once __DIR__.'/TouristVideoContext.php';
        return TouristVideoContext::forGhost($cid,$input,$text);
    }

    public static function stop(array $context): ?array
    {
        if(empty($context['video_context']['spoken_stop']))return null;
        return ['ok'=>true,'should_draft'=>false,'draft'=>null,'next_action'=>'no_contact',
            'reason'=>'В видеосообщении прозвучала просьба не писать.','checks'=>[],
            'evidence_message_ids'=>[$context['video_context']['items'][0]['message_id']],
            'history_incomplete'=>$context['history_incomplete'],'manager_promises'=>[]];
    }

    /** null = manual. A failed side read must not evict other context or prevent drafting. */
    public static function enrich(array $context,string $instructions,array $images,?bool $fast,callable $reader): array
    {
        $base=[$context,$instructions];
        try{
            $allowed=[];
            $start=(int)($context['request_profile']['boundary_message_id']??0);
            foreach($context['messages'] as $message){
                if($message['sender_type']!=='customer'||$message['id']<$start)continue;
                if(($message['event_type']??'message')!=='message'||preg_match('~^\s*/start(?:@|\s|$)~i',$message['text'])){
                    $allowed=[];
                    continue;
                }
                $allowed[$message['id']]=$message['text'];
            }
            if(!$allowed)return $base;
            $input=array_key_last($allowed);
            $video=$reader($context['conversation_id'],$input,$allowed[$input]);
            if(!is_bool($video['current']??null)||!is_array($video['items']??null)||!array_is_list($video['items']))return $base;
            $items=[];
            foreach($video['items'] as $item){
                $id=$item['message_id']??null;
                $status=$item['status']??null;
                if(!is_int($id)||!isset($allowed[$id])||!in_array($status,['ready','partial','pending','unavailable'],true))continue;
                $clean=['message_id'=>$id,'status'=>$status];
                if(in_array($item['origin']??null,['link','forward','attachment'],true))$clean['origin']=$item['origin'];
                foreach(['speech','screen_text','scenes'] as $field){
                    $text=$item[$field]??'';
                    if(!is_string($text)||strlen($text)>16384)continue 2;
                    $unread=$links=false;
                    $clean[$field]=in_array($status,['ready','partial'],true)
                        ?ManagerAiTextRedactor::redact($text,$unread,$links):'';
                }
                $items[]=$clean;
            }
            if(!$items||$video['current']!==in_array($input,array_column($items,'message_id'),true))return $base;
            require_once __DIR__.'/TouristVideoContext.php';
            $instructions.="\n\n".TouristVideoContext::instructions();
            $context['video_context']=['current'=>$video['current'],'items'=>$items];
            if($video['current'] && ($video['spoken_stop']??false)===true && $items[0]['message_id']===$input){
                $context['video_context']['spoken_stop']=true;
                return [$context,$instructions];
            }
            $body=$fast===null?ManagerDraftClient::requestBody($instructions,$context)
                :ManagerDraftClient::automaticBody($instructions,$context,[],$fast);
            $bytes=strlen(json_encode($body,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
            if($bytes>ManagerDraftClient::MAX_REQUEST_BYTES)return $base;
            if($images){
                $full=$fast===null?ManagerDraftClient::requestBody($instructions,$context,$images)
                    :ManagerDraftClient::automaticBody($instructions,$context,$images,$fast);
                if(strlen(json_encode($full,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR))
                    >ManagerDraftClient::MAX_REQUEST_BYTES+ManagerDraftClient::MAX_IMAGE_REQUEST_BYTES)return $base;
            }
            return [$context,$instructions];
        }catch(Throwable $ignored){return $base;}
    }
}
