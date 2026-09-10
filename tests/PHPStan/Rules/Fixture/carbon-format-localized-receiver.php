<?php

namespace App;

final class OtherDate
{
    public function formatLocalized(string $format): string
    {
        return $format;
    }
}

function nonCarbonFormat(OtherDate $date): string
{
    return $date->formatLocalized('%U');
}
