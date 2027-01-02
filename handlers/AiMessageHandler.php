<?php
require_once(__DIR__ . '/AiDateHandler.php');
require_once(__DIR__ . '/../services/MissingFieldQuestionService.php');
require_once(__DIR__ . '/../services/DialogueView.php');
require_once(__DIR__ . '/../services/NeedApplicationService.php');
require_once(__DIR__ . '/../services/NeedProgressionService.php');
require_once(__DIR__ . '/../services/LocalAiFallbackService.php');
require_once(__DIR__ . '/../services/AiBusinessDefaultsService.php');
require_once(__DIR__ . '/../services/DepartureSuggestionService.php');
require_once(__DIR__ . '/../services/AiInvocationService.php');
require_once(__DIR__ . '/../services/AiRuntimeLogger.php');
require_once(__DIR__ . '/../services/AiDateContextService.php');
require_once(__DIR__ . '/../services/AiNeedCompletionService.php');
require_once(__DIR__ . '/../services/DepartureCityResolver.php');
require_once(__DIR__ . '/../services/SourceHandlingService.php');

class AiMessageHandler
{
    public static function handleDepartureChoice($chatId, string $text, string $previous, string $firstMissing, ?string $input = null): bool
    {
        if ($input !== null && !ConversationRecorder::solTurnCurrent($chatId, $input)) return true;
        $choice = AiDateContextService::applyDepartureChoice($chatId, $text, $previous, $firstMissing);
        if ($choice === null) return false;
        if (!empty($choice['ask']) || !empty($choice['invalid'])) {
            MissingFieldQuestionService::send($chatId, 'date', [
                'sol_input'=>$input,
                'invalid_period'=>!empty($choice['invalid']),
                'new_period'=>!empty($choice['new_period']),
                'unclear_arrival'=>!empty($choice['unclear_arrival']),
                'restated_start'=>!empty($choice['restated_start']),
                'repeat_window'=>!empty($choice['repeat_window']),
                'ambiguous_day'=>$choice['ambiguous_day'] ?? null,
                'possible_option'=>$choice['possible_option'] ?? null,
            ]);
            return true;
        }
        if (!empty($choice['no_children'])) {
            NeedApplicationService::applyParameters($chatId, ['children'=>0]);
        }
        NeedProgressionService::advance($chatId, ['source_need_applied'=>true, 'sol_input'=>$input]);
        return true;
    }

