<?php

namespace App\Http\Requests;

use App\Http\Controllers\AuthController;
use App\Rules\CityForRegion;
use App\Support\EthiopianPhone;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

/**
 * White-glove admin path for creating a school. Mirrors the public
 * signup request but enforces a unique-email check at validation time
 * (the public flow accepts any email and re-rolls if it collides;
 * platform admin wants the error fast).
 *
 * Authorization is the route's super-admin middleware — the request
 * just confirms a `me` is in scope.
 */
class AdminCreateSchoolRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->attributes->has('me');
    }

    protected function prepareForValidation(): void
    {
        foreach (['school_phone', 'principal_phone'] as $field) {
            if ($raw = $this->input($field)) {
                $n = EthiopianPhone::normalize($raw);
                if ($n) {
                    $this->merge([$field => $n]);
                }
            }
        }
    }

    public function rules(): array
    {
        return [
            'school_name' => 'required|string|max:255',
            'school_phone' => 'required|regex:'.EthiopianPhone::PATTERN,
            'license_number' => 'required|string|max:64',
            'region' => 'required|in:'.implode(',', AuthController::REGIONS),
            'city' => ['required', 'string', 'max:64', new CityForRegion($this->input('region'))],
            'address' => 'nullable|string|max:255',
            'principal_name' => 'required|string|max:255',
            'principal_phone' => 'required|regex:'.EthiopianPhone::PATTERN,
            'email' => 'required|email|max:320|unique:users,email',
            'password' => ['required', 'string', Password::defaults()],
        ];
    }
}
