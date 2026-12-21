<?php
declare(strict_types=1);

require_once __DIR__.'/ManagerSelectionPackagePrice.php';
require_once __DIR__.'/ManagerAiTextRedactor.php';

/** Resolve only within a single admitted set. Never infer a price from a reply. */
final class ManagerSelectionOfferChoice
{
    /** A number is meaningful only in the order actually presented to the customer. */
    private const ORDER='~(?<![\pL\d])(?:(первый|второй|третий|четв[её]ртый|пятый|последний|\d{1,2})(?:-?й)?\h+(?:вариант|отель|тур)|вариант\h*№?\h*(\d{1,2}))(?![\pL\d])~iu';
    private const CHANGE='~пересчит|пересч[её]т|другие\s+даты|изменить|поменя|замен|вместо|подешевле|дешевле|а\s+если|отказ|не\s+подход|не\s+понрав|отмен|передумал|за\s+человека'
        .'|сравни|сравне|разниц|(?<!\pL)(?:или(?!\s+(?:ручн\pL*\s+клад|багаж))|либо|оба|обе|между|дороже|раньше|позже)(?!\pL)'
        .'|(?<![\pL\d])(?:перв\pL*|втор\pL*|трет\pL*|четв[её]рт\pL*|пят\pL*|\d{1,2})(?:\s+и\s+|\s*[,/]\s*)(?=перв|втор|трет|четв|пят|\d{1,2}\s+вариант)'
        .'|завтра|через\s+\S+\s+(?:дн|недел|месяц)|следующ\pL*\s+(?:недел|месяц)|друг\pL*\s+(?:город|вылет|номер|состав)'
        .'|(?<!\pL)(?:январ|феврал|март|апрел|ма[йяе]|июн|июл|август|сентябр|октябр|ноябр|декабр|понедельник|вторник|сред[уы]|четверг|пятниц|суббот|воскресень)\pL*\b'
        .'|(?:на|за)\s+(?:одного|двоих|троих|четверых|пятерых|\d+\s*(?:чел|турист))|(?:с|без)\s+(?:детьми|реб[её]нк|перел[её]т)'
        .'|(?<!\pL)(?:одн\pL*|дв[аеу]\pL*|три|четыре|пять|шесть|семь|восемь|девять|десять|\pL+надцать)\s+(?:ноч|дн|взр|реб|дет)|\d+\s*(?:дней|дня|день)\b~iu';

