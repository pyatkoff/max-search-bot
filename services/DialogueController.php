<?php
require_once __DIR__ . '/IntegrationRegistry.php';
require_once __DIR__ . '/CallbackController.php';
require_once __DIR__ . '/DialogueView.php';
require_once __DIR__ . '/PostTourService.php';
require_once __DIR__ . '/DiagnosticLogger.php';
require_once __DIR__ . '/EditFlowService.php';
require_once __DIR__ . '/NeedProgressionService.php';
require_once __DIR__ . '/MissingFieldQuestionService.php';
require_once __DIR__ . '/../services/DepartureCityResolver.php';
require_once __DIR__ . '/../services/DestinationAreaResolver.php';
require_once __DIR__ . '/../services/DestinationResolver.php';
require_once __DIR__ . '/../handlers/AiDateHandler.php';
require_once __DIR__ . '/../handlers/AiMessageHandler.php';
require_once __DIR__ . '/../handlers/AiBudgetHandler.php';
require_once __DIR__ . '/../handlers/AiShortAnswerHandler.php';
require_once __DIR__ . '/../handlers/AiShadowObserver.php';
require_once __DIR__ . '/../handlers/V2EarlyActionHandler.php';
require_once __DIR__ . '/../handlers/DepartureRouteAdviceHandler.php';
require_once __DIR__ . '/../handlers/StateMessageHandler.php';

/**
 * Shared application controller for normalized messenger input.
 *
 * It intentionally keeps the existing production dialogue behavior while moving
 * it out of webhook.php. Messenger-specific parsing belongs to incoming adapters;
 * this controller receives the common IncomingMessage/UserContext shape.
 */
class DialogueController
{
    /** Start the shared funnel after the transport has resolved its entry/source policy. */
    public static function start($chatId, array $entryMeta = [], string $platform = ''): bool
    {
        if (!$chatId) return false;
        SourceHotelIntentService::clearForStart($platform, $chatId);
        self::resetDialogueSafe($chatId, $platform);
        return DialogueView::start($chatId, $entryMeta);
    }

