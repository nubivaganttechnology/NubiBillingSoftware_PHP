<?php

namespace App\Http\Requests\SuperAdmin;

use Illuminate\Foundation\Http\FormRequest;

class StoreTermsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->isAdmin();
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'version' => is_string($this->input('version')) ? trim($this->input('version')) : $this->input('version'),
            'title' => is_string($this->input('title')) ? trim($this->input('title')) : $this->input('title'),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'version' => ['required', 'string', 'max:50', 'regex:/^[A-Za-z0-9._-]+$/', 'unique:terms_and_conditions,version'],
            'title' => ['required', 'string', 'max:255'],
            'content' => ['required', 'string'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'version.required' => 'Version is required.',
            'version.regex' => 'Version may only contain letters, numbers, dots, underscores, and hyphens.',
            'version.unique' => 'This Terms & Conditions version already exists.',
            'title.required' => 'Title is required.',
            'content.required' => 'Content is required.',
        ];
    }
}
