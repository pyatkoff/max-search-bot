<?php

class DateParser
{
    private const MONTHS = [
        'январ' => 1,
        'феврал' => 2,
        'март' => 3,
        'апрел' => 4,
        'май' => 5,
        'мая' => 5,
        'мае' => 5,
        'июн' => 6,
        'июл' => 7,
        'август' => 8,
        'сентябр' => 9,
        // Common live typo: "сентебря" / "сентебре".
        'сентебр' => 9,
        'октябр' => 10,
        'ноябр' => 11,
        'декабр' => 12,
    ];

    public static function detectMonth(string $text): array
    {
        $normalized = self::lower($text);

        foreach (self::MONTHS as $stem => $month) {
            // Месяц должен начинаться с границы слова. Это защищает от ложных
            // совпадений в обычных словах/пожеланиях (например, "анимация").
            // После основы разрешаем русские окончания: сентябрь/сентябре,
            // октябрь/октября, май/мая/мае и т.п.
            $pattern = '/(?<![а-яё])' . preg_quote($stem, '/') . '[а-яё]*/ui';
            if (preg_match($pattern, $normalized)) {
                $year = (int)date('Y');
                if ($month < (int)date('n')) $year++;
                return ['month'=>$month, 'year'=>$year, 'stem'=>$stem];
            }
        }
        return [];
    }

    public static function parseShortDay(string $text): int
    {
        $normalized = trim(self::lower($text));
        if (preg_match('/^(?:в\s+)?начал(?:о|е)$/ui', $normalized)) return 5;
        if (preg_match('/^(?:в\s+)?середин(?:а|е|у)$/ui', $normalized)) return 15;
        if (preg_match('/^(?:в\s+)?кон(?:ец|це)$/ui', $normalized)) return 25;
        if (preg_match('/^(?:в\s+)?10(?:-?х|-?е|ые)?\s+числ(?:ах|а)?$/ui', $normalized)) return 15;
        if (preg_match('/^(?:в\s+)?20(?:-?х|-?е|ые)?\s+числ(?:ах|а)?$/ui', $normalized)) return 25;
        if (preg_match('/^(\d{1,2})(?:\s*(?:числа|число))?$/ui', $normalized, $m)) {
            $day = (int)$m[1];
            return ($day >= 1 && $day <= 31) ? $day : 0;
        }
        return 0;
    }

    /** A complete two-endpoint reply can describe either travel dates or a departure window. */
    public static function numericPeriod(string $text): ?array
    {
        $endpoint = '(\d{1,2})[.\/]\s*(\d{1,2})(?:[.\/](20\d{2}|\d{2}))?';
        if (!preg_match('/\A\s*(?:с\s+)?'.$endpoint.'\.?\s*(?:[-–—]|по)\s*'.$endpoint.'\.?\s*\z/ui', $text, $m)) {
            return null;
        }
        return self::twoDates((int)$m[1], (int)$m[2], $m[3], (int)$m[4], (int)$m[5], $m[6] ?? '', 'undecided');
    }

    public static function shortDayRange(string $text): ?array
    {
        if (!preg_match('/\A\s*(\d{1,2})\s*[-–—]\s*(\d{1,2})[.!]?\s*\z/u', $text, $days)
            && !preg_match('/\A\s*с\s*(\d{1,2})\s*по\s*(\d{1,2})(?:\s*числ[оа])?[.!]?\s*\z/ui', $text, $days)) {
            return null;
        }
        return [(int)$days[1], (int)$days[2]];
    }

    /** Only the caller knows that the question was about departure in this month. */
    public static function departureWindow(string $text, int $month, int $year): ?array
    {
        if ($month < 1 || $month > 12 || $year < 2020 || !($days = self::shortDayRange($text))) return null;
        return self::twoDates($days[0], $month, (string)$year, $days[1], $month, (string)$year, 'window');
    }

    /** Alternatives can be listed in either order. Only December/January implies a different year. */
    private static function alternativeYearShift(int $first, int $second): int
    {
        return match ([$first, $second]) {
            [12, 1] => 1,
            [1, 12] => -1,
            default => 0,
        };
    }

