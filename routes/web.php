<?php

use App\Http\Controllers\Admin\AccountController as AdminAccountController;
use App\Http\Controllers\Admin\DashboardController as AdminDashboardController;
use App\Http\Controllers\Admin\QueueController as AdminQueueController;
use App\Http\Controllers\Admin\SchoolsController as AdminSchoolsController;
use App\Http\Controllers\AnnouncementsController;
use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BillingController;
use App\Http\Controllers\ClassScopeController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\GradesController;
use App\Http\Controllers\LandingController;
use App\Http\Controllers\LangController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\SmsLogController;
use App\Http\Controllers\StudentsController;
use App\Http\Controllers\TwoFactorController;
use App\Http\Controllers\WebhookController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web routes
|--------------------------------------------------------------------------
| Single file because the app is small. Group middleware applies once at
| the top — every route inherits it.
|
| - 'guest'          : pages for un-authed users (login, signup, forgot)
| - 'auth.school'    : custom guard that injects $me + class scope + UI lang
| - 'principal'      : restrict to principal/admin roles
*/

// ── Public marketing surface ────────────────────────────────
// `/` (English, the default locale) and `/am` (Amharic) are SEO-distinct
// URLs — same content, different language. Each is independently
// crawlable, which lets Google rank them on the queries each language
// actually serves. /sitemap.xml + /robots.txt hand the public URLs to
// crawlers; everything authed stays out.
//
// `/en` was the English URL before English became the default. It stays
// as a 301 to `/` so the already-indexed URL consolidates its ranking
// signals onto the canonical root instead of 404ing.
Route::get('/', [LandingController::class, 'index'])->name('home');
Route::get('/am', [LandingController::class, 'indexAm'])->name('home.am');
Route::redirect('/en', '/', 301);
Route::get('/sitemap.xml', [LandingController::class, 'sitemap']);
Route::get('/robots.txt', [LandingController::class, 'robots']);

// IndexNow host-ownership probe. Bing/Yandex/etc. fetch /{key}.txt and
// only honour our URL submissions if the body matches the key. We only
// register the route when a key is configured — without that there's
// nothing to verify and an empty file would let anyone claim the host.
if ($indexNowKey = config('services.seo.indexnow_key')) {
    Route::get("/{$indexNowKey}.txt",
        fn () => response($indexNowKey, 200, ['Content-Type' => 'text/plain']));
}

// External cron pinger. When CRON_TICK_TOKEN is set, an off-host service
// (cron-job.org, EasyCron, GitHub Actions) hits this URL every minute
// and runs schedule:run on our behalf. Used on hosts without working
// system cron — Plesk shared with SSH forbidden, etc.
//   - Constant-time token compare so timing attacks can't probe the secret.
//   - throttle:120,1 keeps a leaked token from being weaponized into a
//     DoS via repeated schedule:run invocations.
//   - Disabled when no token is set so the route doesn't exist at all
//     (fewer attack surfaces; nothing to brute-force).
if (config('services.cron.tick_token') !== '') {
    Route::get('/internal/cron-tick', function (Request $request) {
        $expected = (string) config('services.cron.tick_token');
        $given = (string) $request->query('token', '');
        if (! hash_equals($expected, $given)) {
            return response()->json(['ok' => false], 403);
        }
        Artisan::call('schedule:run');

        return response()->json(['ok' => true, 'at' => now()->toIso8601String()]);
    })->middleware('throttle:120,1');
}

// Reference content for the "school SMS Ethiopia" query. This slug used
// to render the signup form; a form gives a search engine nothing to rank
// and Google clustered it with /login as a near-duplicate shell. The form
// moved to /signup and the keyword URL now carries the actual article, so
// the 200 stays on the URL Google already has indexed.
Route::view('/school-sms-ethiopia', 'marketing.school-sms')->name('guide.schoolSms');

// Legal — public, indexable. Linked from landing footer + signup form
// + the data-handling banners. Lawyers should review the lang strings.
Route::view('/terms', 'legal.terms')->name('legal.terms');
Route::view('/privacy', 'legal.privacy')->name('legal.privacy');
Route::view('/dpa', 'legal.dpa')->name('legal.dpa');

