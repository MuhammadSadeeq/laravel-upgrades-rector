<?php

use Carbon\Carbon;

/** @param numeric-string $numeric */
function changedUnitValues(Carbon $date, string $numeric, string $input, float $hours, int $count): void
{
    $date->addDays('3');
    $date->addMonthsNoOverflow($numeric);
    $date->setYear($input);
    $date->month('3');
    $date->addDays(1.5);
    $date->subHours($hours);
    $date->addWeek($count / 7);
}
