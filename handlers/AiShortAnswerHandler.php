<?php
require_once dirname(__DIR__) . '/services/IntegrationRegistry.php';
require_once dirname(__DIR__) . '/services/NeedApplicationService.php';
require_once dirname(__DIR__) . '/services/NeedProgressionService.php';

class AiShortAnswerHandler
{
    public static function handle($message, $chat_id)
    {
        $text = trim((string)($message['text'] ?? ''));
        if ($text === '') return false;

        $missing = MaxSearchApi::getAiMissingFields($chat_id);
        if (self::handlePartyCorrection($chat_id, $text, in_array('adults', $missing, true))) return true;
        if (empty($missing)) return false;

        $field = (string)$missing[0];
        if (!in_array($field, ['adults','children','child_ages','stars','meal','nights'], true)) {
            return false;
        }

        // A compound party answer belongs to the existing whole-turn collector.
        // Decline before any partial adults write can consume its child facts.
        if ($field === 'adults' && preg_match(
            '/(?:\bбез\s+детей\b|\bдет(?:и|ей)\b|\bреб[её]н(?:ок|ка|ку|ком|ки|ков)\b)/ui',
            $text
        ) === 1) {
            return false;
        }

        $lower = function_exists('mb_strtolower')
            ? mb_strtolower($text, 'UTF-8')
            : strtolower($text);
        $lower = trim(preg_replace('/[.!?]+$/u', '', $lower));

        $params = [];
        $appliedField = false;

        // A split such as "10+1" does not say which nights are spent in transit.
        if ($field === 'nights' && preg_match('/\A\d{1,2}\h*\+\h*\d{1,2}[.!]?\z/uD', $text)
            && MissingFieldQuestionService::hasTripDates($chat_id)) {
            MissingFieldQuestionService::send($chat_id, $field, ['split_nights'=>true]);
            return true;
        }

        if ($field === 'adults' || $field === 'stars' || $field === 'meal' || $field === 'nights') {
            $result = NeedApplicationService::resolveAndApply($chat_id, $field, $lower);
            if (empty($result['recognized']) || empty($result['applied'])) return false;
            $params[$field] = $result['value'];
            $appliedField = true;
        }
        elseif ($field === 'children') {
            $partyClarification = self::partyClarificationWhileAskingChildren($lower);
            $ageCountClarification = self::childAgeCountClarificationWhileAskingChildren($lower);
            if ($partyClarification !== null) {
                $params = $partyClarification;
                $applied = NeedApplicationService::applyParameters($chat_id, $params);
                $appliedField = !empty($applied[$field]);
            } elseif ($ageCountClarification !== null) {
                $params = $ageCountClarification;
                $applied = NeedApplicationService::applyParameters($chat_id, $params);
                $appliedField = !empty($applied[$field]);
            } else {
                $result = NeedApplicationService::resolveAndApply($chat_id, 'children', $lower);
                if (isset($result['unsupported_count'])) {
                    MissingFieldQuestionService::sendUnsupportedChildren($chat_id, (int)$result['unsupported_count']);
                    return true;
                }
                if (empty($result['recognized']) || empty($result['applied'])) return false;
                $params['children'] = $result['value'];
                $appliedField = true;
            }
        }
        elseif ($field === 'child_ages') {
            // A number inside a question about a hotel is not a scalar reply.
            if (is_callable([AiInvocationService::class,'solDialogueEligible'])
                && AiInvocationService::solDialogueEligible($chat_id)) {
                require_once __DIR__.'/../services/SolDialogueText.php';
                if (SolDialogueText::needsAnswer($text)) return false;
            }
            $current = MaxSearchApi::getAiSearchContext($chat_id);
            $result = NeedApplicationService::resolveAndApply($chat_id, 'child_ages', $lower, [
                'children'=>(int)($current['children'] ?? 0),
            ]);
            if (empty($result['recognized']) || empty($result['applied'])) return false;
            $params['child_ages'] = $result['value'];
            $appliedField = true;
        }

        if (empty($params) || !$appliedField) return false;

        MaxSearchApi::funnelLog($chat_id, 'ai_short_answer', [
            'field' => $field,
            'text' => function_exists('mb_substr') ? mb_substr($text, 0, 100, 'UTF-8') : substr($text, 0, 100),
            'value' => $params[$field]
        ]);

        NeedProgressionService::advance($chat_id);
        return true;
    }

