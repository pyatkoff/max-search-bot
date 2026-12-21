<?php
declare(strict_types=1);

/** Parse one admitted manager message. The caller owns actor, time and customer-choice checks. */
final class ManagerSelectionPackagePrice
{
    private const DATE='(?<![\d./])(\d{1,2})[./](\d{1,2})(?:[./](\d{2,4}))?(?!\d|[./]\d)';
    private const NIGHTS='(?<![\d+])(\d{1,2})(?:\h*\+\h*[1-3])?\h*(?:н\.?|ночь|ночи|ночей)(?!\pL)';
    private const ROUTE='(?:→|↔|⇄|➜|➡|->)';
    private const ORDINAL='^(?:вариант *№? *)?(\d{1,2})[.):] +';
    private const RUB='(?<!\pL)(?:₽|RUB|руб(?:лей|ля|ль)?\.?|р\.)(?!\pL)';
    private const PARTY='(?:за|на)\h+(?:всех|двоих|троих|четверых|пятерых|всю\h+семью|весь\h+тур|(?:[2-9]|двух|тр[её]х)\h*(?:взр|чел|турист)\pL*)(?!\pL)';

    /**
     * Keep an unpriced option in its original position for ordinal replies.
     * @return list<array{hotel:string,amount:?int,departure:?string,date_from:?string,nights:?int,adults:?int,children:?int,room:?string,meal:?string}>
     */
    public static function parse(string $text):array
    {
        if(strlen($text)>32768||preg_match('//u',$text)!==1)return [];
        $text=preg_replace('~\h+~u',' ',str_replace("\u{fe0f}",'',$text));
        $lines=preg_split('~\R|;(?= *(?:\d+[).] |🌴|🏨))~u',$text);
        $out=[];$header=[];$body=[];$hotel=null;$compact=false;
        foreach($lines as$line){
            $line=trim($line);
            if($line==='')continue;
            $date=preg_match('~'.self::DATE.'~u',$line)===1;
            $route=preg_match('~'.self::ROUTE.'~u',$line)===1;
            $label=preg_match('~'.self::ORDINAL.'~iu',$line,$number)?substr($line,strlen($number[0])):$line;
            if($date)$label=preg_replace('~^.*?'.self::NIGHTS.'[, :–—-]*~iu','',$label);
            $name=self::hotel($label);
            if($number&&$name===null)return [];
            // A standalone hotel heading can precede its own calendar row.
            $afterHotel=$date&&count($body)===1&&preg_match('~^(?:🌴|🏨|отель\b)~iu',$body[0])
                &&preg_match('~^📅 *'.self::DATE.' на (?:🌙 *)?'.self::NIGHTS.'$~iu',$line)
                &&preg_match('~'.self::DATE.'|'.self::RUB.'~iu',implode("\n",[...$header,...$body]))===0;
            if($hotel!==null&&($name!==null||($date&&!$afterHotel&&preg_match('~'.self::NIGHTS.'~iu',$line))||($route&&!$compact))){
                $out[]=self::option($hotel,$header,$body);
                if(count($out)>=50)return [];
                $hotel=null;$body=[];
                if($route||($date&&$name===null))$header=[];
            }
            if($name!==null){
                if($number&&(int)$number[1]!==count($out)+1)return [];
                $hotel=$name;$compact=$date;
            }
            if($hotel===null)$header[]=$line;
            else $body[]=$line;
        }
        if($hotel!==null)$out[]=self::option($hotel,$header,$body);
        return $out;
    }

    private static function hotel(string $line):?string
    {
        $line=preg_replace('~^(?:[•–—-] *)?(?:тур +в +(?=отель\b|.*[1-5] *[*★⭐]))?~iu','',$line);
        $name='([\pL\d][\pL\pM\d .&’\'()/-]{1,95}?)';
        $marker='(?:🌴|🏨|отель\b)[: ]*';
        $rating='([1-5]) *[*★⭐]';
        $end='(?= *(?:'.$rating.'|[,–—:-] *(?:от *)?\d|$))';
        if(!preg_match('~^'.$marker.$name.$end.'~iu',$line,$m)
            &&!preg_match('~^'.$name.' *(?:'.$rating.'|[–—:-] *(?:(?:от *)?\d[\d ]*'.self::RUB.'|по запросу|цена уточняется))~iu',$line,$m))return null;
        $name=trim($m[1]);
        if(!preg_match('~\pL{2}~u',$name)||preg_match('~^(?:\d+ *(?:взр|реб|чел|турист)|(?:цена|стоимость|итого|доплата|номер|перел[её]т|бюджет|оплата|тур|вылет|отель)\b)~iu',$name))return null;
        // A rate label followed by a colon and an amount is not another hotel.
        if(!isset($m[2])&&self::partialPrice($name.' #'))return null;
        return $name.(isset($m[2])?' '.$m[2].'★':'');
    }

