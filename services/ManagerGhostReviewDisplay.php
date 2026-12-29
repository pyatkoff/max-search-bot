<?php
declare(strict_types=1);

require_once __DIR__.'/SourceQualificationPrompt.php';

/** Private human review of the verified, frozen answer and pre-answer packet. */
final class ManagerGhostReviewDisplay
{
    private const HIDDEN='[фрагмент скрыт]';

    private const HOTEL_WORD='/\b(?:hotel|resort|apartments|suites|residences|beach|palace|club)\b/i';

    /** A matching source permits masking the entire phrase, never disclosing it. */
    public static function maskedHotelDraft(string $draft,array $context): ?string
    {
        if(preg_match_all('~(?<![\p{L}\p{N}_@/-])[A-Za-z]+(?:\h+[A-Za-z]+)+(?![\p{L}\p{N}_@/-])~u',
            $draft,$matches,PREG_OFFSET_CAPTURE)!==1)return null;
        [$name,$offset]=$matches[0][0];
        // Reject partial matches within longer names, including mixed-case neighbours.
        if(strlen($name)>120||!preg_match('~\A[A-Z]{2,}(?: +[A-Z]{2,})+\z~D',$name)
            ||!preg_match(self::HOTEL_WORD,$name))return null;
        $phrase='~(?<![\p{L}\p{N}_@/-])'.preg_quote($name,'~').'(?![\p{L}\p{N}_@/-])~u';
        $posts=$context['origin_posts']??[];
        $post=$posts['current']??null;
        $matched=($posts['status']??null)==='available'&&is_array($post)&&empty($post['unavailable'])
            &&is_int($post['entry_id']??null)&&$post['entry_id']>0&&is_int($post['version_id']??null)&&$post['version_id']>0
            &&is_string($post['text']??null)&&preg_match($phrase,$post['text']);
        $after=substr($draft,$offset+strlen($name));
        if(!$matched&&preg_match('~\A\h+[1-5]\h*[*★⭐]~u',$after)){
            foreach($context['messages'] as $message){
                if($message['sender_type']==='customer'&&($message['event_type']??null)==='message'
                    &&preg_match($phrase,$message['text'])){
                    $matched=true;
                    break;
                }
            }
        }
        // A compound hotel may have no stars. Only extend a previously rejected
        // phrase, so existing v1 ballots keep their exact masked text and revision.
        $end='(?![\p{L}\p{N}_@/-]|\h*(?:&|[A-Za-z]))';
        if(!$matched&&!preg_match('~&\h*\z~u',substr($draft,0,$offset))
            &&preg_match('~\A +& +(?:SPA|CLUB|RESORT|SUITES)'.$end.'~u',$after,$tail)){
            $name.=$tail[0];
            if(strlen($name)>120)return null;
            $request='~(?<![\p{L}\p{N}_@/-])(?i:отел(?:[ьяюе]|ем))\h+'.preg_quote($name,'~').$end.'~u';
            foreach($context['messages'] as $message){
                if($message['sender_type']==='customer'&&($message['event_type']??null)==='message'
                    &&empty($message['text_truncated'])&&preg_match($request,$message['text'])){
                    $matched=true;
                    break;
                }
            }
        }
        if(!$matched)return null;
        // Keep the redactor's name/date adjacency check even if the suspect
        // name is also present in the frozen hotel description.
        $asName=substr_replace($draft,'[имя скрыто]',$offset,strlen($name));
        if(ManagerExternalBenchmarkTextRedactor::redactForExternalBenchmark($asName)===null)return null;
        $masked=substr_replace($draft,self::HIDDEN,$offset,strlen($name));
        return ManagerExternalBenchmarkTextRedactor::redactForExternalBenchmark($masked);
    }

    private static function click(string $raw,string $fallback): string
    {
        return match($raw){
            'Нажата кнопка «В этот отель»; применение выбора проверяется по hotel_request_intent'=>'Нажата кнопка «В этот отель»',
            'Нажата кнопка «Подобрать другой»; применение выбора проверяется по hotel_request_intent'=>'Нажата кнопка «Подобрать другой»',
            'Нажата кнопка «Даты поездки»','Нажата кнопка «Любой вылет»'=>$raw,
            'Старая кнопка периода'=>'Нажата устаревшая кнопка периода',
            default=>$fallback,
        };
    }

    /** A property heading must be part of a versioned post, never supplied by a chat participant. */
    private static function heading(array $post): string
    {
        if(!empty($post['unavailable'])||empty($post['version_id'])||empty($post['entry_id']))return '';
        $first=trim(preg_split('/\R/u',(string)($post['text']??''),2)[0]);
        if(!preg_match("/\A(?:✈️?\h*)?Туры в ([A-Za-z][A-Za-z &.'()-]{2,119})\z/uD",$first,$m))return '';
        $name=trim($m[1]);
        // Do not open the general uppercase-name filter for arbitrary free text.
        return preg_match(self::HOTEL_WORD,$name)?$name:'';
    }

