<?php

require_once __DIR__ . '/DestinationCatalogRepository.php';
require_once __DIR__ . '/NeedApplicationService.php';

class DestinationResolver
{
    private static $countryHL = 2;
    private static $regionHL = 3;
    private static $hotelHL = 6;

    /** A complete destination answer, never a mention, exclusion, choice or departure clause. */
    public static function resortAnswer(string $text): ?array
    {
        return preg_match('/\A(?:на\h+)?(?:бали|bali)[.!]?\z/iu', trim($text)) === 1
            ? ['country'=>'Индонезия', 'region'=>'Бали'] : null;
    }

    /** A scalar answer already resolved by the catalog in this turn. */
    public static function matchesStoredPlace($chatId, string $text, string $country): bool
    {
        $place = self::getStored($chatId);
        if (($place['source_text'] ?? '') !== $text || ($place['country'] ?? '') !== $country
            || preg_match('/\A[\p{L}-]+[.!]?\z/u', $text) !== 1) return false;
        return in_array(self::norm($text), [self::norm($country), self::norm($place['region'] ?? '')], true);
    }

    public static function resolveAndStore($chatId, $text, ?array $resort = null)
    {
        $text = trim((string)$text);
        if ($text === '' || ($resort !== null && $resort !== self::resortAnswer($text))) return [];

        // Для поиска destination используем только часть сообщения про место отдыха.
        // Город после «из» / «с вылетом из» не должен превращаться в страну/регион.
        $destinationText = $resort['region'] ?? self::destinationPart($text);

        $current = MaxSearchApi::getAiSearchContext($chatId);
        $old = $resort === null ? self::getStored($chatId) : [];

        $country = !empty($current['country']) ? self::findCountryByName($current['country']) : null;
        $explicitReplacement = (bool)preg_match('/^\s*не\s+.+?\s*,?\s+а\s+(.+?)\s*$/ui', $destinationText);
        $choiceText = self::countryChoiceText($destinationText);
        if ($choiceText === null) return []; // question/exclusion/alternative: no state mutation
        if ($resort !== null) {
            // The name is a hint, not a catalog ID. Do not revive the source
            // hotel or overwrite another turn that has already chosen a country.
            if (!empty($current['country'])) return [];
            $country = self::findCountryByName($resort['country']);
            if ((int)($country['UF_CID'] ?? 0) <= 0) return [];
        }
        $mentioned = $resort === null && $choiceText !== '' ? self::findCountryInText($choiceText) : null;
        if ($mentioned && $country && !$explicitReplacement && !self::isExplicitCountryChoice($choiceText, $mentioned)) return [];
        if ($mentioned) {
            $country = $mentioned;
            $destinationText = $choiceText;
        }

        $countryId = $country ? (int)$country['UF_CID'] : 0;
        if ($resort !== null) {
            // A specific island must not silently widen to the country or
            // narrow to one of several similarly named subregions.
            $region = self::findIsland($destinationText, $countryId);
            if (!$region) return [];
        } else {
            $region = $destinationText !== '' ? self::findRegionInText($destinationText, $countryId) : null;
        }
        if ($region && !$countryId) {
            $country = self::findCountryById((int)$region['UF_CID']);
            $countryId = $country ? (int)$country['UF_CID'] : (int)$region['UF_CID'];
        }

        $regionId = $region ? (int)$region['UF_TID'] : 0;

        // РФ и Абхазию подбираем как обычные направления, но справочник отелей HL6
        // для них намеренно не используем: названия дают слишком много ложных совпадений.
        $skipHotels = self::isHotelResolutionDisabledCountry($country);
        $hotelResult = ($resort !== null || $skipHotels || $destinationText === '')
            ? ['hotel'=>null,'ambiguous'=>false,'matches'=>0]
            : self::findHotelInText($destinationText, $countryId, $regionId);
        $hotel = $hotelResult['hotel'] ?? null;
        if ($hotel) {
            $countryId = (int)$hotel['UF_CID'];
            if (!$country || (int)$country['UF_CID'] !== $countryId) $country = self::findCountryById($countryId);
            $hotelRegionId = (int)$hotel['UF_TID'];
            if ($hotelRegionId > 0 && (!$region || (int)$region['UF_TID'] !== $hotelRegionId)) {
                $region = self::findRegionByTid($hotelRegionId);
                $regionId = $region ? (int)$region['UF_TID'] : $hotelRegionId;
            }
        }

        if ($country) {
            $resolvedCountry = (string)$country['UF_NAME'];
            if (empty($current['country']) || self::norm($current['country']) !== self::norm($resolvedCountry)) {
                $applied = NeedApplicationService::applyParameters($chatId, ['country' => $resolvedCountry]);
                $readback = MaxSearchApi::getAiSearchContext($chatId);
                if (empty($applied['country'])
                    || self::norm($readback['country'] ?? '') !== self::norm($resolvedCountry)) {
                    return []; // do not publish destination metadata for an unconfirmed write
                }
            }
        }

        $data = [
            'country_id' => $country ? (int)$country['UF_CID'] : 0,
            'country' => $country ? (string)$country['UF_NAME'] : '',
            'region_id' => $region ? (int)$region['UF_TID'] : 0,
            'region' => $region ? (string)$region['UF_NAME'] : '',
            'hotel_id' => $hotel ? (int)$hotel['UF_HID'] : 0,
            'hotel' => $hotel ? (string)$hotel['UF_NAME'] : '',
            'hotel_ambiguous' => !empty($hotelResult['ambiguous']),
            'hotel_matches' => (int)($hotelResult['matches'] ?? 0),
            'hotel_resolution_skipped' => $skipHotels,
            'source_text' => $text,
            'updated_at' => date('c'),
        ];

        $countryChanged = !empty($data['country_id']) && !empty($old['country_id'])
            && (int)$data['country_id'] !== (int)$old['country_id'];
        if (!$countryChanged && !empty($data['country']) && !empty($current['country'])) {
            $countryChanged = self::norm($data['country']) !== self::norm($current['country']);
        }
        $regionChanged = !empty($data['region_id']) && !empty($old['region_id'])
            && (int)$data['region_id'] !== (int)$old['region_id'];

        if (empty($data['country_id']) && !empty($old['country_id'])) {
            $data['country_id'] = (int)$old['country_id'];
            $data['country'] = (string)($old['country'] ?? '');
            $skipHotels = self::isHotelResolutionDisabledCountryName($data['country']);
            $data['hotel_resolution_skipped'] = $skipHotels;
        }
        if (empty($data['region_id']) && !empty($old['region_id']) && !$countryChanged) {
            $data['region_id'] = (int)$old['region_id'];
            $data['region'] = (string)($old['region'] ?? '');
        }
        // Для РФ/Абхазии старый hotel_id тоже не переносим: отель в этих направлениях
        // вообще не является частью нашей логики подбора.
        if (!$skipHotels && empty($data['hotel_id']) && !empty($old['hotel_id']) && !$countryChanged && !$regionChanged) {
            $data['hotel_id'] = (int)$old['hotel_id'];
            $data['hotel'] = (string)($old['hotel'] ?? '');
        }

        self::applyCanonicalDestinationPreferences(
            $chatId,
            $data,
            $text,
            is_array($current) ? $current : [],
            $countryChanged,
            $regionChanged
        );

        if ($data['country_id'] || $data['region_id'] || $data['hotel_id'] || $data['hotel_ambiguous']) {
            self::store($chatId,$data);
            // A country alone does not confirm the requested island.
            if ($resort !== null && self::getStored($chatId) !== $data) return [];
            MaxSearchApi::funnelLog($chatId,'destination_resolved',$data);
        }
        return $data;
    }

