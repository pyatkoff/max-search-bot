<?php
require_once __DIR__ . '/IntegrationRegistry.php';
require_once __DIR__ . '/ConversationStateRepository.php';
require_once __DIR__ . '/MissingFieldQuestionService.php';
require_once __DIR__ . '/ButtonFactory.php';
require_once __DIR__ . '/CallbackGeneration.php';
require_once __DIR__ . '/CalendarViewModel.php';
require_once __DIR__ . '/ManagerRequestService.php';
require_once __DIR__ . '/PostTourService.php';
require_once __DIR__ . '/SearchDateSummary.php';
require_once __DIR__ . '/ChannelOfferService.php';
require_once __DIR__ . '/TripSummaryProjection.php';
require_once __DIR__ . '/../contracts/OutboundMetadataMessengerInterface.php';

class DialogueView
{
    public static function start($chatId, array $entryMeta = []): bool
    {
        $buttons = self::searchModeButtons();
        $text = "🌴 <b>Давайте найдём ваш отдых</b>\n\nМожно описать пожелания своими словами — или пройти короткий подбор по шагам.";
        $channelUrl = ChannelOfferService::startUrl($entryMeta);
        if ($channelUrl !== '') {
            // Owner-selected copy from /new/max2/; the search action keeps subscription optional.
            $text = "<b>🔥 Горящие туры и лучшие предложения AnyTour</b>\n\n"
                . "Подпишитесь на канал горящих туров от AnyTour, чтобы первыми получать:\n"
                . "• выгодные туры и акции;\n"
                . "• подборки по популярным направлениям;\n"
                . "• предложения с удобными вылетами.\n\n"
                . "Нажмите кнопку ниже чтобы подписаться 👇";
            $buttons = ButtonFactory::rows(
                ButtonFactory::row(ButtonFactory::url('🔥 Подписаться на канал', $channelUrl))
            );
        }
        $ok = self::sendAndStatus($chatId,
            $text,
            $buttons,
            MaxSearchApi::$statusStart,
            false
        );
        if ($ok && $channelUrl !== '') {
            try { MaxSearchApi::funnelLog($chatId, 'channel_offer_start', ['variant'=>'subscription_first']); } catch (Throwable $e) {}
            try { MaxSearchApi::funnelLog($chatId, 'subscription_first_offer', []); } catch (Throwable $e) {}
            try { MaxSearchApi::scheduleSearchIntroFollowup($chatId, 60); } catch (Throwable $e) {}
        }
        return $ok;
    }

    public static function delayedSearchIntro($chatId): bool
    {
        $ok = (bool)IntegrationRegistry::messenger()->sendWithButtons(
            $chatId,
            "🔎 <b>Хотите подобрать тур?</b>\n\nПросто напишите пожелания обычным сообщением — например: «Турция в октябре, 2 взрослых, 7–9 ночей».\n\nИли нажмите кнопку ниже.",
            ButtonFactory::rows(ButtonFactory::row(ButtonFactory::callback('🔎 Подобрать тур', 'search_options')))
        );
        if ($ok) {
            try { MaxSearchApi::funnelLog($chatId, 'search_followup_shown', ['variant'=>'subscription_first']); } catch (Throwable $e) {}
        }
        return $ok;
    }

    private static function searchModeButtons(): array
    {
        return ButtonFactory::rows(
            ButtonFactory::row(ButtonFactory::callback('✨ Подобрать с AI', 'ai_start')),
            ButtonFactory::row(ButtonFactory::callback('🧭 Подобрать по шагам', 'start_search'))
        );
    }

    public static function searchOptions($chatId): bool
    {
        // Presentation only: keep the start boundary, saved data and immediate AI text path.
        return (bool)IntegrationRegistry::messenger()->sendWithButtons(
            $chatId,
            "🌴 <b>Как будем подбирать тур?</b>\n\nВыберите удобный вариант или просто напишите пожелания — я помогу с подбором.",
            self::searchModeButtons()
        );
    }

