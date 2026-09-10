<?php

namespace MuhammadSadeeq\LaravelUpgradesRector\Tests\PHPStan\Rules\Fixture;

use Illuminate\Foundation\Http\FormRequest;

final class ExplicitSvgRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'photo' => ['required', 'image:allow_svg'],
            'avatar' => 'nullable|image:allow_svg',
        ];
    }
}
