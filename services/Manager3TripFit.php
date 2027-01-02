<?php
declare(strict_types=1);

require_once __DIR__.'/NightsParser.php';
require_once __DIR__.'/BudgetParser.php';
require_once __DIR__.'/AdultsParser.php';
require_once __DIR__.'/ChildrenParser.php';
require_once __DIR__.'/DestinationHintService.php';

/** One admitted customer turn and complete, already verified offers. No CRM mutation or text retention. */
final class Manager3TripFit
{
    private const MONTHS = 'января февраля марта апреля мая июня июля августа сентября октября ноября декабря';

    private const APPROX = '(?:примерно|ориентировочно|приблизительно|около|где-то)';

    /** @return array{from?:int,until?:int,target?:int,target_until?:int,min_nights?:int,max_nights?:int,budget?:int,adults?:int,children?:int,unresolved?:true} */
    public static function request(string $text,int $at): array
    {
        if ($at<946684800 || $at>4102444800 || $text==='' || strlen($text)>4096 || !preg_match('//u',$text)) return [];
        $text=str_replace(['–','—','−','ё'],['-','-','-','е'],mb_strtolower(trim($text),'UTF-8'));
        $text=preg_replace('~\s+~u',' ',$text);
        if (preg_match('~[«»"“”>]|https?:|(?:^| )/start|\b(?:возврат\pL*|выезд из|дата рождения|родил\pL*'
            .'|прошл\pL*|отмен\pL*|неактуальн\pL*|передумал\pL*|отказ\pL*|вылетал[аи]?|уже (?:купили|забронировали)'
            .'|мало|много|поздно|под вопросом'
            .'|если|допустим|например|может быть|возможно|наверное|или|либо'
            .'|не(?! (?:более|больше)\b))\b~u',$text)) return [];
        // Never reinterpret a return deadline as a departure or an end of the departure window.
        $parts=preg_split('~\b(?:обратн\pL*|возвращ\pL*|верну\pL*|назад|прилет\pL*)\b~u',$text,2);
        $text=$parts[0];
        if (isset($parts[1]) && (!preg_match('~\b(?:с|вылет|вылететь|улететь) +\d~u',$text)
            || !preg_match('~(?:[,;.]| и) *$~u',$text))) return self::nights($text) ?? [];
        $party=self::party($text);
        $budget=[];
        if (preg_match('~₽|руб|rub\b|т\.? *р\.~u',$text)) {
            $money=BudgetParser::parse(str_replace(['за всех','на всю семью'], 'на всех',$text));
            $fields=$money['changes'] ?? [];
            if (($fields['budget.basis'] ?? '')==='total' && ($fields['budget.currency'] ?? '')==='RUB'
                && is_int($fields['budget.max'] ?? null) && $fields['budget.max']>=10000 && $fields['budget.max']<=10000000) {
                $budget=['budget'=>$fields['budget.max']];
            }
            if ($money) $text=$money['remaining_text'] ?? '';
        }
        $dates=self::dates($text,$at);
        $nights=self::nights($text);
        // A contradictory interval cannot become an apparent full match on the remaining field.
        if ($dates===null || $nights===null) return [];
        $trip=$dates+$nights+$budget;
        return $trip+($party ?? ($trip ? ['unresolved'=>true] : []));
    }

