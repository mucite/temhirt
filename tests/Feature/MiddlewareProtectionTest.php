<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Spot-check that the middleware aliases on web.php actually do their
 * job. If any of these regress, the whole tenant model collapses
 * silently — a teacher could view another school's data, or an
 * unauth visitor could hit /students.
 */
class MiddlewareProtectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_unauth_request_to_dashboard_redirects_to_login(): void
    {
        $this->get('/dashboard')->assertRedirect('/login');
    }

    public function test_unauth_request_to_attendance_redirects_to_login(): void
    {
        $this->get('/attendance')->assertRedirect('/login');
    }

    public function test_unauth_request_to_students_redirects_to_login(): void
    {
        $this->get('/students')->assertRedirect('/login');
    }

    public function test_teacher_cannot_hit_principal_only_settings_routes(): void
    {
        // settings/school is in the 'principal' middleware group.
        $this->actingAsTeacher();
        $this->get('/settings/school')->assertForbidden();
    }

    public function test_principal_can_hit_principal_only_settings_routes(): void
    {
        $this->actingAsPrincipal();
        $resp = $this->get('/settings/school');
        // Either 200 (renders) or a redirect within the app — anything but 403.
        $this->assertNotEquals(403, $resp->status(),
            'principal must NOT be forbidden on principal-only routes');
    }

    public function test_logged_in_user_redirected_away_from_login_page(): void
    {
        // The 'guest' alias is RedirectIfAuthSchool — already-logged-in
        // users should be bounced out of /login back to /dashboard.
        $this->actingAsPrincipal();
        $this->get('/login')->assertRedirect('/dashboard');
    }
}
