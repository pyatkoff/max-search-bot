<?php
require_once __DIR__ . '/ProjectConfig.php';
require_once __DIR__ . '/ButtonFactory.php';
require_once __DIR__ . '/DialogueStateMachine.php';

/**
 * Builds the post-search result screen independently from a concrete messenger.
 * Business work (claim creation and tracked links) is kept separate from rendering.
 */
class TourResultsService
{
    public const PREPARING_TEXT = '🔎 Готовлю ссылку на поиск по вашим параметрам…';

    /** A search button on the outgoing screen, never a claim about the website. */
    public static function hasSearchButton(array $model): bool
    {
        $url = $model['claim_url'] ?? null;
        $button = $model['buttons'][0][0] ?? null;
        if (!self::isResultsText($model['text'] ?? '') || !is_string($url)
            || !filter_var($url, FILTER_VALIDATE_URL) || !str_starts_with($url, ProjectConfig::searchUrl().'?')
            || !is_array($button) || empty($button['text']) || !is_string($button['text']) || trim($button['text']) === ''
            || ($button['url'] ?? null) !== $url || array_key_exists('callback_data',$button)) return false;
        // A contact keyboard replaces the inline keyboard in Telegram.
        foreach ($model['buttons'] as $row) foreach ((array)$row as $item) {
            if (!empty($item['request_contact'])) return false;
        }
        return true;
    }

    public static function build($chatId, string $name = ''): array
    {
        $savedData = (array)MaxSearchApi::getSavedData($chatId);
        $status = DialogueStateMachine::statusMap();
        $resort = is_callable([DestinationResolver::class, 'summaryResort'])
            ? DestinationResolver::summaryResort($chatId, (int)($savedData[$status['country']] ?? 0)) : '';
        $savedData['NAME'] = $name;
        MaxSearchApi::saveClaim($chatId, $savedData);

        // The latest claim can still describe a previous search. Use the same
        // snapshot that was submitted, including the single selected day.
        $query = TourSearchHandoffService::queryFromSavedData($savedData, $status, (string)MaxSearchApi::getLatestYclid($chatId));
        $claimUrl = self::tripUrl($query, $resort);

        $buttons = [
            ButtonFactory::row(ButtonFactory::callback('👩‍💼 Подобрать тур с менеджером', 'manager_after_tours')),
            ButtonFactory::row(ButtonFactory::callback('✏️ Изменить параметры', 'edit_params')),
        ];
        if ($resort !== '' && !TourSearchHandoffService::inResortWindow($savedData[$status['date']] ?? '')) {
            return [
                'claim_url'=>'',
                'text'=>"Курорт — $resort. Выбранная дата вылета вне периода онлайн-поиска. "
                    . "Можно попросить менеджера проверить туры на эту дату или изменить параметры.",
                'buttons'=>$buttons,
            ];
        }
        array_unshift($buttons, ButtonFactory::row(ButtonFactory::url(
            $resort === '' ? '🔥 Посмотреть на сайте' : 'Искать на курорте', $claimUrl
        )));
        return [
            'claim_url' => $claimUrl,
            'text' => self::messageText($resort),
            'buttons' => $buttons,
        ];
    }

    public static function returnUrl($chatId, array $claim): string
    {
        $resort = is_callable([DestinationResolver::class, 'claimResort']) ? DestinationResolver::claimResort($chatId, $claim) : '';
        if ($resort !== '' && !TourSearchHandoffService::inResortWindow($claim['UF_DATE_DEPART'] ?? '')) return '';
        $query = TourSearchHandoffService::queryFromClaim($claim, (string)MaxSearchApi::getLatestYclid($chatId));
        return self::tripUrl($query, $resort);
    }

    private static function tripUrl(array $query, string $resort): string
    {
        if ($resort !== '' && ProjectConfig::projectId() === 'anytour') {
            // Search3 checks the name against its live catalog for the selected country.
            $query['resortName'] = $resort;
        }
        return ProjectConfig::searchUrl($query);
    }

    public static function trackedUrl(string $path, $chatId, string $targetUrl): string
    {
        $base = ProjectConfig::trackingBaseDomain();
        if (preg_match('~^https?://~i', $path)) $url = $path;
        else $url = $base . '/' . ltrim($path, '/');

        $separator = strpos($url, '?') === false ? '?' : '&';
        return $url . $separator . 'chat=' . rawurlencode((string)$chatId) . '&url=' . rawurlencode($targetUrl);
    }

    public static function isResultsText(mixed $text): bool
    {
        if (!is_string($text)) return false;
        if ($text === self::messageText()) return true;
        return preg_match('/\nВаш курорт — ([\p{L}\h-]{1,64})\./u', $text, $match) === 1
            && $text === self::messageText($match[1]);
    }

    public static function messageText(string $resort = ''): string
    {
        if ($resort !== '') {
            return "🔎 <b>Поиск туров</b>\n\nВаш курорт — $resort. Передаю его в поиск на сайте. "
                . "Проверьте курорт, дату, состав поездки, возраст детей, питание и категорию отеля в фильтрах.\n\n"
                . "Если сайт не найдёт курорт, можно продолжить подбор с менеджером.";
        }
        return "🔥 <b>Поиск туров готов</b>\n\n"
            . "На сайте автоматически подставятся город вылета, направление, дата, ночи и количество взрослых. "
            . "Если едут дети, проверьте их количество и возраст; категорию отеля, питание и бюджет тоже при необходимости проверьте в форме. Эти условия сохранены для менеджера.\n\n"
            . "Можно посмотреть варианты самостоятельно или продолжить подбор с менеджером.";
    }
}
