<?php

namespace App\Sms;

use App\Support\EthiopianTime;
use InvalidArgumentException;

/**
 * SMS templates — bilingual registry.
 *
 * Pure data + pure functions, no Laravel dependencies. The schema mirrors
 * the Next.js `templates.ts` 1:1 so tests and translator JSON stay portable.
 *
 * Language codes:
 *   - 'am' — full Amharic (Fidel script). UCS-2 encoded, ≈70 chars/segment.
 *   - 'en' — English only, so it ships as GSM-7 (160 chars/segment). A
 *     single Fidel character, even a greeting, would force the whole
 *     message to UCS-2 and its 70-character limit.
 *
 * Don't translate at the call site. Always go through render($id, $vars, $lang).
 */
final class Templates
{
    /**
     * Map of template-id → template-shape. The shape is uniform across
     * all templates (id, type, subject, description, variables, body).
     *
     * @return array<string, array{
     *   id: string,
     *   type: string,
     *   subject: string,
     *   description: string,
     *   variables: string[],
     *   body: callable
     * }>
     */
    private static function registry(): array
    {
        // ── Absence ─────────────────────────────────────────
        $absentAlert = [
            'id' => 'absent_alert',
            'type' => 'absent',
            'subject' => 'Same-day absence alert',
            'description' => 'Sent within 30 min of child not arriving',
            'variables' => ['childName', 'schoolName', 'schoolPhone'],
            'body' => fn (array $v, string $lang) => $lang === 'am'
                ? "{$v['childName']} ዛሬ ትምህርት ቤት የለም። ይደውሉ፦ {$v['schoolPhone']}".self::sign($v)
                : "{$v['childName']} is not at school today. Please call {$v['schoolPhone']}.".self::sign($v),
        ];

        $absentFollowup = [
            'id' => 'absent_followup',
            'type' => 'absent',
            'subject' => 'Multi-day absence follow-up',
            'description' => 'After 2+ consecutive days absent',
            'variables' => ['childName', 'days', 'schoolName'],
            'body' => fn (array $v, string $lang) => $lang === 'am'
                ? "{$v['childName']} ለ{$v['days']} ቀናት ቀርተዋል። እባክዎ ቢሮውን ያግኙ።".self::sign($v)
                : "{$v['childName']} has missed {$v['days']} days of school. Please contact the office.".self::sign($v),
        ];

        // ── Grades ─────────────────────────────────────────
        // `termSuffix` is " (Term 1)" / " (የጊዜ ክፍለ 1)" when the teacher
        // entered a term name, empty otherwise. It tells parents which
        // term/period a grade was for so they don't conflate quizzes with
        // end-of-term results.
        $gradeResult = [
            'id' => 'grade_result',
            'type' => 'grade',
            'subject' => 'Standard grade result',
            'description' => 'Test score (with class average when sample is meaningful)',
            'variables' => ['childName', 'score', 'maxScore', 'subject', 'classAvgSuffix', 'termSuffix', 'schoolName'],
            'body' => fn (array $v, string $lang) => $lang === 'am'
                ? "የ{$v['childName']} የ{$v['subject']}{$v['termSuffix']} ውጤት {$v['score']}/{$v['maxScore']}።{$v['classAvgSuffix']}".self::sign($v)
                : "{$v['childName']} scored {$v['score']}/{$v['maxScore']} in {$v['subject']}{$v['termSuffix']}.{$v['classAvgSuffix']}".self::sign($v),
        ];

        $gradeLow = [
            'id' => 'grade_low',
            'type' => 'grade',
            'subject' => 'Low score: please contact school',
            'description' => 'When child scores below 50%',
            'variables' => ['childName', 'score', 'maxScore', 'subject', 'termSuffix', 'schoolName'],
            'body' => fn (array $v, string $lang) => $lang === 'am'
                ? "የ{$v['childName']} የ{$v['subject']}{$v['termSuffix']} ውጤት {$v['score']}/{$v['maxScore']}። መምህሩን ያግኙ።".self::sign($v)
                : "{$v['childName']} scored {$v['score']}/{$v['maxScore']} in {$v['subject']}{$v['termSuffix']}. Please see the teacher.".self::sign($v),
        ];

        $gradeExcellent = [
            'id' => 'grade_excellent',
            'type' => 'grade',
            'subject' => 'Excellent score: celebrate!',
            'description' => 'When child scores 90%+',
            'variables' => ['childName', 'score', 'maxScore', 'subject', 'termSuffix', 'schoolName'],
            'body' => fn (array $v, string $lang) => $lang === 'am'
                ? "እንኳን ደስ አለዎት! የ{$v['childName']} የ{$v['subject']}{$v['termSuffix']} ውጤት {$v['score']}/{$v['maxScore']}።".self::sign($v)
                : "Well done! {$v['childName']} scored {$v['score']}/{$v['maxScore']} in {$v['subject']}{$v['termSuffix']}.".self::sign($v),
        ];

        $gradeSummary = [
            'id' => 'grade_summary',
            'type' => 'grade',
            'subject' => 'Multi-subject grade summary',
            'description' => 'One SMS containing every grade just recorded for a student',
            'variables' => ['childName', 'entries', 'averagePct', 'termSuffix', 'schoolName'],
            'body' => fn (array $v, string $lang) => $lang === 'am'
                ? "የ{$v['childName']}{$v['termSuffix']} ውጤቶች፦ {$v['entries']}። አማካኝ {$v['averagePct']}%".self::sign($v)
                : "{$v['childName']}{$v['termSuffix']} grades: {$v['entries']}. Average {$v['averagePct']}%.".self::sign($v),
        ];

        // ── Tuition ────────────────────────────────────────
        // Names the periods owed and, when the school entered an amount
        // for every one of them, the total in birr (`total`, already
        // formatted, e.g. "7,000"). Payment itself still happens at the
        // school. The legacy free-form `note` stands in for `periods`
        // on rows from before periods existed.
        $tuitionOverdue = [
            'id' => 'tuition_overdue',
            'type' => 'fee',
            'subject' => 'Tuition reminder',
            'description' => 'Tuition reminder listing the periods the parent owes',
            'variables' => ['childName', 'periods', 'total', 'note', 'schoolPhone', 'schoolName'],
            'body' => function (array $v, string $lang) {
                // The caller passes `periods` as a comma-joined string of
                // period labels owed (e.g. "April 2026, May 2026"). For
                // back-compat with the pre-periods caller, fall back to
                // the legacy free-form `note` if periods isn't supplied.
                $periods = trim((string) ($v['periods'] ?? ''));
                $note = trim((string) ($v['note'] ?? ''));
                $detail = $periods !== '' ? $periods : $note;
                $detailAm = $detail !== '' ? " ({$detail})" : '';
                $detailEn = $detail !== '' ? " ({$detail})" : '';
                $total = trim((string) ($v['total'] ?? ''));
                $totalAm = $total !== '' ? " {$total} ብር" : '';
                $totalEn = $total !== '' ? " Total {$total} birr." : '';

                return $lang === 'am'
                    ? "የ{$v['childName']} ክፍያ{$detailAm}{$totalAm} አልተከፈለም።".self::sign($v)
                    : "Tuition for {$v['childName']} is unpaid{$detailEn}.{$totalEn} Please pay at the school or call {$v['schoolPhone']}.".self::sign($v);
            },
        ];

        // ── Announcements ──────────────────────────────────
        $announceEvent = [
            'id' => 'announce_event',
            'type' => 'announce',
            'subject' => 'Event announcement',
            'description' => 'Parent-teacher meetings, school events',
            'variables' => ['title', 'date', 'time', 'schoolName'],
            'body' => function (array $v, string $lang) {
                $date = ec_date($v['date'], 'long', $lang);
                // Parents read Amharic times on the Ethiopian clock — a bare
                // "09:00" reads as 3 PM. See App\Support\EthiopianTime.
                $time = EthiopianTime::format($v['time'], $lang);

                return $lang === 'am'
                    ? "{$v['title']} {$date} {$time}። እንዲገኙ ተጋብዘዋል።".self::sign($v)
                    : "{$v['title']} on {$date} at {$time}. All parents are invited.".self::sign($v);
            },
        ];

        $announceHoliday = [
            'id' => 'announce_holiday',
            'type' => 'announce',
            'subject' => 'Holiday notice',
            'description' => 'School closure announcement',
            'variables' => ['reason', 'date', 'schoolName'],
            'body' => function (array $v, string $lang) {
                $date = ec_date($v['date'], 'long', $lang);

                return $lang === 'am'
                    ? "ትምህርት ቤቱ {$date} ለ{$v['reason']} ዝግ ነው።".self::sign($v)
                    : "School is closed on {$date} for {$v['reason']}. Classes resume the next working day.".self::sign($v);
            },
        ];

        $announceExam = [
            'id' => 'announce_exam',
            'type' => 'announce',
            'subject' => 'Exam schedule',
            'description' => 'Upcoming exam notification',
            'variables' => ['subject', 'date', 'schoolName'],
            'body' => function (array $v, string $lang) {
                $date = ec_date($v['date'], 'long', $lang);

                return $lang === 'am'
                    ? "የ{$v['subject']} ፈተና {$date} ይሰጣል። ልጅዎ እንዲዘጋጅ ያግዙ።".self::sign($v)
                    : "{$v['subject']} exam on {$date}. Please help your child prepare.".self::sign($v);
            },
        ];

        $announceGeneral = [
            'id' => 'announce_general',
            'type' => 'announce',
            'subject' => 'General announcement',
            'description' => 'Free-form school-wide message',
            'variables' => ['title', 'body', 'schoolName'],
            // Free-form: sent verbatim regardless of language.
            'body' => fn (array $v) => "{$v['title']}: {$v['body']}".self::sign($v),
        ];

        // ── Welcome / password reset ───────────────────────
        $welcome = [
            'id' => 'welcome_new_student',
            'type' => 'welcome',
            'subject' => 'Welcome new student',
            'description' => 'Sent when a student is added to the platform',
            'variables' => ['childName', 'schoolName', 'schoolPhone'],
            'body' => fn (array $v, string $lang) => $lang === 'am'
                ? "{$v['childName']} በ{$v['schoolName']} ተመዝግበዋል። የትምህርት ቤቱ መረጃ በSMS ይደርስዎታል።"
                : "{$v['childName']} is now registered at {$v['schoolName']}. You'll get school updates by SMS. Questions? Call {$v['schoolPhone']}",
        ];

        $passwordReset = [
            'id' => 'password_reset',
            'type' => 'custom',
            'subject' => 'Password reset code',
            'description' => 'Sent to a teacher who requested a password reset',
            'variables' => ['name', 'code', 'schoolName'],
            'body' => fn (array $v, string $lang) => $lang === 'am'
                ? "የTemhirt የይለፍ ቃል ኮድዎ፦ {$v['code']}። በ30 ደቂቃ ያበቃል።"
                : "Hi {$v['name']}, your Temhirt password reset code is {$v['code']}. It expires in 30 minutes.\n{$v['schoolName']}",
        ];

        // ── KYC outcome notifications (super-admin → principal) ──
        // Sent automatically when a platform admin marks a school
        // verified/rejected, so the principal knows what to do next
        // without us having to phone them.
        $verifiedNotice = [
            'id' => 'school_verified_notice',
            'type' => 'custom',
            'subject' => 'School verified: checkout unlocked',
            'description' => 'Sent to the principal when KYC review approves the school',
            'variables' => ['name', 'schoolName'],
            'body' => fn (array $v, string $lang) => $lang === 'am'
                ? "{$v['schoolName']} ተረጋግጧል። አሁን መክፈል ይችላሉ፦ Temhirt > ቅንብሮች > ክፍያ"
                : "Hello {$v['name']}! {$v['schoolName']} is now verified. Subscription is unlocked: Temhirt > Settings > Billing.",
        ];

        // ── Subscription lifecycle reminders (cron-driven) ─────
        $subExpiringSoon = [
            'id' => 'sub_expiring_soon',
            'type' => 'custom',
            'subject' => 'Subscription expiring tomorrow',
            'description' => 'Sent to principal ~24h before paid period ends',
            'variables' => ['name', 'schoolName'],
            'body' => fn (array $v, string $lang) => $lang === 'am'
                ? "የ{$v['schoolName']} ምዝገባ ነገ ያበቃል። ያድሱ፦ Temhirt > ቅንብሮች > ክፍያ"
                : "Hello {$v['name']}! {$v['schoolName']}'s subscription ends tomorrow. Renew at Temhirt > Settings > Billing.",
        ];

        $subInGrace = [
            'id' => 'sub_in_grace',
            'type' => 'custom',
            'subject' => 'Subscription expired: grace day',
            'description' => 'Sent the day after expiry, during the 1-day grace',
            'variables' => ['name', 'schoolName'],
            'body' => fn (array $v, string $lang) => $lang === 'am'
                ? "የ{$v['schoolName']} ምዝገባ አበቃ። ዛሬ ካልታደሰ ነገ አገልግሎቱ ይቆማል።"
                : "Hello {$v['name']}, {$v['schoolName']}'s subscription has ended. Today is your grace day. Service pauses tomorrow if not renewed.",
        ];

        $trialEndingSoon = [
            'id' => 'trial_ending_soon',
            'type' => 'custom',
            'subject' => 'Trial ending tomorrow',
            'description' => 'Sent to principal ~24h before 14-day trial ends',
            'variables' => ['name', 'schoolName'],
            'body' => fn (array $v, string $lang) => $lang === 'am'
                ? "የ{$v['schoolName']} ሙከራ ነገ ያበቃል። ይቀጥሉ፦ Temhirt > ቅንብሮች > ክፍያ"
                : "Hello {$v['name']}! {$v['schoolName']}'s trial ends tomorrow. Subscribe at Temhirt > Settings > Billing.",
        ];

        $rejectedNotice = [
            'id' => 'school_rejected_notice',
            'type' => 'custom',
            'subject' => 'School verification failed',
            'description' => 'Sent to the principal when KYC review rejects the school',
            'variables' => ['name', 'schoolName', 'reason'],
            'body' => fn (array $v, string $lang) => $lang === 'am'
                ? "የ{$v['schoolName']} ማረጋገጫ አልተሳካም፦ {$v['reason']}። ድጋፍን ያግኙ።"
                : "Hello {$v['name']}, {$v['schoolName']} verification didn't pass: {$v['reason']}. Contact support to update your details.",
        ];

        // ── Phone verification OTP (signup binding) ────────
        // Sent once at signup so we can confirm the principal's phone
        // actually receives SMS — this is the fact we care about for KYC,
        // not whether the email "looks real."
        $phoneOtp = [
            'id' => 'phone_otp',
            'type' => 'custom',
            'subject' => 'Phone verification code',
            'description' => 'Sent at signup to confirm the principal\'s phone',
            'variables' => ['code', 'schoolName'],
            'body' => fn (array $v, string $lang) => $lang === 'am'
                ? "የTemhirt ማረጋገጫ ኮድዎ፦ {$v['code']}። በ10 ደቂቃ ያበቃል።\n{$v['schoolName']}"
                : "Your Temhirt verification code: {$v['code']}. Expires in 10 minutes.\n{$v['schoolName']}",
        ];

        // ── Security: account-changed alert ────────────────
        // Sent to the OLD phone whenever the principal updates a
        // sensitive field (phone, email, password, name). If the change
        // was legitimate, the principal already saw the form they just
        // submitted; if a session was stolen, this SMS is the legit
        // owner's chance to react before they're locked out. Bypasses
        // quiet hours — security alerts can't wait for office hours.
        $accountChanged = [
            'id' => 'account_changed',
            'type' => 'custom',
            'subject' => 'Account update alert',
            'description' => 'Sent to the principal when a sensitive account field changes',
            'variables' => ['name', 'what', 'schoolName', 'supportPhone'],
            'body' => fn (array $v, string $lang) => $lang === 'am'
                ? "የTemhirt መለያዎ {$v['what']} ተቀይሯል። እርስዎ ካልሆኑ {$v['supportPhone']} ይደውሉ።"
                : "Hi {$v['name']}, your Temhirt account {$v['what']} was just changed. If this wasn't you, call {$v['supportPhone']} immediately\n{$v['schoolName']}",
        ];

        // ── Dashboard test SMS ─────────────────────────────
        // The "Send test SMS" button on the principal dashboard fires
        // this template to the principal's own phone — used as the live
        // demo during a sales call.
        $dashboardTest = [
            'id' => 'dashboard_test',
            'type' => 'custom',
            'subject' => 'Test SMS: Temhirt is connected',
            'description' => 'Self-send test from the principal dashboard',
            'variables' => ['schoolName'],
            'body' => fn (array $v, string $lang) => $lang === 'am'
                ? "የ{$v['schoolName']} Temhirt SMS ሙከራ። ይህ ከደረሰዎ ዝግጁ ነዎት።"
                : "Temhirt SMS test for {$v['schoolName']}. If you got this, you're ready to reach parents.",
        ];

        // ── Teacher → parent note (free-text, per-student) ─────
        // Sent by an active teacher of the child's class. Body is verbatim
        // teacher input. We prefix the child name + "Teacher Says" framing
        // and suffix the school + signing teacher name so the parent always
        // has context (which child, who wrote it, which school).
        $teacherNote = [
            'id' => 'teacher_note_to_parent',
            'type' => 'note',
            'subject' => 'Note about a student',
            'description' => 'Free-text note from a staff member about a single student',
            'variables' => ['childName', 'message', 'teacherName', 'senderRole', 'schoolName'],
            'body' => function (array $v, string $lang) {
                // Pick the title from the sender's role so the SMS doesn't
                // call the principal "teacher". Defaults to 'teacher' for
                // back-compat with callers (controllers, tests) that
                // haven't started passing senderRole yet — they're
                // typically the per-student note path which is teacher-
                // dominant. Roles map to the existing role.* translations
                // (am: መምህር / ርዕሰ መምህር / አስተዳዳሪ; en: Teacher / Principal /
                // Admin). Locale is the explicit $lang the caller passed,
                // not app()->getLocale() — the queue worker may be
                // running under a different default than the parent's
                // preferred language.
                $role = $v['senderRole'] ?? 'teacher';
                $title = __("role.{$role}", [], $lang);

                return $lang === 'am'
                    ? "{$title} {$v['teacherName']} ስለ{$v['childName']}፦ {$v['message']}".self::sign($v)
                    : "About {$v['childName']}, from ".mb_strtolower($title)." {$v['teacherName']}: {$v['message']}".self::sign($v);
            },
        ];

        // ── Urgent per-student note (bypasses quiet hours) ─────
        // Time-critical SMS about ONE child to ONE parent — "pick up your
        // child now", "Liya has a fever", "your son is being collected by
        // his uncle". Bypasses the 06:00–21:00 quiet window AND the
        // per-recipient daily cap (sits on type 'custom' for the second
        // bypass). Rate-limited per school in StudentsController; the
        // controller enforces the cap before this template ever renders,
        // so the template stays a pure rendering concern.
        //
        // Body shape mirrors teacher_note_to_parent (childName, message,
        // sender title) so a parent reading both side-by-side sees a
        // consistent format — the difference is the URGENT prefix and
        // the fact that this one arrived at 22:30.
        $urgentStudentNote = [
            'id' => 'urgent_student_note',
            'type' => 'custom',
            'subject' => 'Urgent note about a student',
            'description' => 'Time-critical free-text from staff to one parent. Bypasses quiet hours.',
            'variables' => ['childName', 'message', 'senderName', 'senderRole', 'schoolName'],
            'body' => function (array $v, string $lang) {
                $role = $v['senderRole'] ?? 'teacher';
                $title = __("role.{$role}", [], $lang);

                return $lang === 'am'
                    ? "አስቸኳይ፦ ስለ{$v['childName']}፦ {$v['message']}\n{$title} {$v['senderName']}".self::sign($v, ', ')
                    : 'URGENT: about '.$v['childName'].': '.$v['message']."\n".mb_strtolower($title).' '.$v['senderName'].self::sign($v, ', ');
            },
        ];

        return [
            'absent_alert' => $absentAlert,
            'absent_followup' => $absentFollowup,
            'grade_result' => $gradeResult,
            'grade_low' => $gradeLow,
            'grade_excellent' => $gradeExcellent,
            'grade_summary' => $gradeSummary,
            'tuition_overdue' => $tuitionOverdue,
            'announce_event' => $announceEvent,
            'announce_holiday' => $announceHoliday,
            'announce_exam' => $announceExam,
            'announce_general' => $announceGeneral,
            'welcome_new_student' => $welcome,
            'password_reset' => $passwordReset,
            'teacher_note_to_parent' => $teacherNote,
            'urgent_student_note' => $urgentStudentNote,
            'phone_otp' => $phoneOtp,
            'school_verified_notice' => $verifiedNotice,
            'school_rejected_notice' => $rejectedNotice,
            'sub_expiring_soon' => $subExpiringSoon,
            'sub_in_grace' => $subInGrace,
            'trial_ending_soon' => $trialEndingSoon,
            'dashboard_test' => $dashboardTest,
            'account_changed' => $accountChanged,
        ];
    }

