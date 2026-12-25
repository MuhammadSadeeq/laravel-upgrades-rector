<?php

namespace MuhammadSadeeq\LaravelUpgradesRector\Tests\PHPStan\Rules\Fixture;

use Illuminate\Foundation\Http\FormRequest;

abstract class FormRequestImageBase extends FormRequest
{
    public function rules(): array
    {
        return ['photo' => 'image'];
    }
}
