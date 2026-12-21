<?php
declare(strict_types=1);

require_once __DIR__.'/TravelNames.php';

/** Bounded, read-only geography of the current request. Never choose a flight or a departure ID here. */
final class TravelRequestGeography
{
    public const RULES = 'request_state — справка по словам туриста. Сверяй с сообщением и последующими поправками. Не переспрашивай понятный город вылета. departure_airport сохраняй как отдельное условие. airport_hints поясняют названия, не доказывают маршрут или наличие. При question=true это вопрос, а не выбор туриста. При clarify используй контекст, уточни лишь оставшуюся неоднозначность.';

    public static function turn(string $text, bool $cityField = false): array
    {
        if ($text === '' || strlen($text) > 4000) return [];
        // Interrogative wording may provide reference evidence, never authority to write a city.
        $text = trim($text);
        $plain = preg_replace('~[?？]+$~uD', '', $text) ?? '';
        $hit = TravelNames::lookup($plain, $cityField);
        $facts = match ($hit['kind'] ?? '') {
            'city' => ['departure_city'=>$hit['name'], 'catalog'=>$hit['catalog']],
            'airport' => ['departure_airport'=>$hit['iata'], 'catalog_candidates'=>$hit['catalog_candidates']],
            'review' => ['clarify'=>$hit['options'] ?? [$hit['note']]],
            default => [],
        };
        if ($facts && $plain !== $text) $facts['question'] = true;
        $airports = TravelNames::airportHints($text);
        if ($airports) $facts['airport_hints'] = array_slice($airports, 0, 4);
        return $facts;
    }

    /** Index by the originating message. Neither an advertisement nor an earlier trip is a user correction. */
    public static function history(array $messages, int $boundary): array
    {
        $facts = [];
        for ($i=count($messages)-1; $i>=0 && count($facts)<3 && $i>=count($messages)-16; --$i) {
            $row = $messages[$i];
            if ($row['id'] < $boundary) break;
            if ($row['sender_type'] !== 'customer') continue;
            $text = $row['text'];
            if (preg_match('~^\s*/start(?:\s|@|$)~iu', $text) || ($row['event_type'] ?? '') === 'start') break;
            if (!empty($row['text_truncated']) || ($row['event_type'] ?? 'message') !== 'message') continue;
            $previous = $messages[$i-1] ?? [];
            $cityField = ($previous['id'] ?? 0) >= $boundary
                && in_array($previous['sender_type'] ?? '', ['ai','manager'], true)
                && preg_match('~(?:из какого города|откуда)\s+(?:(?:вам|вы|планируете|удобно|будете|хотите)\s+)*(?:вылет\pL*|лететь|летим|полетите)\s*\?\s*$~iuD', $previous['text']);
            $turn = self::turn($text, $cityField);
            if ($turn) $facts[$row['id']] = ['message_id'=>$row['id']] + $turn;
        }
        return $facts;
    }

    /** A city field may carry a specific airport. Keep it separate and leave the search ID unresolved. */
    public static function departure(string $value): array
    {
        $hit = TravelNames::field($value);
        return match ($hit['kind'] ?? '') {
            'city' => ['city'=>$hit['catalog']],
            'airport' => ['city'=>null, 'airport_iata'=>$hit['iata']],
            default => ['city'=>$value],
        };
    }
}