    /**
     * The school-name sign-off that ends a parent-facing SMS.
     *
     * Every template is worded to fit one billed segment (70 UCS-2 units
     * for Amharic, 160 GSM-7 characters for English) with typical names,
     * because a second segment doubles the cost of the message. The school
     * name is the biggest single piece of that budget, so it is only added
     * when the parent can't already see it: SmsService passes
     * `signSchool => false` when the school sends from its own sender ID,
     * which shows the name as the sender. On the shared platform sender
     * the name stays, or the parent can't tell which school wrote.
     */
    private static function sign(array $v, string $separator = "\n"): string
    {
        $name = trim((string) ($v['schoolName'] ?? ''));

        return ($v['signSchool'] ?? true) && $name !== '' ? $separator.$name : '';
    }

    /**
     * Render a template body for the given language ('am' | 'en').
     */
    public static function render(string $id, array $vars, string $lang = 'am'): string
    {
        $t = self::registry()[$id] ?? null;
        if (! $t) {
            throw new InvalidArgumentException("Unknown SMS template: {$id}");
        }

        return ($t['body'])($vars, $lang);
    }

    /**
     * Look up a template's metadata (without rendering).
     */
    public static function meta(string $id): array
    {
        $t = self::registry()[$id] ?? null;
        if (! $t) {
            throw new InvalidArgumentException("Unknown SMS template: {$id}");
        }

        return [
            'id' => $t['id'],
            'type' => $t['type'],
            'subject' => $t['subject'],
            'description' => $t['description'],
            'variables' => $t['variables'],
        ];
    }