// ── Public auth ──────────────────────────────────────────────
// Rate limits per IP. Numbers calibrated for the cost of each abuse path:
//   login           : 5/min  → password brute-force protection
//   signup          : 3/hour → spam school creation
//   forgot-password : 3/10min → drains SMS budget; tight cap
//   reset-password  : 5/min  → token-guess attempts
//   join/{token}    : 5/min  → token-guess + invite spam
Route::middleware('guest')->group(function () {
    Route::view('/login', 'auth.login')->name('login');
    // throttle:login = named limiter (see AppServiceProvider), keyed by
    // IP + submitted email at 20/min. Per-IP-alone was too tight for
    // schools behind one shared NAT IP — the morning login rush tripped
    // a single 10/min bucket for the whole staff. The hard security gate
    // against credential stuffing is PasswordAttemptLimiter (per-email,
    // 5/15min).
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');

    // Signup sits on a neutral path and is noindex,follow — it's a form,
    // not a landing page. The keyword slug it used to occupy serves the
    // guide page above, which links here. Every internal CTA goes through
    // route('register'), so nothing hardcodes the path.
    Route::view('/signup', 'auth.signup')->name('register');
    Route::post('/signup', [AuthController::class, 'register'])->middleware('throttle:3,60');

    Route::get('/forgot-password', [AuthController::class, 'showForgot'])->name('password.request');
    Route::post('/forgot-password', [AuthController::class, 'sendReset'])->middleware('throttle:3,10');
    Route::get('/reset-password', [AuthController::class, 'showResetForm'])->name('password.reset');
    Route::post('/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:5,1');

    Route::get('/join/{token}', [AuthController::class, 'showJoin'])->name('invite.accept');
    Route::post('/join/{token}', [AuthController::class, 'acceptJoin'])->middleware('throttle:5,1');

    // 2FA challenge — accessible to logged-out users mid-login (the cached
    // pending-state proves they passed the password step).
    Route::get('/two-factor', [TwoFactorController::class, 'showChallenge'])->name('two-factor.challenge');
    // throttle:two-factor = named limiter (see AppServiceProvider), keyed by
    // the pending account (user_id) at 8/5min — not IP. Per-IP-alone was the
    // same shared-NAT trap as login: a school on one router 429'd the whole
    // staff. Keying on the account also keeps this as a real TOTP brute-force
    // gate (it's the only one) across rotating source IPs.
    Route::post('/two-factor', [TwoFactorController::class, 'submitChallenge'])
        ->middleware('throttle:two-factor');
});

Route::post('/logout', [AuthController::class, 'logout'])
    ->name('logout')
    ->middleware('auth.school');

// ── Language toggle (works for both guest + authed) ──────────
Route::post('/lang', [LangController::class, 'set'])->name('lang.set');

