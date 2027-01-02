<?php
declare(strict_types=1);
require_once __DIR__.'/Manager3ReadAccess.php';
require_once __DIR__.'/ConversationRecordClock.php';
require_once __DIR__.'/ManagerSelectionPackagePrice.php';
require_once __DIR__.'/Manager3TripFit.php';
require_once __DIR__.'/Manager3IdeaValue.php';
require_once __DIR__.'/Manager3OfferGap.php';
require_once __DIR__.'/Manager3SaleReview.php';

/** Evidence for a manager to review. Never an outbound permission or a send queue. */
final class Manager3IdeaOutreach
{
    private const EARLY = '/\bранн(?:ее|ему|его|ем|им)\s+бронировани[еяию]\b/iu';
    private const TOURS_EARLY = '/\bтур(?:ы|ах|ов|ом|а)?\s+по\s+рб\b/iu';
    private const HOLIDAY = '/\b(?:нов(?:ый|ого|ому|ым)\s+год(?:а|у|ом)?|новогодн\p{L}*\s+(?:праздник|каникул|тур)\p{L}*|нг)\b/iu';

    /**
     * Caller already checked visibility, current tasks, pending replies and channel restrictions.
     * @return array<int,array{last_touch:int,early_interest:?int,new_year:?int,early_sent:?int,holiday_sent:?int,review_sent:?int,selection_sent?:true,package_rub?:int}>
     */
    public static function read(PDO $pdo, int $actor, array $rows, int $now, int $minimumQuiet=0,bool $forecast=false): array
    {
        if ($actor < 1 || !$rows || $pdo->inTransaction()) return [];
        $allowed = [];
        foreach ($rows as $row) {
            if ((int)$row['manager_id'] === $actor && $row['status'] === 'manager' && $row['project_key'] === 'anytour'
                && in_array($row['channel'], ['telegram','max'], true) && (int)$row['customer_channel_id'] > 0
                && (int)$row['latest_message_id'] > 0) $allowed[(int)$row['id']] = $row;
        }
        return self::collect($pdo,$actor,$allowed,$now,$minimumQuiet,false,$forecast);
    }

    /** Only the last confirmed send and an optional private ranking input. */
    public static function teamOffers(PDO $pdo,int $actor,array $rows,int $now,bool $forecast=false): array
    {
        if (!$rows || $pdo->inTransaction() || $pdo!==ConversationDb::connection()
            || Manager3ReadAccess::role($actor)!=='admin') return [];
        $allowed=[];
        foreach (ManagerConversationAccessPolicy::visibleRows($actor,array_values($rows)) as $row) {
            if (in_array($row['channel'],['max','telegram'],true) && $row['customer_channel_id']
                && $row['latest_message_id']) $allowed[$row['id']]=$row;
        }
        return self::offers($pdo,$actor,$allowed,$now,$forecast);
    }

    /** The private CLI cohort already checked access. No actor, draft or contact action. */
    public static function forecastOffers(PDO $pdo,array $rows,int $now): array
    {
        if (PHP_SAPI!=='cli' || $pdo->inTransaction() || $pdo!==ConversationDb::connection()
            || ProjectConfig::projectId()!=='anytour') throw new LogicException('invalid_audit_context');
        $allowed=[];
        foreach ($rows as $row) {
            if ($row['project_key']==='anytour' && in_array($row['channel'],['max','telegram'],true)
                && $row['customer_channel_id'] && $row['latest_message_id'] && (int)$row['manager_id']>0
                && $row['status']==='manager') $allowed[$row['id']]=$row;
        }
        return self::offers($pdo,0,$allowed,$now,true);
    }

