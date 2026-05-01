<?php

namespace App\Rules;

use App\Http\Controllers\AuthController;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Validate the `city` field against the selected `region`. Chartered
 * cities (Addis Ababa, Dire Dawa) must use a value from their sub-city
 * enum; everywhere else the city is free text and any non-empty string
 * passes (the underlying `string|max:N` rule covers shape).
 *
 * Lives as a rule object so signup, KYC-resubmit, and admin-create
 * Form Requests share one source of truth instead of three near-
 * identical closures drifting apart over time.
 */
class CityForRegion implements ValidationRule
{
    public function __construct(private readonly ?string $region) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $allowed = AuthController::subCitiesFor($this->region);
        if ($allowed !== null && ! in_array($value, $allowed, true)) {
            $fail(__('auth.signup.invalidSubCity'));
        }
    }
}
