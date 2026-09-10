<?php

namespace App;

use Carbon\CarbonImmutable;

function unsupportedFormats(CarbonImmutable $date): array
{
    $percent = $date->formatLocalized('%%');
    $weekSunday = $date->formatLocalized('%U');
    $weekMonday = $date->formatLocalized('%W');
    $localeDateTime = $date->formatLocalized('%c');
    $localeDate = $date->formatLocalized('%x');
    $localeTime = $date->formatLocalized('%X');

    return [$percent, $weekSunday, $weekMonday, $localeDateTime, $localeDate, $localeTime];
}
