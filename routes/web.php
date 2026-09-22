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
use App\Http\Controllers\GuideController;
use App\Http\Controllers\LandingController;
use App\Http\Controllers\LangController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\SmsLogController;
use App\Http\Controllers\StudentsController;
use App\Http\Controllers\TopicController;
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
Route::get('/', [LandingController::class, 'index'])->name('home');
Route::get('/am', [LandingController::class, 'indexAm'])->name('home.am');
Route::redirect('/en', '/', 301);
Route::get('/sitemap.xml', [LandingController::class, 'sitemap']);
Route::get('/robots.txt', [LandingController::class, 'robots']);

if ($indexNowKey = config('services.seo.indexnow_key')) {
    Route::get("/{$indexNowKey}.txt",
        fn () => response($indexNowKey, 200, ['Content-Type' => 'text/plain']));
}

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

// One URL per language, locale pinned by URL — see GuideController.
Route::get('/school-sms-ethiopia', [GuideController::class, 'schoolSms'])->name('guide.schoolSms');
Route::get('/am/school-sms-ethiopia', [GuideController::class, 'schoolSmsAm'])->name('guide.schoolSms.am');

// Category reference pages — same one-URL-per-language shape as the guide.
foreach (array_keys(TopicController::PAGES) as $slug) {
    Route::get("/{$slug}", [TopicController::class, 'show'])
        ->defaults('slug', $slug)->defaults('locale', 'en')->name("topic.{$slug}");
    Route::get("/am/{$slug}", [TopicController::class, 'show'])
        ->defaults('slug', $slug)->defaults('locale', 'am')->name("topic.{$slug}.am");
}

Route::view('/terms', 'legal.terms')->name('legal.terms');
Route::view('/privacy', 'legal.privacy')->name('legal.privacy');
Route::view('/dpa', 'legal.dpa')->name('legal.dpa');

Route::middleware('guest')->group(function () {
    Route::view('/login', 'auth.login')->name('login');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');
    Route::view('/signup', 'auth.signup')->name('register');
    Route::post('/signup', [AuthController::class, 'register'])->middleware('throttle:3,60');

    Route::get('/forgot-password', [AuthController::class, 'showForgot'])->name('password.request');
    Route::post('/forgot-password', [AuthController::class, 'sendReset'])->middleware('throttle:3,10');
    Route::get('/reset-password', [AuthController::class, 'showResetForm'])->name('password.reset');
    Route::post('/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:5,1');

    Route::get('/join/{token}', [AuthController::class, 'showJoin'])->name('invite.accept');
    Route::post('/join/{token}', [AuthController::class, 'acceptJoin'])->middleware('throttle:5,1');

    Route::get('/two-factor', [TwoFactorController::class, 'showChallenge'])->name('two-factor.challenge');
    Route::post('/two-factor', [TwoFactorController::class, 'submitChallenge'])
        ->middleware('throttle:two-factor');
});

Route::post('/logout', [AuthController::class, 'logout'])
    ->name('logout')
    ->middleware('auth.school');

Route::post('/lang', [LangController::class, 'set'])->name('lang.set');

