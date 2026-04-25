<?php

return [
    // Absolute session lifetime — how long the `tmh_session` cookie + row
    // stays alive in total, regardless of activity. After this, the user
    // logs in fresh. Override per env via SESSION_DAYS.
    'session_days' => (int) env('SESSION_DAYS', 30),

    // Idle timeout — how long a session can sit without activity before
    // the next request bounces the user to login. Industry standard for
    // SaaS holding student/parent PII is 30 minutes (banking apps run
    // 5–10 min; consumer SaaS runs 60). Override via IDLE_MINUTES.
    'idle_minutes' => (int) env('IDLE_MINUTES', 30),
];
