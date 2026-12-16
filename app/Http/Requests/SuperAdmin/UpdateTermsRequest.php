<?php

namespace App\Http\Requests\SuperAdmin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateTermsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->isAdmin();
    }

    protected function prepareForValidation(): void
    {
        $updates = [];
        if ($this->has('version') && is_string($this->input('version'))) {
            $updates['version'] = trim($this->input('version'));
        }
        if ($this->has('title') && is_string($this->input('title'))) {
            $updates['title'] = trim($this->input('title'));
        }
        if ($updates !== []) {
            $this->merge($updates);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $id = $this->route('id');

        return [
            'version' => [
                'sometimes',
                'required',
                'string',
                'max:50',
                'regex:/^[A-Za-z0-9._-]+$/',
                Rule::unique('terms_and_conditions', 'version')->ignore($id),
            ],
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'content' => ['sometimes', 'required', 'string'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'version.required' => 'Version cannot be empty.',
            'version.regex' => 'Version may only contain letters, numbers, dots, underscores, and hyphens.',
            'version.unique' => 'This Terms & Conditions version already exists.',
            'title.required' => 'Title cannot be empty.',
            'content.required' => 'Content cannot be empty.',
        ];
    }
}
