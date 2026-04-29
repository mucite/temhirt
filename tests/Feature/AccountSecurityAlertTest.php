<?php

namespace Tests\Feature;

use App\Mail\AccountChanged;
use App\Models\Session as SessionRow;
use App\Models\SmsMessage;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Coverage for the security tripwires on /settings/account:
 *
 *   - Sensitive changes (name, email, phone, password) all require the
 *     current password — closes the "stolen session, no password" path.
 *   - Every sensitive change pings an SMS to the OLD phone so the
 *     legitimate owner finds out even when the attacker just rotated
 *     the number on the way out.
 *   - Password change boots every other session belonging to that user
 *     so the attacker is logged out as soon as the legit owner rotates.
 *
 * Counts as an SMS-billing path under the subscription-tests-required
 * rule (the alert template charges normally — just bypasses quiet hours).
 */
class AccountSecurityAlertTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_phone_change_pings_old_phone_with_account_changed_alert(): void
    {
        // In-window so the gateway gets hit synchronously rather than
        // queued for 06:00 — keeps the test deterministic regardless of
        // the absent-followup quiet-hour deferral path.
        Carbon::setTestNow('2026-04-15 05:00:00');
        Mail::fake();

        $ctx = $this->actingAsPrincipal();
        $principal = $ctx['user'];
        $oldPhone = $principal->phone;
        $oldEmail = $principal->email;

        $this->post('/settings/account', [
            'name' => $principal->name,
            'email' => $principal->email,
            'phone' => '0911555444',
            'current_password' => 'hunter2hunter2',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $alert = SmsMessage::where('school_id', $ctx['school']->id)
            ->where('type', 'custom')
            ->where('recipient_phone', $oldPhone)
            ->first();
        $this->assertNotNull($alert,
            'an account_changed SMS must land in the audit log against the OLD phone');
        $this->assertSame('sent', $alert->status,
            'in-window account-changed alert must reach the gateway, not be deferred');
        $this->assertStringContainsString('Temhirt', $alert->body);

        // Email mirror: the same security tripwire goes to the OLD
        // email so an attacker who just rotated the address can't
        // suppress it.
        Mail::assertSent(AccountChanged::class, function ($mail) use ($oldEmail) {
            return $mail->hasTo($oldEmail);
        });
    }

    public function test_email_change_pings_old_phone_and_old_email(): void
    {
        Carbon::setTestNow('2026-04-15 05:00:00');
        Mail::fake();

        $ctx = $this->actingAsPrincipal();
        $principal = $ctx['user'];
        $oldEmail = $principal->email;

        $this->post('/settings/account', [
            'name' => $principal->name,
            'email' => 'newmail@example.test',
            'phone' => $principal->phone,
            'current_password' => 'hunter2hunter2',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(1, SmsMessage::where('school_id', $ctx['school']->id)
            ->where('type', 'custom')
            ->where('recipient_phone', $principal->phone)
            ->count(),
            'email change must trigger exactly one account_changed SMS to the principal\'s phone');

        // Email goes to the OLD email — even though the change was to
        // rotate the address, the alert must reach the inbox the
        // legitimate owner controls today.
        Mail::assertSent(AccountChanged::class, function ($mail) use ($oldEmail) {
            return $mail->hasTo($oldEmail);
        });
    }

    public function test_password_change_pings_old_phone_and_kills_other_sessions(): void
    {
        Carbon::setTestNow('2026-04-15 05:00:00');

        $ctx = $this->actingAsPrincipal();
        $principal = $ctx['user'];
        $currentSessionId = $ctx['sessionId'];

        // A second session for the same user simulates a stolen-cookie
        // scenario or the principal logged in on a second device. After
        // the password rotation we expect this row to be gone, while the
        // session driving this request must survive (the user shouldn't
        // be logged out of the form they just submitted).
        $strayId = Str::random(64);
        SessionRow::create([
            'id' => $strayId,
            'user_id' => $principal->id,
            'expires_at' => now()->addDays(30),
            'last_activity_at' => now(),
        ]);

        $this->post('/settings/account', [
            'name' => $principal->name,
            'email' => $principal->email,
            'phone' => $principal->phone,
            'current_password' => 'hunter2hunter2',
            'new_password' => 'brand-new-pass-123',
            'new_password_confirmation' => 'brand-new-pass-123',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(1, SmsMessage::where('school_id', $ctx['school']->id)
            ->where('type', 'custom')
            ->where('recipient_phone', $principal->phone)
            ->count());

        $this->assertNull(SessionRow::find($strayId),
            'a password rotation must terminate every session except the one that submitted the change');
        $this->assertNotNull(SessionRow::find($currentSessionId),
            'the current session must survive — the user is still mid-form');
    }

    public function test_name_change_requires_current_password(): void
    {
        Carbon::setTestNow('2026-04-15 05:00:00');

        $ctx = $this->actingAsPrincipal();
        $principal = $ctx['user'];

        // No current_password — the name change must be refused. Closes
        // the "session-stolen, password-unknown" impersonation path.
        $this->post('/settings/account', [
            'name' => 'Impersonator',
            'email' => $principal->email,
            'phone' => $principal->phone,
        ])->assertRedirect()->assertSessionHas('error');

        $this->assertSame($principal->name, User::find($principal->id)->name,
            'name must not change when current_password is missing');
        $this->assertSame(0, SmsMessage::query()->count(),
            'a refused change must not produce an SMS audit row');
    }

    public function test_name_change_with_password_succeeds_and_pings_old_phone(): void
    {
        Carbon::setTestNow('2026-04-15 05:00:00');

        $ctx = $this->actingAsPrincipal();
        $principal = $ctx['user'];

        $this->post('/settings/account', [
            'name' => 'New Name',
            'email' => $principal->email,
            'phone' => $principal->phone,
            'current_password' => 'hunter2hunter2',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('New Name', User::find($principal->id)->name);
        $this->assertSame(1, SmsMessage::where('type', 'custom')
            ->where('recipient_phone', $principal->phone)
            ->count());
    }

    public function test_no_op_save_does_not_send_security_alert(): void
    {
        Carbon::setTestNow('2026-04-15 05:00:00');
        Mail::fake();

        $ctx = $this->actingAsPrincipal();
        $principal = $ctx['user'];

        // Save the form with every field unchanged. No sensitive change
        // happened, so we must not pelt the principal with a false-alarm
        // "account changed" SMS or email.
        $this->post('/settings/account', [
            'name' => $principal->name,
            'email' => $principal->email,
            'phone' => $principal->phone,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(0, SmsMessage::query()->count(),
            'a no-op save must produce zero SMS rows — no alert, no log spam');
        Mail::assertNothingSent();
    }
}
