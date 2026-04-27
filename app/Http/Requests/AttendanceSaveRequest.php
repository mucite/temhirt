<?php

namespace App\Http\Requests;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Attendance save — structural validation + same-day + noon-cutoff
 * backstops in one place.
 *
 * Tenancy / class-ownership / student-ownership checks stay in the
 * controller: they require DB lookups against the validated class_id
 * and student IDs and don't belong in a FormRequest.
 */
class AttendanceSaveRequest extends FormRequest
{
    /** Authenticated school routes already gate access. */
    public function authorize(): bool
    {
        return $this->attributes->has('me');
    }

    /**
     * The form submits `records` as a JSON-encoded string. Normalize it
     * to an array before the rules run, so the validator can step into
     * the structure.
     */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('records'))) {
            $decoded = json_decode($this->input('records'), true);
            $this->merge(['records' => is_array($decoded) ? $decoded : []]);
        }
    }

    public function rules(): array
    {
        return [
            'class_id'         => 'required|string',
            'date'             => 'required|date_format:Y-m-d',
            'records'          => 'required|array',
            'records.*.id'     => 'required|string',
            'records.*.status' => 'required|in:present,absent',
        ];
    }

    /**
     * After the structural rules pass, enforce the two domain rules
     * the controller used to do inline:
     *   1. The date must be today — past dates are read-only and future
     *      dates are nonsensical.
     *   2. Today's attendance has to be marked before noon
     *      (Africa/Addis_Ababa) — see AttendanceController::show for the
     *      product reasoning. This is the server backstop; the UI
     *      already greys out the controls after 12:00.
     */
    public function withValidator(Validator $v): void
    {
        $v->after(function (Validator $v) {
            if (! $v->errors()->isEmpty()) return; // skip if rules failed

            if ($this->input('date') !== now()->toDateString()) {
                $v->errors()->add('date', __('att.error.notToday'));
                return;
            }

            $localNow = CarbonImmutable::now('Africa/Addis_Ababa');
            if ($localNow->hour >= 12) {
                $v->errors()->add('date', __('att.error.afterNoon'));
            }
        });
    }
}
