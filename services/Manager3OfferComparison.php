<?php
declare(strict_types=1);
require_once __DIR__.'/Manager3IdeaOutreach.php';
require_once __DIR__.'/Manager3IdeaInterest.php';
require_once __DIR__.'/ManagerSelectionOfferChoice.php';
require_once __DIR__.'/ManagerSentSelectionSnapshot.php';
require_once __DIR__.'/DateParser.php';

/** Private comparison of one delivered selection and its request. No text,
 * amounts, route or permission to contact the customer leave this projection. */
final class Manager3OfferComparison
{
    /** A possible selection counts even when we cannot safely recover a price.
     * A manager's promise to send one later does not. Never follow a link. */
    public static function candidate(string $text): bool
    {
        if (str_contains($text,'📅') && str_contains($text,'🔥')) return true;
        if (strlen($text)>32768 || !preg_match('//u',$text)) return false;
        if (ManagerSentSelectionPage::eligible($text)) return true;
        if (preg_match('~https?://\S+~iu',$text) && preg_match('~\bподборк\pL*\b~iu',$text)) return true;
        $hotel=preg_match('~🌴|🏨|[1-5]\h*[*★⭐]|\bотель\b~iu',$text);
        return $hotel && preg_match('~📅|\d{1,2}[./]\d{1,2}~u',$text)
            && preg_match('~🔥|₽|руб|\bRUB\b|\d\h*ноч(?:ь|и|ей)\b~iu',$text)===1;
    }

    /** A locally bound page is a distinct source from a delivered native
     * card. Strip unknown-basis display amounts before any comparison. */
    public static function snapshotOptions(array $snapshot): array
    {
        if (!ManagerSentSelectionPage::valid($snapshot)) return [];
        foreach ($snapshot['offers'] as &$row) {
            if ($row['amount']===null) $row['display_rub']=null;
        }
        return ['page'=>$snapshot];
    }

