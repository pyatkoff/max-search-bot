<?php
declare(strict_types=1);

require_once __DIR__.'/Manager3IdeaBookings.php';
require_once __DIR__.'/Manager3IdeaFollowUps.php';
require_once __DIR__.'/Manager3IdeaOutreach.php';

/** Calendar suggestions for a human. No model calls, price claims, sends or new task records. */
final class Manager3IdeaReminders
{
    private const DAY = 86400;

    public static function read(PDO $pdo, int $actor, array $rows, array $work, int $now, ?array &$estimates=null): array
    {
        $quiet = [];
        foreach ($rows as $row) {
            $id = $row['id'];
            $w = $work[$id] ?? null;
            // Scheduled contact, unanswered messages and contact restrictions all take precedence.
            if (!$w || $w['restricted'] || $w['needed'] || ($w['task_id'] !== null && $estimates===null)
                || (int)$row['manager_id'] !== $actor || $row['status'] !== 'manager'
                || !$row['customer_channel_id'] || !$row['latest_message_id']
                || !in_array($row['lead_outcome'], [null,'open','won'], true)
                || in_array($row['lead_stage_key'], ['booking','lost'], true)) continue;
            $quiet[$id] = $row;
        }
        if (!$quiet) return [];
        try {
            // Reuse the same verified sends. A forecast never grants permission to contact.
            $forecast=$estimates!==null;
            $contacts = Manager3IdeaOutreach::read($pdo,$actor,$quiet,$now,$forecast ? 0 : self::DAY,$forecast);
            $eligible = array_intersect_key($quiet, $contacts);
            if (!$eligible) return [];
            $bookings = Manager3IdeaBookings::read($pdo, $actor, $eligible, $now);
            $offers = Manager3IdeaFollowUps::read($pdo, $actor, $eligible, $now);
        } catch (PDOException $unavailable) {
            // An incomplete history cannot authorize outreach or empty the operational inbox.
            return [];
        }
        $today = (new DateTimeImmutable('@'.$now))->setTimezone(new DateTimeZone('Europe/Moscow'))->setTime(0,0);
        $out = [];
        foreach ($eligible as $id=>$row) {
            if ($forecast && $work[$id]['task_id']===null && !isset($bookings[$id])
                && ($row['lead_outcome'] ?? null)!=='won' && $row['lead_stage_key']!=='won'
                && ($check=self::salesCheck($row,$contacts[$id]))!==null) {
                $out[$id]=$check;
                continue;
            }
            if ($forecast && isset($contacts[$id]['package_rub']) && ($row['lead_outcome'] ?? null)!=='won'
                && ($row['lead_stage_key'] ?? null)!=='won' && empty($bookings[$id]['active']) && empty($bookings[$id]['confirmed'])) {
                $candidate=$work[$id]['task_id']===null && !isset($bookings[$id]) && !isset($offers[$id])
                    && !empty($contacts[$id]['selection_sent']) && empty($contacts[$id]['contact_blocked']);
                $estimates[$id]=self::package($row,$contacts[$id],$candidate);
            }
            if (!empty($contacts[$id]['contact_blocked']) || $work[$id]['task_id']!==null || $contacts[$id]['last_touch']>$now-self::DAY) continue;
            $entry = self::choose($row, $contacts[$id], $bookings[$id] ?? [], $offers[$id] ?? null, $today, $now);
            if ($entry !== null) $out[$id] = $entry;
        }
        return $out;
    }

    private static function entry(array $row, string $action, string $reason, int $band, int $order, ?string $day=null): array
    {
        $idea = ['action'=>$action, 'reason'=>$reason, 'ghost'=>false];
        if ($day !== null) $idea['day'] = $day;
        return ['idea'=>$idea, 'idea_next'=>'review', 'turn'=>null, 'due'=>null, 'task_id'=>null,
            'sort'=>[$band, $order, (int)$row['id']]];
    }

