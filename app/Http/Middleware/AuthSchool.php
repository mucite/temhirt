<?php

namespace App\Http\Middleware;

use App\Models\Session as SessionRow;
use App\Models\User;
use App\Models\SchoolClass;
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
    public const CLASS_COOKIE   = 'tmh_class';
    public const LANG_COOKIE    = 'tmh_ui_lang';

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
        $idleMinutes = (int) config('auth.idle_minutes', 30);
        $inChapaGrace = $session->chapa_checkout_until !== null
            && $session->chapa_checkout_until->isFuture();
        $stale = ! $inChapaGrace
            && $session->last_activity_at !== null
            && $session->last_activity_at->lt(now()->subMinutes($idleMinutes));
        if ($stale) {
            SessionRow::where('id', $sessionId)->delete();
            return redirect()->route('login')
                ->withCookie(cookie()->forget(self::SESSION_COOKIE))
                ->with('error', __('auth.login.idleTimeout'));
        }

        /** @var ?User $me */
        $me = User::with('school')->find($session->user_id);
        if (! $me) {
            return redirect()->route('login');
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

        // Super-admin short-circuit: they don't belong to a school in the
        // operational sense — they're the platform operator. Skip class
        // loading + tenant scoping entirely. Any request to a school-
        // tenant route is bounced into the admin panel where they belong.
        if ($me->isSuperAdmin()) {
            return $this->handleSuperAdmin($request, $session, $sessionId, $me, $next);
        }

        // Available classes: principals see every class, teachers see assigned only.
        $available = $me->isPrincipal()
            ? SchoolClass::where('school_id', $me->school_id)
                ->orderBy('name')
                ->get()
            : SchoolClass::query()
                ->join('teacher_classes', 'teacher_classes.class_id', '=', 'classes.id')
                ->where('teacher_classes.teacher_id', $me->id)
                ->where('classes.school_id', $me->school_id)
                ->orderBy('classes.name')
                ->select('classes.*', 'teacher_classes.is_primary')
                ->get();

        // Decorate with student_count via one batch query (avoids N+1).
        if ($available->isNotEmpty()) {
            $counts = DB::table('students')
                ->whereIn('class_id', $available->pluck('id'))
                ->where('is_active', 1)
                ->selectRaw('class_id, count(*) as c')
                ->groupBy('class_id')
                ->pluck('c', 'class_id');
            $available->each(fn ($c) => $c->student_count = (int) ($counts[$c->id] ?? 0));
        }

        // Active class: cookie → primary (teachers) → first → null.
        $cookieClassId = $request->cookie(self::CLASS_COOKIE);
        $active = null;
        if ($cookieClassId) {
            $active = $available->firstWhere('id', $cookieClassId);
        }
        if (! $active) {
            $active = $available->firstWhere('is_primary', 1) ?? $available->first();
        }

        // UI language — default Amharic.
        $uiLang = in_array($request->cookie(self::LANG_COOKIE), ['am', 'en'], true)
            ? $request->cookie(self::LANG_COOKIE)
            : 'am';
        app()->setLocale($uiLang);

        // Share + attribute.
        $request->attributes->set('me', $me);
        $request->attributes->set('availableClasses', $available);
        $request->attributes->set('activeClass', $active);
        $request->attributes->set('uiLang', $uiLang);

        view()->share([
            'me'               => $me,
            'availableClasses' => $available,
            'activeClass'      => $active,
            'uiLang'           => $uiLang,
        ]);

        // Set the tenant context — every model with the BelongsToSchool
        // trait now auto-scopes reads and refuses cross-tenant writes.
        \App\Support\TenantContext::set($me->school_id);

        // Refresh the idle-activity stamp, but only at most once per minute
        // — every authed page hit otherwise would issue an UPDATE just to
        // rewrite the same value, which is wasteful at scale.
        if ($session->last_activity_at === null
            || $session->last_activity_at->lt(now()->subMinute())) {
            SessionRow::where('id', $sessionId)->update(['last_activity_at' => now()]);
        }

        return $next($request);
    }

    /**
     * Super-admin path. Skips tenant scoping and class loading. Routes
     * outside /admin/* are bounced to /admin/schools so a super-admin
     * doesn't accidentally land in some empty principal view.
     */
    private function handleSuperAdmin(Request $request, $session, string $sessionId, User $me, Closure $next): Response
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
            'me'               => $me,
            'availableClasses' => collect(),
            'activeClass'      => null,
            'uiLang'           => $uiLang,
        ]);

        // Deliberately DO NOT call TenantContext::set — the admin panel
        // needs to query across every school, so the BelongsToSchool
        // global scope must stay disabled.

        if ($session->last_activity_at === null
            || $session->last_activity_at->lt(now()->subMinute())) {
            SessionRow::where('id', $sessionId)->update(['last_activity_at' => now()]);
        }

        return $next($request);
    }
}
