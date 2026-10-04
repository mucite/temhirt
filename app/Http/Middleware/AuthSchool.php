<?php

namespace App\Http\Middleware;

use App\Models\SchoolClass;
use App\Models\Session as SessionRow;
use App\Models\User;
use App\Support\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Custom auth middleware for the school session.
 *
 * Reads the `tmh_session` cookie, looks up the row in `sessions` (joined
 * with users + schools), expires stale rows, and injects:
 *
 *   $request->attributes->get('me')               — App\Models\User
 *   $request->attributes->get('availableClasses') — Collection<SchoolClass>
 *   $request->attributes->get('activeClass')      — ?SchoolClass
 *   $request->attributes->get('uiLang')           — 'am'|'en'
 *
 * Also shares them with all views via View::share, so partials don't need
 * to thread props manually.
 */
class AuthSchool
{
    public const SESSION_COOKIE = 'tmh_session';

    public const CLASS_COOKIE = 'tmh_class';

    public const LANG_COOKIE = 'tmh_ui_lang';

    public const SUPPORTED_UI_LANGS = ['am', 'en'];

    /**
     * Default UI language when no cookie is set. Driven by APP_LOCALE
     * (config/app.php → locale). Falls back to 'en' if APP_LOCALE is
     * set to something we don't ship translations for.
     */
    public static function defaultUiLang(): string
    {
        $locale = config('app.locale');

        return in_array($locale, self::SUPPORTED_UI_LANGS, true) ? $locale : 'en';
    }

    public function handle(Request $request, Closure $next): Response
    {
        $sessionId = $request->cookie(self::SESSION_COOKIE);
        if (! $sessionId) {
            return redirect()->route('login');
        }

        $session = SessionRow::find($sessionId);
        if (! $session) {
            return redirect()->route('login');
        }

        if ($session->expires_at?->isPast()) {
            SessionRow::where('id', $sessionId)->delete();

            return redirect()->route('login');
        }

        // Idle-timeout gate: if the session hasn't seen activity for longer
        // than the configured idle window, log out. Industry standard for
        // a school-data SaaS is 30 min idle (banking is tighter, generic
        // SaaS is 60). The absolute lifetime above (`expires_at`) still
        // applies on top — whichever fires first wins.
        //
        // Exception: when a Chapa checkout is in flight, the principal is
        // off-site for the OTP/bank-confirm dance, which routinely runs
        // past 30 min on Ethiopian mobile networks. BillingController
        // stamps `chapa_checkout_until` before the redirect; while it's
        // in the future, we skip the idle kill so they don't return from
        // a successful payment to a /login page.
        //
        // The window depends on who it is, so the user is read first. School staff get days, not an
        // hour: at 60 minutes, closing the browser over lunch meant signing in again, which is what
        // people meant by "it logs me out when I close the browser". Platform staff, who can see
        // every school, keep a shorter window.
        /** @var ?User $me */
        $me = User::with('school')->find($session->user_id);
        if (! $me) {
            return redirect()->route('login');
        }
        $idleMinutes = $me->isAdminStaff()
            ? (int) config('auth.admin_idle_minutes', 1440)
            : (int) config('auth.idle_minutes', 10080);
        $inChapaGrace = $session->chapa_checkout_until !== null
            && $session->chapa_checkout_until->isFuture();
        $stale = ! $inChapaGrace
            && $session->last_activity_at !== null
            && $session->last_activity_at->lt(now()->subMinutes($idleMinutes));
        if ($stale) {
            SessionRow::where('id', $sessionId)->delete();

            return redirect()->route('login')
                ->withCookie(cookie()->forget(self::SESSION_COOKIE))
                ->with('error', __('auth.login.idleTimeout', ['minutes' => $idleMinutes]));
        }

        // If a principal revoked this teacher mid-session, kill the session
        // row and bounce them to login. The login page itself surfaces the
        // deactivation reason on next attempt.
        if ($me->deactivated_at !== null) {
            SessionRow::where('id', $sessionId)->delete();

            return redirect()->route('login')
                ->withCookie(cookie()->forget(self::SESSION_COOKIE))
                ->with('error', __('auth.login.deactivated'));
        }

        // Admin-staff short-circuit (super-admin + sales): neither
        // belongs to an operational school — they're platform-side
        // actors. Skip class loading + tenant scoping entirely. Any
        // request to a school-tenant route is bounced into the admin
        // panel where they belong.
        if ($me->isAdminStaff()) {
            return $this->handleAdminStaff($request, $session, $sessionId, $me, $next);
        }

        // Available classes + student_count, in one round-trip.
        // Previous version did two queries (classes + GROUP BY count); a
        // correlated subselect collapses that to one. The MySQL planner
        // resolves the subquery via the (class_id, is_active) composite
        // index — fast even at 800 students/class. Saves ~one DB
        // round-trip on every authed page hit.
        //
        // Principals see every class; teachers see only those they're
        // assigned to via teacher_classes.
        $studentCountSub = DB::table('students')
            ->selectRaw('count(*)')
            ->whereColumn('students.class_id', 'classes.id')
            ->where('students.is_active', 1);

        $available = $me->isPrincipal()
            ? SchoolClass::where('school_id', $me->school_id)
                ->select('classes.*')
                ->selectSub($studentCountSub, 'student_count')
                ->orderBy('name')
                ->get()
            : SchoolClass::query()
                ->join('teacher_classes', 'teacher_classes.class_id', '=', 'classes.id')
                ->where('teacher_classes.teacher_id', $me->id)
                ->where('classes.school_id', $me->school_id)
                ->select('classes.*', 'teacher_classes.is_primary')
                ->selectSub($studentCountSub, 'student_count')
                ->orderBy('classes.name')
                ->get();

        // Active class: cookie → primary (teachers) → first → null.
        $cookieClassId = $request->cookie(self::CLASS_COOKIE);
        $active = null;
        if ($cookieClassId) {
            $active = $available->firstWhere('id', $cookieClassId);
        }
        if (! $active) {
            $active = $available->firstWhere('is_primary', 1) ?? $available->first();
        }

        // UI language — cookie override, else APP_LOCALE default.
        $uiLang = in_array($request->cookie(self::LANG_COOKIE), self::SUPPORTED_UI_LANGS, true)
            ? $request->cookie(self::LANG_COOKIE)
            : self::defaultUiLang();
        app()->setLocale($uiLang);

        // Share + attribute.
        $request->attributes->set('me', $me);
        $request->attributes->set('availableClasses', $available);
        $request->attributes->set('activeClass', $active);
        $request->attributes->set('uiLang', $uiLang);

        view()->share([
            'me' => $me,
            'availableClasses' => $available,
            'activeClass' => $active,
            'uiLang' => $uiLang,
        ]);

        // Set the tenant context — every model with the BelongsToSchool
        // trait now auto-scopes reads and refuses cross-tenant writes.
        TenantContext::set($me->school_id);

        // Refresh the idle-activity stamp at most once per 5 minutes. The
        // idle-timeout window is 60 min (config/auth.php) — sub-minute
        // precision on the activity stamp is meaningless when the kick-out
        // resolution is 60 min. Loosening 1 → 5 means a clicky teacher
        // costs at most 12 UPDATEs/hour instead of 60, with no user-
        // visible behaviour change.
        if ($session->last_activity_at === null
            || $session->last_activity_at->lt(now()->subMinutes(5))) {
            SessionRow::where('id', $sessionId)->update(['last_activity_at' => now()]);
        }

        return $this->neverStored($next($request));
    }