    public function handleIncomingMessage(array $incoming): bool
    {
        $message = self::messageEnvelope($incoming);
        $chatId = $message['chat']['id'] ?? 0;
        if (!$chatId || !array_key_exists('text', $message)) return false;

        $text = (string)$message['text'];
        $platform = strtolower(trim((string)($incoming['platform'] ?? '')));
        if (function_exists('put_log_in')) put_log_in($chatId . '!!!!!!!!!!!' . $text);

        if (strpos($text, '/start') === 0 && $text !== '/start') {
            $payload = trim(str_replace('/start', '', $text));
            if (strpos($payload, 'ya') === 0) {
                MaxSearchApi::addYclid($chatId, trim(str_replace('ya', '', $payload)));
            }
            self::start($chatId, [], $platform);
            return true;
        }

        if ($text === '/start' || $text === 'МЕНЮ') {
            self::start($chatId, [], $platform);
            return true;
        }

        $plainText = trim($text);
        // A redelivery of an already recorded native message is not a new Sol turn.
        if (in_array($platform, ['max','telegram'], true) && $message['message_id'] !== ''
            && method_exists(ConversationRecorder::class, 'solDuplicate')
            && ConversationRecorder::solDuplicate($chatId, $message['message_id'])) return true;
        // Freeze the recorded source before short local paths can wait on I/O.
        if (is_callable([ConversationRecorder::class,'solInputId'])) ConversationRecorder::solInputId($chatId);
        $objection = self::objectionReply($plainText);
        if ($objection !== null) {
            $handled = self::solAdvice($chatId, $plainText, false);
            if ($handled !== null) return $handled;
            IntegrationRegistry::messenger()->send($chatId, $objection);
            return true;
        }

        $status = MaxSearchApi::getCurentStatus($chatId);
        // Inserting a need makes its value row the newest runtime status while
        // an earlier collector is still in flight. That is not a wizard prompt.
        // A real prompt has an empty value; explicit edits retain their owner.
        if (SourceHandlingService::qualifyingTurn($chatId) && MaxSearchApi::getEditMode($chatId) === ''
            && in_array((int)$status, [MaxSearchApi::$statusCityChoose, MaxSearchApi::$statusContryChoose,
                MaxSearchApi::$statusAdults, MaxSearchApi::$statusChild, MaxSearchApi::$statusAge,
                MaxSearchApi::$statusStars, MaxSearchApi::$statusMeal, MaxSearchApi::$statusNights,
                MaxSearchApi::$statusDate], true)) {
            $value = MaxSearchApi::getLastValue($chatId, $status);
            if ($value !== false && $value !== null && $value !== '') $status = MaxSearchApi::$statusAi;
        }
        if (V2EarlyActionHandler::handleDirectManagerRequest($chatId, $message, (int)$status)) return true;
        // Explicit human help can interrupt a wizard or its completed check.
        // Keep the existing classifier, feature gate and canonical executor;
        // ordinary field answers and other V2 actions retain their current route.
        if ($status && !in_array((int)$status, [(int)MaxSearchApi::$statusAi, (int)MaxSearchApi::$statusStart], true)
            && V2FeatureGate::enabled('manager_request')
            && V2EarlyActionHandler::isExplicitManagerRequest($plainText)) {
            $shadowV2 = AiShadowObserver::observe($chatId, $text);
            if (V2EarlyActionHandler::interceptAction($shadowV2, $plainText) === RulesEngine::MANAGER) {
                V2EarlyActionHandler::handle($chatId, $message, $shadowV2);
                // A failed customer confirmation can still leave a durable queue.
                // Do not follow a handled request with a wizard-format question.
                return true;
            }
        }
        // Results preserve statusCheck; previously a help message was silent there.
        // Only self-service post-tour turns qualify. Phone collection and upstream
        // manager ownership stay untouched; help neither creates a claim nor changes state.
        if (in_array((int)$status, [(int)MaxSearchApi::$statusCheck, (int)MaxSearchApi::$statusAi], true)
            && PostTourService::isLinkHelpRequest($plainText)
            && MaxSearchApi::getLastClaimForChat($chatId)) {
            return DialogueView::tourLinkHelp($chatId);
        }
        if ($status == MaxSearchApi::$statusCheck && MaxSearchApi::getEditMode($chatId) === ''
            && AiShortAnswerHandler::handlePartyCorrection($chatId, $plainText)) return true;
        // Keep explicit window corrections on the same path after a preview.
        // The budget handler also admits an explicit amount with a bounded date pair.
        if ($status == MaxSearchApi::$statusCheck && MaxSearchApi::getEditMode($chatId) === ''
            && AiMessageHandler::handleDepartureChoice($chatId, $plainText,
                (string)(MaxSearchApi::getAiSearchContext($chatId)['date'] ?? ''), '')) {
            return true;
        }
        if ($status == MaxSearchApi::$statusCheck && AiBudgetHandler::handleCheck($chatId, $text)) {
            return true;
        }
        // Free text after the summary still belongs to Sol. The existing
        // controls remain authoritative for prices, links and edits.
        if ($status == MaxSearchApi::$statusCheck && $plainText !== '' && MaxSearchApi::getEditMode($chatId) === '') {
            $handled = self::solAdvice($chatId, $plainText, true);
            if ($handled !== null) return $handled;
        }
        // The check summary already owns the guarded "show_tours" action. Answer
        // a bounded price question with guidance to that existing control; do not
        // start a search, invent a price, or mutate the saved parameters.
        if ($status == MaxSearchApi::$statusCheck && self::isCheckPriceQuestion($plainText)) {
            return DialogueView::checkPriceGuidance($chatId);
        }
        // A named hotel after completed check is an inquiry, not a silent edit.
        if ($status == MaxSearchApi::$statusCheck && self::isCheckHotelInterest($plainText)) {
            return DialogueView::checkHotelInterestGuidance($chatId);
        }
        if ($status == MaxSearchApi::$statusCheck
            && preg_match('/\Aгор(?:ящие|ячие)\s+туры[.!?…]*\z/ui', $plainText) === 1) {
            return DialogueView::checkTourGuidance($chatId);
        }
        // An explicitly opened edit menu accepts an exact country name through
        // the existing wizard owner. Other check text keeps its previous route.
        if ($status == MaxSearchApi::$statusCheck && StateMessageHandler::handleMenuCountryEdit($message, $chatId)) {
            return true;
        }
        // Acknowledge other text without silently dropping it or changing needs.
        if ($status == MaxSearchApi::$statusCheck && $plainText !== '') {
            return DialogueView::checkTextGuidance($chatId);
        }
        if ($status == MaxSearchApi::$statusAi || !$status || $status == MaxSearchApi::$statusStart) {
            if (AiBudgetHandler::handle($chatId, $text)) return true;
            $missing = MaxSearchApi::getAiMissingFields($chatId);
            // "Подобрать другой" asks for a destination even though the search
            // contract lists departure first. Consume only a whole resort answer.
            if (($missing[0] ?? '') === 'city' && in_array('country', $missing, true)
                && SourceHandlingService::qualifyingTurn($chatId)
                && (($resort = DestinationResolver::resortAnswer($plainText)) !== null
                    || (ProjectConfig::projectId() === 'anytour' && DestinationResolver::requestedResort($plainText) !== null))
                && SourceHandlingService::wantsAnotherHotel($chatId)) {
                if (DestinationResolver::resolveAndStore($chatId, $plainText, $resort, $resort === null) !== []) {
                    NeedProgressionService::advance($chatId);
                } else {
                    MissingFieldQuestionService::sendText($chatId,
                        'Не удалось проверить направление для онлайн-подбора. Напишите «Позвать менеджера», чтобы уточнить варианты.');
                }
                return true;
            }
            // The hotel intake can ask about dates before the first missing
            // search field. Only a verified adjacent city question disambiguates "any".
            if (($missing[0] ?? '') === 'city' && ProjectConfig::projectId() === 'anytour'
                && SourceHandlingService::qualifyingTurn($chatId) && MaxSearchApi::getEditMode($chatId) === ''
                && ($choice = DepartureCityResolver::flexibleAnswer($plainText)) !== null
                && ($options = self::departureReply(SourceHandlingService::recentDialogueContext($chatId), $choice)) !== null
                && ($input = ConversationRecorder::solInputId($chatId)) !== null) {
                if (!ConversationRecorder::solTurnCurrent($chatId, $input)) return true;
                MissingFieldQuestionService::send($chatId, 'city', $options + ['sol_input'=>$input]);
                return true;
            }
            // Do not infer a destination or select a departure from two explicit
            // alternatives. Clarify only while the departure question is current.
            if (($missing[0] ?? '') === 'city'
                && ($cities = DepartureCityResolver::resolveFieldAlternatives($text)) !== []
                && (count($cities) === 2 || (ProjectConfig::projectId() === 'anytour'
                    && MaxSearchApi::getEditMode($chatId) === '' && !V2EarlyActionHandler::isExplicitManagerRequest($plainText)))) {
                MissingFieldQuestionService::send($chatId, 'city', ['departure_alternatives'=>true,
                    'known_departure'=>count($cities) === 1 ? $cities[0]['city'] : null]);
                return true;
            }
            // Handle alternatives before any geographic resolver or model can commit a single place.
            if (in_array('country', $missing, true)
                && MaxSearchApi::getEditMode($chatId) === '' && ProjectConfig::projectId() === 'anytour'
                && (($missing[0] ?? '') === 'country'
                    || (($missing[0] ?? '') === 'city' && SourceHandlingService::wantsAnotherHotel($chatId)))) {
                $list = in_array($platform, ['max','telegram'], true) && DestinationResolver::isDestinationList($plainText);
                if ($list || DestinationResolver::isDestinationPair($plainText)) {
                    $input = is_callable([ConversationRecorder::class, 'solInputId']) ? ConversationRecorder::solInputId($chatId) : null;
                    if ($input !== null && !ConversationRecorder::solTurnCurrent($chatId, $input)) return true;
                    if ($list) {
                        MissingFieldQuestionService::sendForDestinationList($chatId, $missing, $input);
                    } else {
                        MissingFieldQuestionService::send($chatId, 'country', ['destination_alternatives'=>true, 'sol_input'=>$input]);
                    }
                    return true;
                }
                if ($missing[0] === 'country' && in_array($platform, ['max','telegram'], true)
                    && self::destinationFollowUp($chatId, $plainText, $missing, $message['message_id'])) return true;
            }
            $collectPlace = in_array($platform, ['max','telegram'], true)
                && ProjectConfig::projectId() === 'anytour' && MaxSearchApi::getEditMode($chatId) === ''
                && is_callable([DestinationResolver::class, 'tripResort']);
            if ($collectPlace && ($missing[0] ?? '') === 'adults' && DestinationResolver::requestedResort($plainText)) {
                $input = is_callable([ConversationRecorder::class,'solInputId']) ? ConversationRecorder::solInputId($chatId) : null;
                if ($input !== null && !ConversationRecorder::solTurnCurrent($chatId, $input)) return true;
                $place = DestinationResolver::refineCountry($chatId, $plainText);
                if ($place !== '') {
                    NeedProgressionService::advance($chatId, ['confirmed_resort'=>$place,
                        'ask_party'=>in_array('children', $missing, true), 'sol_input'=>$input]);
                    return true;
                }
            }
            $tripRequest = false;
            $departure = DepartureCityResolver::resolveAndStore($chatId, $text, ($missing[0] ?? '') === 'city');
            if (!empty($departure['field_answer'])) {
                NeedProgressionService::advance($chatId);
                return true;
            }
            // A confirmed compound field answer contains only departure and
            // trip facts. None of it selects a holiday destination. Other
            // collectors still receive the full date, duration and party text.
            if (!isset($departure['remaining_text'])) {
                $destinationText = $text;
                if (!empty($departure['matched'])
                    && (MaxSearchApi::getAiSearchContext($chatId)['city'] ?? null) === $departure['city']) {
                    // Exclude only the confirmed departure clause. Keep an
                    // explicit destination and all other request text intact.
                    $destinationText = preg_replace(
                        '/(?:^|\s)(?:с\s+вылетом\s+из|вылет(?:ом)?\s+из|из)\s+'
                            . preg_quote($departure['matched'], '/') . '(?=$|[\s,.;!?])/ui',
                        ' ', $text
                    ) ?? $text;
                }
                DestinationAreaResolver::resolveAndStore($chatId, $destinationText);
                $destinationAnswer = $destinationText === $text
                    ? ($missing[0] ?? '') === 'country' && ProjectConfig::projectId() === 'anytour'
                    : $collectPlace && in_array('country', $missing, true);
                $destination = DestinationResolver::resolveAndStore($chatId, $destinationText,
                    destinationAnswer: $destinationAnswer, collectTrip: $collectPlace);
                $tripRequest = !empty($destination['trip_resort_confirmed']);
            }

            $shadowV2 = AiShadowObserver::observe($chatId, $text);
            if (V2EarlyActionHandler::handle($chatId, $message, $shadowV2)) return true;
            // A route catalogue cannot verify flights or today's prices. Sol
            // handles discovery and uncertainty, the resolver stays a fallback.
            $sol = is_callable([AiInvocationService::class,'solDialogueEligible'])
                && AiInvocationService::solDialogueEligible($chatId);
            if ($sol && ($missing[0] ?? '') === 'country'
                && preg_match('/\A(?:пока\s+)?не\s+знаю[.!…]*\z/ui',$plainText)) {
                return self::solAdvice($chatId,$plainText,false,true) ?? true;
            }
            if (!$sol && DepartureRouteAdviceHandler::handle($chatId, $text)) return true;
            if ($tripRequest || isset($departure['remaining_text']) || !AiShortAnswerHandler::handle($message, $chatId)) {
                AiMessageHandler::handle($message, $chatId, $departure, $missing, $tripRequest);
            }
            return true;
        }

        if (in_array((int)$status, [MaxSearchApi::$statusChild, MaxSearchApi::$statusAge, MaxSearchApi::$statusStars,
                MaxSearchApi::$statusMeal, MaxSearchApi::$statusNights, MaxSearchApi::$statusDate], true)
            && MaxSearchApi::getEditMode($chatId) === ''
            && AiShortAnswerHandler::handlePartyCorrection($chatId, $plainText)) return true;
        // Even while a button form is open, a question or refusal isn't
        // a malformed field value. Never treat a phone step as free text.
        if (in_array((int)$status, [MaxSearchApi::$statusCityChoose, MaxSearchApi::$statusContryChoose,
            MaxSearchApi::$statusAdults, MaxSearchApi::$statusChild, MaxSearchApi::$statusAge, MaxSearchApi::$statusStars,
            MaxSearchApi::$statusMeal, MaxSearchApi::$statusNights, MaxSearchApi::$statusDate], true)
            && preg_match('/[?？]|\b(?:подскажите|объясните|почему|зачем|отстаньте|хватит|стоп|не надо|не хочу продолжать)\b/iu',$plainText)) {
            $handled = self::solAdvice($chatId,$plainText,false,true);
            if ($handled !== null) return $handled;
        }
        StateMessageHandler::handle($message, $chatId, $status);
        return true;
    }

