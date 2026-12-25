<?php

namespace MuhammadSadeeq\LaravelUpgradesRector\Tests\PHPStan\Rules\Fixture;

use Illuminate\Foundation\Http\FormRequest;

final class FormRequestImagePositive extends FormRequest
{
    public function rules(): array
    {
        return [
            'photo' => ['required', 'image'],
            'thumbnail' => 'nullable|image',
        ];
    }
}