    /**
     * @param list<array{id:int,role:string,text:string,at:?int,verified?:bool,offer?:bool,questionnaire_only?:bool,options?:array}> $turns
     * @return array{offer_id:int,status:string,fresh:bool,fit?:string,days?:int,gap?:string}|array{}
     */
    public static function evaluate(array $turns,int $now): array
    {
        $offer=null;
        $invalid=[];
        $previous=$last=0;
        foreach ($turns as $i=>$turn) {
            $at=$turn['at'] ?? null;
            $id=$turn['id'] ?? null;
            $role=$turn['role'] ?? null;
            $text=$turn['text'] ?? null;
            if (!is_int($id) || $id<=$previous || !is_string($text)
                || !in_array($role,['manager','customer','ai','system'],true)) return [];
            if ($role==='manager' && (!empty($turn['offer']) || self::candidate($text))) $offer=$i;
            if ((array_key_exists('verified',$turn) && $turn['verified']!==true) || !is_int($at) || $at<946684800 || $at>$now || $at<$last
                || strlen($text)>($role==='manager'?32768:4096) || !preg_match('//u',$text)) $invalid[$i]=true;
            if (is_int($at)) $last=max($last,$at);
            $previous=$id;
        }
        if ($offer===null) return [];
        $message=$turns[$offer];
        $result=static fn(string $status):array=>['offer_id'=>$message['id'],'status'=>$status,'fresh'=>false];
        if (isset($invalid[$offer]) || !empty($message['questionnaire_only'])) return $result('unverified');
        $sent=$message['at'];
        $page=null;
        if (array_key_exists('options',$message)) {
            // Only the history adapter can assert a verified publication.
            if (($message['offer'] ?? false)!==true || ($message['verified'] ?? false)!==true) return $result('unverified');
            $body=null;
            if (isset($message['options']['page'])) {
                $page=$message['options']['page'];
                if (!ManagerSentSelectionPage::eligible($message['text']) || !ManagerSentSelectionPage::valid($page)
                    || $page['observed_at_unix']<$sent || $page['observed_at_unix']>$now
                    || $page['observed_at_unix']-$sent>ManagerSentSelectionSnapshot::MAX_AGE_SECONDS) return $result('unverified');
                for ($i=$offer+1;$i<count($turns);++$i) {
                    if ($turns[$i]['role']!=='customer') continue;
                    if (isset($invalid[$i]) || $turns[$i]['at']<$page['observed_at_unix']) return $result('unverified');
                    break;
                }
                $options=[];
                foreach ($page['offers'] as $entry) {
                    if ($entry['date_from']===null) return $result('no_options');
                    $options[]=['departure'=>(new DateTimeImmutable($entry['date_from'],new DateTimeZone('Europe/Moscow')))->getTimestamp(),
                        'city_key'=>Manager3OfferGap::cityKey($entry['departure'] ?? ''),'destination'=>null]+$entry;
                }
            } else $options=self::cards($message['options'],$sent);
        } else {
            $body=self::body($message['text'],$sent);
            $options=Manager3IdeaOutreach::comparisonOptions($body,$sent);
            // Dropping one incomplete option changes ordinals and can turn a
            // plausible alternative into an apparent mismatch across the batch.
            if (count($options)!==substr_count($body,'🔥') || count($options)!==substr_count($body,'📅')) return $result('no_options');
        }
        if (!$options) return $result('no_options');
        if (max(array_column($options,'departure'))<=$now) return $result('expired');
        $fresh=$now-$sent<Manager3IdeaValue::ACTIVITY_WINDOW;
        $wanted=self::request($turns,$offer,$invalid,$now,$fresh);
        if ($wanted===null) return $result('unverified');
        $known=(bool)$wanted;
        $pick=null;
        for ($i=$offer+1;$i<count($turns);++$i) {
            $t=$turns[$i];
            if (isset($invalid[$i]) || !empty($t['questionnaire_only'])) return $result('unverified');
            $text=$t['text'];
            if ($t['role']==='manager') {
                if (preg_match('~\b(?:нет мест|мест нет|снят\pL* с продажи|не ?актуальн\pL*|распродан\pL*|аннулир\pL*|цена изменилась)\b~iu',$text)) {
                    return $result('changed');
                }
                continue;
            }
            if ($t['role']==='ai' && self::prompt($text)) return $result('changed');
            if ($t['role']!=='customer') continue;
            if (self::reset($text)) return $result('changed');
            $interest=Manager3IdeaInterest::classify($text,[]);
            if (in_array($interest,['price','pause'],true) || preg_match('~\b(?:подумать|посоветуюсь|дороговато|подумаем|возможно,? позже)\b~iu',$text)) $fresh=false;
            if ($page!==null && preg_match('~\A(?:(?:бронируем|бер[её]м|подходит|выбрали)\h+)?(?:первый|второй|третий|четв[её]ртый|пятый|последний|№?\d{1,2})(?:[.!?])?\z~iu',trim($text))) return $result('changed');
            if (preg_match('~\b(?:первый|второй|третий|четв[её]ртый|пятый|последний|\d{1,2}-?й?)\h+(?:вариант|отель|тур)\b'
                .'|\bвариант\h*№?\h*\d|(?:нравится|понравил\pL*|выбрал\pL*|бронируем).{0,30}[a-z]{3}~iu',$text)) {
                if (preg_match('~\b(?:не|нет|если|либо|или)\b~iu',$text)) return $result('changed');
                $quoted=$page['offers'] ?? ($body===null ? $options : ManagerSelectionPackagePrice::parse($body));
                if (array_column($quoted,'amount')!==array_column($options,'amount')) return $result('changed');
                // The shared conservative resolver otherwise sees the
                // letters «не понрав» inside the affirmative «мне понравился».
                $choice=ManagerSelectionOfferChoice::index(preg_replace('~\bмне\h+(?=понрав)~iu','',$text),$quoted,$page['ordinal_safe'] ?? true,false);
                if ($choice===null || ($pick!==null && $pick!==$choice)) return $result('changed');
                $pick=$choice;
            }
            // A missing party can be confirmed after delivery. A new
            // itinerary or contradictory party requires another quote.
            $extra=self::criteria($text,$t['at']);
            foreach (['adults','children'] as $name) {
                if (isset($extra[$name]) && !isset($wanted[$name])) $wanted[$name]=$extra[$name];
            }
            if (array_diff_assoc($extra,$wanted) || preg_match('~\b(?:поменя\pL*|измен\pL*|друг\pL* (?:дат\pL*|отел\pL*|стран\pL*)'
                .'|пересчит\pL*|подешевле|дешевле|не подход\pL*|добавить реб[её]нка|а если)\b~iu',$text)) {
                $out=$result('changed');
                if ($i===count($turns)-1 && self::dateGap($text,$extra,$options,$now)) $out['gap']='date';
                return $out;
            }
        }
        if (!$known) return $result('no_request');
        if (isset($wanted['destination'],$wanted['resort'])) self::regions($wanted,$options,$body);
        if ($pick!==null) $options=[$options[$pick]];
        if ($page!==null) {
            $fit=self::pageFit($wanted,$options,$now);
            if (!$fit) return $result('no_options');
            if ($fit==='expired') return $result('expired');
            return ['fit'=>$fit==='incomplete'?'partial':$fit,
                'fresh'=>$fresh && empty($wanted['unresolved']) && $fit!=='incomplete']+$result('compared');
        }
        $fit=Manager3TripFit::compare($wanted,$options,$now);
        if (!$fit) return $result('expired');
        if ($fit['fit']==='unknown') return $result('no_request');
        if ($fit['fit']==='match' && isset($wanted['return_by'])) {
            // Hotel nights alone can prove that a stay is too long. They
            // cannot prove the time of a return flight or grant extra time.
            $possible=array_filter($options,static fn(array $o):bool=>$o['departure']+$o['nights']*86400<=$wanted['return_by']);
            $short=Manager3TripFit::compare($wanted,$possible,$now);
            if (($short['fit'] ?? null)==='match') $fit=$short;
            else $fit['fit']='partial';
        }
        $out=['fresh'=>$fresh && empty($wanted['unresolved']),'fit'=>$fit['fit']]+$result('compared');
        if ($out['fresh'] && $fit['fit']==='match' && isset($wanted['from'])) {
            $day=(new DateTimeImmutable('@'.$now))->setTimezone(new DateTimeZone('Europe/Moscow'))->setTime(0,0);
            $out['days']=intdiv($fit['departure']-$day->getTimestamp(),86400);
        }
        return $out;
    }

