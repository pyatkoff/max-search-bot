<?php
declare(strict_types=1);
require_once __DIR__.'/Manager3IdeaOutreach.php';
require_once __DIR__.'/Manager3IdeaInterest.php';
require_once __DIR__.'/ManagerSelectionOfferChoice.php';
require_once __DIR__.'/ManagerSentSelectionSnapshot.php';
require_once __DIR__.'/DateParser.php';
require_once __DIR__.'/Manager3TripAnswers.php';

/** Private comparison of one delivered selection and its request. No text,
 * amounts, route or permission to contact the customer leave evaluate(). */
final class Manager3OfferComparison
{
    /** Private history only. The caller has pinned this prefix to the last
     * customer message before transport. No outgoing terms, fit or urgency. */
    public static function requestTerms(array $turns,int $sent): array
    {
        $unknown=['state'=>'unknown','terms'=>[]];
        $end=count($turns);
        if (!$end || $end>64 || !array_is_list($turns) || $sent<946684800 || $sent>4102444800) return $unknown;
        $id=0;
        $at=946684800;
        $money=null;
        $invalid=[];
        foreach ($turns as $pos=>$row) {
            $role=$row['role'] ?? null;
            $text=$row['text'] ?? null;
            if (($row['verified'] ?? null)!==true || !is_int($row['id'] ?? null) || $row['id']<=$id
                || !is_int($row['at'] ?? null) || $row['at']<$at || $row['at']>$sent
                || !in_array($role,['customer','ai','manager','system'],true) || !is_string($text)
                || strlen($text)>($role==='manager' ? 32768 : 4096) || !preg_match('//u',$text)) return $unknown;
            // Apply the same invalidation to revisions followed by another
            // customer turn. A later complete questionnaire can start afresh.
            if ($role==='customer' && $pos<$end-1
                && preg_match('~\b(?:вместо|замен\pL*|изменил\pL*|поменял\pL*)\b~iu',$text)) {
                $invalid[$pos]=true;
                $money=null;
            }
            $id=$row['id'];
            $at=$row['at'];
            if ($role==='customer' && preg_match('~бюджет|[₽€$]|руб|\b(?:RUB|USD|EUR|тыс|до\h+\d{3}|(?:с|на) человека)~iu',$text)) $money=$row;
        }
        $last=$turns[$end-1];
        if ($last['role']!=='customer' || $sent-$at>Manager3IdeaValue::ACTIVITY_WINDOW) return $unknown;
        // request() and calendarRequest() read only the timestamp at this position.
        $turns[]=['at'=>$sent];
        $fresh=true;
        $reason='';
        $wanted=self::request($turns,$end,$invalid,$sent,$fresh,false,$reason,false);
        if (!isset($wanted['from'],$wanted['city_key'])) {
            $wanted=self::interruptedForm($turns,$end,$invalid,$sent) ?? $wanted;
        }
        if ($wanted===null) return $unknown;
        $calendar=self::calendarRequest($turns,$end,$invalid);
        if ($calendar) $wanted=$calendar+$wanted;
        // Parallel country ceilings are alternatives, not an instruction to
        // select the second country or share either amount between trips.
        if ($end>=2 && array_keys($wanted)===['destination'] && $sent-$turns[$end-2]['at']<=86400
            && $at-$turns[$end-2]['at']<=300 && self::countryCeiling($last)===$wanted['destination']
            && ($other=self::countryCeiling($turns[$end-2]))!==null && $other!==$wanted['destination']) {
            return ['state'=>'incomplete','terms'=>['alternatives'=>[$other,$wanted['destination']]]];
        }
        if (empty($last['questionnaire_only'])
            && preg_match('~\A([\pL-]+)(?:,\h*|\h+(?:или|либо)\h+)([\pL-]+)[.!]?\z~iu',trim($last['text']),$pair)) {
            $countries=[Manager3TripFit::destination($pair[1]),Manager3TripFit::destination($pair[2])];
            if ($countries[0] || $countries[1]) {
                if (!$countries[0] || !$countries[1] || $countries[0]===$countries[1]
                    || mb_strtolower($pair[1].','.$pair[2],'UTF-8')!==mb_strtolower(implode(',',$countries),'UTF-8')) return $unknown;
                return ['state'=>'incomplete','terms'=>['alternatives'=>$countries]];
            }
        }
        // An unsupported revision must not silently preserve the earlier choice.
        if (preg_match('~\b(?:или|либо|вместо|замен\pL*|изменил\pL*|поменял\pL*)\b~iu',$last['text'])) return $unknown;
        // Only canonical catalogue values and bounded integers may be saved.
        $terms=[];
        foreach (['from','until','target','target_until','return_by'] as $k) {
            if (is_int($wanted[$k] ?? null) && $wanted[$k]>=946684800 && $wanted[$k]<=4102444800) $terms[$k]=$wanted[$k];
        }
        if (isset($terms['from'],$terms['target'])) return $unknown;
        if (isset($terms['return_by']) && (!isset($terms['from']) || $terms['return_by']<=$terms['from'])) return $unknown;
        foreach (['min_nights'=>[1,28],'max_nights'=>[1,28],'adults'=>[1,10],'children'=>[0,10],'party_size'=>[1,10]] as $k=>[$min,$max]) {
            if (is_int($wanted[$k] ?? null) && $wanted[$k]>=$min && $wanted[$k]<=$max) $terms[$k]=$wanted[$k];
        }
        if (isset($terms['min_nights'],$terms['max_nights']) && $terms['min_nights']>$terms['max_nights']) return $unknown;
        if (preg_match('/\A[a-f0-9]{64}\z/D',$wanted['city_key'] ?? '')) $terms['city_key']=$wanted['city_key'];
        if (isset($wanted['destination']) && Manager3TripFit::destination($wanted['destination'])===$wanted['destination']) {
            $terms['destination']=$wanted['destination'];
            if (isset($wanted['resort']) && preg_match('~\A[\pL-]{3,32}\z~u',$wanted['resort'])) $terms['resort']=$wanted['resort'];
        }
        // A later withdrawal or an ambiguous new amount cancels any earlier ceiling.
        if ($money && is_int($wanted['budget'] ?? null) && $wanted['budget']>=10000 && $wanted['budget']<=10000000
            && !preg_match('~[?？]|\b(?:человека|одного|каждого|за ночь|в сутки|с носа)\b~iu',$money['text'])) {
            $limit=self::tourLimit($money['text']) ?: self::criteria($money['text'],$money['at'],false);
            if (($limit['budget'] ?? null)===$wanted['budget']) {
                $terms+=['budget'=>$wanted['budget'],'budget_basis'=>'total','budget_currency'=>'RUB'];
            }
        }
        if (!$terms) return $unknown;
        $parsed=empty($wanted['unresolved']) && (!$money || isset($terms['budget']))
            && isset($terms['city_key'],$terms['max_nights']) && Manager3TripAnswers::confirmedDates($terms);
        return ['state'=>$parsed ? 'parsed' : 'incomplete','terms'=>$terms];
    }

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

    /** The sender proposed a specific alternative. This is a review signal only.
     * It never establishes the customer's dates, consent or a quoted amount. */
    public static function declaredChange(string $text): bool
    {
        return self::substitution($text)!==null;
    }

    private static function substitution(string $text): ?array
    {
        if (!ManagerSentSelectionPage::eligible($text)) return null;
        $text=preg_replace('~https?://\S+\h*(?=\R)~iu','.',$text);
        $text=mb_strtolower(trim(preg_replace('~\s+~u',' ',$text) ?? ''),'UTF-8');
        if (preg_match('~[?？«»"“”>]|\b(?:ранее|вчера|возможно|наверное|прошл\pL*|забронировал\pL*|отмен\pL*|цитирую|писал\pL*|распродан\pL*)\b|(?:^|[.!] )если\b~u',$text)) return null;
        $day='([1-9]|[12]\d|3[01])';
        $nights='([1-9]|1\d|2[0-8]) ноч(?:ь|и|ей)';
        $months=explode(' ','января февраля марта апреля мая июня июля августа сентября октября ноября декабря');
        $shift='(?:предлагаю вылет |ближайший (?:доступный )?вариант [-–—] )'.$day.' \2';
        $duration=', но туров на '.$nights.' (?:также )?нет, доступны варианты на '.$nights;
        if (preg_match('~(?:^|[.!] |: |, )(?:на )?'.$day.' ('.implode('|',$months).') вылетов нет[.!] '
            .$shift.'(?:'.$duration.'| на '.$nights.')?(?:[.!]|$)~u',$text,$m,PREG_UNMATCHED_AS_NULL)) {
            $month=array_search($m[2],$months,true)+1;
            if ($m[1]===$m[3] || !checkdate($month,(int)$m[1],2000) || !checkdate($month,(int)$m[3],2000)
                || ($m[4]!==null && $m[4]===$m[5])) return null;
            return ['day'=>(int)$m[1],'month'=>$month,'alternative'=>(int)$m[3],'nights'=>$m[4]===null ? null : (int)$m[4]];
        }
        if (preg_match('~(?:^|[.!] |: |, )вариантов с возвращением '.$day.'-го числа нет[.!] '
            .'(?:на данный момент )?доступны только туры продолжительностью '.$nights
            .' с возвращением '.$day.'-го числа(?:[.!]|$)~u',$text,$m) && $m[1]!==$m[3]) {
            return ['return_day'=>(int)$m[1]];
        }
        return null;
    }