    /** A bare count after a shared-needs question is not a day of the pending month. */
    private static function destinationFollowUp($chatId, string $text, array $missing, string $externalId): bool
    {
        $number = preg_match('/\A\d{1,2}[.!]?\z/uD', $text);
        $age = preg_match('/\A\d{1,2}\h*(?:лет|года?)[.!]?\z/iuD', $text);
        $children = preg_match('/\A(?:\d\h*(?:реб[её]н(?:ок|ка)|детей)|без детей|детей нет|нет)[.!]?\z/iuD', $text);
        $single = $number || $age || $children;
        if (!$single && ($details = NeedValueResolver::labelledTripDetails($text)) === null) return false;
        if ($externalId === '' || !is_callable([ConversationRecorder::class,'followsDestinationQuestion'])) return false;
        $input = ConversationRecorder::solInputId($chatId);
        if ($input === null) return false;
        [$field, $options] = MissingFieldQuestionService::destinationListPrompt($chatId, $missing);
        if ($field === 'country' || ($age && $field !== 'child_ages')
            || ($children && !in_array($field, ['children','child_ages'], true))) return false;
        $questions = [MissingFieldQuestionService::question($field, $options)];
        if ($field === 'adults' && $options['ask_party']) {
            $questions[] = MissingFieldQuestionService::question($field, $options + ['clarify_count'=>true]);
        }
        if (!ConversationRecorder::followsDestinationQuestion($chatId, $input, $externalId, $questions)) return false;
        if (!ConversationRecorder::solTurnCurrent($chatId, $input)) return true;

        if (!$single) {
            if (isset($details['adults']) && ($field !== 'adults' || !$options['ask_party'])) return false;
            if (isset($details['nights']) && $field !== 'nights' && !($field === 'adults' && $options['ask_nights'])) return false;
            NeedApplicationService::applyParameters($chatId, $details);
        } elseif ($field === 'adults' && $options['ask_party']) {
            MissingFieldQuestionService::send($chatId, $field, $options + ['sol_input'=>$input, 'clarify_count'=>true]);
            return true;
        } else {
            $needs = MaxSearchApi::getAiSearchContext($chatId);
            $knownChildren = (int)($needs['children'] ?? 0);
            // A repeated headcount is not an age. Leave a changed party to the correction flow.
            if ($children && $field === 'child_ages') {
                if (NeedValueResolver::resolve('children', $text)['value'] !== $knownChildren) return false;
            } else {
                NeedApplicationService::resolveAndApply($chatId, $field, $text, ['children'=>$knownChildren]);
            }
        }
        NeedProgressionService::advance($chatId, ['sol_input'=>$input, 'destination_list'=>true]);
        return true;
    }

