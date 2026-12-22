<?php
declare(strict_types=1);

require_once __DIR__.'/ManagerAiTextRedactor.php';
require_once __DIR__.'/TouristVideoFeature.php';
require_once dirname(__DIR__).'/ai/AiRouter.php';

/** Read-only advice. A video (especially a forwarded ad) cannot modify the trip. */
final class TouristVideoAdvice
{
    /** No private URL, phone or email is needed to interpret the question. */
    public static function caption(string $text): string
    {
        $selection=$links=false;
        $text=preg_replace('~(?:https?://|www\.)\S+~iu',' ', $text) ?? '';
        return trim(ManagerAiTextRedactor::redact($text,$selection,$links));
    }

    /** Return false only when the ordinary dialogue should continue. */
    public static function handle($chatId, string $text, bool $current, bool $forwarded): bool
    {
        $stop=preg_match('/\b(?:стоп|отписаться|не (?:пишите|писать|беспокойте|беспокоить|отвечайте|нужно ничего)|прекратите)\b/iu',$text);
        if ($current && $stop) return true;
        try {
            $context=TouristVideoContext::forBot($chatId);
            if(!empty($context['post_only'])){
                // Checking a public post takes time. Revalidate before allowing even a
                // regular text turn. Never qualify a tourist from a forwarded caption.
                if($stop || !TouristVideoContext::botCurrent($chatId))return true;
                // DialogueController already removed a Telegram forward's caption.
                // MAX supplies the tourist's own comment separately.
                if($text!=='')return false;
                IntegrationRegistry::messenger()->send($chatId,'Что вас заинтересовало в публикации?');
                return true;
            }
            if (!$context || empty($context['items'])) return $current;
            if ($stop || !TouristVideoContext::botCurrent($chatId)) return true;
            $reply=self::reply(self::caption($text),$context,$forwarded);
            if (TouristVideoContext::botCurrent($chatId)) {
                IntegrationRegistry::messenger()->send($chatId,htmlspecialchars($reply,ENT_NOQUOTES|ENT_SUBSTITUTE,'UTF-8'));
            }
            // Never route an uncertain delivery into another customer send.
            return true;
        } catch (Throwable $ignored) {
            return true;
        }
    }

    private static function reply(string $message, array $context, bool $forwarded): string
    {
        $items=$context['items'];
        $id=$items[0]['message_id'];
        $previousFailed=false;
        $pending=false;
        $videos=[];
        foreach ($items as $item) {
            // Older items can explain a repeated failure, never replace a new clip.
            if ($item['message_id']!==$id) {
                if ($item['status']==='unavailable') $previousFailed=true;
                continue;
            }
            if ($item['status']==='pending') $pending=true;
            if (!in_array($item['status'],['ready','partial'],true)) continue;
            if(in_array($item['origin']??null,['link','forward'],true))$forwarded=true;
            $videos[]=array_intersect_key($item,array_flip(['status','speech','screen_text','scenes','origin']));
        }
        if (!$videos) {
            if ($pending) return 'Ролик ещё обрабатывается. Что в нём вас заинтересовало?';
            return $previousFailed
                ? 'Этот ролик тоже не открылся. Расскажите в двух словах, что именно вы хотите найти.'
                : 'Не удалось открыть видео. Можно прислать сам файл или кадр с нужной деталью.';
        }

        try {
            $choice=AiRouter::videoAdvice($message,$videos,$forwarded);
        } catch (Throwable $ignored) {
            $choice=['_error'=>'unavailable'];
        }
        // Only a transport failure can use the entire, unambiguous hotel caption.
        // A refusal, an empty decision and an unsafe extract stay empty.
        if (count($videos)===1 && is_string($choice['_error']??null)
            && preg_match('/\A(?:CURL_\d+|HTTP_5\d\d|unavailable)\z/D',$choice['_error'])
            && preg_match('/(?:\b(?:Hotel|Resort|Отель) \p{L}|\p{L} (?:Hotel|Resort|Отель)\b)/iu',$videos[0]['screen_text']??'')) {
            $choice=['index'=>0,'source'=>'screen_text','topic'=>'name','detail'=>$videos[0]['screen_text']];
        }
        $fact=self::facts($choice,$videos);
        $price=preg_match('/\b(?:цен[ауые]|сколько стоит|стоимость|поч[её]м|сколько (?:за|будет|выйдет))\b/iu',$message);
        if ($price || ($choice['next']??'')==='price') {
            return trim($fact.' Актуальную стоимость нужно проверить на ваши даты и состав поездки.');
        }
        if ($fact==='') {
            if(preg_match('/\b(?:название|называется|что за)\b.*\b(?:отел[ья]|гостиниц[аы])\b/iu',$message)){
                return 'По этому ролику не удаётся установить название отеля. Есть кадр с вывеской?';
            }
            return $message===''
                ? 'Что вас заинтересовало в ролике?'
                : 'По этому видео не могу уверенно ответить. Подскажите, на какой момент обратить внимание?';
        }
        $next=$choice['next']??'';
        if (preg_match('/\b(?:подберите|хочу|нуж[а-яё]+|ищу|интересу[а-яё]+)\b.*\b(?:похож[а-яё]*|аналог[а-яё]*|подобн[а-яё]*)\b/iu',$message)) $next='similar';
        elseif (preg_match('/\b(?:именно (?:эт[оау]|туда)|только этот|(?:интересует|хочу|хотим|нужен)\s+(?:в )?(?:этот отель|сюда))/iu',$message)) $next='specific';
        elseif ($next==='identify' && preg_match('/\b(?:отел[ья]|гостиниц[аы])\b/iu',$message)) return $fact.' Название отеля подтвердить не удалось.';
        elseif ($message!=='' || !$context['current'])return $fact;
        elseif ($next==='preference' && $forwarded)return $fact;
        elseif ($next==='specific'||$next==='similar')$next='choice';
        return $fact.match ($next) {
            'similar'=>' Похожие отели стоит сравнить по расположению, питанию и цене на ваши даты.',
            'specific'=>' Для этого варианта нужно проверить свободные номера и цену на ваши даты.',
            'preference'=>' Правильно понимаю, что это важно для вашего отдыха?',
            'choice'=>' Что вас заинтересовало в этом варианте?',
            default=>'',
        };
    }

