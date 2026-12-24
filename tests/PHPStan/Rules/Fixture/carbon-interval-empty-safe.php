<?php

use Carbon\CarbonInterval;

function explicitCarbonIntervals(): void
{
    new CarbonInterval(1);
    new CarbonInterval(null);
    CarbonInterval::create(years: 1);
    CarbonInterval::year();
    CarbonInterval::days();
    new DateInterval('P1D');
}
