<?php

namespace App\Http\Controllers;

use App\Jobs\BroadcastAnnouncementSms;
use App\Models\Announcement;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\SmsMessage;
use App\Models\Student;
use App\Models\User;
use App\Services\SmsService;
use App\Sms\Templates;
use App\Support\EthiopianDate;
use App\Support\EthiopianPhone;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;

class AnnouncementsController extends Controller
{
    public function index(Request $request)
    {
        $me = $request->attributes->get('me');
        $active = $request->attributes->get('activeClass');

        // Sent-only — drafts are mid-flow and shouldn't appear in history.
        $q = Announcement::where('school_id', $me->school_id)
            ->where('status', 'sent');
        if ($active) {
            $q->where(fn ($qq) => $qq->where('class_id', $active->id)->orWhereNull('class_id'));
        }
        // Total for the header — separate query because cursorPaginate
        // doesn't (and shouldn't) maintain a row count. Cheap on the
        // (school_id, status) index.
        $totalItems = (clone $q)->count();
        // Cursor pagination so deep pages stay constant-time as the
        // school's announcement history accumulates over years. The
        // (sent_at, id) composite gives the cursor a stable
        // tie-breaker for any rows that landed in the same millisecond.
        $items = $q->orderByDesc('sent_at')
            ->orderByDesc('id')
            ->cursorPaginate(20)
            ->withQueryString();

        // Per-announcement delivery breakdown. The Announcement.sent_count
        // is the compose-time recipient count — it lies if any of the
        // per-recipient SmsMessages got deferred (status='scheduled') or
        // refused (failed / skipped). Group the actual rows by related_id
        // + status and hand the view a map keyed by announcement id, so
        // the list reads honestly: "5 delivered, 2 scheduled, 1 failed".
        // One query for the page, no N+1.
        $deliveryStats = $items->isEmpty() ? collect() : SmsMessage::query()
            ->whereIn('related_id', $items->pluck('id'))
            ->selectRaw('related_id, status, count(*) as c')
            ->groupBy('related_id', 'status')
            ->get()
            ->groupBy('related_id');

        // Sub-status: rows that got dropped specifically because their
        // freshness window expired before delivery. These are a subset
        // of status='skipped' but a distinct UX answer (the platform
        // held the message past relevance and gave up). Separating
        // them out lets the view render an "Expired" badge + a
        // "Send follow-up" CTA — the principal's path to ack the
        // miss with a fresh, current message rather than re-shipping
        // stale content.
        $expiredCounts = $items->isEmpty() ? collect() : SmsMessage::query()
            ->whereIn('related_id', $items->pluck('id'))
            ->where('status', 'skipped')
            ->where('error_message', 'like', '%expired before delivery%')
            ->selectRaw('related_id, count(*) as c')
            ->groupBy('related_id')
            ->pluck('c', 'related_id');

        // Compose eligibility — principals always can; teachers need at
        // least one class where they're the attendance taker
        // (teacher_classes.is_primary=1). Pre-fix, the "+ New
        // announcement" button rendered for everyone and only the
        // compose form gated on the role; the teacher would click,
        // hit a polite-but-confusing dead end, and learn the wrong
        // mental model. Hiding the button up-front avoids the dead
        // click entirely.
        $canCompose = $me->isPrincipal()
            || $me->classes()->wherePivot('is_primary', true)->exists();

        return view('announcements.index', [
            'items' => $items,
            'totalItems' => $totalItems,
            'deliveryStats' => $deliveryStats,
            'expiredCounts' => $expiredCounts,
            'canCompose' => $canCompose,
        ]);
    }