    public static function handle($message, $chat_id, $resolvedDeparture = false, ?array $missingBeforeTurn = null,
        bool $confirmedTripResort = false)
    {
                $native = in_array($message['_platform'] ?? '', ['max','telegram'], true)
                    && (string)($message['message_id'] ?? '') !== '';
                $userText = trim((string)$message['text']);
                MaxSearchApi::funnelLog($chat_id,'ai_text',['text'=>function_exists('mb_substr')?mb_substr($userText,0,300,'UTF-8'):substr($userText,0,300)]);
                if($userText === '') {
                    MissingFieldQuestionService::sendText($chat_id, "Напишите, какой тур вы ищете — можно обычными словами.");
                    return;
                }

                $current = MaxSearchApi::getAiSearchContext($chat_id);
                $departureSuggestion = DepartureSuggestionService::forChat($chat_id, $current, (string)($message['_platform'] ?? ''));
                $missingNow = MaxSearchApi::getAiMissingFields($chat_id);
                $missingBeforeTurn = $missingBeforeTurn ?? $missingNow;
                if (($missingNow[0] ?? '') === 'country'
                    && preg_match('/\A(?:пока\s+)?не\s+знаю[.!…]*\z/ui', $userText) === 1) {
                    MissingFieldQuestionService::send($chat_id, 'country', ['country_help'=>true]);
                    return;
                }
                $firstMissing = (string)($missingNow[0] ?? '');
                $dayDuration = DateParser::datedDayCount($userText)['duration'] ?? NightsParser::dayDuration($userText);
                $durationOptions = $dayDuration !== null ? ['days_only'=>true] : [];
                if ($dayDuration === rtrim($userText, ' .!') && in_array('nights', $missingNow, true)) {
                    // Keep the normal order for other numeric fields. A bare
                    // answer there would otherwise change the party or ages.
                    if ($firstMissing === 'city') {
                        MissingFieldQuestionService::send($chat_id, 'nights', $durationOptions);
                    } else {
                        NeedProgressionService::advance($chat_id, $durationOptions);
                    }
                    return;
                }
                // Duration corrections can arrive while a date interval is
                // unresolved. Keep its endpoints and do not infer a day.
                if (($firstMissing === 'city' || !empty($current['date_requires_clarification']))
                    && preg_match('/ноч(?:ь|и|ей)[.!]?\z/ui', $userText)) {
                    // Split only an explicit interval answer plus a labelled
                    // duration. A new date range must reach the full collector.
                    if (!empty($current['date_requires_clarification'])
                        && preg_match('/\A(.+?)(?:\s*,\s*|\s+)((?:на\s+)?\d{1,2}(?:\s*[-–—]\s*\d{1,2})?\s*ноч(?:ь|и|ей))[.!]?\z/ui', $userText, $parts)
                        && DateParser::periodAnswer($parts[1]) !== null
                        && (PendingMonthStore::get($chat_id)['departure_choice']['kind'] ?? '') === 'undecided') {
                        $duration = NeedApplicationService::resolveAndApply($chat_id, 'nights', $parts[2]);
                        if (empty($duration['applied'])
                            || (MaxSearchApi::getAiSearchContext($chat_id)['nights'] ?? null) !== $duration['value']) {
                            MissingFieldQuestionService::send($chat_id, 'nights');
                            return;
                        }
                        if (self::handleDepartureChoice($chat_id, $parts[1], '', $firstMissing)) return;
                    }
                    $nightAnswer = AiNeedCompletionService::resolveApplyAndAdvance($chat_id, 'nights', $userText,
                        [], ['duration_answer'=>true]);
                    if (!empty($nightAnswer['advanced'])) return;
                    if (!empty($nightAnswer['recognized'])) {
                        MissingFieldQuestionService::send($chat_id, 'nights');
                        return;
                    }
                }
                $unsupportedShortFormat = ($firstMissing === 'adults'
                        && preg_match('/\A[1-6]\s*ч\.?\z/ui', $userText) === 1)
                    || ($firstMissing === 'nights'
                        && preg_match('/\A(?=[0-9о\s–—-]*о)[0-9о]{1,2}\s*[-–—]\s*[0-9о]{1,2}\z/ui', $userText) === 1);
                if ($unsupportedShortFormat && empty(NeedValueResolver::resolve($firstMissing, $userText)['recognized'])) {
                    MissingFieldQuestionService::send($chat_id, $firstMissing, ['unsupported_format'=>true]);
                    return;
                }
                $sourceQualification=SourceHandlingService::qualifyingTurn($chat_id);

                $shortPair = in_array('date', $missingNow, true)
                    && DateParser::shortDayRange(rtrim($userText, ' .!?')) !== null;
                $pairInput = $native && $shortPair && $firstMissing === 'date' && is_callable([ConversationRecorder::class, 'solInputId'])
                    ? ConversationRecorder::solInputId($chat_id) : null;
                if (self::handleDepartureChoice($chat_id, $userText, (string)($current['date'] ?? ''), $firstMissing, $pairInput)) return;

                // The controller may already have confirmed this turn's
                // departure. Wizard free-text enters here directly and must use
                // the same resolver while the departure question is current.
                $departure = $resolvedDeparture ?: DepartureCityResolver::resolveAndStore(
                    $chat_id, $userText, ($missingNow[0] ?? '') === 'city'
                );
                $confirmedFacts = [];
                if ($confirmedTripResort) {
                    // This turn contained a verified destination and only trip facts.
                    // It cannot silently replace an existing departure with a resort.
                    if (!empty($current['country'])) $confirmedFacts['country'] = true;
                    if (!empty($current['city'])) $confirmedFacts['city'] = true;
                }
                if ($departure) {
                    $current = MaxSearchApi::getAiSearchContext($chat_id);
                    if (($current['city'] ?? '') === $departure['city']) {
                        $confirmedFacts['city'] = true;
                    }
                }
                $compoundFieldAnswer = !empty($confirmedFacts['city'])
                    && isset($departure['remaining_text']);

                // Valid night ranges and departure windows already have owners.
                // Neither the wizard nor model defaults may turn a remaining
                // pair (e.g. a question) into one day or a different duration.
                if (!$compoundFieldAnswer && !$shortPair && in_array('date', $missingNow, true)) {
                    $shortDateValue = AiDateHandler::resolvePendingShortDate($chat_id, $userText);

                    if ($shortDateValue === '' && $native && $firstMissing === 'date'
                        && ($missingBeforeTurn[0] ?? '') === 'date' && AiInvocationService::solDialogueEligible($chat_id)
                        && ($input = ConversationRecorder::solInputId($chat_id)) !== null) {
                        $shortDateValue = AiDateContextService::monthReply($chat_id,$input,$userText);
                        if (!ConversationRecorder::solTurnCurrent($chat_id,$input)) return;
                    }
                    if ($shortDateValue !== '') {
                        $appliedPendingDate = NeedApplicationService::applyParameters(
                            $chat_id,
                            ['date'=>$shortDateValue]
                        );

                        if (!empty($appliedPendingDate['date'])) {
                            NeedProgressionService::advance($chat_id);
                            return;
                        }
                    }
                }

                // "Any date" after a previously remembered month/range must not
                // spin through the model and ask for an exact day again. Give
                // the two honest routes without mutating other trip needs.
                if (in_array('date', $missingNow, true)
                    && preg_match('/\A\s*(?:без\s+разницы|любая\s+дата|любые\s+даты|(?:в\s+)?любой\s+день|любое\s+число|всё\s+равно|не\s+важно)\s*[.!]?\s*\z/ui', $userText) === 1
                    && ($pendingFlexible = PendingMonthStore::get($chat_id)) !== []) {
                    $isRange = !empty($pendingFlexible['requires_clarification']);
                    MissingFieldQuestionService::send($chat_id, 'date', [
                        'ambiguous_months'=>$isRange && empty($pendingFlexible['month']),
                        'ambiguous_range'=>$isRange && !empty($pendingFlexible['month']),
                        'flexible_month'=>!$isRange,
                    ]);
                    return;
                }

                // Strict scalar answers, buttons and ambiguous dates retain their
                // owners. Other eligible native free text gets a single model turn,
                // including a short question outside the hotel intake flow.
                $solInput = $native && !$compoundFieldAnswer && AiInvocationService::solDialogueEligible($chat_id)
                    ? ConversationRecorder::solInputId($chat_id) : null;
                if ($solInput !== null && !ConversationRecorder::solTurnCurrent($chat_id, $solInput)) return;
                if ($solInput !== null) require_once __DIR__.'/../services/SolDialogueText.php';

                // Only an answer to the adults question gives meaning to a bare leading count.
                // Keep all three facts together even when a model would return counts alone.
                if (!$compoundFieldAnswer && $firstMissing === 'adults' && ($missingBeforeTurn[0] ?? '') === 'adults'
                    && ($party = NeedValueResolver::partyBreakdown($userText, null)) !== null) {
                    $applied = NeedApplicationService::applyParameters($chat_id, $party);
                    $current = MaxSearchApi::getAiSearchContext($chat_id);
                    $confirmedFacts += self::confirmedLocalFacts($party, $applied, $current);
                    if (!array_diff_key($party, $confirmedFacts)) {
                        NeedProgressionService::advance($chat_id, ['sol_input'=>$solInput,'source_need_applied'=>true]);
                        return;
                    }
                }

                // Если сейчас не хватает возраста детей, короткий ответ проходит через
                // общий deterministic resolver/application/progression pipeline.
                if (!$compoundFieldAnswer && in_array('child_ages', $missingNow, true)
                    && ($solInput === null || !SolDialogueText::needsAnswer($userText))) {
                    $ageResult = AiNeedCompletionService::resolveApplyAndAdvance(
                        $chat_id,
                        'child_ages',
                        $userText,
                        ['children'=>(int)($current['children'] ?? 0)]
                    );

                    if (!empty($ageResult['advanced'])) {
                        return;
                    }
                }

                // Keep an unresolved date window out of both local
                // anchoring and remote inference, but retain independent facts
                // before asking for the one unresolved date.
                $dateContext = AiDateContextService::resolveLocal($chat_id, $userText);
                // Match only the whole country confirmed by DestinationResolver,
                // including ordinary forms such as "в Турцию" and "на Шри-Ланку".
                $countryName = preg_quote((string)($current['country'] ?? ''), '/');
                $sourceCountry = $sourceQualification && $countryName !== ''
                    && preg_match('/\A(?:(?:в|во|на)\h+)?'
                        .preg_replace(['/я\z/iu','/а\z/iu'], ['[яю]','[ау]'], $countryName).'[.!]?\z/ui', $userText);
                // Use current search admission. An old trip can leave a past date in context.
                if ($sourceCountry && $solInput !== null && in_array('date', $missingNow, true)) {
                    $dateContext['date'] = AiDateContextService::precedingSourceDate($chat_id, $solInput);
                    if (!ConversationRecorder::solTurnCurrent($chat_id, $solInput)) return;
                }
                // A day in the date slot must not become an adult count or a guessed date.
                if ($firstMissing === 'date' && ($missingBeforeTurn[0] ?? '') === 'date' && !empty($dateContext['day_only'])) {
                    MissingFieldQuestionService::send($chat_id, 'date', ['day_only'=>$dateContext['day_only'], 'sol_input'=>$solInput]);
                    return;
                }
                $pendingMonth = in_array('date', $missingNow, true) && !empty($dateContext['pending_month']);
                if ($pendingMonth && $firstMissing === 'date') {
                    // The controller has already resolved a bare country. Neither
                    // a destination correction nor a deferral selects a day.
                    $country = (string)($current['country'] ?? '');
                    $countryAnswer = $country !== '' && preg_match('/\A'.preg_quote($country,'/').'[.!]?\z/ui', $userText);
                    if ($countryAnswer || preg_match('/\A(?:(?:точн(?:о|ее)|пока|ещ[её])\s+){0,2}не\s+зна(?:ю|ем)[.!…]*\z/ui', $userText)) {
                        $options = $countryAnswer ? ['confirmed_country'=>$country] : ['date_later'=>true];
                        if ($solInput !== null) $options['sol_input'] = $solInput;
                        MissingFieldQuestionService::send($chat_id, 'date', $options);
                        return;
                    }
                }
                if (!empty($dateContext['ambiguous_months']) || !empty($dateContext['ambiguous_range'])) {
                    $explicitParams = LocalAiFallbackService::parameters($userText, $current);
                    // Departure has its own explicit resolver. Never seed the
                    // helper's Moscow default or a guessed date in this branch.
                    unset($explicitParams['city'], $explicitParams['date']);
                    if ($explicitParams !== []) {
                        NeedApplicationService::applyParameters($chat_id, $explicitParams);
                    }
                    $dateQuestion = !empty($dateContext['ambiguous_months'])
                        ? ['ambiguous_months'=>true] : ['ambiguous_range'=>true];
                    MissingFieldQuestionService::send($chat_id, 'date', $dateQuestion);
                    return;
                }

                // A flexible month is a valid travel preference, not an agreed
                // literal departure day. Preserve independently stated facts,
                // but do not seed the local Moscow fallback or invent a date.
                if (!empty($dateContext['month_only']) && in_array('date', $missingNow, true)
                    && preg_match('/(?:любая\s+дата|любые\s+даты|любой\s+день|любое\s+число|даты\s+гибкие|без\s+разницы\s+когда)/ui', $userText) === 1) {
                    $explicitParams = LocalAiFallbackService::parameters($userText, $current);
                    unset($explicitParams['city'], $explicitParams['date']);
                    if ($explicitParams !== []) NeedApplicationService::applyParameters($chat_id, $explicitParams);
                    MissingFieldQuestionService::send($chat_id, 'date', ['flexible_month'=>true]);
                    return;
                }

                // An unsupported named departure must never be replaced by
                // the implicit Moscow default in ordinary (non-hotel) intake.
                // Let recognized trip facts, resort hints and questions retain
                // their existing parser/AI routes.
                if (($missingNow[0] ?? '') === 'city' && !$departure
                    && DepartureCityResolver::isUnresolvedCityLikeAnswer($userText)
                    // A recognized active city may have lost a concurrent write;
                    // leave that case on its original overlap/recovery path.
                    && DepartureCityResolver::resolveFieldValue($userText) === false
                    && DestinationHintService::countryFromText($userText) === '') {
                    $otherFacts = LocalAiFallbackService::parameters($userText, $current);
                    unset($otherFacts['city']);
                    if ($otherFacts === []) {
                        // The custom hotel prompt asks for the destination first.
                        // A newly confirmed place is not a failed departure.
                        if ($sourceQualification && in_array('country', $missingBeforeTurn, true)
                            && !empty($current['country'])
                            && SourceHandlingService::wantsAnotherHotel($chat_id)) {
                            require_once __DIR__ . '/../services/DestinationResolver.php';
                            if (DestinationResolver::matchesStoredPlace($chat_id, $userText, $current['country'])) {
                                NeedProgressionService::advance($chat_id);
                                return;
                            }
                        }
                        MissingFieldQuestionService::send($chat_id, 'city', DepartureCityResolver::clarificationOptions($userText));
                        return;
                    }
                }

                // Сначала классифицируем сообщение. Полноценные запросы по-прежнему
                // проходят через AI, но явные факты из текста применяем до внешнего вызова.
                // Это сохраняет прогресс и позволяет задать следующий вопрос даже при timeout/error AI.
                $route = LocalAiFallbackService::classify($userText);
                $richTourRequest = !empty($route['rich']) && !$compoundFieldAnswer;
                $hotelDefaults = !$native || AiBusinessDefaultsService::allowHotelDefaults($chat_id, $current, $firstMissing, $userText);
                $ai = null;

                // The normal extraction and the local completion paths share one
                // speaking turn. A failed invocation also consumes it.
                if ($solInput !== null && ConversationRecorder::takeSolText($chat_id, $solInput) === null) return;
                if ($richTourRequest) {
                    $richLocalParams = LocalAiFallbackService::parameters($userText, $current);
                    $richLocalParams = DepartureSuggestionService::withoutDefaultCity($richLocalParams, $current, $departureSuggestion);
                    // The local helper historically defaults an absent departure to Moscow.
                    // For rich pre-seeding only explicit departure is allowed. Entries without
                    // a regional suggestion retain the existing business defaults later.
                    if (empty($current['city']) && !$departure) {
                        unset($richLocalParams['city']);
                    }
                    $richLocalDate = $dateContext;
                    if (!empty($richLocalDate['date'])) {
                        $richLocalParams['date'] = $richLocalDate['date'];
                    }
                    if ($hotelDefaults) $richLocalParams = LocalAiFallbackService::applyDestinationDefaults($richLocalParams, $current);
                    if (!empty($richLocalParams)) {
                        $appliedRich = NeedApplicationService::applyParameters($chat_id, $richLocalParams);
                        $current = MaxSearchApi::getAiSearchContext($chat_id);
                        $confirmedFacts += self::confirmedLocalFacts($richLocalParams, $appliedRich, $current);
                    }

                    $ai = AiInvocationService::invoke('RICH_AI', $chat_id, $userText, $current);
                } else {
                    $localParams = LocalAiFallbackService::parameters($userText, $current);
                    $localParams = DepartureSuggestionService::withoutDefaultCity($localParams, $current, $departureSuggestion);
                    // A post can name a different departure. Do not persist the
                    // local Moscow default before the existing router sees it.
                    // Explicit departures have already been applied by the controller.
                    if (($sourceQualification || $solInput !== null || $dayDuration !== null) && empty($current['city'])) {
                        unset($localParams['city']);
                    }

                    // Stateful month-only/date clarification policy lives behind one boundary.
                    $localDate = $dateContext;
                    $localMonthOnly = !empty($localDate['month_only']);
                    if (!empty($localDate['date'])) {
                        $localParams['date'] = $localDate['date'];
                    }

                    if ($hotelDefaults) $localParams = LocalAiFallbackService::applyDestinationDefaults($localParams, $current);
                    $hadCurrentBeforeLocal = !empty($current);

                    if (!empty($localParams)) {
                        $appliedLocal = NeedApplicationService::applyParameters($chat_id, $localParams);
                        $current=MaxSearchApi::getAiSearchContext($chat_id);
                        $confirmedFacts += self::confirmedLocalFacts($localParams, $appliedLocal, $current);
                    } else {
                        $appliedLocal = [];
                    }

                    $missingLocal=MaxSearchApi::getAiMissingFields($chat_id);
                    $simpleLocal = $solInput === null && !empty($route['simple']);

                    // The compound departure matcher admits only a complete
                    // remainder of supported trip facts. All facts have now
                    // reached their local owners; asking the model to infer a
                    // destination from the departure name would invent a choice.
                    if ($compoundFieldAnswer) {
                        NeedProgressionService::advance($chat_id);
                        return;
                    }

                    if (!$sourceQualification && $simpleLocal && empty($missingLocal) && $hadCurrentBeforeLocal && !empty($appliedLocal)) {
                        NeedProgressionService::advance($chat_id);
                        return;
                    }

                    // Короткие ответы с курортом/регионом (например, "Алания") должны один раз
                    // пройти через AI, если local parser не смог определить страну.
                    $unresolvedDestination = LocalAiFallbackService::unresolvedDestination($missingNow, $missingLocal);
                    // A short post reply can combine a need with a hotel question
                    // ("На двоих, бассейн есть?"). Keep source turns with the same
                    // router; strict scalar answers were handled earlier already.
                    if (!$sourceQualification && $simpleLocal && !empty($missingLocal) && !$unresolvedDestination) {
                        MissingFieldQuestionService::sendForMissing(
                            $chat_id,
                            $missingLocal,
                            ['month_only'=>$localMonthOnly] + $durationOptions
                        );
                        return;
                    }

                    $ai = AiInvocationService::invoke('SHORT_AI', $chat_id, $userText, $current);
                }

                // The original input must still own the answer, even on timeout.
                // Recheck before any model-derived mutation or fallback delivery.
                if ($solInput !== null && !ConversationRecorder::solTurnCurrent($chat_id, $solInput)) return;
                $sol = $solInput !== null && ($ai['sol_dialogue'] ?? false) === true;

                // $ai уже получен либо через RICH_AI, либо через SHORT_AI.
                // Ни local fallback, ни второй AiRouter здесь повторно не запускаются.
                if (is_array($ai['parameters'] ?? null)) {
                    // A country alone cannot adopt the publication's departure or
                    // convert a preceding duration in days into hotel nights.
                    if ($sourceCountry || $shortPair) unset($ai['parameters']['date'], $ai['parameters']['nights']);
                    if ($dayDuration !== null) unset($ai['parameters']['nights']);
                }

                // A newer scalar turn can finish while this inference is in flight.
                // Empty results and exact echoes of already saved facts add no
                // information: do not repeat progression over the newer context.
                // Compare both snapshots conservatively; new/changed values and
                // FAQ/stop/error handling retain their path. This is not a turn lock.
                if (is_array($ai) && empty($ai['_error'])
                    && in_array((string)($ai['intent'] ?? ''), ['search', 'correction'], true)
                    && is_array($ai['parameters'] ?? null)
                    && ($latest = MaxSearchApi::getAiSearchContext($chat_id)) !== $current
                    && self::repeatsSavedFacts($ai['parameters'], $current, $latest)) {
                    return;
                }

                $sourceNeedFields=[];
                $sourceNeedPreapplied=false;
                $sourceRawParams=is_array($ai['parameters']??null)?$ai['parameters']:[];
                if($sourceQualification&&is_array($ai)&&in_array((string)($ai['intent']??''),['search','correction'],true)){
                    $sourceNeedPreapplied=SourceHandlingService::qualificationNeedsChanged($chat_id);
                    foreach(['city','country','adults','children','child_ages','nights','date'] as $field){
                        $value=$ai['parameters'][$field]??null;
                        if($value!==null&&$value!==''&&$value!==[])$sourceNeedFields[]=$field;
                    }
                }
                if (is_array($ai)) {
                    $ai = AiBusinessDefaultsService::apply($ai, $userText, $current, $hotelDefaults);
                    if (is_array($ai['parameters'] ?? null)) {
                        $ai['parameters'] = DepartureSuggestionService::withoutDefaultCity($ai['parameters'], $current, $departureSuggestion, $sourceRawParams);
                    }
                    if (($sourceQualification || $solInput !== null || $dayDuration !== null) && empty($sourceRawParams['city']) && empty($current['city'])) {
                        unset($ai['parameters']['city']);
                    }
                }

                if (!is_array($ai) || !empty($ai['_error'])) {
                    put_log_out('AI ERROR: '.json_encode($ai, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));

                    $missingAfterError=MaxSearchApi::getAiMissingFields($chat_id);
                    if ($solInput !== null && !ConversationRecorder::solTurnCurrent($chat_id, $solInput)) return;
                    if ($solInput !== null && $sourceQualification && SolDialogueText::needsAnswer($userText)
                        && !SolDialogueText::asksForOffer($userText)) {
                        // A timeout cannot reinterpret an age inside an FAQ as
                        // a completed order or replace the answer with a form.
                        MissingFieldQuestionService::sendText($chat_id, SolDialogueText::reply('',false,$userText));
                        return;
                    }
                    // Reapplying an age mentioned in a hotel question does not
                    // complete a trip that was already fully saved before this turn.
                    if ($missingAfterError === [] && $missingBeforeTurn !== [] && $confirmedFacts !== []) {
                        NeedProgressionService::advance($chat_id);
                        return;
                    }
                    if ($missingAfterError === []) {
                        MissingFieldQuestionService::sendText($chat_id,
                            'Сейчас не получилось ответить. Попробуйте, пожалуйста, ещё раз.');
                        return;
                    }
                    MissingFieldQuestionService::sendForMissing($chat_id, $missingAfterError,
                        ['month_only'=>!empty($dateContext['month_only'])] + $durationOptions);
                    return;
                }

                $params = is_array($ai['parameters'] ?? null) ? $ai['parameters'] : [];
                $params = AiDateContextService::applyAiGuard($chat_id, $userText, $params, $pendingMonth);
                // These explicit values were applied and read back in this
                // turn. Do not let model defaults overwrite them or write them
                // again merely because the remaining request needed inference.
                $params = array_diff_key($params, $confirmedFacts);

                // A hotel FAQ or refusal is not completion of a trip merely
                // because a previous saved context happens to be complete.
                // Keep interpretation in the same router and mutations in Need*.
                if (($sourceQualification || $sol) && in_array($ai['intent'] ?? '', ['question','stop'], true)) {
                    $stopped=($ai['intent']??'')==='stop';
                    $questionParams=AiDateContextService::applyAiGuard($chat_id,$userText,$sourceRawParams,$pendingMonth);
                    $questionParams=array_diff_key($questionParams,$confirmedFacts);
                    // An FAQ is not authority to replace verified facts. Only a
                    // mixed request for offers can add still-missing needs.
                    if ($sol) {
                        $questionParams = SolDialogueText::asksForOffer($userText)
                            ? array_intersect_key($questionParams,array_flip(MaxSearchApi::getAiMissingFields($chat_id))) : [];
                    }
                    if(!$stopped&&$questionParams)NeedApplicationService::applyParameters($chat_id,$questionParams);
                    // The last need may arrive together with a request for
                    // offers. The normal handoff owns the only confirmation.
                    // An incidental age in a hotel FAQ is not such a request.
                    if ($sol && $sourceQualification && !$stopped && $missingBeforeTurn !== []
                        && SolDialogueText::asksForOffer($userText)
                        && MaxSearchApi::getAiMissingFields($chat_id) === []
                        && SourceHandlingService::qualificationNeedsChanged($chat_id)) {
                        NeedProgressionService::advance($chat_id,['sol_input'=>$solInput,'source_need_applied'=>true]);
                        return;
                    }
                    $reply=is_string($ai['reply']??null)?trim($ai['reply']):'';
                    if ($sol) {
                        $proposal = $reply;
                        $reply=SolDialogueText::reply($reply,$stopped,$userText,
                            (string)(SourceHandlingService::sourcePostContext($chat_id)['text'] ?? ''));
                        $kind = $reply === $proposal ? ($stopped ? 'sol_stop' : 'sol_advice') : 'local_fallback';
                        ConversationRecorder::expectSolReply($chat_id, $solInput, $reply, $kind);
                    }
                    if ($solInput !== null && !ConversationRecorder::solTurnCurrent($chat_id, $solInput)) return;
                    if($reply==='')$reply=$stopped?'Хорошо.':'Точного ответа в доступных данных у меня сейчас нет.';
                    MissingFieldQuestionService::sendText($chat_id,$reply);
                    return;
                }

                AiRuntimeLogger::debug("ROUTE AFTER AI: APPLY_PARAMETERS\n");
                $questionOptions=['country_explicit'=>true] + $durationOptions;
                if (!empty($dateContext['month_only'])) $questionOptions['month_only'] = true;
                // If the named departure cannot be applied, explain that result
                // instead of asking the same initial question. Progression still
                // decides whether city remains missing after canonical application.
                if (($missingBeforeTurn[0] ?? '') === 'city'
                    && is_string($params['city'] ?? null) && trim($params['city']) !== '') {
                    $questionOptions['unresolved_city'] = true;
                }
                if($sourceQualification){
                    $questionOptions['source_need_fields']=$sourceNeedFields;
                    $questionOptions['source_need_preapplied']=$sourceNeedPreapplied;
                }
                if ($solInput !== null) $questionOptions['sol_input']=$solInput;
                if ($sol && in_array($ai['intent'] ?? '', ['search','correction'], true)
                    && in_array($ai['dialogue_style'] ?? '', ['form','clarification'], true)
                    && is_string($ai['question_field'] ?? null) && is_string($ai['question'] ?? null)) {
                    // No manager note, rating, raw parameters or unvalidated
                    // model text may bypass the canonical question owner.
                    $questionOptions['sol_field']=$ai['question_field'];
                    $questionOptions['sol_question']=$ai['question'];
                }
                $completion = AiNeedCompletionService::applyAndAdvance(
                    $chat_id,
                    $params,
                    $questionOptions
                );
                $appliedResult = $completion['applied'];
                $missing = $completion['missing'];

                AiRuntimeLogger::debug(
                    "AI PARAMS: ".json_encode($params,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)."\n".
                    "AI APPLIED: ".json_encode($appliedResult,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)."\n".
                    "AI CONTEXT AFTER: ".json_encode(MaxSearchApi::getAiSearchContext($chat_id),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)."\n".
                    "AI MISSING: ".json_encode($missing,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)."\n"
                );

    }

    /** No normalization or writes: only exact facts present in both snapshots. */
    private static function repeatsSavedFacts(array $params, array $before, array $after): bool
    {
        foreach ($params as $field=>$value) {
            if (!array_key_exists($field, $before) || !array_key_exists($field, $after)
                || $value !== $before[$field] || $value !== $after[$field]) {
                return false;
            }
        }
        return true;
    }

    /** Protect only explicit facts applied and read back during this turn. */
    private static function confirmedLocalFacts(array $params, array $applied, array $current): array
    {
        $confirmed = [];
        foreach (['nights', 'adults', 'children'] as $field) {
            if (!empty($applied[$field]) && array_key_exists($field, $params)
                && (string)($current[$field] ?? '') === (string)$params[$field]) {
                $confirmed[$field] = true;
            }
        }
        if (!empty($applied['child_ages']) && isset($params['child_ages'])) {
            $children = (int)($current['children'] ?? 0);
            $expected = ChildAgeValueContract::fromStorage($params['child_ages'], $children);
            $saved = ChildAgeValueContract::fromStorage($current['child_ages'] ?? null, $children);
            if ($expected !== null && $expected !== [] && $saved === $expected) {
                $confirmed['child_ages'] = true;
            }
        }
        return $confirmed;
    }
}
