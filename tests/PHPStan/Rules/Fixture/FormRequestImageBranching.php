<?php

namespace MuhammadSadeeq\LaravelUpgradesRector\Tests\PHPStan\Rules\Fixture;

use Illuminate\Foundation\Http\FormRequest;

final class FormRequestImageBranching extends FormRequest
{
    public function rules(): array
    {
        if (random_int(0, 1) === 1) {
            return ['photo' => 'image'];
        }

        return ['photo' => ['sometimes', 'image']];
    }
}
