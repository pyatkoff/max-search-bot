<?php
declare(strict_types=1);

/** A whole reply naming the party size says nothing about the adult/child split. */
final class PartySizeParser
{
    public static function parse(string $text): ?int
    {
        $text = trim($text);
        $people = '(?:человек(?:а)?|чел|турист(?:а|ов)?)';
        if (preg_match('/\Aна\h+([2-9])\h*[-–—]?\h*[хx](?:\h+'.$people.')?[.!]?\z/ui', $text, $m)
            || preg_match('/\A(?:на\h+|нас\h+)?([1-9])\h*'.$people.'[.!]?\z/ui', $text, $m)
            || preg_match('/\Aнас\h+([1-9])[.!]?\z/ui', $text, $m)) {
            return (int)$m[1];
        }

        foreach ([
            2=>'дво', 3=>'тро', 4=>'четвер', 5=>'пятер', 6=>'шестер',
            7=>'семер', 8=>'восьмер', 9=>'девятер',
        ] as $count=>$stem) {
            $ending = $count < 4 ? 'е' : 'о';
            $plural = $count < 4 ? 'их' : 'ых';
            if (preg_match('/\A(?:нас\h+'.$stem.$ending.'|на\h+'.$stem.$plural.')[.!]?\z/ui', $text)) {
                return $count;
            }
        }
        return null;
    }
}