    /** Accept adjacent turns only. Never reuse a list across a different question or a quoted reply. */
    private static function departureReply(array $recent, array $choice): ?array
    {
        if (isset($recent['reply_to']) || empty($recent['messages'])) return null;
        $messages = $recent['messages'];
        $last = array_pop($messages);
        $assistant = $last['role'] === 'assistant';
        if ($assistant && MissingFieldQuestionService::asksDeparture($last['text'])) return $choice;
        if (empty($choice['flexible_departure'])) return null;

        // The second message may arrive before the list clarification is delivered.
        $list = $assistant ? array_pop($messages) : $last;
        if (($list['role'] ?? '') !== 'customer') return null;
        $previous = DepartureCityResolver::flexibleAnswer($list['text']);
        if (empty($previous['departure_choices'])) return null;
        if ($assistant) {
            if ($last['text'] !== MissingFieldQuestionService::question('city',$previous)) return null;
        } else {
            $prompt = array_pop($messages);
            if (($prompt['role'] ?? '') !== 'assistant' || !MissingFieldQuestionService::asksDeparture($prompt['text'])) return null;
        }
        return $choice + $previous;
    }

    public function handleIncomingCallback(array $incoming): bool
    {
        $query = self::queryEnvelope($incoming);
        if (empty($query['from']['id'])) return false;
        $controller = new CallbackController();
        return $controller->handle($query);
    }