    public static function aiStart($chatId): bool
    {
        MaxSearchApi::deletePrevMessage($chatId);
        // Keep AI mode focused. The canonical start/chooser already owns the wizard action;
        // duplicating it here leaves two active buttons for the same start_search action after restart.
        $buttons = [];
        return self::sendAndStatus($chatId,
            "Опишите поездку одним сообщением или несколькими.\n\nНапример: «Хотим из Москвы в Турцию в конце сентября, 2 взрослых и ребёнок 6 лет, 9–11 ночей, отель от 4★, всё включено».\n\nЯ уточню только то, чего не хватает.",
            $buttons,
            MaxSearchApi::$statusAi,
            false
        );
    }

    /** Specialized source entries bypass the ordinary start; retain the existing trip. */
    public static function prepareSourceTrip($chatId): void
    {
        $status = MaxSearchApi::getCurentStatus($chatId);
        if ($status === false) {
            MaxSearchApi::setStatus($chatId, MaxSearchApi::$statusStart);
        } elseif ($status > 0) {
            ConversationStateRepository::restoreSourceStartBoundary(
                $chatId, (int)MaxSearchApi::$statusStart, (int)MaxSearchApi::$statusAi, (int)MaxSearchApi::$statusCheck,
                [(int)MaxSearchApi::$statusCityChoose,(int)MaxSearchApi::$statusContryChoose,
                    (int)MaxSearchApi::$statusAdults,(int)MaxSearchApi::$statusChild,(int)MaxSearchApi::$statusAge,
                    (int)MaxSearchApi::$statusStars,(int)MaxSearchApi::$statusMeal,(int)MaxSearchApi::$statusNights,
                    (int)MaxSearchApi::$statusDate,(int)MaxSearchApi::$statusPhone]
            );
        }
    }

    /** Start only the source-specific qualification; retain all saved needs. */
    public static function sourceQualificationStart($chatId,array $missing,bool $greet=true,string $hotelName='',array $hotelChoice=[],string $trigger=''): bool
    {
        require_once __DIR__.'/SourceQualificationPrompt.php';
        self::prepareSourceTrip($chatId);
        // Delivery failure must not leave the next real reply on an old check
        // surface. This changes mode, never resets or replaces the collected trip.
        MaxSearchApi::setStatus($chatId,MaxSearchApi::$statusAi);
        $tripDates = in_array('nights', $missing, true) && MissingFieldQuestionService::hasTripDates($chatId);
        $send = static function(string $text, array $buttons) use ($chatId, $trigger, $missing): bool {
            require_once __DIR__.'/NativeReviewEvidence.php';
            $metadata = NativeReviewEvidence::sourceStart($text,$trigger,$missing);
            foreach ($buttons as $row) {
                if (in_array('source_choice_manager', array_column($row,'callback_data'), true)) {
                    $metadata['manager_offer_button'] = true;
                    break;
                }
            }
            return self::sendButtons($chatId,$text,$buttons,$metadata);
        };
        if (!empty($hotelChoice['entry_return'])) {
            if ($hotelChoice['choice'] === 'same' && in_array('date', $missing, true)) {
                require_once __DIR__.'/PendingMonthStore.php';
                $period = PendingMonthStore::get($chatId)['departure_choice'] ?? [];
                $key = SourceHotelIntentService::periodKey($hotelChoice, $period);
                if ($key !== '') {
                    require_once __DIR__.'/MissingFieldQuestionService.php';
                    return MissingFieldQuestionService::sendPeriodButtons($chatId,$period,$key);
                }
            }
            $buttons = SourceHotelIntentService::buttons($hotelChoice);
            $buttons[] = [['text'=>'Позвать менеджера','callback_data'=>'source_choice_manager']];
            return $send(
                SourceQualificationPrompt::returnText($missing, $hotelName, $hotelChoice['choice'], $hotelChoice['saved_needs'] ?? [], $tripDates), $buttons);
        }
        if (($hotelChoice['choice'] ?? '') === 'pending') {
            require_once __DIR__.'/SourceHotelIntentService.php';
            return $send(
                SourceQualificationPrompt::choiceText($hotelName, $greet),
                SourceHotelIntentService::buttons($hotelChoice));
        }
        $text = ($hotelChoice['choice'] ?? '') === 'other' && in_array('country', $missing, true)
            ? 'Куда хотите поехать?' : SourceQualificationPrompt::text($missing,$hotelName,$greet,$tripDates);
        if (!empty($hotelChoice['changed_hotel'])) $text = 'Подберём другой отель. '.$text;
        return $send($text,
            [[['text'=>'Позвать менеджера','callback_data'=>'source_choice_manager']]]
        );
    }

