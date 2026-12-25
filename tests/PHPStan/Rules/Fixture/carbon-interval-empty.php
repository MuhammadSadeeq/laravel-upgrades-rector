<?php

use Carbon\CarbonInterval;

function emptyCarbonIntervals(): void
{
    new CarbonInterval;
    new CarbonInterval;
    CarbonInterval::create();
}