    /**
     * Bulk-cancel any still-scheduled per-recipient SMS rows for this
     * announcement. Lets a principal undo a broadcast composed at 22:00
     * once they realise the date is wrong, before the deliver-scheduled-
     * sms worker fires it at 06:00. Per-row claim is atomic — rows the
     * worker has already advanced to 'pending' / 'sent' stay where they
     * are; only those still 'scheduled' flip to 'cancelled'.
     */
    /**
     * Download the delivery record for one sent announcement as CSV: every
     * parent it was addressed to, the exact text they were sent, its status
     * and when it was sent. This is the school's own copy of who was told
     * what and when, for a fee-change notice in particular, where a school
     * may later have to show that parents were informed.
     *
     * The SMS log is pruned after services.sms.retention_days, so the copy
     * only exists if the school downloads it before then; the button says
     * so. Same auth as cancelScheduled: the principal, or the teacher who
     * wrote the announcement. Parent phone numbers are in the file, which
     * is why it is not open to every teacher who can see the announcement.
     */
    public function deliveryRecord(Request $request, string $announcement)
    {
        $me = $request->attributes->get('me');

        $row = Announcement::where('id', $announcement)
            ->where('school_id', $me->school_id)
            ->where('status', 'sent')
            ->first();
        if (! $row) {
            abort(404);
        }
        if (! $me->isPrincipal() && $row->created_by !== $me->id) {
            abort(403);
        }

        $school = $me->school;
        $statusLabel = function (string $status): string {
            $key = $status === 'delivered' ? 'log.status.delivered' : "log.filter.{$status}";

            return Lang::has($key) ? __($key) : $status;
        };
        $filename = 'temhirt-delivery-record-'.($row->sent_at ?? $row->created_at)->format('Y-m-d').'-'
            .(Str::slug($row->title) ?: Str::limit($row->id, 8, '')).'.csv';

        // A cell that starts with = + - or @ is run as a formula by Excel
        // and Sheets. Names and message text are typed by people, so quote
        // those with a leading apostrophe, which the spreadsheet hides.
        $cell = fn ($v) => is_string($v) && preg_match('/^[=+\-@\t\r]/', $v) ? "'".$v : $v;
        $put = fn ($out, array $cells) => fputcsv($out, array_map($cell, $cells));

        return response()->streamDownload(function () use ($row, $school, $statusLabel, $put) {
            $out = fopen('php://output', 'w');
            // UTF-8 byte-order mark, or Excel opens the file as ANSI and
            // every Amharic name and message turns into question marks.
            fwrite($out, "\xEF\xBB\xBF");

            $put($out, [__('ann.record.school'), $school->name]);
            $put($out, [__('ann.record.announcement'), $row->title]);
            $put($out, [__('ann.record.sentAt'), ec_date($row->sent_at ?? $row->created_at, 'date_time'), ($row->sent_at ?? $row->created_at)->timezone('Africa/Addis_Ababa')->format('Y-m-d H:i')]);
            $put($out, [__('ann.record.downloadedAt'), ec_date(now(), 'date_time'), now()->timezone('Africa/Addis_Ababa')->format('Y-m-d H:i')]);
            $put($out, []);
            $put($out, [
                __('ann.record.col.parent'), __('ann.record.col.phone'), __('ann.record.col.status'),
                __('ann.record.col.sentEc'), __('ann.record.col.sentGc'), __('ann.record.col.message'),
                __('ann.record.col.reason'),
            ]);

            SmsMessage::where('school_id', $row->school_id)
                ->where('related_id', $row->id)
                ->orderBy('recipient_name')
                ->orderBy('id')
                ->lazy(500)
                ->each(function (SmsMessage $m) use ($out, $statusLabel, $put) {
                    $at = $m->sent_at ?? $m->scheduled_for ?? $m->created_at;
                    $put($out, [
                        $m->recipient_name,
                        // Spaced as 0911 000 111: a bare 0911000111 opens in
                        // Excel as a number and loses its leading zero.
                        preg_match('/^0\d{9}$/', (string) $m->recipient_phone)
                            ? preg_replace('/^(\d{4})(\d{3})(\d{3})$/', '$1 $2 $3', $m->recipient_phone)
                            : $m->recipient_phone,
                        $statusLabel((string) $m->status),
                        ec_date($at, 'date_time'),
                        $at->copy()->timezone('Africa/Addis_Ababa')->format('Y-m-d H:i'),
                        $m->body,
                        $m->error_message,
                    ]);
                });

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function cancelScheduled(Request $request, string $announcement)
    {
        $me = $request->attributes->get('me');

        $row = Announcement::where('id', $announcement)
            ->where('school_id', $me->school_id)
            ->first();
        if (! $row) {
            abort(404);
        }

        // Principal can cancel any announcement; teacher can cancel
        // only their own (created_by). Mirrors the per-row sms-log
        // cancel auth so the two surfaces agree.
        if (! $me->isPrincipal() && $row->created_by !== $me->id) {
            abort(403);
        }

        $cancelled = SmsMessage::where('related_id', $row->id)
            ->where('status', 'scheduled')
            ->update(['status' => 'cancelled']);

        if ($cancelled === 0) {
            return back()->with('error', __('ann.cancelScheduled.tooLate'));
        }

        return back()->with('toast', __('ann.cancelScheduled.done', ['count' => $cancelled]));
    }

    public function create(Request $request)
    {
        // Optional ?follow_up=<announcement_id> opens the composer
        // pre-filled with the source announcement's body, type, and
        // audience. Used by the "Send follow-up" CTA on the index when
        // an announcement had rows expire past their freshness window.
        // The form itself opens fresh — we deliberately DON'T mutate
        // the original (its expired audit rows stay intact); the
        // principal ships a brand-new announcement that acknowledges
        // the gap in their own words.
        $followUpSource = null;
        if ($id = $request->query('follow_up')) {
            $me = $request->attributes->get('me');
            $followUpSource = Announcement::where('id', $id)
                ->where('school_id', $me->school_id)
                ->first();
            if ($followUpSource && ! $me->isPrincipal() && $followUpSource->created_by !== $me->id) {
                // Teachers can only follow up on their own broadcasts.
                $followUpSource = null;
            }
        }

        return $this->renderComposeForm($request, null, $followUpSource);
    }

    /**
     * Edit an existing draft. Loads the same compose form as create() but
     * pre-fills every field from the draft — type, title, body, audience,
     * date, and time — so the user can fix a typo and re-submit without
     * retyping the whole announcement.
     */
    public function edit(Request $request, string $announcement)
    {
        $me = $request->attributes->get('me');
        $draft = $this->loadOwnedDraft($announcement, $me);

        return $this->renderComposeForm($request, $draft);
    }

    /**
     * Shared rendering for create + edit. Pulls the class list, EC date
     * picker data, and (when editing) the draft's saved values + the
     * date/time from the session stash. The optional $followUpSource
     * is set when the principal opens the composer via the "Send
     * follow-up" link on a past announcement that had rows expire —
     * its body / type / audience are surfaced as old() defaults so
     * the form pre-fills.
     */
    private function renderComposeForm(Request $request, ?Announcement $draft, ?Announcement $followUpSource = null)
    {
        $me = $request->attributes->get('me');
        $isPrincipal = $me->isPrincipal();

        // Teachers can only compose announcements for classes they're the
        // PRIMARY (homeroom) teacher of. Subject teachers send per-student
        // notes via the student detail page instead.
        //
        // student_count comes from a correlated subquery on the same
        // request — same pattern as AuthSchool::handle. Replaces the
        // previous trio of queries (classes + total + per-class GROUP BY)
        // with one. Total active students is then summed in PHP from the
        // per-class counts; saves a third round-trip.
        $studentCountSub = DB::table('students')
            ->selectRaw('count(*)')
            ->whereColumn('students.class_id', 'classes.id')
            ->where('students.is_active', 1);

        $classList = $isPrincipal
            ? SchoolClass::where('school_id', $me->school_id)
                ->select('classes.*')
                ->selectSub($studentCountSub, 'student_count')
                ->orderBy('name')
                ->get()
            : $me->classes()
                ->wherePivot('is_primary', true)
                ->select('classes.*')
                ->selectSub($studentCountSub, 'student_count')
                ->orderBy('classes.name')
                ->get();

        $totalStudents = (int) $classList->sum('student_count');

        [$ecY, $ecM, $ecD] = EthiopianDate::nowEc();
        $ecMonths = EthiopianDate::monthNames(app()->getLocale());

        // Edit-mode initial values. When draft is null we pass nulls and
        // the Blade falls back to its existing defaults (today, 9:00 AM).
        $editingExtra = $draft ? session('ann.draft.'.$draft->id, []) : [];
        $editingEc = null;
        if ($draft && ! empty($editingExtra['date'])) {
            try {
                [$y, $m, $d] = explode('-', $editingExtra['date']);
                [$ey, $em, $ed] = EthiopianDate::fromGregorian((int) $y, (int) $m, (int) $d);
                $editingEc = ['y' => $ey, 'm' => $em, 'd' => $ed];
            } catch (\Throwable $e) {
                // Bad date in session — fall through to today's defaults.
            }
        }

        // When following up on a stale broadcast, pre-fill old() values
        // so the standard Blade `old('body', $editing?->body)` chain
        // resolves to the source announcement's content. We don't write
        // a draft row — the principal still ships a brand-new
        // announcement; the source stays an audit-only reference.
        if ($followUpSource) {
            $request->session()->flashInput([
                'type' => $followUpSource->type,
                'title' => $followUpSource->title,
                'body' => $followUpSource->body,
                // class_id is null for school-wide; pass through so the
                // audience picker resolves to the same target.
                'class_id' => $followUpSource->class_id,
            ]);
        }

        return view('announcements.create', [
            'classes' => $classList,
            'totalStudents' => $totalStudents,
            'canBroadcastSchoolWide' => $isPrincipal,
            'schoolName' => $me->school->name,
            'ecToday' => ['y' => $ecY, 'm' => $ecM, 'd' => $ecD],
            'ecYears' => range($ecY, $ecY + 5),
            'ecMonths' => $ecMonths,
            'editing' => $draft,
            'editingExtra' => $editingExtra,
            'editingEc' => $editingEc,
            'followUpSource' => $followUpSource,
        ]);
    }

    /**
     * Step 1 of two-step send: validate the form, persist as a DRAFT row
     * (no SMS dispatched yet), redirect to the confirm/preview screen.
     * The principal then sees the actual SMS body the parent will receive
     * and either confirms or edits before any phone buzzes.
     */
    public function store(Request $request)
    {
        // Date arrives as three EC components — convert to Gregorian ISO
        // before validation so the rest of the pipeline (DB, SMS render)
        // keeps treating dates as plain Y-m-d.
        if ($request->filled(['ec_year', 'ec_month', 'ec_day'])) {
            try {
                $request->merge([
                    'date' => EthiopianDate::toGregorianIso(
                        (int) $request->input('ec_year'),
                        (int) $request->input('ec_month'),
                        (int) $request->input('ec_day'),
                    ),
                ]);
            } catch (\Throwable $e) {
                return back()->with('error', __('ann.compose.dateInvalid'))->withInput();
            }
        }

        $data = $request->validate([
            'type' => 'required|in:event,holiday,exam,general',
            'title' => 'required|string|min:3|max:255',
            'body' => 'required|string|min:5|max:500',
            'class_id' => 'nullable|string',
            'date' => 'required_if:type,event,exam,holiday|nullable|date_format:Y-m-d',
            'time' => 'required_if:type,event|nullable|date_format:H:i',
        ]);

        $me = $request->attributes->get('me');
        $isPrincipal = $me->isPrincipal();

        if (! empty($data['class_id'])) {
            $classOk = SchoolClass::where('id', $data['class_id'])
                ->where('school_id', $me->school_id)->exists();
            if (! $classOk) {
                abort(403);
            }
        }
        if (! $isPrincipal) {
            if (empty($data['class_id'])) {
                return back()->with('error', __('ann.compose.teacherNote'));
            }
            $isPrimaryHere = $me->classes()
                ->where('classes.id', $data['class_id'])
                ->wherePivot('is_primary', true)
                ->exists();
            if (! $isPrimaryHere) {
                abort(403);
            }
        }

        $id = (string) Str::uuid();
        Announcement::create([
            'id' => $id,
            'school_id' => $me->school_id,
            'class_id' => $data['class_id'] ?? null,
            'title' => $data['title'],
            'body' => $data['body'],
            'type' => $data['type'],
            'status' => 'draft',
            'sent_count' => 0,
            'created_by' => $me->id,
        ]);

        // Date/time are template inputs but don't live on the announcement
        // row — stash them on the session so confirm() can render the
        // preview accurately. Cleared once the announcement sends.
        session(['ann.draft.'.$id => [
            'date' => $data['date'] ?? null,
            'time' => $data['time'] ?? null,
        ]]);

        return redirect()->route('announcements.confirm', $id);
    }

    /**
     * Save edits to an existing draft and bounce back to the preview.
     * Mirrors store() — same validation, same EC→Gregorian date conversion,
     * same teacher-vs-principal scope check — but updates an existing row
     * instead of creating one. Re-stashes the date/time on the session so
     * confirm() can rebuild the preview accurately.
     */
    public function update(Request $request, string $announcement)
    {
        $me = $request->attributes->get('me');
        $draft = $this->loadOwnedDraft($announcement, $me);

        if ($request->filled(['ec_year', 'ec_month', 'ec_day'])) {
            try {
                $request->merge([
                    'date' => EthiopianDate::toGregorianIso(
                        (int) $request->input('ec_year'),
                        (int) $request->input('ec_month'),
                        (int) $request->input('ec_day'),
                    ),
                ]);
            } catch (\Throwable $e) {
                return back()->with('error', __('ann.compose.dateInvalid'))->withInput();
            }
        }

        $data = $request->validate([
            'type' => 'required|in:event,holiday,exam,general',
            'title' => 'required|string|min:3|max:255',
            'body' => 'required|string|min:5|max:500',
            'class_id' => 'nullable|string',
            'date' => 'required_if:type,event,exam,holiday|nullable|date_format:Y-m-d',
            'time' => 'required_if:type,event|nullable|date_format:H:i',
        ]);

        if (! empty($data['class_id'])) {
            $classOk = SchoolClass::where('id', $data['class_id'])
                ->where('school_id', $me->school_id)->exists();
            if (! $classOk) {
                abort(403);
            }
        }
        if (! $me->isPrincipal()) {
            if (empty($data['class_id'])) {
                return back()->with('error', __('ann.compose.teacherNote'));
            }
            $isPrimaryHere = $me->classes()
                ->where('classes.id', $data['class_id'])
                ->wherePivot('is_primary', true)
                ->exists();
            if (! $isPrimaryHere) {
                abort(403);
            }
        }

        $draft->update([
            'class_id' => $data['class_id'] ?? null,
            'title' => $data['title'],
            'body' => $data['body'],
            'type' => $data['type'],
        ]);

        session(['ann.draft.'.$draft->id => [
            'date' => $data['date'] ?? null,
            'time' => $data['time'] ?? null,
        ]]);

        return redirect()->route('announcements.confirm', $draft->id);
    }

    /**
     * Step 2: render the SMS body the parent will actually see, and the
     * recipient count, with Send and Discard buttons. This is the typo
     * checkpoint — once the principal hits "Send", the broadcast fires.
     */
    public function confirm(Request $request, string $announcement)
    {
        $me = $request->attributes->get('me');
        $draft = $this->loadOwnedDraft($announcement, $me);

        $school = $me->school;
        $recipients = $this->buildRecipients($draft, $me->school_id);

        // Pull the date/time the form supplied (stashed in session by store).
        // If the session expired, fall back to nulls — preview will still
        // render, just without date/time interpolation in date-typed templates.
        $extra = session('ann.draft.'.$draft->id, []);

        [$templateId, $vars] = $this->compileTemplate($draft, $school, $extra);
        $vars = app(SmsService::class)->withSignature($school->id, $vars);

        // Render in BOTH languages so the principal sees both.
        $previews = [
            'am' => Templates::render($templateId, $vars, 'am'),
            'en' => Templates::render($templateId, $vars, 'en'),
        ];

        // Recipient breakdown by language so the principal knows how many
        // parents get which body.
        $byLang = $recipients->groupBy(fn ($r) => $r->parent_language ?? 'am')
            ->map->count();

        // Resolve target class name for the header.
        $className = null;
        if ($draft->class_id) {
            $className = SchoolClass::where('id', $draft->class_id)->value('name');
        }

        return view('announcements.confirm', [
            'draft' => $draft,
            'previews' => $previews,
            'recipientCount' => $recipients->count(),
            'byLang' => $byLang,
            'className' => $className,
            'extra' => $extra,
        ]);
    }

    /**
     * Step 2.5 (terminal): user confirmed — fire the broadcast for real.
     * Re-runs the dedupe guard at this moment so a draft sitting open for
     * 14 minutes can't be sent moments after a near-identical broadcast
     * just landed. Marks the row 'sent' and queues the job.
     */
    public function send(Request $request, string $announcement)
    {
        $me = $request->attributes->get('me');
        $draft = $this->loadOwnedDraft($announcement, $me);

        // A teacher may have lost the class since writing the draft —
        // re-check the primary assignment that compose required.
        if (! $me->isPrincipal()) {
            $isPrimaryHere = $draft->class_id !== null && $me->classes()
                ->where('classes.id', $draft->class_id)
                ->wherePivot('is_primary', true)
                ->exists();
            if (! $isPrimaryHere) {
                abort(403);
            }
        }

        $school = $me->school;
        $recipients = $this->buildRecipients($draft, $me->school_id);
        $extra = session('ann.draft.'.$draft->id, []);

        // Dedupe at SEND time, not draft time — so a creator who paused
        // mid-review for 10 min still hits the 15-min freshness window
        // against any other sent announcement.
        $hash = self::dedupeHash($me->school_id, $draft->class_id, $draft->type, $draft->title, $draft->body);
        $dupe = Announcement::where('school_id', $me->school_id)
            ->where('status', 'sent')
            ->where('type', $draft->type)
            ->where(fn ($q) => $draft->class_id
                ? $q->where('class_id', $draft->class_id)
                : $q->whereNull('class_id'))
            ->where('sent_at', '>=', now()->subMinutes(15))
            ->get(['id', 'title', 'body', 'sent_at'])
            ->first(fn ($a) => self::dedupeHash($me->school_id, $draft->class_id, $draft->type, $a->title, $a->body) === $hash
            );
        if ($dupe) {
            $mins = max(1, (int) round(now()->diffInSeconds($dupe->sent_at, true) / 60));

            return back()->with('error', __('ann.compose.duplicate', ['minutes' => $mins]));
        }

        [$templateId, $vars] = $this->compileTemplate($draft, $school, $extra);

        // Claim the draft atomically: only the request that flips it from
        // draft to sent dispatches. A double tap on a slow connection sends
        // two POSTs that both passed the checks above; the loser stops here
        // instead of broadcasting a second time.
        $claimed = Announcement::where('id', $draft->id)
            ->where('status', 'draft')
            ->update([
                'status' => 'sent',
                'sent_count' => $recipients->count(),
                'sent_at' => now(),
            ]);
        if ($claimed !== 1) {
            return redirect()->route('announcements');
        }

        // Pass student IDs only — the job re-resolves parent_phone at
        // send time so a parent who updates their number after the
        // principal hits Send (but before quiet-hours releases) still
        // gets the SMS on the new phone.
        BroadcastAnnouncementSms::dispatch(
            $me->school_id,
            $recipients->pluck('id')->all(),
            $templateId,
            $vars,
            $draft->id,
            $me->id,
        );

        session()->forget('ann.draft.'.$draft->id);

        // SMS-state-aware toast. Same previewOutcome path attendance
        // uses, but announcements aren't same-day-only — they defer
        // freely across days (a "school closed Friday" sent Wed night
        // is still useful Thu morning). Only two outcomes here:
        //   send  → "queued for delivery in the SMS log"
        //   defer → "delivers tomorrow at 06:00"
        $key = SmsService::previewOutcome('announce') === 'send'
            ? 'ann.compose.toastQueued'
            : 'ann.compose.toastQueuedPaused';

        return redirect()->route('announcements')->with('toast',
            __($key, [
                'count' => $recipients->count(),
                'time' => SmsService::nextWindowOpenLabel(),
            ])
        );
    }

    /**
     * Cancel an unsent draft. Removes the row entirely so it doesn't
     * pollute the audit trail (drafts that never sent aren't history).
     */
    public function discard(Request $request, string $announcement)
    {
        $me = $request->attributes->get('me');
        $draft = $this->loadOwnedDraft($announcement, $me);
        $draft->delete();
        session()->forget('ann.draft.'.$draft->id);

        return redirect()->route('announcements.create')
            ->with('toast', __('ann.compose.draftDiscarded'));
    }

    /**
     * Load a draft, verifying the actor can act on it.
     * Allowed: the creator, or any principal of the same school.
     */
    private function loadOwnedDraft(string $id, User $me): Announcement
    {
        $draft = Announcement::where('id', $id)
            ->where('school_id', $me->school_id)
            ->where('status', 'draft')
            ->firstOrFail();

        if ($draft->created_by !== $me->id && ! $me->isPrincipal()) {
            abort(403);
        }

        return $draft;
    }

    /**
     * Recipient resolver — same query for confirm() preview and send()
     * dispatch so what you see is what gets messaged.
     *
     * @return Collection<int, Student>
     */
    private function buildRecipients(Announcement $a, string $schoolId): Collection
    {
        $q = Student::where('school_id', $schoolId)->where('is_active', true);
        if ($a->class_id) {
            $q->where('class_id', $a->class_id);
        }

        // One SMS per parent phone, not per child: the announcement text is
        // the same for every family, so siblings meant identical copies
        // (and the segments billed once per child).
        return $q->get()
            ->unique(fn ($s) => EthiopianPhone::normalize((string) $s->parent_phone) ?? $s->parent_phone)
            ->values();
    }

    /**
     * Template + variables — single source of truth used by both confirm
     * (for preview) and send (for dispatch). Drift between the two would
     * mean "what you previewed isn't what got sent" — exactly the kind of
     * surprise this whole flow is supposed to prevent.
     *
     * @return array{0:string, 1:array<string,mixed>}
     */
    private function compileTemplate(Announcement $a, School $school, array $extra): array
    {
        $templateId = match ($a->type) {
            'holiday' => 'announce_holiday',
            'exam' => 'announce_exam',
            'event' => 'announce_event',
            default => 'announce_general',
        };

        $vars = match ($templateId) {
            'announce_general' => ['title' => $a->title, 'body' => $a->body, 'schoolName' => $school->name],
            'announce_holiday' => ['reason' => $a->title, 'date' => $extra['date'] ?? null, 'schoolName' => $school->name],
            'announce_exam' => ['subject' => $a->title, 'date' => $extra['date'] ?? null, 'schoolName' => $school->name],
            default => ['title' => $a->title, 'date' => $extra['date'] ?? null, 'time' => $extra['time'] ?? null, 'schoolName' => $school->name],
        };

        return [$templateId, $vars];
    }

    /**
     * Stable hash for the duplicate-broadcast guard. We collapse whitespace
     * and lower-case so trivial edits ("Exam tomorrow!" vs " exam tomorrow ")
     * still hash the same and get caught.
     */
    private static function dedupeHash(string $schoolId, ?string $classId, string $type, string $title, string $body): string
    {
        $norm = fn (string $s) => mb_strtolower(trim(preg_replace('/\s+/u', ' ', $s) ?? ''));

        return md5(implode('|', [$schoolId, $classId ?? '', $type, $norm($title), $norm($body)]));
    }
}