Route::middleware('auth.school')->group(function () {
    Route::get('/verify-phone', [AuthController::class, 'showVerifyPhone'])->name('verify.phone');
    Route::post('/verify-phone/send', [AuthController::class, 'sendVerifyPhone'])
        ->middleware('throttle:3,10')->name('verify.phone.send');
    Route::post('/verify-phone', [AuthController::class, 'submitVerifyPhone'])
        ->middleware('throttle:10,5')->name('verify.phone.submit');
    Route::post('/verify-phone/skip', [AuthController::class, 'skipVerifyPhone'])->name('verify.phone.skip');

    Route::get('/dashboard', [DashboardController::class, 'show'])->name('dashboard');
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

    Route::get('/announcements/{announcement}/edit', [AnnouncementsController::class, 'edit'])->name('announcements.edit');
    Route::patch('/announcements/{announcement}', [AnnouncementsController::class, 'update'])->name('announcements.update');
    Route::get('/announcements/{announcement}/confirm', [AnnouncementsController::class, 'confirm'])->name('announcements.confirm');
    Route::post('/announcements/{announcement}/send', [AnnouncementsController::class, 'send'])->name('announcements.send');
    Route::post('/announcements/{announcement}/cancel-scheduled', [AnnouncementsController::class, 'cancelScheduled'])->name('announcements.cancelScheduled');
    Route::delete('/announcements/{announcement}', [AnnouncementsController::class, 'discard'])->name('announcements.discard');

    Route::get('/students', [StudentsController::class, 'index'])->name('students');
    Route::post('/students', [StudentsController::class, 'store']);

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

    Route::post('/students/{student}/urgent-note', [StudentsController::class, 'sendUrgentNote'])
        ->middleware('throttle:5,60')
        ->name('students.urgentNote');

    Route::post('/students/{student}/tuition', [StudentsController::class, 'setTuition'])
        ->name('students.tuition');
    Route::post('/students/{student}/tuition/reminder', [StudentsController::class, 'sendTuitionReminder'])
        ->middleware('throttle:10,60')
        ->name('students.tuition.reminder');
    Route::post('/students/tuition/clear-bulk', [StudentsController::class, 'clearTuitionBulk'])
        ->name('students.tuition.clearBulk');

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

Route::middleware(['auth.school'])->prefix('admin')->name('admin.')->group(function () {
    Route::middleware('admin.staff')->group(function () {
        Route::get('/', [AdminDashboardController::class, 'index'])->name('dashboard');
        Route::get('/schools', [AdminSchoolsController::class, 'index'])->name('schools');
        Route::get('/schools/new', [AdminSchoolsController::class, 'create'])->name('schools.create');
        Route::post('/schools', [AdminSchoolsController::class, 'store'])->name('schools.store');
        Route::get('/schools/{school}', [AdminSchoolsController::class, 'show'])->name('schools.show');
        Route::post('/schools/{school}/verify', [AdminSchoolsController::class, 'verify'])->name('schools.verify');
        Route::post('/schools/{school}/reject', [AdminSchoolsController::class, 'reject'])->name('schools.reject');

        Route::get('/security', [TwoFactorController::class, 'showSetup'])->name('security');
        Route::post('/security', [TwoFactorController::class, 'submitSetup'])->name('security.setup');
        Route::get('/security/recovery', [TwoFactorController::class, 'showRecovery'])->name('security.recovery');
        Route::post('/security/disable', [TwoFactorController::class, 'disable'])->name('security.disable');
        Route::get('/account', [AdminAccountController::class, 'show'])->name('account');
        Route::post('/account', [AdminAccountController::class, 'update'])->name('account.update');
    });

    Route::middleware('super.admin')->group(function () {
        Route::post('/schools/{school}/chapa-sandbox', [AdminSchoolsController::class, 'setChapaSandbox'])->name('schools.setChapaSandbox');

        Route::get('/schools/{school}/debug', [AdminSchoolsController::class, 'debug'])->name('schools.debug');

        Route::post('/schools/{school}/comp-topup', [AdminSchoolsController::class, 'compTopup'])->name('schools.compTopup');
        Route::post('/schools/{school}/extend-trial', [AdminSchoolsController::class, 'extendTrial'])->name('schools.extendTrial');
        Route::post('/schools/{school}/extend-period', [AdminSchoolsController::class, 'extendPeriod'])->name('schools.extendPeriod');
        Route::post('/schools/{school}/suspend', [AdminSchoolsController::class, 'suspend'])->name('schools.suspend');
        Route::post('/schools/{school}/unsuspend', [AdminSchoolsController::class, 'unsuspend'])->name('schools.unsuspend');
        Route::delete('/schools/{school}', [AdminSchoolsController::class, 'destroy'])->name('schools.destroy');

        Route::post('/schools/sender/platform-default', [AdminSchoolsController::class, 'setPlatformSender'])->name('schools.setPlatformSender');
        Route::post('/schools/{school}/sender', [AdminSchoolsController::class, 'setSender'])->name('schools.setSender');
        Route::post('/schools/sender/bulk', [AdminSchoolsController::class, 'setSenderBulk'])->name('schools.setSenderBulk');

        Route::get('/queue', [AdminQueueController::class, 'index'])->name('queue');
        Route::post('/queue/retry', [AdminQueueController::class, 'retry'])->name('queue.retry');
        Route::post('/queue/forget', [AdminQueueController::class, 'forget'])->name('queue.forget');
    });
});

Route::post('/api/webhooks/chapa', [WebhookController::class, 'chapa']);