    public static function all(): array
    {
        return array_keys(self::registry());
    }

    // ─── Per-template / per-type policy ──────────────────────────────
    // Template metadata that the SmsService gates read on every send.
    // Co-located with the registry so adding a new template means
    // editing one file — not also tracking down a constant in
    // SmsService for cooldown, another for daily-cap bypass, and a
    // third for quiet-hour bypass (the previous shape).

    /**
     * Templates that bypass quiet hours entirely. Auth flows can't wait
     * for office hours — a principal who clicks "verify phone" at 22:00
     * Sunday still needs the code, otherwise the signup funnel breaks.
     * Listed by template ID rather than `type` because both phone_otp
     * and password_reset share the generic 'custom' type with billing
     * reminders, which we DO want to honour quiet hours for.
     */
    private const QUIET_HOURS_BYPASS_TEMPLATES = ['phone_otp', 'password_reset', 'account_changed', 'urgent_student_note'];

    /**
     * Templates that lose meaning across day boundaries. When SmsService
     * tries to defer an after-hours send for one of these, it can only
     * defer if the next window opens on the same calendar day (in Addis
     * Ababa) — otherwise the row is skipped instead of scheduled.
     *
     * Why: an absent_alert SMS arriving at 06:00 the day AFTER the absence
     * is archaeology — the kid is presumably home by then and the parent
     * has had a full evening to notice. The school is best served by
     * recording attendance for archive and not pinging stale news.
     *
     * Announcements ("school closed Friday"), grades ("Term 1 result is
     * 80/100"), and tuition reminders are NOT in this set — they're
     * fine sent next morning and beyond, so the engaging-UX deferral
     * keeps applying.
     */
    private const SAME_DAY_DEFERRAL_TYPES = ['absent'];

