<?php

namespace MuhammadSadeeq\LaravelUpgradesRector\Tests\PHPStan\Rules\Fixture;

use Illuminate\Http\Request;

final class PlainHttpRequestImageRules extends Request
{
    public function rules(): array
    {
        return ['photo' => 'image'];
    }
}