    /** A total can replace a saved party while a completely different field is current. */
    public static function handlePartyCorrection($chatId, string $text, bool $mayBePending = false): bool
    {
        $total = NeedValueResolver::resolve('party_total', $text)['value'];
        if ($total === null && (!$mayBePending || !RuntimeStorage::usesMysql())) return false;
        $saved = MaxSearchApi::getSavedData($chatId);
        $pending = $saved['_pending_party_total'] ?? null;
        $party = null;
        if ($total !== null) {
            if ($pending === null && empty($saved[MaxSearchApi::$statusAdults])) return false;
            if ($pending === null && isset($saved[MaxSearchApi::$statusChild]) && $saved[MaxSearchApi::$statusChild] !== ''
                && $total === (int)$saved[MaxSearchApi::$statusAdults] + (int)$saved[MaxSearchApi::$statusChild]) {
                NeedProgressionService::advance($chatId);
                return true;
            }
        } elseif ($pending === null) {
            return false;
        } elseif (!preg_match('/\A(?:оставить как было|отменить изменение состава|отмена)[.!]?\z/ui', $text)) {
            $party = NeedValueResolver::partyBreakdown($text, $pending);
            if ($party === null) {
                // A named day or another independent fact still belongs to
                // its normal collector. Never take a contradictory count.
                if (!preg_match('/\A\d{1,2}[.!]?\z|\b(?:взросл\w*|детей|реб[её]н(?:ок|ка))\b/ui', $text)) return false;
                MissingFieldQuestionService::send($chatId, 'adults', ['party_limits'=>true]);
                return true;
            }
        }

        if (!NeedApplicationService::changePartyTotal($chatId, $pending, $total, $party)) {
            // Legacy sessions without writable start metadata still need the
            // original adults/children wizard instead of continuing on a date.
            if ($pending === null) DialogueView::adults($chatId);
            else MissingFieldQuestionService::sendText($chatId, 'Не удалось сохранить изменение. Укажите состав поездки ещё раз.');
        } elseif ($total !== null) {
            MissingFieldQuestionService::send($chatId, 'adults');
        } else {
            NeedProgressionService::advance($chatId);
        }
        return true;
    }

    public static function partyClarificationWhileAskingChildren(string $text): ?array
    {
        $lower = function_exists('mb_strtolower')
            ? mb_strtolower(trim($text), 'UTF-8')
            : strtolower(trim($text));
        $lower = trim(preg_replace('/[.!?]+$/u', '', $lower));

        if (!preg_match('/^([1-6])\s*(?:взросл(?:ый|ая|ые|ых|ого))$/ui', $lower, $m)) {
            return null;
        }

        return [
            'adults'=>(int)$m[1],
            'children'=>0,
        ];
    }

    public static function childAgeCountClarificationWhileAskingChildren(string $text): ?array
    {
        $lower = function_exists('mb_strtolower')
            ? mb_strtolower(trim($text), 'UTF-8')
            : strtolower(trim($text));
        $lower = trim(preg_replace('/[.!?]+$/u', '', $lower));

        if (!preg_match('/^(\d{1,2})\s*(?:лет|года|год)\s*,?\s*(?:один|1)(?:\s*(?:реб[её]нок|реб[её]нка))?$/ui', $lower, $m)) {
            return null;
        }

        $age = (int)$m[1];
        if ($age < 0 || $age > 17) return null;

        return [
            'children'=>1,
            'child_ages'=>[$age],
        ];
    }

    public static function starMinimumFromShortText(string $text): ?int
    {
        return StarsParser::parse($text);
    }
}
