<?php
declare(strict_types=1);
require_once __DIR__.'/ModeledConversionQuestionnaireContext.php';
require_once __DIR__.'/ConversationRecordClock.php';
require_once __DIR__.'/Manager3TripFit.php';
require_once __DIR__.'/Manager3OfferGap.php';
require_once __DIR__.'/Manager3TurnSignals.php';
require_once __DIR__.'/ModeledConversionStream.php';
require_once __DIR__.'/ManagerRequestService.php';

/** Project adjacent questions and answers for an already admitted live conversation.
 *  No transcript, customer identity or answer references leave this read. */
final class Manager3TripAnswers
{
    public const EARLY_PERIOD='~\AВам нужно вылететь (\d\d\.\d\d\.\d{4}) и вернуться (\d\d\.\d\d\.\d{4}) или можно вылететь в любой день с \1 по \2\?\z~uD';
    public const PERIOD='~\AЧто означают эти даты\?\R«Даты поездки» — нужно вылететь (\d\d\.\d\d(?:\.\d{4})?) и вернуться (\d\d\.\d\d(?:\.\d{4})?)\.\R'
        .'«Любой вылет» — можно вылететь в любой день с \1 по \2\.\RНапишите подходящий вариант или «Позвать менеджера»\.\z~uD';
    public const MONTH_AGE='~\A(?:(?:1[0-7]|[0-9])\s*(?:лет|год(?:а)?)\s+)?(?:1[01]|[1-9])\s*месяц(?:а|ев)?[.]?\z~iuD';

    /** A single replacement date, never a new window or an inferred year.
     * Both readers must also verify the original pair against the prompt. */
    public static function periodDeparture(string $text,int $at): ?int
    {
        if (!preg_match('~\A\d{1,2}\.\d\d\.(?:20)?\d\d\z~D',$text)
            || !ModeledConversionQuestionnaireContext::accepts('date',$text,$at)) return null;
        $day=Manager3TripFit::request($text,$at);
        return ($day['from']??0)>$at && $day['from']===$day['until'] ? $day['from'] : null;
    }

    /** The journal adapter records message identities independently of the
     * semantic extractor. An identity alone never admits a body or a price. */
    public static function sourceRefs(?string $json,int $cursor,int $cutoff): array
    {
        $list=json_decode($json ?? '',true,8);
        if (!is_array($list) || !array_is_list($list) || count($list)>50) return [];
        $refs=$ids=[];
        foreach ($list as $ref) {
            if (($ref['source_kind'] ?? null)!=='message') continue;
            $id=$ref['source_id'] ?? null;
            $journal=$ref['journal_id'] ?? null;
            $at=$ref['observed_at'] ?? null;
            $hash=$ref['snapshot_sha256'] ?? null;
            if (!is_string($id) || (int)$id<1 || (string)(int)$id!==$id
                || !is_string($journal) || (int)$journal<1 || (string)(int)$journal!==$journal
                || isset($refs[$journal]) || isset($ids[$id]) || (int)$journal>$cursor
                || ($ref['progress_journal_id'] ?? null)!==$journal || ($ref['source_status'] ?? null)!=='present'
                || ($ref['source_version_no'] ?? null)!==1 || !is_string($hash)
                || !preg_match('/\A[a-f0-9]{64}\z/D',$hash) || !is_string($at)
                || !($unix=strtotime($at)) || gmdate('Y-m-d\TH:i:s\Z',$unix)!==$at || $unix>$cutoff) return [];
            $ids[$id]=true;
            $refs[$journal]=['id'=>(int)$id,'at'=>$unix,'hash'=>$hash];
        }
        return $refs;
    }

    /** Recheck a message already matched to its native subject, clock and
     * payload by the query. Match build_conversion_observations.digest. */
    public static function matchesSource(array $refs,int $journal,int $id,int $observed,?string $snapshot): bool
    {
        $ref=$refs[$journal] ?? null;
        if (!$ref || $ref['id']!==$id || $ref['at']!==$observed || $snapshot===null || strlen($snapshot)>16384) return false;
        $doc=json_decode($snapshot,true,8);
        if (!is_array($doc) || ($doc['source_kind'] ?? null)!=='message'
            || (string)($doc['source_id'] ?? '')!==(string)$id || ($doc['source_status'] ?? null)!=='present'
            || ($doc['payload_status'] ?? null)!=='copied' || !is_array($doc['payload'] ?? null)
            || ($doc['source_timestamp_basis'] ?? null)!=='canonical_recording_unix_v1') return false;
        // A message snapshot is flat except for payload. Metadata stays an opaque string.
        ksort($doc,SORT_STRING);
        ksort($doc['payload'],SORT_STRING);
        return hash_equals($ref['hash'],hash('sha256',json_encode($doc,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)));
    }

    /** Journal identity and payload verification fields for the joined message j. */
    public static function journalFields(bool $mysql): string
    {
        $doc="CASE WHEN JSON_VALID(j.snapshot_json) THEN j.snapshot_json ELSE '{}' END";
        $fields=[];
        foreach (['source_status','payload_status','source_id','source_kind','project_key','platform','customer_key',
            'conversation_id','source_created_at_unix','payload_sha256'] as $name) {
            $value="JSON_EXTRACT($doc,'$.$name')";
            $fields[]=($mysql ? "JSON_UNQUOTE($value)" : $value)." AS $name";
        }
        return implode(',',$fields);
    }