    /** A compact offer may include exactly two timed flight legs with reversed airport codes. */
    private static function roundTrip(array $body):bool
    {
        $head=preg_replace('~'.self::ORDINAL.'~iu','',$body[0]);
        if(!preg_match('~^([0-9]{2})\.([0-9]{2}), *([1-9][0-9]?)(?: *\+ *([1-3]))? *н\.?,~iu',$head,$m))return false;
        $time='(?:[01][0-9]|2[0-3]):[0-5][0-9]';
        $leg='~\A\pL[\pL\pM0-9 .&’\x27()-]{1,60} • ([0-9]{2}\.[0-9]{2}) '.$time.' ([A-Z]{3}) → '.$time.' ([A-Z]{3})\z~u';
        if(!preg_match($leg,$body[1],$out)||!preg_match($leg,$body[2],$back)
            ||preg_match_all('~'.self::DATE.'~u',$body[1]."\n".$body[2])!==2
            ||$out[1]!==$m[1].'.'.$m[2]||$out[2]===$out[3]||$out[2]!==$back[3]||$out[3]!==$back[2])return false;
        $days=(int)$m[3]+(int)($m[4]??0);
        // Check both possible calendars without assigning a year to the offer.
        foreach([2000,2001]as$year)if(checkdate((int)$m[2],(int)$m[1],$year)
            &&gmdate('d.m',gmmktime(0,0,0,(int)$m[2],(int)$m[1]+$days,$year))===$back[1])return true;
        return false;
    }

    /** A missing year stays DD.MM. Validate against a leap year without inferring the travel year. */
    private static function option(string $hotel,array $header,array $body):array
    {
        // A shared heading may set itinerary details but cannot distribute a price over hotels.
        $text=implode("\n",[...$header,...$body]);
        $valid=preg_match('~'.self::RUB.'~iu',implode("\n",$header))===0;$date_from=null;
        $one=static function(string $pattern)use($text,&$valid):?string{
            preg_match_all('~'.$pattern.'~ium',$text,$matches);
            $values=array_unique($matches[1]);
            if(count($values)>1)$valid=false;
            return count($values)===1?$values[0]:null;
        };
        $dateText=$text;
        if(count($body)===3&&str_contains($body[1],'•')&&str_contains($body[2],'•')
            &&str_contains($body[1],'→')&&str_contains($body[2],'→')){
            // Omit flight dates only from calendar matching. Price checks still see every line.
            if(self::roundTrip($body))$dateText=implode("\n",[...$header,$body[0]]);
            else $valid=false;
        }
        preg_match_all('~'.self::DATE.'~u',$dateText,$dates,PREG_SET_ORDER);
        foreach($dates as$m){
            $year=$m[3]??null;
            if(($year!==null&&strlen($year)!==4)||!checkdate((int)$m[2],(int)$m[1],(int)($year??2000))){$valid=false;continue;}
            $date=$year===null?sprintf('%02d.%02d',$m[1],$m[2]):sprintf('%04d-%02d-%02d',$year,$m[2],$m[1]);
            if($date_from!==null&&$date_from!==$date)$valid=false;
            $date_from=$date;
        }
        $departure=$one('^(?:✈ *)?([\pL][\pL .-]{1,48}?) *'.self::ROUTE);
        // 7+1 denotes seven hotel nights plus travel time.
        $nights=$one(self::NIGHTS);
        $adults=$one('(?<!\d)(\d{1,2}) *(?:взр\pL*|adl)\b');
        $children=$one('(?<!\d)(\d{1,2}) *(?:реб\pL*|дет\pL*|chl)\b');
        $party=$one('(?<!\pL)(?:на|за) +(?|(двоих|троих|четверых|пятерых)\b|([2-9]) *(?:чел|турист))');
        if($party!==null){
            $size=['двоих'=>2,'троих'=>3,'четверых'=>4,'пятерых'=>5][mb_strtolower($party)]??(int)$party;
            if((int)$adults+(int)$children>$size||($adults!==null&&$children!==null&&(int)$adults+(int)$children!==$size))$valid=false;
        }
        $room=$one('^(?:🛌|🛏|номер *:|room *:) *([\pL\d][\pL\d &()/.-]{1,70})(?:, *\d{1,2} *(?:взр\pL*|adl)\b.*)?$');
        $meal=$one('(?<![\pL\d])(UAI|AI|FB|HB|BB|RO)(?![\pL\d])');
        if($meal!==null)$meal=strtoupper($meal);
        if(($nights!==null&&((int)$nights<1||(int)$nights>60))||$adults==='0')$valid=false;
        $formatted=$date_from!==null&&$nights!==null&&($departure!==null||$meal!==null||preg_match('~🌴|🏨|🔥~u',$text));
        $amount=$valid&&($formatted||preg_match('~(?<!\pL)'.self::PARTY.'~iu',$text))?self::price($text):null;
        return ['hotel'=>$hotel,'amount'=>$amount,'departure'=>$departure,'date_from'=>$valid?$date_from:null,
            'nights'=>$nights===null?null:(int)$nights,'adults'=>$adults===null?null:(int)$adults,
            'children'=>$children===null?null:(int)$children,'room'=>$room,'meal'=>$meal];
    }