    private static function twoDates(int $d1, int $m1, string $y1, int $d2, int $m2, string $y2, string $kind): ?array
    {
        $shift = $kind === 'either' ? self::alternativeYearShift($m1, $m2) : (int)($m1 > $m2);
        if ($y1 === '' && ($y2 !== '' || $shift < 0)) {
            $endYear = self::normalizeYear($y2, $m2);
            $year = $endYear - $shift;
        } else {
            $year = self::normalizeYear($y1, $m1);
            $endYear = $y2 !== '' ? self::normalizeYear($y2, $m2) : $year + $shift;
        }
        $from = self::buildDate($d1, $m1, $year);
        $to = self::buildDate($d2, $m2, $endYear);
        if ($from === '' || $to === '' || ($kind !== 'either' && strtotime($to) < strtotime($from))) return [];
        if ($from === $to && $kind !== 'trip') return null;
        return ['from'=>$from, 'to'=>$to, 'kind'=>$kind];
    }

    private static function monthAndYear(string $suffix): array
    {
        $parts = preg_split('/[.\/\s]+/u', ltrim($suffix, './ '), -1, PREG_SPLIT_NO_EMPTY);
        $month = is_numeric($parts[0]) ? (int)$parts[0] : self::detectMonth($parts[0])['month'] ?? 0;
        return [$month, $parts[1] ?? ''];
    }

    /** Whole date replies only. A shared month in "4 или 6 апреля" applies to both days. */
    public static function departurePair(string $text): ?array
    {
        $month = '(?:'.implode('|', array_keys(self::MONTHS)).')[а-яё]*';
        $suffix = '(?:[.\/]\d{1,2}(?:[.\/](?:20\d{2}|\d{2}))?|\s+'.$month.'(?:\s+20\d{2})?)';
        $pattern = '/\A\s*(?:вылет\s+)?(?:с\s+)?(\d{1,2})('.$suffix.')?'
            .'\s*(или|либо|[-–—]|по|,?\s*(?:возврат|возвращение|вернуться(?:\s+нужно)?|обратно|прил[её]т))\s*'
            .'(\d{1,2})('.$suffix.')(?:\s+(вылет))?'
            .'(?:(?:,\s*|\s+)(?<days>на\s*[1-9]\d?\s*(?:день|дня|дней)))?[.!]?\s*\z/ui';
        if (!preg_match($pattern, $text, $m, PREG_UNMATCHED_AS_NULL)) return null;
        $outbound = isset($m[6]) || preg_match('/\A\s*вылет\s/iu', $text);
        $kind = match (self::lower(trim($m[3]))) {
            'или', 'либо' => 'either',
            '-', '–', '—', 'по' => $outbound ? 'window' : 'undecided',
            default => 'trip',
        };
        // A labelled day count preserves discrete flights, never a hotel night count.
        if (isset($m['days']) && $kind !== 'either') return null;
        if ($kind === 'trip' && isset($m[6])) return null;
        [$m1, $y1] = self::monthAndYear($m[2] ?: $m[5]);
        [$m2, $y2] = self::monthAndYear($m[5]);
        $pair = self::twoDates((int)$m[1], $m1, $y1, (int)$m[4], $m2, $y2, $kind);
        if ($pair && $pair['from'] === $pair['to'] && preg_match('/прил[её]т/iu', $m[3])) return [];
        return $pair;
    }

    /** A complete answer to the interval question, never a guess from prose. */
    public static function periodAnswer(string $text): ?string
    {
        if (preg_match('/\A(?:даты поездки|вылет и (?:возврат|возвращение|обратно|прил[её]т)|туда и обратно)[.!]?\z/ui', $text)) {
            return 'trip';
        }
        if (preg_match('/\A(?:(?:(?:можно|можем|подходит|подойд[её]т)\s+)?'
            .'(?:вылет(?:еть)?\s+)?(?:в\s+)?любой\s+день(?:\s+(?:для\s+)?вылета)?'
            .'|любой вылет|любые(?: даты)?|(?:(?:мне|нам) )?без разницы|любая дата|второй вариант)'
            .'(?: в этом (?:интервале|диапазоне|промежутке))?[.!]?\z/ui', $text)) {
            return 'window';
        }
        return null;
    }

    /** null is unrelated, '' is an arrival whose date or role needs clarification. */
    public static function arrivalAnswer(string $text): ?string
    {
        if (!preg_match('/\A\s*прил[её]т\b[\s:–—-]*(.+)\z/isu', $text, $match)) return null;
        $day = trim($match[1]);
        if (self::namesDay($day) || preg_match('/\A\d{1,2}(?:\s+числа)?[.!]?\z/ui', $day)) return $day;
        // A time or terminal number alone does not change the travel dates.
        return preg_match('~\d{1,2}[./]\s*\d{1,2}~u', $day) || self::detectMonth($day) ? '' : null;
    }