    public static function city($chatId): bool
    {
        MaxSearchApi::deletePrevMessage($chatId);
        require_once __DIR__ . '/DepartureSuggestionService.php';
        $suggestion = DepartureSuggestionService::forChat($chatId);
        if ($suggestion !== []) {
            $buttons = self::departureSuggestionButtons($suggestion, 'pick_city_');
            $buttons[] = ButtonFactory::row(ButtonFactory::callback('🔎 Другой город','pick_city_other'));
            $buttons[] = ButtonFactory::row(ButtonFactory::callback('🚗 Без перелёта','pick_city_99'));
            return self::sendAndStatus($chatId,
                "✈️ <b>Откуда вылетаете?</b>\n\nМожно выбрать один из этих городов или указать другой.",
                $buttons, MaxSearchApi::$statusCityChoose, false);
        }
        $buttons = ButtonFactory::rows(
            ButtonFactory::row(ButtonFactory::callback('Москва','pick_city_1'), ButtonFactory::callback('Санкт-Петербург','pick_city_5')),
            ButtonFactory::row(ButtonFactory::callback('Казань','pick_city_10'), ButtonFactory::callback('Красноярск','pick_city_12')),
            ButtonFactory::row(ButtonFactory::callback('🔎 Другой город','pick_city_other')),
            ButtonFactory::row(ButtonFactory::callback('🚗 Без перелёта','pick_city_99'))
        );
        return self::sendAndStatus($chatId,"✈️ <b>Откуда вылетаете?</b>\n\nШаг 1 из 7 · Выберите город или введите его вручную.",$buttons,MaxSearchApi::$statusCityChoose,false);
    }

    /** The buttons confirm an actual departure; displaying them never fills the city. */
    public static function departureSuggestion($chatId, array $suggestion, ?string $question = null, ?string $input = null): bool
    {
        $buttons = self::departureSuggestionButtons($suggestion, 'departure_suggest_');
        $buttons[] = ButtonFactory::row(ButtonFactory::callback('🔎 Другой город','departure_suggest_other'));
        $text = $question ?? MissingFieldQuestionService::DEPARTURE_SUGGESTION;
        if ($question !== null && $input !== null) ConversationRecorder::expectSolReply($chatId,$input,$text,'sol_question');
        return IntegrationRegistry::messenger()->sendWithButtons($chatId, $text, $buttons);
    }

    private static function departureSuggestionButtons(array $suggestion, string $prefix): array
    {
        $buttons = [];
        foreach ((array)($suggestion['candidates'] ?? []) as $candidate) {
            $buttons[] = ButtonFactory::row(ButtonFactory::callback((string)$candidate['name'], $prefix . $candidate['id']));
        }
        return $buttons;
    }

    public static function cityOther($chatId): bool
    {
        MaxSearchApi::deletePrevMessage($chatId);
        $buttons = ButtonFactory::rows(ButtonFactory::row(ButtonFactory::back('back_pick_city')));
        return self::sendAndStatus($chatId,"✈️ <b>Введите город вылета</b>\n\nНапример: Самара, Уфа или Новосибирск.",$buttons,MaxSearchApi::$statusCityChoose,false);
    }