    /** Trip dates are calendar days in Moscow. A server clock is required for actual contact intervals. */
    private static function choose(array $row, array $contact, array $booking, ?array $offer, DateTimeImmutable $today, int $now): ?array
    {
        $midnight = $today->getTimestamp();
        $zone = $today->getTimezone();
        $last = $contact['last_touch'];
        $quietDays = intdiv($now - $last, self::DAY);
        $returned = $booking['return_day'] ?? null;
        $returnTime = $after = null;
        if ($returned !== null) {
            $returnTime = (new DateTimeImmutable($returned, $zone))->getTimestamp();
            $after = intdiv($midnight - $returnTime, self::DAY);
            if (in_array($after,[2,3],true) && ($contact['review_sent'] ?? 0) < $returnTime && $quietDays >= 1) {
                return self::entry($row, 'ask_review', 'returned', 8, $returnTime, $returned);
            }
        }
        if (!empty($booking['active'])) return null;
        $sold = $row['lead_outcome'] === 'won' || $row['lead_stage_key'] === 'won' || !empty($booking['confirmed']);
        if (!$sold && $offer && $offer['last_touch'] === $last) {
            $departure = (new DateTimeImmutable($offer['departure'], $zone))->getTimestamp();
            $left = intdiv($departure - $midnight, self::DAY);
            if ($left < 1) return null;
            $interval = match (true) { $left <= 7 => 2, $left <= 21 => 3, $left <= 60 => 7, default => 14 };
            if ($quietDays < $interval) return null;
            return self::entry($row, 'reprice', $left <= 21 ? 'near_departure' : 'later_departure',
                $left <= 21 ? 7 : 9, $departure, $offer['departure']);
        }

        if (!$sold && !empty($contact['selection_sent']) && $quietDays>=1 && $quietDays<7) {
            return self::review($row,$contact);
        }

        // Do not turn another open sales process or an unverified sale date into a new campaign.
        if (in_array($row['lead_stage_key'], ['waiting_customer','offer_sent','selecting','clarifying'], true)
            || ($sold && ($after === null || $after < 30))) return null;

        $season = $today->format('m-d');
        $holiday = $contact['new_year'];
        if ($holiday !== null && $season >= '09-01' && $season <= '12-30' && $quietDays >= 7
            && ($contact['holiday_sent'] ?? 0) < $holiday && (!$sold || $holiday >= $returnTime)) {
            return self::entry($row, 'new_year', 'holiday_interest', 11, $holiday);
        }
        if ($quietDays < 30) return null;
        $interest = $contact['early_interest'];
        $prior = $booking['early_day'] ?? null;
        $sent = $contact['early_sent'] ?? 0;
        if ($interest !== null && $interest >= $midnight - 365*self::DAY
            && $sent < $interest && (!$sold || $interest >= $returnTime)) {
            return self::entry($row, 'early_booking', 'early_interest', 12, $interest);
        }
        if ($prior !== null && $after !== null && $after >= 30 && $sent < $returnTime) {
            return self::entry($row, 'early_booking', 'past_early', 12, $returnTime);
        }
        return null;
    }

    private static function package(array $row,array $contact,bool $candidate=false): array
    {
        $package=['id'=>(int)$row['latest_message_id'],'at'=>$contact['last_touch'],'rub'=>$contact['package_rub'],
            'options'=>$contact['options'] ?? [],'estimate_only'=>!empty($contact['estimate_only'])];
        if ($candidate && !$package['estimate_only'] && $package['options']) $package['potential']=true;
        return $package;
    }

    /** Last resort for quiet conversations only. The caller has already checked
     * operational work, the owner's calendar and delivery issues. Neither an old
     * price nor a matching historical offer is a reason to interrupt the manager. */
    public static function potential(array $row,array $work,?array $forecast,?array $estimate,bool $settled,int $now): ?array
    {
        if ($settled || empty($estimate['potential']) || ($estimate['estimate_only'] ?? true) || empty($estimate['options'])
            || ($estimate['id'] ?? null)!==(int)$row['latest_message_id'] || $row['status']!=='manager'
            || !in_array($row['lead_outcome'],[null,'open'],true) || in_array($row['lead_stage_key'],['won','lost','booking'],true)
            || $work['restricted'] || $work['needed'] || $work['task_id']!==null || !empty($work['new_handoff'])) return null;

        $last=$estimate['at'] ?? null;
        $input=$work['evidence'] ?? [];
        if (!is_int($last) || !is_int($input['at'] ?? null) || $input['at']<$now-Manager3IdeaValue::ACTIVITY_WINDOW
            || $input['at']>$last || ($input['id'] ?? 0)<1 || $input['id']>=$estimate['id']
            || !in_array($input['interest'] ?? null,[null,'request','offer','booking'],true)
            || !empty($input['trip']['unresolved']) || ($input['end'] ?? PHP_INT_MAX)<=$now) return null;

        if (($forecast['source'] ?? null)!=='baseline' || empty($forecast['priced']) || empty($forecast['contextual'])
            || ($forecast['fit'] ?? null)!=='match' || ($forecast['days'] ?? 0)<1
            || ($forecast['value_rub'] ?? 0)<=Manager3IdeaValue::general()['value_rub']
            || !empty($forecast['historical_fit']) || !empty($forecast['offer_date_changed']) || isset($forecast['sales_check'])
            || !empty($forecast['aged']) || !empty($forecast['behavioural']) || !empty($forecast['history_only'])) return null;

        // Keep the normal day 1–7 calendar intact. Earlier internal checks
        // require both imminent departure and time for the customer to reply.
        $quiet=$now-$last;
        if ($quiet<6*3600 || ($quiet<self::DAY && $forecast['days']>7)
            || ($quiet>=self::DAY && $quiet<7*self::DAY)) return null;
        foreach ($estimate['options'] as $option) {
            if (($option['departure'] ?? 0)>$now) return self::review($row,['last_touch'=>$last]);
        }
        return null;
    }