    /** The participation projection requests presence bits instead of
     * returning text or interpreting any previous trip. */
    private static function rows(PDO $pdo,array $permitted,?int $from=null): array
    {
        if (!$permitted) return [];
        $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
        $hash=ModeledConversionStream::payloadHashSql($mysql,'message');
        $parts=$params=$sourceOnly=[];
        foreach ($permitted as $id=>$item) {
            $handoff=isset($item['handoff_sources']) || (isset($item['handoff_observed_at'])
                && (isset($item['pending_form']) || isset($item['form_dispatch'])));
            if (isset($item['handoff_sources']) || isset($item['reply_sources'])) $sourceOnly[]=(int)$id;
            $limit=$handoff ? 17 : 16;
            $parts[]="SELECT * FROM (SELECT id FROM messages WHERE conversation_id=? AND id<=? ORDER BY id DESC LIMIT $limit) recent";
            array_push($params,$id,$handoff ? $item['latest_message_id'] : $item['input_id']);
        }
        // Keep an invalid row as a barrier. Filtering it out could join an old
        // questionnaire to a new answer. Never search behind the first broken pair.
        $batch=implode(' UNION ALL ',$parts);
        $fields=self::journalFields($mysql);
        $snapshot=$sourceOnly ? 'CASE WHEN s.conversation_id IN ('.implode(',',$sourceOnly).')
            AND LENGTH(j.snapshot_json)<=16384 THEN j.snapshot_json END' : 'NULL';
        $body=$from===null ? 'CASE WHEN LENGTH(s.text)<=1024 THEN s.text END'
            : "CASE WHEN TRIM(s.text)<>'' AND SUBSTR(TRIM(s.text),1,1)<>'/' THEN '1' END";
        $rows=[];
        try {
            $q=$pdo->prepare("SELECT s.id,s.conversation_id cid,s.direction,s.sender_type,s.channel,
                $body AS body,
                CASE WHEN LENGTH(s.metadata_json)<=4096 THEN s.metadata_json END meta,
                y.customer_key customer,y.conversation_id scope_id,y.platform source_channel,y.journal_id,j.observed_at_unix,
                $hash digest,$snapshot source_snapshot,$fields
                FROM ($batch) turns JOIN messages s ON s.id=turns.id
                LEFT JOIN modeled_conversion_profile_sources y ON y.project_key='anytour'
                    AND y.source_kind='message' AND y.source_id=s.id AND y.source_status='present'
                LEFT JOIN modeled_conversion_stream_versions j ON j.id=y.journal_id AND j.project_key=y.project_key
                    AND j.source_kind='message' AND j.source_id=s.id AND j.version_no=1
                    AND NOT EXISTS (SELECT 1 FROM modeled_conversion_stream_versions next_j
                        WHERE next_j.project_key=j.project_key AND next_j.source_kind=j.source_kind
                            AND next_j.source_id=s.id AND next_j.version_no>1)
                ORDER BY s.conversation_id,s.id DESC");
            $q->execute($params);
            while ($r=$q->fetch(PDO::FETCH_ASSOC)) {
                $id=(int)$r['cid'];
                if (!isset($permitted[$id])) continue;
                $item=$permitted[$id];
                $at=ConversationRecordClock::read($r['meta']);
                $ack=isset($item['handoff_at']) && (int)$r['id']===(int)$item['latest_message_id'];
                $valid=$at!==null && ($ack ? $at===$item['handoff_at'] : $at<=$item['input_at']) && $at>=($from ?? $item['input_at']-7200)
                    && $r['journal_id']<=$item['cursor'] && $r['observed_at_unix']>=$at
                    && $r['observed_at_unix']<=$item['cutoff'] && $r['source_status']==='present'
                    && $r['payload_status']==='copied' && $r['source_kind']==='message' && $r['project_key']==='anytour'
                    && (string)$r['source_id']===(string)$r['id'] && $r['channel']===$item['channel']
                    && $r['platform']===$item['channel'] && $r['source_channel']===$item['channel']
                    && (string)$r['customer']===(string)$item['customer_id']
                    && (string)$r['customer_key']===(string)$item['customer_id'] && (int)$r['scope_id']===$id
                    && (string)$r['conversation_id']===(string)$id && (int)$r['source_created_at_unix']===$at
                    && $r['digest']===$r['payload_sha256'] && is_string($r['body']);
                $sources=$item['handoff_sources'] ?? $item['reply_sources'] ?? null;
                if ($valid && $sources!==null) {
                    $valid=self::matchesSource($sources,(int)$r['journal_id'],(int)$r['id'],
                        (int)$r['observed_at_unix'],$r['source_snapshot']);
                }
                unset($r['source_snapshot']);
                $rows[$id][]=$valid ? $r+['at'=>$at] : null;
            }
        } catch (PDOException $unavailable) {
            return [];
        }
        return $rows;
    }

    /** Count only independently admitted human turns preceding a control.
     * No inference about the author of the control itself. */
    public static function participation(PDO $pdo,array $permitted,int $from): array
    {
        $out=[];
        foreach (self::rows($pdo,$permitted,$from) as $id=>$list) {
            $item=$permitted[$id];
            foreach ($list as $message) {
                if (!$message || (int)$message['id']>=(int)$item['input_id']
                    || $message['sender_type']!=='customer' || $message['direction']!=='inbound'
                    || !isset($item['refs']['message:journal:'.$message['journal_id']])) continue;
                $meta=json_decode($message['meta'],true,32);
                if (!is_array($meta) || ($meta['type'] ?? 'message')!=='message' || !empty($meta['is_bot'])
                    || !empty($meta['is_deleted']) || !empty($meta['is_spam']) || isset($meta['edited_at'])
                    || !empty($meta['forwarded']) || !empty($meta['is_forwarded']) || !empty($meta['forward_origin'])
                    || !empty($meta['linked_message']) || ($meta['project_key'] ?? 'anytour')!=='anytour') continue;
                if (!isset($out[$id]) && isset($item['question'])
                    && ($item['question']['id']!==(int)$message['id'] || $item['question']['at']!==$message['at'])) break;
                $out[$id] ??= ['last'=>$message['at'],'count'=>0];
                ++$out[$id]['count'];
            }
        }
        return $out;
    }

    public static function read(PDO $pdo,array $permitted,?array &$turns=null): array
    {
        $turns=[];
        $rows=self::rows($pdo,$permitted);
        $out=[];
        foreach ($rows as $id=>$list) {
            $item=$permitted[$id];
            $complete=false;
            if (isset($item['handoff_sources']) || (isset($item['handoff_observed_at'])
                && (isset($item['pending_form']) || isset($item['form_dispatch'])))) {
                $ack=array_shift($list);
                if (!$ack || (int)$ack['id']!==(int)$item['latest_message_id'] || $ack['sender_type']!=='ai'
                    || $ack['direction']!=='outbound' || (int)$ack['journal_id']!==(int)$item['package_journal']
                    || (int)($list[0]['id'] ?? 0)!==(int)$item['input_id'] || $list[0]['at']!==(int)$item['input_at']) continue;
                $complete=self::completion($ack['body']);
                if (isset($item['handoff_sources'])) {
                    $dates=self::pairs($list,null,true,$complete);
                    if ($dates) $out[$id]=$dates;
                    continue;
                }
            }
            if ((int)($list[0]['id'] ?? 0)!==(int)$permitted[$id]['input_id']) continue;
            // A short answer such as "7" may still represent a substantial
            // verified exchange. Count participation separately from trip facts.
            $count=0;
            $last=PHP_INT_MAX;
            foreach ($list as $message) {
                if (!$message || $message['at']>$last) break;
                $last=$message['at'];
                $meta=json_decode($message['meta'],true,32);
                if (!is_array($meta) || !empty($meta['is_deleted']) || isset($meta['edited_at'])
                    || !empty($meta['forwarded']) || !empty($meta['is_forwarded']) || !empty($meta['forward_origin'])
                    || !empty($meta['linked_message']) || !empty($meta['attachments']) || ($meta['project_key'] ?? 'anytour')!=='anytour') break;
                if ($message['sender_type']==='ai' && $message['direction']==='outbound') continue;
                if ($message['sender_type']!=='customer' || $message['direction']!=='inbound'
                    || !isset($permitted[$id]['refs']['message:journal:'.$message['journal_id']])
                    || ($meta['type'] ?? 'message')!=='message' || !empty($meta['is_bot'])
                    || trim($message['body'])==='' || str_starts_with(ltrim($message['body']),'/')) break;
                ++$count;
            }
            if ($count) $turns[$id]=$count;
            $delivery=isset($item['review'],$item['options']) && !isset($item['pending_form']) && !isset($item['form_dispatch']);
            $answers=self::pairs($list,$permitted[$id]['refs'],false,false,$delivery);
            if (isset($item['pending_form']) && $item['activity']['role']==='customer' && self::followUp($list,$item['refs'])) {
                $answers=['handoff_dates'=>['request_only'=>true]];
            } elseif ((isset($item['family_handoff']) || $complete) && (isset($item['pending_form']) || isset($item['form_dispatch']))
                && !self::confirmedDates($answers)) {
                // Keep all customer-message evidence checks on the second pass.
                // A proven date never completes a missing destination or prices an offer.
                $dates=self::pairs($list,$item['refs'],true,$complete);
                if ($dates) $answers=['handoff_dates'=>$dates];
            }
            if ($answers) $out[$id]=$answers;
        }
        return $out;
    }

    /** A complete form may establish a pending request and its timing only. */
    public static function confirmedDates(array $answers): array
    {
        if (!isset($answers['adults'],$answers['children'],$answers['min_nights'],$answers['destination'],
            $answers['from'],$answers['until'])) return [];
        return ['from'=>$answers['from'],'until'=>$answers['until']];
    }

    /** Closing day of a complete request, evaluated only for a private
     * delivery check. A return date or an approximate month is not a deadline. */
    public static function reviewSoon(array $answers,int $now): bool
    {
        if (!isset($answers['city_key']) || !empty($answers['unresolved']) || !self::confirmedDates($answers)
            || $answers['from']>$answers['until'] || $answers['until']<=$now
            || ($answers['return_by']??null)===$answers['until']) return false;
        $today=(new DateTimeImmutable('@'.$now))->setTimezone(new DateTimeZone('Europe/Moscow'))->setTime(0,0);
        return $answers['until']<=$today->modify('+3 days')->getTimestamp();
    }

    /** Only for an admitted, explicitly acknowledged turn with no profile or
     * journal at all. Never skip a broken pair to recover earlier dates. */
    public static function nativeDates(array $list,int $inputAt,?string $ack=null): array
    {
        $rows=[];
        foreach ($list as $message) {
            $at=ConversationRecordClock::read($message['meta']);
            if ($at===null || (!$rows && $at!==$inputAt) || $at>$inputAt || $at<$inputAt-7200
                || ($message['sender_type']==='ai' && isset($message['sender_id']))
                || !is_string($message['body'])) break;
            $rows[]=$message+['at'=>$at];
        }
        return self::pairs($rows,null,true,self::completion($ack));
    }

    private static function completion(?string $text): bool
    {
        return $text===ManagerRequestService::onlineMessageText(true) || $text===ManagerRequestService::outsideHoursMessageText(true);
    }

    private static function usable(array $message,?array $refs): bool
    {
        $meta=json_decode($message['meta'],true,32);
        $customer=$message['sender_type']==='customer';
        return is_array($meta) && empty($meta['is_deleted']) && empty($meta['is_spam'])
            && empty($meta['is_hidden']) && !isset($meta['edited_at'])
            && (!$customer || (empty($meta['is_bot']) && ($meta['type'] ?? 'message')==='message'
                && ($refs===null || isset($refs['message:journal:'.$message['journal_id']]))))
            && empty($meta['linked_message']) && empty($meta['forwarded']) && empty($meta['is_forwarded'])
            && empty($meta['forward_origin']) && empty($meta['attachments'])
            && ($meta['project_key'] ?? 'anytour')==='anytour';
    }

    /** A price question after a fresh ad belongs to the new visit. The
     * previous trip, timing, quoted amount and estimate never cross it. */
    private static function followUp(array $list,array $refs): bool
    {
        $answer=$list[0]??null;
        $prior=$list[1]??null;
        if (!$answer || !$prior || $answer['sender_type']!=='customer' || $answer['direction']!=='inbound'
            || $prior['direction']!=='outbound' || $prior['at']>$answer['at'] || !self::usable($answer,$refs)
            || !self::usable($prior,null)) return false;
        $ad=$prior['sender_type']==='system' && $prior['body']==='Ваше обращение уже у нас. Напишите здесь, что хотите уточнить у менеджера по этому предложению.';
        $form=$prior['sender_type']==='ai' && self::completion($prior['body']);
        $text=trim($answer['body']);
        return (($ad || $form) && preg_match('~\A(?:какая )?(?:цена|стоимость)(?: тура)?[?!.]?\z~iuD',$text))
            || ($form && preg_match('~\Aномер (?:премиум|делюкс|люкс|стандарт|семейный)[?!.]?\z~iuD',$text));
    }

    /** Only owned question templates can disambiguate a short answer.
     * Do not infer a field from a phrase embedded in arbitrary HTML. */
    public static function prompt(string $body): ?string
    {
        $question=trim(str_replace("\r\n","\n",$body));
        if (preg_match('~\A<b>([^<>]+)</b>\z~uD',$question,$plain)) $question=trim($plain[1]);
        $question=match($question) {
            "🌍 <b>Куда хотите поехать?</b>\n\nШаг 2 из 7 · Выберите популярное направление или введите своё."=>'Куда хотите поехать?',
            "👥 <b>Кто едет?</b>\n\nШаг 3 из 7 · Сколько будет взрослых туристов?"=>'Сколько будет взрослых туристов?',
            "👨‍👩‍👧 <b>Будут дети?</b>\n\nЕсли да — укажите количество. Возраст спросим следующим сообщением."=>'Будут дети? Если да — сколько?',
            'Из какого города планируете вылет? Можно выбрать один из этих вариантов или написать другой город.'=>'Из какого города планируете вылет?',
            default=>$question,
        };
        if ($question==='Сколько лет детям?') return 'ages';
        if ($question==='Из какого города вам удобно вылететь?') return 'city';
        if (trim($body)==='Сколько ночей вы хотите провести в отеле? Ночи в дороге не учитывайте.') return 'nights';
        return ModeledConversionQuestionnaireContext::field($question);
    }

    /** Two adjacent pairs from the AI form. The departure is the only
     * derived fact, never the number of nights in the bot's example. */
    private static function clarifiedTrip(string $prompt,string $request,int $at,int $nights): array
    {
        if (trim(str_replace("\r\n","\n",$prompt))!=="Опишите поездку одним сообщением или несколькими.\n\n"
            ."Например: «Хотим из Москвы в Турцию в конце сентября, 2 взрослых и ребёнок 6 лет, 9–11 ночей, отель от 4★, всё включено».\n\n"
            ."Я уточню только то, чего не хватает.") return [];
        if (mb_strlen($request,'UTF-8')>240) return [];
        $request=str_replace('ё','е',mb_strtolower(trim($request," .\n\t\r"),'UTF-8'));
        $request=preg_replace('~[\s,;]+~u',' ',$request);
        // Consume one explicit party, one duration and a single departure
        // independently. Conflicting fields and qualifications leave a residue
        // which cannot be accepted as a route.
        $party='~\b(?:на |для )?((?:[1-6]|[а-я]{3,8}) взросл(?:ый|ая|ые|ых|ого))\b'
            .'(?:(?: и | *\+ *| )(без детей|[1-3] (?:ребенок|ребенка|детей))\b)?~u';
        if (preg_match_all($party,$request,$groups,PREG_SET_ORDER)!==1 || AdultsParser::parse($groups[0][1])===null
            || (isset($groups[0][2]) && ChildrenParser::parse($groups[0][2])===null)) return [];
        $days='~\bна ([1-9]\d?) (?:день|дня|дней)\b~u';
        if (preg_match_all($days,$request,$duration)!==1 || !in_array((int)$duration[1][0],[$nights,$nights+1],true)) return [];
        $date='~(?<![\pL\d./+-])(?:вылет |с )?(\d{1,2}(?:\.\d\d(?:\.20\d\d)?| '
            .'(?:января|февраля|марта|апреля|мая|июня|июля|августа|сентября|октября|ноября|декабря)(?: 20\d\d)?))(?![\pL\d./+-])~u';
        if (preg_match_all($date,$request,$departure)!==1) return [];
        $dates=Manager3TripFit::request($departure[1][0],$at);
        if (!isset($dates['from'],$dates['until']) || $dates['from']!==$dates['until']) return [];
        $route=preg_replace([$party,$days,$date,'~\b(?:завтраки|все включено|полупансион)\b~u',
            '~\b(?:отель )?[1-5] *(?:звезд[аы]?\b|[*★])~u'],' ',$request);
        $route=trim(preg_replace('~ +~u',' ',$route));
        $route=preg_replace('~\A(?:(?:хотим|хочу|подберите|нужен) )?(?:тур )?~u','',$route);
        if (preg_match('~\A((?:из )?[\pL-]{2,32}) (.+)\z~uD',$route,$origin)
            && Manager3OfferGap::cityKey($origin[1])!==null) $route=$origin[2];
        $route=preg_replace('~\A(?:в|на) ~u','',$route);
        if (!preg_match('~\A([\pL-]{2,32})(?: ([\pL-]{2,32}))?\z~uD',$route,$place)) return [];
        $country=Manager3TripFit::destination($place[1]);
        if (!$country || Manager3TripFit::destination($route)!==$country) return [];
        if (isset($place[2])) {
            $cityCountry=Manager3TripFit::destination($place[2]);
            if ($cityCountry===null) {
                $iso=TravelNames::airportCountryIso($place[2]);
                $cityCountry=['TR'=>'Турция','EG'=>'Египет','TH'=>'Таиланд','AE'=>'ОАЭ','VN'=>'Вьетнам','MV'=>'Мальдивы',
                    'CN'=>'Китай','LK'=>'Шри-Ланка','ID'=>'Индонезия','IN'=>'Индия','CU'=>'Куба','CY'=>'Кипр','IT'=>'Италия'][$iso]??null;
            }
            if ($cityCountry!==$country) return [];
        }
        return ['from'=>$dates['from'],'until'=>$dates['until']];
    }

    private static function pairs(array $rows,?array $refs,bool $handoff=false,bool $complete=false,bool $delivery=false): array
    {
        $out=[];
        $last=PHP_INT_MAX;
        $seen=[];
        $ageCount=$familyCount=null;
        $repeated=false;
        $period=$hotelNights=null;
        for ($i=0; $i+1<count($rows); $i+=2) {
            $a=$rows[$i];
            $q=$rows[$i+1];
            $periodPrompt=$q && (preg_match(self::PERIOD,trim($q['body']),$bounds)
                || ($delivery && preg_match(self::EARLY_PERIOD,trim($q['body']),$bounds)));
            if (!$a || !$q || $a['sender_type']!=='customer' || $a['direction']!=='inbound'
                || $q['sender_type']!=='ai' || $q['direction']!=='outbound' || $q['at']>$a['at'] || $a['at']>$last
                || !self::usable($q,null) || !self::usable($a,$refs)) {
                // A missing clarification cannot make the rest a complete
                // match. A surviving answer alone grants no timing either.
                if ($periodPrompt || ($q && self::prompt($q['body'])==='ages')) return [];
                // A remaining question or answer can mark a gap. Its missing
                // counterpart cannot authorize a price based on nights alone.
                if ($delivery && isset($out['min_nights']) && !isset($out['destination'])) {
                    $missingPrompt=(!$q || !self::usable($q,null)) && $a && $a['sender_type']==='customer'
                        && $a['direction']==='inbound';
                    $missingAnswer=$q && $q['sender_type']==='ai' && $q['direction']==='outbound'
                        && self::usable($q,null) && in_array(self::prompt($q['body']),['country','adults','children'],true);
                    $earlier=$rows[$i+3] ?? null;
                    $missingPair=!$q && !$a && $earlier && $earlier['sender_type']==='ai'
                        && $earlier['direction']==='outbound' && self::usable($earlier,null) && self::prompt($earlier['body'])!==null;
                    if ($missingPrompt || $missingAnswer || $missingPair) return ['incomplete_form'=>true]+$out;
                }
                if (!$q && $a && $a['sender_type']==='customer' && self::usable($a,$refs)
                    && (self::periodDeparture(trim($a['body']),$a['at'])!==null
                        || ($delivery && in_array(mb_strtolower(trim($a['body']),'UTF-8'),['даты поездки','любой вылет'],true))
                        || preg_match(self::MONTH_AGE,trim($a['body'])))) return [];
                break;
            }
            $last=$q['at'];
            if ($complete && $i===0 && self::monthDay(trim($q['body']),trim($a['body']))) {
                $flexible=true;
                continue;
            }
            if ($handoff && $i===0 && trim($q['body'])==='Вы указали срок поездки в днях. Сколько ночей нужно в отеле? Напишите, например, «6 ночей».') {
                if ($complete && preg_match('~\A([1-9]|1\d|2[0-8])\z~D',trim($a['body']),$n)) {
                    $clarified=(int)$n[1];
                    continue;
                }
                if (!preg_match('~\A([1-9]\d?) ноч(?:ь|и|ей)[.]?\z~iuD',trim($a['body']),$n) || (int)$n[1]>28) return [];
                $hotelNights=(int)$n[1];
                continue;
            }
            if ($hotelNights!==null) return self::clarifiedTrip($q['body'],$a['body'],$a['at'],$hotelNights);
            $field=self::prompt($q['body']);
            if (isset($clarified)) {
                // This states an active request only. Days in transit are
                // not hotel nights and generated prose is not a departure.
                if ($i===2 && $field==='nights' && preg_match('~\A([1-9]|[12]\d|3[01]) (?:день|дня|дней)\z~iuD',trim($a['body']),$d)
                    && (int)$d[1]>=$clarified && (int)$d[1]<=$clarified+3) continue;
                if ($i===4 && preg_match('~\bиз какого города (?:вам удобно вылететь|планируете вылет)\?\z~iuD',trim($q['body']))
                    && Manager3OfferGap::cityKey(trim($a['body']," .\n\r"))!==null) return ['request_only'=>true];
                return [];
            }
            if ($complete && preg_match('~\A(?:Место отдыха — [\pL, -]{2,45}\. )?Сколько взрослых поедет\?\z~uD',trim($q['body']))) $field='adults';
            // Bind a period choice to the adjacent original answer. Do not
            // approve a quote on the later nights and passenger count alone.
            if ($period!==null && $field!=='date') return [];
            if ($periodPrompt) {
                if (isset($seen['date'])) return [];
                $choice=mb_strtolower(trim($a['body']),'UTF-8');
                $correction=self::periodDeparture($choice,$a['at']);
                if (!$handoff && !$delivery && $correction===null) return [];
                $literal='(\d{1,2}\.\d\d(?:\.\d{4})?)';
                if ($complete && !isset($out['min_nights'])
                    && preg_match('~\A([а-яё]{3,15}) '.$literal.' и вернуться '.$literal.'[.]?\z~uD',$choice,$reply)
                    && !preg_match('~\A(?:отмен|отказ|стоп|передум|нельз|позже|вместо|если|против|невозможно)~u',$reply[1])) {
                    $explicit=in_array($reply[1],['вылет','вылететь','вылетаем','вылетать','туда','летим','улететь','улетаем'],true);
                    $return=Manager3TripFit::request($reply[2].'-'.$reply[3],$a['at']);
                    $choice='даты поездки';
                }
                if ($correction===null && !in_array($choice,['даты поездки','любой вылет'],true)) return [];
                $period=[$choice,$bounds[1],$bounds[2]];
                continue;
            }
            // Count an exact age list only to reconcile the adjacent explicit
            // child count. Never store ages or infer a party from ages alone.
            if ($field==='ages') {
                $age='(?:1[0-7]|[0-9])';
                $answer=trim($a['body']);
                if ($ageCount===null && preg_match(self::MONTH_AGE,$answer)) {
                    if (!$handoff) $out['unresolved']=true;
                    $ageCount=1;
                    continue;
                }
                $labeled=$age.'\s*(?:лет|год(?:а)?)';
                if ($ageCount!==null || (!preg_match('~\A'.$age.'(?:\s*(?:,|и)\s*'.$age.'){0,2}(?:\s+лет)?[.]?\z~iu',$answer)
                    && !($handoff && preg_match('~\A'.$labeled.'(?:(?:\s+и\s+|\s+|\s*,\s*)'.$labeled.'){0,2}[.]?\z~iu',$answer)))) return [];
                $ageCount=preg_match_all('~[0-9]+~',$answer);
                continue;
            }
            if ($ageCount!==null) {
                if ($handoff && $field==='adults' && !isset($seen['children']) && !isset($seen['adults'])
                    && preg_match('~\A([1-6]) взросл(?:ый|ых|ого) (?:и )?([1-3]) (?:реб[её]н(?:ок|ка)|детей)[.]?\z~iuD',trim($a['body']),$party)
                    && (int)$party[2]===$ageCount) {
                    $out['adults']=(int)$party[1];
                    $out['children']=$ageCount;
                    $seen['children']=$seen['adults']=true;
                    $ageCount=null;
                    continue;
                }
                if ($field!=='children' || (int)trim($a['body'])!==$ageCount) return [];
                $familyCount=$ageCount;
                $ageCount=null;
            }
            $text=trim($a['body']);
            if ($handoff) {
                // Read backwards. A choice is meaningful only next to the
                // original pair, with both turns independently admitted.
                if ($complete && $i===6 && array_keys($seen)===['nights','children','adults']
                    && $q['body']==='Какое из двух направлений проверить первым? Напишите название.') {
                    $firstCountry=$text;
                    continue;
                }
                if (isset($firstCountry) && $i===8) {
                    if ($field!=='country' || !self::validCountryChoice($text,$firstCountry)) return [];
                    $seen['country']=true;
                    continue;
                }
                // Normalize only the answer to its own prompt. A prior "yes"
                // is usable once, immediately before the exact child count.
                if ($field==='date') {
                    // A shared month is only meaningful next to a period clarification.
                    // Both calendar bounds still have to match the recorded question.
                    if ($period!==null) $text=preg_replace('~\A(\d{1,2})\h*[-–—]\h*(\d{1,2})\h+([а-яё]{3,10})\z~iuD',
                        '$1 $3-$2 $3',$text);
                    $text=preg_replace('~\A([0-9]{1,2})(?=[а-я])~iu','$1 ',$text);
                    $text=preg_replace('~\b(\d{1,2}\.\d\d\.) +(?=\d{2,4}\b)~u','$1',$text);
                }
                if (isset($flexible,$out['min_nights'],$out['adults'],$out['children'],$seen['country'])
                    && (isset($out['destination']) || isset($intakeDestination) || isset($resort['destination']))
                    && Manager3OfferGap::cityKey($text)!==null) {
                    if ($field==='city') return ['request_only'=>true];
                    if (preg_match('~\AВарианты вылета — ([\pL. -]+(?:, [\pL. -]+){1,5})\. Для первого поиска на сайте нужен один город\. С какого начнём\? '
                        .'Чтобы сравнить все варианты, напишите «Позвать менеджера»\.\z~uD',trim($q['body']),$cities)
                        && in_array(mb_strtolower($text,'UTF-8'),explode(', ',mb_strtolower($cities[1],'UTF-8')),true)) {
                        return ['request_only'=>true];
                    }
                }
                // A place mentioned in a refusal or a completed transaction
                // is not an active destination answer.
                if ($field==='country' && preg_match('~\b(?:отказ\pL*|отмен\pL*|передум\pL*|отлож\pL*|пауза|позже|потом'
                    .'|купил[аи]?|забронировал[аи]?|оплатил[аи]?|неактуальн\pL*)\b~iu',$text)) return [];
                // A mistyped date in the destination step must agree with the
                // actual date answer. It is never a departure by itself.
                if ($complete && $field==='country' && isset($seen['country']) && !isset($repeatedDate)
                    && trim($q['body'])==='Куда хотите поехать?' && ($rows[$i-1]['body']??'')==='В какую страну хотите поехать?'
                    && ModeledConversionQuestionnaireContext::accepts('date',$text,$a['at'])) {
                    $repeatedDate=Manager3TripFit::request($text,$a['at']);
                    continue;
                }
                if ($complete && $field==='country' && !isset($seen['country'])
                    && self::intakeDestination($text)) {
                    $intakeDestination=$seen['country']=true;
                    continue;
                }
                if ($field==='children' && $familyCount!==null) {
                    if (!$repeated && array_keys($seen)===['date','nights','children'] && preg_match('~\Aда[.!]?\z~iu',$text)) {
                        $repeated=true;
                        continue;
                    }
                    $text=preg_replace('~\A([1-3])\s*(?:реб[её]н(?:ок|ка)|детей)\z~iu','$1',$text);
                }
            }
            if (!$field || isset($seen[$field])) break;
            if ($delivery && $field==='country' && preg_match('~[.!]$~u',$text)
                && ($country=Manager3TripFit::destination($text))!==null && Manager3TripFit::resort($text,$country)!==null) {
                $text=substr($text,0,-1);
            }
            if (!ModeledConversionQuestionnaireContext::accepts($field,$text,$a['at'])) break;
            if (($field==='country' || $field==='city')
                && Manager3TurnSignals::classify($text,json_decode($a['meta'],true,32))!=='reply') break;
            $seen[$field]=true;
            if ($field==='adults' || $field==='children') $out[$field]=(int)$text;
            elseif ($field==='nights') {
                preg_match_all('/[0-9]+/',$text,$n);
                $out['min_nights']=(int)$n[0][0];
                $out['max_nights']=(int)end($n[0]);
            } elseif ($field==='date') {
                $dates=Manager3TripFit::request($text,$a['at']);
                // Both paths establish a day of demand only. Never use the
                // hotel's name as a destination or a return as a departure.
                if ($handoff && $complete && isset($city,$dates['from'],$dates['until'])
                    && $dates['from']===$dates['until']) {
                    $chosen=isset($firstCountry) && $i===12
                        && array_keys($seen)===['nights','children','adults','country','city','date'];
                    $hotel=$i===8 && array_keys($seen)===['nights','children','adults','city','date']
                        && preg_match('~\A(?:Здравствуйте! 👋\n)?Помогу подобрать тур в \S~u',$q['body']);
                    if ($chosen || $hotel) return ['from'=>$dates['from'],'until'=>$dates['until']];
                }
                if ($period!==null) {
                    if (!isset($dates['from'],$dates['until']) || $dates['from']>=$dates['until']) return [];
                    foreach (['from'=>1,'until'=>2] as $key=>$part) {
                        $day=(new DateTimeImmutable('@'.$dates[$key]))->setTimezone(new DateTimeZone('Europe/Moscow'));
                        if ($day->format(strlen($period[$part])===5?'d.m':'d.m.Y')!==$period[$part]) return [];
                    }
                    if ($correction!==null) {
                        $dates=['from'=>$correction,'until'=>$correction];
                    } elseif ($period[0]==='даты поездки') {
                        if (isset($return) && $return===$dates && isset($city,$out['destination'],$out['adults'],$out['children'])) {
                            // Repeating both dates with a return but no clear
                            // departure verb establishes no exact departure.
                            return $explicit ? ['from'=>$dates['from'],'until'=>$dates['from']] : ['request_only'=>true];
                        }
                        if (!isset($out['min_nights']) || $out['min_nights']*86400>$dates['until']-$dates['from']) return [];
                        // With a single departure, the return bound is also
                        // a strict upper bound on hotel nights for every quote.
                        if ($delivery) $out['max_nights']=min($out['max_nights'],intdiv($dates['until']-$dates['from'],86400));
                        $dates['until']=$dates['from'];
                    }
                    $seen['period']=true;
                    $period=null;
                }
                $out+=$dates;
            } elseif ($field==='city' && $handoff && array_keys($seen)===['date','nights','children','adults','city']
                && isset($familyCount,$out['from'],$out['until']) && $out['from']===$out['until']
                && $out['children']===$familyCount && Manager3OfferGap::cityKey($text)!==null) {
                // The exact family sequence proves timing. It does not identify a destination, quote or fit.
                return ['from'=>$out['from'],'until'=>$out['until']];
            } elseif ($field==='city' && ($refs!==null || $handoff)) {
                $city=Manager3OfferGap::cityKey($text);
                // Five verified pairs after a control establish demand on their
                // own. A control never supplies a date, destination or price.
                if ($handoff && $complete && $i===8 && isset($city,$familyCount) && $familyCount===$out['children']
                    && array_keys($seen)===['nights','children','adults','city']
                    && (count($rows)===10 || (json_decode($rows[10]['meta']??'',true,32)['type']??null)==='callback')) {
                    return ['request_only'=>true];
                }
            } elseif ($field==='country') {
                $country=Manager3TripFit::destination($text);
                if ($country!==null) {
                    $out['destination']=$country;
                    if ($delivery && ($name=Manager3TripFit::resort($text,$country))!==null) $out['requested_resort']=$name;
                } elseif ($handoff) $resort=Manager3TripFit::islandOrResort($text);
            }
        }
        if ($period!==null) return [];
        if (isset($repeatedDate) && (!isset($out['from'],$out['until']) || $repeatedDate!==['from'=>$out['from'],'until'=>$out['until']])) return [];
        // The form proves a request. Do not select one of several countries
        // or infer the country, value or fit of a named hotel.
        if (isset($intakeDestination,$city,$out['adults'],$out['children'],$out['min_nights'],$out['from'],$out['until'])) {
            return ['from'=>$out['from'],'until'=>$out['until']];
        }
        // A resort in the destination answer can confirm a complete pending
        // request. Never treat another resort in that country as a quote match.
        if (isset($resort['destination'],$city)) return self::confirmedDates($out+$resort);
        if ($handoff) return $refs===null || (($complete || isset($seen['period'])) && isset($city)) ? self::confirmedDates($out) : [];
        if ($delivery && isset($seen['period'])) {
            if (isset($seen['country']) && !isset($out['destination'])) $out['unresolved']=true;
            if (isset($seen['city']) && !isset($city)) $out['unresolved']=true;
            if (isset($city)) $out['city_key']=$city;
        } elseif (isset($city) && self::confirmedDates($out)) $out['city_key']=$city;
        return $out;
    }

    /** Never infer the year or a deadline from a month clarification. */
    private static function monthDay(string $question,string $answer): bool
    {
        if (!preg_match('~\A(?:Направление — [\pL -]{2,45}\. )?Вылет в ([а-яё]{3,10})\. Когда определитесь с днём, напишите число для поиска на сайте\.\z~iuD',$question,$m)
            || !preg_match('~\A([1-9]|[12]\d|3[01])(?:\h*[-–—]\h*([1-9]|[12]\d|3[01]))?\z~uD',$answer,$days)) return false;
        $months=explode(' ','январе феврале марте апреле мае июне июле августе сентябре октябре ноябре декабре');
        $month=array_search(mb_strtolower($m[1],'UTF-8'),$months,true);
        return $month!==false && (!isset($days[2]) || (int)$days[1]<(int)$days[2])
            && checkdate($month+1,(int)($days[2]??$days[1]),2000);
    }

    private static function validCountryChoice(string $pair,string $answer): bool
    {
        $names=preg_split('~\h*(?:,|\bили\b)\h*~iu',mb_strtolower($pair,'UTF-8'),3);
        if (count($names)!==2 || $names[0]===$names[1] || !in_array(mb_strtolower($answer,'UTF-8'),$names,true)) return false;
        foreach ($names as $name) {
            $country=Manager3TripFit::destination($name);
            if (!$country || mb_strtolower($country,'UTF-8')!==$name) return false;
        }
        return true;
    }

    private static function intakeDestination(string $text): bool
    {
        if (strlen($text)>128 || Manager3TurnSignals::classify($text,[])!=='reply') return false;
        if (preg_match('~\A[A-Z][A-Za-z& -]{3,76} [1-5]\s*[*★]\z~uD',$text)
            && preg_match('~\b(?:hotel|resort|inn|villas?|club|spa|suites?|beach|hilton|rixos|marriott|sheraton)\b~iu',$text)) return true;
        $options=preg_split('~\s*(?:,|\bили\b)\s*~iu',$text);
        if (count($options)===1) {
            // A proper name outside the destination catalogue is evidence
            // only in an explicitly completed intake with independently
            // established origin, dates, party and nights. Never map it.
            return preg_match('~\A[А-ЯЁ][а-яё]{3,23}(?:[- ][А-ЯЁ][а-яё]{2,20})?\z~uD',$text)
                && !preg_match('~\b(?:спам|акци|привет|реклам|казино|тест|ссылк|выигрыш|работ|кредит|заработ|предлага|отказ|стоп|отмен|передум|потом|никак|позже|отлож|пока|дальше|друг|против|нет|отдых|смотр|не)~iu',$text)
                && ModeledConversionQuestionnaireContext::accepts('country',$text)
                && !Manager3TripFit::destination($text) && !Manager3TripFit::islandOrResort($text)
                && Manager3OfferGap::cityKey($text)===null;
        }
        if (count($options)>3) return false;
        foreach ($options as $option) {
            if (!preg_match('~\A[\pL-]{2,30}(?: [\pL-]{2,30})?\z~uD',$option)
                || !Manager3TripFit::destination($option) && !Manager3TripFit::islandOrResort($option)) return false;
        }
        return true;
    }
}
