<?php

require_once __DIR__ . '/DateParser.php';
require_once __DIR__ . '/PendingMonthStore.php';
require_once __DIR__ . '/NativeDateService.php';

/**
 * Owns stateful date clarification without changing DateParser semantics.
 *
 * DateParser remains the deterministic stateless parser. This boundary owns the
 * transient pending-month context needed for natural follow-ups such as "14",
 * "28-31" or "в конце месяца" after the user named only a month.
 */
class DateContextResolver
{
    /**
     * An explicit window qualifies the trip for a human, never for a one-day
     * online search. Keep both endpoints in the existing reset-scoped context.
     */
    public static function departureTurn($chatId, string $text, string $previous, string $missing): ?array
    {
        $choice = DateParser::numericPeriod($text)
            ?? DateParser::departurePair($text)
            ?? DateParser::additionalDeparture($text, $previous, $missing === 'children');
        if ($choice === null && $missing === 'date') {
            $pending = PendingMonthStore::get($chatId);
            if (!empty($pending['month']) && empty($pending['requires_clarification']) && empty($pending['departure_choice'])) {
                $choice = DateParser::departureWindow($text, $pending['month'], $pending['year']);
            }
        }
        if ($choice !== null) {
            $fixedReturn = (PendingMonthStore::currentChoice($chatId, $previous)['kind'] ?? '') === 'trip';
            if (!$choice || !NativeDateService::isTodayOrFuture($choice['from'])
                || !NativeDateService::isTodayOrFuture($choice['to'])) {
                // A failed correction must not leave the previous search ready.
                if (!$fixedReturn) PendingMonthStore::set($chatId, 0, 0, true);
                return ['invalid'=>true];
            }
            // An outbound-only update cannot cancel an agreed return.
            if ($fixedReturn && in_array($choice['kind'], ['window','either'], true)) return ['ask'=>true];
            $noChildren = $choice['no_children'] ?? false;
            unset($choice['no_children']);
            $newPeriod = $choice['kind'] === 'undecided'
                && $choice !== (PendingMonthStore::get($chatId)['departure_choice'] ?? null);
        } else {
            $choice = PendingMonthStore::currentChoice($chatId, $previous);
            // A separately stated return constrains the whole set of outbound
            // dates. Never promote a preview to the only possible flight.
            $arrival = DateParser::arrivalAnswer($text);
            if ($arrival !== null || (preg_match('/\A(?:нужно\s+)?(?:вернуться|возврат|возвращение|обратно)(?:\s+нужно)?\s+(?:(до|не позднее)\s+)?(.+)\z/iu',$text,$ret)
                && DateParser::namesDay($ret[2]))) {
                $from = $choice['from'] ?? $previous;
                $anchor = $arrival !== null ? ($choice['to'] ?? $from) : $from;
                $end = $from !== '' ? DateParser::choiceDay($arrival ?? $ret[2], $from, $anchor) : '';
                if ($arrival !== null) {
                    // Arrival can also mean reaching the destination. Only the end of
                    // the interval being clarified identifies a return unambiguously.
                    $matches = $end && $end === ($choice['to'] ?? '') && strtotime($end) > strtotime($from)
                        && NativeDateService::isTodayOrFuture($end);
                    if ($matches && $choice['kind'] === 'trip') return ['ask'=>true];
                    if (!$matches || $choice['kind'] !== 'undecided') {
                        if ($choice) unset($choice['preview']);
                        PendingMonthStore::set($chatId, 0, 0, true, $choice);
                        return ['ask'=>true, 'unclear_arrival'=>true];
                    }
                }
                if (!$end || !NativeDateService::isTodayOrFuture($end) || strtotime($end)<strtotime($from)) {
                    PendingMonthStore::set($chatId,0,0,true);
                    return ['invalid'=>true];
                }
                $trip = ['kind'=>'trip','from'=>$from,'to'=>$end,'separate_return'=>true];
                if ($arrival === null && !empty($ret[1])) $trip['return_by']=true;
                if (in_array($choice['kind']??'', ['window','either'], true)) {
                    $trip['outbound_kind']=$choice['kind'];
                    $trip['outbound_end']=$choice['to'];
                } elseif (isset($choice['outbound_end'])) {
                    $trip['outbound_kind']=$choice['outbound_kind'];
                    $trip['outbound_end']=$choice['outbound_end'];
                }
                PendingMonthStore::set($chatId,0,0,true,$trip);
                return ['ask'=>true];
            }
            if (!$choice) return null;
            // An explicit replacement may arrive while another need is being collected.
            if (preg_match('/\A(?:только|вместо этого)\s+(.+)\z/ui', trim($text), $replacement)
                && (in_array($missing, ['date',''], true) || !preg_match('/\A\d{1,2}[.!]*\z/u', trim($replacement[1])))) {
                $date = DateParser::choiceDay($replacement[1], $choice['from'], $choice['to']);
                if ($date !== null) {
                    // Replacing outbound alternatives cannot also cancel a
                    // return that the tourist specified in a separate turn.
                    if ($choice['kind']==='trip' && !empty($choice['separate_return'])) {
                        if (NativeDateService::isTodayOrFuture($date) && strtotime($date)<=strtotime($choice['to'])) {
                            $choice['from']=$date;
                            unset($choice['outbound_kind'],$choice['outbound_end']);
                            PendingMonthStore::set($chatId,0,0,true,$choice);
                        }
                        return ['ask'=>true];
                    }
                    // Fail closed on an invalid date or a rejected canonical write.
                    unset($choice['preview']);
                    PendingMonthStore::set($chatId, 0, 0, true, $choice);
                    return NativeDateService::isTodayOrFuture($date) ? ['date'=>$date] : ['ask'=>true];
                }
            }
            $undecided = $choice['kind'] === 'undecided';
            $answer = DateParser::periodAnswer($text);
            if ($undecided) {
                $dayText = preg_replace('/\Aвылет\s+/iu', '', $text);
                if (DateParser::namesDay($dayText)
                    && DateParser::choiceDay($dayText, $choice['from'], $choice['to']) === $choice['from']) {
                    return ['ask'=>true, 'restated_start'=>true];
                }
                // Agreement confirms the pair, not its meaning. The search contract
                // can still list city first while this clarification is pending.
                if (in_array($missing, ['city','date'], true)
                    && preg_match('/\A(?:да|ага|(?:да[,\h]+)?(?:вс[её]\h+)?(?:верно|правильно|точно|так))[.!]*\z/iu', trim($text))) {
                    return ['ask'=>true];
                }
                // Only an explicit option names the meaning of this unresolved pair.
                if (preg_match('/\A(?:вариант\h+([12])|([12])(?:[-‑]?й)?\h+вариант)[.!]?\z/ui', $text, $option)) {
                    $answer = ($option[1] ?: $option[2]) === '1' ? 'trip' : 'window';
                }
                $window = preg_match('/\Aвылет\s+с\s+(\d{1,2})\s+(?:до|по)\s+(\d{1,2})[.!]?\z/ui', $text, $days);
                if ($window || preg_match('/\Aвылет\s+(\d{1,2})\s*,?\s+(?:возврат|возвращение|обратно|прил[её]т)\s+(\d{1,2})[.!]?\z/ui', $text, $days)) {
                    // Only confirm the pending pair. Without months, a window
                    // spanning two months could refer to different dates.
                    if ((int)$days[1] !== (int)$choice['from'] || (int)$days[2] !== (int)$choice['to']
                        || ($window && substr($choice['from'], 3) !== substr($choice['to'], 3))) {
                        return ['ask'=>true, 'invalid'=>true];
                    }
                    $answer = $window ? 'window' : 'trip';
                }
            }
            if (($answer === 'trip' && ($undecided || $choice['kind'] === 'window'))
                || ($undecided && preg_match('/\Aпервый вариант[.!]?\z/ui', $text))) {
                unset($choice['preview']);
                $choice['kind'] = 'trip';
            } elseif (!$undecided && $missing !== 'date') {
                return null;
            } elseif ($answer === 'window') {
                if (!$undecided) return ['ask'=>true, 'repeat_window'=>$choice['kind'] === 'window'];
                $choice['kind'] = 'window';
            } else {
                if ($missing !== 'date') return null;
                // A lone digit is not consent. If that day cannot be in the period,
                // explain how to choose instead of asking the same question again.
                if ($undecided && preg_match('/\A[12][.!]?\z/u', $text)
                    && NativeDateService::isTodayOrFuture($choice['from'])) {
                    $from = new DateTimeImmutable($choice['from']);
                    $month = (int)$text < (int)$from->format('j') ? 'first day of next month' : 'first day of this month';
                    $day = $from->modify($month)->modify('+'.((int)$text-1).' days');
                    if ($day > new DateTimeImmutable($choice['to'])) return ['ask'=>true, 'possible_option'=>(int)$text];
                }
                $date = DateParser::choiceDay($text, $choice['from'], $choice['to']);
                if ($date === null) return null;
                if (!NativeDateService::isTodayOrFuture($date)) return ['ask'=>true];
                if ($undecided && preg_match('/\A\d{1,2}[.!]?\z/u', $text)
                    && strtotime($date) >= strtotime($choice['from']) && strtotime($date) <= strtotime($choice['to'])) {
                    return ['ask'=>true, 'ambiguous_day'=>(int)$text];
                }
                $inside = match ($choice['kind']) {
                    'either' => in_array($date, [$choice['from'], $choice['to']], true),
                    'trip', 'undecided' => false, // an exact return cannot be guaranteed by a one-way filter
                    default => strtotime($date) >= strtotime($choice['from']) && strtotime($date) <= strtotime($choice['to']),
                };
                return $inside ? ['date'=>$date, 'preview_for'=>$choice] : ['ask'=>true];
            }
        }
        // Never interpret the next adult count/age as the selected day.
        PendingMonthStore::set($chatId, 0, 0, true, $choice);
        if ((PendingMonthStore::get($chatId)['departure_choice'] ?? null) !== $choice) return ['invalid'=>true];
        return ['ask'=>$choice['kind'] === 'undecided', 'no_children'=>$noChildren ?? false,
            'new_period'=>$newPeriod ?? false];
    }