// ── Authenticated app ────────────────────────────────────────
Route::middleware('auth.school')->group(function () {

    // Phone verification (OTP) — open even when phone is unverified, so
    // the user can complete it after signup. Tight throttles: max 3 OTPs
    // per 10 min (SMS cost protection), max 10 verification attempts per
    // 5 min (anti-brute-force; Cache layer also caps at 5 wrong codes).
    Route::get('/verify-phone', [AuthController::class, 'showVerifyPhone'])->name('verify.phone');
    Route::post('/verify-phone/send', [AuthController::class, 'sendVerifyPhone'])
        ->middleware('throttle:3,10')->name('verify.phone.send');
    Route::post('/verify-phone', [AuthController::class, 'submitVerifyPhone'])
        ->middleware('throttle:10,5')->name('verify.phone.submit');
    Route::post('/verify-phone/skip', [AuthController::class, 'skipVerifyPhone'])->name('verify.phone.skip');

    Route::get('/dashboard', [DashboardController::class, 'show'])->name('dashboard');
    // Self-send a test SMS to the principal's own phone — used live during
    // sales demos so the principal sees the SMS land on their own device.
    // Throttle prevents button-spamming the AfroMessage tier.
    // Throttle: 5 per minute. Tight enough that a runaway click loop
    // can't drain the school's SMS bucket (a click costs 1 SMS), loose
    // enough for an actual sales demo where the principal might want
    // to re-trigger the button a few times to show colleagues. The
    // previous 3-per-5-minutes was too punishing — locked the user
    // out for a full 5 min after only three legitimate clicks.
    Route::post('/dashboard/test-sms', [DashboardController::class, 'sendTestSms'])
        ->middleware('throttle:5,1')
        ->name('dashboard.testSms');

    Route::post('/scope/class', [ClassScopeController::class, 'set'])->name('class.set');

    Route::get('/attendance', [AttendanceController::class, 'show'])->name('attendance');
    Route::post('/attendance', [AttendanceController::class, 'save']);

    Route::get('/grades', [GradesController::class, 'show'])->name('grades');
    Route::post('/grades', [GradesController::class, 'save']);

    Route::get('/announcements', [AnnouncementsController::class, 'index'])->name('announcements');
    Route::get('/announcements/new', [AnnouncementsController::class, 'create'])->name('announcements.create');
    Route::post('/announcements', [AnnouncementsController::class, 'store']);
    // Two-step send: store creates a draft → confirm previews → send fires.
    Route::get('/announcements/{announcement}/edit', [AnnouncementsController::class, 'edit'])->name('announcements.edit');
    Route::patch('/announcements/{announcement}', [AnnouncementsController::class, 'update'])->name('announcements.update');
    Route::get('/announcements/{announcement}/confirm', [AnnouncementsController::class, 'confirm'])->name('announcements.confirm');
    Route::post('/announcements/{announcement}/send', [AnnouncementsController::class, 'send'])->name('announcements.send');
    Route::post('/announcements/{announcement}/cancel-scheduled', [AnnouncementsController::class, 'cancelScheduled'])->name('announcements.cancelScheduled');
    Route::delete('/announcements/{announcement}', [AnnouncementsController::class, 'discard'])->name('announcements.discard');

    Route::get('/students', [StudentsController::class, 'index'])->name('students');
    Route::post('/students', [StudentsController::class, 'store']);

    // /students/import must be declared BEFORE /students/{student} or Laravel
    // matches "import" as a {student} param and 404s on student-not-found.
    // Principal-only at the route level — defence-in-depth on top of the
    // controllers' own abort(403) checks. A teacher can never reach the
    // upload form, the upload POST, or the starter CSV.
    Route::middleware('principal')->group(function () {
        Route::get('/students/import', [StudentsController::class, 'showImport'])->name('students.import');
        Route::post('/students/import', [StudentsController::class, 'import']);
        Route::get('/students/import/template', [StudentsController::class, 'importTemplate'])->name('students.import.template');
    });

    Route::get('/students/{student}', [StudentsController::class, 'show'])->name('students.show');
    Route::get('/students/{student}/grades', [StudentsController::class, 'gradeHistory'])->name('students.grades');
    Route::get('/students/{student}/attendance', [StudentsController::class, 'attendanceHistory'])->name('students.attendance');
    Route::patch('/students/{student}', [StudentsController::class, 'update']);
    Route::delete('/students/{student}', [StudentsController::class, 'destroy']);
    Route::post('/students/{student}/note', [StudentsController::class, 'sendNote'])
        ->middleware('throttle:10,60')
        ->name('students.note');
    // Urgent variant of the per-student note. Bypasses the 06:00–21:00
    // quiet window via the urgent_student_note template; the controller
    // additionally enforces a per-school rate limit so the bypass can't
    // be abused. HTTP throttle stays tight (5/hour) as a second guardrail.
    Route::post('/students/{student}/urgent-note', [StudentsController::class, 'sendUrgentNote'])
        ->middleware('throttle:5,60')
        ->name('students.urgentNote');

    // Tuition (overdue toggle + reminder SMS). Principal-only routes —
    // the controller checks role too. Throttled to keep the bulk route
    // from being a click-trapped spam button.
    Route::post('/students/{student}/tuition', [StudentsController::class, 'setTuition'])
        ->name('students.tuition');
    Route::post('/students/{student}/tuition/reminder', [StudentsController::class, 'sendTuitionReminder'])
        ->middleware('throttle:10,60')
        ->name('students.tuition.reminder');
    Route::post('/students/tuition/clear-bulk', [StudentsController::class, 'clearTuitionBulk'])
        ->name('students.tuition.clearBulk');
    // Per-period tuition routes — the realistic flow for a school
    // billing monthly. Add a period to one student, mark one period
    // paid, or bulk-add the same period to many students at once.
    Route::post('/students/{student}/tuition/period', [StudentsController::class, 'addTuitionPeriod'])
        ->name('students.tuition.addPeriod');
    Route::post('/students/tuition/period/{period}/clear', [StudentsController::class, 'clearTuitionPeriod'])
        ->name('students.tuition.clearPeriod');
    Route::post('/students/tuition/period/bulk', [StudentsController::class, 'addTuitionPeriodBulk'])
        ->name('students.tuition.addPeriodBulk');
    Route::post('/students/tuition/reminders', [StudentsController::class, 'sendTuitionRemindersBulk'])
        ->middleware('throttle:6,60')
        ->name('students.tuition.reminders');

    Route::get('/sms-log', [SmsLogController::class, 'show'])->name('sms-log');
    Route::post('/sms-log/{sms}/cancel', [SmsLogController::class, 'cancel'])
        ->name('sms-log.cancel');
    // Per-row resend for SMS that expired past their freshness window.
    // Writes a fresh row into the queue with current created_at; the
    // original 'skipped' row is preserved as audit. Same gates as a
    // normal send() — may queue again if outside the window or before
    // an evening-push hour.
    Route::post('/sms-log/{sms}/resend', [SmsLogController::class, 'resend'])
        ->name('sms-log.resend');

    Route::get('/settings', [SettingsController::class, 'index'])->name('settings');
    Route::get('/settings/account', [SettingsController::class, 'account'])->name('settings.account');
    Route::post('/settings/account', [SettingsController::class, 'updateAccount']);

    Route::middleware('principal')->group(function () {
        Route::get('/settings/school', [SettingsController::class, 'school'])->name('settings.school');
        Route::post('/settings/school', [SettingsController::class, 'updateSchool']);
        Route::post('/settings/school/resubmit-kyc', [SettingsController::class, 'resubmitKyc'])
            ->name('settings.school.resubmitKyc');
        Route::post('/settings/school/holidays', [SettingsController::class, 'addHoliday'])
            ->name('settings.school.holidays.add');
        Route::delete('/settings/school/holidays/{holiday}', [SettingsController::class, 'removeHoliday'])
            ->name('settings.school.holidays.remove');

        Route::get('/settings/structure', [SettingsController::class, 'structure'])->name('settings.structure');
        Route::post('/settings/structure', [SettingsController::class, 'updateStructure']);

        Route::get('/settings/subjects', [SettingsController::class, 'subjects'])->name('settings.subjects');
        Route::post('/settings/subjects', [SettingsController::class, 'updateSubjects']);

        Route::get('/settings/classes', [SettingsController::class, 'classes'])->name('settings.classes');
        Route::post('/settings/classes', [SettingsController::class, 'storeClass']);
        Route::patch('/settings/classes/{class}', [SettingsController::class, 'updateClass']);
        Route::delete('/settings/classes/{class}', [SettingsController::class, 'deleteClass']);

        Route::get('/settings/teachers', [SettingsController::class, 'teachers'])->name('settings.teachers');
        Route::post('/settings/teachers/invite', [SettingsController::class, 'inviteTeacher']);
        Route::delete('/settings/teachers/invites/{token}', [SettingsController::class, 'cancelInvite'])->name('settings.teachers.cancelInvite');
        Route::patch('/settings/teachers/{teacher}/assignments', [SettingsController::class, 'updateTeacherAssignments'])->name('settings.teachers.assignments');
        Route::patch('/settings/teachers/{teacher}/role', [SettingsController::class, 'updateTeacherRole'])->name('settings.teachers.role');
        Route::delete('/settings/teachers/{teacher}', [SettingsController::class, 'revokeTeacher'])->name('settings.teachers.revoke');
        Route::post('/settings/teachers/{teacher}/restore', [SettingsController::class, 'restoreTeacher'])->name('settings.teachers.restore');

        Route::get('/settings/billing', [BillingController::class, 'show'])->name('settings.billing');
        Route::post('/settings/billing/checkout', [BillingController::class, 'startCheckout']);
        Route::post('/settings/billing/topup', [BillingController::class, 'startTopup'])
            ->name('settings.billing.topup');
        Route::post('/settings/billing/cancel-pending', [BillingController::class, 'cancelPending'])
            ->name('settings.billing.cancel-pending');
    });
});

