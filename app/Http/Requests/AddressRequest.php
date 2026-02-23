<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class AddressRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'base_gate' => ['required', 'string', 'exists:gates,name'],
            'account' => ['required', 'integer', 'min:0'],
            'change' => ['required', 'integer', 'min:0'],
            'address_index' => ['required', 'integer', 'min:0'],
        ];
    }
}