    public static function resolveFromText($chatId, string $text): array
    {
        $resolved = DateParser::resolveDate($text);
        // A date embedded in another answer cannot silently revoke a hard
        // return. Whole corrections are handled by departureTurn above.
        if ((PendingMonthStore::get($chatId)['departure_choice']['kind'] ?? '') === 'trip') return [];

        if (!empty($resolved['ambiguous_range'])) {
            if (isset($resolved['range_from'], $resolved['range_to'])
                && NativeDateService::isTodayOrFuture($resolved['range_from'])) {
                PendingMonthStore::set($chatId, 0, 0, true,
                    ['from'=>$resolved['range_from'], 'to'=>$resolved['range_to'], 'kind'=>'undecided']);
            } else {
                PendingMonthStore::set($chatId, (int)$resolved['month'], (int)$resolved['year'], true);
            }
            return $resolved;
        }
        if (!empty($resolved['ambiguous_months'])) {
            if (PendingMonthStore::requiresClarification($chatId)) {
                // A later multi-month reply cannot inherit the preceding range's month.
                PendingMonthStore::set($chatId, 0, 0, true);
            } else {
                PendingMonthStore::clear($chatId);
            }
            return $resolved;
        }

        if (!empty($resolved['date'])) {
            // A rejected past date must not reveal a previous saved departure.
            if (!PendingMonthStore::requiresClarification($chatId)
                || NativeDateService::isTodayOrFuture((string)$resolved['date'])) {
                PendingMonthStore::clear($chatId);
            }
            return $resolved;
        }

        if (!empty($resolved['month']) && !empty($resolved['year'])) {
            PendingMonthStore::set($chatId, (int)$resolved['month'], (int)$resolved['year'], PendingMonthStore::requiresClarification($chatId));
        }

        return $resolved;
    }

