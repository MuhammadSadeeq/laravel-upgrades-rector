<?php

namespace MuhammadSadeeq\LaravelUpgradesRector\Tests\PHPStan\Rules\Fixture;

final class UnrelatedImageRules
{
    public function rules(): array
    {
        return ['photo' => 'image'];
    }
}