    /** Parse one explicit party declaration. Never assign ages, a room's
     * capacity or a tariff to the travelling party. Unknown children stay absent. */
    private static function party(string $text): ?array
    {
        if (!preg_match('~\bвзросл~u',$text)) return [];
        if (preg_match('~\b(?:тариф\pL*|цен[аыуе]|стоит|стоимость|доплат\pL*|скидк\pL*|вместим\pL*|номер\pL*'
            .'|билет\pL*|размещени\pL*|платить|платн\pL*|вместо|сравни\pL*|раньше|было|были|бывает|отдельно'
            .'|минимум|максимум|примерно|около|может|нет|кроме|только|сообщил\pL*|писал\pL*|предлагал\pL*)\b~u',$text)) return null;
        $number='(?:[0-9]|[а-я]{3,8})';
        $pattern='~\b(?:(на|нас|для) )?('.$number.' взросл(?:ый|ая|ых|ого|ые))\b'
            .'(?:(?:, ?| и | ?\+ ?| )(без детей|'.$number.' (?:ребенок|ребенка|детей))\b)?~u';
        if (!preg_match($pattern,$text,$m,PREG_OFFSET_CAPTURE)) return null;
        [$phrase,$offset]=$m[0];
        $before=trim(substr($text,0,$offset));
        $after=trim(substr($text,$offset+strlen($phrase))," ,;.!?");
        if (preg_match('~\b(?:взросл\pL*|дет(?:и|ей|ям|ьми)|ребен\pL*|малыш\pL*|подрост\pL*|человек\pL*)\b~u',$before.' '.$after)
            || preg_match('~(?:[+/:.-]|\b(?:до|от|и|за|по|плюс|минус|\d+)) *$~u',$before)
            || ($after!=='' && !preg_match('~^(?:(?:в|на|из|с) \S|вылет\b|(?:общий )?бюджет\b|даты\b|[0-9]{1,2} (?:ночь|ночи|ночей)\b)~u',$after))) return null;
        if ($before!=='' && !preg_match('~(?:[,;!]|\b(?:нужен|ищем|хотим|летим|едем|подберите|тур[ыа]?|путевк[ауи]|ночь|ночи|ночей))$~u',$before)) {
            if (empty($m[1][0]) || (!preg_match('~\b(?:тур|туры|путевк[ауи]|подберите|ищем|хотим|летим|едем)\b~u',$before)
                && !self::destination($before))) return null;
        }
        $adults=AdultsParser::parse($m[2][0]);
        if ($adults===null) return null;
        if (!isset($m[3])) return ['adults'=>$adults];
        $children=ChildrenParser::parse($m[3][0]);
        return $children===null ? null : ['adults'=>$adults,'children'=>$children];
    }

    /** Anchor a missing year at the original receipt in Moscow, never at the feed read. */
    private static function dates(string $text,int $at): ?array
    {
        $months=explode(' ',self::MONTHS);
        $pattern='~(?<![\pL\d./+:])(\d{1,2})(?:[./](\d{1,2})(?:[./](20\d\d|\d\d))?'
            .'| ('.implode('|',$months).')(?: (20\d\d))?)(?![\pL\d]|[./]\d)~u';
        $n=preg_match_all($pattern,$text,$hits,PREG_SET_ORDER|PREG_OFFSET_CAPTURE|PREG_UNMATCHED_AS_NULL);
        if (!$n) return [];
        if ($n>2) return null;
        $parts=[];
        foreach ($hits as $hit) {
            $month=$hit[2][0]!==null ? (int)$hit[2][0] : array_search($hit[4][0],$months,true)+1;
            $year=$hit[3][0] ?? $hit[5][0];
            $parts[]=[(int)$hit[1][0],$month,$year===null ? null : (int)$year+(strlen($year)===2?2000:0)];
        }
        [$token,$offset]=$hits[0][0];
        $before=substr($text,0,$offset);
        [$d1,$m1,$y1]=$parts[0];
        [$d2,$m2,$y2]=$parts[1] ?? $parts[0];
        if ($n===2) {
            $start=$offset+strlen($token);
            if (!in_array(trim(substr($text,$start,$hits[1][0][1]-$start)),['-','по','до'],true)) return null;
        } elseif (preg_match('~(?<![\pL\d./+-])(\d{1,2}) *(?:-| по | до ) *$~u',$before,$head)) {
            $d1=(int)$head[1];
            $before=substr($before,0,-strlen($head[0]));
        }
        if (preg_match('~(?:\b(?:до|по|после|к|бюджет|ребенку|возраст)|[-+]) *$~u',$before)
            || preg_match('~^ *(?:лет|год[а]?|млн|тыс|руб|₽|ноч\pL*|дней)\b~u',substr($text,$offset+strlen($token)))) return null;
        $day=(new DateTimeImmutable('@'.$at))->setTimezone(new DateTimeZone('Europe/Moscow'))->setTime(0,0);
        $roll=(int)($m1===12 && $m2===1);
        $y1??=$y2!==null ? $y2-$roll : (int)$day->format('Y')+(int)($m1<(int)$day->format('n'));
        $y2??=$y1+$roll;
        if (!checkdate($m1,$d1,$y1) || !checkdate($m2,$d2,$y2)) return null;
        $from=$day->setDate($y1,$m1,$d1);
        $until=$day->setDate($y2,$m2,$d2);
        if ($from>$until || $until<$day || $until>$day->modify('+1 year')) return null;
        // A flexible date can establish proximity, never a hard fit constraint.
        if (preg_match('~\b'.self::APPROX.'(?: (?:с|на|вылет|вылететь)){0,2} *$~u',$before)) {
            return ['target'=>$from->getTimestamp(),'target_until'=>$until->getTimestamp()];
        }
        return ['from'=>$from->getTimestamp(),'until'=>$until->getTimestamp()];
    }