    /** Compare only the constraint named by both parties. No date inference
     * from a previous trip or the mutable contents of a linked page. */
    private static function contradicts(array $change,array $wanted,int $now): bool
    {
        if (!isset($wanted['from']) || $wanted['from']<=$now || !empty($wanted['unresolved'])) return false;
        $start=(new DateTimeImmutable('@'.$wanted['from']))->setTimezone(new DateTimeZone('Europe/Moscow'));
        if (isset($change['return_day'])) {
            if (!isset($wanted['return_by'])) return false;
            $end=$start->setTimestamp($wanted['return_by']);
            return (int)$end->format('j')===$change['return_day'];
        }
        return $wanted['from']===$wanted['until'] && $change['month']===(int)$start->format('n')
            && $change['day']===(int)$start->format('j')
            && (!isset($change['nights']) || (($wanted['min_nights'] ?? null)===$change['nights'] && $wanted['max_nights']===$change['nights']))
            && checkdate($change['month'],$change['alternative'],(int)$start->format('Y'));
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
     * @return array{offer_id:int,status:string,fresh:bool,fit?:string,days?:int,gap?:string,review_soon?:true}|array{}
     */
    public static function evaluate(array $turns,int $now,bool $legacy=false,?string &$reason=null): array
    {
        $reason=null;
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
        $reason='delivery';
        if (isset($invalid[$offer]) || !empty($message['questionnaire_only'])) return $result('unverified');
        $sent=$message['at'];
        $page=null;
        $calendar=$undated=false;
        $change=null;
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
                    if ($entry['date_from']===null) {
                        if ($legacy) return $result('no_options');
                        $undated=true;
                    }
                    $options[]=['departure'=>$entry['date_from']===null ? null :
                        (new DateTimeImmutable($entry['date_from'],new DateTimeZone('Europe/Moscow')))->getTimestamp(),
                        'city_key'=>Manager3OfferGap::cityKey($entry['departure'] ?? ''),'destination'=>null]+$entry;
                }
            } else $options=self::cards($message['options'],$sent);
        } else {
            $body=self::body($message['text'],$sent);
            $options=Manager3IdeaOutreach::comparisonOptions($body,$sent);
            // Dropping one incomplete option changes ordinals and can turn a
            // plausible alternative into an apparent mismatch across the batch.
            if (count($options)!==substr_count($body,'🔥') || count($options)!==substr_count($body,'📅')) $options=[];
            if (!$legacy && !$options) {
                $options=self::calendar($body,$sent);
                $calendar=true;
                if (!$options && self::aboveLimit($turns,$offer,$invalid,$now)) return ['fit'=>'mismatch']+$result('compared');
                if (!$options) $change=self::substitution($message['text']);
            }
        }
        if (!$options && !$change) return $result('no_options');
        if ($options && !$undated && max(array_column($options,'departure'))<=$now) return $result('expired');
        $fresh=$now-$sent<Manager3IdeaValue::ACTIVITY_WINDOW;
        $reason='request_context';
        $wanted=self::request($turns,$offer,$invalid,$now,$fresh,$legacy,$reason,$change!==null);
        if (!$legacy && $wanted===null && !$calendar && $body!==null
            && self::familyConflict($turns,$offer,$invalid,$options,$now)) {
            return ['fit'=>'mismatch']+$result('compared');
        }
        $calendarProof=false;
        if (!$legacy && $body!==null && $options && ($calendar || !isset($wanted['from'],$wanted['min_nights']))
            && ($proof=self::calendarRequest($turns,$offer,$invalid))
            && !array_filter($options,static fn(array $o):bool=>isset($o['city_key']) || isset($o['destination'])
                || isset($o['adults']) || isset($o['children']))) {
            $wanted=$proof;
            $calendar=$calendarProof=true;
        }
        if ($wanted===null) return $result('unverified');
        $form=$reason==='form';
        $reason='reply_context';
        $known=(bool)$wanted;
        $pick=null;
        $alternative=null;
        if (!$legacy && $page===null && !$calendar && array_keys($wanted)===['destination']
            && $offer>=2 && !isset($invalid[$offer-2]) && !isset($invalid[$offer-1])) {
            $a=$turns[$offer-2];
            $b=$turns[$offer-1];
            if ($b['at']-$a['at']<=300 && $sent-$a['at']<=86400
                && self::countryCeiling($b)===$wanted['destination']) {
                $other=self::countryCeiling($a);
                if ($other!==$wanted['destination']) $alternative=$other;
            }
        }
        for ($i=$offer+1;$i<count($turns);++$i) {
            $t=$turns[$i];
            if (isset($invalid[$i])) return $result('unverified');
            if (!empty($t['questionnaire_only'])) {
                if (!$legacy && $t['role']==='customer' && self::thanks($t['text'])) continue;
                if ($calendarProof && $t['role']==='customer' && preg_match('~\A(?:👌|(?:спасибо(?: большое)? за ответ\h*,\h*)?'
                    .'при раннем бронировании как происходит оплата(?: у вас)?[?]?)\z~iu',trim($t['text']))) continue;
                return $result('unverified');
            }
            $text=$t['text'];
            if ($t['role']==='manager') {
                if (preg_match('~\b(?:нет мест|мест нет|снят\pL* с продажи|не ?актуальн\pL*|распродан\pL*|аннулир\pL*|цена изменилась)\b~iu',$text)) {
                    return $result('changed');
                }
                continue;
            }
            if ($t['role']==='ai' && self::prompt($text,$legacy)) return $result('changed');
            if ($t['role']!=='customer') continue;
            if (self::reset($text)) return $result('changed');
            $interest=Manager3IdeaInterest::classify($text,[]);
            if (in_array($interest,['price','pause'],true) || preg_match('~\b(?:подумать|посоветуюсь|дороговато|подумаем|возможно,? позже)\b~iu',$text)) $fresh=false;
            if (($page!==null || $calendar) && preg_match('~\A(?:(?:бронируем|бер[её]м|подходит|выбрали)\h+)?(?:первый|второй|третий|четв[её]ртый|пятый|последний|№?\d{1,2})(?:[.!?])?\z~iu',trim($text))) return $result('changed');
            if (preg_match('~\b(?:первый|второй|третий|четв[её]ртый|пятый|последний|\d{1,2}-?й?)\h+(?:вариант|отель|тур)\b'
                .'|\bвариант\h*№?\h*\d|(?:нравится|понравил\pL*|выбрал\pL*|бронируем).{0,30}[a-z]{3}~iu',$text)) {
                if (preg_match('~\b(?:не|нет|если|либо|или)\b~iu',$text)) return $result('changed');
                if ($calendar) return $result('changed');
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
            $extra=($legacy ? [] : self::tourLimit($text)) ?: self::criteria($text,$t['at'],$legacy);
            if (isset($extra['destination'])) $alternative=null;
            foreach (['adults','children'] as $name) {
                if (isset($extra[$name]) && !isset($wanted[$name])) $wanted[$name]=$extra[$name];
            }
            if (array_diff_assoc($extra,$wanted) || preg_match('~\b(?:поменя\pL*|измен\pL*|друг\pL* (?:дат\pL*|отел\pL*|стран\pL*)'
                .'|пересчит\pL*|подешевле|дешевле|не подход\pL*|добавить реб[её]нка|а если)\b~iu',$text)) {
                $out=$result('changed');
                if (!$calendar && $i===count($turns)-1 && self::dateGap($text,$extra,$options,$now)) $out['gap']='date';
                return $out;
            }
        }
        if (!$known) return $result('no_request');
        if ($calendar) {
            $reason='calendar';
            if ($change) return self::contradicts($change,$wanted,$now)
                ? ['fit'=>'mismatch']+$result('compared') : $result('no_options');
            if (!isset($wanted['from'],$wanted['min_nights'])) return $result('no_request');
            foreach ($options as $o) {
                if ($o['departure']<=$now || $o['departure']<$wanted['from'] || $o['departure']>$wanted['until']
                    || $o['nights']<$wanted['min_nights'] || $o['nights']>$wanted['max_nights']
                    || (isset($wanted['return_by']) && $o['departure']+86400*$o['nights']>$wanted['return_by'])) continue;
                return ['fit'=>'partial']+$result('compared');
            }
            if ($calendarProof) return $result('unverified');
            return ['fit'=>'mismatch']+$result('compared');
        }
        if (isset($wanted['destination'],$wanted['resort'])) self::regions($wanted,$options,$body);
        if ($pick!==null) $options=[$options[$pick]];
        if ($page!==null) {
            // After an unambiguous choice, another variant's missing date
            // cannot erase the selected departure. Keep the full-page guard otherwise.
            if ($undated && ($pick===null || $options[0]['departure']===null)) return self::undatedFit($wanted,$options,$now)
                ? ['fit'=>'partial']+$result('compared') : $result('no_options');
            $fit=self::pageFit($wanted,$options,$now);
            if (!$fit) return $result('no_options');
            if ($fit==='expired') return $result('expired');
            return ['fit'=>$fit==='incomplete'?'partial':$fit,
                'fresh'=>$fresh && empty($wanted['unresolved']) && $fit!=='incomplete']+$result('compared');
        }
        // Parallel ceilings cannot validate a fare. Check the other route
        // only on a destination veto, keeping any subsequent party evidence.
        $fit=Manager3TripFit::compare($wanted,$options,$now);
        if ($alternative!==null && !empty($fit['wrong_destination'])) {
            $wanted['destination']=$alternative;
            $fit=Manager3TripFit::compare($wanted,$options,$now);
        }
        if (!$fit) return $result('expired');
        if ($alternative!==null && $fit['fit']==='match') return ['fit'=>'partial']+$result('compared');
        if ($fit['fit']==='unknown') {
            if (!$legacy && self::partial($wanted,$options,$now)) return ['fit'=>'partial']+$result('compared');
            // Signal only an actual, dated alternative in this exact delivery.
            if ($alternative!==null && $offer===count($turns)-1 && array_keys($wanted)===['destination']) {
                foreach ($options as $o) {
                    if (($o['destination']??null)===$wanted['destination'] && $o['departure']===$fit['departure']
                        && $o['amount']===$fit['amount']) $reason='parallel_limits';
                }
            }
            return $result('no_request');
        }
        if ($fit['fit']==='match' && isset($wanted['return_by'])) {
            // Hotel nights alone can prove that a stay is too long. They
            // cannot prove the time of a return flight or grant extra time.
            $possible=array_filter($options,static fn(array $o):bool=>$o['departure']+$o['nights']*86400<=$wanted['return_by']);
            $short=Manager3TripFit::compare($wanted,$possible,$now);
            if (($short['fit'] ?? null)==='match') $fit=$short;
            else $fit['fit']='partial';
        }
        $out=['fresh'=>$fresh && empty($wanted['unresolved']),'fit'=>$fit['fit']]+$result('compared');
        // A short final answer may have no date of its own. Preserve only a
        // check of this delivery, never its price or the substitute's date.
        if (!$legacy && $form && $fresh && $offer===count($turns)-1 && !empty($fit['wrong_origin'])
            && (Manager3TripAnswers::reviewSoon($wanted,$now)
                || ($body!==null && self::familyRoute($wanted,$options,$now)))) $out['review_soon']=true;
        if ($out['fresh'] && $fit['fit']==='match' && isset($wanted['from'])) {
            $day=(new DateTimeImmutable('@'.$now))->setTimezone(new DateTimeZone('Europe/Moscow'))->setTime(0,0);
            $out['days']=intdiv($fit['departure']-$day->getTimestamp(),86400);
        }
        return $out;
    }

    /** A budget increase explicitly proposed by the manager only describes
     * the printed alternatives. Never recover a price or a positive fit. */
    private static function aboveLimit(array $turns,int $offer,array $invalid,int $now): bool
    {
        if ($offer<4 || $offer!==count($turns)-1) return false;
        $last=$turns[$offer];
        if ($now-$last['at']>=Manager3IdeaValue::ACTIVITY_WINDOW || !str_contains($last['text'],'🌴')) return false;
        $text=preg_replace('~\h+~u',' ',trim($last['text']));
        if (ManagerSentSelectionPage::eligible($text)) {
            $text=preg_replace('~\s+(?:Все варианты и )?подробности: https?://\S+\z~iu','',$text);
        }
        if (!preg_match('~\A([^\d₽$€«»"<>]{0,700}?)\bв бюджете до ([1-9]\d{1,2}) 000 рублей это все (?:подходящие )?варианты'
            .'[^\d₽$€!?«»"<>:]{0,150}\.\s+Если (?:готовы рассмотреть|допускаете) увеличение бюджета, (?:могу предложить|предлагаю) '
            .'(?:следующие|такие) отели:\s+(.+?)\s+📅 ?Вылет (\d\d)\.(\d\d), (?:[1-9]|[12]\d) ноч(?:ь|и|ей)\.?\z~isu',$text,$m)
            || preg_match('~не в бюджете|номер на|за номер|на одного|на человека|за человека|с человека|за ночь|доплат|по цене|недоступ|распродан|отмен|аннулир|\bнет мест\b~iu',$text)) return false;
        $limit=(int)$m[2];
        $rows=preg_split('~\R~u',$m[3]);
        if (count($rows)<2 || count($rows)>20) return false;
        foreach ($rows as $line) {
            if (!preg_match("~\A🌴 ?[a-z][a-z &'.()/-]{1,90} [1-5] ?[—–-] ?([1-9]\\d{1,2}) (\\d{3}) ₽\\z~iu",trim($line),$price)
                || (int)($price[1].$price[2])<=$limit*1000) return false;
        }
        $asked=false;
        for ($i=$offer-1;$i>=2;--$i) {
            $t=$turns[$i];
            if (isset($invalid[$i]) || !empty($t['questionnaire_only'])) return false;
            if ($t['role']==='manager' && self::candidate($t['text'])) break;
            if ($t['role']==='customer') {
                $reply=preg_replace('~\b[1-5](?=\h*(?:зв[её]зд|но\b))~iu','',$t['text']);
                if (self::reset($reply) || Manager3TripFit::destination($reply)!==null
                    || !preg_match('~\b(?:пляж\pL*|вариант\pL*|отел\pL*|зв[её]зд\pL*)\b~iu',$reply)
                    || preg_match('~[\d₽$€]|бюджет|согласны|дороже|лимит|дешевле|оплат|подходит|заброниров|передум|отказ|тысяч|человек|взросл|реб[её]н|дет[ье]|даты|вылет|увелич|доплат~iu',$reply)) return false;
                $asked=$asked || str_contains($reply,'?') || preg_match('~\bещ[её]\b~iu',$reply);
            } elseif ($t['role']!=='manager') return false;
        }
        if (!$asked || $i<2 || $turns[$i]['role']!=='manager' || !self::candidate($turns[$i]['text'])
            || isset($invalid[$i-1]) || isset($invalid[$i-2])) return false;
        $range=$turns[$i-2];
        $budget=$turns[$i-1];
        if ($range['role']!=='customer' || $budget['role']!=='customer'
            || !empty($range['questionnaire_only']) || !empty($budget['questionnaire_only'])
            || $last['at']-$range['at']>86400 || !preg_match('~\A[2-9] взрослых (\d\d?[-–—]\d\d? \pL+)\z~iu',trim($range['text']),$dates)
            || !preg_match('~\Aбюджет ([1-9]\d{1,2})[-–—]'.$limit.'\z~iu',trim($budget['text']),$min)
            || (int)$min[1]>=$limit) return false;
        $window=Manager3TripFit::request($dates[1],$range['at']);
        if (!isset($window['from'],$window['until']) || !empty($window['unresolved'])) return false;
        $first=(new DateTimeImmutable('@'.$window['from']))->setTimezone(new DateTimeZone('Europe/Moscow'));
        $day=$first->setDate((int)$first->format('Y'),(int)$m[5],(int)$m[4]);
        return $day->format('d.m')===$m[4].'.'.$m[5] && $day->getTimestamp()>$now
            && $day->getTimestamp()>=$window['from'] && $day->getTimestamp()<=$window['until'];
    }

    /** An uncertain tariff does not disprove an independently fixed route.
     * Require every complete option to confirm the same origin conflict. */
    private static function familyRoute(array $wanted,array $options,int $now): bool
    {
        if (empty($wanted['family_route']) || !isset($wanted['from'],$wanted['until'],$options[0]['city_key'])
            || $wanted['from']!==$wanted['until'] || isset($wanted['return_by'])) return false;
        foreach ($options as $option) {
            if ($option['departure']!==$wanted['from'] || ($option['city_key']??null)!==$options[0]['city_key']) return false;
        }
        // Local calendar check only. The actual comparison remains unresolved.
        unset($wanted['unresolved']);
        return Manager3TripAnswers::reviewSoon($wanted,$now);
    }

    /** After a customer narrows an airport list, a country clarification
     * need not erase a verified group. Require both independent conflicts
     * on every live row. Tariff categories alone cannot disprove a party. */
    private static function familyConflict(array $turns,int $offer,array $invalid,array $options,int $now): bool
    {
        if ($offer<13 || $offer!==count($turns)-1 || !$options) return false;
        $first=$offer-13;
        if (array_intersect(range($first,$offer),array_keys($invalid))) return false;
        $rows=array_slice($turns,$first);
        if ($rows[9]['at']-$rows[0]['at']>7200 || $rows[13]['at']-$rows[0]['at']>86400
            || $rows[10]['at']-$rows[9]['at']>300 || $now-$rows[0]['at']>=Manager3IdeaValue::ACTIVITY_WINDOW
            || $rows[10]['role']!=='ai' || !ManagerRequestService::isConfirmation($rows[10]['text'],true)
            || $rows[11]['role']!=='manager' || !preg_match('~\A(?:(?:добрый день|здравствуйте)[.!]\s*)?(?:менеджер подключился[.!]\s*)?какая страна (?:вас )?интересует\?\z~iu',trim($rows[11]['text']))
            || $rows[12]['role']!=='customer' || !preg_match('~\A\pL+(?:,\h*\pL+)?\z~u',trim($rows[12]['text']))) return false;
        $countries=array_map([Manager3TripFit::class,'destination'],preg_split('~,\h*~u',trim($rows[12]['text'])));
        if (in_array(null,$countries,true)) return false;
        foreach (['city','city','adults','children','nights'] as $index=>$key) {
            $i=2*$index;
            if ($rows[$i]['role']!=='ai' || self::prompt($rows[$i]['text'],false)!==$key
                || $rows[$i+1]['role']!=='customer') return false;
        }
        $cities=array_map([Manager3OfferGap::class,'cityKey'],explode(',',$rows[1]['text']));
        $chosen=Manager3OfferGap::cityKey($rows[3]['text']);
        if (count($cities)<2 || count($cities)>4 || in_array(null,$cities,true)
            || count(array_unique($cities))!==count($cities) || !in_array($chosen,$cities,true)
            || !preg_match('~\A[1-6]\z~',trim($rows[5]['text']))
            || !preg_match('~\A(?:да,?\h+)?2 (?:реб[её]нка|детей)\s+(?:1[0-7]|[0-9]) (?:и )?(?:1[0-7]|[0-9]) лет[.]?\z~iu',trim($rows[7]['text']))
            || !preg_match('~\A(?:[1-9]|1\d|2[0-8])\z~',trim($rows[9]['text']))) return false;
        foreach ($options as $o) {
            if (!isset($o['adults'],$o['children'],$o['city_key']) || $o['departure']<=$now
                || $o['city_key']===$chosen || $o['adults']+$o['children']===(int)$rows[5]['text']+2
                || !in_array($o['destination']??null,$countries,true)) return false;
        }
        return true;
    }

    /** Resolve calendar evidence only. Keep the delivery and all later
     * replies intact. No destination, price or permission follows from this. */
    private static function calendarRequest(array $turns,int $offer,array $invalid): ?array
    {
        $last=$offer-1;
        if ($last<0 || isset($invalid[$last])) return null;
        $row=$turns[$last];
        if ($turns[$offer]['at']-$row['at']>Manager3IdeaValue::ACTIVITY_WINDOW) return null;
        if ($row['role']==='customer' && empty($row['questionnaire_only']) && !self::reset($row['text'])) {
            $text=$row['text'];
            // A second date, condition or stay can name another trip.
            if (preg_match_all('~\d[./]\d~u',$text)!==1 || preg_match_all('~\bноч(?:ь|и|ей)\b~iu',$text)!==1
                || preg_match('~[«»"<>]|https?:|\b(?:вернуть\pL*|возврат\pL*|обратн\pL*|возвращ\pL*|только не|не ищем|не едем|не интересует|отбой|отмен\pL*|если|раньше|прошл\pL*|вместо|или с|кроме|до|после)\b|\d\h*(?:янв|фев|мар|апр|мая|июн|июл|авг|сен|окт|ноя|дек)~iu',$text)
                || !preg_match('~^\h*(?:вылет\h+)?с\h+(\d\d?\.\d\d)\h*(?:±|\+/?[-–])\h*([1-7])\h*д(?:ень|ня|ней)\h*\R'
                    .'\h*(?:на\h+)?(\d\d?(?:[-–]\d\d?)?\h+ноч(?:ь|и|ей))\h*\r?$~imu',$text,$m)) return null;
            $range=Manager3TripFit::request("с $m[1] на $m[3]",$row['at']);
            if (!isset($range['from'],$range['min_nights'])) return null;
            $range['from']-=(int)$m[2]*86400;
            $range['until']+=(int)$m[2]*86400;
            return $range;
        }
        if (!$last || isset($invalid[$last-1]) || !in_array($row['role'],['ai','system'],true) || !ManagerRequestService::isConfirmation($row['text'],true)
            || $row['at']-$turns[$last-1]['at']>300) return null;
        return self::interruptedForm($turns,$last,$invalid,$turns[$offer]['at']);
    }

    /** One price enquiry may interrupt the city step. Revalidate every pair
     * in the prefix ending just before $last. The live path separately
     * requires a confirmed handoff, which the archive must never invent. */
    private static function interruptedForm(array $turns,int $last,array $invalid,int $sent): ?array
    {
        for ($i=max(0,$last-17);$i+5<$last;++$i) {
            if ($turns[$i]['role']!=='ai' || self::prompt($turns[$i]['text'],false)!=='date') continue;
            $form=array_slice($turns,$i,$last-$i);
            if (array_intersect(range($i,$last-1),array_keys($invalid))
                || $sent-$form[0]['at']>Manager3IdeaValue::ACTIVITY_WINDOW
                || $form[2]['role']!=='ai' || self::prompt($form[2]['text'],false)!=='city'
                || $form[3]['role']!=='customer' || $form[4]['role']!=='customer'
                || !preg_match('~\A(?:[\pL-]+\h+){0,4}цена по раннему бронированию\?\z~iu',trim($form[3]['text']))
                || self::reset($form[3]['text']) || Manager3TripFit::destination($form[3]['text'])!==null
                || preg_match('~\b(?:вместо|если|не|нет|из|вылет\pL*|уже|друг\pL*|отмен\pL*|перенос\pL*)\b~iu',$form[3]['text'])) return null;
            array_splice($form,3,1);
            $form[1]['text']=preg_replace('~\A,\h*(?=с\h+\d)~iu','',trim($form[1]['text']));
            $pos=0;
            $parsed=self::form($form,$pos,count($form),[],false,false);
            if ($pos===count($form)-1 && isset($parsed['from'],$parsed['city_key'],$parsed['min_nights'],$parsed['adults'])) return $parsed;
        }
        return null;
    }

    /** Some delivered templates have hotel dates but no verified total
     * or route. Require every offer row, never parse a flight as a stay.
     * This path cannot confirm a full match, price or ranking change. */
    public static function calendar(string $body,int $sent): array
    {
        if (!$body || preg_match('~нет мест|мест нет|снят[аы]? с продажи|не ?актуальн|недоступ|распродан|аннулир|отмен|напомин|возвращаюсь|за человека|на человека|за ночь~iu',$body)) return [];
        $fire=substr_count($body,'🔥');
        if ($fire) {
            $template=substr_count($body,'📅')===0 && substr_count($body,'🏩')===$fire;
            $pattern=$template
                ? '~^\h*✈️?\h*Вылет:\h*(\d\d)\.(\d\d)\h*\R\h*🌛\h*Ночей:\h*([1-9]|[12]\d)\h*\r?$~mu'
                : '~^\h*📅\h*(\d\d)\.(\d\d)\h+на\h+(?:🌙\h*)?([1-9]|[12]\d)(?:\+[1-3])?\h+ноч(?:ь|и|ей)\h*\r?$~mu';
            if (!$template && ($fire!==substr_count($body,'📅') || !preg_match('~^[\h]*(?:🌴|🏨)\h*\pL~mu',$body))) return [];
            if (preg_match_all('~^\h*🔥\h*(?:Цена:\h*)?[1-9][\d\h]{3,10}\h+RUB(?: за тур)?\h*\r?$~mu',$body)!==$fire) return [];
        } else {
            if (str_contains($body,'📅')) return [];
            $pattern='~^\h*(\d\d)\.(\d\d),\h*([1-9]|[12]\d)(?:\+[1-3])?н\.?,\h*[^\r\n]{2,130}[1-5]\*,\h*[^\r\n]{2,80},\h*[1-9][\d\h]{3,10}\h+RUB\h*\r?$~mu';
        }
        $count=preg_match_all($pattern,$body,$rows,PREG_SET_ORDER);
        if (!$count || $count>20 || ($fire && $fire!==$count) || preg_match_all('~\bRUB\b|₽|\bруб~iu',$body)!==$count) return [];
        $day=(new DateTimeImmutable('@'.$sent))->setTimezone(new DateTimeZone('Europe/Moscow'))->setTime(0,0);
        $options=[];
        foreach ($rows as [, $d,$m,$n]) {
            $year=(int)$day->format('Y')+((int)$m<(int)$day->format('m') ? 1 : 0);
            if (!checkdate((int)$m,(int)$d,$year)) return [];
            $departure=$day->setDate($year,(int)$m,(int)$d);
            if ($departure->getTimestamp()<=$sent || $departure>$day->modify('+1 year')) return [];
            $options[]=['departure'=>$departure->getTimestamp(),'nights'=>(int)$n];
        }
        return $options;
    }

    /** A thin request or a missing option attribute can explain part of
     * a quote. Never boost it, combine alternatives or count the party twice. */
    private static function partial(array $request,array $options,int $now): bool
    {
        foreach ($options as $option) {
            // Unknown for one valid variant means no known constraint was
            // violated, including its dates, duration and total budget.
            if ((Manager3TripFit::compare($request,[$option],$now)['fit'] ?? null)!=='unknown') continue;
            if (isset($request['return_by']) && $option['departure']+$option['nights']*86400>$request['return_by']) continue;
            $confirmed=(int)isset($request['from'])+(int)isset($request['min_nights'])+(int)isset($request['budget']);
            foreach (['city_key','destination','adults'] as $name) {
                if (isset($request[$name]) && $request[$name]===($option[$name] ?? null)) ++$confirmed;
            }
            if (isset($request['party_size'])) {
                if (!isset($option['adults']) || $option['adults']+($option['children'] ?? 0)!==$request['party_size']) continue;
                if (!isset($request['adults'])) ++$confirmed;
            }
            if ($confirmed>=2) return true;
        }
        return false;
    }

    /** A missing calendar field blocks pricing and the full comparison.
     * Only one independently supported variant may justify partial coverage. */
    private static function undatedFit(array $request,array $options,int $now): bool
    {
        // A dated option can still prove an exact future date and either
        // the party or both origin and duration. Check that option in
        // isolation. A snapshot never proves the requested destination.
        if (empty($request['unresolved']) && isset($request['from'],$request['until'],$request['destination'],$request['adults'])
            && $request['from']===$request['until'] && $request['from']>$now) {
            foreach ($options as $o) {
                if ($o['departure']!==$request['from'] || $o['nights']===null
                    || (isset($request['budget']) && !isset($o['amount']))
                    || (isset($request['city_key']) && !isset($o['city_key']))) continue;
                $party=$o['adults']===$request['adults'] && $o['children']===($request['children']??0);
                $stay=$o['adults']===null && isset($request['city_key'],$request['min_nights'])
                    && ($request['children']??null)===0;
                if (($party || $stay) && self::pageFit($request,[$o],$now)==='incomplete') return true;
            }
        }
        if (!isset($request['city_key'],$request['adults'],$request['min_nights'],$request['max_nights'])) return false;
        foreach ($options as $o) {
            if ($o['nights']===null || ($o['departure']!==null && ($o['departure']<=$now
                    || (isset($request['from']) && ($o['departure']<$request['from'] || $o['departure']>$request['until']))
                    || (isset($request['return_by']) && $o['departure']+$o['nights']*86400>$request['return_by'])))
                || $o['city_key']!==$request['city_key'] || $o['adults']!==$request['adults']
                || (isset($request['party_size']) && $o['adults']+$o['children']!==$request['party_size'])
                || (isset($request['children']) && $o['children']!==$request['children'])
                || $o['nights']<$request['min_nights'] || $o['nights']>$request['max_nights']
                || (isset($request['budget'],$o['amount']) && $o['amount']>$request['budget'])) continue;
            return true;
        }
        return false;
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
            if (isset($request['party_size'])) {
                $unknown=true;
                if (isset($o['adults'],$o['children']) && $o['adults']+$o['children']!==$request['party_size']) {
                    $conflict=true;
                    continue;
                }
            }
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

    /** A country's match cannot alone satisfy a named resort. A route
     * without the corresponding resort remains unknown, not a conflict. */
    private static function regions(array &$wanted,array &$options,?string $body): void
    {
        preg_match_all('~^\h*✈\x{fe0f}?[^\r\n→]+→\h*([^\r\n]+)$~mu',str_replace("\r",'',$body ?? ''),$routes);
        foreach ($options as $i=>&$option) {
            if ($option['destination']!==$wanted['destination']) continue;
            $route=$body===null ? ($option['resort'] ?? '') :
                match(count($routes[1])) { 1=>$routes[1][0],count($options)=>$routes[1][$i],default=>'' };
            $region=Manager3TripFit::resort($route,$option['destination']);
            if (in_array($wanted['resort'],['хайнань','сочи','коломбо'],true)
                && preg_match('~\b'.preg_quote($wanted['resort'],'~').'\b~iu',$route)) $region=$wanted['resort'];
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
    public static function body(string $text,int $sent): string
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
    private static function criteria(string $text,int $at,bool $legacy): array
    {
        if (preg_match('~[«»"“”>]|https?:|\b(?:либо|или|раньше|прошл\pL*|ранее|были|возможно|вместо|если|не(?! (?:более|больше)))\b~iu',$text)) {
            return [];
        }
        $text=self::normalize($text);
        if (!$legacy) {
            $text=self::tripLiteral($text);
            $text=preg_replace('~\bсо? (\d{1,2})-(?:го|ого) (?=января|февраля|марта|апреля|мая|июня|июля|августа|сентября|октября|ноября|декабря)~iu','с $1 ',$text);
            if (preg_match('~\A(?:вылет(?:еть)?\h+)?с\h+(\d{1,2})[.,](\d\d)\h+в любой день (до|по) (\d{1,2}\.\d\d)[.!]?\z~iu',trim($text),$m)) {
                return Manager3TripFit::request("с $m[1].$m[2] $m[3] $m[4]",$at);
            }
        }
        $ask=Manager3TripFit::request($text,$at);
        // A group size is useful for a date check, but cannot establish
        // adults/children, a tariff, or an actionable price.
        if (!$legacy && isset($ask['from']) && preg_match('~\bтур на (двоих|троих|четверых) с \d{1,2} \pL+(?: 20\d\d)?[.!?]?\z~iu',$text,$party)) {
            $ask['party_size']=['двоих'=>2,'троих'=>3,'четверых'=>4][mb_strtolower($party[1],'UTF-8')];
            $ask['unresolved']=true;
        }
        $place=Manager3TripFit::destination($text);
        if (!$legacy && !$place && preg_match('~\A(?:в |на )?(нячанг|фукуок|хайнань)(?: (?:с )?\d{1,2}\.\d\d(?:\.(?:20)?\d\d)?(?: на (?:одного|двоих|троих))?)?[.!]?\z~iu',$text,$m)) {
            $ask+=Manager3TripFit::islandOrResort($m[1]);
        }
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
        $region=Manager3TripFit::resort($text);
        return ['destination'=>$country]+($region ? ['resort'=>$region] : []);
    }

    private static function thanks(string $text): bool
    {
        return preg_match('~\A(?:спасибо(?: большое)?|большое спасибо|благодарю)[.!]*\z~iu',trim($text))===1;
    }

    private static function countryCeiling(array $row): ?string
    {
        if ($row['role']!=='customer' || !empty($row['questionnaire_only'])
            || !preg_match('~\A(?:(?:на|в|во)\h+)?(\pL[\pL-]+)\h+(?:бюджет:?\h+)?до\h+'
                .'[1-9]\d{2}(?:\h?000\h*(?:₽|руб(?:лей)?|RUB))?[.!]?\z~iu',trim($row['text']),$m)) return null;
        $country=Manager3TripFit::destination($m[1]);
        // Do not broaden an explicitly named resort to its entire country.
        $name=preg_replace('~ию\z~u','ия',mb_strtolower($m[1],'UTF-8'));
        return $country!==null && $name===mb_strtolower($country,'UTF-8') ? $country : null;
    }

    /** A separate explicit ceiling for the entire trip or named group.
     * Never multiply a per-person price or guess a currency or group composition. */
    private static function tourLimit(string $text): array
    {
        if (!preg_match('~\b(?:двоих|троих|четверых|тур|поездку)\b~iu',$text)) return [];
        $text=preg_replace('~\h+~u',' ',trim($text));
        $scope='(?:(?:на|за) (?:двоих|троих|четверых|весь тур|всю поездку)|за тур)';
        $limit='(?:до|не более|не больше|максимум) [1-9][\pL\d .,₽]{1,34}';
        if (!preg_match('~\A(?:(?:общий )?бюджет:? )?(?:('.$scope.'):? ('.$limit.')|('.$limit.') ('.$scope.'))[.!]?\z~iu',$text,$m)) return [];
        $money=BudgetParser::parse('общий бюджет '.($m[2]?:$m[3]));
        $fields=$money['changes']??[];
        $amount=$fields['budget.max']??null;
        if (empty($money['only_budget']) || ($fields['budget.basis']??'')!=='total' || ($fields['budget.currency']??'')!=='RUB'
            || !is_int($amount) || $amount<10000 || $amount>10000000) return [];
        $size=['двоих'=>2,'троих'=>3,'четверых'=>4][mb_strtolower(explode(' ',$m[1]?:$m[4])[1],'UTF-8')]??null;
        return ['budget'=>$amount]+($size ? ['party_size'=>$size] : []);
    }

    /** null means evidence was blocked, [] means verified but insufficient. */
    private static function request(array $turns,int $offer,array $invalid,int $now,bool &$fresh,bool $legacy,string &$reason,bool $calendarOnly): ?array
    {
        $request=[];
        $first=$last=$terms=null;
        $restricted=false;
        for ($i=0;$i<$offer;++$i) {
            $row=$turns[$i];
            $at=$row['at'];
            if (isset($invalid[$i])) {
                $request=[];
                $reason='request_context';
                $restricted=true;
                continue;
            }
            if ($row['role']==='ai' && self::prompt($row['text'],$legacy)) {
                $form=self::form($turns,$i,$offer,$invalid,$legacy,$calendarOnly);
                $reason='form';
                // A verified new form can supersede an inaccessible question.
                // A trailing answer about nights alone cannot reconstruct the trip.
                $restricted=$form===null || (!$legacy && $restricted && !isset($form['from']) && isset($form['min_nights']));
                $request=$restricted ? [] : $form;
                $first=$at;
                $last=$turns[$i]['at'];
                $terms=$i;
                continue;
            }
            if ($row['role']!=='customer') continue;
            $text=$row['text'];
            if (!$legacy && self::thanks($text)) continue;
            if (!$legacy && $request && preg_match('~\A[1-5]\s*[*★](?:[., ]+[1-5]\s*[*★])*[.]?\z~u',trim($text))) {
                $request['unresolved']=true;
                continue;
            }
            if (!empty($row['questionnaire_only']) || self::reset($text)) {
                $request=[];
                $reason='request_context';
                $restricted=!empty($row['questionnaire_only']);
                continue;
            }
            if (!$legacy && ($limit=self::tourLimit($text))) {
                // A price alone cannot supply an itinerary, cross a manager
                // reply, or extend the lifetime of an older request.
                $handoff=$i+2===$offer && !isset($invalid[$i+1]) && in_array($turns[$i+1]['role'],['ai','system'],true)
                    && ManagerRequestService::isConfirmation($turns[$i+1]['text'],true);
                if (!isset($request['from'],$request['min_nights']) || $terms!==$i-1
                    || (!$handoff && $i+1!==$offer) || $at-$last>86400 || $at-$first>2*86400) {
                    $request=[];
                    continue;
                }
                if (isset($limit['party_size'])) {
                    if (!isset($request['adults'],$request['children'])) $request['unresolved']=true;
                    elseif ($request['adults']+$request['children']!==$limit['party_size']) return null;
                }
                $request=$limit+$request;
                continue;
            }
            $fields=self::criteria($text,$at,$legacy);
            if (!$fields) continue;
            // A short answer between a missing prompt and the next form
            // question cannot lift the restriction on the interrupted form.
            if (!$legacy && $restricted && isset($invalid[$i-1]) && $turns[$i-1]['role']==='ai'
                && !isset($fields['from'],$fields['min_nights']) && $i+1<$offer
                && $turns[$i+1]['role']==='ai' && self::prompt($turns[$i+1]['text'],false)) continue;
            if (!$request || $at-$last>86400 || $at-$first>2*86400
                || (isset($fields['destination'],$request['destination']) && $fields['destination']!==$request['destination'])) {
                $request=[];
                $first=$at;
            }
            $request=$fields+$request;
            $terms=$i;
            $last=$at;
            $restricted=false;
        }
        if ($restricted) return null;
        if ($first!==null && $now-$first>Manager3IdeaValue::ACTIVITY_WINDOW) $fresh=false;
        return ($last===null || $turns[$offer]['at']-$last>Manager3IdeaValue::ACTIVITY_WINDOW) ? [] : $request;
    }

    private const MONTHS='январь февраль март апрель май июнь июль август сентябрь октябрь ноябрь декабрь';
    private static function prompt(string $text,bool $legacy): ?string
    {
        if (!$legacy && preg_match(Manager3TripAnswers::EARLY_PERIOD,trim($text))) return 'period';
        if (!$legacy && trim($text)==='Вы указали срок поездки в днях. Сколько ночей нужно в отеле? Напишите, например, «6 ночей».') return 'hotel_nights';
        if (!$legacy && trim($text)==='Вы указали два города вылета. Какой из них взять для первого подбора?') return 'first_city';
        return preg_match(Manager3TripAnswers::PERIOD,trim($text)) ? 'period' : Manager3TripAnswers::prompt($text);
    }

    /** Normalize only literal travel details. The age following a single
     * child is neither another passenger nor a second departure date. */
    private static function tripLiteral(string $text): string
    {
        $text=preg_replace('~\b([1-6])\h+(?:вз\.?|взросл(?:ых|ый|ая))\h+и\h+(?:1|один)\h+(?:реб\.?|реб[её]нок)'
            .'\h+(?:[0-9]|1[0-7])\h+(?:лет|год|года)[.!]?\z~iu','$1 взрослых и 1 ребенок',$text);
        // A comma listing two consecutive days must not discard the first.
        return preg_replace_callback('~\A(с )?(\d{1,2}),\h*(\d{1,2}) (?=\pL+ на \d)~iu',
            static fn(array $m):string=>(int)$m[2]+1===(int)$m[3] ? "$m[1]$m[2]-$m[3] " : $m[0],$text);
    }

    private static function dateAnswer(string $text,int $at,string $question,bool $legacy): array
    {
        $text=preg_replace('~\A(?:здравствуйте|добрый день|доброе утро|добрый вечер)[\s,!.]+~iu','',$text);
        $text=preg_replace('~\s+~u',' ',self::normalize($text));
        $place=[];
        $period=str_contains($text,' по ');
        if (!$legacy) {
            $text=preg_replace('~\A(\d{1,2}\.\d{2}\.20\d\d *[-–—] *\d{1,2}\.\d{2}\.20\d\d) вылет\z~iu','$1',$text);
            if (preg_match('~\A(\pL+) (20\d\d)[.]?\z~u',$text,$month)) {
                $names=explode(' ',self::MONTHS);
                $index=array_search(mb_strtolower($month[1],'UTF-8'),$names,true);
                if ($index===false) return [];
                $first=(new DateTimeImmutable('@'.$at))->setTimezone(new DateTimeZone('Europe/Moscow'))->setTime(0,0)
                    ->setDate((int)$month[2],$index+1,1);
                $last=$first->modify('last day of this month')->getTimestamp();
                if ($last<$at || $first->getTimestamp()>$at+366*86400) return [];
                return ['from'=>$first->getTimestamp(),'until'=>$last,'unresolved'=>true];
            }
            $text=self::tripLiteral($text);
            $text=preg_replace('~\b(\d{1,2}\.\d\d)\. (20\d\d)\b~u','$1.$2',$text);
            $text=preg_replace('~\A(\d{1,2}\.\d\d) (20\d\d) по ~u','$1.$2 по ',$text);
            $text=preg_replace('~\A(с )?(\d{1,2} \pL+) (\d{1,2} (?:день|дня|дней))\z~iu','$1$2 на $3',$text);
            if (preg_match('~\A(\d{1,2}\.\d\d(?:\.20\d\d)?) \(вечер вылет\)-(\d{1,2}\.\d\d\.20\d\d)\z~iu',$text,$pair)) {
                $text=$pair[1].' по '.$pair[2];
                $period=true;
                $place['unresolved']=true;
            }
            if (preg_match('~\A(.+ \d{1,2}\h*ноч(?:ь|и|ей)) прямой перел[её]т\z~iu',$text,$flight)) {
                $text=$flight[1];
                $place['unresolved']=true;
            }
            $text=preg_replace('~\A(\d{1,2})[,\.]\h*(\d{2})[,\. ]\h*(20\d\d)\z~u','$1.$2.$3',$text);
            $text=preg_replace('~\b(\d{1,2})(?=ноч(?:ь|и|ей)\b)~iu','$1 ',$text);
            if (preg_match('~\A((?:с )?\d{1,2}\.\d{2}\.(?:20)?\d\d) (?:на )?(\d{1,2})-(\d{1,2}) дней\z~iu',$text,$range)
                && (int)$range[2]>=1 && (int)$range[2]<=(int)$range[3] && (int)$range[3]<=28) {
                $text=$range[1];
                $place['unresolved']=true;
            }
            if (preg_match('~\A([\pL-]+) (?=(?:с )?\d)~iu',$text,$m)) {
                $country=Manager3TripFit::destination($m[1]);
                $route=$country ? self::place($m[1],$country) : Manager3TripFit::islandOrResort($m[1]);
                if ($route) {
                    $place+=$route;
                    $text=substr($text,strlen($m[0]));
                }
            }
            if (preg_match('~\A(.+?) ([1-6]) взрослых ([23]) (?:детей|реб[её]нка)(?: ([0-9]|1[0-7]) и ([0-9]|1[0-7]) лет)?\z~iu',$text,$group)) {
                if (isset($group[4]) && $group[3]!=='2') return [];
                $place+=['adults'=>(int)$group[2],'children'=>(int)$group[3],'unresolved'=>true];
                $text=$group[1];
            }
            if (preg_match('~(?:, *| (?:к теплому морю )?)([1-6] взрослых и 1 ребенок)\z~iu',$text,$m)) {
                $party=Manager3TripFit::request($m[1],$at);
                if (!isset($party['adults'],$party['children'])) return [];
                $place+=$party;
                $text=substr($text,0,-strlen($m[0]));
            }
            // Expand a shared month before the same calendar validation.
            $text=preg_replace('~\A(с )?(\d{1,2}) (\pL+) по (\d{1,2}) \3 (20\d\d)\z~iu','$1$2 $3 $5 по $4 $3 $5',$text);
            $text=preg_replace('~\A(с )?(\d{1,2}) *(?:по|[-–—]) *(\d{1,2}) (\pL+(?: 20\d\d)?)(?= на |\z)~iu','$1$2 $4 по $3 $4',$text);
            if (preg_match('~\A(.+) на ([1-9]|1\d|2[0-8])[-–—]([1-9]|1\d|2[0-8]) ноч(?:и|ей)\z~iu',$text,$m)
                && (int)$m[2]<=(int)$m[3]) {
                $place+=['min_nights'=>(int)$m[2],'max_nights'=>(int)$m[3]];
                $text=$m[1];
            }
        }
        if (preg_match('~\A(.+?) (?:на )?(\d{1,2} (?:ночь|ночи|ночей)(?: \d взрослых)?)\z~iu',$text,$parts)
            && ModeledConversionQuestionnaireContext::accepts('date',$parts[1],$at)) {
            $text=$parts[1].' на '.$parts[2];
        } elseif (!ModeledConversionQuestionnaireContext::accepts('date',$text,$at)) {
            if (!preg_match('~\A((?:с )?\d{1,2}(?:\.\d{1,2}(?:\.\d{4})?)?\s*(?:по|[-–—])\s*\d{1,2}\.\d{1,2}(?:\.\d{4})?)'
                .'(?:[, ]+([\pL -]{3,48}))?[.!]?\z~iu',$text,$m)) return [];
            $text=$m[1];
            if (isset($m[2])) {
                $country=Manager3TripFit::destination($m[2]);
                if (!$country || isset($place['destination'])) return [];
                $place+=self::place($m[2],$country);
            }
        }
        $dates=Manager3TripFit::request($text,$at);
        if (!isset($dates['from'],$dates['until'])) return [];
        // A trip duration in days gives an upper bound, not a hotel night count.
        if ($dates['from']===$dates['until'] && preg_match('~\bна (\d{1,2}) (?:день|дня|дней)\z~iu',$text,$m)) {
            $dates['return_by']=$dates['from']+(int)$m[1]*86400;
        }
        if ($dates['until']>$dates['from'] && str_contains($question,'Когда планируете отдых?')
            && ($legacy ? str_contains($text,' по ') : $period)) {
            $dates['return_by']=$dates['until'];
        }
        return $dates+$place;
    }

    /** One uninterrupted questionnaire within two hours. A profile with
     * only a source journal must establish all terms used in this run. */
    private static function form(array $turns,int &$i,int $end,array $invalid,bool $legacy,bool $calendarOnly): ?array
    {
        $start=$turns[$i]['at'];
        $cursor=$i;
        // Consume an invalid answer as part of this form too. It must not
        // reappear as a direct request on the next iteration.
        while ($i+1<$end && $turns[$i+1]['role']==='customer') {
            ++$i;
            if ($i+1===$end || $turns[$i+1]['role']!=='ai' || !self::prompt($turns[$i+1]['text'],$legacy)) break;
            ++$i;
        }
        if ($i===$cursor || $turns[$i]['role']!=='customer' || $i-$cursor>=($legacy ? 16 : 18)) return null;
        $only=false;
        $seen=$out=[];
        for (;$cursor<$i;$cursor+=2) {
            $q=$turns[$cursor];
            $a=$turns[$cursor+1];
            $field=self::prompt($q['text'],$legacy);
            // An exact departure after an approximate month refines that
            // answer only within the originally named calendar month.
            if (!$legacy && $field==='date' && isset($seen['month'],$out['from'],$out['until'])
                && trim($q['text'])===ModeledConversionQuestionnaireContext::QUESTIONS['date']
                && !isset($invalid[$cursor]) && !isset($invalid[$cursor+1]) && $a['at']-$start<=7200) {
                $one=self::dateAnswer(trim($a['text']),$a['at'],$q['text'],false);
                if (!isset($one['from'],$one['until']) || count($one)!==2 || $one['from']!==$one['until']
                    || $one['from']<$out['from'] || $one['from']>$out['until']) return null;
                $out=$one+$out;
                unset($seen['month']);
                continue;
            }
            if (isset($invalid[$cursor]) || isset($invalid[$cursor+1]) || $a['at']-$start>7200) return null;
            $only=$only || !empty($a['questionnaire_only']);
            if ($field==='hotel_nights') {
                if (!isset($seen['days_only'])) return null;
                $field='nights';
            }
            if ($field==='first_city') {
                if (!isset($seen['cities']) || !in_array(Manager3OfferGap::cityKey(trim($a['text'])),$seen['cities'],true)) return null;
                $field='city';
            }
            if (isset($seen[$field])) {
                // An older questionnaire repeated the same departure window
                // after asking about nights. Only an exact confirmation can
                // complete it, never a different range or a new interpretation.
                if (!$legacy && $field==='period' && isset($seen['window'])
                    && $q['text']===$seen['window'] && preg_match(Manager3TripAnswers::EARLY_PERIOD,trim($q['text']),$pair)
                    && trim($a['text'])==="Можно вылететь в любой день с $pair[1] по $pair[2]") {
                    unset($seen['window']);
                    continue;
                }
                return null;
            }
            $text=trim($a['text']);
            if ($field==='city' && preg_match('~\A(?:не принципиально|без разницы|любой)[.!]?\z~iu',$text)
                && $cursor+2<$i && self::prompt($turns[$cursor+2]['text'],$legacy)==='city' && !isset($seen['flex'])) {
                $seen['flex']=true;
                continue;
            }
            // Both clarification prompts are owned messages. Only accept
            // the next literal answer after the corresponding ambiguous input.
            if (!$legacy && $cursor+2<$i) {
                $next=self::prompt($turns[$cursor+2]['text'],false);
                if ($field==='nights' && $next==='hotel_nights' && !isset($seen['days_only'])
                    && preg_match('~\A(?:на )?(?:[1-9]|1\d|2[0-9]) (?:день|дня|дней)[.!]?\z~iu',$text)) {
                    $seen['days_only']=true;
                    continue;
                }
                if ($field==='city' && $next==='first_city' && !isset($seen['cities'])) {
                    $parts=preg_split('~\h+или\h+~iu',$text,3);
                    if (count($parts)!==2) return null;
                    $cities=array_map([Manager3OfferGap::class,'cityKey'],$parts);
                    if (!$cities[0] || !$cities[1] || $cities[0]===$cities[1]) return null;
                    $seen['cities']=$cities;
                    continue;
                }
            }
            $seen[$field]=true;
            if ($field==='date') {
                if (preg_match('~\A(?:в любой день|любая дата|любой вылет)[.!]?\z~iu',$text)) continue;
                if (!$legacy && preg_match('~\A(январь|февраль|март|апрель|май|июнь|июль|август|сентябрь|октябрь|ноябрь|декабрь)\z~iu',$text,$month)) {
                    $names=explode(' ',self::MONTHS);
                    $number=array_search(mb_strtolower($text,'UTF-8'),$names,true)+1;
                    $at=(new DateTimeImmutable('@'.$a['at']))->setTimezone(new DateTimeZone('Europe/Moscow'));
                    $text.=' '.((int)$at->format('Y')+($number<(int)$at->format('n') ? 1 : 0));
                    $seen['month']=true;
                }
                $dates=self::dateAnswer($text,$a['at'],$q['text'],$legacy);
                if (!$dates || array_diff_assoc(array_intersect_key($dates,$out),$out)) return null;
                $out+=$dates;
                continue;
            }
            if ($field==='period') {
                if (!isset($out['from'],$out['until']) || $out['until']<=$out['from']
                    || (!preg_match(Manager3TripAnswers::PERIOD,trim($q['text']),$m)
                        && ($legacy || !preg_match(Manager3TripAnswers::EARLY_PERIOD,trim($q['text']),$m)))) return null;
                $answer=DateParser::periodAnswer($text);
                if (!$legacy && $text==="Даты поездки» — нужно вылететь $m[1] и вернуться $m[2]") $answer='trip';
                if (!$legacy && preg_match('~\Aв любой день(?: можно вылететь)?[.!]?\z~iu',$text)) $answer='window';
                if (!$legacy && !$answer && preg_match('~\A(?:вылететь|дата поездки) (.+?)[, ]+(?:и )?вернуться (.+?)\.?\z~iu',$text,$parts)) {
                    if (!ModeledConversionQuestionnaireContext::accepts('date',$parts[1].' по '.$parts[2],$a['at'])) return null;
                    $pair=Manager3TripFit::request($parts[1].' по '.$parts[2],$a['at']);
                    if (($pair['from'] ?? null)!==$out['from'] || ($pair['until'] ?? null)!==$out['until']) return null;
                    $answer='trip';
                }
                $correction=null;
                if (!$answer && !$legacy && $cursor>=2 && self::prompt($turns[$cursor-2]['text'],false)==='date'
                    && ModeledConversionQuestionnaireContext::accepts('date',trim($turns[$cursor-1]['text']),$turns[$cursor-1]['at'])) {
                    $correction=Manager3TripAnswers::periodDeparture($text,$a['at']);
                }
                if (!$answer && $correction===null) return null;
                foreach (['from'=>1,'until'=>2] as $key=>$index) {
                    $d=(new DateTimeImmutable('@'.$out[$key]))->setTimezone(new DateTimeZone('Europe/Moscow'));
                    if ($m[$index]!==$d->format(strlen($m[$index])===5?'d.m':'d.m.Y')) return null;
                }
                unset($out['return_by']);
                if ($correction!==null) {
                    $out['from']=$out['until']=$correction;
                } elseif ($answer==='trip') {
                    $out['return_by']=$out['until'];
                    $out['until']=$out['from'];
                } elseif ($answer==='window') $seen['window']=$q['text'];
                continue;
            }
            if ($field==='adults') {
                if (!$legacy) $text=preg_replace('~\A([1-6])\h*взр\.?\z~iu','$1',$text);
                // Two age literals are evidence of two children, never two
                // further travellers. Do not infer the tour operator's tariff.
                if (!$legacy && preg_match('~\A(двое|[1-6]) взрослых(?:,? и)? (?:2 (?:реб[её]нок|реб[её]нка|детей)|дети) '
                    .'(?:[0-9]|1[0-7])(?:\h*лет\h*| и )(?:[0-9]|1[0-7])\h*лет[.]?\z~iu',$text,$party)) {
                    $text=((int)$party[1] ?: 2).' взрослых и 2 детей';
                    $familyTariff=true;
                }
                if (!$legacy && preg_match('~\A([1-6])(?:\h+взросл(?:ых|ый|ая))?\h*(?:и|\+)\h*1\h*реб[её]нок\h+([0-9]|1[0-7])(?:\h*(?:год|года|лет))?[.]?\z~iu',$text,$m)) {
                    $text=$m[1].' взрослых и 1 ребенок';
                }
                $text=preg_replace('~\A([1-6])\h+(?:взрослых|парня|мужчины|мужчин|женщины|женщин|девушки|девушек)[.!]?\z~iu','$1',$text);
                $party=Manager3TripFit::request($text,$a['at']);
                if (isset($party['adults'],$party['children']) && count($party)===2 && $party['adults']<=6 && $party['children']<=3) {
                    if (array_diff_assoc(array_intersect_key($party,$out),$out)) return null;
                    $out+=$party;
                    continue;
                }
            }
            if ($field==='children') {
                $text=preg_replace('~\A([1-3])\s*(?:реб[её]н(?:ок|ка)|детей)\z~iu','$1',$text);
                if (!$legacy && preg_match('~\Aнет детей[.!]?\z~iu',$text)) $text='0';
                if (!$legacy && preg_match('~\Aреб[её]нок (?:[0-9]|1[0-7])\h*(?:год|года|лет)[.]?\z~iu',$text)) {
                    $text='1';
                    $out['unresolved']=true;
                }
            }
            if (!$legacy && $field==='city' && preg_match('~\A[1-9] (?:человека|человек),? вылет ([\pL-]+)\z~iu',$text,$city)) {
                $text=$city[1];
                $out['unresolved']=true;
            }
            if (!$legacy && $field==='nights') {
                $text=preg_replace('~\Aот (\d{1,2}) и более\z~iu','от $1',$text);
                if (preg_match('~\A\d{1,2}(?:,\h*\d{1,2}){1,6}\z~u',$text)) {
                    $numbers=array_map('intval',explode(',',$text));
                    if ($numbers!==range($numbers[0],end($numbers)) || $numbers[0]>=end($numbers)) return null;
                    $text=$numbers[0].'-'.end($numbers);
                }
            }
            if (!$legacy && $field==='nights' && preg_match('~\A(?:от )?(\d{1,2}) до (\d{1,2})\z~iu',$text,$range)) $text=$range[1].'-'.$range[2];
            if (!$legacy && $field==='nights') $text=preg_replace('~\A(\d{1,2})_(\d{1,2})\z~','$1-$2',$text);
            if (!$legacy && $field==='city' && preg_match('~\A\pL\.\pL+\z~u',$text) && Manager3OfferGap::cityKey($text)) {
                $out['city_key']=Manager3OfferGap::cityKey($text);
                continue;
            }
            if ($field==='nights' && preg_match('~\Aот\h+([1-9]|1\d|2[0-8])(?:\h+ноч(?:ь|и|ей))?[.!]?\z~iu',$text,$m)) {
                // 28 is the upper supported bound of the questionnaire.
                $text=$m[1].'-28';
            }
            if ($field==='ages') {
                // Years and months describe one child, never two. A quote
                // can contradict the count but cannot confirm the age tariff.
                if (!$legacy && ($out['children']??null)===1 && $cursor>=2
                    && self::prompt($turns[$cursor-2]['text'],false)==='children'
                    && preg_match(Manager3TripAnswers::MONTH_AGE,$text)) {
                    $out['unresolved']=true;
                    continue;
                }
                if (empty($out['children']) || preg_match_all('~\d+~',$text)!==$out['children']
                    || !preg_match('~\A(?:[0-9]|1[0-7])(?:\s*(?:,|и)\s*(?:[0-9]|1[0-7])){0,2}(?:\s+(?:год|года|лет))?[.]?\z~iu',$text) || ($legacy && preg_match('~год~iu',$text))) return null;
            } elseif (!ModeledConversionQuestionnaireContext::accepts($field,$text,$a['at'])) return null;
            if ($field==='country') {
                if (!$legacy && mb_strtolower($text,'UTF-8')==='тай') $text='Таиланд';
                $country=Manager3TripFit::destination($text);
                $place=$country ? self::place($text,$country) : ($legacy ? [] : Manager3TripFit::islandOrResort($text));
                if (!$place && !$legacy && isset($seen['window'],$out['city_key']) && !isset($out['destination'])) {
                    // A named airport or two possible countries do not prove
                    // a route. Keep the independent calendar and night checks.
                    $parts=array_map('trim',explode(',',$text));
                    if ((count($parts)===1 && TravelNames::airportCountryIso($text))
                        || (count($parts)===2 && Manager3TripFit::destination($parts[0]) && Manager3TripFit::destination($parts[1]))) {
                        $out['unresolved']=true;
                        continue;
                    }
                }
                if (!$place || (isset($out['destination']) && $out['destination']!==$place['destination'])) return null;
                if (!$legacy && array_diff_assoc(array_intersect_key($place,$out),$out)) return null;
                $out+=$place;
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
        if (in_array(null,$out,true)) return null;
        if (!empty($familyTariff)) {
            // Only the tariff is uncertain. Allow one verified automatic
            // handoff between the completed form and the manager's package.
            if (empty($out['unresolved']) && $field==='nights' && count($seen)===5
                && isset($seen['date'],$seen['city'],$seen['country'],$seen['adults'])
                && ($i+1===$end || ($i+2===$end && !isset($invalid[$i+1])
                    && in_array($turns[$i+1]['role'],['ai','system'],true)
                    && ManagerRequestService::isConfirmation($turns[$i+1]['text'],true)))) $out['family_route']=true;
            $out['unresolved']=true;
        }
        if ($only && (!isset($out['city_key']) || !Manager3TripAnswers::confirmedDates($out))) {
            // A manager explicitly ruled out these dates. Confirm only
            // that calendar conflict, never invent a missing child count.
            if ($calendarOnly && isset($out['city_key'],$out['from'],$out['until'],
                $out['adults'],$out['destination'],$out['min_nights'])) return $out;
            if ($legacy || !isset($out['city_key'],$out['from'],$out['until'],$out['adults'],$out['children'])) return null;
            $out['unresolved']=true;
        }
        return $out;
    }
}