    public static function country($chatId): bool
    {
        MaxSearchApi::deletePrevMessage($chatId);
        $buttons = ButtonFactory::rows(
            ButtonFactory::row(ButtonFactory::callback('🇹🇷 Турция','pick_country_4'), ButtonFactory::callback('🇪🇬 Египет','pick_country_1')),
            ButtonFactory::row(ButtonFactory::callback('🇹🇭 Таиланд','pick_country_2'), ButtonFactory::callback('🇦🇪 ОАЭ','pick_country_9')),
            ButtonFactory::row(ButtonFactory::callback('🏝 Мальдивы','pick_country_8'), ButtonFactory::callback('🇱🇰 Шри-Ланка','pick_country_12')),
            ButtonFactory::row(ButtonFactory::callback('🔎 Другая страна','pick_country_other')),
            ButtonFactory::row(ButtonFactory::back('back_pick_city'))
        );
        return self::sendAndStatus($chatId,"🌍 <b>Куда хотите поехать?</b>\n\nШаг 2 из 7 · Выберите популярное направление или введите своё.",$buttons,MaxSearchApi::$statusContryChoose,false);
    }

    public static function adults($chatId): bool
    {
        MaxSearchApi::deletePrevMessage($chatId);
        $buttons = ButtonFactory::rows(
            ButtonFactory::row(ButtonFactory::callback('1 взрослый','adults_1'), ButtonFactory::callback('2 взрослых','adults_2')),
            ButtonFactory::row(ButtonFactory::callback('3 взрослых','adults_3'), ButtonFactory::callback('4 взрослых','adults_4')),
            ButtonFactory::row(ButtonFactory::callback('5 взрослых','adults_5'), ButtonFactory::callback('6 взрослых','adults_6')),
            ButtonFactory::row(ButtonFactory::back('back_pick_country'))
        );
        return self::sendAndStatus($chatId,"👥 <b>Кто едет?</b>\n\nШаг 3 из 7 · Сколько будет взрослых туристов?",$buttons,MaxSearchApi::$statusAdults,false);
    }

    public static function children($chatId): bool
    {
        MaxSearchApi::deletePrevMessage($chatId);
        $buttons = ButtonFactory::rows(
            ButtonFactory::row(ButtonFactory::callback('Без детей','child_0')),
            ButtonFactory::row(ButtonFactory::callback('1 ребёнок','child_1'), ButtonFactory::callback('2 ребёнка','child_2'), ButtonFactory::callback('3 ребёнка','child_3')),
            ButtonFactory::row(ButtonFactory::back('back_adults'))
        );
        return self::sendAndStatus($chatId,"👨‍👩‍👧 <b>Будут дети?</b>\n\nЕсли да — укажите количество. Возраст спросим следующим сообщением.",$buttons,MaxSearchApi::$statusChild,false);
    }

    public static function childAges($chatId, int $children = 1): bool
    {
        MaxSearchApi::deletePrevMessage($chatId);
        $buttons = ButtonFactory::rows(ButtonFactory::row(ButtonFactory::back('back_child')));
        $text = $children === 1
            ? "🧒 <b>Сколько лет ребёнку?</b>\n\nВведите возраст числом, например: 6"
            : "🧒 <b>Сколько лет детям?</b>\n\nВведите {$children} возраста через пробел или запятую, например: 3, 7";
        return self::sendAndStatus($chatId,$text,$buttons,MaxSearchApi::$statusAge,false);
    }

    public static function stars($chatId): bool
    {
        MaxSearchApi::deletePrevMessage($chatId);
        $buttons = ButtonFactory::rows(
            ButtonFactory::row(ButtonFactory::callback('5★','star_5'), ButtonFactory::callback('от 4★','star_4')),
            ButtonFactory::row(ButtonFactory::callback('от 3★','star_3'), ButtonFactory::callback('от 2★','star_2')),
            ButtonFactory::row(ButtonFactory::callback('Не важно','star_1')),
            ButtonFactory::row(ButtonFactory::back('back_child'))
        );
        return self::sendAndStatus($chatId,"🏨 <b>Какой уровень отеля рассматриваете?</b>\n\nШаг 4 из 7 · Укажите минимальную категорию.",$buttons,MaxSearchApi::$statusStars,false);
    }