    private static function nights(string $text): ?array
    {
        if (!preg_match('~ноч(?:ь|и|ей)\b~u',$text)) return [];
        $text=preg_replace('~\bот (\d{1,2}) до (\d{1,2}) *(?=ноч)~u','$1-$2 ',$text);
        $num='(?:\d{1,2}|(?:двадцать )?[а-я]{3,15})';
        $n=preg_match_all('~(?<![\pL\d.,/+:-])'.$num.'(?: *- *'.$num.')? *ноч(?:ь|и|ей)\b~u',$text,$hits,PREG_OFFSET_CAPTURE);
        if (!$n || $n>2 || $n!==preg_match_all('~ноч(?:ь|и|ей)\b~u',$text)) return null;
        $low=$high=0;
        foreach ($hits[0] as $i=>[$piece,$offset]) {
            if (!$i && preg_match('~(?:\b(?:от|до|минимум|максимум|не более|не больше|\d+ и)|[+-]) *$~u',substr($text,0,$offset))) return null;
            if (!$i && preg_match('~\b'.self::APPROX.'(?: на)? *$~u',substr($text,0,$offset))) return [];
            if ($i) {
                // Add only explicitly named night counts, never a 7+1 flight annotation.
                $between=trim(substr($text,$end,$offset-$end));
                if (!preg_match('~\A(?:(?:в |на )?([\pL-]{3,30}) *)?(?:\+|плюс)\z~u',$between,$link)
                    || (isset($link[1]) && DestinationHintService::countryFromText($link[1])==='')
                    || preg_match('~\b(?:в пути|в дороге|в самолете|перелет\pL*|переезд\pL*|транзит\pL*)\b~u',$text)) return null;
            }
            $end=$offset+strlen($piece);
            $range=NightsParser::parse($piece);
            if ($range==='' || ($n===2 && str_contains($range,'-'))) return null;
            $bounds=explode('-',$range);
            $low+=(int)$bounds[0];
            $high+=(int)($bounds[1] ?? $bounds[0]);
        }
        if ($high>28 || preg_match('~^ *(?:\+|плюс) *\d~u',substr($text,$end))) return null;
        return ['min_nights'=>$low,'max_nights'=>$high];
    }

