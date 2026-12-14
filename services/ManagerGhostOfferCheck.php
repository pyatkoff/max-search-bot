<?php

declare(strict_types=1);

/** Automatic Ghost has no live confirmation of inventory, terms or pricing.
 * Recognize explicit claims only. This is not a general fact checker. */
final class ManagerGhostOfferCheck
{
    private const COMPONENT='(?:перел[её]т|трансфер|багаж|страховка|питание)';

    public static function required(?string $draft): bool
    {
        if ($draft === null) return false;
        // A quoted current price is still an offer when followed by "подходит?".
        // Leave customer budgets, dated references and requests to verify intact.
        if (preg_match('~(*UCP)\b(?:
                (?:цена|стоимость)(?:\s+(?:тура|путёвки|путевки|поездки|номера))?
                |(?:тур|номер|пут[её]вка)\s+(?:стоит|обойд[её]тся\s+в)
                |(?:забронировать|забронируем|предлагаем\s+тур)\s+за
            )\b(?:\s+(?:на\s+сегодня|сейчас|составляет|на\s+двоих|за\s+двоих)){0,2}
            [\s:—–-]*(?:от\s+)?
            (?:\d{1,3}(?:\h\d{3})+|\d{4,}|\d+(?:[.,]\d+)?\h*(?:[₽€$]|тыс|руб|р\.|евро|доллар))
            ~iux', $draft)) return true;

        // Do not reject questions about availability or a request to check it.
        foreach (preg_split('~[.!?\n,;]+~u', $draft, -1, PREG_SPLIT_NO_EMPTY | PREG_SPLIT_OFFSET_CAPTURE) as [$part,$offset]) {
            if (($draft[$offset+strlen($part)]??'') === '?') continue;
            $component=self::COMPONENT;
            if (preg_match('~(*UCP)\b(?:
                    (?:цена|стоимость|наличие\s+мест)\s+(?:уже\s+)?подтвержден[ао]
                    |подтвержда(?:ю|ем)\s+(?:цену|стоимость|наличие\s+мест)
                    |(?:есть|остались)\s+(?:свободные\s+)?(?:места|номера)(?=\s*(?:$|на\b|в\b|у\b))
                    |(?:места|номера)\s+(?:есть|доступны|гарантированы)
                    |в\s+(?:стоимость|цену)\s+(?:входят|входит|включ[её]н(?:ы|а|о)?)\s+'.$component.'
                )\b~iux', $part)) return true;
            // A reference to an earlier offer is distinct from a current inclusion.
            if (preg_match('~(*UCP)^\s*(?:по\s+(?:прошлому|предыдущему)\s+предложению
                |в\s+(?:прошлом|предыдущем)\s+(?:туре|предложении))\s+'.$component.'\s+включ[её]н(?:ы|а|о)?\s*$~iux',$part)) continue;
            if (preg_match('~(*UCP)\b'.$component.'\s+(?:уже\s+)?включ[её]н(?:ы|а|о)?\b~iu',$part))return true;
        }
        return false;
    }
}
