<?php

require_once __DIR__ . '/DestinationCatalogRepository.php';
require_once __DIR__ . '/DestinationHintService.php';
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

    /** Recognition for a clarification only. Never reduce two alternatives to one search value. */
    public static function isDestinationPair(string $text): bool
    {
        if (strlen($text) > 256) return false;
        $parts = preg_split('/\h+(?:или|либо)\h+/iu', rtrim(trim($text), '.!'), 3);
        if ($parts && count($parts) === 1) return self::isCountryList($parts[0]);
        if (!$parts || count($parts) !== 2) return false;
        $countries = null;
        $names = [];
        foreach ($parts as $part) {
            if (!preg_match('/\A[а-яёa-z]+(?:[-\h][а-яёa-z]+){0,3}\z/iuD', $part)) return false;
            $resort = self::resortAnswer($part);
            $names[] = str_replace(' ', '', self::norm($resort['region'] ?? $part));
            // The free-text hint can match a single word inside a longer clause.
            if ($resort !== null || DestinationHintService::isStandaloneCompoundResort($part)
                || self::standaloneResortCountry($part) !== '') continue;
            $countries ??= self::countryNames();
            if (!in_array(self::norm($part), $countries, true)) return false;
        }
        return $names[0] !== $names[1];
    }

    /** A complete list, not a request about the places or a single country plus its resort. */
    public static function isDestinationList(string $text): bool
    {
        if (strlen($text) > 320 || !preg_match('//u', $text)) return false;
        $list = preg_replace('~\A(?:(?:я|мы)\h+)?(?:рассмотр(?:ю|им)|рассматрива(?:ю|ем))(?:\h*:\h*|\h+)~iu',
            '', trim($text), 1, $intro);
        $items = preg_split('~\h*[,;/]\h*(?:(?:и|или|либо)\h+)?|\h+(?:и|или|либо)\h+~iu', rtrim($list, '.!'), 9);
        // Bare pairs have their own clarification. An explicit list may also contain just two choices.
        if (!$items || count($items) > 8 || count($items) < ($intro ? 2 : 3)) return false;
        foreach ($items as $item) {
            if (!preg_match('~\A[а-яёa-z]+(?:[-\h][а-яёa-z]+){0,3}\z~iuD', $item)) return false;
        }

        $places = [];
        foreach (self::countryNames() as $country) {
            $places[$country] = $country;
            $places[preg_replace(['/я\z/u','/а\z/u'], ['ю','у'], $country)] = $country;
        }
        // These labels are for detecting alternatives only, never for seeding a search.
        $places += ['гоа'=>'индия', 'бали'=>'индонезия'];
        $seen = [];
        foreach ($items as $item) {
            $place = $places[self::norm($item)] ?? self::norm(self::standaloneResortCountry($item));
            if ($place === '') return false;
            $seen[$place] = true;
        }
        return count($seen) > 1;
    }

    private static function countryNames(): array
    {
        return array_map([self::class,'norm'], array_column(self::allRows(self::$countryHL, ['UF_CID','UF_NAME']), 'UF_NAME'));
    }

    /** Without an explicit "or", a resort next to its country can describe a single trip. */
    private static function isCountryList(string $text): bool
    {
        if (!preg_match('~\A[а-яёa-z]+(?:[-\s,;/]+[а-яёa-z]+){1,7}\z~iu', $text)) return false;
        $countries = self::countryNames();
        $answer = self::norm($text);
        if (in_array($answer, $countries, true)) return false;
        foreach ($countries as $first) {
            if ($first === '' || !str_starts_with($answer, $first.' ')) continue;
            $second = preg_replace('/\Aи /u', '', substr($answer, strlen($first)+1));
            if ($second !== $first && in_array($second, $countries, true)) return true;
        }
        return false;
    }

    /** A scalar answer already resolved by the catalog in this turn. */
    public static function matchesStoredPlace($chatId, string $text, string $country): bool
    {
        $place = self::getStored($chatId);
        if (($place['source_text'] ?? '') !== $text || ($place['country'] ?? '') !== $country
            || preg_match('/\A[\p{L}-]+[.!]?\z/u', $text) !== 1) return false;
        return in_array(self::norm($text), [self::norm($country), self::norm($place['region'] ?? '')], true);
    }

    /** Only a complete resort name can support a display preference. */
    public static function standaloneResortCountry(string $name): string
    {
        if (preg_match('/\Aхайнань?\z/iuD', $name)) return 'Китай';
        if (preg_match('/\Aстамбул\z/iuD', $name)) return 'Турция';
        if (strlen($name) > 128 || (!preg_match('/\A\p{L}+\z/u', $name)
            && !DestinationHintService::isStandaloneCompoundResort($name))) return '';
        return DestinationHintService::countryFromText($name);
    }

    /** A whole answer can include the matching country, in either order. Never mine a longer request for a filter. */
    public static function requestedResort(string $text): ?array
    {
        if (strlen($text) > 192) return null;
        $text = rtrim(trim($text), '.!');
        $text = preg_replace('/\A(?:в\h+)?турци[ию](?=[,\h])/iu', 'Турция', $text);
        $parts = [[$text, '']];
        if (preg_match('/\A(\p{L}+)(?:\h*[,.]\h*|\h+)(.+)\z/uD', $text, $m)) $parts[] = [$m[2], $m[1]];
        if (preg_match('/\A(.+?)(?:\h*[,.]\h*|\h+)(\p{L}+)\z/uD', $text, $m)) $parts[] = [$m[1], $m[2]];
        foreach ($parts as [$name, $qualifier]) {
            if (preg_match('/\A(?:на\h+)?(?:остров\h+|о\.\h*)?хайнань?\z/iuD', $name)) $name = 'Хайнань';
            if (preg_match('/\A(?:в\h+)?стамбуле?\z/iuD', $name)) $name = 'Стамбул';
            $country = self::standaloneResortCountry($name);
            if ($country !== '' && ($qualifier === '' || self::norm($qualifier) === self::norm($country))) {
                return ['name'=>$name, 'country'=>$country];
            }
        }
        return null;
    }

    /** A destination clause at the start of a trip, followed by labelled trip facts.
     * The caller has removed only a verified departure. Never promote a place mentioned in passing. */
    public static function tripResort(string $text): ?array
    {
        $text = trim($text);
        if (strlen($text) > 1024 || self::countryChoiceText($text) === null) return null;
        $parts = preg_split('~[,\s]+(?=(?:на\s+|с\s+)?\d|(?:вдво[её]м|двое|трое|без детей|завтраки?|вылет)\b)~iu', $text, 2);
        if (!$parts || count($parts) !== 2) return null;
        $head = preg_replace('~\A(?:(?:хочу|хотим|нужен|нужна|едем|летим)\s+)?(?:(?:тур|пут[её]вка|отдых)\s+)?(?:в\s+)?~iu', '', $parts[0]);
        $answer = self::requestedResort($head);
        if (!$answer) return null;
        // Check the entire suffix, not just its first number. The collectors
        // still own interpretation (notably days vs nights and date windows).
        require_once __DIR__.'/DepartureCityResolver.php';
        return DepartureCityResolver::hasSupportedTripFacts($parts[1], destination:true) ? $answer : null;
    }

    /** Accept a first refinement of a confirmed country, without replacing an earlier selection. */
    public static function refineCountry($chatId, string $text): string
    {
        $answer = self::requestedResort($text);
        if (!$answer || ProjectConfig::projectId() !== 'anytour' || MaxSearchApi::getEditMode($chatId) !== '') return '';
        $country = MaxSearchApi::getAiSearchContext($chatId)['country'] ?? '';
        if ($country !== $answer['country'] || self::resortForCountry($chatId, $country) !== '') return '';
        self::resolveAndStore($chatId, $text, destinationAnswer:true);
        return self::resortForCountry($chatId, $country);
    }

    /** Only the customer's choice for this trip and country, never an inferred hotel region. */
    public static function summaryResort($chatId, int $countryId): string
    {
        return $countryId > 0 ? self::resortForCountry($chatId, $countryId) : '';
    }

    public static function resortForCountry($chatId, string|int $country): string
    {
        if (ProjectConfig::projectId() !== 'anytour') return '';
        $saved = self::getStored($chatId)['requested_resort'] ?? null;
        if (!is_array($saved) || empty($saved['start_id']) || !is_string($saved['name'] ?? null)) return '';
        if (is_int($country)) $country = (string)MaxSearchApi::getCountryByID($country);
        if ($country === '' || self::standaloneResortCountry($saved['name']) !== $country) return '';
        $start = ConversationStateRepository::contextMetadataSnapshot($chatId)['start_id'] ?? null;
        return $start === $saved['start_id'] ? $saved['name'] : '';
    }

    public static function forgetRequestedResort($chatId): void
    {
        if (ProjectConfig::projectId() !== 'anytour') return;
        $data = self::getStored($chatId);
        if (!isset($data['requested_resort'])) return;
        unset($data['requested_resort']);
        self::store($chatId, $data);
    }

    public static function reconcileWizardCountry($chatId, int $countryId): void
    {
        if (ProjectConfig::projectId() !== 'anytour' || !isset(self::getStored($chatId)['requested_resort'])) return;
        if (self::summaryResort($chatId, $countryId) === '') self::forgetRequestedResort($chatId);
    }

    /** A later return button must belong to this exact saved search, not just the same country. */
    public static function bindClaim($chatId, int $countryId, string $code): void
    {
        if ($code === '' || self::summaryResort($chatId, $countryId) === '') return;
        $place = self::getStored($chatId);
        if (!isset($place['requested_resort'])) return;
        $place['requested_resort']['claim_digest'] = hash('sha256', $code);
        self::store($chatId, $place);
    }

    public static function claimResort($chatId, array $claim): string
    {
        $code = $claim['UF_CODE'] ?? '';
        if (!is_string($code) || $code === '' || (string)($claim['UF_CHAT_ID'] ?? '') !== (string)$chatId) return '';
        $digest = self::getStored($chatId)['requested_resort']['claim_digest'] ?? null;
        if ($digest !== hash('sha256', $code)) return '';
        return self::summaryResort($chatId, (int)($claim['UF_COUNTRY'] ?? 0));
    }

    public static function resolveAndStore($chatId, $text, ?array $resort = null, bool $destinationAnswer = false, bool $collectTrip = false)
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
        if ($choiceText === null) {
            // An exclusion is not a new destination. Do not keep displaying a rejected preference.
            if (is_string($old['requested_resort']['name'] ?? null)
                && preg_match('/\Aне\h+(.+)\z/iu', $destinationText, $negative)
                && ($declined = self::requestedResort($negative[1])) !== null
                && self::norm($declined['name']) === self::norm($old['requested_resort']['name'])) {
                self::forgetRequestedResort($chatId);
            }
            return [];
        }
        if ($resort !== null) {
            // The name is a hint, not a catalog ID. Do not revive the source
            // hotel or overwrite another turn that has already chosen a country.
            if (!empty($current['country'])) return [];
            $country = self::findCountryByName($resort['country']);
            if ((int)($country['UF_CID'] ?? 0) <= 0) return [];
        }
        $trip = $collectTrip ? self::tripResort($text) : null;
        $answer = $trip ?? (($destinationAnswer || isset($old['requested_resort'])) ? self::requestedResort($text) : null);
        // A repeat on a later step neither selects a new resort nor discards the original choice.
        if (!$destinationAnswer && $answer && ($current['country'] ?? '') === $answer['country']) {
            $previous = self::resortForCountry($chatId, $answer['country']);
            if ($previous !== '') {
                if ($trip && self::norm($previous) === self::norm($trip['name'])) return ['trip_resort_confirmed'=>true];
                if (self::norm($previous) !== self::norm($answer['name'])) self::forgetRequestedResort($chatId);
                return [];
            }
        }
        $preference = $destinationAnswer ? $answer : $trip;
        if ($preference && !empty($current['country']) && $current['country'] !== $preference['country']) return [];
        $mentioned = $preference ? self::findCountryByName($preference['country'])
            : ($resort === null && $choiceText !== '' ? self::findCountryInText($choiceText) : null);
        if (!$preference && $mentioned && $country && !$explicitReplacement && !self::isExplicitCountryChoice($choiceText, $mentioned)) return [];
        if ($mentioned) {
            $country = $mentioned;
            $destinationText = $choiceText;
        }

        $countryId = $country ? (int)$country['UF_CID'] : 0;
        if ($resort !== null) {
            // A specific island must not silently widen to the country or
            // narrow to one of several similarly named subregions.
            $region = self::exactRegion($destinationText, $countryId);
            if (!$region) return [];
        } elseif ($preference) {
            $region = $countryId > 0 ? self::exactRegion($preference['name'], $countryId) : null;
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
        $hotelResult = ($resort !== null || $preference || $skipHotels || $destinationText === '')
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
        $regionChanged = !empty($data['region_id']) && !empty($old['region_id'])
            && (int)$data['region_id'] !== (int)$old['region_id'];

        if (!$preference && empty($data['country_id']) && !empty($old['country_id'])) {
            $data['country_id'] = (int)$old['country_id'];
            $data['country'] = (string)($old['country'] ?? '');
            $skipHotels = self::isHotelResolutionDisabledCountryName($data['country']);
            $data['hotel_resolution_skipped'] = $skipHotels;
        }
        if (!$preference && empty($data['region_id']) && !empty($old['region_id']) && !$countryChanged) {
            $data['region_id'] = (int)$old['region_id'];
            $data['region'] = (string)($old['region'] ?? '');
        }
        // Для РФ/Абхазии старый hotel_id тоже не переносим: отель в этих направлениях
        // вообще не является частью нашей логики подбора.
        if (!$preference && !$skipHotels && empty($data['hotel_id']) && !empty($old['hotel_id']) && !$countryChanged && !$regionChanged) {
            $data['hotel_id'] = (int)$old['hotel_id'];
            $data['hotel'] = (string)($old['hotel'] ?? '');
        }

        $requested = null;
        if ($preference) {
            $start = ConversationStateRepository::contextMetadataSnapshot($chatId)['start_id'] ?? null;
            if ($start) $requested = ['start_id'=>$start, 'name'=>$preference['name']];
        } elseif (!$destinationAnswer && isset($old['requested_resort']) && !$countryChanged && !$regionChanged && !$mentioned && !$region && !$hotel
            && $answer === null) {
            $requested = $old['requested_resort'];
        }
        $display = $requested ? ['requested_resort'=>$requested] : [];
        if ($data['country_id'] || $data['region_id'] || $data['hotel_id'] || $data['hotel_ambiguous']) {
            self::store($chatId,$data + $display);
            // A country alone does not confirm the requested island.
            if ($resort !== null && self::getStored($chatId) !== $data) return [];
            MaxSearchApi::funnelLog($chatId,'destination_resolved',$data);
        } elseif ($display || isset($old['requested_resort'])) {
            // The country can be applied later in this turn by the parameter collector.
            self::store($chatId,$display);
        }
        if ($collectTrip && $preference && $requested
            && self::resortForCountry($chatId, $preference['country']) === $preference['name']) {
            $data['trip_resort_confirmed'] = true;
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
    private static function store($chatId,array $data) {
        $file = self::storeFile($chatId);
        if (!is_dir(dirname($file))) @mkdir(dirname($file),0755,true);
        @file_put_contents($file,json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),LOCK_EX);
    }
    private static function storeFile($chatId) { return dirname(__DIR__).'/ai_destination/'.preg_replace('/[^0-9\-]/','',(string)$chatId).'.json'; }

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

    private static function exactRegion(string $name, int $countryId): ?array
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