    /** No invented total or destination for a partial page. Keep all
     * criteria on a single variant, including variants of the same hotel. */
    private static function pageFit(array $request,array $options,int $now): ?string
    {
        $live=$partial=$incomplete=$conflict=$opaque=false;
        foreach ($options as $o) {
            if ($o['departure']<=$now) continue;
            $live=true;
            $good=$bad=0;
            $unknown=isset($request['destination']);
            foreach (['city_key','adults','children'] as $key) {
                if (!isset($request[$key])) continue;
                if (!isset($o[$key])) $unknown=true;
                elseif ($request[$key]!==$o[$key]) {
                    $conflict=true;
                    continue 2;
                } else ++$good;
            }
            if (isset($request['from'])) {
                if ($o['departure']>=$request['from'] && $o['departure']<=$request['until']) ++$good;
                else ++$bad;
            }
            if (isset($request['min_nights'])) {
                if ($o['nights']===null) $unknown=true;
                elseif ($o['nights']>=$request['min_nights'] && $o['nights']<=$request['max_nights']) ++$good;
                else ++$bad;
            }
            if (isset($request['return_by'])) {
                if ($o['nights']===null) $unknown=true;
                elseif ($o['departure']+$o['nights']*86400>$request['return_by']) ++$bad;
            }
            if (isset($request['budget'])) {
                if ($o['amount']===null) $unknown=true;
                elseif ($o['amount']<=$request['budget']) ++$good;
                else ++$bad;
            }
            if ($good && !$bad && !$unknown && empty($request['unresolved'])
                && (isset($request['min_nights']) || isset($request['budget']) || ($good>1 && isset($request['from'])))) return 'match';
            if ($good && $bad) $partial=true;
            elseif ($good && $unknown) $incomplete=true;
            elseif ($bad) $conflict=true;
            else $opaque=true;
        }
        return match(true) {
            !$live=>'expired',$incomplete=>'incomplete',$opaque=>null,$partial=>'partial',$conflict=>'mismatch',default=>null,
        };
    }