    public function handleIncomingContact(array $incoming): bool
    {
        $chatId = $incoming['user']['chat_id'] ?? 0;
        $phone = trim((string)($incoming['contact_phone'] ?? ''));
        if (!$chatId || $phone === '') return false;
        if (MaxSearchApi::getCurentStatus($chatId) != MaxSearchApi::$statusPhone) return false;

        $ok = MaxSearchApi::savePhone($chatId, $phone);
        if ($ok) {
            MaxSearchApi::deleteAllStatus($chatId);
            DialogueView::channelOffer($chatId, true);
            return true;
        }

        IntegrationRegistry::messenger()->send(
            $chatId,
            'Не получилось сохранить номер. Попробуйте отправить контакт ещё раз.'
        );
        return true;
    }

    public static function messageEnvelope(array $incoming): array
    {
        $user = (array)($incoming['user'] ?? []);
        return [
            'message_id' => (string)($incoming['message_id'] ?? ''),
            'chat' => ['id' => $user['chat_id'] ?? 0],
            'from' => [
                'id' => $user['chat_id'] ?? 0,
                'first_name' => (string)($user['first_name'] ?? ''),
                'last_name' => (string)($user['last_name'] ?? ''),
                'username' => (string)($user['username'] ?? ''),
            ],
            'text' => (string)($incoming['text'] ?? ''),
            '_platform' => (string)($incoming['platform'] ?? ''),
        ];
    }

