<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Principal-only teacher invite. The controller still has to do
 * post-validation work — checking the email isn't already a user in
 * this school, building the structured assignments payload from the
 * nested array — but the rule shape lives here, away from the rest of
 * the inviteTeacher() body.
 */
class InviteTeacherRequest extends FormRequest
{
    public function authorize(): bool
    {
        $me = $this->attributes->get('me');

        return $me !== null && $me->isPrincipal();
    }

    public function rules(): array
    {
        return [
            'name' => 'required|string|min:2|max:255',
            'email' => 'required|email|max:320',
            'role' => 'nullable|in:teacher,principal',
            // Structured shape: assignments[classId][is_primary],
            // assignments[classId][subjects][].
            'assignments' => 'nullable|array',
            'assignments.*.is_primary' => 'nullable|boolean',
            'assignments.*.subjects' => 'nullable|array',
            'assignments.*.subjects.*' => 'string|max:60',
        ];
    }
}