    /** A later direct request can invalidate the sent dates. This reason
     * does not transfer a prior price or probability to the new request. */
    private static function dateGap(string $text,array $extra,array $options,int $now): bool
    {
        if (!isset($extra['destination'],$extra['from'],$extra['until']) || $extra['from']<=$now
            || preg_match('~[?？]|\b(?:ли|может|возможно|наверное|прошл\pL*|обратно|верну\pL*|возвр\pL*|раньше)\b~iu',$text)
            || !preg_match('~\b(?:с|вылет|улететь|вылететь)\h+\d~iu',$text)) return false;
        foreach ($options as $o) {
            if ($o['destination']!==$extra['destination']
                || ($o['departure']>=$extra['from'] && $o['departure']<=$extra['until'])) return false;
        }
        return true;
    }

    /** Narrow only an already recognised destination, never infer a trip
     * from a hotel name or interpret two different resorts as one. */
    private static function resort(string $text): ?string
    {
        $text=strtr(mb_strtolower($text,'UTF-8'),['хургаду'=>'хургада','анталью'=>'анталья','паттайю'=>'паттайя',
            'аланию'=>'алания','аланьи'=>'алания','аланья'=>'алания','марса алам'=>'марса-алам','паттайе'=>'паттайя']);
        preg_match_all('~\b(?:шарм|хургада|марса-алам|белек|кемер|анталья|алания|сиде|пхукет|паттайя|дубай|шарджа|фуджейра|нячанг|фукуок)\b~u',$text,$hits);
        $names=array_unique($hits[0]);
        return count($names)===1 ? $names[0] : null;
    }

    /** A country's match cannot alone satisfy a named resort. A route
     * without the corresponding resort remains unknown, not a conflict. */
    private static function regions(array &$wanted,array &$options,?string $body): void
    {
        preg_match_all('~^\h*✈\x{fe0f}?[^\r\n→]+→\h*([^\r\n]+)$~mu',str_replace("\r",'',$body ?? ''),$routes);
        foreach ($options as $i=>&$option) {
            if ($option['destination']!==$wanted['destination']) continue;
            $route=$body===null ? ($option['resort'] ?? '') :
                match(count($routes[1])) { 1=>$routes[1][0],count($options)=>$routes[1][$i],default=>'' };
            $region=self::resort($route);
            $option['destination']=$region===null ? null : $option['destination'].'/'.$region;
        }
        $wanted['destination'].='/'.$wanted['resort'];
    }

    /** Do not infer price, date or ordinal position from a rendered caption.
     * A partial publication, a demo or a non-total invalidates the batch. */
    private static function cards(mixed $options,int $at): array
    {
        if (!is_array($options) || !array_is_list($options) || count($options)>20) return [];
        foreach ($options as $o) {
            if (!is_array($o) || !empty($o['is_demo']) || ($o['currency'] ?? 'RUB')!=='RUB'
                || ($o['price_qualifier'] ?? null)==='from' || !array_key_exists('destination',$o)
                || !Manager3TripFit::compare([],[$o],$at)) return [];
            foreach (['resort','destination','hotel','city_key','room','meal'] as $name) {
                if (isset($o[$name]) && (!is_string($o[$name]) || strlen($o[$name])>1024 || !preg_match('//u',$o[$name]))) return [];
            }
        }
        return $options;
    }

    /** A delivery footer is not a second travel date or another price. Drop
     * only an isolated stamp from the day of sending or the day before. */
    private static function body(string $text,int $sent): string
    {
        $text=html_entity_decode($text,ENT_QUOTES|ENT_HTML5,'UTF-8');
        if (preg_match('~\R\h*(\d{2}\.\d{2})\h*·\h*(?:[01]\d|2[0-3]):[0-5]\d\s*\z~u',$text,$m)) {
            $at=(new DateTimeImmutable('@'.$sent))->setTimezone(new DateTimeZone('Europe/Moscow'));
            if (!in_array($m[1],[$at->format('d.m'),$at->modify('-1 day')->format('d.m')],true)) return '';
            $text=substr($text,0,-strlen($m[0]));
        }
        $text=preg_replace('~\R\h*\*?Чтобы перейти по ссылке, добавьте, пожалуйста, мой телефон в контакты\*?\.?\s*\z~iu','',$text);
        return preg_replace('~^\h*(?:подробнее(?:\h+здесь)?|подробности|описание\h+тура)\h*:?\h*'
            .'(?:https://[a-z0-9./_?=&%#-]{3,512}|\[ссылка на подборку не прочитана\])\h*$~imu','',$text) ?? '';
    }

