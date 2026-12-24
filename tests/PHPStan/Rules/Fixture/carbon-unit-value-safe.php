<?php

use Carbon\Carbon;

class UnitValueCounter
{
    public function addDays(string|float $value): void {}
}

function unchangedUnitValues(
    Carbon $date,
    UnitValueCounter $counter,
    string|int $either,
    float $hours,
    int $count,
    $unresolved,
): void {
    $date->addDays(3);
    $date->addDays($count);
    $date->addDays((int) '3');
    $date->addDays(2.0);
    $date->addDays(floor($hours));
    $date->addDays(intdiv($count, 24));
    $date->addDays($unresolved);
    $date->addDays($either);
    $date->subDays('3');
    $date->addQuarters('3');
    $date->add('2 days');
    $date->addDays('soon');
    $date->addMonths(1.5);
    $date->day;
    $date->day();
    $counter->addDays('3');
    $counter->addDays($hours);
}
