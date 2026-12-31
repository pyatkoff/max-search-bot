<?php

/**
 * Prepares the manager handoff without knowing which messenger renders it.
 */
class ManagerRequestService
{
    public static function prepare($chatId, string $name = '', bool $fromTours = false, bool $needsComplete = false): array
    {
        $claim = MaxSearchApi::getLastClaimForChat($chatId);
        $created = false;

        if (!$claim) {
            $savedData = (array)MaxSearchApi::getSavedData($chatId);
            $savedData['NAME'] = $name;
            MaxSearchApi::saveClaim($chatId, $savedData);
            $claim = MaxSearchApi::getLastClaimForChat($chatId);
            $created = true;
        }

        return [
            'claim_created'=>$created,
            'claim'=>$claim ?: null,
            'manual_callback'=>'phone_manual',
            'back_callback'=>$fromTours ? 'tours_checked' : 'back_check',
            'text'=>self::messageText(),
            'online_text'=>self::onlineMessageText($needsComplete),
            'working_wait_text'=>self::workingWaitMessageText($needsComplete),
            'fallback_text'=>self::fallbackMessageText(),
            'outside_hours_text'=>self::outsideHoursMessageText($needsComplete),
        ];
    }

    public static function messageText(): string
    {
        return "👩‍💼 <b>Передам запрос менеджеру</b>\n\n"
            . "Параметры поездки уже сохранены — повторно заполнять ничего не нужно.\n"
            . "Осталось поделиться номером телефона, чтобы менеджер мог связаться с вами.";
    }

    public static function sourceEntryMessageText(bool $withinWorkingHours): string
    {
        return "Здравствуйте! 👋\n"
            . ($withinWorkingHours
                ? "Менеджер скоро присоединится к вам и с удовольствием ответит."
                : "Менеджер ответит в рабочее время: с 11:00 до 21:00 МСК.")
            . "\nПока можете написать ваш вопрос ниже";
    }

    private static function confirmationIntro(bool $needsComplete): string
    {
        return "👩‍💼 <b>Запрос передан менеджеру</b>\n\n"
            . ($needsComplete ? "Менеджер проверит варианты по вашим условиям, итоговую стоимость за всех туристов и возможные доплаты.\n" : '');
    }

    public static function onlineMessageText(bool $needsComplete = false): string
    {
        return self::confirmationIntro($needsComplete)
            . "Он ответит в этом чате. Если хотите что-то добавить, напишите здесь.";
    }

    public static function workingWaitMessageText(bool $needsComplete = false): string
    {
        return self::onlineMessageText($needsComplete);
    }

    public static function fallbackMessageText(): string
    {
        return "📱 <b>Менеджер пока не успел ответить</b>\n\n"
            . "Чтобы не потерять ваш запрос, можете оставить номер телефона — менеджер свяжется с вами.\n"
            . "Если удобнее, можно продолжить ждать ответ прямо в этом чате.";
    }

    public static function outsideHoursMessageText(bool $needsComplete = false): string
    {
        return self::confirmationIntro($needsComplete)
            . "Он ответит в этом чате в рабочее время: с 11:00 до 21:00 МСК.\n"
            . "Если хотите что-то добавить, напишите здесь.";
    }

    /** Match only the actual acknowledgements, including those already in history. */
    public static function isConfirmation(?string $text, bool $allowPlain = false): bool
    {
        foreach ([self::onlineMessageText(), self::outsideHoursMessageText(),
            self::onlineMessageText(true), self::outsideHoursMessageText(true)] as $message) {
            if ($text === $message || ($allowPlain && $text === strip_tags($message))) return true;
        }
        return false;
    }
}
