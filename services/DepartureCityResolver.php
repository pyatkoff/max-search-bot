<?php

require_once __DIR__ . '/TravelDirectoryRepository.php';
require_once __DIR__ . '/TravelNames.php';
require_once __DIR__ . '/NeedApplicationService.php';
require_once __DIR__ . '/DepartureCityValueContract.php';

class DepartureCityResolver
{
    private static function directoryEntries(array $rows): Generator
    {
        foreach ($rows as $row) {
            $id = DepartureCityValueContract::fromDirectoryId($row['id'] ?? null);
            $canonical = trim((string)($row['name'] ?? ''));
            if ($id === null || (string)(int)$id !== $id || $canonical === '') continue;
            if ((int)$id === DepartureCityValueContract::NO_FLIGHT_ID && !preg_match('/^без перел[её]та$/ui', $canonical)) continue;
            $forms = array_unique(array_filter([$canonical, trim((string)($row['name_genitive'] ?? ''))]));
            yield [(int)$id, $canonical, $forms];
        }
    }

    // The existing application path normalizes some catalogue spellings to
    // fixed IDs. Refuse a stale mapping before any write, even on a retry.
    private static function matchesStorageId(array $departure): bool
    {
        if (TravelNames::catalogLabel($departure['city']) !== 'С.Петербург'
            && !TravelNames::isAlias($departure['matched'])) return true;
        $normalized = AiSearchContextService::normalizeParameters(
            ['city'=>$departure['city']], static fn()=>$departure['city_id'], static fn()=>null
        );
        return ($normalized['city'] ?? null) === $departure['city_id'];
    }

