<?php
declare(strict_types=1);
require_once __DIR__.'/Manager3OfferComparison.php';

/** Private archive of the delivered terms. This is not a quote, a new price or a fit decision. */
final class Manager3SentTerms
{
    private const COMPACT='~^\d\d\.\d\d, *\d{1,2}(?:\+[1-3])?н\.?,~u';

    public static function hasHeading(string $stored): bool
    {
        if (strlen($stored)>32768) return false;
        foreach (preg_split('~\R~u',self::withoutGreeting($stored)) ?: [] as $line) {
            if (preg_match(self::COMPACT,trim($line))) return true;
        }
        return false;
    }

    /** Each recognised heading owns one slot, even where an option is unreadable. */
    public static function fromText(string $stored,int $sent): array
    {
        $unknown=['state'=>'unknown','options'=>[]];
        if ($sent<946684800 || $sent>4102444800 || strlen($stored)>32768 || !preg_match('//u',$stored)) return $unknown;
        $body=Manager3OfferComparison::body($stored,$sent);
        $body=self::withoutGreeting($body);
        if (!$body || preg_match('~нет мест|мест нет|снят[аы]? с продажи|сняли с продажи|не ?актуальн|недоступ|распродан'
            .'|аннулир|отмен|напомин|возвращаюсь|закончил\pL*|[\x00-\x08\x0e-\x1f]~iu',$body)) return $unknown;

        // A common rate disclaimer may precede the first heading. Check it independently
        // of a price field's claimed basis and do not assume it applies to just one row.
        $notes=preg_replace('~^ *🔥.*$~mu','',$body);
        $allowTotal=!preg_match('~\b(?:за|на|для|по|с) (?:ноч|сут|(?:\d+ *)?(?:чел|взр|одн|двоих|троих|четверых|пятерых|кажд|турист|гост))'
            .'|аванс|предоплат|доплат|сбор|депозит|рассроч|без перел[её]та|per person~iu',$notes);
        // Separate before parsing. Whole-batch parsers can omit an invalid middle row
        // or cap the number of dates, which would change the option a number refers to.
        $lines=array_values(array_filter(array_map('trim',preg_split('~\R~u',$body)),'strlen'));
        $starts=[];
        foreach ($lines as $i=>$line) {
            $orphan=preg_match('~^(?:🌴|🏨)~u',$line) && !str_starts_with($lines[$i-1] ?? '','📅')
                && !str_starts_with($lines[$i+1] ?? '','📅');
            if (!$orphan && !preg_match('~^(?:📅|🏩)~u',$line) && !preg_match(self::COMPACT,$line)) continue;
            $start=$i;
            if (str_starts_with($line,'📅') && preg_match('~^(?:🌴|🏨)~u',$lines[$start-1] ?? '')) --$start;
            if (preg_match('~^(?:✈ *\pL[^→\n]+→|🌎)~u',$lines[$start-1] ?? '')) --$start;
            $starts[]=$start;
        }
        $complete=true;
        $options=[];
        foreach ($starts as $index=>$start) {
            $end=$starts[$index+1] ?? count($lines);
            $item=self::option(implode("\n",array_slice($lines,$start,$end-$start)),$sent,$allowTotal);
            if (!isset($item['departure'],$item['nights'],$item['display_rub'])) $complete=false;
            $options[]=$item;
        }
        if (!array_filter($options)) return $unknown;
        return ['state'=>$complete ? 'parsed' : 'incomplete','options'=>$options];
    }

    private static function withoutGreeting(string $body): string
    {
        $body=preg_replace('~\h+~u',' ',str_replace("\u{fe0f}",'',$body)) ?? '';
        return preg_replace('~\A *(?:здравствуйте|добрый (?:день|вечер)|доброе утро|привет)[!, .]*'
            .'(?:👋 *)?(?=📅|🏩|🌴|🏨|✈|🌎|\d\d\.\d\d,)~iu','',$body) ?? '';
    }

    private static function option(string $block,int $sent,bool $allowTotal): array
    {
        $compact=preg_match('~^\d\d\.\d\d,[^\n]+~mu',$block,$line);
        $price=null;
        if ($compact) {
            if (str_contains($block,'🔥') || !preg_match('~, *([^,\n]+)$~u',$line[0],$match)) return [];
            $price=$match[1];
        } else {
            if (preg_match_all('~^(?:🌴|🏨|🏩)~mu',$block)!==1 || substr_count($block,'🔥')>1) return [];
            if (preg_match('~^🔥 *(?:Цена: *)?([^\n]+)$~imu',$block,$match)) $price=$match[1];
        }
        $matches=Manager3IdeaOutreach::comparisonOptions($block,$sent);
        // Never keep a free-form origin or treat the package parser's price as a proven total.
        $item=count($matches)===1 ? array_intersect_key($matches[0],array_flip(
            ['departure','nights','city_key','destination','quoted_resort'])) : [];
        if (!$item) {
            $calendar=preg_replace('~^(🌛 *Ночей: *\d{1,2})\+[1-3]$~mu','$1',$block);
            $dates=Manager3OfferComparison::calendar($calendar,$sent);
            if (count($dates)===1) $item=$dates[0];
            if (preg_match('~^🌎 *([^\n]+)$~mu',$block,$place)) {
                $item['destination']=Manager3TripFit::destination($place[1]);
            } elseif (preg_match('~^✈ *([\pL .-]+?) *→ *([^\n]+)$~mu',$block,$route)) {
                $item['city_key']=Manager3OfferGap::cityKey($route[1]);
                $item['destination']=Manager3TripFit::destination($route[0],true);
                $place=[1=>$route[2]];
            }
            if (isset($item['destination'])) $item['quoted_resort']=Manager3TripFit::resort($place[1],$item['destination']);
        }
        $item+=self::party($block);
        if ($price!==null && preg_match_all('~\bRUB\b|₽|\bруб~iu',$block)===1) {
            $total=null;
            if ($allowTotal && isset($item['adults'])) {
                $total=ManagerSentSelectionPage::total($price,$item['adults'],$item['children']);
            }
            $item['display_rub']=$total ?? ManagerSentSelectionPage::display(preg_replace('~ за (?:весь )?тур$~iu','',$price));
            $item['amount']=$total;
        }
        return array_filter($item,static fn($value)=>$value!==null);
    }

    /** Read the room's own party, never a count embedded in a price label. */
    private static function party(string $block): array
    {
        if (preg_match_all('~^(?:🛋|🛌|🛏|Номер:) *(?:Номер: *)?([^\n]*)$~imu',$block,$room)!==1) return [];
        $field=preg_replace('~ *\(возраст [\d ,]+\)$~iu','',$room[1][0]);
        [$adults,$children]=ManagerSentSelectionPage::roomParty($field);
        return $adults===null ? [] : compact('adults','children');
    }
}
