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
        if (($model['text'] ?? null) !== self::messageText() || !is_string($url)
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
        $savedData['NAME'] = $name;
        MaxSearchApi::saveClaim($chatId, $savedData);

        // The latest claim can still describe a previous search. Use the same
        // snapshot that was submitted, including the single selected day.
        $claimUrl = ProjectConfig::searchUrlFromSavedData(
            $savedData,
            DialogueStateMachine::statusMap(),
            (string)MaxSearchApi::getLatestYclid($chatId)
        );

        return [
            'claim_url' => $claimUrl,
            'text' => self::messageText(),
            'buttons' => [
                ButtonFactory::row(ButtonFactory::url('🔥 Посмотреть на сайте', $claimUrl)),
                ButtonFactory::row(ButtonFactory::callback('👩‍💼 Подобрать тур с менеджером', 'manager_after_tours')),
                ButtonFactory::row(ButtonFactory::callback('✏️ Изменить параметры', 'edit_params')),
            ],
        ];
    }

    public static function trackedUrl(string $path, $chatId, string $targetUrl): string
    {
        $base = ProjectConfig::trackingBaseDomain();
        if (preg_match('~^https?://~i', $path)) $url = $path;
        else $url = $base . '/' . ltrim($path, '/');

        $separator = strpos($url, '?') === false ? '?' : '&';
        return $url . $separator . 'chat=' . rawurlencode((string)$chatId) . '&url=' . rawurlencode($targetUrl);
    }

    public static function messageText(): string
    {
        return "🔥 <b>Поиск туров готов</b>\n\n"
            . "На сайте автоматически подставятся город вылета, направление, дата, ночи и состав туристов. "
            . "Если вы указали категорию отеля и питание, они тоже попадут в фильтры. Бюджет и другие пожелания к отелю или отдыху автоматически в фильтры сайта не переносятся — они сохранены для менеджера.\n\n"
            . "Можно посмотреть варианты самостоятельно или продолжить подбор с менеджером.";
    }
}