    /**
     * Templates whose type lives in this set get pushed to evening
     * (services.sms.evening_push_start, default 17:00) regardless of
     * when the school records them. Rationale: a low-grade SMS read
     * at 11:00 lands when the parent is at work and the kid is at
     * school — by the time the family is together that evening the
     * parent has often forgotten. Holding it until 17:00 means the
     * parent reads it WITH the kid present and can have the
     * conversation right then.
     *
     * Same logic for free-text teacher notes — the parent benefits
     * from the SMS landing when they can actually act on it (talk
     * to the kid, remind them about homework, etc.).
     *
     * Disjoint from SAME_DAY_DEFERRAL_TYPES — a type can be evening-
     * push OR same-day-only, not both. (absent_alert is morning-
     * urgent and same-day-only; grades are evening-push and span days.)
     */
    private const EVENING_PUSH_TYPES = ['grade', 'note'];

    /**
     * How many minutes of cooldown apply per recipient + template type.
     * Anti-spam — zero means no cooldown (announcements are batches,
     * grades are per entry, absences are one-per-day-anyway).
     *
     *   - note (free-text):   5 min — anti-double-click.
     *   - fee  (tuition):     24h  — once a day; mashed bulk button
     *                                shouldn't blast 8:00 / 8:01 / 8:02.
     */
    private const COOLDOWN_MINUTES_BY_TYPE = [
        'note' => 5,
        'fee' => 60 * 24,
    ];

