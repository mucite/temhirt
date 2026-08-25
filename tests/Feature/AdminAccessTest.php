<?php

namespace Tests\Feature;

use App\Models\Student;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_principal_hitting_admin_gets_403_with_branded_page(): void
    {
        $this->actingAsPrincipal();
        $r = $this->get('/admin');
        $r->assertStatus(403);
        // Assert through the translation key — the default UI language is
        // whatever APP_LOCALE says, so a hardcoded literal only tests the
        // locale the test env happens to be pinned to.
        $r->assertSee(e(__('errors.403.headline')), false);
    }

    public function test_unassigned_teacher_settings_pages_return_403_not_500(): void
    {
        // Brand-new teacher with NO teacher_classes pivot.
        $this->actingAsTeacher(['createClass' => false]);
        $this->get('/settings/teachers')->assertStatus(403);
        $this->get('/settings/billing')->assertStatus(403);
        $this->get('/settings/classes')->assertStatus(403);
    }

    public function test_subject_only_teacher_settings_pages_return_403_not_500(): void
    {
        // Abebe-style: class assigned, but is_primary=0 (subject teacher,
        // not the homeroom). The bug the UAT report flagged: this user
        // got "Something went wrong" instead of 403.
        $this->actingAsTeacher([
            'class' => ['name' => '5B', 'grade_level' => '5', 'section' => 'B'],
        ]);
        DB::table('teacher_classes')->update(['is_primary' => 0]);

        $this->get('/settings/teachers')->assertStatus(403);
        $this->get('/settings/billing')->assertStatus(403);
        $this->get('/settings/classes')->assertStatus(403);
    }

    public function test_dashboard_hides_announcement_quick_action_for_subject_only_teacher(): void
    {
        // Subject teacher (is_primary=0) cannot compose announcements.
        // The dashboard quick-action card must hide so a click doesn't
        // dead-end on the gated compose page. Pre-fix the card was
        // rendered for everyone — the announcements/index button was
        // already gated, but the dashboard tile was the bigger entry
        // point.
        $this->actingAsTeacher([
            'class' => ['name' => '5B', 'grade_level' => '5', 'section' => 'B'],
        ]);
        DB::table('teacher_classes')->update(['is_primary' => 0]);

        $r = $this->get('/dashboard');
        $r->assertOk();
        // Title for the "New announcement" quick-action tile, via its key
        // so the assertion holds in whatever the default UI language is.
        $r->assertDontSee(e(__('dash.quick.announce')), false);
    }

    public function test_subject_teacher_sees_attendance_locked_notice_after_noon(): void
    {
        // Subject teacher viewing the attendance page at 3pm: pre-fix the
        // role-mismatch banner ("you're not the attendance taker") shorted
        // before the locked-window banner — so a subject teacher had no
        // way to know whether attendance had been taken or simply hadn't
        // happened yet. Locked is informational; everyone benefits.
        Carbon::setTestNow('2026-04-15 12:00:00');  // 15:00 Addis = 12:00 UTC
        $ctx = $this->actingAsTeacher([
            'class' => ['name' => '5B', 'grade_level' => '5', 'section' => 'B'],
        ]);
        DB::table('teacher_classes')->update(['is_primary' => 0]);

        // Banners only render in the populated-class branch — drop one
        // student into the class so the view doesn't short to the
        // "no students yet" empty state.
        Student::create([
            'id' => (string) Str::uuid(),
            'school_id' => $ctx['school']->id,
            'class_id' => $ctx['class']->id,
            'name' => 'Liya',
            'parent_name' => 'Parent',
            'parent_phone' => '0911000777',
            'parent_language' => 'am',
            'is_active' => true,
        ]);

        $r = $this->get('/attendance');
        $r->assertOk();
        $r->assertSee(e(__('att.readonly.afterNoon')), false);
        // Role-mismatch banner must NOT appear — locked takes priority.
        $r->assertDontSee(e(__('att.readonly.notPrimary')), false);
    }
}