    /** A complete itinerary can still advertise a unit rate or only part of the trip. */
    private static function partialPrice(string $text):bool
    {
        $one='(?:1(?:\s*[-‑–—]?\s*(?:го|ого|й|ну|му))?|одн\pL*)';
        $person='(?:чел|турист|взр|реб|дет|младен|инфан|персон|гост|пассажир|кажд|pax|person|adult|child|guest|adl\b|chd\b)';
        $flight='(?:(?:авиа[ -]*)?(?:перел[её]т|билет|рейс|перевозк)|авиа\b|а/б\b)';
        $component='(?:'.$flight.'|проживан|размещен|отел|гостиниц|трансфер|проезд|страховк)\pL*';
        $unit='(?:'.$person.'|'.$component.'|ноч|сут|день|месяц|номер|место|night|room)';
        return preg_match('~(?:(?<!\pL)(?:за|на|для|по|per)(?!\pL)|/)\s*(?:'.$one.'\s*)?'.$unit
            .'|(?<!\pL)с\s+(?:'.$one.'\s*)?(?:чел|туриста|персоны|гостя|пассажира|реб[её]нка|взрослого|взр\b|каждого)'
            .'|(?<!\pL)в\s+(?:ночь|сутки|день|месяц)\b'
            .'|(?<!\pL)(?:за|на|для)\s+(?:одного|одну|1[-‑–—]?го|1(?=[\h:.,;!–—-]*(?:$|#)))\b'
            .'|(?<!\pL)(?:только|без(?:\s+уч[её]та)?|исключая|отдельно)(?:\s+стоимост[ьи])?\s+'.$component
            .'|(?<!\pL)(?:стоимость|цена)\s+'.$component
            .'|^'.$component.'[\s:–—-]+#'
            .'|'.$component.'(?:\s+оплач\pL*)?[\s–—-]+(?:отдельно|за свой сч[её]т)'
            .'|наземн\pL*\s+обслуживан|наземка\b~ium',$text)!==0;
    }

    private static function price(string $text):?int
    {
        $amount='(?<![\pL\d.,])(?<!\d )([1-9]\d{0,2}(?: \d{3}){1,2}|[1-9]\d{4,7})(?:[.,]00)? *'.self::RUB;
        if(preg_match_all('~'.$amount.'~iu',$text,$matches)!==1)return null;
        $rest=preg_replace('~'.self::DATE.'~u','',str_replace($matches[0][0],'#',$text));
        if(self::partialPrice($rest))return null;
        if(preg_match('~'.self::RUB.'|\d(?: ?\d){3}|\d *[-–—/] *'.self::NIGHTS.'|[$€?？]|# *\+|\d *[-–—/] *#|# *[-–—/] *\d'
            .'|(?<!\pL)(?:USD|EUR|от|до|около|примерно|не|или|либо|если)\b'
            .'|доплат|предоплат|оплат[ау]|плат[её]ж|рассроч|депозит|аванс|скидк|сбор|ориентир|примерн|уточн|другом агентств'
            .'|нет мест|неактуальн|возврат|отмен|аннулир~iu',$rest))return null;
        $value=(int)str_replace(' ','',$matches[1][0]);
        return $value>=10000&&$value<=10000000?$value:null;
    }
}
