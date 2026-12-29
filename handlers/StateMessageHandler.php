<?php
require_once dirname(__DIR__) . '/services/DialogueView.php';
require_once dirname(__DIR__) . '/services/WizardStepView.php';
require_once dirname(__DIR__) . '/services/EditFlowService.php';
require_once dirname(__DIR__) . '/services/IntegrationRegistry.php';
require_once dirname(__DIR__) . '/services/NeedValueResolver.php';
require_once dirname(__DIR__) . '/services/NeedApplicationService.php';
require_once dirname(__DIR__) . '/services/NeedProgressionService.php';
require_once dirname(__DIR__) . '/services/ExistingWizardStepApplicationService.php';
require_once dirname(__DIR__) . '/services/ChildAgeValueContract.php';
require_once dirname(__DIR__) . '/services/DialogueTransitionObserver.php';
require_once dirname(__DIR__) . '/services/DepartureCityResolver.php';
require_once dirname(__DIR__) . '/services/DepartureCityValueContract.php';
require_once dirname(__DIR__) . '/services/CountryValueContract.php';
require_once dirname(__DIR__) . '/services/DateParser.php';
require_once __DIR__ . '/AiDateHandler.php';
require_once __DIR__ . '/AiMessageHandler.php';

class StateMessageHandler
{
    public static function handle($message, $chat_id, $status)
    {
            // Adults is an independent early-return owner so the established
            // source-bounded contracts for the other wizard steps remain intact.
            if($status==MaxSearchApi::$statusAdults)
            {
                $adultText = (string)($message['text'] ?? '');
                // A tourist can answer the adults question with the whole party
                // composition. Do not commit only the adults fragment and then
                // ask again for child data that is already present in this turn.
                // The existing AI collector deterministically pre-seeds these
                // fields through NeedApplicationService before any external AI.
                if(self::shouldRoutePartyCompositionToAi($adultText))
                {
                    self::routeFreeTextToAi($message,$chat_id);
                    return;
                }

                $result = NeedApplicationService::resolveAndApplyExistingWizardStep(
                    $chat_id,
                    'adults',
                    $adultText,
                    (int)MaxSearchApi::$statusAdults
                );
                if(!empty($result['recognized']))
                {
                    if(empty($result['applied'])) return;
                    MaxSearchApi::showChildButtons($chat_id);
                }
                else
                    self::send($chat_id,"Не получилось определить количество взрослых. Напишите число от 1 до 6 — например: 2 или «двое».");
                return;
            }

            if($status==MaxSearchApi::$statusCityChoose)
            {
                $city = trim($message['text']);
                $cityRes =  MaxSearchApi::getCityByName($city);
                if(!$cityRes)
                {
                    $resolvedCity = DepartureCityResolver::resolveFieldValue($city);
                    if($resolvedCity)
                        $cityRes = ['ID' => $resolvedCity['city_id'], 'NAME' => $resolvedCity['city']];
                }
                if($cityRes)
                {
                    $cityId = DepartureCityValueContract::fromDirectoryId($cityRes["ID"] ?? null);
                    if($cityId === null) return;
                    if(!ExistingWizardStepApplicationService::apply(
                        $chat_id,
                        MaxSearchApi::$statusCityChoose,
                        $cityId,
                        true
                    )) return;
                    if(!EditFlowService::finishIfNeeded($chat_id,'city'))
                        MaxSearchApi::showCountryButtons($chat_id);
                }
                elseif(self::shouldRouteFreeTextToAi($city))
                {
                    self::routeFreeTextToAi($message,$chat_id);
                }
                else
                    self::send($chat_id,"Не нашла такой город вылета. Проверьте название или выберите один из предложенных вариантов.");

            }
            elseif($status==MaxSearchApi::$statusContryChoose)
            {
                $country = trim($message['text']);
                $countryRes =  MaxSearchApi::getCountryByName($country);
                if($countryRes)
                {
                    $countryId = CountryValueContract::fromDirectoryId($countryRes["ID"] ?? null);
                    if($countryId === null) return;
                    if(!ExistingWizardStepApplicationService::apply(
                        $chat_id,
                        MaxSearchApi::$statusContryChoose,
                        $countryId,
                        true
                    )) return;
                    if(!EditFlowService::finishIfNeeded($chat_id,'country'))
                        MaxSearchApi::showAdultsButtons($chat_id);
                }
                elseif(self::shouldRouteFreeTextToAi($country))
                {
                    self::routeFreeTextToAi($message,$chat_id);
                }
                else
                    self::send($chat_id,"Не нашла это направление в поиске. Проверьте название или выберите одну из популярных стран.");

            }
            elseif($status==MaxSearchApi::$statusChild)
            {
                $childText = (string)($message['text'] ?? '');
                // A tourist can naturally answer the child-count question with
                // count and age in one turn. Preserve the whole turn through the
                // existing collector instead of rejecting the extra age detail.
                if(self::shouldRouteChildDetailsToAi($childText))
                {
                    self::routeFreeTextToAi($message,$chat_id);
                    return;
                }

                $result = NeedApplicationService::resolveAndApplyExistingWizardStep(
                    $chat_id,
                    'children',
                    $childText,
                    (int)MaxSearchApi::$statusChild
                );
                if(!empty($result['recognized']))
                {
                    if(empty($result['applied'])) return;
                    $children = (int)$result['value'];

                    if($children===0)
                    {
                        if(!EditFlowService::finishIfNeeded($chat_id,'tourists'))
                            MaxSearchApi::showStarsButtons($chat_id);
                    }
                    else
                        MaxSearchApi::showAgeButtons($chat_id,$children);
                }
                else
                    self::send($chat_id,"Не получилось определить количество детей. Напишите «нет», «без детей» или число от 1 до 3.");

            }
            elseif($status==MaxSearchApi::$statusAge)
            {
                $childCount = (int)MaxSearchApi::getLastValue($chat_id,MaxSearchApi::$statusChild);
                $result = NeedApplicationService::resolveAndApplyExistingWizardStep(
                    $chat_id,
                    'child_ages',
                    (string)($message['text'] ?? ''),
                    (int)MaxSearchApi::$statusAge,
                    ['children'=>$childCount]
                );
                if(!empty($result['recognized']))
                {
                    if(empty($result['applied'])) return;
                    if(!EditFlowService::finishIfNeeded($chat_id,'tourists'))
                        MaxSearchApi::showStarsButtons($chat_id);
                }
                else
                {
                    if($childCount===1)
                        self::send($chat_id,"К сожалению возраст ребенка указан неверно. Пожалуйста, введите 1 число в диапазоне от 0 до 17.");
                    else
                        self::send($chat_id,"К сожалению возраст детей указан неверно. Пожалуйста, введите ".$childCount." числа через разделитель (пробел или запятая) в диапазоне от 0 до 17.");
                }

            }
            elseif($status==MaxSearchApi::$statusStars)
            {
                $starsText = (string)($message['text'] ?? '');
                $combinedStarsMeal = self::resolveCombinedStarsMeal($starsText);
                if($combinedStarsMeal !== [])
                {
                    $result = NeedApplicationService::resolveAndApplyExistingWizardStep(
                        $chat_id,
                        'stars',
                        $combinedStarsMeal['stars_text'],
                        (int)MaxSearchApi::$statusStars
                    );
                    if(empty($result['recognized']) || empty($result['applied'])) return;

                    $mealResult = NeedApplicationService::resolveAndApply(
                        $chat_id,
                        'meal',
                        $combinedStarsMeal['meal_text']
                    );
                    if(empty($mealResult['recognized']) || empty($mealResult['applied']))
                    {
                        if(!EditFlowService::finishIfNeeded($chat_id,'stars'))
                            WizardStepView::meal($chat_id);
                        return;
                    }

                    if(!EditFlowService::finishIfNeeded($chat_id,'stars'))
                        NeedProgressionService::advance($chat_id);
                    return;
                }

                $result = NeedApplicationService::resolveAndApplyExistingWizardStep(
                    $chat_id,
                    'stars',
                    $starsText,
                    (int)MaxSearchApi::$statusStars
                );
                if(!empty($result['recognized']))
                {
                    if(empty($result['applied'])) return;
                    if(!EditFlowService::finishIfNeeded($chat_id,'stars'))
                        WizardStepView::meal($chat_id);
                }
                else
                    self::send($chat_id,"Не получилось определить категорию отеля. Напишите от 1 до 5 звёзд — например: 4, «от 4★» или «не важно».");

            }
            elseif($status==MaxSearchApi::$statusMeal)
            {
                $result = NeedApplicationService::resolveAndApplyExistingWizardStep(
                    $chat_id,
                    'meal',
                    (string)($message['text'] ?? ''),
                    (int)MaxSearchApi::$statusMeal
                );
                if(!empty($result['recognized']))
                {
                    if(empty($result['applied'])) return;
                    if(!EditFlowService::finishIfNeeded($chat_id,'meal'))
                        WizardStepView::nights($chat_id);
                }
                else
                    self::send($chat_id,"Не получилось определить питание. Напишите, например: «всё включено», «завтрак», «полупансион», «полный пансион» или «не важно».");

            }
            elseif($status==MaxSearchApi::$statusNights)
            {
                $nightsText = (string)($message['text'] ?? '');
                $combinedNightsDate = self::resolveCombinedNightsDate($nightsText);
                if($combinedNightsDate !== [])
                {
                    $result = NeedApplicationService::resolveAndApplyExistingWizardStep(
                        $chat_id,
                        'nights',
                        $combinedNightsDate['nights'],
                        (int)MaxSearchApi::$statusNights
                    );
                    if(empty($result['recognized']) || empty($result['applied'])) return;

                    // Date is the next wizard value and does not exist yet, so the
                    // canonical upsert boundary is intentional here. It retains the
                    // existing AI/future-date policy instead of inventing a second
                    // date writer inside this handler.
                    $dateApplied = NeedApplicationService::applyParameters(
                        $chat_id,
                        ['date'=>$combinedNightsDate['date']]
                    );
                    if(!empty($dateApplied['date']))
                    {
                        AiDateHandler::clear($chat_id);
                        if(!EditFlowService::finishIfNeeded($chat_id,'nights'))
                            NeedProgressionService::advance($chat_id);
                        return;
                    }

                    // If the date cannot be applied under the existing date policy,
                    // keep the accepted nights and fall back to the normal calendar.
                    if(!EditFlowService::finishIfNeeded($chat_id,'nights'))
                        self::showDateAfterNights($chat_id);
                    return;
                }

                $result = NeedApplicationService::resolveAndApplyExistingWizardStep(
                    $chat_id,
                    'nights',
                    $nightsText,
                    (int)MaxSearchApi::$statusNights
                );
                if(!empty($result['recognized']))
                {
                    if(empty($result['applied'])) return;
                    if(!EditFlowService::finishIfNeeded($chat_id,'nights'))
                        self::showDateAfterNights($chat_id);
                }
                else
                    self::send($chat_id,"К сожалению диапазон ночей указан неверно. Пожалуйста, укажите число или диапазон от 1 до 28 — например: 6, на 6 ночей или 7-10 ночей.");

            }
            elseif($status==MaxSearchApi::$statusDate)
            {
                $text = trim((string)($message['text'] ?? ''));
                $combinedNightsDate = self::resolveCombinedNightsDate($text);
                $date = '';
                if($combinedNightsDate !== [])
                {
                    $nightsResult = NeedApplicationService::resolveAndApplyExistingWizardStep(
                        $chat_id,
                        'nights',
                        $combinedNightsDate['nights'],
                        (int)MaxSearchApi::$statusNights
                    );
                    if(empty($nightsResult['recognized']) || empty($nightsResult['applied'])) return;
                    $date = $combinedNightsDate['date'];
                }
                else
                {
                    $date = AiDateHandler::resolvePendingShortDate($chat_id, $text);
                    if($date === '')
                    {
                        $resolved = AiDateHandler::rememberMonthFromText($chat_id, $text);
                        $date = (string)($resolved['date'] ?? '');
                        if($date === '' && !empty($resolved['month']) && !empty($resolved['year']))
                        {
                            DialogueView::calendar($chat_id, (int)$resolved['month'], (int)$resolved['year']);
                            return;
                        }
                    }
                }

                if($date !== '')
                {
                    $result = NeedApplicationService::resolveAndApplyExistingWizardStep(
                        $chat_id,
                        'date',
                        $date,
                        (int)MaxSearchApi::$statusDate
                    );
                    if(empty($result['recognized']))
                    {
                        self::send($chat_id,"Не получилось распознать дату. Напишите, например: 8 ноября, 08.11 или выберите дату в календаре.");
                        return;
                    }
                    if(empty($result['applied'])) return;
                    if($combinedNightsDate !== []) AiDateHandler::clear($chat_id);
                    if(!EditFlowService::finishIfNeeded($chat_id,'date'))
                        NeedProgressionService::advance($chat_id);
                }
                else
                    self::send($chat_id,"Не получилось распознать дату. Напишите, например: 8 ноября, 08.11 или выберите дату в календаре.");

            }
            elseif($status==MaxSearchApi::$statusPhone)
            {
                $phone = trim((string)($message['text'] ?? ''));
                $phoneKind = self::phoneTextKind($phone);
                if($phoneKind === 'non_phone')
                {
                    self::send(
                        $chat_id,
                        "Хорошо, можно продолжить ждать ответ здесь — номер телефона необязателен. Если решите оставить номер, отправьте его в формате +71234567890."
                    );
                    return;
                }
                if($phoneKind === 'invalid_phone')
                    self::send($chat_id,"Не получилось распознать номер. Напишите его в формате +71234567890.");
                else
                {
                    $ok = MaxSearchApi::savePhone($chat_id, $phone);
                    MaxSearchApi::deletePrevMessage($chat_id,true);
                    MaxSearchApi::deleteAllStatus($chat_id);
                    if($ok)
                        DialogueView::channelOffer($chat_id,true);
                    else
                        self::send($chat_id,"Не получилось сохранить номер. Попробуйте ещё раз.");
                }
            }
    }

