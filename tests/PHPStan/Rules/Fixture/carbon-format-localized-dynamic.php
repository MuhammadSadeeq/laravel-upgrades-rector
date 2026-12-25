<?php

namespace App;

use Carbon\CarbonImmutable;

function dynamicFormat(CarbonImmutable $date, string $format): string
{
    return $date->formatLocalized($format);
}
