<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Coverage for the principal-only phone-number self-update on
 * /settings/account. Phone is the OTP recovery channel and the
 * billing-reminder destination, so the path needs the same friction
 * as the email change (current password re-entry, verification reset).
 */
class AccountUpdatePhoneTest extends TestCase
{
    use RefreshDatabase;

    public function test_principal_can_change_phone_with_current_password(): void
    {
        $ctx = $this->actingAsPrincipal();
        $principal = $ctx['user'];
        $oldPhone = $principal->phone;
        $newPhone = '0911555444';

        $this->post('/settings/account', [
            'name' => $principal->name,
            'email' => $principal->email,
            'phone' => $newPhone,
            'current_password' => 'hunter2hunter2',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $fresh = User::find($principal->id);
        $this->assertSame($newPhone, $fresh->phone);
        $this->assertNull($fresh->phone_verified_at,
            'changing the phone must reset phone_verified_at — the principal has to re-prove the new number');
    }

    public function test_phone_change_without_current_password_is_refused(): void
    {
        $ctx = $this->actingAsPrincipal();
        $principal = $ctx['user'];
        $oldPhone = $principal->phone;

        $this->post('/settings/account', [
            'name' => $principal->name,
            'email' => $principal->email,
            'phone' => '0911999888',
            // current_password intentionally omitted
        ])->assertRedirect()->assertSessionHas('error');

        $this->assertSame($oldPhone, User::find($principal->id)->phone,
            'phone must not change when the current password is missing');
    }

    public function test_phone_normalisation_accepts_loose_formats(): void
    {
        $ctx = $this->actingAsPrincipal();
        $principal = $ctx['user'];

        // Principal types "+251 911 555 444" — EthiopianPhone::normalize
        // should canonicalise to 0911555444 before validation runs.
        $this->post('/settings/account', [
            'name' => $principal->name,
            'email' => $principal->email,
            'phone' => '+251 911 555 444',
            'current_password' => 'hunter2hunter2',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('0911555444', User::find($principal->id)->phone);
    }

    public function test_unchanged_phone_does_not_require_password(): void
    {
        $ctx = $this->actingAsPrincipal();
        $principal = $ctx['user'];

        // Submit the same phone — no current password — must succeed and
        // must not reset phone_verified_at (no actual change happened).
        $this->post('/settings/account', [
            'name' => $principal->name,
            'email' => $principal->email,
            'phone' => $principal->phone,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertNotNull(User::find($principal->id)->phone_verified_at,
            'phone_verified_at must remain set when phone is unchanged');
    }

    public function test_teacher_phone_is_read_only(): void
    {
        $ctx = $this->actingAsTeacher();
        $teacher = $ctx['user'];
        $originalPhone = $teacher->phone;

        // Teacher submits a new phone value. The form for teachers is
        // read-only; if a crafted POST sneaks the field in, the
        // controller must silently ignore it (the validation rule for
        // 'phone' is only added when isPrincipal()).
        $this->post('/settings/account', [
            'phone' => '0911000000',
            'current_password' => 'hunter2hunter2',
        ])->assertRedirect();

        $this->assertSame($originalPhone, User::find($teacher->id)->phone,
            'teacher phone must not be writable from /settings/account');
    }

    public function test_invalid_phone_pattern_rejected(): void
    {
        $ctx = $this->actingAsPrincipal();
        $principal = $ctx['user'];

        $this->post('/settings/account', [
            'name' => $principal->name,
            'email' => $principal->email,
            'phone' => '12345',
            'current_password' => 'hunter2hunter2',
        ])->assertRedirect()->assertSessionHasErrors('phone');

        $this->assertSame($principal->phone, User::find($principal->id)->phone);
    }
}