    public static function resolveAndStore($chatId, $text, bool $allowFieldAnswer = false)
    {
        $text = trim((string)$text);
        if ($text === '') return false;

        $hasDepartureMarker = (bool)preg_match('/(?:^|\s)(?:из|вылет(?:аем|ом|ать)?\s+с)\s+/ui', $text);
        if (!$hasDepartureMarker && (!$allowFieldAnswer || preg_match('/[?？]/u', $text))) return false;

        try {
            $departures = TravelDirectoryRepository::activeDepartures();
            $best = $hasDepartureMarker
                ? self::bestMatch($text, $departures)
                : self::bestFieldMatch($text, $departures);
            if (!$best && !$hasDepartureMarker) {
                $best = self::bestCompoundFieldMatch($text, $departures);
            }
            if (!$best || !self::matchesStorageId($best)) return false;

            $applied = NeedApplicationService::applyParameters($chatId, ['city' => $best['city']]);
            if (empty($applied['city'])) return false;

            // Only a confirmed scalar answer may consume the whole turn. A
            // compound answer retains its remaining trip facts for collection.
            if (!$hasDepartureMarker) {
                $readback = MaxSearchApi::getAiSearchContext($chatId);
                if (trim((string)($readback['city'] ?? '')) !== $best['city']) return false;
                $best['field_answer'] = !isset($best['remaining_text']);
            }

            MaxSearchApi::funnelLog($chatId, 'departure_city_resolved', [
                'city_id' => $best['city_id'],
                'city' => $best['city'],
                'matched' => $best['matched'],
                'source_text' => $text,
            ]);
            return $best;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Resolve a city when the wizard is already explicitly asking for departure. */
    public static function resolveFieldValue($text)
    {
        $text = trim((string)$text);
        if ($text === '') return false;

        try {
            $best = self::bestFieldMatch($text, TravelDirectoryRepository::activeDepartures());
            return $best && self::matchesStorageId($best) ? $best : false;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** A reply to a verified departure prompt. Never turn a preference into a search ID. */
    public static function flexibleAnswer(string $text): ?array
    {
        $text = trim($text);
        if ($text === '' || strlen($text) > 384 || preg_match('/[?？\r\n]/u', $text)) return null;
        if (preg_match('~\A(?:(?:мне|нам)\h+)?(?:без\h+разницы|вс[её]\h+равно|не\h*важно|не\h*принципиально'
            .'|любой(?:\h+город)?|из\h+любого(?:\h+города)?|нет\h+предпочтений)[.!…]*\z~iu', $text)) {
            return ['departure_alternatives'=>true, 'flexible_departure'=>true];
        }
        if (!preg_match('~\A[\p{L}\h.,;/-]+!?\z~u', $text)) return null;
        $parts = preg_split('~\h*[,;/]\h*|\h+(?:и|или|либо)\h+~iu', $text);
        if (!$parts || count($parts)<2 || count($parts)>6) return null;
        try {
            $rows = TravelDirectoryRepository::activeDepartures();
            $cities = [];
            foreach ($parts as $part) {
                $name = preg_replace('~\A(?:с\h+вылетом\h+из|вылет(?:ом)?\h+из|из)\h+~iu', '', trim($part));
                $match = self::bestFieldMatch($name, $rows);
                if (!$match || $match['city_id'] === DepartureCityValueContract::NO_FLIGHT_ID
                    || isset($cities[$match['city_id']])) return null;
                $cities[$match['city_id']] = $match['city'];
            }
            return ['departure_alternatives'=>true, 'departure_choices'=>array_values($cities)];
        } catch (Throwable $ignored) {
            return null;
        }
    }

    /** Read-only clarification candidates; alternatives never select a city. */
    public static function resolveFieldAlternatives($text): array
    {
        $text = trim((string)$text);
        if (!preg_match('/\s+(?:или|либо)\s+/ui', $text)
            || preg_match('/[?？\r\n]/u', $text)) return [];
        try {
            return self::bestFieldAlternatives($text, TravelDirectoryRepository::activeDepartures(), allowFragment: true);
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Syntax-only clue: an unresolved bare place-like answer is not consent
     * to the implicit Moscow departure. The caller must first check the
     * active departure directory and exclude recognized non-city trip facts.
     */
    public static function isUnresolvedCityLikeAnswer(string $text): bool
    {
        $text = trim($text);
        if ($text === '' || strlen($text) > 96 || preg_match('/[0-9?？\/@]/u', $text)) return false;
        $bare = preg_replace('/\A(?:с\s+вылетом\s+из|вылет(?:ом)?\s+из|из)\s+/ui', '', $text);
        if (TravelNames::field($bare) !== null) return true;
        if (preg_match('/\A(?:привет|здравствуйте|здрасьте|добрый\s+(?:день|вечер|утро)|не\s+знаю|пока\s+не\s+знаю|да|нет|хочу(?:\s+.*)?|надо(?:\s+.*)?|нужно(?:\s+.*)?|подберите(?:\s+.*)?|ищу(?:\s+.*)?|можно(?:\s+.*)?)\s*[.!]?\z/ui', $text)) return false;
        if (preg_match('/\A(?:январ[ья]|феврал[ья]|март[а]?|апрел[ья]|ма[йя]|июн[ья]|июл[ья]|август[а]?|сентябр[ья]|октябр[ья]|ноябр[ья]|декабр[ья])\s*[.!]?\z/ui', $text)) return false;
        return preg_match('/\A(?:(?:с\s+вылетом\s+из|вылет(?:ом)?\s+из|из)\s+)?[\p{L}][\p{L}-]*[.!]?\z/ui', $text) === 1
            || preg_match('/\A(?:с\s+вылетом\s+из|вылет(?:ом)?\s+из|из)\s+[\p{L}][\p{L}-]*(?:\s+[\p{L}][\p{L}-]*){1,2}[.!]?\z/ui', $text) === 1;
    }

    /** A fragment may prompt clarification, but is never itself a candidate. */
    public static function bestFieldAlternatives(string $text, array $rows, bool $allowFragment = false): array
    {
        if (preg_match('/[?？\r\n]/u', $text)) return [];
        $parts = preg_split('/\s+(?:или|либо)\s+/ui', trim($text));
        if (count($parts) !== 2) return [];
        $matches = [];
        foreach ($parts as $part) {
            $part = preg_replace('/\A(?:с\s+вылетом\s+из|вылет(?:ом)?\s+из|из)\s+/ui', '', trim($part));
            $match = self::bestFieldMatch($part, $rows);
            if (!$match && $allowFragment && self::isCityFragment(rtrim($part, '.,!'), $rows)) continue;
            if (!$match || isset($matches[$match['city_id']])) return [];
            $matches[$match['city_id']] = $match;
        }
        return array_values($matches);
    }

    /** Require at least three matching initial letters. Only the last letter may be mistyped. */
    private static function isCityFragment(string $part, array $rows): bool
    {
        if (!preg_match('/\A([а-яё]{3,11}?)[а-яё]?\z/ui', $part, $match)
            || TravelNames::field($part) !== null || !self::isUnresolvedCityLikeAnswer($part)) return false;
        foreach (self::directoryEntries($rows) as [, $city]) {
            if (preg_match('/\A'.$match[1].'\p{L}/ui', $city)) return true;
        }
        return false;
    }

    /** An airport can inform the model without becoming a city-only search. */
    public static function airportCity(array $lookup, array $rows)
    {
        if (($lookup['kind'] ?? '') !== 'airport' || !is_string($lookup['iata'] ?? null)) return false;
        $airport = TravelNames::field($lookup['iata']);
        if (count($airport['catalog_candidates'] ?? []) !== 1) return false;
        $city = self::activeCity($airport['catalog_candidates'][0], $rows);
        return $city ? $city + ['iata'=>$airport['iata']] : false;
    }

    /** Offer an explicit choice without broadening the customer's airport restriction. */
    public static function clarificationOptions(string $text): array
    {
        $fallback = ['unresolved_city'=>true];
        $hit = TravelNames::lookup($text, true);
        if (($hit['kind'] ?? '') === 'review' && count($hit['options'] ?? []) === 2) {
            return $fallback + ['city_choices'=>$hit['options']];
        }
        if (($hit['kind'] ?? '') !== 'airport') return $fallback;
        try {
            $city = self::airportCity($hit, TravelDirectoryRepository::activeDepartures());
            if ($city) return $fallback + ['airport_code'=>$city['iata'], 'airport_city'=>$city['city']];
        } catch (Throwable $ignored) { /* Leave an unavailable directory unresolved. */ }
        return $fallback + ['airport_code'=>$hit['iata']];
    }

    private static function activeCity(string $catalog, array $rows)
    {
        $matches = [];
        foreach (self::directoryEntries($rows) as [$id, $canonical]) {
            if (TravelNames::catalogLabel($canonical) === $catalog) {
                $matches[$id] = ['city'=>$canonical,'city_id'=>$id];
            }
        }
        return count($matches) === 1 ? reset($matches) : false;
    }

    public static function bestMatch(string $lowerText, array $rows)
    {
        $origin = TravelNames::origin($lowerText);
        if (!$origin) return false;
        if ($origin['kind'] === 'city') {
            $city = self::activeCity($origin['catalog'], $rows);
            return $city ? $city + ['matched'=>$origin['matched']] : false;
        }
        if ($origin['kind'] !== 'unlisted') return false;

        // A new directory entry can still be resolved without a dictionary update.
        $matches = [];
        foreach (self::directoryEntries($rows) as [$id, $canonical, $forms]) {
            foreach ($forms as $form) {
                if (preg_match('/^'.preg_quote($form, '/').'(?=$|[\s,.;!])/ui', $origin['text'])) {
                    $matches[$id] = ['city'=>$canonical,'city_id'=>$id,'matched'=>$form];
                }
            }
        }
        return count($matches) === 1 ? reset($matches) : false;
    }

    /**
     * Field-scoped matching is intentionally stricter than fuzzy search:
     * - exact canonical/genitive name ignoring case/punctuation;
     * - an abbreviated token may prefix the corresponding canonical token
     *   only when the whole city remains an unambiguous active-departure match.
     * This covers live input like "Мин. Воды" without guessing unrelated cities.
     */
    public static function bestFieldMatch(string $text, array $rows)
    {
        if (preg_match('/[?？\/@]/u', $text) !== 0) return false;
        $inputTokens = self::tokens($text);
        if (!$inputTokens) return false;

        $matches = [];
        $hint = TravelNames::field($text);
        if ($hint && $hint['kind'] !== 'city') return false;
        foreach (self::directoryEntries($rows) as [$depId, $canonical, $forms]) {
            if ($hint && TravelNames::catalogLabel($canonical) === $hint['catalog']) {
                $matches[$depId] = ['city'=>$canonical, 'city_id'=>$depId, 'matched'=>rtrim(trim($text), '.!,')];
            }
            foreach ($forms as $form) {
                $formTokens = self::tokens($form);
                if (count($formTokens) !== count($inputTokens)) continue;

                $ok = true;
                foreach ($inputTokens as $i => $inputToken) {
                    $formToken = $formTokens[$i];
                    if ($inputToken['value'] === $formToken['value']) continue;
                    if (!$inputToken['abbreviated'] || self::textLength($inputToken['value']) < 3 || strpos($formToken['value'], $inputToken['value']) !== 0) {
                        $ok = false;
                        break;
                    }
                }
                if (!$ok) continue;

                $matches[$depId] = ['city' => $canonical, 'city_id' => $depId, 'matched' => $form];
            }
        }

        if (count($matches) !== 1) return false;
        $match = reset($matches);
        if ($hint && TravelNames::catalogLabel($match['city']) !== $hint['catalog']) return false;
        return $match;
    }

    /**
     * A city answer may also contain explicit trip facts, but never an inferred
     * destination or an arbitrary request. Keep the scalar matcher unchanged
     * and require the entire remaining text to use supported fact syntax.
     * The caller must already be asking for the departure city.
     */
    public static function bestCompoundFieldMatch(string $text, array $rows)
    {
        $text = trim($text);
        if ($text === ''
            || preg_match('/[?？]|(?:^|[^\p{L}])(?:не|или|либо|ли|если|например|возможно|может|наверное|предположим|допустим)(?!\p{L})/ui', $text)
            || preg_match('/(?:^|\s)(?:с\s+вылетом\s+из|вылет(?:ом)?\s+из|из)\s+/ui', $text)) return false;

        // A one-token catalogue label may be written as «Санкт Петербург».
        $maxCityTokens = 2;
        foreach ($rows as $row) {
            $maxCityTokens = max($maxCityTokens,
                count(self::tokens((string)($row['name'] ?? ''))),
                count(self::tokens((string)($row['name_genitive'] ?? ''))));
        }
        $parts = preg_split('/[\s,;:]+/u', $text, -1, PREG_SPLIT_NO_EMPTY | PREG_SPLIT_OFFSET_CAPTURE);
        if (!$parts || count($parts) < 2) return false;

        $matches = [];
        $lastCityToken = min($maxCityTokens, count($parts) - 1);
        for ($i = 1; $i <= $lastCityToken; $i++) {
            $offset = $parts[$i][1];
            // The existing rich-text party parsers require a whitespace word
            // boundary. Unspaced punctuation stays on the ordinary route.
            if (!preg_match('/\s$/u', substr($text, 0, $offset))) continue;
            $cityText = trim(substr($text, 0, $offset));
            $remainingText = trim(substr($text, $offset));
            $best = self::bestFieldMatch($cityText, $rows);
            if (!$best || !self::hasSupportedTripFacts($remainingText)) continue;

            $best['remaining_text'] = $remainingText;
            $matches[$best['city_id']] = $best;
        }
        return count($matches) === 1 ? reset($matches) : false;
    }

    /** Validate syntax only; canonical value owners still validate/apply facts. */
    public static function hasSupportedTripFacts(string $text, bool $destination = false): bool
    {
        $day = '(?:0?[1-9]|[12][0-9]|3[01])';
        $month = '(?:января|февраля|марта|апреля|мая|июня|июля|августа|сентября|октября|ноября|декабря)';
        $date = '(?:'.$day.'\s+'.$month.'(?:\s+20[0-9]{2})?'
            .'|'.$day.'\.(?:0?[1-9]|1[0-2])(?:\.20[0-9]{2})?)';
        $age = '(?:[0-9]|1[0-7])\s+(?:лет|года?)';
        $nights = '(?:[1-9]|1[0-9]|2[0-8])';
        $patterns = [
            'date' => '(?:с\s+)?'.$date,
            'nights' => '(?:(?:на\s+)?'.$nights.'(?:\s*[-–—]\s*'.$nights.')?\s*ноч(?:ь|и|ей)|на\s+неделю)',
            // AdultsParser's rich-text form requires spaces around the full
            // noun. Abbreviations and comma-bound nouns are not supported.
            'adults' => '[1-6]\s+взросл(?:ый|ых|ого)(?=\s|[.!]?\z)',
            // An optional age belongs to one explicitly named child only.
            // Multi-child ages retain their existing ordinary interpretation.
            'children' => '(?:(?:1\s*)?реб[её]нок(?:\s+(?:\(\s*'.$age.'\s*\)|'.$age.'))?'
                .'|[0-3]\s*(?:реб[её]нок|реб[её]нка|реб[её]нков|дет(?:ей|и)))',
        ];

        // A destination clause goes through the full collector. The stricter
        // departure-only fast path must not consume days or hotel preferences.
        if ($destination) {
            $patterns['adults'] = '(?:(?:[1-6]|двое|трое)\s+взросл(?:ый|ых|ого)|вдво[её]м)';
            $patterns['children'] = '(?:'.$patterns['children'].'|без\s+детей)';
            $patterns['date'] = '(?:вылет\s+)?'.$patterns['date'];
            $patterns['days'] = '(?:на\s+)?\d{1,2}\s*(?:день|дня|дней)';
            $patterns['stars'] = '(?:отель\s+)?[1-5]\s*(?:[*★]|зв[её]зд[аы]?)';
            $patterns['meal'] = '(?:с\s+)?(?:завтрак(?:и|ами)?|вс[её]\s+включено|полупансион|полный\s+пансион)';
        }
        $remaining = trim($text);
        $seen = [];
        while ($remaining !== '') {
            $matched = false;
            foreach ($patterns as $field => $pattern) {
                if (!preg_match('/\A'.$pattern.'(?=$|[\s,;.!])/ui', $remaining, $match)) continue;
                // Repeated fields may contain conflicting choices. Leave their
                // interpretation to the ordinary route instead of choosing one.
                if (isset($seen[$field])) return false;
                // A bare duration after another numeric fact can be ambiguous
                // to the local extractor; require its explicit "на" prefix.
                if (!$destination && $field === 'nights' && $seen !== [] && !preg_match('/^на\s+/ui', $match[0])) return false;
                if ($field === 'nights'
                    && preg_match('/([0-9]+)\s*[-–—]\s*([0-9]+)/u', $match[0], $range)
                    && (int)$range[1] > (int)$range[2]) return false;
                $seen[$field] = true;
                $remaining = substr($remaining, strlen($match[0]));
                $matched = true;
                break;
            }
            if (!$matched) return false;
            if (preg_match('/\A\s*[.!]?\s*\z/u', $remaining)) return true;
            if (!preg_match('/\A(?:\s*[,;]\s+|\s+)(?:и\s+)?/ui', $remaining, $separator)) return false;
            $remaining = substr($remaining, strlen($separator[0]));
            if ($remaining === '') return false;
        }
        return false;
    }

    private static function tokens(string $text): array
    {
        $text = trim($text);
        if ($text === '') return [];
        $parts = preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY);
        $tokens = [];
        foreach ($parts as $part) {
            $abbreviated = (bool)preg_match('/\.$/u', $part);
            $clean = preg_replace('/^[^\p{L}\p{N}]+|[^\p{L}\p{N}]+$/u', '', $part);
            $clean = function_exists('mb_strtolower') ? mb_strtolower((string)$clean, 'UTF-8') : strtolower((string)$clean);
            if ($clean === '') continue;
            $tokens[] = ['value' => $clean, 'abbreviated' => $abbreviated];
        }
        return $tokens;
    }

    private static function textLength(string $text): int
    {
        return function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text);
    }
}
