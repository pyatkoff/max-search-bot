<?php
declare(strict_types=1);

/** Exact source transition for one V1 repair. The second release changes only work selection. */
final class ModeledConversionGhostRepair
{
    public const FROM=1797195600;
    public const UNTIL=1798059600;
    public const PREVIOUS='fff52120c0a44bf473e1a6c3325aa98f25db29be1f0e54de6517af37cbaf3f3c';
    public const FIRST='37a83be5b3199736873cf43839cdc50b5d5cdf5a7349dc0faf80e9987a1842d7';
    public const CURRENT='71afecf08bd18798506a4fa20f01031c74eeac1d69ffcd0c26b85250fc51477c';
    public const BEFORE_PROCESSOR='722a0064f46f7f03fc78b3a8c830b136a6fd143029dad01f143b0651fafec21d';
    public const PROCESSOR='c59a6cb04d6bd9fb7377a2d242bfb18a6aa566a1914fa2bff504821f87d18b04';

    public static function generations(string $namespace):array
    {
        return $namespace===self::CURRENT?[$namespace,self::FIRST]:[$namespace];
    }
}
