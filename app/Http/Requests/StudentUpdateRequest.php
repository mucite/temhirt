<?php

namespace App\Http\Requests;

use App\Support\EthiopianPhone;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Update flavor of StudentStoreRequest — same shape, all fields
 * optional via `sometimes`. Phone is normalized in prepareForValidation
 * so the regex check is consistent with the create path.
 */
class StudentUpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->attributes->has('me');
    }

    protected function prepareForValidation(): void
    {
        if ($raw = $this->input('parent_phone')) {
            $normalized = EthiopianPhone::normalize($raw);
            if ($normalized) {
                $this->merge(['parent_phone' => $normalized]);
            }
        }
    }

    public function rules(): array
    {
        return [
            'name' => 'sometimes|string|min:2|max:100',
            'parent_name' => 'sometimes|string|min:2|max:100',
            'parent_phone' => 'sometimes|regex:'.EthiopianPhone::PATTERN,
            'class_id' => 'sometimes|string',
            'parent_language' => 'sometimes|in:am,en',
        ];
    }
}
