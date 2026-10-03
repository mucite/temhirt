<?php

namespace App\Http\Controllers;

use App\Models\Announcement;
use App\Models\SmsMessage;
use App\Models\Student;
use App\Models\User;
use App\Services\SmsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SmsLogController extends Controller
{
    public const PER_PAGE = 50;

    public const ALLOWED_TYPES = ['absent', 'grade', 'announce', 'fee', 'welcome', 'custom', 'note'];

    public function show(Request $request)
    {
        $me = $request->attributes->get('me');
        $active = $request->attributes->get('activeClass');

        $statusFilter = in_array($request->query('status'), ['pending', 'sent', 'delivered', 'failed', 'skipped', 'scheduled', 'cancelled'], true)
            ? $request->query('status') : null;
        $typeFilter = in_array($request->query('type'), self::ALLOWED_TYPES, true)
            ? $request->query('type') : null;

        // ?reason=expired narrows skipped rows to the freshness-window
        // drop path. Subset of status='skipped' but a distinct UX answer
        // ("we held this past its relevance and gave up"), worth its own
        // chip on the log so the principal can audit how often the queue
        // is dropping past-the-window rows. Other skip reasons (cooldown,
        // per-recipient daily cap, anti-spam) stay under the broader
        // 'skipped' filter.
        $reasonFilter = $request->query('reason') === 'expired' ? 'expired' : null;

        // "All SMS for this announcement" filter — ?related=<uuid>. Used
        // by the announcements list's "View in SMS log" deep-link to drill
        // from "5 not delivered" into the actual per-recipient gateway
        // results. Validate the announcement id belongs to this school so
        // a crafted UUID can't reveal cross-tenant rows. Falls through to
        // null on miss, which leaves the filter inert (rather than 404'ing
        // the whole page from a stale link).
        $relatedFilter = null;
        if ($r = $request->query('related')) {
            $exists = Announcement::where('id', $r)->where('school_id', $me->school_id)->exists();
            if ($exists) {
                $relatedFilter = $r;
            }
        }

        // Principal-only "Sent by" filter — ?sender=<user_id>. Validated
        // against the school's own users so a crafted ID can't reveal
        // cross-tenant senders. Teachers don't get this knob (they only
        // see their own scope anyway).
        $senderFilter = null;
        if ($me->isPrincipal() && ($s = $request->query('sender'))) {
            $exists = User::where('id', $s)->where('school_id', $me->school_id)->exists();
            if ($exists) {
                $senderFilter = $s;
            }
        }

        // "All SMS to this parent" filter — ?recipient=<phone>. Used by
        // the student profile's "View all" link. The school-scope guard
        // below means a crafted phone can never reveal cross-tenant rows;
        // worst case the result is empty.
        $recipientFilter = null;
        if ($r = $request->query('recipient')) {
            // Loose validation: keep digits + leading +, cap length. We
            // don't require the canonical 0XXXXXXXXX shape because legacy
            // rows may carry +251... or other variants.
            $cleaned = preg_replace('/[^0-9+]/', '', (string) $r);
            if ($cleaned !== '' && strlen($cleaned) <= 16) {
                $recipientFilter = $cleaned;
            }
        }

        // "All SMS for this student" filter — ?student=<uuid>. Anchors on
        // the student's id rather than their parent's phone, so historic
        // rows sent before a parent_phone edit (or with a different
        // formatting variant) still appear. Matches the profile-page
        // scope: rows where related_id = the student OR recipient_phone =
        // the student's current parent_phone. Validates the id belongs to
        // the current school so a crafted UUID can't cross tenants.
        $studentFilter = null;
        if ($s = $request->query('student')) {
            $studentRow = Student::where('id', $s)
                ->where('school_id', $me->school_id)
                ->first(['id', 'parent_phone', 'name']);
            if ($studentRow) {
                $studentFilter = $studentRow;
            }
        }

        // Build the visibility/scope clauses once and apply them to both
        // the listing query and the per-status-count query. Keeping the
        // scope in one closure avoids the count and the list ever drifting.
        //
        // Visibility:
        //   - Principal → full school audit trail.
        //   - Teacher   → only SMS where related_id is a student in one
        //                 of their assigned classes, or an announcement
        //                 scoped to one of their classes / school-wide.
        // The previous phone-based scoping leaked across siblings: a
        // parent with kids in two classes would expose both kids' SMS to
        // either class's teacher. related_id resolves that.
        $allowedRelated = null;
        if (! $me->isPrincipal()) {
            $myClassIds = $me->classes()->pluck('classes.id');
            $studentIds = Student::where('school_id', $me->school_id)
                ->whereIn('class_id', $myClassIds)->pluck('id');
            $announcementIds = Announcement::where('school_id', $me->school_id)
                ->where(fn ($q) => $q->whereIn('class_id', $myClassIds)->orWhereNull('class_id'))
                ->pluck('id');
            $allowedRelated = $studentIds->concat($announcementIds);
        }

        $activeRelated = null;
        if ($active) {
            $classStudentIds = Student::where('class_id', $active->id)->pluck('id');
            $classAnnouncementIds = Announcement::where('school_id', $me->school_id)
                ->where(fn ($q) => $q->where('class_id', $active->id)->orWhereNull('class_id'))
                ->pluck('id');
            $activeRelated = $classStudentIds->concat($classAnnouncementIds);
        }

        $applyScope = function ($query) use ($me, $allowedRelated, $activeRelated) {
            $query->where('school_id', $me->school_id);
            if ($allowedRelated !== null) {
                $query->whereIn('related_id', $allowedRelated);
            }
            // Active-class narrowing is a browse affordance for completed
            // traffic. Scheduled rows often carry related_id = null
            // (broadcasts, billing notices) and are a school-level signal —
            // hiding them when an active class is set creates a divergence
            // with the dashboard's school-wide queued count, where the
            // principal sees "1 queued" but finds an empty log. Whitelist
            // status='scheduled' past the class narrowing while still
            // honouring the school_id + allowedRelated guards above.
            if ($activeRelated !== null) {
                $query->where(function ($q) use ($activeRelated) {
                    $q->whereIn('related_id', $activeRelated)
                        ->orWhere('status', 'scheduled');
                });
            }
        };

        $base = SmsMessage::query();
        $applyScope($base);
        if ($statusFilter) {
            $base->where('status', $statusFilter);
        }
        if ($typeFilter) {
            $base->where('type', $typeFilter);
        }
        if ($senderFilter) {
            $base->where('sent_by', $senderFilter);
        }
        if ($recipientFilter) {
            $base->where('recipient_phone', $recipientFilter);
        }
        if ($studentFilter) {
            // OR-match the way the student profile loads SMS: by the
            // student's id OR by the parent's current phone — but only
            // when the row has no related_id. Sibling-leak fix: a note
            // for sibling A carries related_id=A; without the whereNull
            // guard it would also appear under sibling B's filter
            // because they share parent_phone. Targeted templates all
            // set related_id, so the phone branch only catches truly
            // orphaned legacy rows.
            $base->where(function ($q) use ($studentFilter) {
                $q->where('related_id', $studentFilter->id)
                    ->orWhere(function ($q2) use ($studentFilter) {
                        $q2->where('recipient_phone', $studentFilter->parent_phone)
                            ->whereNull('related_id');
                    });
            });
        }
        if ($relatedFilter) {
            $base->where('related_id', $relatedFilter);
        }
        if ($reasonFilter === 'expired') {
            // Match the marker SmsService writes when freshness expires
            // ("Message expired before delivery — past its freshness
            // window"). Substring match keeps us decoupled from minor
            // copy edits to the reason text — the word stays even if
            // the surrounding sentence is reworded.
            $base->where('status', 'skipped')
                ->where('error_message', 'like', '%expired before delivery%');
        }

        // Status totals reflect visibility/active-class scope only — they
        // don't change as the user toggles status/type chips, which keeps
        // the tiles a stable orientation point.
        $countQ = SmsMessage::query();
        $applyScope($countQ);
        $rows = $countQ->selectRaw('status, count(*) as c')->groupBy('status')->pluck('c', 'status')->all();
        $counts = array_merge(
            ['pending' => 0, 'sent' => 0, 'delivered' => 0, 'failed' => 0, 'skipped' => 0],
            array_map('intval', $rows),
        );

        // Total row count for the page header. cursorPaginate intentionally
        // doesn't expose ->total() (a second COUNT scan would defeat the
        // point of cursor pagination on large tables), so we run it
        // explicitly off a clone of the same filtered base. clone() is
        // cheap on Eloquent builders — just duplicates the SQL state,
        // not the result set.
        $totalMessages = (clone $base)->count();

        $messages = $base->with('sender:id,name,role')
            ->orderByDesc('created_at')
            // Stable tie-break for millisecond-equal rows (a broadcast()
            // can insert many rows at the same created_at). UUIDs aren't
            // time-sortable, but `id` makes page-to-page order
            // deterministic — without it, two reloads of the same page
            // can shuffle the tied rows. The composite (created_at, id)
            // ordering is also what cursorPaginate needs to produce a
            // stable opaque cursor — it encodes both columns and
            // resumes after them on the next page, so deep pagination
            // is constant-time regardless of how many SMS the school
            // has in the audit table (vs offset's "scan past N rows").
            ->orderByDesc('id')
            ->cursorPaginate(self::PER_PAGE)
            ->withQueryString();

        // Principal-only audit aggregates (this month). Two ten-row leader
        // tables: senders (which staff member is firing the most SMS) and
        // recipients (which parents are getting the most). Cheap GROUP BY
        // queries; they reuse the visibility scope.
        $topSenders = collect();
        $topRecipients = collect();
        if ($me->isPrincipal()) {
            $monthStart = now()->startOfMonth();
            $topSenders = SmsMessage::where('school_id', $me->school_id)
                ->whereNotNull('sent_by')
                ->where('created_at', '>=', $monthStart)
                ->whereIn('status', ['sent', 'delivered', 'pending'])
                ->select('sent_by', DB::raw('count(*) as c'))
                ->groupBy('sent_by')
                ->orderByDesc('c')
                ->limit(10)
                ->with('sender:id,name')
                ->get();

            $topRecipients = SmsMessage::where('school_id', $me->school_id)
                ->where('created_at', '>=', $monthStart)
                ->whereIn('status', ['sent', 'delivered', 'pending'])
                ->select('recipient_phone', 'recipient_name', DB::raw('count(*) as c'))
                ->groupBy('recipient_phone', 'recipient_name')
                ->orderByDesc('c')
                ->limit(10)
                ->get();
        }

        return view('sms-log', [
            'messages' => $messages,
            'counts' => $counts,
            'totalMessages' => $totalMessages,
            'statusFilter' => $statusFilter,
            'typeFilter' => $typeFilter,
            'reasonFilter' => $reasonFilter,
            'senderFilter' => $senderFilter,
            'recipientFilter' => $recipientFilter,
            'studentFilter' => $studentFilter,
            'relatedFilter' => $relatedFilter,
            'topSenders' => $topSenders,
            'topRecipients' => $topRecipients,
        ]);
    }

    /**
     * Cancel a scheduled SMS before the deliver-scheduled-sms worker
     * picks it up. Atomic claim — only flips to 'cancelled' if the row
     * is still 'scheduled'. If the worker has already advanced the row
     * to 'pending' / 'sent' (race with this request), the update affects
     * zero rows and we tell the user the cancel was too late, no
     * double-state shenanigans.
     *
     * Authorization:
     *   - principal: any scheduled row in their school
     *   - teacher:   only rows they themselves originated (sent_by)
     */
    public function cancel(Request $request, string $sms)
    {
        $me = $request->attributes->get('me');

        $row = SmsMessage::where('id', $sms)
            ->where('school_id', $me->school_id)
            ->first();
        if (! $row) {
            abort(404);
        }

        if (! $me->isPrincipal() && $row->sent_by !== $me->id) {
            abort(403);
        }

        $claimed = SmsMessage::where('id', $sms)
            ->where('status', 'scheduled')
            ->update(['status' => 'cancelled']);

        if ($claimed === 0) {
            return back()->with('error', __('log.cancel.tooLate'));
        }

        return back()->with('toast', __('log.cancel.done'));
    }

    /**
     * Resend an expired SMS by writing a fresh row that goes through the
     * normal queue. The original 'skipped' row is intentionally untouched
     * — the audit trail keeps the freshness pledge intact, and the new
     * row carries a current created_at so its own freshness window starts
     * from now, not from the long-stale composition time.
     *
     * Same gates as a fresh send (quiet hours, evening-push for grades /
     * notes, billing, daily cap). The resend may queue again instead of
     * firing immediately — that's by design: the principal is
     * acknowledging the original miss, not bypassing the timing rules
     * that protect parents.
     *
     * Authorization mirrors cancel:
     *   - principal: any expired row in their school
     *   - teacher:   only rows they themselves originated (sent_by)
     */
    public function resend(Request $request, SmsService $sms, string $id)
    {
        $me = $request->attributes->get('me');

        $row = SmsMessage::where('id', $id)
            ->where('school_id', $me->school_id)
            ->first();
        if (! $row) {
            abort(404);
        }

        if (! $me->isPrincipal() && $row->sent_by !== $me->id) {
            abort(403);
        }

        // Larastan reads the original migration's narrow enum union
        // ('pending'|'sent'|'delivered'|'failed') for $row->status; the
        // 'skipped' value was added by a later MySQL-only ALTER it can't
        // see. Use the raw attribute via the array accessor so the
        // comparison isn't pre-narrowed away.
        $rowStatus = (string) $row->getAttribute('status');
        if ($rowStatus !== 'skipped' || ! str_contains((string) $row->error_message, 'expired before delivery')) {
            return back()->with('error', __('log.resend.notExpired'));
        }

        // Claim the original atomically: a double click, or a second click
        // later, used to queue another copy each time. Its note changes
        // from "expired before delivery" so the Resend button and the
        // expired filter both drop it.
        $claimed = SmsMessage::where('id', $row->id)
            ->where('status', 'skipped')
            ->where('error_message', $row->error_message)
            ->update(['error_message' => 'Message expired — resent as a new SMS']);
        if ($claimed !== 1) {
            return back()->with('error', __('log.resend.notExpired'));
        }

        $result = $sms->resendExpired($row, $me->id);

        if (! $result['ok']) {
            // Nothing was queued — put the original back so it can be
            // retried when the timing allows.
            SmsMessage::where('id', $row->id)->update(['error_message' => $row->error_message]);

            return back()->with('error', ($result['reason'] ?? null) === 'same-day-only'
                ? __('log.resend.sameDayOnly')
                : __('log.resend.failed'));
        }

        if ($result['deferred'] ?? false) {
            return back()->with('toast', __('log.resend.queued', ['time' => $result['whenLabel'] ?? '—']));
        }

        return back()->with('toast', __('log.resend.queuedNow'));
    }
}
