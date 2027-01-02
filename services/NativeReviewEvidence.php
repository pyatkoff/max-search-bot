<?php
declare(strict_types=1);

require_once __DIR__.'/CallbackGeneration.php';
require_once __DIR__.'/CountryValueContract.php';
require_once __DIR__.'/TourResultsService.php';

/** Local mirror only. No lookup of current needs, adjacent events or external pages. */
final class NativeReviewEvidence
{
    private const FIELDS = ['date','adults','children','child_ages','nights','city','country'];
    private const COUNTRY_BASES = ['wizard_text','wizard_button','parsed_parameter'];
    // Only the fixed choices offered by DialogueView::country. Never echo an arbitrary directory ID.
    private const COUNTRIES = [4=>'Турция',1=>'Египет',2=>'Таиланд',9=>'ОАЭ',8=>'Мальдивы',12=>'Шри-Ланка'];

    private static function receipt(string $text, array $facts): array
    {
        return ['quality_reply'=>['version'=>1,'text_sha256'=>hash('sha256',$text)] + $facts];
    }

    public static function sourceStart(string $text, string $trigger, array $missing): array
    {
        if (!in_array($trigger,['bot_started','start'],true) || !self::validFields($missing)) return [];
        return self::receipt($text,['kind'=>'source_start','trigger'=>$trigger,'missing'=>$missing]);
    }

    private static function validFields(mixed $fields): bool
    {
        if (!is_array($fields) || !array_is_list($fields) || count($fields)>count(self::FIELDS)) return false;
        foreach ($fields as $field) if (!in_array($field,self::FIELDS,true)) return false;
        return count(array_unique($fields))===count($fields);
    }

    public static function searchResults(array $model): array
    {
        return TourResultsService::hasSearchButton($model)
            ? self::receipt($model['text'],['kind'=>'search_results','search_button'=>true]) : [];
    }

    public static function tripSummary(string $text, string $basis): array
    {
        return in_array($basis,self::COUNTRY_BASES,true)
            ? self::receipt($text,['kind'=>'trip_summary','country_basis'=>$basis]) : [];
    }

    public static function click(string $raw): ?array
    {
        $click=['kind'=>'callback','basis'=>'recorded_click'];
        if ($raw==='source_choice_manager') return $click+['action'=>'request_manager'];
        if ($raw==='source_choice_ai') return $click+['action'=>'self_service'];
        $parsed=CallbackGeneration::parse($raw);
        $base=$parsed['payload']??$raw;
        if ($parsed && CallbackGeneration::wrap($base,$parsed['generation'])!==$raw) return null;
        if (in_array($base,['edit_country','show_tours','edit_params','back_check','manager_request','manager_after_tours'],true)) {
            return $click+['action'=>$base];
        }
        $id=CountryValueContract::fromCallbackPayload($base);
        return isset(self::COUNTRIES[$id]) ? $click+['action'=>'pick_country','country'=>self::COUNTRIES[$id]] : null;
    }

    public static function label(array $click, string $fallback): string
    {
        return match ($click['action']) {
            'request_manager'=>'Нажата кнопка вызова менеджера',
            'self_service'=>'Нажата кнопка самостоятельного подбора',
            'pick_country'=>'Нажата кнопка выбора страны «'.$click['country'].'»',
            default=>$fallback,
        };
    }

    public static function reply(string $channel, string $text, array $metadata): ?array
    {
        $delivery = $metadata['sol_delivery'] ?? null;
        if (in_array($channel, ['max','telegram'], true) && is_array($delivery)
            && ($delivery['version'] ?? null) === 1 && ($delivery['text_sha256'] ?? null) === hash('sha256',$text)
            && in_array($delivery['kind'] ?? null, ['sol_question','sol_advice','sol_stop','local_fallback'], true)) {
            return ['kind'=>$delivery['kind'], 'basis'=>'recorded_send'];
        }
        $r=$metadata['quality_reply']??null;
        $bound=is_array($r) && ($r['version']??null)===1 && ($metadata['has_buttons']??null)===true
            && ($r['text_sha256']??null)===hash('sha256',$text);
        if ($text===TourResultsService::PREPARING_TEXT) {
            return ['kind'=>'search_preparing','basis'=>'exact_template'];
        }
        if (TourResultsService::isResultsText($text)) {
            $sent=$bound && ($r['kind']??null)==='search_results' && ($r['search_button']??null)===true;
            return ['kind'=>'search_results','basis'=>$sent?'recorded_send':'exact_template',
                'search_button'=>$sent?true:null,'page_fetched'=>false];
        }
        if ($bound && ($r['kind']??null)==='source_start' && self::validFields($r['missing']??null)
            && (($channel==='max' && ($r['trigger']??null)==='bot_started')
                || (in_array($channel,['max','telegram'],true) && ($r['trigger']??null)==='start'))) {
            return ['kind'=>'source_start','basis'=>'recorded_send','trigger'=>$r['trigger'],'missing'=>$r['missing']];
        }
        $summary=$metadata['trip_summary']??null;
        if (is_array($summary) && ($summary['version']??null)===1 && is_string($summary['text']??null)
            && ($metadata['has_buttons']??null)===true) {
            $facts=['kind'=>'trip_summary','basis'=>'summary_snapshot','customer_confirmed'=>null];
            if ($bound && ($r['kind']??null)==='trip_summary' && in_array($r['country_basis']??null,self::COUNTRY_BASES,true)) {
                $facts['country_basis']=$r['country_basis'];
            }
            return $facts;
        }
        return null;
    }
}
