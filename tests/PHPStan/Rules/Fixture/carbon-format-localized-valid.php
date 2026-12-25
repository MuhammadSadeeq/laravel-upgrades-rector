<?php

namespace App;

use Carbon\CarbonImmutable;

function supportedFormats(CarbonImmutable $date): array
{
    return [
        $date->formatLocalized('%A %d %B %Y'),
        $date->formatLocalized('%Y-%m-%d %H:%M:%S'),
    ];
}