    /** Emit a canonical bot prompt, never a free-form capture from the message. */
    private static function prompt(string $raw,string $hotel): ?string
    {
        $text=html_entity_decode($raw,ENT_QUOTES|ENT_HTML5,'UTF-8');
        if(!preg_match('/\A(?:Здравствуйте! 👋\n{1,2})?(?:Вас интересует тур в ([^\r\n]{1,180}) или подобрать другой отель\?|Помогу подобрать тур в ([^\r\n]{1,180})\.\n\n[^\r\n]+)\z/uD',$text,$m))return null;
        $name=$m[1]?:($m[2]??'');
        $greet=str_starts_with($text,'Здравствуйте!');
        $shown=$hotel!==''&&$name===$hotel?$hotel:'отель';
        $decode=static fn(string $s):string=>html_entity_decode($s,ENT_QUOTES|ENT_HTML5,'UTF-8');
        if($text===$decode(SourceQualificationPrompt::choiceText($name,$greet)))
            return $decode(SourceQualificationPrompt::choiceText($shown,$greet));
        foreach([['date'],['adults','children'],['adults'],['children'],['nights'],['child_ages'],['city'],['country'],[]] as $missing){
            if($text===$decode(SourceQualificationPrompt::text($missing,$name,$greet)))
                return $decode(SourceQualificationPrompt::text($missing,$shown,$greet));
        }
        return null;
    }

    public static function format(array $view,array $context,string $coverage,bool $maskedDraft): array
    {
        $origin=$context['origin_posts']['current']??[];
        $hotel=$maskedDraft?'':self::heading($origin);
        $gaps=[];
        if($maskedDraft)$gaps['draft']='Часть ответа скрыта для защиты личных данных.';
        if(!empty($context['history_incomplete']))$gaps['history']='Сохранена часть переписки.';
        if(!empty($context['media_unread'])||!empty($origin['media_unread'])||$coverage!=='text_only')
            $gaps['media']='Вложения не показаны.';
        if(!empty($context['selections_link_unread'])||!empty($context['selection_snapshots']))
            $gaps['selection']='Содержимое подборки недоступно.';
        if(!empty($origin['unavailable']))$gaps['post']='Публикация недоступна.';
        if(!empty($origin['text_truncated']))$gaps['truncated']='Часть текста сокращена.';
        if($hotel!==''&&str_contains($view['post']??'',self::HIDDEN)){
            // Validate the entire remainder with the normal redactor. No substitution in chat text.
            $post=$origin;
            $post['text']=substr($origin['text'],strpos($origin['text'],$hotel)+strlen($hotel));
            $safe=ManagerGhostAuditService::context(['messages'=>[],'origin_posts'=>['current'=>$post]])['origin_post'];
            if($safe&&$safe['text']!==self::HIDDEN){
                $view['post']=trim($safe['title']."\n".'Туры в '.$hotel.$safe['text']);
            }
        }
        if(str_contains($view['post']??'',self::HIDDEN))$gaps['post']='Часть публикации скрыта.';

        $index=0;
        foreach($context['messages'] as $message){
            if(!empty($message['text_truncated']))$gaps['truncated']='Часть текста сокращена.';
            if(!empty($message['media_unread']))$gaps['media']='Вложения не показаны.';
            if(!empty($message['selections_link_unread']))$gaps['selection']='Содержимое подборки недоступно.';
            $role=$message['sender_type']??'';
            $click=$role==='customer'&&($message['event_type']??'')==='callback';
            if(!$click&&(($message['event_type']??'')!=='message'||!in_array($role,['customer','manager','ai'],true)))continue;
            if(($view['messages'][$index]['role']??null)!==$role)throw new LogicException('review_projection_mismatch');
            $text=$view['messages'][$index]['text'];
            if($click){
                $text=self::click($message['text'],$text);
                if($text==='Клиент нажал кнопку')$gaps['button']='Не удалось определить, какую кнопку нажал турист.';
            }elseif($role==='ai'&&$text===self::HIDDEN){
                $text=self::prompt($message['text'],$hotel)??$text;
            }
            if($text===self::HIDDEN)$gaps['message']='Часть сообщений скрыта для защиты личных данных.';
            $view['messages'][$index++]['text']=$text;
        }
        $view['incomplete']=$gaps!==[];
        if($gaps)$view['gaps']=array_values($gaps);
        return $view;
    }
}