    /** "Можно и" adds a discrete alternative. Never interpolate days between the two. */
    public static function additionalDeparture(string $text, string $previous, bool $askingChildren): ?array
    {
        if ($previous === '' || !preg_match('/\A(?:(нет)[,.\s]+)?можно\s+(?:и|также|ещ[её])\s+'
            .'(\d{1,2}(?:\s+[а-яё]+(?:\s+20\d{2})?|[.\/]\d{1,2}(?:[.\/](?:20\d{2}|\d{2}))?))[.!]?\z/ui', trim($text), $m)
            || ($m[1] !== '' && !$askingChildren)) return null;
        $other = self::choiceDay($m[2], $previous, $previous);
        if ($other === null || $other === $previous) return null;
        if ($other === '') return [];
        return ['from'=>$previous, 'to'=>$other, 'kind'=>'either', 'no_children'=>$m[1] !== ''];
    }

    /** A day and a month, possibly invalid. A bare count is not a date here. */
    public static function namesDay(string $text): bool
    {
        return preg_match('~\A\d{1,2}[./]\d{1,2}(?:[./]\d{2,4})?[.!]?\z~u',$text)
            || (preg_match('~\A\d{1,2}\s+[а-яё]+(?:\s+20\d{2})?[.!]?\z~iu',$text)
                && !empty(self::detectMonth($text)['month']));
    }

    /** null is another field, '' is an invalid or ambiguous day within this choice. */
    public static function choiceDay(string $text, string $from, string $to): ?string
    {
        $text = rtrim(trim($text), '.!');
        if (preg_match('/\A(\d{1,2})(?:\s+числа)?\z/ui', $text, $m)) {
            if (substr($from, 3) !== substr($to, 3)) return '';
            return self::buildDate((int)$m[1], (int)substr($from, 3, 2), (int)substr($from, 6));
        }
        if (preg_match('/\A(\d{1,2})[.\/](\d{1,2})(?:[.\/](20\d{2}|\d{2}))?\z/u', $text, $m)) {
            $month = (int)$m[2];
            $year = $m[3] ?? '';
        } elseif (preg_match('/\A(\d{1,2})\s+([а-яё]+)(?:\s+(20\d{2}))?\z/ui', $text, $m)) {
            $month = self::detectMonth($m[2])['month'] ?? null;
            if ($month === null) return null;
            $year = $m[3] ?? '';
        } else {
            return null;
        }
        if ($year === '') {
            $year = substr($from, 6);
            if ($from === $to) {
                // "Можно и 3 января" adds to a single previously selected day.
                $year = (string)((int)$year + self::alternativeYearShift((int)substr($from, 3, 2), $month));
            } elseif ($year !== substr($to, 6)) {
                if ($month === (int)substr($to, 3, 2)) $year = substr($to, 6);
                elseif ($month !== (int)substr($from, 3, 2)) return '';
            }
        }
        return self::buildDate((int)$m[1], $month, self::normalizeYear($year, $month));
    }

    /** A whole short answer such as "19апреля на 8дней". Never split a range or prose. */
    public static function datedDayCount(string $text): ?array
    {
        if (!preg_match('/\A\s*(?:с\s*)?(\d{1,2})\s*'
            .'(января|февраля|марта|апреля|мая|июня|июля|августа|сентября|сентебря|октября|ноября|декабря)'
            .'(?:\s+(20\d{2}))?[\s,]*((?:на\s*)?[1-9]\d?\s*(?:день|дня|дней|дн))[.!]?\s*\z/iu', $text, $m)) {
            return null;
        }
        return ['date_text'=>trim($m[1].' '.$m[2].' '.$m[3]), 'duration'=>$m[4]];
    }