    public static function calendar($chatId, $month, $year): bool
    {
        MaxSearchApi::deletePrevMessage($chatId);
        $model = CalendarViewModel::build($month, $year);
        $buttons = CalendarViewModel::buttons($model);
        return self::sendAndStatus(
            $chatId,
            "📅 <b>Когда хотите вылететь?</b>\n\nШаг 7 из 7 · Выберите дату вылета. Поиск откроется на эту дату; если даты можно сдвигать, напишите об этом отдельно.",
            $buttons,
            MaxSearchApi::$statusDate,
            false
        );
    }

    public static function check($chatId, ?string $budgetQuestion = null): bool
    {
        $missing = MaxSearchApi::getAiMissingFields($chatId,true);
        if ($missing !== []) {
            MissingFieldQuestionService::sendForMissing($chatId, $missing);
            return false;
        }
        MaxSearchApi::funnelLog($chatId,'search_ready');
        MaxSearchApi::deletePrevMessage($chatId);
        $savedData = MaxSearchApi::getSavedData($chatId);
        $selectedDate = $savedData[MaxSearchApi::$statusDate] ?? null;
        $summaryData = $savedData;
        $summaryData[MaxSearchApi::$statusDate] = null;
        $summary = MaxSearchApi::formatSavedData($summaryData);
        $summary = SearchDateSummary::replaceDateLine($summary, $selectedDate);
        $outsideWindow = false;
        if (isset(MaxSearchApi::$statusContryChoose, $savedData[MaxSearchApi::$statusContryChoose])
            && is_callable([DestinationResolver::class, 'summaryResort'])) {
            $resort = DestinationResolver::summaryResort($chatId, (int)$savedData[MaxSearchApi::$statusContryChoose]);
            if ($resort !== '') {
                $outsideWindow = !TourSearchHandoffService::inResortWindow($selectedDate);
                $summary[] = $outsideWindow
                    ? "Курорт — $resort. Дата вне периода поиска на сайте. Менеджер может проверить туры на эту дату."
                    : "Курорт — $resort. На сайте проверьте его в фильтрах.";
            }
        }
        $choice = class_exists('PendingMonthStore', false) ? PendingMonthStore::currentChoice($chatId, $selectedDate) : null;
        if (isset($choice['preview'])) {
            $dates = $choice['kind'] === 'either'
                ? "{$choice['from']} или {$choice['to']}"
                : "в любой день с {$choice['from']} по {$choice['to']}";
            $summary[] = "Для первого просмотра выбрана одна дата. Вам подходит вылет $dates.";
        }
        $generation = CallbackGeneration::token();
        $buttons = ButtonFactory::rows(
            ButtonFactory::row(ButtonFactory::callback('🔥 Показать туры',CallbackGeneration::wrap('show_tours',$generation))),
            ButtonFactory::row(ButtonFactory::callback('👩‍💼 Подобрать с менеджером',CallbackGeneration::wrap('manager_request',$generation))),
            ButtonFactory::row(ButtonFactory::callback('✏️ Изменить параметры',CallbackGeneration::wrap('edit_params',$generation)))
        );
        if ($outsideWindow) array_shift($buttons);
        $next = $budgetQuestion === null ? 'Что удобнее дальше?'
            : $budgetQuestion.' Бюджет можно не указывать и сразу перейти к просмотру.';
        if ($outsideWindow && $budgetQuestion !== null) $next = 'Можно уточнить варианты у менеджера или изменить параметры.';
        $text = "✅ <b>Готово! Проверьте параметры</b>\n\n" . implode("\n", $summary) . "\n\n" . $next;
        $metadata = TripSummaryProjection::metadata($summary);
        if (isset(MaxSearchApi::$statusContryChoose,$savedData[MaxSearchApi::$statusContryChoose])
            && preg_match('/\A✈️ .+ → \S/u',$summary[0]??'')===1) {
            $metadata['_review_summary_country'] = $savedData[MaxSearchApi::$statusContryChoose];
        }
        $ok = self::sendAndStatus($chatId,$text,$buttons,MaxSearchApi::$statusCheck,false,$metadata);
        if ($ok) {
            MaxSearchApi::saveLastValue($chatId, MaxSearchApi::$statusCheck, $generation);
            if ((string)MaxSearchApi::getEditMode($chatId) === 'menu') MaxSearchApi::setEditMode($chatId, '');
        }
        return $ok;
    }