    /** A check of our own answer, not a contact reminder. No earlier price,
     * mismatched total, Ghost, customer turn, task or reply shortcut. */
    private static function salesCheck(array $row,array $contact): ?array
    {
        $check=isset($contact['checkout']) ? 'checkout' : ($contact['offer_gap'] ?? null);
        // A provisional route requires a matching, independently admitted
        // questionnaire in IdeaValue before it can ever appear in the feed.
        if ($check===null && isset($contact['form_city'])) $check='origin';
        if ($check===null) return null;
        $last=$contact['last_touch'];
        $entry=self::entry($row,$check==='checkout' ? 'check_booking' : 'check_offer','review',5,-$last);
        $entry['idea']['sales_check']=$check;
        $entry['package']=['id'=>(int)$row['latest_message_id'],'at'=>$last,'estimate_only'=>true,'sales_check'=>$check];
        if (isset($contact['form_city'])) $entry['package']['form_city']=$contact['form_city'];
        return $entry;
    }

    private static function review(array $row,array $contact): array
    {
        $last=$contact['last_touch'];
        $entry=self::entry($row,'check_offer','review',8,-$last);
        $entry['idea']['offer_at']=gmdate('Y-m-d\TH:i:s\Z',$last);
        if (isset($contact['package_rub'])) {
            $entry['package']=self::package($row,$contact);
        }
        return $entry;
    }

    /** A supervisor can review a delivered team offer, never another owner's
     * personal seasonal reminders, draft or contact shortcuts. */
    public static function team(PDO $pdo,int $actor,array $rows,array $work,int $now,?array &$estimates=null): array
    {
        return self::teamInputs($pdo,$actor,$rows,$work,$now,$estimates);
    }

    /** Same verified price and checkout evidence as the supervisor projection.
     * Only return private inputs, never a list of reminders to the worker. */
    public static function forecastPackages(PDO $pdo,array $rows,array $work,int $now): array
    {
        $packages=[];
        $checks=self::teamInputs($pdo,null,$rows,$work,$now,$packages);
        foreach ($checks as $id=>$row) {
            if (isset($row['package'])) $packages[$id]=$row['package'];
        }
        return $packages;
    }

    private static function teamInputs(PDO $pdo,?int $actor,array $rows,array $work,int $now,?array &$estimates): array
    {
        $eligible=[];
        foreach ($rows as $row) {
            $id=(int)$row['id'];
            $w=$work[$id] ?? null;
            if ($w && !$w['needed'] && !$w['restricted'] && ($w['task_id']===null || $estimates!==null) && $row['status']==='manager'
                && (int)$row['manager_id']!==$actor && (int)$row['manager_id']>0
                && in_array($row['lead_outcome'],[null,'open'],true)
                && !in_array($row['lead_stage_key'],['won','lost','booking'],true)) $eligible[$id]=$row;
        }
        $out=[];
        $offers=$actor===null ? Manager3IdeaOutreach::forecastOffers($pdo,$eligible,$now)
            : Manager3IdeaOutreach::teamOffers($pdo,$actor,$eligible,$now,$estimates!==null);
        foreach ($offers as $id=>$contact) {
            if ($estimates!==null && $work[$id]['task_id']===null
                && ($check=self::salesCheck($eligible[$id],$contact))!==null) {
                $out[$id]=$check;
                continue;
            }
            if ($estimates!==null && isset($contact['package_rub'])) {
                $estimates[$id]=self::package($eligible[$id],$contact,$actor!==null && $work[$id]['task_id']===null);
            }
            if (!empty($contact['estimate_only']) || $work[$id]['task_id']!==null || $contact['last_touch']>$now-self::DAY || $contact['last_touch']<=$now-7*self::DAY) continue;
            $out[$id]=self::review($eligible[$id],$contact);
        }
        return $out;
    }
}
