<?php

namespace App\Http\Requests;

use App\Rules\PublicDestinationUrl;
use Illuminate\Foundation\Http\FormRequest;

class UpdateDestinationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'name' => trim((string) $this->input('name')),
            'url' => trim((string) $this->input('url')),
            'active' => $this->boolean('active'),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'url' => ['bail', 'required', 'string', 'max:2048', 'url:http,https', app(PublicDestinationUrl::class)],
            'active' => ['boolean'],
        ];
    }
}