    /** Narrow only an already recognised destination, never infer a trip
     * from a hotel name or interpret two different resorts as one. */
    public static function resort(string $text,?string $country=null): ?string
    {
        $text=strtr(mb_strtolower($text,'UTF-8'),['хургаду'=>'хургада','анталью'=>'анталья','паттайю'=>'паттайя',
            'аланию'=>'алания','аланьи'=>'алания','аланья'=>'алания','марса алам'=>'марса-алам','паттайе'=>'паттайя']);
        preg_match_all('~\b(?:шарм|хургада|марса-алам|белек|кемер|анталья|алания|сиде|пхукет|паттайя|дубай|шарджа|фуджейра|нячанг|фукуок)\b~u',$text,$hits);
        $names=array_unique($hits[0]);
        if ($country!==null) {
            // Accept one exact place, optionally qualified by its known country.
            // A name embedded in a hotel, a choice or a negation is not a request.
            $country=preg_quote(mb_strtolower($country,'UTF-8'),'~');
            $only=preg_replace('~^(?:в|на)\h+|[.!]$~u','',trim($text));
            $only=preg_replace('~^'.$country.'(?:\h*,\h*|\h+)|(?:\h*,\h*|\h+)'.$country.'$~u','',$only);
            if (!in_array($only,['шарм-эль-шейх','шарм эль шейх'],true) && !in_array($only,$names,true)) return null;
        }
        return count($names)===1 ? $names[0] : null;
    }

    /** Exact destination fields only. Never infer the destination from an origin or a fragment. */
    public static function islandOrResort(string $name): array
    {
        $name=mb_strtolower($name,'UTF-8');
        return match($name) {
            'нячанг','фукуок'=>['destination'=>'Вьетнам','resort'=>$name],
            'хайнань'=>['destination'=>'Китай','resort'=>$name],
            'сочи'=>['destination'=>'Россия','resort'=>$name],
            'коломбо'=>['destination'=>'Шри-Ланка','resort'=>$name],
            default=>[],
        };
    }

    /** Read the entire offer message once. A missing or conflicting route invalidates the batch hint. */
    public static function destination(string $text,bool $itinerary=false): ?string
    {
        if ($text==='' || strlen($text)>($itinerary?32768:4096) || !preg_match('//u',$text)) return null;
        $text=preg_replace('~\h+~u',' ',mb_strtolower(str_replace("\u{fe0f}",'',$text),'UTF-8'));
        if (!$itinerary) {
            if (preg_match('~[«»"“”>→✈]|https?:|\b(?:не|нет|ни|либо|или|кроме|вместо|если|возможно|например|через'
                .'|были?|была|ездил\pL*|летал\pL*|раньше|уже|прошл\pL*|отмен\pL*|передумал\pL*|сравни\pL*'
                .'|меня\pL+|поменя\pL*|замен\pL*|смен\pL*|другую страну|обратно|возвращ\pL*|надоел\pL*'
                .'|исключ\pL*|помощ\pL*|(?:сейчас|мы|я) в|находимся|нахожусь)\b~u',$text)) return null;
            return self::place(trim($text),false);
        }
        $country=null;
        foreach (preg_split('~\R~u',$text) as $line) {
            if (!preg_match('~✈|→|↔|⇄|➜|➡|->~u',$line)) continue;
            if (!preg_match('~\A✈ *\pL[\pL .-]{1,48}→ *(\pL[\pL .(),-]{1,95})\z~u',trim($line),$route)) return null;
            $next=self::place($route[1],true);
            if (!$next || ($country && $next!==$country)) return null;
            $country=$next;
        }
        return $country;
    }

