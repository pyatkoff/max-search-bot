<?php
declare(strict_types=1);

/** Offline evidence only. A catalogue label or an airport code does not establish availability. */
final class TravelNames
{
    private const LIMIT = 4000;

    private static function key(string $text): string
    {
        return str_replace('ё', 'е', mb_strtolower(trim($text), 'UTF-8'));
    }

    private static function clean(string $text): string
    {
        if (strlen($text) > self::LIMIT || !function_exists('mb_strtolower')
            || preg_match('~(?:https?://|www\.|@|[\x00-\x08\x0b\x0c\x0e-\x1f])~iu', $text) !== 0) return '';
        return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    }

    /** Build the two immutable token patterns once per request, longest names first. */
    private static function pattern(array $keys): string
    {
        $forms = array_keys($keys);
        usort($forms, static fn($a, $b) => strlen($b) <=> strlen($a));
        return '~(?<![\pL\pN_-])(?:'.implode('|', array_map(static fn($v) => preg_quote($v, '~'), $forms)).')(?![\pL\pN_-])~u';
    }

    private static function index(): array
    {
        static $index;
        if (isset($index)) return $index;
        $file = __DIR__.'/../resources/travel_names.json';
        $data = is_readable($file) ? json_decode((string)file_get_contents($file), true) : null;
        if (empty($data['cities']) || empty($data['airports']) || !function_exists('mb_strtolower')) return $index = [];
        $cities = $airports = $review = $labels = [];
        foreach ($data['cities'] as $catalog=>$row) {
            foreach ([$catalog, $row['name'], $row['genitive'], ...($row['forms'] ?? [])] as $form) {
                $cities[self::key($form)][$catalog] = $form;
                // Older directories use alternate Petersburg spellings as row labels.
                if ($catalog === 'С.Петербург') $labels[self::key($form)] = $catalog;
            }
            $labels[self::key($catalog)] = $labels[self::key($row['name'])] = $catalog;
        }
        foreach ($data['metro_codes'] as $code=>$catalog) $cities[self::key($code)][$catalog] = $code;
        foreach ($data['airports'] as $code=>$row) {
            foreach (array_filter([$code, $row['ru_code'] ?? null, $row['name'], ...($row['forms'] ?? [])]) as $form) {
                $airports[self::key($form)][$code] = true;
            }
        }
        foreach ($data['review_only'] as $form=>$options) $review[self::key($form)] = ['kind'=>'review','options'=>$options];
        foreach ($data['latin_collisions'] as $form=>$note) $review[self::key($form)] = ['kind'=>'review','note'=>$note];
        $pattern = self::pattern($cities + $airports + $review);
        $airportPattern = self::pattern($airports);
        return $index = compact('data','cities','labels','airports','review','pattern','airportPattern');
    }

    /** Catalogue spellings and full names identify active rows, never numerical IDs. */
    public static function catalogLabel(string $name): ?string
    {
        $index = self::index();
        return $index ? ($index['labels'][self::key($name)] ?? null) : null;
    }

    public static function genitive(string $catalog): ?string
    {
        return self::index()['data']['cities'][$catalog]['genitive'] ?? null;
    }

    public static function isAlias(string $form): bool
    {
        $index = self::index();
        $key = $index ? self::key($form) : '';
        $cities = $index['cities'][$key] ?? [];
        if (count($cities) !== 1 || isset($index['labels'][$key])) return false;
        return self::key($index['data']['cities'][array_key_first($cities)]['genitive']) !== $key;
    }