    /** A compound question can need several observations from the same clip.
     * Validate every extract, including any optional secondary evidence. */
    private static function facts(array $choice,array $videos): string
    {
        $first=self::fact($choice,$videos);
        if(!$first)return '';
        [$kind,$label]=$first;
        $groups=[$kind=>[$label]];
        $also=$choice['also']??[];
        if(is_array($also)&&array_is_list($also)){
            foreach(array_slice($also,0,2) as $extra){
                if(!is_array($extra)||($extra['index']??$choice['index'])!==$choice['index'])continue;
                $part=self::fact(['index'=>$choice['index']]+$extra,$videos);
                if(!$part)continue;
                [$kind,$label]=$part;
                if(!in_array($label,$groups[$kind]??[],true))$groups[$kind][]=$label;
            }
        }
        $sentences=[];
        foreach($groups as $kind=>$labels){
            if($kind==='sentence'){
                array_push($sentences,...$labels);
                continue;
            }
            $last=array_pop($labels);
            $list=$labels?implode(', ',$labels).' и '.$last:$last;
            $sentences[]=match($kind){
                'visible'=>'В кадре '.$list.'.',
                'text'=>($labels?'На видео видны надписи ':'На видео есть надпись ').$list.'.',
                'speech'=>($labels?'В ролике упоминаются ':'В ролике упоминается ').$list.'.',
            };
        }
        return implode(' ',$sentences);
    }

