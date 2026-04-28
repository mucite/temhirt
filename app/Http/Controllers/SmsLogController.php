<?php

namespace App\Http\Controllers;

use App\Models\Announcement;
use App\Models\SmsMessage;
use App\Models\Student;
use App\Models\User;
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

        $statusFilter = in_array($request->query('status'), ['pending', 'sent', 'delivered', 'failed', 'skipped'], true)
            ? $request->query('status') : null;
        $typeFilter = in_array($request->query('type'), self::ALLOWED_TYPES, true)
            ? $request->query('type') : null;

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
            if ($activeRelated !== null) {
                $query->whereIn('related_id', $activeRelated);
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

        $messages = $base->with('sender:id,name,role')
            ->orderByDesc('created_at')
            ->paginate(self::PER_PAGE)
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
            'statusFilter' => $statusFilter,
            'typeFilter' => $typeFilter,
            'senderFilter' => $senderFilter,
            'recipientFilter' => $recipientFilter,
            'topSenders' => $topSenders,
            'topRecipients' => $topRecipients,
        ]);
    }
}