    /**
     * Types that bypass the per-recipient daily cap (RECIPIENT_DAILY_CAP
     * in SmsService). 'welcome' is one-time per child; 'custom' covers
     * billing reminders and OTP, which are critical regardless of how
     * many SMS the recipient already saw today.
     */
    private const DAILY_CAP_BYPASS_TYPES = ['welcome', 'custom'];

    /**
     * Per-type freshness window — how long after a row is composed it
     * remains relevant to deliver. Past this, the deferred-delivery
     * worker (deliverDue) marks the row 'skipped' instead of sending
     * — a 48h-late grade SMS is not "delivery success", it's noise the
     * parent has already heard from the kid about.
     *
     * Bounds the rollover loop too: a row that misses today's window
     * because of a cap rolls to tomorrow's; the second time it misses,
     * its freshness window has elapsed and the row falls out of the
     * queue with a clean reason. No infinite carry-forward.
     *
     *   - absent  →  12h: aligns with isSameDayOnly. Belt-and-braces
     *                if a same-day row ever leaks through scheduling.
     *   - grade   →  48h: parent benefits from a 1-day-late grade
     *                ("you got 80/100" is still a real conversation),
     *                but 3-day-late is yesterday's news — kid is on
     *                next week's homework already.
     *   - announce → 24h: most announcements are tomorrow-bound
     *                ("school closed Friday"). A Saturday delivery of
     *                Thursday's "closed Friday" is useless.
     *   - note    →  72h: free-text from teachers; broader window
     *                because notes are usually advice rather than
     *                events ("study harder", "homework due tomorrow").
     *   - welcome →  72h: onboarding ping for a new student; the
     *                first parent-school touch shouldn't be 5 days
     *                stale, but a couple of days is forgivable.
     *   - fee     → null: durably relevant — a "tuition overdue"
     *                doesn't expire because the school still needs
     *                the money.
     *   - custom  → null: catch-all that includes account_changed
     *                (security tripwire, never expires) and billing
     *                state alerts. Safer to send late than to drop.
     */
    private const FRESHNESS_WINDOW_MINUTES_BY_TYPE = [
        'absent' => 60 * 12,
        'grade' => 60 * 48,
        'announce' => 60 * 24,
        'note' => 60 * 72,
        'welcome' => 60 * 72,
        'fee' => null,
        'custom' => null,
    ];

