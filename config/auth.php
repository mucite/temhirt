<?php

return [
    // Absolute session lifetime — how long the `tmh_session` cookie + row
    // stays alive in total, regardless of activity. After this, the user
    // logs in fresh. Override per env via SESSION_DAYS.
    'session_days' => (int) env('SESSION_DAYS', 30),

    // Idle timeout — how long a session can sit without activity before
    // the next request bounces the user to login. 60 min is the right
    // calibration here:
    //
    //   - Banking apps run 5–10 min; we're not a bank. The actor is a
    //     teacher walking between classrooms, taking parent calls, going
    //     to recess. Bouncing them mid-attendance is hostile.
    //   - Consumer SaaS runs 60–120 min; we're closer to that than to
    //     financial software. Student PII is sensitive but the threat
    //     model is "shared computer left logged in", not "live attacker
    //     watching the screen for an active session to take over".
    //   - Sessions still hard-expire after SESSION_DAYS (30 days) on top
    //     of this idle window, so the absolute-lifetime ceiling stays
    //     intact regardless of how active the user is.
    //   - Chapa-checkout grace already handles the legitimate >30-min
    //     off-site case (see AuthSchool::handle), so extending here
    //     doesn't risk a stranded payment flow.
    //
    // Principals did complain — the hour above meant closing the browser over lunch, or overnight,
    // and signing in again every time — so school staff now get 7 days. The 30-day absolute lifetime
    // still applies on top, signing out still works, and a principal can still sign a device out
    // from Settings. Override via IDLE_MINUTES in .env.
    'idle_minutes' => (int) env('IDLE_MINUTES', 60 * 24 * 7),

    // Platform staff (super-admin, sales) can see every school, so their window is shorter: a day,
    // so a laptop closed overnight still asks again. Override via ADMIN_IDLE_MINUTES.
    'admin_idle_minutes' => (int) env('ADMIN_IDLE_MINUTES', 60 * 24),

    // How long a teacher invite link stays usable.
    //
    // The link is a bearer credential: anyone holding it becomes a teacher
    // at that school, with the roster and the SMS quota behind them. There
    // is no second factor tying acceptance to the invited person, so the
    // window IS the exposure — a link forwarded, screenshotted, or left in
    // a chat thread stays live for exactly this long.
    //
    // 48 hours is enough for a principal to send it and a teacher to act
    // on it the next working day, and short enough that a leaked link is
    // usually dead before anyone finds it. It was 14 days, which is a
    // fortnight of standing access to anyone who came across the URL.
    //
    // The invite list shows a real expiry date rather than a fixed phrase,
    // so this needs no copy change — see tch.invite.expires.
    'invite_expiry_hours' => (int) env('INVITE_EXPIRY_HOURS', 48),
];