    private static function identify(string $word, bool $flight, bool $airport): ?array
    {
        $index = self::index();
        if (isset($index['review'][$word])) {
            $review = $index['review'][$word];
            if (!$flight && preg_match('/^[A-Z]{3}$/D', $review['options'][0] ?? '')) return null;
            return $review;
        }
        if (!$airport && isset($index['cities'][$word])) {
            $cities = $index['cities'][$word];
            if (count($cities) !== 1) return null;
            $catalog = array_key_first($cities);
            return ['kind'=>'city','catalog'=>$catalog,'name'=>$index['data']['cities'][$catalog]['name']];
        }
        $codes = $index['airports'][$word] ?? [];
        if (count($codes) !== 1) return null;
        $code = array_key_first($codes);
        $row = $index['data']['airports'][$code];
        // City names abroad and common place names are not airport restrictions by themselves.
        if (!$airport && $word !== self::key($code)) {
            if (isset($row['area']) && (!$flight || str_contains(self::key($row['area']), $word))) return null;
            if (in_array($word, ['байкал','адлер','адлера','восточный','гагарин','беслан','михайловка',
                'сейшелы','феникс','сфинкс','хамад','зайед'], true)) return null;
        }
        return ['kind'=>'airport','iata'=>$code,'catalog_candidates'=>$row['catalog_candidates'] ?? []];
    }

    /** A single unambiguous airport can corroborate an explicit destination. */
    public static function airportCountryIso(string $name): ?string
    {
        $airport = self::field('аэропорт '.$name);
        if (($airport['kind'] ?? null) !== 'airport') return null;
        return self::index()['data']['airports'][$airport['iata']]['iso'] ?? null;
    }

    /** Whole field answer only. Never consume a destination or other trip facts as part of the city. */
    public static function field(string $text): ?array
    {
        $text = rtrim(self::clean($text), '.,!');
        if ($text === '') return null;
        if (preg_match('~^(?:аэропорт|а/п) (.+)$~uiD', $text, $match)) {
            return self::identify(self::key($match[1]), true, true);
        }
        return self::identify(self::key($text), false, false);
    }

    public static function lookup(string $text, bool $cityField = false): ?array
    {
        if ($cityField && ($field = self::field($text)) !== null) return $field;
        $result = self::origin($text);
        if (!$result || $result['kind'] === 'unlisted') return null;
        unset($result['matched']);
        return $result;
    }

    /**
     * The resolver also needs the matched form to exclude the departure from destination inference.
     * Only an unlisted origin may fall back to matching a newly added active directory name.
     */
    public static function origin(string $text): ?array
    {
        $text = self::clean($text);
        if ($text === '' || !preg_match('~\bиз |вылет(?:аем|ом|ать)? с ~ui', $text)) return null;
        $s = self::key($text);
        if (preg_match('~[?？]|\b(?:либо|или|ли|если|может|возможно|наверное|кроме|вместо|например|нет|через(?! (?:неделю|месяц|день|\d+ (?:дн\pL*|недел\pL*|месяц\pL*))\b))\b~u', $s)) return null;
        // A single explicit correction replaces only the rejected half.
        $s = preg_replace('~(?:^| )не из [\pL.‑-]+(?: [\pL.‑-]+){0,2},? а (?=из )~u', ' ', $s, 1);
        if (preg_match('~\bне\b(?! (?:раньше|позже|ранее|позднее|менее|более|больше|меньше) \d)~u', $s)
            || preg_match_all('~(?:^| )(?:из|вылет(?:аем|ом|ать)? с) ~u', $s, $markers, PREG_OFFSET_CAPTURE) !== 1) return null;
        [$marker, $at] = $markers[0][0];
        $before = substr($s, 0, $at);
        if (preg_match('~\b(?:родом|родители|знакомые|звонят|пишу|сами?|сама|друзья|родственники|трансфер|такси|автобус|обратно|возвращаемся)$~u', $before)) return null;
        $tail = substr($s, $at + strlen($marker));
        $airport = preg_match('~^(?:аэропорт(?:а)?|а/п) ~u', $tail, $prefix) === 1;
        if ($airport) $tail = substr($tail, strlen($prefix[0]));
        $flight = $airport || trim($marker) !== 'из' || preg_match('~\b(?:вылет(?:аем|ом|ать)?|летим|улетаем|рейс)$~u', $before);
        $index = self::index();
        if ($index && preg_match_all($index['pattern'], $tail, $tokens, PREG_OFFSET_CAPTURE)) {
            foreach ($tokens[0] as [$other, $offset]) {
                if ($offset === 0) continue;
                $left = substr($tail, 0, $offset);
                if (in_array($other, ['мск','msk'], true) && preg_match('~(?:\bпо|\bвремени|\bвремя|\bчасов|\d) ?\(?$~u', $left)) continue;
                if (!preg_match('~\b(?:в|до) (?:аэропорт\pL* |а/п )?$~u', $left)) return null;
            }
        }
        if (($tokens[0][0][1] ?? null) !== 0) {
            return $airport ? null : ['kind'=>'unlisted','text'=>$tail];
        }
        $word = $tokens[0][0][0];
        $after = substr($tail, strlen($word));
        if (preg_match('~^\s*(?:/|,? (?:и(?! обратно\b)|либо|или)\b)~u', $after)
            || (in_array($word, ['мск','msk'], true) && preg_match('~^ *(?:(?:[+−-]|плюс|минус) *\d|врем(?:я|ени)|часов)~u', $after))
            || ($word === 'нур' && preg_match('~^ султан\pL*\b~u', $after))) return null;

        $result = self::identify($word, $flight, $airport);
        if (!$result || $result['kind'] === 'review') return $result;
        // «Только SVO, вылет из Москвы» must not become an unrestricted city.
        if ($result['kind'] === 'city' && $before !== ''
            && !preg_match('~\b(?:в|до) (?:аэропорт\pL* |а/п )?\pL+[, ]*(?:вылет\pL*)?$~u', $before)
            && self::airportHints(substr($text, 0, $at)) !== []) return null;
        $observed = substr($text, -strlen($tail), strlen($word));
        if (self::key($observed) !== $word) return null;
        $matched = $index['cities'][$word][$result['catalog'] ?? ''] ?? $observed;
        $result['matched'] = mb_strtolower($matched, 'UTF-8') === mb_strtolower($observed, 'UTF-8') ? $matched : $observed;
        return $result;
    }

