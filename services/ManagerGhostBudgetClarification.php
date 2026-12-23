<?php
declare(strict_types=1);

require_once __DIR__.'/BudgetParser.php';

/** A private correction for amount-only replies. Never change the stored search budget. */
final class ManagerGhostBudgetClarification
{
    public static function correct(array $context, int $input, array $proposal): ?array
    {
        $state = $context['ghost_trip_state'] ?? [];
        if (empty($proposal['should_draft']) || !in_array($proposal['next_action'], ['prepare_selection','clarify'], true)
            || !empty($proposal['manager_promises']) || !empty($proposal['checks'])
            || ($context['as_of_message_id'] ?? null) !== $input || ($context['history_incomplete'] ?? true)
            || ($context['media_unread'] ?? true) || ($context['selections_link_unread'] ?? true)
            || !empty($context['manager_promises']) || !empty($context['request_profile'])
            || !empty($context['working_selection']) || !empty($context['selection_snapshots'])
            || !empty($state['sent_card_message_ids']) || !empty($state['sent_link_message_ids'])
            || !in_array($state['crm_stage'] ?? '', ['new','clarifying','working'], true)) return null;

        $messages = $context['messages'];
        $last = array_pop($messages);
        $boundary = (int)($state['boundary_message_id'] ?? 0);
        if (($last['id'] ?? null) !== $input || $input <= $boundary || $last['sender_type'] !== 'customer'
            || ($last['event_type'] ?? 'message') !== 'message' || !empty($last['text_truncated'])
            || !empty($last['links_redacted']) || !empty($last['media_unread'])) return null;

        $recap = self::recap($proposal['draft']);
        if ($recap === null) return null;
        $ask = end($messages);
        $choice = $ask && $ask['id'] > $boundary && $ask['sender_type'] === 'ai'
            && preg_match('~бюджет~iu',$ask['text']) && preg_match('~на всех~iu',$ask['text'])
            && preg_match('~на (?:человека|одного)~iu',$ask['text']);
        $text = trim($last['text']);
        // A bare number is not money without an immediately preceding budget question.
        if ($choice && preg_match('~\A[1-9]\d{3,6}\z~D',$text)) $text = 'Бюджет '.$text;
        $parsed = BudgetParser::parse($text);
        $terms = $parsed['changes'] ?? [];
        if (empty($parsed['only_budget']) || ($terms['budget.max'] ?? null) !== $recap) return null;
        $currency = !isset($terms['budget.currency']);
        $basis = !isset($terms['budget.basis']) && ($choice || $currency);
        if (!$currency && !$basis) return null;

        // With prior monetary context or a correction, leave reconciliation to the full dialogue.
        foreach ($messages as $row) {
            if ($row['id'] >= $input || !empty($row['text_truncated'])) return null;
            if (in_array($row['sender_type'], ['customer','manager'], true)
                && preg_match('~бюджет|сумм|тыс|руб|доллар|евро|[₽$€]|\b(?:rub|usd|eur|на (?:человека|всех|одного|каждого)|с каждого|\d{5,}|\d{1,3}(?:\h\d{3})+)\b~iu',$row['text'])) return null;
        }
        $proposal['draft'] = $currency
            ? ($basis ? 'В какой валюте указан бюджет и это сумма на всех или на человека?' : 'В какой валюте указан бюджет?')
            : 'Это бюджет на всех или на человека?';
        $proposal['next_action'] = 'clarify';
        $proposal['reason'] = 'Уточнить только недостающие условия бюджета.';
        $proposal['evidence_message_ids'] = $choice ? [$ask['id'],$input] : [$input];
        return $proposal;
    }

    /** Match a single affirmative recap, never a confirmation question or a substantive answer. */
    private static function recap(string $text): ?int
    {
        $place = '\p{L}[\p{L}-]{1,30}';
        $date = '\d{1,2} (?:января|февраля|марта|апреля|мая|июня|июля|августа|сентября|октября|ноября|декабря)(?: \d{4}(?: года)?)?';
        $pattern = '~\A(?:(?:спасибо|хорошо|понял[аи]?)[!.,]? )?'
            .'(?:ориентир(?: по бюджету)?|бюджет|учту бюджет|бер(?:у|[её]м) в расч[её]т)[ :—–-]+(?:до )?'
            .'([1-9]\d{0,2}(?: \d{3})+|[1-9]\d{3,6}) *(?:₽|рублей|руб\.?|rub|евро|долларов|usd|eur|[$€])'
            .' (?:на|за) (?:двоих|троих|четверых|всех|человека)'
            .'(?: (?:на|за) тур (?:в|на) '.$place.')?'
            .'(?:,? (?:на )?\d{1,2}(?:[-–—]\d{1,2})? ноч(?:ь|и|ей))?'
            .'(?: с вылетом из '.$place.'(?: '.$date.')?)?[.!]?\z~iuD';
        if (!preg_match($pattern, preg_replace('~\s+~u',' ',trim($text)), $m)) return null;
        return (int)str_replace(' ','',$m[1]);
    }
}