    public static function rememberMonth($chatId, int $month, int $year): void
    {
        PendingMonthStore::set($chatId, $month, $year, PendingMonthStore::requiresClarification($chatId));
    }

    public static function resolvePendingShortDate($chatId, string $text): string
    {
        $pending = PendingMonthStore::get($chatId);
        if (empty($pending)) return '';

        $month = (int)$pending['month'];
        $year = (int)$pending['year'];
        if ($month < 1 || $month > 12 || $year < 2020) return '';
        // A remembered current month can still resolve to a day that has already
        // passed (for example "в конце сентября" on September 28). Keep the
        // existing future-date policy by moving that resolved day to next year.
        $normalized = function_exists('mb_strtolower')
            ? mb_strtolower(trim($text), 'UTF-8')
            : strtolower(trim($text));
        $normalized = trim(preg_replace('/[.!?]+$/u', '', $normalized));

        if ($days = DateParser::shortDayRange($normalized)) {
            if (!empty($pending['requires_clarification'])) return '';
            [$fromDay, $toDay] = $days;
            if ($fromDay >= 1 && $toDay >= $fromDay
                && checkdate($month, $fromDay, $year)
                && checkdate($month, $toDay, $year)) {
                $day = (int)round(($fromDay + $toDay) / 2);
                $date = DateParser::buildDate($day, $month, $year);
                if ($date !== '') PendingMonthStore::clear($chatId);
                return $date;
            }
            return '';
        }

        if (preg_match('/^(?:в\s+)?начал(?:о|е)\s+месяца$/ui', $normalized)) {
            $day = 5;
        } elseif (preg_match('/^(?:в\s+)?середин(?:а|е|у)\s+месяца$/ui', $normalized)) {
            $day = 15;
        } elseif (preg_match('/^(?:в\s+)?кон(?:ец|це)\s+месяца$/ui', $normalized)) {
            $lastDay = (int)date('t', mktime(0, 0, 0, $month, 1, $year));
            $day = max(1, $lastDay - 3);
        } else {
            $day = DateParser::parseShortDay($text);
        }

        if ($day <= 0) return '';

        if ($year === (int)date('Y') && $month === (int)date('n') && $day < (int)date('j')) $year++;
        $date = DateParser::buildDate($day, $month, $year);
        if ($date !== '' && (empty($pending['requires_clarification']) || NativeDateService::isTodayOrFuture($date))) {
            PendingMonthStore::clear($chatId);
        }

        return $date;
    }

    public static function clear($chatId): void
    {
        PendingMonthStore::clear($chatId);
    }
}
