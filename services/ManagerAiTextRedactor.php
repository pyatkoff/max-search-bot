<?php

declare(strict_types=1);

/** Shared projection for transcript and selection fields; no I/O or metadata. */
final class ManagerAiTextRedactor
{
    public static function redact(string $text, bool &$selectionUnread, bool &$linksRedacted): string
    {
        $text = preg_replace_callback('~https?://[^\s<>"\x27]+~iu', static function (array $match) use (&$selectionUnread, &$linksRedacted): string {
            $linksRedacted = true;
            if (preg_match('~\Ahttps?://(?:www\.)?qui-quo\.ru(?:[/:?#]|\z)~i', $match[0])) {
                $selectionUnread = true;
                return '[ссылка на подборку не прочитана]';
            }
            return '[ссылка не прочитана]';
        }, $text) ?? $text;
        $text = preg_replace('/[A-Z0-9.!#$%&\x27*+\/=\?^_`{|}~-]+@[A-Z0-9](?:[A-Z0-9.-]*[A-Z0-9])?\.[A-Z]{2,}/iu', '[email скрыт]', $text) ?? $text;
        $input = $text;
        $text = preg_replace_callback('/(?<![\pL\pN])(?:\+?[78][ -]?(?:\([0-9]{3}\)|[0-9]{3})[ -]?[0-9]{3}[ -]?[0-9]{2}[ -]?[0-9]{2}|\+(?:[0-9][ ()-]*){9,14}[0-9])(?![\pL\pN])/u', static function (array $match) use ($input): string {
            [$value, $offset] = $match[0];
            $digits = preg_replace('/\D/', '', $value) ?? '';
            $count = strlen($digits);
            $before = substr($input, 0, $offset);
            $after = substr($input, $offset + strlen($value));
            $money = preg_match('/(?:бюджет|стоимость|цена|цену|сумма|сумму|доплата|доплату|итого|до)\s*[:=]?\s*\z/iu', $before)
                || preg_match('/\A\s*(?:₽|руб|RUB|USD|EUR|доллар|евро)/iu', $after);
            if ($money) return $value;
            return $count === 11 || ($value[0] === '+' && $count >= 10 && $count <= 15) ? '[телефон скрыт]' : $value;
        }, $text, -1, $count, PREG_OFFSET_CAPTURE) ?? $text;
        return $text;
    }
    /**
     * Text projection for external benchmark candidates. Null indicates
     * material that needs review. Export still needs an independent privacy check.
     */
    public static function redactForExternalBenchmark(string $text): ?string
    {
        if (preg_match('//u', $text) !== 1) {
            throw new InvalidArgumentException('Benchmark text must be valid UTF-8');
        }

        $selectionUnread = $linksRedacted = false;
        $text = self::redact($text, $selectionUnread, $linksRedacted);

        $telegramLink = '~(?<![\p{L}\p{N}@.])(?:tg://|(?:www\.)?(?:t\.me|telegram\.me)/)[^\s<>"\x27]+~iu';
        $handle = '~(?<![\p{L}\p{N}_@])@[a-z0-9_]{3,}(?![a-z0-9_])~iu';
        $recordNumber = <<<'REGEX'
~(?<![\p{L}\p{N}])
 (заявк(?:а|и|у|е)|брон(?:ь|и|ью)|бронировани(?:е|я)|договор(?:а|у)?|
  паспорт(?:а|у)?|инн|снилс|оплат(?:а|е|у|ы)|чек(?:а|у)?|банковск(?:ая|ой|ую)\h+карт(?:а|ы|у)|карт(?:а|ы|у))
 (?=\h|[:№#])
 (?:\h+(?:серия\h+и\h+номер|серия|номер))?
 \h*(?::\h*)?[№#]?\h*
 (?!\d{4}-\d{2}-\d{2}(?!\d)|\d{1,2}-\d{1,2}-\d{2,4}(?!\d))
 (?:
     \d{3}-\d{3}-\d{3}[\h-]+\d{2} |
     \d{2}\h+\d{2}\h+\d{6} |
     \d{2}\h+\d{7} |
     \d{4}\h+\d{6} |
     \d{4}(?:[\h-]+\d{4}){3} |
     (?=[\p{L}\p{N}_-]*\d)[\p{L}\p{N}][\p{L}\p{N}_-]{4,30}[\p{L}\p{N}]
 )
 (?![\p{L}\p{N}_/-]|\.\d|\h*(?:₽|руб\b|RUB\b|EUR\b|USD\b))
~iux
REGEX;

        $birthDate = '~(?<!\p{L})((?:дата\h+рождения|родил(?:ся|ась)|д\.\h*р\.)\h*:?\h*)\d{1,2}[./-]\d{1,2}[./-]\d{4}(?!\d)~iu';
        $fullNameField = '~(?<![\p{L}\p{N}])(фио\h*[:=]\h*)[\p{L}]+(?:-[\p{L}]+)?(?:\h+[\p{L}]+(?:-[\p{L}]+)?){0,2}~iu';
        $labelledName = <<<'REGEX'
~(?<![\p{L}\p{N}])
 (
    (?i:фамилия(?:\h+и\h+имя)?|имя|отчество)
      \h*(?::|=)\h* |
    (?i:меня\h+зовут|мо[её]\h+имя|с\h+уважением|best\h+regards|saygılarımla),?\h+
 )
 (?:\p{Lu}\p{Ll}+(?:-\p{Lu}\p{Ll}+)?\h+){0,2}
 [\p{L}]+(?:-[\p{L}]+)?
~ux
REGEX;
        $fullNameWithPatronymic = <<<'REGEX'
~(?<![\p{L}\p{N}])
 (?:
    [А-ЯЁ][а-яё-]+\h+[А-ЯЁ][а-яё-]+(?:ович|евич|овна|евна|ична|инична)(?:\h+[А-ЯЁ][а-яё-]+)? |
    [А-ЯЁ][а-яё-]+\h+[А-ЯЁ][а-яё-]+\h+[А-ЯЁ][а-яё-]+(?:ович|евич|овна|евна|ична|инична)
 )
 (?![\p{L}\p{N}-])
~ux
REGEX;
        $commonNameInAddress = <<<'REGEX'
~(?<![\p{L}\p{N}])
 (
     ^\h* |
     (?i:здравствуйте|добрый\h+день|добрый\h+вечер|доброе\h+утро|привет|hello|hi|merhaba),?\h+
 )
 (?:Александр[а]?|Алексей|Алёна|Алина|Анастасия|Андрей|Анна|Арт[её]м|Виктор(?:ия)?|Дарья|
    Дмитрий|Евгени(?:й|я)|Екатерина|Елена|Иван|Ирина|Мария|Михаил|Наталья|Ольга|Павел|
    Светлана|Сергей|Татьяна|Юлия|Ahmet|Ayşe|Deniz|Elif|Mehmet|Anna|David|Emma|James|John|Maria|Sarah)
 (?=\h*[,!])
~umx
REGEX;

        // Apply names before their single-word forms can hide the surrounding evidence.
        $replacements = [
            $telegramLink => '[ссылка не прочитана]',
            $handle => '[аккаунт скрыт]',
            $recordNumber => '$1 [номер скрыт]',
            $birthDate => '$1[дата рождения скрыта]',
            $fullNameField => '$1[имя скрыто]',
            $fullNameWithPatronymic => '[имя скрыто]',
            $labelledName => '$1[имя скрыто]',
            $commonNameInAddress => '$1[имя скрыто]',
        ];
        $result = preg_replace(array_keys($replacements), array_values($replacements), $text);
        if ($result === null) {
            throw new RuntimeException('Benchmark redaction failed');
        }

        // Ignore currency-marked amounts only in the residual check.
        $amount = '(?:\d{1,3}(?:\h+\d{3})+|\d+)(?:[,.]\d{1,2})?';
        $currency = '(?:[₽$€]|(?:руб(?:лей|ля)?|RUB|USD|EUR)\b)';
        $check = preg_replace(
            '~(?<![\p{L}\p{N}])(?:' . $currency . '\h*' . $amount . '|' . $amount . '\h*' . $currency . ')(?!\p{N})~iu',
            '',
            $result
        );
        if ($check === null) {
            return null;
        }
        $residual = <<<'REGEX'
~ @ |
  (?<!\p{N})(?:\d{7,}|\d{2}\h+\d{7}|\d{2}\h+\d{2}\h+\d{6}|
      \d{4}\h+\d{6}|\d{4}(?:[\h-]+\d{4}){3}|\d{3}-\d{3}-\d{3}[\h-]+\d{2})(?!\p{N}) |
  (?<![\p{L}\p{N}])[A-Z]{2,}\h+[A-Z]{2,}(?![\p{L}\p{N}]) |
  \[имя\ скрыто\]\h+\d{1,2}[./-]\d{1,2}[./-]\d{4}(?!\d)
~ux
REGEX;

        return preg_match($residual, $check) === 0 ? $result : null;
    }
}
