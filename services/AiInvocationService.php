<?php
require_once dirname(__DIR__) . '/ai/AiRouter.php';
require_once __DIR__ . '/AiRuntimeLogger.php';
require_once __DIR__ . '/SourceHandlingService.php';

class AiInvocationService
{
    /** A recorded, native customer turn and the configured customer model are both required. */
    public static function solDialogueEligible($chatId): bool
    {
        return self::solInput($chatId) !== null;
    }

    private static function solInput($chatId): ?string
    {
        try {
            if (!class_exists(ConversationRecorder::class, false)
                || (AiClient::requestBody('', [])['model'] ?? null) !== 'gpt-6.2-sol') return null;
            return ConversationRecorder::solInputId($chatId);
        } catch (\Throwable $ignored) {
            return null;
        }
    }

    public static function invoke(string $route, $chatId, string $userText, array $current): array
    {
        // This identifies this invocation only, not the incoming turn or an
        // outgoing message. Missing entropy must not change the business path.
        $invocationId = null;
        try {
            $invocationId = bin2hex(random_bytes(16));
        } catch (\Throwable $ignored) {}

        $route = strtoupper(trim($route));
        if (!in_array($route, ['RICH_AI', 'SHORT_AI'], true)) {
            $route = 'SHORT_AI';
        }

        $aiCurrent = $current;
        $pageContextOutcome = 'not_recorded';
        try {
            require_once __DIR__ . '/WebsitePageContextService.php';
            $pageContext = WebsitePageContextService::forChat((int)$chatId, $pageContextOutcome);
            if ($pageContext) $aiCurrent['_page_context'] = $pageContext;
        } catch (\Throwable $ignored) {
            $pageContextOutcome = 'load_failed';
        }
        if (!in_array($pageContextOutcome, ['available', 'empty', 'not_found', 'read_failed', 'not_attempted_invalid_chat', 'load_failed', 'not_recorded'], true)) {
            $pageContextOutcome = 'not_recorded';
        }

        $sourcePost=SourceHandlingService::sourcePostContext($chatId);
        if($sourcePost)$aiCurrent['_source_post']=$sourcePost;
        $recentDialogue=SourceHandlingService::recentDialogueContext($chatId);
        if($recentDialogue)$aiCurrent['_recent_dialogue']=$recentDialogue;
        $inputId = self::solInput($chatId);
        if ($inputId !== null) {
            if (!$sourcePost && !$recentDialogue && is_callable([ConversationRecorder::class,'solHistory'])
                && ($history = ConversationRecorder::solHistory($chatId,$inputId))) {
                $aiCurrent['_recent_dialogue'] = $history;
            }
            if (!$sourcePost && ($hotel = SourceHandlingService::confirmedCatalogHotel($chatId)) !== null) {
                $aiCurrent['_selected_catalog_hotel'] = $hotel;
            }
            try {
                // This is the order before extraction. Progression rechecks the applied facts.
                $aiCurrent['_missing_needs'] = array_values(MaxSearchApi::getAiMissingFields($chatId));
            } catch (\Throwable $ignored) {}
        }

        self::recordInvocation('debug', 'input', $invocationId,
            'AI CONTEXT READ: ' . json_encode(['schema'=>'anytour.ai_context_read.v1', 'website_page'=>$pageContextOutcome], JSON_UNESCAPED_SLASHES) . "\n" .
            "\n" . date('d.m.Y H:i:s') . "--- chat=" . $chatId . " ---\n" .
            "ROUTE: " . $route . "\n" .
            "AI INPUT: " . $userText . "\n" .
            "AI CONTEXT BEFORE: " . json_encode($aiCurrent, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n"
        );

        try {
            $ai = $inputId === null
                ? AiRouter::parseTourRequest($userText, $aiCurrent)
                : AiRouter::parseTourRequest($userText, $aiCurrent, true);
            if (is_array($ai)) {
                $assessment = $ai['sol_assessment'] ?? null;
                // A model-controlled flag cannot grant ownership or escape into the customer flow.
                unset($ai['sol_assessment'], $ai['sol_dialogue']);
                if ($inputId !== null && empty($ai['_error'])) {
                    if (!in_array($ai['intent'] ?? null, ['search','correction','question','stop'], true)
                        || !is_array($ai['parameters'] ?? null)) {
                        $ai = ['_error'=>'INVALID_DIALOGUE'];
                    } else {
                        // A customer answer can suggest travel facts only. Budget,
                        // preferences, routing, buttons and state are server-owned.
                        $ai['parameters'] = isset($current['_ask_only']) || !empty($current['_advice_only'])
                            || $ai['intent'] === 'stop' ? [] : self::tripFacts($ai['parameters']);
                        $chosen = isset($aiCurrent['_selected_catalog_hotel'])
                            || ($sourcePost['hotel_request_intent']['status'] ?? '') === 'post_hotel';
                        if ($chosen && is_string($ai['reply'] ?? null)
                            && preg_match('/(?:выбер(?:ите|ем)|выбрать|како[йм]|назовите|укажите|подбер[её]м|определились с)\h+(?:вам\h+|с\h+)?отел|отел\w*\h+(?:выбрать|выберете|предпочитаете)/iu',$ai['reply'])) {
                            $ai['reply'] = '';
                        }
                        $ai['sol_dialogue'] = true;
                        if (is_array($assessment)) {
                            try {
                                ConversationRecorder::solPrediction($chatId, $assessment, $inputId);
                            } catch (\Throwable $ignored) {
                                // A shadow measurement must never change customer delivery.
                            }
                        }
                    }
                }
            }
            self::recordInvocation('debug', 'result', $invocationId,
                "AI RAW: " . json_encode($ai, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n"
            );
            return is_array($ai) ? $ai : ['_error'=>true];
        } catch (\Throwable $e) {
            self::recordInvocation('error', 'exception', $invocationId,
                date('d.m.Y H:i:s') . '--- chat=' . $chatId . ' --- ' . $e->getMessage() . PHP_EOL
            );
            return ['_error'=>true];
        }
    }

    private static function tripFacts(array $params): array
    {
        $facts = [];
        foreach ($params as $key => $value) {
            $valid = match ($key) {
                'city','country','meal','date' => is_string($value),
                'nights' => is_string($value) || is_int($value),
                'adults','children','stars' => is_int($value) || (is_string($value) && ctype_digit($value)),
                'child_ages' => is_array($value) && array_is_list($value) && count($value) <= 3
                    && !array_filter($value, static fn($age) => !is_int($age) || $age < 0 || $age > 17),
                default => false,
            };
            if ($valid) $facts[$key] = $value;
        }
        return $facts;
    }

    /** One bounded private append; payload length/hash preserve raw boundaries. */
    private static function recordInvocation(string $stream, string $stage, ?string $invocationId, string $payload): void
    {
        try {
            $metadata = json_encode([
                'schema' => 'anytour.ai_invocation.v1',
                'invocation_id' => $invocationId,
                'stage' => $stage,
                // Recording time, not provider timing or a historical timestamp.
                'recorded_at_utc' => gmdate('Y-m-d\TH:i:s\Z'),
                'payload_bytes' => strlen($payload),
                'payload_sha256' => hash('sha256', $payload),
            ], JSON_UNESCAPED_SLASHES);
            if ($metadata === false) return;
            $record = 'AI INVOCATION: ' . $metadata . "\n" . $payload;
            if ($stream === 'error') {
                AiRuntimeLogger::error($record);
            } else {
                AiRuntimeLogger::debug($record);
            }
        } catch (\Throwable $ignored) {
            // A missing diagnostic cannot replace a successful model result.
        }
    }
}