    public static function resolveDate(string $text): array
    {
        // A labelled arrival is never a scalar departure, including in the calendar wizard.
        if (self::arrivalAnswer($text) !== null) return [];
        // A whole-message correction names the replacement after "а". Never
        // let the rejected first date win, including when the new date is invalid.
        if (preg_match('/^\s*не\s+.+?\s*,?\s+а\s+(.+?)\s*$/ui', $text, $correction)) {
            return self::resolveDate($correction[1]);
        }

        $text = self::datedDayCount($text)['date_text'] ?? $text;

        // Remove only ordinal endings attached to a day immediately before a
        // named month. Ages, nights, years and unrelated numbers stay untouched.
        $monthStems = implode('|', array_map(static function($stem) {
            return preg_quote($stem, '/');
        }, array_keys(self::MONTHS)));
        $text = preg_replace('/(?<![\p{L}\d])(\d{1,2})-?(?:ого|ое|го|е|й)(?=\s+(?:'.$monthStems.')[а-яё]*(?![а-яё]))/ui', '$1', $text);

        // Accept an attached day only in a complete short date answer. Leave
        // ranges, prose, questions and the calendar/year policy to their owners.
        $text = preg_replace('/\A(\s*\d{1,2})(?=(?:'.$monthStems.')[а-яё]*(?:\s+20\d{2})?\s*[.!]?\s*\z)/ui', '$1 ', $text);

        // A standalone explicit date may contain spaces around its separators.
        // Normalize only that spelling; retain the existing calendar/year policy
        // and leave prose, ranges and incomplete dates to their current parsers.
        if (preg_match('/^\s*(\d{1,2})\s*([.\/])\s*(\d{1,2})\s*\2\s*(\d{2}|\d{4})\s*$/u', $text, $numeric)) {
            $text = $numeric[1] . $numeric[2] . $numeric[3] . $numeric[2] . $numeric[4];
        } elseif (preg_match('/\A\s*(\d{1,2})[ \t\x{00A0}\x{202F}]+(\d{1,2})[ \t\x{00A0}\x{202F}]+([1-9]\d{3})\s*\z/u', $text, $numeric)) {
            // A complete standalone day/month/year needs no inferred month or
            // year. Reuse the same calendar and later future-date validation.
            $text = $numeric[1] . '.' . $numeric[2] . '.' . $numeric[3];
        }

        if (preg_match('/\bзавтра\b/ui', $text)) return ['date'=>date('d.m.Y', strtotime('+1 day'))];
        if (preg_match('/\bпослезавтра\b/ui', $text)) return ['date'=>date('d.m.Y', strtotime('+2 days'))];
        if (preg_match('/\b(?:ближайш(?:ая|ие|ую)|как\s+можно\s+скорее|поскорее)\b/ui', $text)) {
            return ['date'=>date('d.m.Y', strtotime('+1 day'))];
        }

        // A shorthand range must begin at a date token, not at the month/year
        // suffix of a preceding numeric date. Otherwise 24.11-29.11 becomes
        // 11-29.11 and invents an unrelated midpoint. Keep the single-date
        // fallback below for full-endpoint intervals; do not infer new policy.
        if (preg_match('/(?<!\d)(\d{1,2})\s*[-–—]\s*(\d{1,2})[.\/]\s*(\d{1,2})(?:[.\/]\s*(\d{2,4}))?(?!\d)/u', $text, $range, PREG_OFFSET_CAPTURE)
            && !preg_match('/\d[.\/]\s*$/u', substr($text, 0, $range[0][1]))) {
            $m = array_column($range, 0);
            $fromDay = (int)$m[1];
            $toDay = (int)$m[2];
            $month = (int)$m[3];
            $year = self::normalizeYear(isset($m[4]) ? (string)$m[4] : '', $month);
            if ($fromDay > 0 && $toDay >= $fromDay && checkdate($month, $fromDay, $year) && checkdate($month, $toDay, $year)) {
                $day = (int)round(($fromDay + $toDay) / 2);
                return [
                    'date'=>sprintf('%02d.%02d.%04d',$day,$month,$year),
                    'month'=>$month,
                    'year'=>$year,
                    'range_from'=>sprintf('%02d.%02d.%04d',$fromDay,$month,$year),
                    'range_to'=>sprintf('%02d.%02d.%04d',$toDay,$month,$year),
                ];
            }
        }

        if (preg_match('/(?<!\d)(\d{1,2})[.\/]\s*(\d{1,2})(?:[.\/]\s*(\d{2,4}))?(?!\d)/u', $text, $m)) {
            $day = (int)$m[1];
            $month = (int)$m[2];
            $year = self::normalizeYear(isset($m[3]) ? (string)$m[3] : '', $month);
            if (checkdate($month, $day, $year)) {
                return ['date'=>sprintf('%02d.%02d.%04d',$day,$month,$year), 'month'=>$month, 'year'=>$year];
            }
        }

        // A two-month phrase is a window/alternative, not a single departure.
        // Never combine one month's name with another month's phase.
        $months = [];
        foreach (self::MONTHS as $stem => $number) {
            if (preg_match('/(?<![а-яё])' . preg_quote($stem, '/') . '[а-яё]*/ui', $text)) {
                $months[$number] = true;
            }
        }
        if (count($months) > 1) return ['ambiguous_months'=>true];

        $monthInfo = self::detectMonth($text);
        if (empty($monthInfo)) return [];

        $month = (int)$monthInfo['month'];
        $year = (int)$monthInfo['year'];
        $stem = (string)$monthInfo['stem'];
        $explicitYear = 0;
        if (preg_match('/(?<!\d)(20\d{2})(?!\d)/u', $text, $yearMatch)) {
            $candidateYear = (int)$yearMatch[1];
            if ($candidateYear >= 2000 && $candidateYear <= 2100) {
                $explicitYear = $candidateYear;
                $year = $candidateYear;
            }
        }
        // A named-month interval is not one agreed departure. In particular,
        // the last endpoint must not be mistaken for the day before the month.
        if (preg_match('/(?<![\p{L}\d.\/])(?:с\s*)?(\d{1,2})(?:-?(?:ого|ое|го|е|й))?\s*(?:[-–—]|по|до)\s*(\d{1,2})\s+'.preg_quote($stem,'/').'[а-яё]*(?![а-яё])/ui', $text, $range)) {
            $from = (int)$range[1];
            $to = (int)$range[2];
            if ($from !== $to || !checkdate($month, $from, $year)) {
                $result = ['ambiguous_range'=>true, 'month'=>$month, 'year'=>$year];
                // Preserve both endpoints of a single interval embedded in a
                // longer request. Several dates are not one agreed interval.
                if ($from < $to && checkdate($month, $from, $year) && checkdate($month, $to, $year)
                    && preg_match_all('/(?<![а-яё])(?:'.$monthStems.')[а-яё]*/ui', $text) === 1) {
                    $result['range_from'] = self::buildDate($from, $month, $year);
                    $result['range_to'] = self::buildDate($to, $month, $year);
                }
                return $result;
            }
        }
        $day = 0;

        if (preg_match('/(?:в\s+)?начал(?:е|о)\s+[а-яё]+/ui', $text)) $day = 5;
        elseif (preg_match('/(?:в\s+)?середин(?:е|у|а)\s+[а-яё]+/ui', $text)) $day = 15;
        elseif (preg_match('/(?:в\s+)?кон(?:ец|це|ца)\s+[а-яё]+/ui', $text)) $day = self::endOfMonthAnchorDay($month, $year);
        elseif (preg_match('/(?:в\s+)?10(?:-?х|-?е|ые)?\s+числ(?:ах|а)?\s+[а-яё]+/ui', $text)) $day = 15;
        elseif (preg_match('/(?:в\s+)?20(?:-?х|-?е|ые)?\s+числ(?:ах|а)?\s+[а-яё]+/ui', $text)) $day = 25;
        elseif (preg_match('/после\s+(\d{1,2})\s+[а-яё]*'.preg_quote($stem,'/').'[а-яё]*/ui', $text, $m)) $day = min(28, ((int)$m[1])+1);
        elseif (preg_match('/\b(\d{1,2})\s+[а-яё]*'.preg_quote($stem,'/').'[а-яё]*/ui', $text, $m)) $day = (int)$m[1];

        if ($day > 0 && checkdate($month, $day, $year)) {
            if ($explicitYear === 0
                && $year === (int)date('Y')
                && $month === (int)date('n')
                && $day < (int)date('j')) {
                $year++;
            }
            return ['date'=>sprintf('%02d.%02d.%04d',$day,$month,$year), 'month'=>$month, 'year'=>$year];
        }

        return ['month'=>$month, 'year'=>$year];
    }

    public static function buildDate(int $day, int $month, int $year): string
    {
        return checkdate($month, $day, $year) ? sprintf('%02d.%02d.%04d',$day,$month,$year) : '';
    }

    private static function endOfMonthAnchorDay(int $month, int $year): int
    {
        $last = (int)date('t', mktime(0, 0, 0, $month, 1, $year));
        return max(1, $last - 3);
    }

    private static function normalizeYear(string $rawYear, int $month): int
    {
        $year = (int)$rawYear;
        if ($year > 0 && $year < 100) $year += 2000;
        if ($year <= 0) {
            $year = (int)date('Y');
            if ($month < (int)date('n')) $year++;
        }
        return $year;
    }

    private static function lower(string $text): string
    {
        return function_exists('mb_strtolower') ? mb_strtolower($text,'UTF-8') : strtolower($text);
    }
}