    private static function searchGuidance($chatId, string $message): string
    {
        if (!isset(MaxSearchApi::$statusContryChoose) || !is_callable([DestinationResolver::class, 'getStored'])
            || !isset(DestinationResolver::getStored($chatId)['requested_resort'])) return $message;
        $saved = MaxSearchApi::getSavedData($chatId);
        $place = DestinationResolver::summaryResort($chatId, (int)($saved[MaxSearchApi::$statusContryChoose] ?? 0));
        if ($place === '') return $message;
        if (!TourSearchHandoffService::inResortWindow($saved[MaxSearchApi::$statusDate] ?? null)) {
            return "Место отдыха — $place. Дата вне периода поиска на сайте. В сообщении с итогами выберите «Подобрать с менеджером» или «Изменить параметры».";
        }
        return "Место отдыха — $place. На сайте проверьте его в фильтрах.\n\n".$message;
    }

    public static function checkTextGuidance($chatId, string $advice = '', ?string $input = null, string $kind = ''): bool
    {
        $message = $advice !== ''
            ? $advice . ($kind === 'sol_advice' ? '' : "\n\nПараметры пока не изменены.")
            : "Параметры пока не изменены.\n\nДля просмотра туров и цен по собранным условиям нажмите «Показать туры» в сообщении с итогами. Если интересует конкретный отель или нужна помощь с выбором — «Подобрать с менеджером». Чтобы изменить условия, используйте «Изменить параметры».";
        if ($input !== null) ConversationRecorder::expectSolReply($chatId,$input,$message,$kind);
        return (bool)IntegrationRegistry::messenger()->sendWithButtons(
            $chatId,
            $advice === '' ? self::searchGuidance($chatId, $message) : $message,
            ButtonFactory::rows(ButtonFactory::row(ButtonFactory::callback('✏️ Изменить параметры', 'edit_params')))
        );
    }

    public static function checkPriceGuidance($chatId): bool
    {
        return (bool)IntegrationRegistry::messenger()->send(
            $chatId,
            self::searchGuidance($chatId, "Чтобы посмотреть актуальные цены по собранным условиям, нажмите «Показать туры» в сообщении с итогами. Если нужна стоимость именно конкретного отеля, выберите «Подобрать с менеджером». Параметры поиска останутся без изменений.")
        );
    }

    public static function checkHotelInterestGuidance($chatId): bool
    {
        // The name in free text is not a verified catalogue identity/offer.
        // The existing check screen owns its original three actions.
        return (bool)IntegrationRegistry::messenger()->send(
            $chatId,
            self::searchGuidance($chatId, 'Поняла, вас интересует конкретный отель. Чтобы проверить именно его по вашим условиям, выберите «Подобрать с менеджером» в сообщении с итогами. Кнопка «Показать туры» откроет общий поиск по сохранённым условиям — наличие этого отеля пока не подтверждено.')
        );
    }

    public static function checkTourGuidance($chatId): bool
    {
        return (bool)IntegrationRegistry::messenger()->send(
            $chatId,
            self::searchGuidance($chatId, 'Посмотреть варианты по вашим условиям можно кнопкой «Показать туры» в сообщении с итогами. Если нужна помощь с выбором, нажмите «Подобрать с менеджером» там же.')
        );
    }

    public static function tourResults($chatId, array $model): bool
    {
        MaxSearchApi::deletePrevMessage($chatId);
        require_once __DIR__.'/NativeReviewEvidence.php';
        return self::sendButtons($chatId,(string)($model['text'] ?? ''),(array)($model['buttons'] ?? []),
            NativeReviewEvidence::searchResults($model));
    }

    public static function managerRequest($chatId, string $name = '', bool $fromTours = false, bool $outsideHours = false): bool
    {
        return self::sendManagerContactRequest(
            $chatId,
            $name,
            $fromTours,
            $outsideHours ? 'outside_hours_text' : 'text',
            true
        );
    }

