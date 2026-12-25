<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreShortUrlRequest extends FormRequest
{
    private const RESERVED = ['api', 'health', 'admin', 'docs', 'demo', 'up'];

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'long_url' => [
                'required',
                'string',
                'max:2048',
                'url:http,https', // Blocks javascript:, data:, file: payloads
            ],
            'custom_alias' => [
                'nullable',
                'string',
                'regex:/^[a-zA-Z0-9_-]{3,32}$/',
                function (string $attribute, mixed $value, \Closure $fail) {
                    if (in_array(strtolower((string) $value), self::RESERVED, true)) {
                        $fail('This custom alias is reserved.');
                    }
                },
            ],
            'expires_at' => [
                'nullable',
                'date',
                'after:now',
            ],
        ];
    }
}
