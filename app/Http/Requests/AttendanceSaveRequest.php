<?php

namespace App\Http\Requests;

use App\Support\EthiopianTime;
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
            'class_id' => 'required|string',
            'date' => 'required|date_format:Y-m-d',
            'records' => 'required|array',
            'records.*.id' => 'required|string',
            'records.*.status' => 'required|in:present,absent',
        ];
    }

    /**
     * After the structural rules pass, enforce the domain rules:
     *   1. The date must be today — past dates are read-only and future
     *      dates are nonsensical.
     *   2. Save window matches the school day: 06:00–11:59 Addis Ababa.
     *      Before 06:00 is "kids haven't arrived yet"; after 12:00 is
     *      "school day's halfway done, an absent SMS now feels like
     *      nagging". Aligning the save window with both the SMS send
     *      window and the realistic take-roll moment also means
     *      attendance SMS always fires immediately — no awkward
     *      "save at midnight, parent gets it tomorrow morning" path.
     */
    public function withValidator(Validator $v): void
    {
        $v->after(function (Validator $v) {
            if (! $v->errors()->isEmpty()) {
                return;
            } // skip if rules failed

            if ($this->input('date') !== CarbonImmutable::now('Africa/Addis_Ababa')->toDateString()) {
                $v->errors()->add('date', __('att.error.notToday'));

                return;
            }

            $localNow = CarbonImmutable::now('Africa/Addis_Ababa');
            $start = (string) config('services.sms.send_window_start', '06:00');
            if ($localNow->format('H:i') < $start) {
                $v->errors()->add('date', __('att.error.beforeSchoolDay', ['time' => EthiopianTime::format($start)]));

                return;
            }
            if ($localNow->hour >= 12) {
                $v->errors()->add('date', __('att.error.afterNoon'));
            }
        });
    }
}