    /** Never echo arbitrary model prose, a different clip, or an inferred hotel identity. */
    private static function fact(array $choice, array $videos): ?array
    {
        $index=$choice['index']??null;
        $source=$choice['source']??null;
        $detail=$choice['detail']??null;
        $topic=$choice['topic']??null;
        if (!is_int($index) || !isset($videos[$index]) || !in_array($source,['speech','screen_text','scenes'],true)
            || !is_string($detail) || $detail==='' || strlen($detail)>150 || !in_array($topic,['name','feature'],true)) return null;
        $evidence=$videos[$index][$source]??'';
        if($topic==='feature'){
            $match=TouristVideoFeature::match($detail,$source,$evidence);
            if(!$match)return null;
            [$feature,$actual,$offset]=$match;
        }else{
            if(!preg_match('/(?<![\pL\pN])'.preg_quote($detail,'/').'(?![\pL\pN])/u',$evidence,$found,PREG_OFFSET_CAPTURE))return null;
            [$actual,$offset]=$found[0];
        }
        $before=substr($evidence,0,$offset);
        $after=substr($evidence,$offset+strlen($actual));
        if (preg_match('/\b(?:не|нет|без|вместо|кроме|до|возможно|наверное|вряд ли|похож\p{L}*|якобы|отсутству\p{L}+)\b[^.?!\n]*$/iuD',$before)
            || preg_match('/\A[^.?!\n]*\?/u',$after)
            || preg_match('/\A[^.?!,;\n]*\b(?:не|нет|отсутству\p{L}+|закрыт\p{L}*)\b/iu',$after)) return null;
        if($source==='scenes' && preg_match('/\A[^.?!,;\n]*\b(?:км|метр\p{L}*|километр\p{L}*|минут\p{L}*)\b/iu',$after))return null;
        if ($topic==='name') {
            // Capitalization does not distinguish an introduction or a signature from a hotel.
            if ($source==='scenes' || !preg_match('/\p{L}{2}/u',$detail)
                || preg_match('/\b(?:зовут|имя|фамили[яию]|отчеств[ао]|с вами|представлюсь|паспорт|мой номер|телефон|'
                    .'менеджер|гид|контакт|пишет|подпись|автор|name is|my name|i am|i\x27m|me llamo|contact)\b/iu',$evidence)
                || preg_match('/\A[\s,«»"—-]*(?:рассказ|говори|сообщ|сказ|представ|показ|объясн|поделил|приглас|позвон|встрет|приветств)/iu',$after)
                || ($source==='speech' && !self::travelName($before,$detail,$after))
                || !preg_match('/\A(?:\p{Lu}|\d{1,2})[\p{L}0-9’&\x27-]*(?: (?:[\p{Lu}0-9][\p{L}0-9’&\x27-]*|by|the|of|de|al|at|&)){0,7}\z/uD',$detail)
                || preg_match('/\d{4}|(?:\d\D*){5}|\A(?:отель|hotel|resort)\z|\b(?:не|нет|без|no|not)\b/iu',$detail)
                || preg_match('/инструкц|игнор|код|паспорт|парол|ссыл|звон|пришл|плат|рубл|оплат|гарант|менедж|брон|ввод|пишит|отправ|заполн|подпиш|подтверд|скидк|нажм|перейд|click|book\b|payment|password|ignore|send/iu',$detail)) return null;
            if($source==='speech' && preg_match('/\bв столице\s+\z/iuD',$before)){
                return ['sentence','Автор говорит о столице '.$detail.'.'];
            }
            if($source==='speech' && preg_match('/\bв\s+\z/iuD',$before)
                && preg_match('/\A\s+я (?:поселился|поселилась|остановился|остановилась)\b/iu',$after)){
                return ['sentence','Автор рассказывает о проживании в '.$detail.'.'];
            }
        } else {
            if ($source==='scenes')return ['visible',$feature];
            if (str_starts_with($feature,'возврат '))return ['sentence','В ролике обсуждают '.$feature.'. По видео нельзя подтвердить действующие сроки и правила возврата.'];
            if (str_ends_with($feature,'местный номер'))return ['sentence',($source==='speech'?'Автор упоминает ':'В титрах указан ').$feature.'.'];
        }
        return [$source==='speech'?'speech':'text','«'.$actual.'»'];
    }

    /** A transcript alone is not a trusted title. Require a clear travel reference. */
    private static function travelName(string $before, string $detail,string $after): bool
    {
        return preg_match('/\b(?:отель|гостиница|курорт|hotel|resort|inn|suites|residence|villas|spa|apartments)\b/iu',$detail)===1
            || (preg_match('/\bв\s+\z/iuD',$before) && preg_match('/\A\s+(?:я |мы )?(?:поселил(?:ся|ась|ись)|остановил(?:ся|ась|ись))\b/iu',$after))
            || preg_match('/\b(?:отел[ьеяюи]|гостиниц[аеуы]|курорт[ае]?|стран[аеу]|город[ае]?|столиц[аеуы]|аэропорт[аеу]?|остров[ае]?|'
                .'направлени[ея]|(?:летим|хотим|хочу|полететь|поехать|улететь|едем|планируем) (?:в|на))[\s«"—-]*\z/iu',$before)===1;
    }

}
