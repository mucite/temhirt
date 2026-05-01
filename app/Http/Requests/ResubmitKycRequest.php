<?php

namespace App\Http\Requests;

use App\Http\Controllers\AuthController;
use App\Rules\CityForRegion;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Principal-driven KYC resubmit. Only fires when the school is in
 * `kyc_status='rejected'`; the controller still gates on that state
 * because the request can't see the school row at validation time.
 */
class ResubmitKycRequest extends FormRequest
{
    public function authorize(): bool
    {
        $me = $this->attributes->get('me');

        return $me !== null && $me->isPrincipal();
    }

    public function rules(): array
    {
        return [
            'name' => 'required|string|max:255',
            'license_number' => 'required|string|max:100',
            'region' => 'required|in:'.implode(',', AuthController::REGIONS),
            'city' => ['required', 'string', 'max:100', new CityForRegion($this->input('region'))],
            'note' => 'nullable|string|max:500',
        ];
    }
}