    /** True if the template fires regardless of Sunday / time-of-day rules. */
    /**
     * Templates whose `code` variable is a live secret: the sign-up verification code and the
     * password reset code. Both bypass quiet hours, so they are sent at once and never held as a
     * `scheduled` row that the dispatcher would later send from the stored (masked) body.
     */
    private const SECRET_CODE_TEMPLATES = ['phone_otp', 'password_reset'];

    /**
     * The body as it is stored: a secret code replaced by asterisks of the same length.
     *
     * The real body goes to the gateway; only the copy kept in sms_messages is masked, so the SMS log,
     * a backup or a database read never holds a usable code. Same length and plain ASCII, so the
     * stored segment count — which billing sums — is the same as what was sent.
     */
    public static function maskSecrets(string $templateId, string $body, array $variables): string
    {
        $code = (string) ($variables['code'] ?? '');
        if ($code === '' || ! in_array($templateId, self::SECRET_CODE_TEMPLATES, true)) {
            return $body;
        }

        return str_replace($code, str_repeat('*', strlen($code)), $body);
    }

    public static function bypassesQuietHours(string $templateId): bool
    {
        return in_array($templateId, self::QUIET_HOURS_BYPASS_TEMPLATES, true);
    }

    /** Cooldown minutes between sends of the same type to the same phone. */
    public static function cooldownMinutesFor(string $type): int
    {
        return self::COOLDOWN_MINUTES_BY_TYPE[$type] ?? 0;
    }

