<?php

namespace App\Http\Requests;

use App\Rules\MaxBytes;
use App\Support\PostSanitizer;
use Illuminate\Foundation\Http\FormRequest;

class StorePostRequest extends FormRequest
{
    public function authorize(): bool
    {
        return auth('sanctum')->check();
    }

    public function rules(): array
    {
        return [
            'title' => 'required|string|max:255',
            'content' => ['required', 'string', new MaxBytes(MaxBytes::TEXT_COLUMN)],
            'user_id' => 'prohibited',
        ];
    }

    /**
     * Prepare/sanitize data BEFORE validation
     */
    protected function prepareForValidation()
    {
        $this->merge(PostSanitizer::clean($this->only(['content'])));
    }
}