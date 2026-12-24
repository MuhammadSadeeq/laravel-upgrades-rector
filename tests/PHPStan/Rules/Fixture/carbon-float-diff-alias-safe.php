<?php

use Carbon\Carbon;

class SignedDiffCalculator
{
    public function floatDiffInDays(Carbon $date): float
    {
        return 1.0;
    }
}

function explicitDiffAliases(Carbon $start, Carbon $end, SignedDiffCalculator $calculator): void
{
    $start->floatDiffInDays($end, true);
    $start->floatDiffInDays($end, false);
    $start->diffInRealHours($end, absolute: true);
    $start->diffInUTCHours($end);
    $start->diffInDays($end);
    $calculator->floatDiffInDays($end);
}