    public static function managerPhoneFallback($chatId, bool $fromTours = false): bool
    {
        return self::sendManagerContactRequest($chatId, '', $fromTours, 'fallback_text', false);
    }

    private static function sendManagerContactRequest(
        $chatId,
        string $name,
        bool $fromTours,
        string $textKey,
        bool $deletePrevious
    ): bool {
        $model = ManagerRequestService::prepare($chatId, $name, $fromTours);
        if ($deletePrevious) MaxSearchApi::deletePrevMessage($chatId);
        $ok = IntegrationRegistry::messenger()->sendContactRequest(
            $chatId,
            (string)$model[$textKey],
            (string)$model['manual_callback'],
            (string)$model['back_callback']
        );
        if ($ok) MaxSearchApi::setStatus($chatId, MaxSearchApi::$statusPhone);
        return (bool)$ok;
    }

    public static function toursFollowup($chatId): bool
    {
        $model = PostTourService::followupModel();
        return (bool)IntegrationRegistry::messenger()->sendWithButtons($chatId, $model['text'], $model['buttons']);
    }

    public static function tourLinkHelp($chatId): bool
    {
        $model = PostTourService::linkHelpModel();
        return (bool)IntegrationRegistry::messenger()->sendWithButtons($chatId, $model['text'], $model['buttons']);
    }

    public static function afterToursQuestion($chatId): bool
    {
        MaxSearchApi::deletePrevMessage($chatId);
        $model = PostTourService::afterToursModel();
        return (bool)IntegrationRegistry::messenger()->sendWithButtons($chatId, $model['text'], $model['buttons']);
    }

    public static function channelOffer($chatId, bool $afterLead = false): bool
    {
        $model = PostTourService::channelOfferModel($chatId, $afterLead, ChannelOfferService::allowsRepeatOffer());
        return (bool)IntegrationRegistry::messenger()->sendWithButtons($chatId, $model['text'], $model['buttons']);
    }

    public static function manualCountry($chatId): bool
    {
        MaxSearchApi::deletePrevMessage($chatId);
        $buttons = ButtonFactory::rows(ButtonFactory::row(ButtonFactory::back('back_pick_country')));
        return self::sendAndStatus($chatId,"🌍 <b>Введите страну</b>\n\nНапишите название направления, которое хотите рассмотреть.",$buttons,MaxSearchApi::$statusContryChoose,false);
    }

    public static function manualNights($chatId): bool
    {
        MaxSearchApi::deletePrevMessage($chatId);
        $buttons = ButtonFactory::rows(ButtonFactory::row(ButtonFactory::back('back_nights')));
        return self::sendAndStatus($chatId,"🌙 <b>Введите количество ночей</b>\n\nНапример: 7 или диапазон 7-10.",$buttons,MaxSearchApi::$statusNights,false);
    }

    public static function manualPhone($chatId): bool
    {
        MaxSearchApi::deletePrevMessage($chatId);
        $buttons = ButtonFactory::rows(ButtonFactory::row(ButtonFactory::back('tours_checked')));
        return self::sendAndStatus($chatId,"📱 <b>Введите номер телефона</b>\n\nНапример: +71234567890",$buttons,MaxSearchApi::$statusPhone,false);
    }

    private static function sendAndStatus($chatId, string $text, array $buttons, $status, bool $deletePrevious = false, array $metadata = []): bool
    {
        if ($deletePrevious) MaxSearchApi::deletePrevMessage($chatId);
        $ok = self::sendButtons($chatId,$text,$buttons,$metadata);
        if ($ok) MaxSearchApi::setStatus($chatId,$status);
        return $ok;
    }

    private static function sendButtons($chatId, string $text, array $buttons, array $metadata): bool
    {
        $messenger = IntegrationRegistry::messenger();
        return $metadata && $messenger instanceof OutboundMetadataMessengerInterface
            ? $messenger->sendWithButtonsAndMetadata($chatId,$text,$buttons,$metadata)
            : (bool)$messenger->sendWithButtons($chatId,$text,$buttons);
    }
}