    /** Remove the declined post hotel only; country, resort and a different explicit hotel survive. */
    public static function clearRejectedHotel($chatId, string $hotelName): void
    {
        $place = self::getStored($chatId);
        if (!is_string($place['hotel'] ?? null) || trim($place['hotel']) === '') return;
        // Post headings omit the star suffix that can still be in the catalog.
        $storedName = preg_replace('/\s*[1-5]\s*[★⭐*]\s*\z/u', '', $place['hotel']);
        if (self::norm($storedName) !== self::norm($hotelName)) return;
        $place['hotel'] = '';
        $place['hotel_id'] = 0;
        $place['hotel_matches'] = 0;
        $place['hotel_ambiguous'] = false;
        self::store($chatId, $place);
    }

    public static function getStored($chatId) { $f=self::storeFile($chatId); if(!is_file($f)) return []; $d=json_decode((string)@file_get_contents($f),true); return is_array($d)?$d:[]; }
    public static function clear($chatId) { $f=self::storeFile($chatId); if(is_file($f)) @unlink($f); }
    private static function store($chatId,array $data) { @file_put_contents(self::storeFile($chatId),json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),LOCK_EX); }
    private static function storeFile($chatId) { $d=dirname(__DIR__).'/ai_destination'; if(!is_dir($d)) @mkdir($d,0755,true); return $d.'/'.preg_replace('/[^0-9\-]/','',(string)$chatId).'.json'; }

    private static function applyCanonicalDestinationPreferences($chatId, array $data, string $text, array $current, bool $countryChanged, bool $regionChanged): void
    {
        $changes = self::destinationPreferenceChanges($data, $text, $current, $countryChanged, $regionChanged);
        if ($changes === []) return;
        $confidence = [];
        foreach (array_keys($changes) as $key) $confidence[$key] = 1.0;
        NeedApplicationService::applyExtractedPreferences($chatId, $changes, $confidence);
    }

    /**
     * Translate only explicit destination constraints into the existing canonical
     * preference metadata. The resolver-owned labels are deliberately narrow:
     * corrections can replace them without touching free-form tourist wishes.
     */
    private static function destinationPreferenceChanges(array $data, string $text, array $current, bool $countryChanged, bool $regionChanged): array
    {
        $preferences = array_values((array)($current['preferences'] ?? []));
        $negative = array_values((array)($current['negative_preferences'] ?? []));
        $addPositive = [];
        $addNegative = [];
        $removePositive = [];
        $removeNegative = [];

        $removeFamily = static function (string $family) use ($preferences, $negative, &$removePositive, &$removeNegative): void {
            foreach ($preferences as $item) {
                if (DestinationResolver::destinationPreferenceFamily((string)$item) === $family) $removePositive[] = (string)$item;
            }
            foreach ($negative as $item) {
                if (DestinationResolver::destinationPreferenceFamily((string)$item) === $family) $removeNegative[] = (string)$item;
            }
        };

        if ($countryChanged) {
            $removeFamily('region');
            $removeFamily('hotel');
        } elseif ($regionChanged) {
            $removeFamily('region');
            $removeFamily('hotel');
        }

        if (self::isHotelPreferenceReset($text)) $removeFamily('hotel');
        if (self::isRegionPreferenceReset($text)) {
            $removeFamily('region');
            $removeFamily('hotel');
        }

        $hotel = trim((string)($data['hotel'] ?? ''));
        if ($hotel !== '' && empty($data['hotel_ambiguous'])) {
            $kind = self::hotelConditionKind($text, $hotel);
            if ($kind !== null) {
                $removeFamily('hotel');
                $label = self::hotelPreferenceLabel($hotel, $kind);
                if ($kind === 'negative') $addNegative[] = $label;
                else $addPositive[] = $label;
            }
        }

        $region = trim((string)($data['region'] ?? ''));
        if ($region !== '') {
            $kind = self::regionConditionKind($text, $region);
            if ($kind !== null) {
                $removeFamily('region');
                $label = self::regionPreferenceLabel($region, $kind);
                if ($kind === 'negative') $addNegative[] = $label;
                else $addPositive[] = $label;
            }
        }

        $out = [];
        $addPositive = array_values(array_unique($addPositive));
        $addNegative = array_values(array_unique($addNegative));
        $removePositive = array_values(array_unique($removePositive));
        $removeNegative = array_values(array_unique($removeNegative));
        if ($addPositive !== []) $out['preferences'] = $addPositive;
        if ($addNegative !== []) $out['negative_preferences'] = $addNegative;
        if ($removePositive !== []) $out['preferences_remove'] = $removePositive;
        if ($removeNegative !== []) $out['negative_preferences_remove'] = $removeNegative;
        return $out;
    }

    private static function destinationPreferenceFamily(string $item): ?string
    {
        foreach (['Отель: ', 'Обязательно — отель: ', 'Исключить отель: '] as $prefix) {
            if (strncmp($item, $prefix, strlen($prefix)) === 0) return 'hotel';
        }
        foreach (['Курорт/район: ', 'Обязательно — курорт/район: ', 'Исключить курорт/район: '] as $prefix) {
            if (strncmp($item, $prefix, strlen($prefix)) === 0) return 'region';
        }
        return null;
    }

    private static function hotelPreferenceLabel(string $hotel, string $kind): string
    {
        if ($kind === 'hard') return 'Обязательно — отель: ' . $hotel;
        if ($kind === 'negative') return 'Исключить отель: ' . $hotel;
        return 'Отель: ' . $hotel;
    }

    private static function regionPreferenceLabel(string $region, string $kind): string
    {
        if ($kind === 'hard') return 'Обязательно — курорт/район: ' . $region;
        if ($kind === 'negative') return 'Исключить курорт/район: ' . $region;
        return 'Курорт/район: ' . $region;
    }

    private static function hotelConditionKind(string $text, string $hotel): ?string
    {
        if (self::isHotelPreferenceReset($text)) return null;
        $norm = self::norm($text);
        if (!self::containsName($norm, self::norm($hotel))) return null;
        if (self::hasNegativeConditionIntent($norm)) return 'negative';

        $exact = $norm === self::norm($hotel);
        $positive = self::hasPositiveConditionIntent($norm);
        $hotelNoun = (bool)preg_match('/(?:^|\s)(?:отел[ьяеемю]*|гостиниц[а-я]*|hotel|resort)(?:\s|$)/ui', $norm);
        if (!$exact && !$positive && !($hotelNoun && strpos($text, '?') === false)) return null;
        return self::hasHardConditionIntent($norm) ? 'hard' : 'positive';
    }

    private static function regionConditionKind(string $text, string $region): ?string
    {
        if (self::isRegionPreferenceReset($text)) return null;
        $norm = self::norm($text);
        if (!self::containsName($norm, self::norm($region))) return null;
        if (self::hasNegativeConditionIntent($norm)) return 'negative';

        $exact = $norm === self::norm($region);
        $positive = self::hasPositiveConditionIntent($norm);
        $regionNoun = (bool)preg_match('/(?:^|\s)(?:курорт[а-я]*|район[а-я]*|регион[а-я]*)(?:\s|$)/ui', $norm);
        $hard = self::hasHardConditionIntent($norm);
        if (!$exact && !$positive && !$hard && !($regionNoun && strpos($text, '?') === false)) return null;
        return $hard ? 'hard' : 'positive';
    }

    private static function hasPositiveConditionIntent(string $norm): bool
    {
        return (bool)preg_match('/(?:^|\s)(?:хочу|хотим|нужен|нужна|нужно|давайте|выбираю|выбираем|предпочитаю|предпочитаем|интересует|рассматриваю|рассматриваем|ищу|ищем)(?:\s|$)/u', $norm);
    }

    private static function hasNegativeConditionIntent(string $norm): bool
    {
        return (bool)preg_match('/(?:^|\s)(?:не\s+хочу|не\s+хотим|не\s+нужен|не\s+нужна|не\s+нужно|не\s+подходит|исключить|исключаем|исключите|только\s+не)(?:\s|$)/u', $norm);
    }

    private static function hasHardConditionIntent(string $norm): bool
    {
        return (bool)preg_match('/(?:^|\s)(?:только|обязательно|именно)(?:\s|$)/u', $norm);
    }

    private static function isHotelPreferenceReset(string $text): bool
    {
        $norm = self::norm($text);
        return (bool)preg_match('/(?:(?:отел[ьяеемю]*|гостиниц[а-я]*|hotel)\s+(?:уже\s+)?(?:не\s*важ[а-я]*|неваж[а-я]*|любой[а-я]*|без\s+разниц[а-я]*)|(?:любой[а-я]*|без\s+разниц[а-я]*)\s+(?:отел[ьяеемю]*|гостиниц[а-я]*|hotel))/u', $norm);
    }

    private static function isRegionPreferenceReset(string $text): bool
    {
        $norm = self::norm($text);
        return (bool)preg_match('/(?:(?:курорт[а-я]*|район[а-я]*|регион[а-я]*)\s+(?:уже\s+)?(?:не\s*важ[а-я]*|неваж[а-я]*|любой[а-я]*|без\s+разниц[а-я]*)|(?:любой[а-я]*|без\s+разниц[а-я]*)\s+(?:курорт[а-я]*|район[а-я]*|регион[а-я]*))/u', $norm);
    }

    private static function isHotelResolutionDisabledCountry($country)
    {
        return is_array($country) && self::isHotelResolutionDisabledCountryName((string)($country['UF_NAME'] ?? ''));
    }
    private static function isHotelResolutionDisabledCountryName($name)
    {
        $name=self::norm($name);
        return in_array($name,['россия','абхазия'],true);
    }

    /**
     * Возвращает только часть сообщения, описывающую destination.
     * «из Питера в Китай» -> «Китай»;
     * «с вылетом из Москвы» / «туры из Калининграда» -> пустая строка.
     */
    private static function destinationPart($text)
    {
        $text = trim((string)$text);
        if ($text === '') return '';

        if (preg_match('/(?:^|\s)из\s+.+?\s+в\s+(.+)$/ui', $text, $m)) {
            $part = trim((string)($m[1] ?? ''));
            if ($part !== '') return $part;
        }

        if (preg_match('/(?:с\s+)?вылет(?:ом)?\s+из\s+[\p{L}\-]+(?:\s+[\p{L}\-]+)*/ui', $text)) {
            return '';
        }
        if (preg_match('/(?:^|\s)туры?\s+из\s+[\p{L}\-]+(?:\s+[\p{L}\-]+)*/ui', $text)) {
            return '';
        }
        if (preg_match('/(?:^|\s)из\s+[\p{L}\-]+(?:\s+[\p{L}\-]+)*\s*$/ui', $text)) {
            return '';
        }

        return $text;
    }

    /** null means no selection intent; an ordinary unrelated statement is empty. */
    private static function countryChoiceText(string $text): ?string
    {
        if (preg_match('/^\s*не\s+.+?\s*,?\s+а\s+(.+?)\s*$/ui', $text, $correction)) {
            $text = trim($correction[1]);
        }
        if (preg_match('/[?？]|(?:^|[^\p{L}])(?:не|нет|или|ли|если|например|возможно|сравни[а-яё]*|почему|узнать|расскажите|были|раньше)(?!\p{L})/ui', $text)) return null;
        return $text;
    }

    private static function isExplicitCountryChoice(string $text, array $country): bool
    {
        $bare = preg_replace('/^(?:в|во|на)\s+/ui', '', trim($text));
        if (count(self::tokens($bare)) === count(self::tokens((string)$country['UF_NAME']))
            && self::containsName(self::norm($bare), self::norm($country['UF_NAME']))) return true;
        return (bool)preg_match('/(?:^|\s)(?:хочу|хотим|нужен|нужна|нужно|едем|летим|поедем|полетим|давайте|меняем|замените|выбираем|направление|страна)(?=\s|:|,)/ui', $text);
    }

    private static function findCountryInText($text)
    {
        $matches = [];
        $norm = self::norm($text);
        foreach (self::allRows(self::$countryHL, ['UF_CID','UF_NAME']) as $row) {
            $name = self::norm($row['UF_NAME'] ?? '');
            if ($name !== '' && self::containsName($norm, $name)) $matches[(int)$row['UF_CID']] = $row;
        }
        return count($matches) === 1 ? reset($matches) : null;
    }
    private static function findCountryByName($name) { $r=self::query(self::$countryHL,['=UF_NAME'=>trim((string)$name)],['UF_CID','UF_NAME'],1); return $r[0]??null; }
    private static function findCountryById($cid) { if((int)$cid<=0)return null;$r=self::query(self::$countryHL,['=UF_CID'=>(int)$cid],['UF_CID','UF_NAME'],1);return $r[0]??null; }
    private static function findRegionByTid($tid) { if((int)$tid<=0)return null;$r=self::query(self::$regionHL,['=UF_TID'=>(int)$tid],['UF_TID','UF_CID','UF_NAME','UF_PARENT_TID'],1);return $r[0]??null; }

    private static function findIsland(string $name, int $countryId): ?array
    {
        $rows = self::query(self::$regionHL, ['=UF_CID'=>$countryId, '%UF_NAME'=>$name],
            ['UF_TID','UF_CID','UF_NAME','UF_PARENT_TID'], 30);
        if (count($rows) >= 30) return null;
        $target = self::norm($name);
        $matches = [];
        foreach ($rows as $row) {
            $label = preg_replace('/^(?:о|остров) | (?:о|остров)$/u', '', self::norm($row['UF_NAME'] ?? ''));
            if ((int)($row['UF_CID'] ?? 0) === $countryId && (int)($row['UF_TID'] ?? 0) > 0
                && $label === $target) $matches[(int)$row['UF_TID']] = $row;
        }
        return count($matches) === 1 ? reset($matches) : null;
    }

    private static function findRegionInText($text,$countryId=0)
    {
        $tokens=self::tokens($text); $candidates=[];
        foreach($tokens as $token){
            $len=mb_strlen($token,'UTF-8'); if($len<4)continue;
            $prefixLen = $len <= 5 ? $len : $len-1;
            $prefix=mb_substr($token,0,$prefixLen,'UTF-8');
            $filter=['%UF_NAME'=>$prefix]; if($countryId>0)$filter['=UF_CID']=$countryId;
            foreach(self::query(self::$regionHL,$filter,['UF_TID','UF_CID','UF_NAME','UF_PARENT_TID'],30) as $row)$candidates[(int)$row['UF_TID']]=$row;
        }
        $best=null;$bestScore=0;
        foreach($candidates as $row){$score=self::regionNameScore((string)$row['UF_NAME'],$text);if($score>$bestScore){$best=$row;$bestScore=$score;}}
        return $bestScore>=8?$best:null;
    }

    private static function regionNameScore($name,$text)
    {
        $nameTokens=self::tokens($name);$textTokens=self::tokens($text);$best=0;
        foreach($nameTokens as $nt){foreach($textTokens as $tt){
            if($nt===$tt)$best=max($best,100+mb_strlen($nt,'UTF-8'));
            else {$nl=mb_strlen($nt,'UTF-8');$tl=mb_strlen($tt,'UTF-8');if($nl>=6&&$tl>=6){$prefix=min($nl,$tl)-1;if($prefix>=5&&mb_substr($nt,0,$prefix,'UTF-8')===mb_substr($tt,0,$prefix,'UTF-8'))$best=max($best,10+$prefix);}}
        }}
        return $best;
    }

    private static function findHotelInText($text,$countryId=0,$regionId=0)
    {
        $tokens=self::tokens($text);
        $maxN=min(5,count($tokens));
        for($n=$maxN;$n>=2;$n--){
            for($i=0;$i+$n<=count($tokens);$i++){
                $term=trim(implode(' ',array_slice($tokens,$i,$n)));
                if(mb_strlen($term,'UTF-8')<5)continue;
                $filter=['%UF_NAME'=>$term];
                if($countryId>0)$filter['=UF_CID']=$countryId;
                if($regionId>0)$filter['=UF_TID']=$regionId;
                $rows=self::query(self::$hotelHL,$filter,['UF_HID','UF_NAME','UF_CID','UF_TID','UF_RATE'],30);
                foreach($rows as $row){
                    if(self::norm((string)$row['UF_NAME'])===self::norm($term)) return ['hotel'=>$row,'ambiguous'=>false,'matches'=>1];
                }
            }
        }
        if (!self::hasHotelIntent($text)) return ['hotel'=>null,'ambiguous'=>false,'matches'=>0];
        $terms=[];
        for($n=$maxN;$n>=1;$n--)for($i=0;$i+$n<=count($tokens);$i++){ $term=trim(implode(' ',array_slice($tokens,$i,$n)));if(mb_strlen($term,'UTF-8')>=4)$terms[$term]=true; }
        $candidates=[];
        foreach(array_keys($terms) as $term){$filter=['%UF_NAME'=>$term];if($countryId>0)$filter['=UF_CID']=$countryId;if($regionId>0)$filter['=UF_TID']=$regionId;foreach(self::query(self::$hotelHL,$filter,['UF_HID','UF_NAME','UF_CID','UF_TID','UF_RATE'],20) as $row)$candidates[(int)$row['UF_HID']]=$row;}
        if(empty($candidates))return ['hotel'=>null,'ambiguous'=>false,'matches'=>0];
        $scored=[];foreach($candidates as $row){$score=self::nameScore((string)$row['UF_NAME'],$text);if($regionId>0&&(int)$row['UF_TID']===$regionId)$score+=5;if($countryId>0&&(int)$row['UF_CID']===$countryId)$score+=2;if($score>0)$scored[]=['score'=>$score,'row'=>$row];}
        usort($scored,static function($a,$b){return $b['score']<=>$a['score'];});if(empty($scored))return ['hotel'=>null,'ambiguous'=>false,'matches'=>0];
        $top=$scored[0];$sameTop=array_values(array_filter($scored,static function($x)use($top){return $x['score']===$top['score'];}));
        $meaningful=array_values(array_filter($tokens,static function($t){return mb_strlen($t,'UTF-8')>=4;}));
        $ambiguous=count($sameTop)>1||(count($meaningful)<=1&&count($scored)>1&&$regionId<=0);
        return ['hotel'=>$ambiguous?null:$top['row'],'ambiguous'=>$ambiguous,'matches'=>count($scored)];
    }

    private static function hasHotelIntent($text)
    {
        $norm = self::norm($text);
        return (bool)preg_match('/(?:^|\s)(?:отел(?:ь|я|е|ем|ю)?|гостиниц[а-я]*|hotel|resort)(?:\s|$)/ui', $norm);
    }

    private static function nameScore($name,$text){$a=self::tokens($name);$b=self::tokens($text);if(!$a||!$b)return 0;$score=0;foreach($a as $nt){if(mb_strlen($nt,'UTF-8')<3)continue;foreach($b as $tt){if(mb_strlen($tt,'UTF-8')<3)continue;$len=min(mb_strlen($nt,'UTF-8'),mb_strlen($tt,'UTF-8'));$prefix=min(5,max(3,$len-1));if(mb_substr($nt,0,$prefix,'UTF-8')===mb_substr($tt,0,$prefix,'UTF-8')){$score+=$prefix;break;}}}return $score;}
    private static function containsName($normText,$normName){if(strpos($normText,$normName)!==false)return true;return self::nameScore($normName,$normText)>=4;}
    private static function tokens($text){$norm=self::norm($text);$parts=preg_split('/\s+/u',$norm,-1,PREG_SPLIT_NO_EMPTY);$stop=['хочу','хотим','нужен','нужна','нужно','отель','гостиница','тур','путевка','путёвка','поехать','ехать','лететь','вылет','на','в','из','и','или','для','с','со','около','район','курорт'];return array_values(array_filter((array)$parts,static function($p)use($stop){return !in_array($p,$stop,true)&&mb_strlen($p,'UTF-8')>=2;}));}
    private static function norm($text){$s=function_exists('mb_strtolower')?mb_strtolower((string)$text,'UTF-8'):strtolower((string)$text);$s=str_replace('ё','е',$s);$s=preg_replace('/[^a-zа-я0-9]+/ui',' ',$s);return trim(preg_replace('/\s+/u',' ',$s));}
    private static function allRows($hlId,array $select){return self::query($hlId,[],$select,500);}
    private static function query($hlId,array $filter,array $select,$limit=20){try{return DestinationCatalogRepository::query((int)$hlId,$filter,$select,(int)$limit);}catch(\Throwable $e){@file_put_contents(dirname(__DIR__).'/destination_errors.log',date('d.m.Y H:i:s').'--- '.$e->getMessage().PHP_EOL,FILE_APPEND|LOCK_EX);return [];}}
}
