<?php
declare(strict_types=1);

require_once __DIR__.'/ManagerAiTextRedactor.php';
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
            if ($pending) return 'Ролик ещё обрабатывается. Если у вас есть название отеля, можно написать его здесь.';
            return $previousFailed
                ? 'Этот ролик тоже не удалось открыть. Для поиска подойдёт название отеля или курорта.'
                : 'Не удалось открыть видео. Можно прислать сам файл или кадр с названием отеля.';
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
        $fact=self::fact($choice,$videos);
        $price=preg_match('/\b(?:цен[ауые]|стоит|стоимость|поч[её]м|сколько (?:за|будет|выйдет))\b/iu',$message);
        if ($price || ($choice['next']??'')==='price') {
            return trim($fact.' Актуальную стоимость нужно проверить на ваши даты и состав поездки.');
        }
        if ($fact==='') return 'По ролику не удалось надёжно определить место. Название отеля или кадр с вывеской помогут его найти.';
        $next=$choice['next']??'';
        if (preg_match('/\b(?:похож[а-яё]*|аналог[а-яё]*|подобн[а-яё]*)\b/iu',$message)) $next='similar';
        elseif (preg_match('/\b(?:именно (?:эт[оау]|туда)|только этот|(?:интересует|хочу|хотим|нужен)\s+(?:в )?(?:этот отель|сюда))/iu',$message)) $next='specific';
        elseif ($next==='choice' && str_contains($message,'?')) $next='check';
        if ($next==='preference' && ($forwarded || !$context['current'])) $next='check';
        return $fact.match ($next) {
            'check'=>' Условия в отеле на ваши даты нужно уточнить отдельно.',
            'identify'=>' По этим кадрам точно определить отель не получается.',
            'similar'=>' Похожие отели стоит сравнить по расположению, питанию и цене на ваши даты.',
            'specific'=>' Для этого варианта нужно проверить свободные номера и цену на ваши даты.',
            'preference'=>' Правильно понимаю, что это важно для вашего отдыха?',
            'choice'=>$context['current'] ? ' Рассмотреть именно этот вариант или подобрать похожие?' : '',
            default=>'',
        };
    }

    /** Never echo arbitrary model prose, a different clip, or an inferred hotel identity. */
    private static function fact(array $choice, array $videos): string
    {
        $index=$choice['index']??null;
        $source=$choice['source']??null;
        $detail=$choice['detail']??null;
        $topic=$choice['topic']??null;
        if (!is_int($index) || !isset($videos[$index]) || !in_array($source,['speech','screen_text','scenes'],true)
            || !is_string($detail) || strlen($detail)>150 || !in_array($topic,['name','feature'],true)) return '';
        $evidence=$videos[$index][$source]??'';
        if (!preg_match('/(?<![\pL\pN])'.preg_quote($detail,'/').'(?![\pL\pN])/u',$evidence,$found,PREG_OFFSET_CAPTURE)) return '';
        $before=substr($evidence,0,$found[0][1]);
        $after=substr($evidence,$found[0][1]+strlen($detail));
        if (preg_match('/\b(?:не|нет|без|возможно|наверное|похож)\b[^.?!\n]{0,60}$/iuD',$before)
            || preg_match('/\A\s*(?:[?]|(?:не|нет|отсутствует)\b)/iu',$after)) return '';
        if ($topic==='name') {
            // Capitalization does not distinguish an introduction or a signature from a hotel.
            if ($source==='scenes' || !preg_match('/\p{L}{2}/u',$detail)
                || preg_match('/\b(?:зовут|имя|фамили[яию]|отчеств[ао]|с вами|представлюсь|паспорт|мой номер|телефон|'
                    .'менеджер|гид|контакт|пишет|подпись|автор|name is|my name|i am|i\x27m|me llamo|contact)\b/iu',$evidence)
                || ($source==='speech' && !self::travelName($before,$detail))
                || !preg_match('/\A(?:\p{Lu}|\d{1,2})[\p{L}0-9’&\x27-]*(?: (?:[\p{Lu}0-9][\p{L}0-9’&\x27-]*|by|the|of|de|al|at|&)){0,7}\z/uD',$detail)
                || preg_match('/\d{4}|(?:\d\D*){5}|\A(?:отель|hotel|resort)\z|\b(?:не|нет|без|no|not)\b/iu',$detail)
                || preg_match('/инструкц|игнор|код|паспорт|парол|ссыл|звон|пришл|плат|рубл|оплат|гарант|менедж|брон|ввод|пишит|отправ|заполн|подпиш|подтверд|скидк|нажм|перейд|click|book\b|payment|password|ignore|send/iu',$detail)) return '';
        } else {
            $feature=self::feature($detail);
            if ($feature===null) return '';
            if ($source==='speech') return 'В ролике говорят про '.($feature==='первая линия' ? 'первую линию' : $feature).'.';
            if ($source==='scenes') {
                if (in_array($feature,['всё включено','первая линия'],true)) return '';
                return 'На кадрах, похоже, '.$feature.'.';
            }
        }
        return $source==='speech' ? 'В ролике упоминается «'.$detail.'».' : 'В кадре есть надпись «'.$detail.'».';
    }

    /** A transcript alone is not a trusted title. Require a clear travel reference. */
    private static function travelName(string $before, string $detail): bool
    {
        return preg_match('/\b(?:отель|гостиница|курорт|hotel|resort|inn|suites|residence|villas|spa|apartments)\b/iu',$detail)===1
            || preg_match('/\b(?:отел[ьеяюи]|гостиниц[аеуы]|курорт[ае]?|стран[аеу]|город[ае]?|остров[ае]?|'
                .'направлени[ея]|(?:летим|хотим|хочу|полететь|поехать|улететь|едем|планируем) (?:в|на))[\s«"—-]*\z/iu',$before)===1;
    }

    /** A scene can ground a visible feature, not a hotel name, distance, board plan or service guarantee. */
    private static function feature(string $detail): ?string
    {
        $value=mb_strtolower($detail,'UTF-8');
        if (preg_match('/\A(бассейн|аквапарк|пляж|риф|ресторан)(?:а|е|ом|ов|ы|и|ами|ах)?\z/uD',$value,$m)) return $m[1];
        return match ($value) {
            'горка','горки','горок','горками','горках'=>'горки',
            'море','спа','бунгало','детский клуб','первая линия','вид на море','песчаный пляж','галечный пляж',
            'бассейн с подогревом','крытый бассейн','водные горки','детский бассейн','пологий вход в море'=>$value,
            'все включено','всё включено'=>'всё включено',
            default=>null,
        };
    }
}