    private static function reset(string $text): bool
    {
        return str_starts_with(ltrim($text),'/')
            || in_array(Manager3TurnSignals::classify($text,[]),['declined','support'],true)
            || preg_match('~\b(?:купил[аи]?|забронировал[аи]?|отказ\pL*|отмен\pL*|не ?актуальн\pL*|не поедем|передумал\pL*'
                .'|не (?:из|в|на) |не (?:будем (?:бронировать|покупать|ехать)|нуж(?:но|ен|на|ны)|интерес\pL*|хочу|хотим|устраива\pL*|подход\pL*)'
                .'|на эти даты нет|(?:дат\pL*|план\pL*) (?:изменил\pL*|поменял\pL*)|(?:изменил\pL*|поменял\pL*) (?:дат\pL*|план\pL*)'
                .'|(?:друг\pL*|нов\pL*) (?:поездк\pL*|запрос\pL*|тур|дат\pL*|стран\pL*|отел\pL*)|для друзей|для родителей)\b~iu',$text)===1;
    }

    /** Only explicit customer facts can amend the active request. A change
     * of destination starts a separate trip, never a copy of earlier terms. */
    private static function criteria(string $text,int $at): array
    {
        if (preg_match('~[«»"“”>]|https?:|\b(?:либо|или|раньше|прошл\pL*|ранее|были|возможно|вместо|если|не(?! (?:более|больше)))\b~iu',$text)) {
            return [];
        }
        $text=self::normalize($text);
        $ask=Manager3TripFit::request($text,$at);
        $place=Manager3TripFit::destination($text);
        if ($place!==null) $ask+=self::place($text,$place);
        $origin=TravelNames::origin($text);
        if (($origin['kind'] ?? '')==='city') $ask['city_key']=Manager3OfferGap::cityKey($origin['catalog']);
        elseif ($origin) $ask['unresolved']=true;
        return $ask;
    }

    private static function normalize(string $text): string
    {
        $text=preg_replace('~\b(\d{1,2})(?=(?:января|февраля|марта|апреля|мая|июня|июля|августа|сентября|октября|ноября|декабря)\b)~iu','$1 ',$text);
        $text=preg_replace_callback('~\b(\d{1,2})\h+(янв|фев|мар|апр|июн|июл|авг|сен|сент|окт|ноя|дек)\b\.?~iu',
            static fn(array $m):string=>$m[1].' '.['янв'=>'января','фев'=>'февраля','мар'=>'марта','апр'=>'апреля',
                'июн'=>'июня','июл'=>'июля','авг'=>'августа','сен'=>'сентября','сент'=>'сентября','окт'=>'октября',
                'ноя'=>'ноября','дек'=>'декабря'][mb_strtolower($m[2],'UTF-8')],$text);
        $text=preg_replace('~\b(\d{1,2}\.\d{1,2}\.(?:20)?\d{2}|20\d{2})\h*г(?:ода)?\b\.?~iu','$1',$text);
        return preg_replace('~\b([1-9])\h*взр\.?(?=\h|,|$)~iu','$1 взрослых',$text);
    }

    private static function place(string $text,string $country): array
    {
        $region=self::resort($text);
        return ['destination'=>$country]+($region ? ['resort'=>$region] : []);
    }