    /** @param list<array> $options The complete set, including unpriced variants. */
    public static function index(string $text,array $options,bool $ordinalSafe,bool $sole):?int
    {
        if(!$options||count($options)>50||strlen($text)>2400||preg_match(self::CHANGE,$text)!==0)return null;
        $text=mb_strtolower(trim(preg_replace('~\s+~u',' ',$text)));
        $ids=array_keys($options);
        preg_match_all(self::ORDER,$text,$ord,PREG_SET_ORDER);
        if($ord){
            if(!$ordinalSafe||count($ord)!==1)return null;
            $value=$ord[0][2]??$ord[0][1];
            $idx=match($value){
                'первый'=>1,'второй'=>2,'третий'=>3,'четвертый','четвёртый'=>4,'пятый'=>5,
                'последний'=>count($options),default=>(int)$value
            };
            if(!isset($options[$idx-1]))return null;
            $ids=[$idx-1];
        }
        $named=[];$matchedNames=[];
        foreach($options as$i=>$o){
            $hotel=mb_strtolower(trim(preg_replace('~\s+~u',' ',(string)($o['hotel']??''))));
            $stem=trim(preg_replace('~\h*[1-5]\h*[*★⭐]\z~u','',$hotel));
            if(mb_strlen($stem)<3||!preg_match('~\pL{2}~u',$stem))continue;
            if(preg_match('~(?<![\pL\d])'.preg_quote($stem,'~').'(?![\pL\d])(?:\s*([1-5])\h*[*★⭐])?~u',$text,$m)){
                if(isset($m[1])&&(!preg_match('~([1-5])\h*[*★⭐]\z~u',$hotel,$stars)||$m[1]!==$stars[1]))continue;
                $matchedNames[$stem]=true;
                $named[]=$i;
            }
        }
        if(count($matchedNames)>1)return null;
        if($named)$ids=array_intersect($ids,$named);
        elseif(!$ord&&(!$sole||count($options)!==1
            ||preg_match('~[1-5]\h*[*★⭐]|[a-z]{3,}\s+[a-z]{3,}|(?<!\pL)отель\s+(?!понравил|нравит|подход|хорош|отличн|нам|мне)\pL{3}~u',$text)))return null;
        if(!$ids)return null;
        $wanted=[];
        // A quoted RUB figure can disambiguate already named, priced variants.
        // Never introduce money from the customer's message or a rounded budget.
        if(preg_match('~₽|руб\pL*|RUB~iu',$text)){
            if(!$named||preg_match_all('~(?<![\d.,])(\d{1,3}(?:\h\d{3}){1,2}|\d{5,8})\h*(?:₽|руб\pL*|RUB)(?!\pL)~iu',$text,$money)!==1)return null;
            $wanted['amount']=(int)preg_replace('~\h~u','',$money[1][0]);
        }
        foreach(['nights'=>'(?:ночь|ночи|ночей|н\.)','adults'=>'взр\pL*','children'=>'(?:дет\pL*|реб\pL*)']as$key=>$word){
            preg_match_all('~(?<!\d)(\d{1,2})\s*'.$word.'(?!\pL)~u',$text,$m);
            if(count($m[1])>1)return null;
            if($m[1])$wanted[$key]=(int)$m[1][0];
        }
        preg_match_all('~(?<!\d)(\d{1,2})[./](\d{1,2})(?:[./](\d{4}))?(?![\d./])~u',$text,$dates,PREG_SET_ORDER);
        if(count($dates)>1)return null;
        if($dates){
            $d=$dates[0];
            $wanted['date_from']=isset($d[3])?sprintf('%04d-%02d-%02d',$d[3],$d[2],$d[1]):sprintf('%02d.%02d',$d[1],$d[2]);
        }
        if(preg_match('~(?<![\pL\d])(\d)\s*\+\s*(\d)(?![\pL\d])~u',$text,$party)){
            if(isset($wanted['nights'])||isset($wanted['adults'])||isset($wanted['children']))return null;
            $wanted['adults']=(int)$party[1];$wanted['children']=(int)$party[2];
        }
        foreach(['room','meal','departure']as$key){
            foreach($options as$o){
                $term=mb_strtolower(trim((string)($o[$key]??'')));
                if(mb_strlen($term)<2||!preg_match('~(?<![\pL\d])'.preg_quote($term,'~').'(?![\pL\d])~u',$text))continue;
                if(isset($wanted[$key])&&$term!==$wanted[$key])return null;
                $wanted[$key]=$term;
            }
        }
        if(!isset($wanted['departure'])&&preg_match('~(?<!\pL)из\s+(?!них|этих|предложенных|вариантов|подборки)\pL{3,}~u',$text))return null;
        if(!isset($wanted['room'])&&preg_match('~\b(?:standard|deluxe|suite|family|стандарт|делюкс|люкс)\b~u',$text))return null;
        if(!isset($wanted['meal'])&&preg_match('~\b(?:uai|ai|fb|hb|bb|ro)\b~u',$text))return null;
        foreach($ids as$i){
            foreach($wanted as$key=>$v){
                $actual=$options[$i][$key]??null;
                if(is_string($actual))$actual=mb_strtolower(trim($actual));
                if($key==='amount'&&is_string($actual)&&preg_match('/\A\d+(?:\.00)?\z/D',$actual))$actual=(int)$actual;
                if($key==='date_from'&&strlen($v)===5&&is_string($actual)&&strlen($actual)===10)
                    $actual=substr($actual,8,2).'.'.substr($actual,5,2);
                if($actual!==$v)continue 2;
            }
            if(isset($selected))return null;
            $selected=$i;
        }
        return $selected??null;
    }

    /** A complete quote in the message stays readable when only its separate details link is lost. */
    public static function packages(string $redacted,bool $selection):array
    {
        if(!preg_match('~руб|RUB|₽|р\.~iu',$redacted)||str_contains($redacted,'[ссылка не прочитана]'))return [];
        if($selection){
            if(substr_count($redacted,'[ссылка на подборку не прочитана]')!==1)return [];
            $redacted=preg_replace('~^\h*(?:подробнее(?:\h+здесь)?|подробности|описание\h+тура)\h*:?\h*'
                .'\[ссылка на подборку не прочитана\]\h*$~imu','',$redacted,1,$removed);
            if(!$removed)return [];
        }
        return ManagerSelectionPackagePrice::parse($redacted);
    }
}