    public static function queryEnvelope(array $incoming): array
    {
        $user = (array)($incoming['user'] ?? []);
        return [
            'from' => [
                'id' => $user['chat_id'] ?? 0,
                'first_name' => (string)($user['first_name'] ?? ''),
                'last_name' => (string)($user['last_name'] ?? ''),
                'username' => (string)($user['username'] ?? ''),
            ],
            'data' => (string)($incoming['callback_data'] ?? ''),
            '_platform' => (string)($incoming['platform'] ?? ''),
        ];
    }

    /** A question about a result is not permission to change the search or repeat a handoff. */
    private static function solAdvice($chatId, string $text, bool $check, bool $adviceOnly = false): ?bool
    {
        if (!is_callable([AiInvocationService::class, 'solDialogueEligible'])
            || !AiInvocationService::solDialogueEligible($chatId)) return null;
        $input = ConversationRecorder::solInputId($chatId);
        if ($input === null) return null;
        if (!ConversationRecorder::solTurnCurrent($chatId, $input)) return true;
        $context = MaxSearchApi::getAiSearchContext($chatId);
        $context['_advice_only'] = true;
        if ($check) $context['_summary_open'] = true;
        if (ConversationRecorder::takeSolText($chatId,$input) === null) return true;
        try {
            $answer = AiInvocationService::invoke('SHORT_AI', $chatId, $text, $context);
        } catch (Throwable $ignored) {
            $answer = [];
        }
        if (!ConversationRecorder::solTurnCurrent($chatId, $input)) return true;
        if (($answer['sol_dialogue'] ?? false) !== true || !empty($answer['_error'])
            || !in_array($answer['intent'] ?? null, ['question','stop'], true)) {
            if (!$adviceOnly) return null;
            $answer = ['intent'=>'question','reply'=>''];
        }
        require_once __DIR__.'/SolDialogueText.php';
        $stop = $answer['intent'] === 'stop';
        $reply = SolDialogueText::reply(is_string($answer['reply'] ?? null) ? $answer['reply'] : '',
            $stop, $text, (string)(SourceHandlingService::sourcePostContext($chatId)['text'] ?? ''),
            $check && SolDialogueText::asksHowToBuy($text));
        if (!ConversationRecorder::solTurnCurrent($chatId, $input)) return true;
        if ($reply === '' && $adviceOnly) {
            $reply = 'Сейчас не получилось ответить. Параметры не изменены.';
        }
        if ($reply === '') return null;
        $kind = $reply === trim(is_string($answer['reply'] ?? null) ? $answer['reply'] : '')
            ? ($stop ? 'sol_stop' : 'sol_advice') : 'local_fallback';
        if ($check && !$stop) return DialogueView::checkTextGuidance($chatId, $reply, $input, $kind);
        ConversationRecorder::expectSolReply($chatId,$input,$reply,$kind);
        return (bool)IntegrationRegistry::messenger()->send($chatId, $reply);
    }