// ── Platform admin ────────────────────────────────────────────
// Two role tiers, defence-in-depth via stacked middleware:
//
//   admin.staff  — super-admin OR sales. Read + onboarding routes:
//                  list, create, approve, reject. Sales handles
//                  new-school onboarding only.
//
//   super.admin  — super-admin only. Dangerous levers: sender ID
//                  writes, suspension, comp top-ups, plan extensions,
//                  Chapa sandbox toggle, deletion, queue dashboard.
//
// auth.school sits outermost — its handleAdminStaff() short-circuits
// tenant scoping for both roles.
Route::middleware(['auth.school'])->prefix('admin')->name('admin.')->group(function () {
    // ── Sales-allowed surface (super-admin OR sales) ────────────
    Route::middleware('admin.staff')->group(function () {
        Route::get('/', [AdminDashboardController::class, 'index'])->name('dashboard');
        Route::get('/schools', [AdminSchoolsController::class, 'index'])->name('schools');
        Route::get('/schools/new', [AdminSchoolsController::class, 'create'])->name('schools.create');
        Route::post('/schools', [AdminSchoolsController::class, 'store'])->name('schools.store');
        Route::get('/schools/{school}', [AdminSchoolsController::class, 'show'])->name('schools.show');
        Route::post('/schools/{school}/verify', [AdminSchoolsController::class, 'verify'])->name('schools.verify');
        Route::post('/schools/{school}/reject', [AdminSchoolsController::class, 'reject'])->name('schools.reject');

        // Both roles need their own 2FA + account self-service.
        Route::get('/security', [TwoFactorController::class, 'showSetup'])->name('security');
        Route::post('/security', [TwoFactorController::class, 'submitSetup'])->name('security.setup');
        Route::get('/security/recovery', [TwoFactorController::class, 'showRecovery'])->name('security.recovery');
        Route::post('/security/disable', [TwoFactorController::class, 'disable'])->name('security.disable');
        Route::get('/account', [AdminAccountController::class, 'show'])->name('account');
        Route::post('/account', [AdminAccountController::class, 'update'])->name('account.update');
    });

    // ── Super-admin only (sales returns 403) ────────────────────
    Route::middleware('super.admin')->group(function () {
        // Chapa sandbox toggle — flips the per-school flag that routes
        // checkouts through Chapa's TEST keys. Super-admin only because
        // even though sandbox checkouts no longer extend live entitlement
        // (ChapaService::activate short-circuits on is_sandbox), the flag
        // still bypasses real-money verification on the school's billing
        // page and is therefore an ops-only lever, not a sales action.
        // Audit-logged: set_chapa_sandbox payload carries before/after.
        Route::post('/schools/{school}/chapa-sandbox', [AdminSchoolsController::class, 'setChapaSandbox'])->name('schools.setChapaSandbox');

        // Live debug panel — single-page diagnostic view of one school's
        // billing state, recent SMS, queue snapshot, sessions, audit
        // trail, pending checkouts, and failed jobs. Auto-refreshes in
        // the browser every 10s. Super-admin only because it surfaces
        // session IDs, gateway error strings, and a god-eye view across
        // the school's data — sales debugging never needs this depth.
        Route::get('/schools/{school}/debug', [AdminSchoolsController::class, 'debug'])->name('schools.debug');

        // Operational levers — comp top-ups, trial/period extensions,
        // suspend/unsuspend. All write to admin_actions for audit.
        Route::post('/schools/{school}/comp-topup', [AdminSchoolsController::class, 'compTopup'])->name('schools.compTopup');
        Route::post('/schools/{school}/extend-trial', [AdminSchoolsController::class, 'extendTrial'])->name('schools.extendTrial');
        Route::post('/schools/{school}/extend-period', [AdminSchoolsController::class, 'extendPeriod'])->name('schools.extendPeriod');
        Route::post('/schools/{school}/suspend', [AdminSchoolsController::class, 'suspend'])->name('schools.suspend');
        Route::post('/schools/{school}/unsuspend', [AdminSchoolsController::class, 'unsuspend'])->name('schools.unsuspend');
        Route::delete('/schools/{school}', [AdminSchoolsController::class, 'destroy'])->name('schools.destroy');

        // SMS sender ID — per-school override of the platform default.
        // The platform-default path writes to the internal platform-admin row,
        // which School::platformDefaultSender() reads ahead of the env config.
        // Single + bulk + platform-default all write audit rows.
        Route::post('/schools/sender/platform-default', [AdminSchoolsController::class, 'setPlatformSender'])->name('schools.setPlatformSender');
        Route::post('/schools/{school}/sender', [AdminSchoolsController::class, 'setSender'])->name('schools.setSender');
        Route::post('/schools/sender/bulk', [AdminSchoolsController::class, 'setSenderBulk'])->name('schools.setSenderBulk');

        // Real-time queue monitor — counts per queue, failed jobs, SMS
        // pipeline state. Auto-refreshes every 5s in the view itself.
        Route::get('/queue', [AdminQueueController::class, 'index'])->name('queue');
        Route::post('/queue/retry', [AdminQueueController::class, 'retry'])->name('queue.retry');
        Route::post('/queue/forget', [AdminQueueController::class, 'forget'])->name('queue.forget');
    });
});

// ── Webhooks (public, no auth) ───────────────────────────────
Route::post('/api/webhooks/chapa', [WebhookController::class, 'chapa']);