    /** null means evidence was blocked, [] means verified but insufficient. */
    private static function request(array $turns,int $offer,array $invalid,int $now,bool &$fresh): ?array
    {
        $request=[];
        $first=$last=null;
        $restricted=false;
        for ($i=0;$i<$offer;++$i) {
            $row=$turns[$i];
            $at=$row['at'];
            if (isset($invalid[$i])) {
                $request=[];
                $restricted=true;
                continue;
            }
            if ($row['role']==='ai' && self::prompt($row['text'])) {
                $form=self::form($turns,$i,$offer,$invalid);
                $restricted=$form===null;
                $request=$form ?? [];
                $first=$at;
                $last=$turns[$i]['at'];
                continue;
            }
            if ($row['role']!=='customer') continue;
            $text=$row['text'];
            if (!empty($row['questionnaire_only']) || self::reset($text)) {
                $request=[];
                $restricted=!empty($row['questionnaire_only']);
                continue;
            }
            $fields=self::criteria($text,$at);
            if (!$fields) continue;
            if (!$request || $at-$last>86400 || $at-$first>2*86400
                || (isset($fields['destination'],$request['destination']) && $fields['destination']!==$request['destination'])) {
                $request=[];
                $first=$at;
            }
            $request=$fields+$request;
            $last=$at;
            $restricted=false;
        }
        if ($restricted) return null;
        if ($first!==null && $now-$first>Manager3IdeaValue::ACTIVITY_WINDOW) $fresh=false;
        return ($last===null || $turns[$offer]['at']-$last>Manager3IdeaValue::ACTIVITY_WINDOW) ? [] : $request;
    }

    private const PERIOD='~\AЧто означают эти даты\?\R«Даты поездки» — нужно вылететь (\d\d\.\d\d(?:\.\d{4})?) и вернуться (\d\d\.\d\d(?:\.\d{4})?)\.\R'
        .'«Любой вылет» — можно вылететь в любой день с \1 по \2\.\RНапишите подходящий вариант или «Позвать менеджера»\.\z~uD';

    private static function prompt(string $text): ?string
    {
        return preg_match(self::PERIOD,trim($text)) ? 'period' : Manager3TripAnswers::prompt($text);
    }

    private static function dateAnswer(string $text,int $at,string $question): array
    {
        $text=preg_replace('~\A(?:здравствуйте|добрый день|доброе утро|добрый вечер)[\s,!.]+~iu','',$text);
        $text=preg_replace('~\s+~u',' ',self::normalize($text));
        $place=[];
        if (preg_match('~\A(.+?) (?:на )?(\d{1,2} (?:ночь|ночи|ночей)(?: \d взрослых)?)\z~iu',$text,$parts)
            && ModeledConversionQuestionnaireContext::accepts('date',$parts[1],$at)) {
            $text=$parts[1].' на '.$parts[2];
        } elseif (!ModeledConversionQuestionnaireContext::accepts('date',$text,$at)) {
            if (!preg_match('~\A((?:с )?\d{1,2}(?:\.\d{1,2}(?:\.\d{4})?)?\s*(?:по|[-–—])\s*\d{1,2}\.\d{1,2}(?:\.\d{4})?)'
                .'(?:[, ]+([\pL -]{3,48}))?[.!]?\z~iu',$text,$m)) return [];
            $text=$m[1];
            if (isset($m[2])) {
                $country=Manager3TripFit::destination($m[2]);
                if (!$country) return [];
                $place=self::place($m[2],$country);
            }
        }
        $dates=Manager3TripFit::request($text,$at);
        if (!isset($dates['from'],$dates['until'])) return [];
        // A trip duration in days gives an upper bound, not a hotel night count.
        if ($dates['from']===$dates['until'] && preg_match('~\bна (\d{1,2}) (?:день|дня|дней)\z~iu',$text,$m)) {
            $dates['return_by']=$dates['from']+(int)$m[1]*86400;
        }
        if ($dates['until']>$dates['from'] && str_contains($question,'Когда планируете отдых?') && str_contains($text,' по ')) {
            $dates['return_by']=$dates['until'];
        }
        return $dates+$place;
    }