    public static function objectionReply(string $text): ?string
    {
        if (!preg_match('/^(?:дорого|очень дорого|дороговато|слишком дорого)[.!? ]*$/ui', trim($text))) {
            return null;
        }
        return "Можно посмотреть варианты дешевле: сдвинуть даты, сократить поездку, снизить категорию отеля или выбрать другое направление.\n\nЕсли параметры уже собраны, нажмите «Изменить параметры» в сообщении с итогами.";
    }

    public static function isCheckPriceQuestion(string $text): bool
    {
        // A whole, bounded price inquiry is not permission to amend saved needs.
        return preg_match('/\A(?:цена|какая\s+цена|стоимость|какая\s+стоимость|сколько\s+стоит(?:\s+(?:этот\s+)?отель)?|(?:хочу\s+узнать|подскажите|уточните)\s+(?:цену|стоимость)(?:\s+(?:тура|отеля))?)[.!?… ]*\z/ui', trim($text)) === 1;
    }

    public static function isCheckHotelInterest(string $text): bool
    {
        $text = trim($text);
        if ($text === '' || strlen($text) > 160 || preg_match('/\d/u', $text)) return false;
        return preg_match('/\A(?:отель|гостиница)\s+[\p{L}][\p{L}\s\'"().-]{1,90}[.!?… ]*\z/ui', $text) === 1
            || preg_match('/\A(?:интересует|хочу|можно|покажите|рассмотрите|посмотрите)\s+(?:именно\s+)?(?:этот|данный|конкретный)\s+отель[.!?… ]*\z/ui', $text) === 1;
    }

    private static function resetDialogueSafe($chatId, string $platform): void
    {
        try {
            self::resetDialogue($chatId);
        } catch (\Throwable $e) {
            DiagnosticLogger::error('dialogue', 'reset_failed', [
                'platform'=>$platform,
                'error'=>$e->getMessage(),
            ], $chatId);
            if ($platform !== 'telegram') throw $e;
        }
    }

    private static function resetDialogue($chatId): void
    {
        MaxSearchApi::cancelToursFollowup($chatId);
        MaxSearchApi::deleteAllStatus($chatId);
        MaxSearchApi::setEditMode($chatId, '');
        EditFlowService::clearSnapshot($chatId);
        AiDateHandler::clear($chatId);
        AiShadowObserver::clear($chatId);
        DestinationResolver::clear($chatId);
    }
}