    /** Resolve explicit noun forms only. The common resort dictionary returns its first match,
     *  so inspect separate names as well to reject conflicting cities. */
    private static function place(string $text,bool $route): ?string
    {
        $text=strtr($text,['хургаду'=>'хургада','анталью'=>'анталья','паттайю'=>'паттайя','шри лан'=>'шри-лан',
            'марса алам'=>'марса-алам','као лак'=>'као-лак','рас эль хайм'=>'рас-эль-хайм']);
        $resort=DestinationHintService::countryFromText($text);
        $country=$resort ?: null;
        $explicit=false;
        preg_match_all('~\b\pL[\pL-]*\b~u',$text,$words,PREG_OFFSET_CAPTURE);
        foreach ($words[0] as [$word,$offset]) {
            $name=match ($word) {
                'египет','египте','египта'=>'Египет', 'турция','турцию','турции'=>'Турция',
                'таиланд','тайланд','таиланде','тайланде'=>'Таиланд', 'оаэ','эмираты'=>'ОАЭ',
                'вьетнам','вьетнаме'=>'Вьетнам', 'мальдивы'=>'Мальдивы', 'китай'=>'Китай',
                'шри-ланка','шри-ланку'=>'Шри-Ланка', 'индонезия','индонезию','бали'=>'Индонезия',
                'индия','индию','гоа'=>'Индия', 'куба','кубу'=>'Куба', 'тунис'=>'Тунис',
                'россия','россию'=>'Россия', 'абхазия','абхазию'=>'Абхазия', 'кипр'=>'Кипр',
                'греция','грецию'=>'Греция', 'испания','испанию'=>'Испания', 'италия','италию'=>'Италия',
                default=>$resort && strlen($word)>=8 ? DestinationHintService::countryFromText($word) : '',
            };
            if (!$name) continue;
            if (str_contains($word,'-') && $name!=='Шри-Ланка' && !DestinationHintService::isStandaloneCompoundResort($word)) return null;
            if (preg_match('~^(?: и (?:в |на )?\pL|/ *\pL)~u',substr($text,$offset+strlen($word)))) return null;
            if ($country && $country!==$name) return null;
            $country=$name;
            $prefix=substr($text,0,$offset);
            if (preg_match('~\b(?:из|изо|от) $~u',$prefix)) return null;
            if (!$offset || (!$route && preg_match('~\b(?:в|во|на|хочу|хотим|интересует|рассмотрим|нужен|нужна) $~u',$prefix))) {
                $explicit=true;
            }
        }
        return $explicit ? $country : null;
    }

    private static function validParty(array $row): bool
    {
        foreach (['adults'=>1,'children'=>0] as $key=>$min) {
            $size=$row[$key] ?? null;
            if ($size!==null && (!is_int($size) || $size<$min || $size>10)) return false;
        }
        return true;
    }