    /**
     * True if this type's meaning is bounded by the calendar day — i.e.,
     * a deferral that would land on a different day must be skipped, not
     * scheduled. See SAME_DAY_DEFERRAL_TYPES for the rationale.
     */
    public static function isSameDayOnly(string $type): bool
    {
        return in_array($type, self::SAME_DAY_DEFERRAL_TYPES, true);
    }

    /** True if this type is exempt from the per-recipient daily cap. */
    public static function bypassesDailyCap(string $type): bool
    {
        return in_array($type, self::DAILY_CAP_BYPASS_TYPES, true);
    }

    /**
     * True if this type should be deferred to evening (~17:00) so the
     * SMS lands when the student is likely home and the parent can act
     * on it. See EVENING_PUSH_TYPES for the rationale.
     */
    public static function isEveningPushType(string $type): bool
    {
        return in_array($type, self::EVENING_PUSH_TYPES, true);
    }

    /**
     * Freshness window in minutes for the given enum type, or null if
     * the type has no expiry (security alerts, fee reminders).
     * deliverDue() reads this to decide whether a row that's been
     * sitting in the queue past its window should ship or skip.
     */
    public static function freshnessWindowMinutesFor(string $type): ?int
    {
        return self::FRESHNESS_WINDOW_MINUTES_BY_TYPE[$type] ?? null;
    }
}