    /**
     * Admin-staff path (super-admin + sales). Skips tenant scoping and
     * class loading. Routes outside /admin/* are bounced to /admin so
     * neither role accidentally lands in some empty principal view.
     */
    /**
     * Signed-in pages are never kept by the browser.
     *
     * Laravel's default is "no-cache, private", which still lets a browser store the page and show it
     * again on Back or when a tab is reopened — so an admin could look at a school list, delete two
     * schools in the database, and keep seeing them. no-store means every view is the database as it
     * is now. These pages are per-user and per-school anyway, so nothing is lost by not storing them.
     */
    private function neverStored(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Pragma', 'no-cache');

        return $response;
    }

    private function handleAdminStaff(Request $request, $session, string $sessionId, User $me, Closure $next): Response
    {
        // Force the admin panel for any non-admin route (except logout
        // and lang toggle, which they need access to).
        $path = $request->path();
        $allowed = str_starts_with($path, 'admin/') || $path === 'admin'
            || $path === 'logout' || $path === 'lang' || $path === 'verify-phone'
            || str_starts_with($path, 'verify-phone/');
        if (! $allowed) {
            return redirect('/admin');
        }

        // Force TOTP enrollment for super-admins. Until they finish setup,
        // every other admin page bounces here. The setup page itself, the
        // recovery-codes confirmation, AND escape hatches (logout, lang
        // toggle) stay reachable so the user is never trapped.
        if (! $me->hasTotpEnabled()) {
            $allowedDuringEnrollment = [
                'admin/security',
                'admin/security/recovery',
                'logout',
                'lang',
            ];
            if (! in_array($path, $allowedDuringEnrollment, true)) {
                return redirect('/admin/security');
            }
        }

        // Platform admin is English-only — operator tooling, not user-
        // facing — so we don't need to translate every internal label.
        // Saves translation work and keeps admin copy consistent.
        $uiLang = 'en';
        app()->setLocale($uiLang);

        $request->attributes->set('me', $me);
        $request->attributes->set('uiLang', $uiLang);
        $request->attributes->set('availableClasses', collect());
        $request->attributes->set('activeClass', null);

        view()->share([
            'me' => $me,
            'availableClasses' => collect(),
            'activeClass' => null,
            'uiLang' => $uiLang,
        ]);

        // Deliberately DO NOT call TenantContext::set — the admin panel
        // needs to query across every school, so the BelongsToSchool
        // global scope must stay disabled.

        if ($session->last_activity_at === null
            || $session->last_activity_at->lt(now()->subMinutes(5))) {
            SessionRow::where('id', $sessionId)->update(['last_activity_at' => now()]);
        }

        return $this->neverStored($next($request));
    }
}