    /** @return array{fit:string,departure:int,amount:int,wrong_destination?:true,wrong_party?:true,wrong_origin?:true,unknown_origin?:true,unknown_children?:true,unconfirmed_resort?:true}|array{} */
    public static function compare(array $request,array $options,int $now): array
    {
        if ($now<946684800 || $now>4102444800 || !self::validParty($request)) return [];
        $zone=new DateTimeZone('Europe/Moscow');
        $last=(new DateTimeImmutable('@'.$now))->setTimezone($zone)->setTime(0,0)->modify('+1 year')->getTimestamp();
        $midnight=static fn(int $at):bool=>$at>=946684800 && $at<=4102444800
            && (new DateTimeImmutable('@'.$at))->setTimezone($zone)->format('His')==='000000';
        $dates=isset($request['from']) || isset($request['until']);
        $nights=isset($request['min_nights']) || isset($request['max_nights']);
        $budget=isset($request['budget']);
        if ($dates && (!is_int($request['from'] ?? null) || !is_int($request['until'] ?? null)
            || !$midnight($request['from']) || !$midnight($request['until']) || $request['from']>$request['until'])) return [];
        if ($nights && (!is_int($request['min_nights'] ?? null) || !is_int($request['max_nights'] ?? null)
            || $request['min_nights']<1 || $request['max_nights']>28 || $request['min_nights']>$request['max_nights'])) return [];
        if ($budget && (!is_int($request['budget']) || $request['budget']<10000 || $request['budget']>10000000)) return [];
        $count=(int)$dates+(int)$nights+(int)$budget;
        $wanted=is_string($request['destination'] ?? null) ? trim($request['destination']) : '';
        $resort=$request['requested_resort'] ?? null;
        $target=$resort===null ? $wanted : $wanted.'/'.$resort;
        $city=$request['city_key'] ?? null;
        if ($city!==null && (!is_string($city) || !preg_match('/\A[a-f0-9]{64}\z/D',$city))) return [];
        $party=array_filter(array_intersect_key($request,['adults'=>true,'children'=>true]),'is_int');
        // A form can break at a city clarification and leave just the party.
        // A conflict still counts. Headcount alone cannot validate a route.
        $enough=($request['unresolved'] ?? false)!==true && ($nights || $budget || ($dates && $wanted!=='')
            || ($party && ($dates || $wanted!=='')));
        $best=[];
        $rank=null;
        foreach ($options as $option) {
            if (!is_array($option) || !self::validParty($option)) continue;
            $d=$option['departure'] ?? null;
            $n=$option['nights'] ?? null;
            $price=$option['amount'] ?? null;
            if (!is_int($d) || $d<=$now || $d>$last || !$midnight($d) || !is_int($n) || $n<1 || $n>60
                || !is_int($price) || $price<10000 || $price>10000000) continue;
            $found=(int)($dates && $request['from']<=$d && $d<=$request['until'])
                +(int)($nights && $request['min_nights']<=$n && $n<=$request['max_nights'])
                +(int)($budget && $price<=$request['budget']);
            $place=is_string($option['destination'] ?? null) ? trim($option['destination']) : '';
            if ($resort!==null && $place!=='' && $place===$wanted) {
                $place=isset($option['quoted_resort']) ? $place.'/'.$option['quoted_resort'] : '';
            }
            $missing=(int)($target!=='' && $place==='');
            $wrong=$target!=='' && $place!=='' && $place!==$target;
            $origin=$option['city_key'] ?? null;
            $unknownOrigin=$city!==null && (!is_string($origin) || !preg_match('/\A[a-f0-9]{64}\z/D',$origin));
            $wrongOrigin=$city!==null && !$unknownOrigin && $city!==$origin;
            if ($unknownOrigin) ++$missing;
            $wrongParty=false;
            $confirmed=$target!=='' && $place===$target;
            foreach ($party as $key=>$size) {
                $quoted=$option[$key] ?? null;
                // Adult-only quotes may omit zero children. They cannot confirm a child was included.
                if ($quoted===null && $key==='children' && $size===0 && isset($option['adults'])) $quoted=0;
                if ($quoted===null) ++$missing;
                elseif ($quoted!==$size) $wrongParty=true;
                else $confirmed=true;
            }
            $vetoes=(int)$wrong+(int)$wrongParty+(int)$wrongOrigin;
            $fit=match (true) {
                $vetoes>0=>'mismatch',
                $found<$count=>($found || $confirmed) ? 'partial' : 'mismatch',
                $missing || !$enough=>'unknown',
                default=>'match',
            };
            // Confirm both ends of the route and party before comparing other conditions and price.
            $key=[$vetoes,$missing,$vetoes?0:-$found,$price,$d];
            if ($rank===null || $key<$rank) {
                $rank=$key;
                $best=['fit'=>$fit,'departure'=>$d,'amount'=>$price];
                if ($wrong) $best['wrong_destination']=true;
                if ($resort!==null && $place!==$target) $best['unconfirmed_resort']=true;
                if ($wrongParty) $best['wrong_party']=true;
                if ($wrongOrigin) $best['wrong_origin']=true;
                if ($unknownOrigin) $best['unknown_origin']=true;
                if (($party['children']??0)>0 && !isset($option['children'])) $best['unknown_children']=true;
            }
        }
        // A proven route or party conflict survives an incomplete form.
        // Otherwise defer to the separately verified history without a quote.
        if (!empty($request['incomplete_form']) && !isset($best['wrong_party'])
            && !isset($best['wrong_origin']) && !isset($best['wrong_destination'])) return [];
        return $best;
    }
}