    private static function offers(PDO $pdo,int $actor,array $allowed,int $now,bool $forecast): array
    {
        $offers=[];
        foreach (self::collect($pdo,$actor,$allowed,$now,$forecast ? 0 : 86400,true,$forecast) as $id=>$item) {
            if (($forecast && isset($item['checkout'])) || (!empty($item['selection_sent']) && ($forecast || $item['last_touch']>$now-7*86400))
                || ($forecast && !empty($item['estimate_only']))) {
                $offers[$id]=array_intersect_key($item,['last_touch'=>true,'package_rub'=>true,'options'=>true,
                    'selection_sent'=>true,'estimate_only'=>true,'inspection'=>true,'offer_gap'=>true,'form_city'=>true,'checkout'=>true]);
            }
        }
        return $offers;
    }

    private static function collect(PDO $pdo,int $actor,array $allowed,int $now,int $minimumQuiet,bool $team,bool $forecast): array
    {
        $out = [];
        $year = self::year($now);
        try {
            foreach (array_chunk($allowed, 40, true) as $page) {
                $q = self::messages($pdo, $actor, array_keys($page), $now-$minimumQuiet,$team,$forecast);
                $state = [];
                while ($row = $q->fetch(PDO::FETCH_ASSOC)) {
                    $id = (int)$row['id'];
                    if (!array_key_exists($id, $state)) {
                        $state[$id] = self::matches($page[$id], $row) ? [
                            'last_touch'=>null, 'early_interest'=>null, 'new_year'=>null,
                            'early_sent'=>null, 'holiday_sent'=>null, 'review_sent'=>null,
                            'customer'=>false, 'previous'=>0,
                        ] : null;
                    }
                    if (isset($state[$id]) && !self::observe($state[$id], $row, (int)$row['manager_id'], $year, $now,
                        ($page[$id]['lead_outcome'] ?? null) === 'won' || $row['lead_stage_key'] === 'won',$forecast)) {
                        $state[$id] = null;
                    }
                }
                foreach ($state as $id=>$item) {
                    if (!$item || !$item['last_touch'] || !$item['customer']) continue;
                    if (!empty($item['contact_blocked'])) {
                        // A historical navigation event remains a hard stop
                        // for every reminder, including reprice and seasonal.
                        if (isset($item['package_rub'],$item['options'])) {
                            $out[$id]=array_intersect_key($item,['last_touch'=>true,'package_rub'=>true,'options'=>true,
                                    'inspection'=>true,'offer_gap'=>true,'form_city'=>true])
                                + ['estimate_only'=>true,'contact_blocked'=>true];
                        }
                        continue;
                    }
                    unset($item['customer'], $item['previous'], $item['after_decline'], $item['gap_state'], $item['sale_state'], $item['form_state']);
                    $out[$id] = $item;
                }
            }
        } catch (PDOException $ignored) {
            // Missing receipts must not prevent the regular question/task queue from loading.
            return [];
        }
        return $out;
    }

