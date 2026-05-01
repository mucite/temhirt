<?php

namespace App\Http\Requests;

use App\Http\Controllers\AuthController;
use App\Rules\CityForRegion;
use App\Support\EthiopianPhone;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

/**
 * Public signup payload — every K-8 school's first POST. Open route, so
 * no auth gate; rate limiting + the actual identity binding (license,
 * principal phone OTP) happens downstream.
 */
class RegisterSchoolRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Pre-normalise both phone fields so the regex check sees the
     * canonical 0XXXXXXXXX shape regardless of what the principal typed
     * (+251 9XXXXXXXX, 9XXXXXXXX, …).
     */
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
            'email' => 'required|email|max:320',
            'password' => ['required', 'string', Password::defaults()],
        ];
    }
}
