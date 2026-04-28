<?php

namespace App\Http\Requests;

use App\Support\EthiopianPhone;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Validate + normalize input for adding a single student. The phone
 * normalization runs in prepareForValidation so the regex check sees
 * the canonical 0XXXXXXXXX shape regardless of what the principal typed
 * (+251 9XXXXXXXX, 9XXXXXXXX, etc.).
 *
 * Tenancy checks (class belongs to this school, teacher has access)
 * stay in the controller — they require the validated class_id to do
 * a DB lookup, which doesn't fit FormRequest's lifecycle cleanly.
 */
class StudentStoreRequest extends FormRequest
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
            'name' => 'required|string|min:2|max:100',
            'parent_name' => 'required|string|min:2|max:100',
            'parent_phone' => 'required|regex:'.EthiopianPhone::PATTERN,
            'class_id' => 'required|string',
            'parent_language' => 'nullable|in:am,en',
        ];
    }
}