    /** Bounded reference labels for the model. No origin, destination or booking is inferred. */
    public static function airportHints(string $text): array
    {
        $text = self::clean($text);
        if ($text === '') return [];
        $index = self::index();
        $text = preg_replace('~(?<=\b[A-Za-z]{3}) *[-–—/→] *(?=[A-Za-z]{3}\b)~u', '→', $text);
        $s = self::key($text);
        if (!$index || !preg_match_all($index['airportPattern'], $s, $tokens, PREG_OFFSET_CAPTURE)) return [];
        $hints = [];
        foreach ($tokens[0] as [$word, $offset]) {
            $before = substr($s, 0, $offset);
            $after = substr($s, $offset + strlen($word));
            $airport = preg_match('~\b(?:аэропорт\pL*|а/п|iata)[: ]+$~u', $before) === 1;
            if ($word === 'нур' && preg_match('~^ султан~u', $after)) continue;
            $sole = rtrim($s, '.,!?') === $word;
            $route = str_ends_with($before, '→') || str_starts_with($after, '→')
                || preg_match('~\b(?:из|в|до|через|вылет|прилет|рейс|пересадка|только) $~u', $before)
                || preg_match('~^ (?:вылет|прилет|рейс|аэропорт)\b~u', $after);
            $hit = self::identify($word, $sole || $route, $airport);
            if (($hit['kind'] ?? null) !== 'airport') continue;
            $code = $hit['iata'];
            $row = $index['data']['airports'][$code];
            if (!$airport && !$sole) {
                if ($word === strtolower($code) && !$route
                    && (substr($text, $offset, 3) !== $code || in_array($code, ['LED','BUS','CAN','SAW','DAD','SSH','SHA','CIA','SIN'], true))) continue;
                if ($word === self::key($row['ru_code'] ?? '') && !$route
                    && (substr($text, $offset, strlen($word)) !== $row['ru_code'] || in_array($word, ['бан','омс','грн','нур','соч'], true))) continue;
            }
            $area = $row['area'] ?? implode(' / ', array_map(
                static fn($city) => $index['data']['cities'][$city]['name'], $hit['catalog_candidates']
            ));
            $hints[$code] = $code.' — '.$row['name'].($row['name'] === $area ? '' : ' ('.$area.')');
            if (count($hints) === 6) break;
        }
        return array_values($hints);
    }
}
