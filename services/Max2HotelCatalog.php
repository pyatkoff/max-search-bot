<?php
declare(strict_types=1);

/** Public hotel identities. The numeric part of max_<TVID> is never an internal or publication ID. */
final class Max2HotelCatalog
{
    private const MAP = [
        'max_228'  => ['69',   'Carina Beach Resort',            'Индия'],
        'max_516'  => ['238',  'Uni Sharm Aqua Park',           'Египет'],
        'max_877'  => ['390',  'Heritage Village Resort & Spa', 'Индия'],
        'max_1554' => ['740',  'The Marmara Antalya',           'Турция'],
        'max_1654' => ['4113', 'Baia Bodrum',                   'Турция'],
        'max_2077' => ['4491', 'The Westin Siray Bay Resort & Spa', 'Таиланд'],
        'max_3726' => ['7854', 'Evripidis Hotel',               'Греция'],
        'max_3737' => ['7857', 'Olea Garden',                   'Греция'],
    ];

    public static function row(string $offer): ?array
    {
        if (!isset(self::MAP[$offer])) return null;
        [$id, $name, $country] = self::MAP[$offer];
        return ['tvid'=>substr($offer, 4), 'anytour_id'=>$id, 'name'=>$name, 'country'=>$country];
    }
}