    /**
     * A wizard prompt may receive a complete natural-language request instead of
     * the single value it asked for. Do not reject that as an unknown city/country;
     * hand the whole message back to the AI collector so already supplied fields
     * (month, tourists, nights, etc.) are not lost.
     */
    public static function shouldRouteFreeTextToAi($text): bool
    {
        $text = trim((string)$text);
        if ($text === '') return false;

        $words = preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY);
        if (count($words) < 2) return false;

        return (bool)preg_match(
            '/(?:\bхоч(?:у|ем)\b|\bпоед(?:у|ем|ет)\b|\bвылет\w*\b|\bтур\w*\b|\bноч\w*\b|\bвзросл\w*\b|\bреб[её]н\w*\b|\bдет\w*\b|\bянвар\w*\b|\bфеврал\w*\b|\bмарт\w*\b|\bапрел\w*\b|\bма[йя]\w*\b|\bиюн\w*\b|\bиюл\w*\b|\bавгуст\w*\b|\bсентябр\w*\b|\bоктябр\w*\b|\bноябр\w*\b|\bдекабр\w*\b|\b\d{1,2}[.\/-]\d{1,2}\b)/ui',
            $text
        );
    }

    /**
     * At the adults step, route only an actual multi-field party answer. Adult-only
     * replies stay on the deterministic wizard path; hotel words such as "детский"
     * are not treated as a child count.
     */
    public static function shouldRoutePartyCompositionToAi($text): bool
    {
        $text = trim((string)$text);
        if ($text === '') return false;
        if (NeedValueResolver::partyBreakdown($text, null) !== null) return true;

        $adult = NeedValueResolver::resolve('adults', $text);
        if (empty($adult['recognized'])) return false;

        return preg_match(
            '/(?:\bбез\s+детей\b|\bдет(?:и|ей)\b|\bреб[её]н(?:ок|ка|ку|ком|ки|ков)\b)/ui',
            $text
        ) === 1;
    }

    /**
     * At the child-count step, an explicit age belongs to the same party answer.
     * Route only when real child wording and an age expression are both present;
     * ordinary count-only answers remain on the deterministic single-field path.
     */
    public static function shouldRouteChildDetailsToAi($text): bool
    {
        $text = trim((string)$text);
        if ($text === '') return false;

        $hasChild = preg_match(
            '/(?:\bдет(?:и|ей)\b|\bреб[её]н(?:ок|ка|ку|ком|ки|ков)\b)/ui',
            $text
        ) === 1;
        if (!$hasChild) return false;

        return preg_match('/\b(?:[0-9]|1[0-7])\s*(?:лет|год|года)\b/ui', $text) === 1;
    }

    /**
     * Preserve one explicit stars + meal answer supplied at the stars step. We do
     * not broaden either parser: each side of a natural separator must resolve to
     * exactly one of the two canonical fields. Ambiguous phrases such as "не важно"
     * remain on the ordinary one-field path instead of inventing intent.
     */
    public static function resolveCombinedStarsMeal($text): array
    {
        $text = trim((string)$text);
        if ($text === '') return [];

        if (!preg_match_all('/(?:,|;|\s+и\s+)/ui', $text, $matches, PREG_OFFSET_CAPTURE)) return [];
        $candidates = [];
        foreach (($matches[0] ?? []) as $separator) {
            $token = (string)($separator[0] ?? '');
            $offset = (int)($separator[1] ?? -1);
            if ($token === '' || $offset < 0) continue;

            $left = trim(substr($text, 0, $offset));
            $right = trim(substr($text, $offset + strlen($token)));
            if ($left === '' || $right === '') continue;

            $leftStars = NeedValueResolver::resolve('stars', $left);
            $leftMeal = NeedValueResolver::resolve('meal', $left);
            $rightStars = NeedValueResolver::resolve('stars', $right);
            $rightMeal = NeedValueResolver::resolve('meal', $right);

            if (!empty($leftStars['recognized']) && empty($leftMeal['recognized'])
                && !empty($rightMeal['recognized']) && empty($rightStars['recognized'])) {
                $candidates[] = ['stars_text'=>$left, 'meal_text'=>$right];
            } elseif (!empty($leftMeal['recognized']) && empty($leftStars['recognized'])
                && !empty($rightStars['recognized']) && empty($rightMeal['recognized'])) {
                $candidates[] = ['stars_text'=>$right, 'meal_text'=>$left];
            }
        }

        if (count($candidates) !== 1) return [];
        return $candidates[0];
    }

    /**
     * Preserve only an explicit combined duration + departure date answer, whether
     * the tourist is currently answering the nights step or correcting both values
     * from the date step. The nights fragment still goes through NeedValueResolver
     * and the date through the existing DateParser; this helper does not broaden
     * either value grammar.
     */
    public static function resolveCombinedNightsDate($text): array
    {
        $text = trim((string)$text);
        if ($text === '') return [];

        $date = DateParser::resolveDate($text);
        if (empty($date['date'])) return [];

        $nightsText = '';
        if (preg_match(
            '/(?<!\d)(?:(?:на|от|примерно)\s+)?\d{1,2}(?:(?:\s*[-–—]\s*|\s*,\s*|\s*\.{2,}\s*|\s+)\d{1,2})?\s+ноч(?:ь|и|ей)?\b/ui',
            $text,
            $match
        )) {
            $nightsText = trim((string)$match[0]);
        } elseif (preg_match('/\b(?:на\s+)?недел(?:я|ю|ьку)\b/ui', $text, $match)) {
            $nightsText = trim((string)$match[0]);
        }
        if ($nightsText === '') return [];

        $nights = NeedValueResolver::resolve('nights', $nightsText);
        if (empty($nights['recognized'])) return [];

        return [
            'nights'=>(string)$nights['value'],
            'date'=>(string)$date['date'],
        ];
    }

    private static function showDateAfterNights($chatId): void
    {
        DialogueTransitionObserver::observe(
            $chatId,
            (int)MaxSearchApi::$statusNights,
            (int)MaxSearchApi::$statusDate,
            'forward',
            'free_text_nights'
        );
        DialogueView::calendar($chatId,date("m"),date("Y"));
    }

    /**
     * The fallback explicitly allows the tourist to keep waiting in chat. Only
     * phone-looking input should therefore receive a phone-format error.
     */
    private static function phoneTextKind(string $text): string
    {
        $text = trim($text);
        if(preg_match('/^\+7\d{10}$/D', $text) === 1)
            return 'valid_phone';

        $digits = preg_replace('/\D/', '', $text);
        if(is_string($digits) && strlen($digits) >= 9)
            return 'invalid_phone';
        if(strpos($text, '+7') === 0)
            return 'invalid_phone';

        return 'non_phone';
    }

    /**
     * The edit menu is an explicit request to change existing trip parameters.
     * Only an entire active directory country name selects the country step;
     * questions, negations and mixed requests keep the ordinary check guidance.
     * The original inbound message then uses the existing update-only owner.
     */
    public static function handleMenuCountryEdit(array $message, $chatId): bool
    {
        if ((int)MaxSearchApi::getCurentStatus($chatId) !== (int)MaxSearchApi::$statusCheck
            || (string)MaxSearchApi::getEditMode($chatId) !== 'menu') return false;

        $text = trim((string)($message['text'] ?? ''));
        if ($text === '') return false;
        $country = MaxSearchApi::getCountryByName($text);
        if (!is_array($country)
            || CountryValueContract::fromDirectoryId($country['ID'] ?? null) === null
            || mb_strtolower(trim((string)($country['NAME'] ?? '')), 'UTF-8') !== mb_strtolower($text, 'UTF-8')) {
            return false;
        }

        EditFlowService::begin($chatId, 'country');
        MaxSearchApi::setStatus($chatId, MaxSearchApi::$statusContryChoose);
        if ((int)MaxSearchApi::getCurentStatus($chatId) !== (int)MaxSearchApi::$statusContryChoose) {
            // A failed step append must not update a historical country row.
            MaxSearchApi::setEditMode($chatId, 'menu');
            return false;
        }
        self::handle($message, $chatId, MaxSearchApi::$statusContryChoose);
        return true;
    }

    private static function routeFreeTextToAi($message, $chatId): void
    {
        MaxSearchApi::setStatus($chatId, MaxSearchApi::$statusAi);
        AiMessageHandler::handle($message, $chatId);
    }

    private static function send($chatId, string $text): bool
    {
        return (bool)IntegrationRegistry::messenger()->send($chatId, $text);
    }
}