    /** One uninterrupted questionnaire within two hours. A profile with
     * only a source journal must establish the entire request in this run. */
    private static function form(array $turns,int &$i,int $end,array $invalid): ?array
    {
        $start=$turns[$i]['at'];
        $cursor=$i;
        // Consume an invalid answer as part of this form too. It must not
        // reappear as a direct request on the next iteration.
        while ($i+1<$end && $turns[$i+1]['role']==='customer') {
            ++$i;
            if ($i+1===$end || $turns[$i+1]['role']!=='ai' || !self::prompt($turns[$i+1]['text'])) break;
            ++$i;
        }
        if ($i===$cursor || $turns[$i]['role']!=='customer' || $i-$cursor>=16) return null;
        $only=false;
        $seen=$out=[];
        for (;$cursor<$i;$cursor+=2) {
            $q=$turns[$cursor];
            $a=$turns[$cursor+1];
            $field=self::prompt($q['text']);
            if (isset($invalid[$cursor]) || isset($invalid[$cursor+1]) || $a['at']-$start>7200 || isset($seen[$field])) return null;
            $only=$only || !empty($a['questionnaire_only']);
            $text=trim($a['text']);
            if ($field==='city' && preg_match('~\A(?:не принципиально|без разницы|любой)[.!]?\z~iu',$text)
                && $cursor+2<$i && self::prompt($turns[$cursor+2]['text'])==='city' && !isset($seen['flex'])) {
                $seen['flex']=true;
                continue;
            }
            $seen[$field]=true;
            if ($field==='date') {
                if (preg_match('~\A(?:в любой день|любая дата|любой вылет)[.!]?\z~iu',$text)) continue;
                $dates=self::dateAnswer($text,$a['at'],$q['text']);
                if (!$dates || array_diff_assoc(array_intersect_key($dates,$out),$out)) return null;
                $out+=$dates;
                continue;
            }
            if ($field==='period') {
                if (!isset($out['from'],$out['until']) || $out['until']<=$out['from']
                    || !preg_match(self::PERIOD,trim($q['text']),$m) || !($answer=DateParser::periodAnswer($text))) return null;
                foreach (['from'=>1,'until'=>2] as $key=>$index) {
                    $d=(new DateTimeImmutable('@'.$out[$key]))->setTimezone(new DateTimeZone('Europe/Moscow'));
                    if ($m[$index]!==$d->format(strlen($m[$index])===5?'d.m':'d.m.Y')) return null;
                }
                unset($out['return_by']);
                if ($answer==='trip') {
                    $out['return_by']=$out['until'];
                    $out['until']=$out['from'];
                }
                continue;
            }
            if ($field==='adults') {
                $text=preg_replace('~\A([1-6])\h+(?:взрослых|парня|мужчины|мужчин|женщины|женщин|девушки|девушек)[.!]?\z~iu','$1',$text);
                $party=Manager3TripFit::request($text,$a['at']);
                if (isset($party['adults'],$party['children']) && count($party)===2 && $party['adults']<=6 && $party['children']<=3) {
                    if (array_diff_assoc(array_intersect_key($party,$out),$out)) return null;
                    $out+=$party;
                    continue;
                }
            }
            if ($field==='children') $text=preg_replace('~\A([1-3])\s*(?:реб[её]н(?:ок|ка)|детей)\z~iu','$1',$text);
            if ($field==='nights' && preg_match('~\Aот\h+([1-9]|1\d|2[0-8])(?:\h+ноч(?:ь|и|ей))?[.!]?\z~iu',$text,$m)) {
                // 28 is the upper supported bound of the questionnaire.
                $text=$m[1].'-28';
            }
            if ($field==='ages') {
                if (empty($out['children']) || preg_match_all('~\d+~',$text)!==$out['children']
                    || !preg_match('~\A(?:[0-9]|1[0-7])(?:\s*(?:,|и)\s*(?:[0-9]|1[0-7])){0,2}(?:\s+лет)?[.]?\z~iu',$text)) return null;
            } elseif (!ModeledConversionQuestionnaireContext::accepts($field,$text,$a['at'])) return null;
            if ($field==='country') {
                $country=Manager3TripFit::destination($text);
                if (!$country || (isset($out['destination']) && $out['destination']!==$country)) return null;
                $out+=self::place($text,$country);
            }
            if ($field==='city') $out['city_key']=Manager3OfferGap::cityKey($text);
            if ($field==='adults' || $field==='children') {
                if (isset($out[$field]) && $out[$field] !== (int)$text) return null;
                $out[$field]=(int)$text;
            }
            if ($field==='nights') {
                preg_match_all('~\d+~',$text,$n);
                if (isset($out['min_nights']) && ($out['min_nights']!==(int)$n[0][0] || $out['max_nights']!==(int)end($n[0]))) return null;
                $out['min_nights']=(int)$n[0][0];
                $out['max_nights']=(int)end($n[0]);
            }
        }
        if (in_array(null,$out,true) || ($only && (!isset($out['city_key']) || !Manager3TripAnswers::confirmedDates($out)))) return null;
        return $out;
    }
}
