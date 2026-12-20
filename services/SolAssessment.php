<?php
declare(strict_types=1);

/** Shared contract for private pre-handoff forecasts. Priority is response urgency. */
final class SolAssessment
{
    public const VERSION = 1;

    public static function valid(array $assessment): bool
    {
        $pct = $assessment['purchase_30d_pct'] ?? null;
        return is_int($pct) && $pct >= 0 && $pct <= 100
            && in_array($assessment['priority'] ?? null, ['low','normal','high'], true)
            && in_array($assessment['reason_code'] ?? null, ['browse','planning','specific','booking','urgent','support','unclear'], true);
    }
}
