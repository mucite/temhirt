<?php

namespace Tests\Unit;

use App\Http\Controllers\TwoFactorController;
use App\Models\User;
use PragmaRX\Google2FAQRCode\Google2FA;
use Tests\TestCase;

/**
 * A TOTP code stays valid for about 90 seconds; it must still only work
 * once, so a code captured in a phishing relay can't be replayed.
 */
class TotpReplayTest extends TestCase
{
    public function test_a_totp_code_works_once(): void
    {
        $user = new User;
        $user->id = 'user-1';
        $user->totp_secret = 'JBSWY3DPEHPK3PXP';
        $code = (new Google2FA)->getCurrentOtp('JBSWY3DPEHPK3PXP');

        $this->assertTrue(TwoFactorController::verifyCode($user, $code));
        $this->assertFalse(TwoFactorController::verifyCode($user, $code));
    }
}