    private static function messages(PDO $pdo, int $actor, array $ids, int $lastBefore,bool $team,bool $forecast): PDOStatement
    {
        $slots = implode(',', array_fill(0,count($ids),'?'));
        $open = Manager3ReadAccess::openPredicate($pdo);
        $stops = self::oldStops($pdo);
        // Check the final manager send before joining up to 65 messages per dialogue.
        // A missing recording clock cannot authorize a reminder.
        $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $clock = ConversationRecordClock::sql('s.metadata_json', $mysql);
        $cutoff = $mysql ? 'CAST(? AS SIGNED)' : 'CAST(? AS INTEGER)';
        // MySQL's connection collation may differ from messages.sender_id. Compare exact ID bytes.
        $sender=$team ? ($mysql ? 'CAST(c.manager_id AS BINARY)' : 'CAST(c.manager_id AS TEXT)') : '?';
        $scope=$team ? "c.manager_id<>? AND $clock>$cutoff
            AND NOT EXISTS (SELECT 1 FROM conversation_events e WHERE e.conversation_id=c.id AND e.event_type='tour_booking_record')"
            : 'c.manager_id=?';
        $category = "JSON_EXTRACT(CASE WHEN JSON_VALID(a.result_json) THEN a.result_json ELSE '{}' END,'$.failure.category')";
        if ($mysql) $category = "JSON_UNQUOTE($category)";
        // The extra row is a completeness check. Never load a year of transcript into the feed.
        // An unresolved dispatch, a blocked attempt or a changed recipient vetoes outreach.
        $q = $pdo->prepare("SELECT page.*, m.id AS mid,m.direction,m.sender_type,m.sender_id,
                m.external_message_id,m.channel AS message_channel,
                CASE WHEN LENGTH(m.text)<=4096 OR (m.id=page.latest_message_id AND LENGTH(m.text)<=16384) THEN m.text END AS body,
                CASE WHEN LENGTH(m.metadata_json)<=8192 THEN m.metadata_json END AS metadata_json,
                CASE WHEN m.id=page.overflow_id THEN EXISTS (
                    SELECT 1 FROM messages prior_message WHERE prior_message.conversation_id=page.id
                        AND prior_message.id<m.id AND prior_message.sender_type='customer' AND ($stops)
                ) ELSE 0 END AS older_stop
            FROM (
                SELECT c.id,c.manager_id,c.project_key,c.status,c.channel,c.customer_id,c.customer_channel_id,
                    c.source_id,c.lead_stage_key,
                    s.id latest_message_id,
                    (SELECT MAX(a.updated_at) FROM manager_send_attempts a
                        WHERE a.conversation_id=c.id AND a.state='rejected') rejected_at,
                    (SELECT x.id FROM messages x WHERE x.conversation_id=c.id
                        AND x.sender_type IN ('customer','manager') ORDER BY x.id DESC LIMIT 1 OFFSET 64) overflow_id
                FROM conversations c JOIN customer_channels cc ON cc.id=c.customer_channel_id
                    AND cc.customer_id=c.customer_id AND cc.channel=c.channel AND cc.project_key=c.project_key
                    AND cc.external_chat_id=c.external_chat_id AND cc.external_chat_id<>'' AND cc.external_user_id<>''
                JOIN messages s ON s.id=(SELECT l.id FROM messages l WHERE l.conversation_id=c.id ORDER BY l.id DESC LIMIT 1)
                    AND s.channel=c.channel AND s.sender_type='manager' AND s.direction='outbound'
                    AND s.sender_id=$sender AND s.external_message_id<>'' AND $clock<=$cutoff
                WHERE c.id IN ($slots) AND $scope AND $open
                    AND NOT EXISTS (SELECT 1 FROM manager_send_attempts a WHERE a.conversation_id=c.id
                        AND a.state NOT IN ('confirmed','cancelled')
                        AND NOT (a.state='rejected' AND a.updated_at IS NOT NULL AND COALESCE($category,'') IN
                            ('attempt_context_changed','not_dispatched')))
                LIMIT ".count($ids)."
            ) page
            JOIN messages m ON m.conversation_id=page.id AND m.id>=COALESCE(page.overflow_id,0)
                AND m.sender_type IN ('customer','manager')
            ORDER BY page.id,m.id");
        $q->execute($team ? [$lastBefore,...$ids,$actor,$lastBefore-($forecast ? Manager3IdeaValue::ACTIVITY_WINDOW+1 : 6*86400)] : [(string)$actor,$lastBefore,...$ids,$actor]);
        return $q;
    }

    /** An older direct opt-out outlives the seasonal lookback. Check only for a veto,
     *  without returning old message bodies. SQLite LOWER does not fold Cyrillic. */
    private static function oldStops(PDO $pdo): string
    {
        $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $patterns = [];
        foreach (['не %пиш','не %писа','не %беспок','не %предлаг','не %присыл','не %отправ','не %связыв',
            'не %напомин','отпишите','отписат','отписк','стоп','рассыл','прекрат%пис','перестан%пис','хватит%пис'] as $literal) {
            if ($mysql) {
                $patterns[] = "LOWER(prior_message.text) LIKE '%$literal%'";
            } else {
                $pattern = preg_replace_callback('/[а-я]/u', static fn($m) => '['.$m[0].mb_strtoupper($m[0]).']',
                    str_replace('%','*',$literal));
                $patterns[] = "prior_message.text GLOB '*$pattern*'";
            }
        }
        return implode(' OR ', $patterns);
    }

    private static function matches(array $expected, array $row): bool
    {
        foreach (['manager_id','project_key','status','channel','customer_id','customer_channel_id',
            'source_id','lead_stage_key','latest_message_id'] as $field) {
            if ((string)$row[$field] !== (string)$expected[$field]) return false;
        }
        return true;
    }

    private static function year(int $unix): int
    {
        return (int)(new DateTimeImmutable('@'.$unix))->setTimezone(new DateTimeZone('Europe/Moscow'))->format('Y');
    }

    /** A short hotel quote can explicitly include flights without naming
     * an airport. Keep dates and totals together. No inferred origin, party,
     * country, link lookup or permission to create a reminder. */
    private static function inclusiveQuote(string $body,int $sent,int $now): array
    {
        if (!str_contains($body,'В стоимость включено:')) return [];
        $text=preg_replace('~\h+~u',' ',str_replace("\u{fe0f}",'',$body));
        $lines=array_values(array_filter(array_map('trim',preg_split('~\R~u',$text)),static fn($l)=>$l!==''));
        if (count($lines)<4 || count($lines)>66) return [];
        if (str_starts_with($lines[0],'Здравствуйте')) {
            if (!preg_match('~^Здравствуйте!(?: [☀👋😊])?$~u',$lines[0])
                || !preg_match('~^Меня зовут [\pL-]{1,40}, менеджер турагентства AnyTour! 🌴$~u',$lines[1])
                || $lines[2]!=='Мы получили ваш запрос на расчёт стоимости тура в выбранный отель и подготовили для вас актуальное предложение с учётом указанных параметров.') return [];
            $lines=array_slice($lines,3);
        }
        if (end($lines)==='💙 Если у вас возникнут вопросы об отеле, условиях отдыха или вы захотите рассмотреть другие даты — с удовольствием помогу!') array_pop($lines);
        if (array_pop($lines)!=='✈ В стоимость включено: авиаперелёт, проживание, питание, трансфер, страховка.') return [];
        if ($lines && preg_match('~^Подробнее здесь: https://[^\s<>]{1,512}$~u',end($lines))) array_pop($lines);
        if (!$lines || count($lines)%3!==0) return [];
        foreach (array_chunk($lines,3) as [$date,$hotel,$total]) {
            if (!preg_match('~^📅 \d{2}\.\d{2}(?:\.\d{4})? на \d{1,2}(?:\+[1-3])? (?:ночь|ночи|ночей)$~u',$date)
                || !preg_match('~^🌴 [\pL\d][\pL\pM\d .&’\x27()/-]{1,95} [1-5]\*$~u',$hotel)
                || !preg_match('~^🔥 [1-9][\d ]{4,9} RUB$~u',$total)) return [];
        }
        return self::options(implode("\n",$lines),$sent,$now,true);
    }

    /** A mixed selection needs exactly one route per complete option.
     * The independent parses must agree with the entire ordered batch. */
    private static function routeCountries(string $body,array $parsed): array
    {
        $count=count($parsed);
        if ($count<2 || substr_count($body,'✈')!==$count || substr_count($body,'📅')!==$count
            || substr_count($body,'🔥')!==$count || preg_match_all('~→|↔|⇄|➜|➡|->~u',$body)!==$count) return [];
        $blocks=preg_split('~\R(?=\h*✈)~u',trim($body));
        if (count($blocks)!==$count) return [];
        $countries=[];
        foreach ($blocks as $i=>$block) {
            $item=$parsed[$i];
            if (!$item['amount'] || !$item['departure'] || !$item['date_from'] || !$item['nights']
                || !str_starts_with(trim($block),'✈') || substr_count($block,'📅')!==1 || substr_count($block,'🔥')!==1
                || ($country=Manager3TripFit::destination($block,true))===null
                || ManagerSelectionPackagePrice::parse($block)!==[$item]) return [];
            $countries[]=$country;
        }
        return $countries;
    }

    /** Recheck a sparse profile's proposed options against the verified native
     * receipt. No partial batches or incomplete copied itineraries qualify. */
    public static function matchesQuote(string $body,array $options,int $at,int $now): bool
    {
        $body=html_entity_decode($body,ENT_QUOTES|ENT_HTML5,'UTF-8');
        $count=count($options);
        if (!$count || substr_count($body,'🔥')!==$count || substr_count($body,'📅')!==$count
            || substr_count($body,'✈')!==$count || preg_match_all('~→|↔|⇄|➜|➡|->~u',$body)!==$count) return false;
        $copy=self::options($body,$at,$now,false,$count);
        foreach ($copy as &$option) unset($option['origin']);
        unset($option);
        return $copy===$options;
    }

    /** Private comparison of a verified historical message. Use the date of
     * sending so an expired option cannot shift the order of the selection. */
    public static function comparisonOptions(string $body,int $sent): array
    {
        if (preg_match('/\b(?:напомин\pL*|возвращаюсь|закончил\pL*|недоступ\pL*|отмен\pL*|неактуальн\pL*)\b/iu',$body)) return [];
        return self::options($body,$sent,$sent) ?: self::inclusiveQuote($body,$sent,$sent);
    }

    /** Keep each total with its own departure and hotel nights. No hotel names or raw text. */
    private static function options(string $body,int $sent,int $now,bool $included=false,?int $expected=null): array
    {
        if (!str_contains($body,'📅') || !str_contains($body,'🔥') || (!$included && !str_contains($body,'✈'))
            || preg_match('~нет мест|снят[аы]? с продажи|сняли с продажи|распродан|аннулир|не актуальн~iu',$body)) return [];
        $zone=new DateTimeZone('Europe/Moscow');
        $day=(new DateTimeImmutable('@'.$sent))->setTimezone($zone)->setTime(0,0);
        // A location can follow the name before the star rating. Preserve
        // every word for the canonical unit-rate and withdrawal checks.
        $body=preg_replace('~^(\h*🌴\h*[\pL\d][\pL\d .&\x27()-]{1,60}),\h+(?=\pL[\pL -]{1,35}\h[1-5]\h*\*)~mu',
            '$1 ',$body) ?? $body;
        $options=[];
        $country=$included ? null : Manager3TripFit::destination($body,true);
        $parsed=ManagerSelectionPackagePrice::parse($body);
        if ($expected!==null && count($parsed)!==$expected) return [];
        $countries=!$included && $country===null ? self::routeCountries($body,$parsed) : [];
        // Read only route headers. A shared resort can apply to the entire batch.
        // Different resorts require independently matched blocks in parser order.
        $resorts=[];
        if (($country!==null || $countries) && $parsed) {
            preg_match_all('~^\h*✈\x{fe0f}?[^\r\n→]+→\h*([^\r\n]+)~mu',$body,$routes);
            $names=[];
            foreach ($routes[1] as $i=>$route) {
                $region=$countries[$i] ?? $country;
                $names[]=$region===null ? null : Manager3TripFit::resort($route,$region);
            }
            if ($names && count($names)===substr_count($body,'→')) {
                if (count(array_unique($names))===1) $resorts=array_fill(0,count($parsed),$names[0]);
                elseif ($countries || self::routeCountries($body,$parsed)) $resorts=$names;
            }
        }
        foreach ($parsed as $i=>$option) {
            if (!$option['amount'] || (!$included && !$option['departure']) || !$option['nights'] || !$option['date_from']) continue;
            $date=$option['date_from'];
            if (strlen($date)===5) {
                [$d,$m]=array_map('intval',explode('.',$date));
                $y=(int)$day->format('Y');
                // Anchor rollover to the original send, never the day of the
                // read. Yesterday's departure must not reappear next year.
                if ($m<(int)$day->format('m')) ++$y;
                if (!checkdate($m,$d,$y)) continue;
                $departure=$day->setDate($y,$m,$d);
            } else {
                $departure=new DateTimeImmutable($date,$zone);
            }
            if ($departure->getTimestamp()<=$now || $departure>$day->modify('+1 year')) continue;
            $options[]=['departure'=>$departure->getTimestamp(),'nights'=>$option['nights'],'amount'=>$option['amount'],
                'adults'=>$option['adults'],'children'=>$option['children'],
                'destination'=>$countries[$i] ?? $country]
                +(isset($resorts[$i]) ? ['quoted_resort'=>$resorts[$i]] : [])
                +($included ? [] : ['origin'=>$option['departure'],
                    'city_key'=>Manager3OfferGap::cityKey($option['departure'])]);
        }
        return $options;
    }

    private static function observe(array &$item, array $row, int $actor, int $year, int $now, bool $sold,bool $forecast): bool
    {
        $at = ConversationRecordClock::read($row['metadata_json']);
        if ($row['older_stop'] || $at === null || $at > $now || $at < $item['previous']
            || $row['channel'] !== $row['message_channel']) return false;
        $item['previous'] = $at;
        if ((int)$row['mid'] === (int)$row['overflow_id'] && $at >= $now - 366*86400) return false;
        $meta = json_decode($row['metadata_json'],true,32);
        // In MAX a historical button may name the bot that posted it.
        // Never attribute the click to a person. Require a later human
        // message and all the usual checks on the final manager delivery.
        $navigation=$forecast && $row['channel']==='max' && $row['sender_type']==='customer'
            && $row['direction']==='inbound' && $row['mid']<$row['latest_message_id']
            && ($meta['type'] ?? null)==='callback' && ($meta['is_bot'] ?? null)===true;
        if (!empty($meta['is_deleted']) || (!empty($meta['is_bot']) && !$navigation) || isset($meta['edited_at'])
            || ($meta['project_key'] ?? 'anytour') !== 'anytour') return false;
        $text = $row['body'];
        if (!is_string($text) || preg_match('//u',$text)!==1) return false;
        if ($forecast && !$sold && $at>$now-4*86400 && !isset($item['after_decline'])) {
            if ($row['mid']!==$row['latest_message_id'] && $at>$now-2*86400) {
                $item['form_state'] ??= [];
                Manager3OfferGap::observeForm($item['form_state'],$row,$at,$meta);
            }
            $item['gap_state'] ??= [];
            Manager3OfferGap::observe($item['gap_state'],$row,$at,$meta);
            $item['sale_state'] ??= [];
            $prior=$row['sender_type']==='manager' && $row['mid']!==$row['latest_message_id']
                && !empty($item['customer']) && str_contains($text,'🔥')
                && self::options(html_entity_decode($text,ENT_QUOTES|ENT_HTML5,'UTF-8'),$at,$now);
            $checkout=Manager3SaleReview::observe($item['sale_state'],$row,$meta,$at,$now,$prior);
        }
        if ($row['sender_type'] === 'manager') {
            // A former owner's reminder still counts for deduplication. Only the
            // current owner's final successful send can start the contact interval.
            if ($row['direction'] !== 'outbound') return false;
            if ($row['mid'] === $row['latest_message_id']) {
                if ((string)$row['sender_id'] !== (string)$actor || !trim((string)$row['external_message_id'])
                    || ($row['rejected_at'] !== null && $row['rejected_at'] >= gmdate('Y-m-d H:i:s',$at))) return false;
                $item['last_touch'] = $at;
                // Review a delivered selection only. An ordinary greeting,
                // a generic link or a repeated reminder is not an offer.
                $body=html_entity_decode($text, ENT_QUOTES|ENT_HTML5, 'UTF-8');
                $recent=$forecast ? $at>=$now-Manager3IdeaValue::ACTIVITY_WINDOW : $at>$now-7*86400;
                if (!$sold && $recent && !empty($item['customer']) && empty($meta['forwarded'])
                    && empty($meta['is_forwarded']) && empty($meta['forward_origin'])
                    && empty($meta['linked_message']) && !isset($item['after_decline'])
                    && !preg_match('/\b(?:напомин\pL*|возвращаюсь|закончил\pL*|недоступ\pL*|отмен\pL*|неактуальн\pL*)\b/iu',$body)) {
                    // A standalone unpriced hotel can be an alternative. Check
                    // the total before filtering out incomplete parser rows.
                    $expected=isset($item['gap_state']['date']) ? ($item['gap_state']['count'] ?? null) : null;
                    $options=self::options($body,$at,$now,false,$expected);
                    if ($options) {
                        if ($forecast) {
                            $gap=Manager3OfferGap::detect($item['gap_state'] ?? [],$options,$now);
                            if ($gap!==null) $item['offer_gap']=$gap;
                            elseif (($city=Manager3OfferGap::formCandidate($item['form_state'] ?? [],$body,$options,$at,$now,$meta))!==null) {
                                $item['form_city']=$city;
                            }
                        }
                        foreach ($options as &$option) {
                            unset($option['origin']);
                            if (!$forecast) unset($option['city_key']);
                        }
                        unset($option);
                        $item['options']=$options;
                        $item['package_rub']=min(array_column($options,'amount'));
                        $item['selection_sent']=true;
                        if ($forecast) $item['inspection']=true;
                    } elseif (!empty($checkout)) {
                        $item['checkout']=true;
                    } elseif ($forecast && ($quote=self::inclusiveQuote($body,$at,$now))) {
                        $item['options']=$quote;
                        $item['package_rub']=min(array_column($quote,'amount'));
                        $item['estimate_only']=true;
                        // Only a complete priced option and a real customer
                        // message after any navigation reach this branch.
                        $item['inspection']=true;
                    } elseif ((!str_contains($body,'📅') || !str_contains($body,'🔥'))
                        && ((is_string($meta['tour_selection'] ?? null) && preg_match('/\A[a-f0-9]{32}\z/D',$meta['tour_selection']))
                        || (preg_match('~https://[^\s<>]+~iu',$body) && preg_match('/\bподборк\pL*\b/iu',$body)
                            && preg_match('/\b(?:отел\pL*|тур\pL*|расч[её]т\pL*|вариант\pL*)\b/iu',$body)))) {
                        $item['selection_sent']=true;
                    }
                }
            }
            $text = html_entity_decode($text, ENT_QUOTES|ENT_HTML5, 'UTF-8');
            // Answering the original question in the first 24 h is not a second contact.
            $reminder = preg_match('/\b(?:напоминаю|напомню|возвращаюсь|стартовал|открыл[аои]сь|появил[иа]сь)/iu',$text);
            if (($reminder || $at-($item['early_interest'] ?? 0)>=86400)
                && (preg_match(self::EARLY,$text) || preg_match(self::TOURS_EARLY,$text))) $item['early_sent'] = $at;
            if (($reminder || $at-($item['new_year'] ?? 0)>=86400) && preg_match(self::HOLIDAY,$text)) $item['holiday_sent'] = $at;
            if (preg_match('/\b(?:отзыв\b|обратн\p{L}+\s+связ|впечатлени|как\s+(?:вы\s+)?(?:отдохнули|съездили|прош[её]л\s+отдых|прошла\s+поездка))/iu',$text)) {
                $item['review_sent'] = $at;
            }
            return true;
        }
        if ($row['direction'] !== 'inbound' || self::declined($text)) return false;
        // A prior purchase is not a request to stop service communication about a confirmed trip.
        if (!$sold && preg_match('/\bуже\s+(?:купил|взял|забронировал|оформил)/iu',$text)) return false;
        if ($navigation) {
            if (!empty($meta['is_spam']) || preg_match('/\b(?:не\s*актуально|не поедем|передумал\pL*|не интересует|отбой)\b/iu',$text)) return false;
            $item['contact_blocked']=true;
            $item['customer']=false;
            return true;
        }
        if (($meta['type'] ?? 'message') !== 'message') return true;
        if (preg_match('/\b(?:не\s*актуально|не поедем|передумал\pL*|не интересует|отбой)\b/iu',$text)) {
            $item['after_decline']=true;
        }
        if (preg_match('/\b(?:(?:оставил|написал|отправил)[аи]?\s+(?:(?:вам|свой|наш)\s+)?отзыв'
            .'|спасибо\s+за\s+(?:\p{L}+\s+)?(?:отдых|поездку|отпуск)|(?:отдых|отпуск|поездк\p{L}*|отдохнули|съездили|вернулись)'
            .'.{0,42}(?:понравил|отличн|хорош|супер|замечательн|плох|ужасн|удал(?:ся|ась|ось)))/iu',$text)) $item['review_sent'] = $at;

        if (!empty($meta['linked_message']) || !empty($meta['forwarded']) || !empty($meta['forward_origin'])
            || !empty($meta['attachments']) || trim($text)==='') return true;
        if (!empty($item['contact_blocked']) && (!empty($meta['is_spam']) || !empty($meta['is_forwarded'])
            || str_starts_with(ltrim($text),'/'))) return false;
        $item['customer'] = true;
        // A quotation, reported experience, denial or tentative alternative cannot create intent.
        if (preg_match('/[«»"“”]|https?:|(?:\b(?:не|нет|если|или|либо|вместо|раньше|(?:в|из)\s+рб|возможно|реклам\p{L}*|публикаци\p{L}*'
            .'|прошл\p{L}*|позапрошл\p{L}*|ездил\p{L}*|летал\p{L}*|были|отдыхал\p{L}*)\b)/iu', $text)
            || !preg_match('/\b(?:интересу(?:ет|ют)|хочу|хотим|ищу|ищем|планиру(?:ю|ем)|бронируем|подберите|предложите'
                .'|рассчитайте|посчитайте|пришлите|напишите|сообщите|напомните|рассматрива(?:ю|ем))\b/iu', $text)) return true;
        if (preg_match(self::EARLY,$text) || preg_match(self::TOURS_EARLY,$text)) $item['early_interest'] = $at;
        if (preg_match('/\bна\s+(?:новый\s+год|новогодние\s+(?:праздники|каникулы)|нг)\b/iu',$text)
            && self::year($at) === $year
            && !preg_match('/\b(?:нг|новый\s+год)[\s\-–—]+[0-9]{2}\b/iu',$text)
            && preg_match('/\b(?:тур(?:ы|ах|ов|ом|а)?|отдых\p{L}*|поездк\p{L}*|улететь|поехать|бронируем)\b/iu',$text)
            && (!preg_match_all('/\b20[0-9]{2}\b/u',$text,$years) || array_unique($years[0]) === [(string)($year+1)])) {
            $item['new_year'] = $at;
        }
        return true;
    }

    private static function declined(string $text): bool
    {
        return preg_match('/\b(?:не\s+(?:(?:мне|надо|нужно|хочу|стоит|больше)\s+){0,3}(?:пиш|писа|беспок|предлаг|присыл'
            .'|отправ|связыв|напомин|интерес|актуаль|надо|нужно|хотим|хочу|будем|рассматрива)'
            .'|отпишите\b|отпис(?:ат|к)|стоп\b|передумал|отказыва|неактуаль'
            .'|(?:прекрат|перестан|хватит)\p{L}*\s+(?:пис|рассыл|беспок))/iu',$text) === 1;
    }
}
