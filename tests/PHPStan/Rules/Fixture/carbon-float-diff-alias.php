<?php

use Carbon\Carbon;
use Carbon\CarbonImmutable;

function signedDiffAliases(Carbon $start, ?CarbonImmutable $end, $unresolved): void
{
    $start->floatDiffInDays($end);
    $end?->floatDiffInRealHours($start);
    $start->diffInRealMinutes($end);
    $unresolved->floatDiffInSeconds($start);
}
