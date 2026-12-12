<?php

declare(strict_types=1);

require_once __DIR__ . '/ManagerAiTextRedactor.php';

final class ManagerExternalBenchmarkTextRedactor
{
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
        $text = ManagerAiTextRedactor::redact($text, $selectionUnread, $linksRedacted);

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

        if (preg_match('~\[(?:телефон|email|дата рождения) скрыт[а]?\]~u', $result) === 1) {
            $result = self::redactContactNames($result);
            if ($result === null) return null;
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

    private static function redactContactNames(string $text): ?string
    {
        $locations = array_fill_keys(explode(' ', 'Турция Египет ОАЭ Таиланд Вьетнам Мальдивы Анталья Кемер Белек Сиде '
            . 'Аланья Хургада Шарм Дубай Пхукет Москва Санкт-Петербург Калининград Шереметьево Домодедово Внуково Пулково Храброво'), true);
        $givenName = <<<'REGEX'
~\A(?:Александр[ауе]?|Александр(?:ом|ой|ы)|Алекс(?:ей|ея|ею|еем|ее)|Ал[её]н[аыеу]|Алин[аыеу]|
 Анастаси[яиюе]|Андр(?:ей|ея|ею|еем|ее)|Анн(?:а|ы|е|у|ой)|Арт[её]м[ауе]?|
 Виктор(?:[ауе]?|и[яиюе])|Дарь[яиюе]|Дмитри[йяюеи]|Евгени[йяюеи]|Екатерин[аыеу]|Елен[аыеу]|
 Иван[ауе]?|Ирин[аыеу]|Мари[яиюе]|Михаил[ауе]?|Наталь[яиюе]|Ольг[аиеу]|Пав(?:ел|ла|лу|лом|ле)|
 Светлан[аыеу]|Серге(?:й|я|ю|ем|е)|Татьян(?:а|ы|е|у|ой)|Юли[яиюе])\z~ux
REGEX;
        $surname = '~(?:ов[ауы]?|ев[ауы]?|ин[ауы]?|ский|ская|ского|ской|цкий|цкая|цкого|цкой|енко|ук|юк|ич)\z~u';
        $word = '(?:ОАЭ|\p{Lu}\p{Ll}+(?:-\p{Lu}?\p{Ll}+)*)';
        $isName = static fn(string $word): bool => preg_match($givenName, $word) === 1;
        $text = preg_replace_callback(
            '~(?<![\p{L}\p{N}-])' . $word . '(?:[\h\v]+' . $word . ')+(?![\p{L}\p{N}-])~u',
            static function (array $match) use ($locations, $isName, $surname): string {
                $words = preg_split('~([\h\v]+)~u', $match[0], -1, PREG_SPLIT_DELIM_CAPTURE);
                $part = [];
                $result = '';
                $flush = static function () use (&$part, $isName, $surname): string {
                    $words = array_values(array_filter($part, static fn(string $v): bool => preg_match('~[^\h\v]~u', $v) === 1));
                    $looksPersonal = array_filter($words, static fn(string $v): bool =>
                        $isName($v) || preg_match($surname, $v) === 1);
                    $original = implode('', $part);
                    $part = [];
                    if (count($words) >= 2 && $looksPersonal) {
                        $spacing = preg_replace('~\S(?:.*\S)?~us', '[имя скрыто]', $original);
                        return $spacing ?? '[имя скрыто]';
                    }
                    if (count($words) === 1 && $isName($words[0])) {
                        return str_replace($words[0], '[имя скрыто]', $original);
                    }
                    return $original;
                };
                foreach ($words ?: [] as $word) {
                    if (isset($locations[$word])) {
                        $result .= $flush() . $word;
                    } else {
                        $part[] = $word;
                    }
                }
                return $result . $flush();
            },
            $text
        );
        if ($text === null) return null;
        $text = preg_replace_callback(
            '~(\A|\R)(\h*(?:(?i:имя|фио|фамилия)\h*[-–—]\h*)?)(' . $word . ')(?=\h*\.?\h*(?:\R|\z))~u',
            static fn(array $m): string => $m[1] . $m[2] . ($isName($m[3]) ? '[имя скрыто]' : $m[3]),
            $text
        );
        if ($text === null) return null;
        $pattern = '~(?<![\p{L}\p{N}-])(?=(' . $word . ')[\h\v]+(' . $word . ')(?![\p{L}\p{N}-]))~u';
        if (preg_match_all($pattern, $text, $pairs, PREG_SET_ORDER) === false) return null;
        foreach ($pairs as $pair) {
            if (!isset($locations[$pair[1]], $locations[$pair[2]])) return null;
        }
        return $text;
    }
}
