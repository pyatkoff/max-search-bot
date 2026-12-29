<?php

require_once __DIR__ . '/../services/V2FeatureGate.php';
require_once __DIR__ . '/../services/DiagnosticLogger.php';
require_once __DIR__ . '/../services/RulesEngine.php';
require_once __DIR__ . '/../services/V2ActionExecutor.php';
require_once __DIR__ . '/DepartureRouteAdviceHandler.php';

class V2EarlyActionHandler
{
    public static function handle($chatId, array $message, ?array $shadowResult): bool
    {
        $text = trim((string)($message['text'] ?? ''));
        $action = self::interceptAction($shadowResult, $text);
        if ($action === null) return false;

        $handled = V2ActionExecutor::executePromoted($chatId, $text, $message, (array)$shadowResult, $action);
        DiagnosticLogger::log('dialogue_v2_live', $handled ? 'action_intercepted' : 'action_fell_through', [
            'message'=>$text,
            'action'=>$action,
            'shadow_intent'=>$shadowResult['extracted']['intent'] ?? null,
            'reason'=>$shadowResult['decision']['reason'] ?? null,
        ], $chatId);
        return $handled;
    }

    public static function interceptAction(?array $shadowResult, string $text): ?string
    {
        if (!$shadowResult) return null;
        $decision = (array)($shadowResult['decision'] ?? []);
        $action = (string)($decision['action'] ?? '');

        if ($action === RulesEngine::MANAGER && V2FeatureGate::enabled('manager_request')) {
            return self::isExplicitManagerRequest($text) ? RulesEngine::MANAGER : null;
        }
        if ($action === RulesEngine::SHOW_OPTIONS && V2FeatureGate::enabled('destination_advice')) return RulesEngine::SHOW_OPTIONS;
        if ($action === RulesEngine::ASK && V2FeatureGate::enabled('ask')) return RulesEngine::ASK;
        if ($action === RulesEngine::OPEN_SEARCH && V2FeatureGate::enabled('open_search')) return RulesEngine::OPEN_SEARCH;
        if ($action === RulesEngine::CHANNEL && V2FeatureGate::enabled('channel')) return RulesEngine::CHANNEL;
        return null;
    }

    public static function handleDirectManagerRequest($chatId, array $message, int $status): bool
    {
        $text = trim((string)($message['text'] ?? ''));
        // back_check shows the summary or asks for one flight to preview.
        // Only a whole call instruction can interrupt either without a model.
        $call = preg_match('/\A(?:по|пере)?звон(?:ить|ите)(?:[,\h]+пожалуйста,?)?\h+'
            .'(с|после)\h+((?:[01]?[0-9]|2[0-3]):[0-5][0-9])[.!]*\z/iu', $text, $window)
            && ($status === (int)MaxSearchApi::$statusCheck
                || ($status === (int)MaxSearchApi::$statusAi && PendingMonthStore::requiresClarification($chatId)));
        // Accept the exact command printed in a verified offer even when the classifier is unavailable.
        if ((!$call && !preg_match('/\A(?:позвать(?:\h+менеджера)?|позовите|позови)(?:[,\h]+пожалуйста)?[.!]*\z/iu', $text))
            || !V2FeatureGate::enabled('manager_request')
            || !in_array($message['_platform'] ?? '', ['max','telegram'], true)) return false;

        $input = ConversationRecorder::solInputId($chatId);
        if ($input === null) return false;
        if (!$call && !self::hasCurrentManagerOffer($chatId, $input, $message['message_id'])) return false;
        $state = TripStateService::fromLegacyAiContext((array)MaxSearchApi::getAiSearchContext($chatId),
            [MaxSearchApi::class,'getCityByName'], [MaxSearchApi::class,'getCountryByName']);
        if (ConversationRecorder::solTurnCurrent($chatId, $input)) {
            $preference = $call ? (preg_match('/^с$/iu', $window[1]) ? 'с ' : 'после ').$window[2] : null;
            V2ActionExecutor::executePromoted($chatId, $text, $message, ['new_state'=>$state], RulesEngine::MANAGER, $preference);
        }
        // Ownership may have changed, or delivery failed after queuing.
        // Never follow this turn with a second reply from the field collector.
        return true;
    }

    private static function hasCurrentManagerOffer($chatId, string $input, string $messageId): bool
    {
        $prompt = ConversationRecorder::precedingManagerOffer($chatId, $input, $messageId);
        if (!$prompt) return false;
        if ($prompt['period_button_hash'] === null) return true;
        // Period keyboards carry the invitation on the button, outside the text.
        if (!is_string($prompt['period_button_hash'])) return false;
        $period = PendingMonthStore::get($chatId)['departure_choice'] ?? [];
        if (($period['kind'] ?? '') !== 'undecided') return false;
        $key = SourceHandlingService::dateChoiceKey($chatId, $period);
        return $key !== '' && hash_equals(hash('sha256',$key),$prompt['period_button_hash']);
    }

    public static function isExplicitManagerRequest(string $text): bool
    {
        $text = trim($text);
        if ($text === '') return false;
        return (bool)preg_match(
            '/(?:менеджер|оператор|жив(?:ой|ого)\s+человек|сотрудник|специалист|свяж(?:ите|итесь|ется)|позвон(?:ите|ить)|хочу\s+(?:с|к)\s+(?:менеджер|оператор))/ui',
            $text
        );
    }
}
